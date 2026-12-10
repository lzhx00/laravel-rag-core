<?php

namespace Lzhx00\RagCore\TextSplitter;

/**
 * Text taken from a PDF page has a line break wherever the page ran out of width. A line that
 * fills the page and does not end a sentence is joined to the next one, so a sentence is one
 * line again. Short lines (titles, list items, table cells) are left as they are.
 *
 * This guesses from the text alone. It is used for OCR and for PDFs read without their layout
 * (RAG_PDF_READER=text, or when pdftohtml cannot read a file); see PdfLayoutReader.
 */
final class LineUnwrapper
{
    /** A line at least this fraction of the page's usual full width was probably wrapped. */
    private const FULL_LINE = 0.7;

    public static function unwrap(string $text): string
    {
        $lines  = explode("\n", $text);
        $widths = array_values(array_filter(array_map(fn(string $line) => mb_strwidth(trim($line), 'UTF-8'), $lines)));
        if (count($widths) < 2) return $text;

        // The width of a full line: near the widest, ignoring a few unusually long ones.
        sort($widths);
        $full = $widths[(int) floor((count($widths) - 1) * 0.9)];
        if ($full < 20) return $text;

        $spaced = self::spacedStyle($text);

        $out = [];
        foreach ($lines as $line) {
            $last = array_key_last($out);

            if ($last !== null && self::continues($out[$last], $line, $full)) {
                $out[$last] = self::join(rtrim($out[$last]), ltrim($line), $spaced);
            } else {
                $out[] = $line;
            }
        }

        return implode("\n", $out);
    }

    private static function continues(string $previous, string $line, int $full): bool
    {
        $previous = trim($previous);
        $line     = trim($line);

        if ($previous === '' || $line === '') return false;
        if (preg_match('/[。！？!?：:；;]$/u', $previous)) return false;

        // A line that did not reach the edge was ended on purpose, unless it is plainly the middle
        // of a sentence: it ends with a comma, or has sentence punctuation inside it and no end.
        $midSentence = preg_match('/[，、,]$/u', $previous) || preg_match('/[，。；：]./u', $previous);
        if (!$midSentence && mb_strwidth($previous, 'UTF-8') < $full * self::FULL_LINE) return false;
        if (DocumentOutline::headingLevel($previous) !== null || DocumentOutline::headingLevel($line) !== null) return false;

        // A code or number at the end of one line and another at the start of the next were most
        // likely broken there on purpose ("文件編號 SPEC-X1-2026" / "PM 12", text in a picture):
        // a Chinese sentence breaks next to a Chinese character or a punctuation mark.
        if (self::isCode(self::lastWord($previous)) && self::isCode(self::firstWord($line))) return false;

        // A short line ending in a code or number reads as a label of its own, not the end of a sentence.
        if (mb_strwidth($line, 'UTF-8') < $full * 0.3 && self::isCode(self::lastWord($line))) return false;

        // The next line starts a list item.
        return !preg_match('/^(?:[-•*·‧●○■□]|\d+[.、)）]|[（(]?[一二三四五六七八九十]+[、）)])\s*/u', $line);
    }

    /** A word with a digit in it, or in capitals: SPEC-X1-2026, 12, PM. */
    private static function isCode(string $word): bool
    {
        return $word !== '' && (preg_match('/\d/', $word) === 1 || preg_match('/^[A-Z][A-Z\-]+$/', $word) === 1);
    }

    private static function lastWord(string $line): string
    {
        return preg_match('/([A-Za-z0-9][A-Za-z0-9.\-\/]*)$/', $line, $m) === 1 ? $m[1] : '';
    }

    private static function firstWord(string $line): string
    {
        return preg_match('/^([A-Za-z0-9][A-Za-z0-9.\-\/]*)/', $line, $m) === 1 ? $m[1] : '';
    }

    /**
     * Some documents put a space between a number or Latin word and Chinese ("20 天"), some do
     * not. A line break at such a place swallowed the space, so the document's habit decides.
     */
    public static function spacedStyle(string $text): bool
    {
        return preg_match_all('/[A-Za-z0-9] \p{Han}|\p{Han} [A-Za-z0-9]/u', $text) >= preg_match_all('/[A-Za-z0-9]\p{Han}|\p{Han}[A-Za-z0-9]/u', $text);
    }

    /** Two lines of one sentence as one, spaced the way join() spaces them. */
    public static function joinLines(string $previous, string $line, bool $spaced): string
    {
        return self::join(rtrim($previous), ltrim($line), $spaced);
    }

    /**
     * Chinese is joined directly; two Latin words or numbers keep a space between them, and so
     * does a number next to Chinese in a document that writes them that way.
     */
    private static function join(string $previous, string $line, bool $spaced): string
    {
        $before = mb_substr($previous, -1, 1, 'UTF-8');
        $after  = mb_substr($line, 0, 1, 'UTF-8');
        $latin  = fn(string $char) => preg_match('/^[A-Za-z0-9]$/', $char) === 1;
        $han    = fn(string $char) => preg_match('/^\p{Han}$/u', $char) === 1;

        $needsSpace = ($latin($before) && $latin($after))
            || ($spaced && (($latin($before) && $han($after)) || ($han($before) && $latin($after))));

        return $previous . ($needsSpace ? ' ' : '') . $line;
    }
}
