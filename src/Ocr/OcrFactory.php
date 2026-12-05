<?php

namespace Lzhx00\RagCore\Ocr;

use InvalidArgumentException;

class OcrFactory
{
    public static function make(?string $driver): OcrEngine
    {
        $driver = trim((string) $driver);

        return match (strtolower($driver)) {
            '', 'none', 'off', 'false' => new NoOcr(),
            'vision'                   => new VisionOcr(),
            'tesseract'                => new TesseractOcr(),
            default                    => self::custom($driver),
        };
    }

    private static function custom(string $class): OcrEngine
    {
        if (!class_exists($class) || !is_subclass_of($class, OcrEngine::class)) {
            throw new InvalidArgumentException(
                "OCR_DRIVER '{$class}' is not supported. Use none, vision, tesseract, or the name of a class that implements " . OcrEngine::class . '.'
            );
        }

        return app($class);
    }
}
