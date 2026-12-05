<?php

namespace Lzhx00\RagCore\Ocr;

use Illuminate\Support\Facades\Process;

/**
 * OCR_DRIVER=tesseract: the Tesseract program on this machine. A few seconds a page on a CPU,
 * but less accurate than a vision model, noticeably so on poor scans and photos. Needs the
 * language data for the documents (chi_tra for Traditional Chinese), and "osd" to turn a page
 * that lies sideways or upside down the right way up.
 */
class TesseractOcr implements OcrEngine
{
    private const FULL_WIDTH = [',' => '，', ':' => '：', ';' => '；', '?' => '？', '!' => '！'];

    /** Tesseract carries on without its orientation data, so this is said rather than left unnoticed. */
    public const NO_OSD = 'Tesseract has no "osd" data, so it could not tell which way up the pages are: a page scanned sideways '
        . 'or upside down was read as it lies and comes out as meaningless letters. Install osd.traineddata '
        . '(in the TESSERACT_DATA_DIR folder, when that is set).';

    public function name(): string
    {
        return 'tesseract';
    }

    public function recognize(string $imagePath): OcrResult
    {
        $binary  = trim((string) config('rag.tesseract_bin', 'tesseract')) ?: 'tesseract';
        $lang    = (string) config('rag.tesseract_lang', 'chi_tra+eng');
        // --psm 1 works out which way up the page is before reading it. A page scanned sideways or
        // upside down is otherwise read as rows of meaningless letters. This needs Tesseract's
        // "osd" data; without it Tesseract says so and reads the page the way it lies (NO_OSD below).
        $command = [$binary, $imagePath, 'stdout', '-l', $lang, '--psm', '1'];

        $dataDir = trim((string) config('rag.tesseract_data_dir', ''));
        if ($dataDir !== '') {
            array_push($command, '--tessdata-dir', $dataDir);
        }

        try {
            $result = Process::timeout((int) config('rag.ocr_timeout', 300))->run($command);
        } catch (\Throwable $e) {
            throw new OcrException("Tesseract could not be run ({$binary}): " . $e->getMessage(), 0, $e);
        }

        if (!$result->successful()) {
            // The usual cause is missing language data, which Tesseract names in this output.
            throw new OcrException('Tesseract failed (exit ' . $result->exitCode() . '): ' . mb_substr(trim($result->errorOutput()), 0, 300));
        }

        // With one of several languages missing, Tesseract still exits normally and reads the page
        // with the rest: Chinese comes out as rows of Latin letters. That must not be stored.
        // (Helper data that was not asked for may be absent: chi_tra_vert for vertical text, osd.)
        preg_match_all("/Failed loading language '([^']+)'/", $result->errorOutput(), $m);
        $missing = array_intersect(array_map('trim', explode('+', $lang)), $m[1]);
        if ($missing !== []) {
            throw new OcrException(
                'Tesseract has no language data for ' . implode(', ', $missing) . '. Install it, or point TESSERACT_DATA_DIR at the folder that has it.'
            );
        }

        return new OcrResult(
            self::tidy($result->output()),
            notes: in_array('osd', $m[1], true) ? [self::NO_OSD] : [],
        );
    }

    /**
     * Tesseract puts a space between Chinese characters and writes the punctuation between them
     * in its half-width form. Both are put back; spacing around Latin words and numbers is kept.
     */
    public static function tidy(string $text): string
    {
        $cjk = '\p{Han}\x{3000}-\x{303F}\x{FF00}-\x{FFEF}';

        $text = (string) preg_replace("/(?<=[{$cjk}])[ \\t]+(?=[{$cjk}])/u", '', $text);

        $text = (string) preg_replace_callback(
            '/(?<=\p{Han})[ \t]*([,:;?!])[ \t]*(?=\p{Han}|$)/um',
            fn(array $m) => self::FULL_WIDTH[$m[1]],
            $text,
        );

        return trim($text);
    }
}
