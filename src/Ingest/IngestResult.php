<?php

namespace Lzhx00\RagCore\Ingest;

final class IngestResult
{
    /**
     * @param string   $file      the name the document is stored under
     * @param int      $passages  passages written
     * @param int      $replaced  passages of an earlier ingest of the same name that were removed
     * @param string[] $warnings  parts of the document that may be missing (an OCR page that came back empty, for example)
     */
    public function __construct(
        public readonly string $file,
        public readonly string $collection,
        public readonly int    $passages,
        public readonly int    $replaced = 0,
        public readonly array  $warnings = [],
    ) {}

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
