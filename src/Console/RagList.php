<?php

namespace Lzhx00\RagCore\Console;

use Lzhx00\RagCore\Ingest\IngestService;
use Illuminate\Console\Command;

class RagList extends Command
{
    protected $signature = 'rag:list
                            {--collection= : Vector DB collection name (default: VECTOR_COLLECTION)}';

    protected $description = 'List the documents in a collection';

    public function handle(IngestService $ingest): int
    {
        $collection = $this->option('collection') ?: config('rag.vector_collection', 'rag');

        try {
            $documents = $ingest->listDocuments($collection);
        } catch (\Throwable $e) {
            $this->error("✗ Failed: {$e->getMessage()}");
            return self::FAILURE;
        }

        if ($documents === []) {
            $this->warn("Collection '{$collection}' has no documents.");
            return self::SUCCESS;
        }

        $this->table(['Document', 'Chunks'], array_map(fn(array $document) => [$document['name'], $document['passages']], $documents));
        $chunks = array_sum(array_column($documents, 'passages'));
        $this->line(count($documents) . (count($documents) === 1 ? ' document' : ' documents') . " in collection '{$collection}', {$chunks} " . ($chunks === 1 ? 'chunk' : 'chunks'));

        return self::SUCCESS;
    }
}
