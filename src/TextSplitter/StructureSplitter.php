<?php

namespace Lzhx00\RagCore\TextSplitter;

/**
 * Cuts a document into passages along its own structure, without a model: a passage ends at a
 * heading or between paragraphs, and only a paragraph too long for one passage is cut inside,
 * at a line or sentence end. Every passage is a verbatim slice of the text.
 */
final class StructureSplitter
{
    private int $max;

    private int $minBeforeHeading;

    /**
     * @param int  $target        a passage is closed at the next paragraph once it has this many characters
     * @param bool $markdownOnly  only Markdown headings count as headings (see DocumentOutline::parse())
     */
    public function __construct(private int $target = 400, private bool $markdownOnly = false)
    {
        $this->target           = max(50, $target);
        $this->max              = (int) round($this->target * 1.75);
        // A passage shorter than this is not closed by a heading, so runs of very short sections share one.
        $this->minBeforeHeading = (int) round($this->target * 0.4);
    }

    /**
     * @return string[]
     */
    public function split(string $text): array
    {
        $chunks  = [];
        $current = [];
        $length  = 0;

        $close = function (bool $keepTrailingHeadings) use (&$chunks, &$current, &$length, $text) {
            // Headings at the end of a passage belong with what follows them.
            $carry = [];
            if ($keepTrailingHeadings) {
                while (count($current) > 1 && end($current)['heading']) {
                    array_unshift($carry, array_pop($current));
                }
            }

            if ($current !== []) {
                $start = $current[0]['start'];
                $chunk = trim(substr($text, $start, end($current)['end'] - $start));
                if ($chunk !== '') $chunks[] = $chunk;
            }

            $current = $carry;
            $length  = array_sum(array_column($carry, 'length'));
        };

        foreach ($this->units($text) as $unit) {
            if ($current !== []) {
                $headingBreak = $unit['heading'] && $length >= $this->minBeforeHeading;
                $full         = $length >= $this->target && !end($current)['heading'];
                $overflow     = $length + $unit['length'] > $this->max;

                if ($headingBreak || $full || $overflow) {
                    $close(keepTrailingHeadings: !$unit['heading']);
                }
            }

            $current[] = $unit;
            $length   += $unit['length'];
        }

        $close(keepTrailingHeadings: false);

        return $chunks;
    }

    /**
     * Headings and paragraphs with their byte positions; a paragraph longer than a passage may be
     * is returned as several pieces.
     *
     * @return array<int, array{start: int, end: int, length: int, heading: bool}>
     */
    private function units(string $text): array
    {
        $units  = [];
        $offset = 0;
        $from   = null;
        $to     = 0;

        $paragraph = function () use (&$units, &$from, &$to, $text) {
            if ($from === null) return;
            foreach ($this->pieces(substr($text, $from, $to - $from), $from, ["\n", '。', '！', '？', '；', '!', '?', ';']) as $piece) {
                $units[] = $piece;
            }
            $from = null;
        };

        foreach (preg_split('/(?<=\n)/', $text) ?: [] as $line) {
            $bytes = strlen($line);

            if (trim($line) === '') {
                $paragraph();
            } elseif (DocumentOutline::headingLevel($line, $this->markdownOnly) !== null) {
                $paragraph();
                $units[] = ['start' => $offset, 'end' => $offset + $bytes, 'length' => mb_strlen(trim($line), 'UTF-8'), 'heading' => true];
            } else {
                $from ??= $offset;
                $to     = $offset + $bytes;
            }

            $offset += $bytes;
        }
        $paragraph();

        return $units;
    }

    /**
     * @param  string[] $separators  tried in order: line ends, then sentence ends
     * @return array<int, array{start: int, end: int, length: int, heading: bool}>
     */
    private function pieces(string $text, int $start, array $separators): array
    {
        $length = mb_strlen(trim($text), 'UTF-8');
        if ($length <= $this->max) {
            return $length === 0 ? [] : [['start' => $start, 'end' => $start + strlen($text), 'length' => $length, 'heading' => false]];
        }

        $parts = null;
        while ($separators !== [] && ($parts === null || count($parts) < 2)) {
            $separator = array_shift($separators);
            $parts     = preg_split('/(?<=' . preg_quote($separator, '/') . ')/u', $text) ?: [$text];
        }

        if ($parts === null || count($parts) < 2) {
            // Nothing to cut at: fall back to equal pieces.
            $parts = mb_str_split($text, $this->target, 'UTF-8');
        }

        $pieces = [];
        foreach ($parts as $part) {
            array_push($pieces, ...$this->pieces($part, $start, $separators));
            $start += strlen($part);
        }

        return $pieces;
    }
}
