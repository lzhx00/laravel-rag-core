<?php

namespace Lzhx00\RagCore\Console;

use Lzhx00\RagCore\Exceptions\ServiceException;
use Lzhx00\RagCore\Ingest\CollectionBusyException;
use Lzhx00\RagCore\Ingest\DocumentsFolder;
use Lzhx00\RagCore\Ingest\IngestService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;

class RagIngest extends Command
{
    protected $signature = 'rag:ingest
                            {path? : A file to ingest, by name (looked for in the documents folder, RAG_DOCUMENTS_DIR) or by path. Without it, every file in the documents folder is ingested}
                            {--collection= : Vector DB collection name (default: VECTOR_COLLECTION)}
                            {--name= : With a file: the name to store the document under (default: the file\'s own name)}
                            {--clear : Delete everything in the collection before ingesting}
                            {--force : With --clear, skip the confirmation prompt}';

    protected $description = 'Ingest documents into the vector DB';

    public function handle(IngestService $ingest): int
    {
        $collection = $this->option('collection') ?: config('rag.vector_collection', 'rag');
        $given      = trim((string) $this->argument('path'));

        $this->info("Collection: {$collection}");

        if ($given === '') {
            // No file named: everything in the documents folder.
            $filePath = DocumentsFolder::path();
            if (!is_dir($filePath)) {
                $this->error("The documents folder does not exist yet: {$filePath}. Run php artisan rag:install to create it, or name a file.");
                return self::FAILURE;
            }
        } else {
            $filePath = DocumentsFolder::locate($given);
            if ($filePath === null) {
                $this->error(DocumentsFolder::notFound($given));
                return self::FAILURE;
            }
            if (is_dir($filePath)) {
                $this->error("{$given} is a folder. Name one file, or leave the file out to ingest everything in the documents folder (RAG_DOCUMENTS_DIR).");
                return self::FAILURE;
            }
        }

        if ($this->option('clear')) {
            if (!$this->option('force') && !$this->confirm("This deletes every chunk in collection '{$collection}'. Continue?")) {
                $this->warn('Aborted, nothing was changed.');
                return self::FAILURE;
            }
            try {
                $ingest->clearCollection($collection);
            } catch (\Throwable $e) {
                $this->error("✗ Could not clear collection '{$collection}': {$e->getMessage()}");
                return self::FAILURE;
            }
            $this->info("Collection '{$collection}' cleared.");
        }

        return $given === ''
            ? $this->ingestFolder($ingest, $filePath, $collection)
            : $this->ingestOne($ingest, $filePath, $collection);
    }

    /** Every supported file directly inside the documents folder, in name order. Nothing is moved. */
    private function ingestFolder(IngestService $ingest, string $dir, string $collection): int
    {
        $files = collect(File::files($dir))
            ->filter(fn($file) => in_array(strtolower($file->getExtension()), IngestService::EXTENSIONS, true))
            ->sortBy(fn($file) => $file->getFilename())
            ->values();

        if ($files->isEmpty()) {
            $this->warn("There are no files to ingest in: {$dir}");
            return self::SUCCESS;
        }

        $this->info("Ingesting {$files->count()} files from: {$dir}");

        $passages = 0;
        $failed   = 0;
        foreach ($files as $i => $file) {
            try {
                $result    = $ingest->ingestFile($file->getPathname(), $collection);
                $passages += $result->passages;
                $this->printWarnings($result->warnings, "  {$result->file}: ");
            } catch (CollectionBusyException $e) {
                $this->error("✗ Stopped: {$e->getMessage()}");
                return self::FAILURE;
            } catch (ServiceException $e) {
                // A server that answered with an error may have refused this one document.
                if (!$this->unreachable($e)) {
                    $failed++;
                    $this->warn("✗ {$file->getFilename()}: {$e->getMessage()}");
                    continue;
                }

                // A model server or the vector DB is not there; the files after this one would fail the same way.
                $this->error("✗ Stopped at {$file->getFilename()}: {$e->getMessage()}");
                $this->line('  ' . ($i - $failed) . ' files were ingested before it, ' . ($files->count() - $i - 1) . ' were not tried.');
                return self::FAILURE;
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("✗ {$file->getFilename()}: {$e->getMessage()}");
            }
        }

        $this->info('✓ Done — ' . ($files->count() - $failed) . " files, {$passages} chunks written to collection '{$collection}'" . ($failed > 0 ? "; {$failed} failed" : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Was the cause a server that could not be connected to, rather than one that said no? */
    private function unreachable(\Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof ConnectionException) return true;
        }

        return false;
    }

    private function ingestOne(IngestService $ingest, string $path, string $collection): int
    {
        $this->info("Ingesting: {$path}");
        $this->line('');

        try {
            $result = $ingest->ingestFile($path, $collection, $this->option('name') ?: null);
        } catch (\Throwable $e) {
            $this->error("✗ Failed: {$e->getMessage()}");
            return self::FAILURE;
        }

        $this->info("✓ Done — {$result->passages} chunks written to collection '{$result->collection}' as {$result->file}");
        if ($result->replaced > 0) {
            $this->line("  Replaced {$result->replaced} chunks from an earlier ingest of this file");
        }
        $this->printWarnings($result->warnings);

        return self::SUCCESS;
    }

    /** The file was ingested, but parts of it may be missing. */
    private function printWarnings(array $warnings, string $indent = '  '): void
    {
        foreach (array_slice($warnings, 0, 20) as $warning) {
            $this->warn("{$indent}! {$warning}");
        }
        if (count($warnings) > 20) {
            $this->warn("{$indent}! … and " . (count($warnings) - 20) . ' more');
        }
    }
}
