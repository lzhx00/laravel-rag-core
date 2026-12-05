<?php

namespace Lzhx00\RagCore\Ocr;

/** OCR_DRIVER=none: files that need OCR are rejected with a message saying so. */
class NoOcr implements OcrEngine
{
    public function name(): string
    {
        return 'none';
    }

    public function recognize(string $imagePath): OcrResult
    {
        throw new OcrException('OCR is not set up. Set OCR_DRIVER to "vision" or "tesseract".');
    }
}
