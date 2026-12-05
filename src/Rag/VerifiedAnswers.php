<?php

namespace Lzhx00\RagCore\Rag;

use Lzhx00\RagCore\Models\RagQuery;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Answers someone confirmed as right, findable by the question they answer.
 *
 * Each document collection has a companion collection holding the questions' vectors; the
 * answers themselves are in the rag_queries table. A new question that is close enough to a
 * confirmed one is given that answer as its first reference.
 */
class VerifiedAnswers
{
    public function __construct(
        private LLMClient        $llm,
        private VectorDbInterface $vectorDb,
    ) {}

    /** The collection holding the confirmed questions of a document collection. */
    public static function collectionFor(string $collection): string
    {
        return $collection . '__verified';
    }

    public function put(RagQuery $query): void
    {
        $this->vectorDb->add($this->vectorDb->getOrCreateCollection(self::collectionFor($query->collection)), [[
            'id'        => $query->id,
            'text'      => $query->question,
            'embedding' => $this->llm->embed($query->question),
            'metadata'  => ['query_id' => $query->id, 'source_files' => $query->source_files ?? []],
        ]]);
    }

    public function forget(RagQuery $query): void
    {
        $companion = self::collectionFor($query->collection);
        if (!$this->vectorDb->collectionExists($companion)) return;

        $this->vectorDb->deleteByWhere($this->vectorDb->getOrCreateCollection($companion), ['query_id' => $query->id]);
    }

    /**
     * Confirmed answers to questions like this one, closest first.
     *
     * Never throws: a missing table or collection means there is nothing confirmed yet.
     *
     * @param  float[] $questionVector
     * @return array<int, array{id: int, question: string, answer: string, similarity: float}>
     */
    public function similarTo(string $collection, string $question, array $questionVector, int $limit = 2): array
    {
        try {
            if (!RagQuery::verified($collection)->exists()) return [];
            if (!$this->vectorDb->collectionExists(self::collectionFor($collection))) return [];

            $hits = $this->vectorDb->queryByVector(
                $this->vectorDb->getOrCreateCollection(self::collectionFor($collection)),
                $questionVector,
                $limit * 3,
            );

            $minScore = (float) config('rag.verified_min_score', 0.88);
            $found    = [];

            foreach ($hits['metadatas'][0] ?? [] as $i => $meta) {
                $similarity = (float) ($hits['scores'][0][$i] ?? 0);
                if ($similarity < $minScore || !isset($meta['query_id'])) continue;

                $record = RagQuery::verified($collection)->find($meta['query_id']);
                // Two questions that name different codes are different questions, however alike they read.
                if ($record === null || self::codes($record->question) !== self::codes($question)) continue;

                $found[] = ['id' => $record->id, 'question' => $record->question, 'answer' => $record->verifiedAnswer(), 'similarity' => $similarity];
                if (count($found) >= $limit) break;
            }

            return $found;
        } catch (\Throwable $e) {
            Log::warning('VerifiedAnswers: lookup failed, answering without confirmed answers', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * A document changed or was removed: answers that drew on it can no longer be trusted. They
     * stay in the table, marked stale, so they can be checked again.
     *
     * The table decides whether an answer is used, so it is updated first and in one statement;
     * a failure there is thrown. The question vectors are only an index into the table, and
     * one left behind is harmless, so removing them is best effort.
     *
     * @param  string|null $file  null when the whole collection was cleared
     * @return int  how many answers were marked stale
     */
    public function invalidate(string $collection, ?string $file = null): int
    {
        try {
            $stale = RagQuery::verified($collection)->get()
                ->filter(fn(RagQuery $query) => $file === null || in_array($file, $query->source_files ?? [], true));
        } catch (QueryException $e) {
            // No table: the host project does not keep a question log, so nothing was ever confirmed.
            if (!Schema::connection((new RagQuery())->getConnectionName())->hasTable((new RagQuery())->getTable())) {
                return 0;
            }

            throw $e;
        }

        if ($stale->isEmpty()) return 0;

        RagQuery::whereKey($stale->modelKeys())->update(['stale_at' => now()]);

        try {
            foreach ($stale as $query) {
                $this->forget($query);
            }
        } catch (\Throwable $e) {
            Log::warning('VerifiedAnswers: answers were marked stale, but their question vectors could not be removed', [
                'collection' => $collection, 'file' => $file, 'error' => $e->getMessage(),
            ]);
        }

        return $stale->count();
    }

    /** @return string[]  identifiers such as FN-1108 or E-101, upper case, sorted */
    private static function codes(string $text): array
    {
        preg_match_all('/\b[A-Z]{1,10}-?\d{2,10}[A-Z]{0,10}(?:-\d{1,10})?\b/u', mb_strtoupper($text, 'UTF-8'), $m);
        $codes = array_values(array_unique($m[0]));
        sort($codes);

        return $codes;
    }
}
