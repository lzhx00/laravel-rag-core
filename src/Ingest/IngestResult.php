<?php

namespace Lzhx00\RagCore\Ingest;

final class IngestResult
{
    /**
     * @param string   $file      the name the document is stored under
     * @param int      $passages  passages written
     * @param int      $replaced  passages of an earlier ingest of the same name that were removed
     * @param string[] $warnings  parts of the document that may be missing (an OCR page that came back empty, for example)
     * @param bool     $fileOnly  no text was found in it: only its name was stored, as one record that
     *                            can be found by the name (RAG_INDEX_FILES_WITHOUT_TEXT)
     */
    public function __construct(
        public readonly string $file,
        public readonly string $collection,
        public readonly int    $passages,
        public readonly int    $replaced = 0,
        public readonly array  $warnings = [],
        public readonly bool   $fileOnly = false,
    ) {}

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
