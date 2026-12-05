<?php

namespace Lzhx00\RagCore\Ocr;

/**
 * Reads the text in one image. Selected with OCR_DRIVER; a host project can add its own engine
 * by implementing this and setting OCR_DRIVER to the class name.
 */
interface OcrEngine
{
    /** Stored with each chunk, so text that came from OCR can be told apart later. */
    public function name(): string;

    /**
     * @param  string $imagePath  a PNG, JPEG, BMP, WebP or TIFF file
     * @throws OcrException when the image could not be read at all
     */
    public function recognize(string $imagePath): OcrResult;
}
