<?php

namespace Lzhx00\RagCore\VectorDb;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lzhx00\RagCore\Exceptions\RagException;
use Lzhx00\RagCore\Exceptions\ServiceException;
use RuntimeException;

class QdrantClient implements VectorDbInterface
{
    private string $base;
    private string $apiKey;
    private int $vectorSize;
    private int $timeout;

    public function __construct()
    {
        $this->base       = rtrim((string) config('rag.qdrant_base_url', 'http://localhost:6333'), '/');
        $this->apiKey     = (string) config('rag.qdrant_api_key', '');
        $this->vectorSize = (int) config('rag.qdrant_vector_size', 1024);
        $this->timeout    = 60;
    }

    // ── Core request ────────────────────────────────────────────────────

    private function req(string $method, string $path, ?array $json = null): array
    {
        $req = Http::acceptJson()->timeout($this->timeout)->connectTimeout(10);
        if ($this->apiKey !== '') $req = $req->withHeaders(['api-key' => $this->apiKey]);

        $url = $this->base . $path;

        try {
            $response = match ($method) {
                'GET'    => $req->get($url),
                'POST'   => $req->post($url, $json ?? []),
                'PUT'    => $req->put($url, $json ?? []),
                'DELETE' => $req->delete($url),
                default  => throw new RuntimeException("Unsupported method: {$method}"),
            };
        } catch (ConnectionException $e) {
            throw new ServiceException("Could not reach Qdrant at {$this->base} (QDRANT_BASE_URL): " . $e->getMessage(), 0, $e);
        }

        if (!$response->successful()) {
            $msg = $response->json('status.error')
                ?? $response->json('message')
                ?? $response->body()
                ?? "HTTP {$response->status()}";
            if (preg_match('/dimension error: expected dim: (\d+), got (\d+)/i', (string) $msg, $m)) {
                throw new RagException($this->sizeMismatch((int) $m[2], (int) $m[1]));
            }

            throw new ServiceException("Qdrant error [{$response->status()}]: {$msg}");
        }

        return $response->json() ?? [];
    }

    /**
     * The URL path of a collection. The name goes into the path, so one with "/", "?" or "#" in it
     * would address something else.
     */
    private function collection(string $name): string
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A collection name is required.');
        }
        if ($name !== trim($name) || preg_match('~[/?#\\\\\s]~u', $name)) {
            throw new InvalidArgumentException("'{$name}' cannot be used as a collection name: it must not contain spaces, slashes, \"?\" or \"#\".");
        }

        return '/collections/' . rawurlencode($name);
    }

    /** Vectors from different embedding models cannot share a collection. */
    private function sizeMismatch(int $got, int $expected): string
    {
        return "The embedding model returns vectors of {$got} numbers, but the collection holds vectors of {$expected}. "
            . "Either set EMBED_MODEL back to the model the collection was built with, or set QDRANT_VECTOR_SIZE={$got} "
            . 'and ingest the documents again into an empty collection (rag:ingest --clear).';
    }

    // ── VectorDbInterface ────────────────────────────────────────────────────

    /** Qdrant addresses collections by name, so the identifier is the name itself. */
    public function getOrCreateCollection(string $name): string
    {
        if (!$this->collectionExists($name)) {
            $this->create($name);
        }

        return $name;
    }

    public function collectionExists(string $name): bool
    {
        $this->collection($name);

        $existing = $this->req('GET', '/collections')['result']['collections'] ?? [];

        return in_array($name, array_column($existing, 'name'), true);
    }

    public function clearCollection(string $name): void
    {
        if ($this->collectionExists($name)) {
            $this->req('DELETE', $this->collection($name));
        }

        $this->create($name);
    }

    private function create(string $name): void
    {
        $this->req('PUT', $this->collection($name), [
            'vectors' => [
                'size'     => $this->vectorSize,
                'distance' => 'Cosine',
            ],
        ]);
    }

    public function add(string $collectionId, array $items): void
    {
        $points = [];
        foreach ($items as $it) {
            if (empty($it['embedding']) || !is_array($it['embedding'])) continue;
            $points[] = [
                'id'      => $it['id'] ?? (string) Str::uuid(),
                'vector'  => array_values(array_map('floatval', $it['embedding'])),
                'payload' => array_merge(
                    $it['metadata'] ?? [],
                    ['_text' => $it['text'] ?? '']
                ),
            ];
        }

        if (empty($points)) return;

        $this->req('PUT', $this->collection($collectionId) . '/points?wait=true', ['points' => $points]);
    }

    public function deleteByWhere(string $collectionId, array $where, array $whereNot = []): int
    {
        if (empty($where)) {
            throw new InvalidArgumentException('deleteByWhere needs at least one condition; use clearCollection to remove everything.');
        }

        $filter = $this->buildQdrantFilter($where);
        if (!empty($whereNot)) {
            $filter['must_not'] = $this->buildQdrantFilter($whereNot)['must'];
        }

        // Qdrant does not report how many points a delete removed, so count them first.
        $count = $this->req('POST', $this->collection($collectionId) . '/points/count', [
            'filter' => $filter,
            'exact'  => true,
        ]);
        $this->req('POST', $this->collection($collectionId) . '/points/delete?wait=true', ['filter' => $filter]);

        return (int) ($count['result']['count'] ?? 0);
    }

    public function queryByVector(
        string $collectionId,
        array  $queryEmbedding,
        int    $topK = 15,
        array  $where = []
    ): array {
        return $this->search($collectionId, $queryEmbedding, $topK, empty($where) ? null : $this->buildQdrantFilter($where));
    }

    public function queryByKeywords(
        string $collectionId,
        array  $keywords,
        array  $queryEmbedding,
        int    $topK = 15,
        array  $extraWhere = []
    ): array {
        $needles = $this->textNeedles($keywords);
        if ($needles === []) {
            return $this->queryByVector($collectionId, $queryEmbedding, $topK, $extraWhere);
        }

        // Without a full-text index Qdrant's text match is a case-sensitive substring test, which
        // is what Chinese needs (no word boundaries to tokenise on). The file name counts too.
        $filter = ['should' => array_merge(
            array_map(fn(string $needle) => ['key' => '_text', 'match' => ['text' => $needle]], $needles),
            array_map(fn(string $needle) => ['key' => 'source_file', 'match' => ['text' => $needle]], $needles),
        )];
        if (!empty($extraWhere)) {
            $filter['must'] = $this->buildQdrantFilter($extraWhere)['must'];
        }

        return $this->search($collectionId, $queryEmbedding, $topK, $filter);
    }

    /**
     * Keywords as they may be written in a passage: as given, and in upper and lower case.
     * One-character keywords are left out; they are inside almost every passage.
     *
     * @return string[]
     */
    private function textNeedles(array $keywords): array
    {
        $needles = [];
        foreach ($keywords as $keyword) {
            $keyword = trim((string) $keyword);
            if (mb_strlen($keyword, 'UTF-8') < 2) continue;

            foreach ([$keyword, mb_strtoupper($keyword, 'UTF-8'), mb_strtolower($keyword, 'UTF-8')] as $form) {
                $needles[$form] = true;
            }
        }

        return array_map('strval', array_keys($needles));
    }

    public function fetchByWhere(string $collectionId, array $where, int $limit = 500): array
    {
        if (empty($where)) {
            throw new InvalidArgumentException('fetchByWhere needs at least one condition.');
        }

        $filter = $this->buildQdrantFilter($where);
        $out    = [];
        $offset = null;

        do {
            $body = ['filter' => $filter, 'limit' => min(250, $limit - count($out)), 'with_payload' => true, 'with_vector' => false];
            if ($offset !== null) $body['offset'] = $offset;

            $res = $this->req('POST', $this->collection($collectionId) . '/points/scroll', $body);

            foreach ($res['result']['points'] ?? [] as $point) {
                $payload = $point['payload'] ?? [];
                $text    = (string) ($payload['_text'] ?? '');
                unset($payload['_text']);
                $out[] = ['text' => $text, 'metadata' => $payload];
            }

            $offset = $res['result']['next_page_offset'] ?? null;
        } while ($offset !== null && count($out) < $limit);

        return $out;
    }

    public function countByField(string $collectionId, string $field): array
    {
        $counts = [];
        $offset = null;

        // Every passage is read, with that one field only. (Qdrant's own count per value needs
        // an index on the field and a newer version than the package asks for.)
        do {
            $body = ['limit' => 1000, 'with_payload' => ['include' => [$field]], 'with_vector' => false];
            if ($offset !== null) $body['offset'] = $offset;

            $res = $this->req('POST', $this->collection($collectionId) . '/points/scroll', $body);

            foreach ($res['result']['points'] ?? [] as $point) {
                $value = $point['payload'][$field] ?? null;
                if (is_scalar($value)) {
                    $counts[$value] = ($counts[$value] ?? 0) + 1;
                }
            }

            $offset = $res['result']['next_page_offset'] ?? null;
        } while ($offset !== null);

        return $counts;
    }

    // ── Private helpers ────────────────────────────────────────────────────

    private function search(string $collectionId, array $queryEmbedding, int $topK, ?array $filter): array
    {
        $payload = [
            'query'        => array_values(array_map('floatval', $queryEmbedding)),
            'limit'        => $topK,
            'with_payload' => true,
            'with_vector'  => false,
        ];
        if ($filter !== null) $payload['filter'] = $filter;

        $res = $this->req('POST', $this->collection($collectionId) . '/points/query', $payload);

        return $this->normalizeQdrantResult($res['result']['points'] ?? []);
    }

    private function normalizeQdrantResult(array $hits): array
    {
        $docs = $metas = $scores = [];
        foreach ($hits as $hit) {
            $payload = $hit['payload'] ?? [];
            $docs[]   = (string) ($payload['_text'] ?? '');
            $meta = $payload;
            unset($meta['_text']);
            $metas[]  = $meta;
            $scores[]  = (float) ($hit['score'] ?? 0.0);
        }
        return [
            'documents' => [$docs],
            'metadatas' => [$metas],
            'scores'    => [$scores],
        ];
    }

    /** Convert a flat field => value where clause to a Qdrant filter. */
    private function buildQdrantFilter(array $where): array
    {
        $must = [];
        foreach ($where as $field => $value) {
            if (is_scalar($value)) {
                $must[] = ['key' => $field, 'match' => ['value' => $value]];
            } elseif (is_array($value) && $value !== []) {
                $must[] = ['key' => $field, 'match' => ['any' => array_values($value)]];
            }
        }
        return ['must' => $must];
    }
}
