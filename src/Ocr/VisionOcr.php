<?php

namespace Lzhx00\RagCore\Ocr;

use Illuminate\Support\Facades\Http;

/**
 * OCR_DRIVER=vision: an OCR-capable vision model behind an OpenAI-style chat API (for example
 * glm-ocr on Ollama). Accurate on poor images, but slow, and a model can leave text out without
 * saying so; a page the model was cut off on is reported through OcrResult::$truncated.
 */
class VisionOcr implements OcrEngine
{
    /** Taller than this multiple of the width limit, an image is scaled by its height instead. */
    private const MAX_HEIGHT_RATIO = 1.5;

    public function name(): string
    {
        return 'vision:' . $this->model();
    }

    public function recognize(string $imagePath): OcrResult
    {
        [$bytes, $mime] = $this->prepare($imagePath);

        $request = Http::timeout((int) config('rag.ocr_timeout', 300))->connectTimeout(15)->acceptJson();
        $apiKey  = (string) config('rag.ocr_api_key', '');
        if ($apiKey !== '') {
            $request = $request->withToken($apiKey);
        }

        try {
            $response = $request->post(rtrim((string) config('rag.ocr_base_url'), '/') . '/chat/completions', [
                'model'       => $this->model(),
                'temperature' => 0,
                'max_tokens'  => (int) config('rag.ocr_max_tokens', 4096),
                'stream'      => false,
                'messages'    => [[
                    'role'    => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => (string) config('rag.ocr_prompt', 'Text Recognition:')],
                        ['type' => 'image_url', 'image_url' => ['url' => "data:{$mime};base64," . base64_encode($bytes)]],
                    ],
                ]],
            ]);
        } catch (\Throwable $e) {
            throw new OcrException('The OCR model could not be reached: ' . $e->getMessage(), 0, $e);
        }

        if (!$response->successful()) {
            throw new OcrException('The OCR model request failed: HTTP ' . $response->status() . ' - ' . mb_substr($response->body(), 0, 300));
        }

        return new OcrResult(
            $this->clean((string) $response->json('choices.0.message.content', '')),
            $response->json('choices.0.finish_reason') === 'length',
        );
    }

    private function model(): string
    {
        return (string) config('rag.ocr_model', 'glm-ocr');
    }

    /** Some models wrap their whole answer in a Markdown code fence. */
    private function clean(string $text): string
    {
        $text = trim($text);

        if (preg_match('/\A```[a-z]*\s*\n(.*)\n```\z/su', $text, $m)) {
            $text = trim($m[1]);
        }

        return $text;
    }

    /**
     * A full-resolution page is thousands of image tokens: it can fill the model's context (the
     * answer is then cut off) and takes minutes to encode. Large images are scaled down first.
     *
     * @return array{0: string, 1: string}  image bytes and their MIME type
     */
    private function prepare(string $path): array
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            throw new OcrException('The image could not be read: ' . basename($path));
        }

        $ext      = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $original = match ($ext) {
            'png'         => [$bytes, 'image/png'],
            'jpg', 'jpeg' => [$bytes, 'image/jpeg'],
            default       => null,
        };

        if (!function_exists('imagecreatefromstring')) {
            // Without PHP's GD extension nothing can be resized or converted.
            return $original ?? throw new OcrException("PHP's GD extension is needed to send a .{$ext} image to the OCR model.");
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new OcrException(basename($path) . ' is in a format the vision OCR driver cannot open (TIFF, for example). Convert it to PNG or JPEG, or use the tesseract driver.');
        }

        $width    = imagesx($image);
        $height   = imagesy($image);
        $maxWidth = (int) config('rag.ocr_image_width', 1000);
        $scale    = $maxWidth > 0 ? min(1.0, $maxWidth / $width, $maxWidth * self::MAX_HEIGHT_RATIO / $height) : 1.0;

        if ($scale >= 1.0 && $original !== null) {
            return $original;
        }

        $newWidth  = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $canvas    = imagecreatetruecolor($newWidth, $newHeight);
        // Transparent areas become white, not black.
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        imagepng($canvas);

        return [(string) ob_get_clean(), 'image/png'];
    }
}
