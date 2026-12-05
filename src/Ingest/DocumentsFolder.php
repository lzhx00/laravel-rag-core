<?php

namespace Lzhx00\RagCore\Ingest;

/**
 * The folder documents are looked for in when only a name is given (RAG_DOCUMENTS_DIR).
 * One rule for the rag:ingest command and for IngestService::ingestFile().
 */
final class DocumentsFolder
{
    /** From the project root unless the setting is an absolute path. */
    public static function path(): string
    {
        $dir = rtrim((string) config('rag.documents_dir', 'storage/app/documents'), '/\\');

        return self::isAbsolute($dir) ? $dir : base_path($dir);
    }

    /**
     * Where a file is. An absolute path, or one that starts with "./" or "../", says
     * exactly where and is taken as it is. Anything else is a name: it is tried inside the
     * documents folder first, then from the current directory.
     */
    public static function locate(string $given): ?string
    {
        $candidates = self::isExplicit($given)
            ? [$given]
            : [self::path() . DIRECTORY_SEPARATOR . $given, $given];

        foreach ($candidates as $candidate) {
            if (file_exists($candidate)) return $candidate;
        }

        return null;
    }

    /** What to tell someone whose file was not found. */
    public static function notFound(string $given): string
    {
        return self::isExplicit($given)
            ? "File not found: {$given}"
            : "File not found: {$given}. Looked in the documents folder (" . self::path() . ') and in the current directory. Give the full path if the file is somewhere else.';
    }

    /** An absolute path, or a relative one that names its starting point ("./", "../"). */
    private static function isExplicit(string $path): bool
    {
        return self::isAbsolute($path) || preg_match('~^\.{1,2}[\\\\/]~', $path) === 1;
    }

    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
    }
}
