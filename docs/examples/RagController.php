<?php

/**
 * Example only — not loaded by the package.
 *
 * The package is called from PHP; it has no routes of its own. This is one way a host project
 * can put HTTP endpoints in front of it. Authentication, rate limits and which collections a
 * user may ask about are the host project's business and belong in its middleware or here.
 *
 *   Route::post('/rag/query',  [RagController::class, 'query']);
 *   Route::post('/rag/stream', [RagController::class, 'stream']);
 *   Route::post('/rag/documents', [RagController::class, 'upload']);
 */

namespace App\Http\Controllers;

use Lzhx00\RagCore\Exceptions\CollectionNotFoundException;
use Lzhx00\RagCore\Exceptions\DocumentException;
use Lzhx00\RagCore\Exceptions\RagException;
use Lzhx00\RagCore\Ingest\CollectionBusyException;
use Lzhx00\RagCore\Ingest\IngestService;
use Lzhx00\RagCore\Rag\QueryOptions;
use Lzhx00\RagCore\Rag\RagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RagController extends Controller
{
    /** A collection name must not contain spaces, slashes, "?" or "#". */
    private const COLLECTION_RULE = ['nullable', 'string', 'max:100', 'regex:/^[^\s\/\\\\?#]+$/u'];

    public function __construct(private RagService $rag, private IngestService $ingest) {}

    /** Body: { question, collection?, mode?, top_k?, history? } → { answer, found, sources: [...] } */
    public function query(Request $request): JsonResponse
    {
        $data = $request->validate($this->questionRules());

        try {
            $answer = $this->rag->query(
                $data['question'],
                $data['collection'] ?? config('rag.vector_collection'),
                // Only pass on what a caller is allowed to set.
                QueryOptions::from($request->only(['mode', 'top_k'])),
                $data['history'] ?? [],
            );
        } catch (CollectionNotFoundException $e) {
            return response()->json(['error' => '找不到這個知識庫。'], 404);
        } catch (RagException $e) {
            // A model server or the vector DB is down, or the settings do not fit them.
            report($e);

            return response()->json(['error' => '查詢失敗，請稍後再試。'], 503);
        }

        return response()->json($answer->toArray());
    }

    /**
     * The answer as it is written, one JSON object per line:
     * {"text":"..."} for each piece, then {"done":true,"found":...,"sources":[...]}.
     */
    public function stream(Request $request): StreamedResponse
    {
        $data = $request->validate($this->questionRules());
        $send = function (array $line) {
            echo json_encode($line, JSON_UNESCAPED_UNICODE) . "\n";
            @ob_flush();
            flush();
        };

        return new StreamedResponse(function () use ($data, $request, $send) {
            try {
                $answer = $this->rag->stream(
                    $data['question'],
                    $data['collection'] ?? config('rag.vector_collection'),
                    fn(string $text) => $send(['text' => $text]),
                    QueryOptions::from($request->only(['mode', 'top_k'])),
                    $data['history'] ?? [],
                );
                $send(['done' => true] + array_diff_key($answer->toArray(), ['answer' => 0]));
            } catch (\Throwable $e) {
                report($e);
                $send(['done' => true, 'error' => '查詢失敗，請稍後再試。']);
            }
        }, 200, [
            'Content-Type'      => 'application/x-ndjson',
            'Cache-Control'     => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function questionRules(): array
    {
        return [
            'question'          => 'required|string|max:2000',
            'collection'        => self::COLLECTION_RULE,
            'mode'              => 'nullable|in:' . implode(',', QueryOptions::MODES),
            'top_k'             => 'nullable|integer|min:1|max:50',
            'history'           => 'array|max:20',
            'history.*.role'    => 'required|in:user,assistant',
            'history.*.content' => 'required|string|max:4000',
        ];
    }

    /** An uploaded file's temporary path does not carry its name, so the name is passed separately. */
    public function upload(Request $request): JsonResponse
    {
        $request->validate(['file' => 'required|file', 'collection' => self::COLLECTION_RULE]);
        $file = $request->file('file');

        try {
            $result = $this->ingest->ingestFile(
                $file->getRealPath(),
                $request->input('collection') ?? config('rag.vector_collection'),
                $file->getClientOriginalName(),
            );
        } catch (CollectionBusyException $e) {
            return response()->json(['error' => '這個知識庫正在處理其他文件，請稍後再試。'], 409);
        } catch (DocumentException $e) {
            // The file itself cannot be used: wrong type, empty, damaged, or a scan with OCR turned off.
            return response()->json(['error' => '這份文件無法處理：' . $e->getMessage()], 422);
        } catch (RagException $e) {
            report($e);

            return response()->json(['error' => '入庫失敗，請稍後再試。'], 503);
        }

        // Ingesting a long document takes minutes; a real project would do this in a queued job.
        return response()->json($result->toArray());
    }
}
