<?php

namespace Lzhx00\RagCore\Console;

use Lzhx00\RagCore\Ingest\IngestService;
use Illuminate\Console\Command;

class RagRemove extends Command
{
    protected $signature = 'rag:remove
                            {name : The document\'s name, as it was ingested}
                            {--collection= : Vector DB collection name (default: VECTOR_COLLECTION)}';

    protected $description = 'Remove one document from the vector DB';

    public function handle(IngestService $ingest): int
    {
        $collection = $this->option('collection') ?: config('rag.vector_collection', 'rag');
        $name       = (string) $this->argument('name');

        try {
            $removed = $ingest->removeDocument($name, $collection);
        } catch (\Throwable $e) {
            $this->error("✗ Failed: {$e->getMessage()}");
            return self::FAILURE;
        }

        if ($removed === 0) {
            $this->warn("Collection '{$collection}' has no document named {$name}.");
            return self::FAILURE;
        }

        $this->info("✓ Removed {$name} from collection '{$collection}' ({$removed} chunks)");

        return self::SUCCESS;
    }
}
