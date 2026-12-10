<?php

namespace Lzhx00\RagCore\Ingest;

use DOMDocument;
use DOMElement;
use Lzhx00\RagCore\TextSplitter\CjkCompatibility;
use Lzhx00\RagCore\TextSplitter\DocumentOutline;
use Lzhx00\RagCore\TextSplitter\LineUnwrapper;

/**
 * A PDF's text put back together from where each piece sits on the page, as Poppler's
 * `pdftohtml -xml -i` reports it (position, size, font, bold).
 *
 *   - pieces at the same height are one line, read left to right; a wide gap inside a line is a
 *     table cell boundary, written " | ";
 *   - lines are one paragraph while the spacing and the left edge stay those of a paragraph;
 *   - the body text size is the most common size, counted by characters. A line clearly larger, or
 *     a short line that is bold when the body is not, is a heading, written as a Markdown heading
 *     with its level taken from its size. Numbering such as 一、 or 第一章 only counts on a line
 *     standing alone, and 1.1 only when it is also bold or larger: in a table "6.2 kg" is a value;
 *   - a page in two columns is read one column after the other;
 *   - text repeated at the same place near the top or bottom of the pages, and page numbers there,
 *     are left out.
 *
 * Every rule is about the layout, none about a particular document.
 */
final class PdfLayoutReader
{
    /** A line this much larger than the body text is a heading. */
    private const HEADING_SIZE = 1.15;

    /** Inside a line, a gap wider than this many characters separates table cells. */
    private const CELL_GAP = 1.0;

    /** The top and bottom margin where headers and footers sit, as a fraction of the page height. */
    private const MARGIN = 0.08;

    private const MAX_HEADING_CHARS = 50;

    /** The start of a list item: "- ", "1. ", "2）", "（三）". */
    private const LIST_ITEM = '/^(?:[-•*·‧●○■□]|\d+[.、)）]|[（(]?[一二三四五六七八九十]+[、）)])\s*/u';

    private float $bodySize = 0.0;
    private float $bodyPitch = 0.0;
    private bool $boldBody = false;
    private bool $spaced = false;

    /**
     * @return string[]|null  the text of each page, or null when the XML cannot be read
     */
    public static function pages(string $xml): ?array
    {
        return (new self())->read($xml);
    }

    private function read(string $xml): ?array
    {
        $pages = $this->parse($xml);
        if ($pages === null) return null;

        $all = array_merge(...array_column($pages, 'pieces') ?: [[]]);
        if ($all === []) return array_fill(0, count($pages), '');

        $this->bodySize = $this->mostCommonSize($all);

        // Rotated text and watermarks are not part of the content, and would otherwise be the
        // largest "headings" of the document.
        foreach ($pages as $i => $page) {
            $pages[$i]['pieces'] = array_values(array_filter($page['pieces'], fn(array $p) => !$this->isRotated($p) && !$this->isWatermark($p, $page['pieces'])));
        }
        $all = array_merge(...array_column($pages, 'pieces') ?: [[]]);
        if ($all === []) return array_fill(0, count($pages), '');
        $this->bodySize = $this->mostCommonSize($all);
        $this->boldBody = $this->charsWhere($all, fn(array $p) => $p['bold']) > 0.5 * $this->charsWhere($all, fn() => true);

        // Lines, in reading order, page by page.
        $lines = [];
        foreach ($pages as $number => $page) {
            $lines[$number] = [];
            foreach ($this->regions($page['pieces'], $page['width'], $page['height']) as $region) {
                $regionLines = $this->lines($region);

                // Where the region's full lines end: a line that stops well short of it ended on purpose.
                // Only a fairly wide line shows where full lines end; on a page of short lines
                // ("型號：X1", "重量：6.2 kg") none of them is full.
                $plain = array_filter($regionLines, fn(array $l) => count($l['cells']) === 1) ?: $regionLines;
                $wide  = array_filter($plain, fn(array $l) => $l['right'] - $l['left'] >= 0.35 * $page['width']);
                $edge  = $wide === [] ? INF : max(array_column($wide, 'right'));
                foreach ($regionLines as $l) {
                    $lines[$number][] = $l + ['edge' => $edge];
                }
            }
        }

        $lines = $this->withoutHeadersAndFooters($lines, $pages);

        $this->spaced = LineUnwrapper::spacedStyle(implode("\n", array_column(array_merge(...array_values($lines) ?: [[]]), 'text')));

        $this->bodyPitch = $this->usualPitch($lines);

        $blocks = [];
        foreach ($lines as $number => $pageLines) {
            $blocks[$number] = $this->blocks($pageLines);
        }

        return $this->render($blocks);
    }

    // ── Reading the XML ──────────────────────────────────────────────────────

    /** @return array<int, array{width: float, height: float, pieces: array}>|null */
    private function parse(string $xml): ?array
    {
        if (trim($xml) === '') return null;

        $doc = new DOMDocument();
        // The DOCTYPE names a DTD that is not there; it is not loaded, and nothing is fetched.
        if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) return null;

        $fonts = [];
        $pages = [];

        foreach ($doc->getElementsByTagName('page') as $page) {
            /** @var DOMElement $page */
            foreach ($page->getElementsByTagName('fontspec') as $font) {
                $fonts[$font->getAttribute('id')] = [
                    'size' => (float) $font->getAttribute('size'),
                    'bold' => preg_match('/bold|semibold|demi|heavy|black/i', $font->getAttribute('family')) === 1,
                    'light' => self::isLight($font->getAttribute('color')),
                ];
            }

            $pieces = [];
            foreach ($page->getElementsByTagName('text') as $text) {
                /** @var DOMElement $text */
                $content = CjkCompatibility::normalize(str_replace("\u{3000}", ' ', $text->textContent));
                $width   = (float) $text->getAttribute('width');
                $height  = (float) $text->getAttribute('height');
                if (trim($content) === '' || $width <= 0 || $height <= 0) continue;

                $font  = $fonts[$text->getAttribute('font')] ?? ['size' => $height, 'bold' => false, 'light' => false];
                $boldN = 0;
                foreach ($text->getElementsByTagName('b') as $b) $boldN += mb_strlen(trim($b->textContent), 'UTF-8');

                $pieces[] = [
                    'top'    => (float) $text->getAttribute('top'),
                    'left'   => (float) $text->getAttribute('left'),
                    'width'  => $width,
                    'height' => $height,
                    'size'   => $font['size'] > 0 ? $font['size'] : $height,
                    'bold'   => $font['bold'] || $boldN >= 0.8 * mb_strlen(trim($content), 'UTF-8'),
                    'text'   => $content,
                    'light'  => $font['light'],
                ];
            }

            $pages[] = ['width' => (float) $page->getAttribute('width'), 'height' => (float) $page->getAttribute('height'), 'pieces' => $pieces];
        }

        return $pages === [] ? null : $pages;
    }

    /**
     * pdftohtml reports a rotated piece by the width of its box, which for a slanted line is
     * narrower than the text laid flat (cos 45° = 0.71 of it; a vertical line is 0 wide and is
     * dropped when read). Chinese characters are square, so a run of them much narrower than its
     * characters side by side is turned. Upright text measures 0.97 to 1.1, and condensed spacing
     * or 90% scaling about 0.89, so only clearly slanted text is caught: a line turned 30° (0.87)
     * cannot be told from condensed text this way and is kept.
     */
    private function isRotated(array $piece): bool
    {
        $text = (string) preg_replace('/\s+/u', '', $piece['text']);
        if (!preg_match('/^\p{Han}{3,}$/u', $text)) return false;

        return $piece['width'] < 0.8 * mb_strlen($text, 'UTF-8') * $piece['size'];
    }

    /**
     * Very large pale text printed over other text: "草稿", "DRAFT", "機密" across the page. A large
     * white title on a coloured band of a cover has nothing under it and is kept.
     */
    private function isWatermark(array $piece, array $pagePieces): bool
    {
        if (!$piece['light'] || $piece['size'] < 2.5 * $this->bodySize) return false;

        foreach ($pagePieces as $other) {
            if ($other === $piece) continue;
            if ($other['left'] < $piece['left'] + $piece['width'] && $other['left'] + $other['width'] > $piece['left']
                && $other['top'] < $piece['top'] + $piece['height'] && $other['top'] + $other['height'] > $piece['top']) {
                return true;
            }
        }

        return false;
    }

    /** A colour close to white (#d8d8d8 and lighter greys). */
    private static function isLight(string $hex): bool
    {
        if (!preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', trim($hex), $m)) return false;

        return (0.2126 * hexdec($m[1]) + 0.7152 * hexdec($m[2]) + 0.0722 * hexdec($m[3])) / 255 >= 0.75;
    }

    // ── Columns ──────────────────────────────────────────────────────────────

    /**
     * The page's pieces in reading order, as groups to be read one after the other. A page set in
     * two columns gives the left column, then the right one, between whatever spans both.
     *
     * @return array<int, array>
     */
    private function regions(array $pieces, float $pageWidth, float $pageHeight): array
    {
        // What sits in the top or bottom margin (a running header, a footer) comes first or last,
        // whichever column it is above or below.
        $top    = array_values(array_filter($pieces, fn(array $p) => $p['top'] + $p['height'] <= self::MARGIN * $pageHeight));
        $bottom = array_values(array_filter($pieces, fn(array $p) => $p['top'] >= (1 - self::MARGIN) * $pageHeight));
        $body   = array_values(array_filter($pieces, fn(array $p) => !in_array($p, $top, true) && !in_array($p, $bottom, true)));

        return array_values(array_filter([$top, ...$this->bodyRegions($body, $pageWidth), $bottom]));
    }

    /** @return array<int, array> */
    private function bodyRegions(array $pieces, float $pageWidth): array
    {
        $gutter = $this->gutter($pieces, $pageWidth);
        if ($gutter === null) return [$pieces];

        $spanning = $left = $right = [];
        foreach ($pieces as $p) {
            if ($p['left'] + $p['width'] <= $gutter) $left[] = $p;
            elseif ($p['left'] >= $gutter) $right[] = $p;
            else $spanning[] = $p;
        }

        // What spans both columns (a title, a wide table) cuts the page into bands; the pieces level
        // with it belong to it.
        $centre  = fn(array $p) => $p['top'] + $p['height'] / 2;
        $regions = [];
        $from    = -INF;
        foreach (array_merge($this->rawLines($spanning), [['top' => INF, 'bottom' => INF, 'pieces' => []]]) as $cut) {
            $band = fn(array $p) => $centre($p) >= $from && $centre($p) < $cut['top'];
            $l    = array_values(array_filter($left, $band));
            $r    = array_values(array_filter($right, $band));

            // Short pieces on both sides are a table's cells, read across, not two columns.
            if ($l !== [] && $r !== [] && $this->averageLineWidth($l) < 0.3 * $pageWidth) {
                $regions[] = array_merge($l, $r);
            } else {
                if ($l !== []) $regions[] = $l;
                if ($r !== []) $regions[] = $r;
            }

            if ($cut['pieces'] !== []) {
                $level     = fn(array $p) => $centre($p) >= $cut['top'] && $centre($p) <= $cut['bottom'];
                $regions[] = array_merge($cut['pieces'], array_filter($left, $level), array_filter($right, $level));
            }
            $from = $cut['bottom'];
        }

        return $regions;
    }

    /**
     * A vertical strip near the middle, at least half a character wide, that hardly any line
     * crosses, with full lines of text on both sides of it; null for a page in one column.
     */
    private function gutter(array $pieces, float $pageWidth): ?float
    {
        if (count($pieces) < 8 || $pageWidth <= 0) return null;

        $lines = $this->rawLines($pieces);
        $half  = 0.25 * $this->bodySize;
        $best  = null;

        for ($x = 0.3 * $pageWidth; $x <= 0.7 * $pageWidth; $x += 2) {
            $crossing = count(array_filter($lines, function (array $line) use ($x, $half) {
                foreach ($line['pieces'] as $p) {
                    if ($p['left'] < $x + $half && $p['left'] + $p['width'] > $x - $half) return true;
                }
                return false;
            }));
            if ($crossing > 0.15 * count($lines) || ($best !== null && $crossing >= $best[1])) continue;

            $full = fn(array $side) => count(array_filter($this->rawLines(array_values($side)), fn(array $line) => $line['right'] - $line['left'] >= 0.25 * $pageWidth));
            if ($full(array_filter($pieces, fn(array $p) => $p['left'] + $p['width'] <= $x)) >= 3
                && $full(array_filter($pieces, fn(array $p) => $p['left'] >= $x)) >= 3) {
                $best = [$x, $crossing];
            }
        }

        return $best[0] ?? null;
    }

    private function averageLineWidth(array $pieces): float
    {
        $lines = $this->rawLines($pieces);

        return $lines === [] ? 0.0 : array_sum(array_map(fn(array $l) => $l['right'] - $l['left'], $lines)) / count($lines);
    }

    // ── Lines ────────────────────────────────────────────────────────────────

    /**
     * Pieces that overlap vertically by at least half the smaller one's height are one line.
     *
     * @return array<int, array{top: float, bottom: float, left: float, right: float, pieces: array}>
     */
    private function rawLines(array $pieces): array
    {
        usort($pieces, fn(array $a, array $b) => ($a['top'] + $a['height'] / 2) <=> ($b['top'] + $b['height'] / 2) ?: $a['left'] <=> $b['left']);

        $lines = [];
        foreach ($pieces as $p) {
            $last = array_key_last($lines);
            if ($last !== null) {
                $line    = &$lines[$last];
                $overlap = min($line['bottom'], $p['top'] + $p['height']) - max($line['top'], $p['top']);
                if ($overlap >= 0.5 * min($p['height'], $line['bottom'] - $line['top'])) {
                    $line['pieces'][] = $p;
                    $line['top']      = min($line['top'], $p['top']);
                    $line['bottom']   = max($line['bottom'], $p['top'] + $p['height']);
                    $line['left']     = min($line['left'], $p['left']);
                    $line['right']    = max($line['right'], $p['left'] + $p['width']);
                    unset($line);
                    continue;
                }
                unset($line);
            }
            $lines[] = ['top' => $p['top'], 'bottom' => $p['top'] + $p['height'], 'left' => $p['left'], 'right' => $p['left'] + $p['width'], 'pieces' => [$p]];
        }

        return $lines;
    }

    /**
     * Lines with their text, cells, size and boldness, top to bottom.
     *
     * @return array<int, array>
     */
    private function lines(array $pieces): array
    {
        $out = [];
        foreach ($this->rawLines($pieces) as $line) {
            $ps = $line['pieces'];
            usort($ps, fn(array $a, array $b) => $a['left'] <=> $b['left']);

            $cells = [''];
            $prev  = null;
            foreach ($ps as $p) {
                if ($prev !== null) {
                    $gap  = $p['left'] - ($prev['left'] + $prev['width']);
                    $size = max($p['size'], $prev['size']);
                    if ($gap > self::CELL_GAP * $size) {
                        $cells[] = '';
                    } elseif ($gap > 0.2 * $size) {
                        // Chinese is set solid, so a visible gap between two characters is a space too.
                        $cells[array_key_last($cells)] .= ' ';
                    }
                }
                $cells[array_key_last($cells)] .= $p['text'];
                $prev = $p;
            }
            $cells = array_values(array_filter(array_map(fn(string $c) => trim((string) preg_replace('/\s+/u', ' ', $c)), $cells), fn(string $c) => $c !== ''));
            if ($cells === []) continue;

            // A piece that is only punctuation often carries an odd size ("、" set at 6 in a heading at 19).
            $sized = array_values(array_filter($ps, fn(array $p) => preg_match('/[\p{L}\p{N}]/u', $p['text']) === 1)) ?: $ps;
            $chars = max(1, $this->charsWhere($ps, fn() => true));
            $out[] = [
                'top'    => $line['top'],
                'bottom' => $line['bottom'],
                'left'   => $line['left'],
                'right'  => $line['right'],
                'cells'  => $cells,
                'text'   => implode(' | ', $cells),
                'size'   => array_sum(array_map(fn(array $p) => $p['size'] * $this->chars($p), $sized)) / max(1, $this->charsWhere($sized, fn() => true)),
                'bold'   => $this->charsWhere($ps, fn(array $p) => $p['bold']) >= 0.8 * $chars,
            ];
        }

        return $out;
    }

    // ── Headers and footers ──────────────────────────────────────────────────

    /**
     * Text near the top or bottom edge that comes back at the same place on most pages (a company
     * name, a document number, "第 3 頁"), and bare page numbers there, are not part of the content.
     * Very large text repeated at the same place anywhere on the page is a watermark.
     */
    private function withoutHeadersAndFooters(array $lines, array $pages): array
    {
        $count = count($pages);
        $key   = fn(array $line) => preg_replace(['/\d+/u', '/\s+/u'], ['#', ''], $line['text']) . '@' . (int) round($line['top'] / 15);
        $seen  = [];

        $candidate = fn(array $line, int $number) => $this->inMargin($line, $pages[$number]['height']) || $line['size'] >= 1.5 * $this->bodySize;

        foreach ($lines as $number => $pageLines) {
            foreach ($pageLines as $line) {
                if ($candidate($line, $number)) {
                    $seen[$key($line)][$number] = true;
                }
            }
        }

        foreach ($lines as $number => $pageLines) {
            $lines[$number] = array_values(array_filter($pageLines, function (array $line) use ($number, $pages, $seen, $key, $count, $candidate) {
                if (!$candidate($line, $number)) return true;
                if ($this->inMargin($line, $pages[$number]['height']) && preg_match('/^[\s\-–—]*(?:第\s*)?\d+(?:\s*[\/／]\s*\d+)?(?:\s*頁)?[\s\-–—]*$|^page\s+\d+(?:\s+of\s+\d+)?$/iu', $line['text'])) return false;

                $pagesWithIt = count($seen[$key($line)] ?? []);

                return !($count >= 2 && $pagesWithIt >= 2 && $pagesWithIt >= 0.5 * $count);
            }));
        }

        return $lines;
    }

    private function inMargin(array $line, float $pageHeight): bool
    {
        return $pageHeight > 0 && ($line['bottom'] <= self::MARGIN * $pageHeight || $line['top'] >= (1 - self::MARGIN) * $pageHeight);
    }

    // ── Paragraphs and headings ──────────────────────────────────────────────

    /**
     * The distance from one line of a paragraph to the next, measured where a line plainly runs on:
     * it reaches the right edge and stops in mid-sentence. The most common distance will not do (in
     * a document of one-line paragraphs, such as a Word handbook, it is the one between
     * paragraphs), nor will the smallest (one tightly set caption would set it for every page).
     */
    private function usualPitch(array $lines): float
    {
        $runOn = $all = [];
        foreach ($lines as $pageLines) {
            for ($i = 1; $i < count($pageLines); $i++) {
                [$a, $b] = [$pageLines[$i - 1], $pageLines[$i]];
                $pitch   = $b['top'] - $a['top'];
                if (count($a['cells']) !== 1 || count($b['cells']) !== 1 || abs($a['size'] - $this->bodySize) >= 0.15 * $this->bodySize
                    || $pitch < $this->bodySize || $pitch >= 2.5 * $this->bodySize) {
                    continue;
                }

                $all[] = $pitch;
                if ($a['right'] >= $a['edge'] - 4 * $a['size'] && !self::endsSentence($a['text'])) {
                    $runOn[] = $pitch;
                }
            }
        }

        $pitches = $runOn ?: $all;
        if ($pitches === []) return 1.5 * $this->bodySize;

        sort($pitches);

        return $pitches[intdiv(count($pitches), 2)];
    }

    /**
     * Headings, paragraphs and tables of one page.
     *
     * @return array<int, array{type: string, text: string, size?: float, pattern?: ?int}>
     */
    private function blocks(array $lines): array
    {
        $blocks = [];

        foreach ($lines as $i => $line) {
            $last  = array_key_last($blocks);
            $prev  = $last === null ? null : $blocks[$last];
            $table = count($line['cells']) > 1;
            $kind  = $table ? 'table' : ($this->looksLikeHeading($line) ? 'heading' : 'paragraph');

            if ($prev !== null && $prev['type'] === $kind && $this->continues($prev, $line, $kind, $lines[$i + 1] ?? null)) {
                $blocks[$last]['lines'][] = $line;
                continue;
            }

            $blocks[] = ['type' => $kind, 'lines' => [$line]];
        }

        // Numbering decides only for a line standing on its own; "一、" inside a paragraph is text.
        foreach ($blocks as $i => $block) {
            $text    = $this->blockText($block);
            $pattern = DocumentOutline::headingLevel($text);
            $line    = $block['lines'][0];

            if ($block['type'] === 'paragraph' && count($block['lines']) === 1 && $pattern !== null && mb_strlen($text, 'UTF-8') <= self::MAX_HEADING_CHARS
                && (!preg_match('/^\d+(?:\.\d+)+\s/u', $text) || $line['bold'] || $line['size'] >= self::HEADING_SIZE * $this->bodySize)) {
                $block['type'] = 'heading';
            }

            $blocks[$i] = ['type' => $block['type'], 'text' => $text, 'size' => $line['size'], 'pattern' => $pattern];
        }

        return $blocks;
    }

    private function looksLikeHeading(array $line): bool
    {
        $text = $line['text'];
        if (mb_strlen($text, 'UTF-8') > self::MAX_HEADING_CHARS || preg_match('/[。，；：,;:]$/u', $text)) return false;

        if ($line['size'] >= self::HEADING_SIZE * $this->bodySize) return true;

        // Bold at the body size: a heading, unless it is a code or number (text inside a picture,
        // such as a display reading "PM12") or smaller than the body (a bold caption).
        return $line['bold'] && !$this->boldBody && $line['size'] >= 0.9 * $this->bodySize
            && preg_match('/\p{Han}.*\p{Han}|[A-Za-z]{3,}/u', $text) === 1;
    }

    /** Does $line carry on the block before it? */
    private function continues(array $block, array $line, string $kind, ?array $next = null): bool
    {
        $prev  = end($block['lines']);
        $pitch = $line['top'] - $prev['top'];
        $size  = max($line['size'], $prev['size']);

        if ($pitch <= 0) return false;
        if ($kind === 'table') return $pitch <= 3 * $size;
        if (abs($line['size'] - $prev['size']) > 0.15 * $size) return false;

        // A line that starts a list item or a numbered part starts something new, and a line that
        // stopped well short of the region's right edge was ended on purpose (a list item, a label,
        // the last line of a paragraph), unless it stopped in mid-sentence.
        if (preg_match(self::LIST_ITEM, $line['text']) || DocumentOutline::headingLevel($line['text']) !== null) return false;
        $full = $prev['right'] >= $prev['edge'] - 4 * $size || preg_match('/[，、,]$/u', $prev['text']);
        if (!$full) return false;

        // A heading too long for one line.
        if ($kind === 'heading') return $pitch <= 1.6 * $size;

        // The usual line spacing, one pixel more for pdftohtml's rounding. A document may set some
        // paragraphs at 1.5 lines (about 1.52 times single): up to 1.6 times the usual spacing is
        // taken as that after a line that plainly runs on (it reaches the edge in mid-sentence),
        // and only when the next line keeps the same spacing, or this line is plainly the last of
        // the paragraph (short, a sentence end, a wider gap after it): one wider gap before a line
        // that runs on is the space between two paragraphs. A paragraph then keeps the spacing its
        // own lines set.
        $limit = 1.4 * $this->bodyPitch + 1;
        if (count($block['lines']) >= 2) {
            $own   = $prev['top'] - $block['lines'][count($block['lines']) - 2]['top'];
            $limit = max($limit, 1.15 * $own + 1);
        } elseif (!self::endsSentence($prev['text']) && $pitch <= 1.6 * $this->bodyPitch + 1) {
            $after = $next === null ? INF : $next['top'] - $line['top'];
            $keeps = abs($after - $pitch) <= 0.1 * $pitch + 1;
            $ends  = $line['right'] < $line['edge'] - 4 * $size && self::endsSentence($line['text']) && $after > $pitch + 1;
            if ($keeps || $ends) $limit = $pitch;
        }

        // The left edge stays put; the first line may be indented, the others not.
        return $pitch <= $limit
            && (abs($line['left'] - $prev['left']) <= 2.5 * $size || (count($block['lines']) === 1 && $line['left'] < $prev['left']));
    }

    /** Does the line end a sentence? Closing quotes and brackets after the mark do not count. */
    private static function endsSentence(string $text): bool
    {
        return preg_match('/[。！？!?：:；;.．](?:[」』）)\]】〕"\'”’》〉]*)$/u', rtrim($text)) === 1;
    }

    private function blockText(array $block): string
    {
        if ($block['type'] === 'table') {
            return implode("\n", array_column($block['lines'], 'text'));
        }

        $text = '';
        foreach ($block['lines'] as $line) {
            $text = $text === '' ? $line['text'] : LineUnwrapper::joinLines($text, $line['text'], $this->spaced);
        }

        return $text;
    }

    // ── Output ───────────────────────────────────────────────────────────────

    /**
     * Headings become Markdown headings. Their levels follow their sizes, largest first; headings of
     * one size are told apart by their numbering (第一章 above 第一節).
     *
     * @return string[]
     */
    private function render(array $blocks): array
    {
        $sizes = [];
        foreach ($blocks as $pageBlocks) {
            foreach ($pageBlocks as $block) {
                if ($block['type'] === 'heading') $sizes[] = $block['size'];
            }
        }
        rsort($sizes);

        // Sizes within 10% of each other are one size: the same heading style varies a little.
        $classes = [];
        foreach ($sizes as $size) {
            if ($classes === [] || $size < 0.9 * end($classes)) $classes[] = $size;
        }
        $classOf = function (float $size) use ($classes): int {
            foreach ($classes as $i => $start) {
                if ($size >= 0.9 * $start) return $i;
            }
            return count($classes) - 1;
        };

        // An unnumbered heading ("前言", "附錄") ranks with the top numbering of its size, not above it.
        $top = [];
        foreach ($blocks as $pageBlocks) {
            foreach ($pageBlocks as $block) {
                if ($block['type'] === 'heading' && $block['pattern'] !== null) {
                    $class       = $classOf($block['size']);
                    $top[$class] = min($top[$class] ?? PHP_INT_MAX, $block['pattern']);
                }
            }
        }
        $keyOf = fn(array $block) => $classOf($block['size']) * 10 + ($block['pattern'] ?? $top[$classOf($block['size'])] ?? 0);

        $keys = [];
        foreach ($blocks as $pageBlocks) {
            foreach ($pageBlocks as $block) {
                if ($block['type'] === 'heading') $keys[] = $keyOf($block);
            }
        }
        $keys  = array_values(array_unique($keys));
        sort($keys);
        $level = array_flip($keys);

        $pages = [];
        foreach ($blocks as $pageBlocks) {
            $out = [];
            foreach ($pageBlocks as $block) {
                $out[] = $block['type'] === 'heading'
                    ? str_repeat('#', min(6, $level[$keyOf($block)] + 1)) . ' ' . preg_replace('/\s*\n\s*/u', ' ', $block['text'])
                    : $block['text'];
            }
            $pages[] = implode("\n\n", $out);
        }

        return $pages;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** The size most characters are set in. */
    private function mostCommonSize(array $pieces): float
    {
        $counts = [];
        foreach ($pieces as $p) {
            $key          = (string) round($p['size']);
            $counts[$key] = ($counts[$key] ?? 0) + $this->chars($p);
        }
        arsort($counts);

        return (float) array_key_first($counts);
    }

    private function chars(array $piece): int
    {
        return mb_strlen((string) preg_replace('/\s+/u', '', $piece['text']), 'UTF-8');
    }

    private function charsWhere(array $pieces, callable $test): int
    {
        $n = 0;
        foreach ($pieces as $p) {
            if ($test($p)) $n += $this->chars($p);
        }

        return $n;
    }
}
