<?php

namespace Lzhx00\RagCore\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Lzhx00\RagCore\Ingest\DocumentsFolder;

class RagInstall extends Command
{
    protected $signature = 'rag:install';

    protected $description = 'Create the documents folder, where files given by name alone are looked for';

    public function handle(): int
    {
        $dir = DocumentsFolder::path();

        if (is_dir($dir)) {
            $this->info("The documents folder is already there: {$dir}");
            return self::SUCCESS;
        }

        File::ensureDirectoryExists($dir);
        $this->info("✓ Created the documents folder: {$dir}");
        $this->line('  Put files there and ingest them by name: php artisan rag:ingest <file name>');

        return self::SUCCESS;
    }
}
