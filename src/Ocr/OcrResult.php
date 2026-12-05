<?php

namespace Lzhx00\RagCore\Ocr;

final class OcrResult
{
    /**
     * @param bool     $truncated  the engine stopped before the end of the page, so text is missing
     * @param string[] $notes      things about the engine's set-up that make its text less reliable
     *                             and that whoever ingests should know. They become warnings of the
     *                             ingest; the same note from many pages is reported once a document.
     */
    public function __construct(
        public readonly string $text,
        public readonly bool   $truncated = false,
        public readonly array  $notes = [],
    ) {}
}
