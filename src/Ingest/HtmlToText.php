<?php

namespace Lzhx00\RagCore\Ingest;

/**
 * Turns an HTML document into plain text that keeps its structure:
 * headings become Markdown headings, each table row becomes one line.
 */
final class HtmlToText
{
    public static function convert(string $html): string
    {
        // Everything outside <body>, and any style or script block, is markup rather than content.
        $html = preg_replace('~<head\b.*?</head>~is', '', $html) ?? $html;
        $html = preg_replace('~<(style|script)\b.*?</\1>~is', '', $html) ?? $html;

        // Rows of one table stay on consecutive lines.
        $html = preg_replace('~</tr>\s*<tr\b~i', '</tr><tr', $html) ?? $html;
        $html = preg_replace_callback('~<tr\b[^>]*>(.*?)</tr>~is', function (array $row) {
            preg_match_all('~<t[dh]\b[^>]*>(.*?)</t[dh]>~is', $row[1], $cells);

            return implode(' | ', array_map([self::class, 'inline'], $cells[1])) . "\n";
        }, $html) ?? $html;

        // h0 is how PhpWord writes a document title; "Heading 1" is h1, and so on. Each keeps its depth.
        $html = preg_replace_callback('~<h([0-9])\b[^>]*>(.*?)</h\1>~is', function (array $heading) {
            return "\n\n" . str_repeat('#', min(6, (int) $heading[1] + 1)) . ' ' . self::inline($heading[2]) . "\n\n";
        }, $html) ?? $html;

        $html = preg_replace('~<br\s*/?>|</(p|div|li|ul|ol|table|blockquote)>~i', "\n", $html) ?? $html;

        $text  = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(fn(string $line) => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $line) ?? $line), explode("\n", $text));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
    }

    /** A fragment's text on a single line. */
    private static function inline(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
