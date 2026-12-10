<?php

namespace Lzhx00\RagCore\TextSplitter;

/**
 * The headings of a document and which of them any position in the text falls under.
 *
 * Recognised without a model: Markdown headings (Word files arrive in that form too) and the
 * ways Chinese documents number their parts (第一章, 第二節, 一、, （一）, 1.1).
 */
final class DocumentOutline
{
    private const CN_NUMBER = '[一二三四五六七八九十百千零〇兩\d]+';

    /** A heading is a short line; longer ones starting the same way are sentences. */
    private const MAX_TITLE_CHARS = 40;

    /** @var array<int, array{offset: int, level: int, title: string}>  in document order; offsets are bytes */
    private array $headings = [];

    private ?int $chapterLevel = null;

    /**
     * @param bool $markdownOnly  only Markdown headings count: for text whose headings were already
     *                            found from the page layout, where "6.2 kg" alone on a line is a value
     */
    public static function parse(string $text, bool $markdownOnly = false): self
    {
        $outline = new self();
        $offset  = 0;

        foreach (preg_split('/(?<=\n)/', $text) ?: [] as $line) {
            $level = self::headingLevel($line, $markdownOnly);
            if ($level !== null) {
                $outline->headings[] = ['offset' => $offset, 'level' => $level, 'title' => self::title($line)];
            }
            $offset += strlen($line);
        }

        // Chapters are the shallowest level used more than once: a single top heading is the
        // document's title, not a part of it.
        $counts = array_count_values(array_column($outline->headings, 'level'));
        ksort($counts);
        foreach ($counts as $level => $count) {
            if ($count >= 2) {
                $outline->chapterLevel = $level;
                break;
            }
        }
        $outline->chapterLevel ??= array_key_first($counts);

        return $outline;
    }

    /** The heading level of a line (1 is the highest), or null when the line is not a heading. */
    public static function headingLevel(string $line, bool $markdownOnly = false): ?int
    {
        $line = trim($line);
        if ($line === '') return null;

        if (preg_match('/^(#{1,6})\s+\S/u', $line, $m)) {
            return strlen($m[1]);
        }
        if ($markdownOnly) return null;

        // Everything below is ordinary text that happens to start like a heading unless it is short
        // and does not end the way a sentence does.
        if (mb_strlen($line, 'UTF-8') > self::MAX_TITLE_CHARS || preg_match('/[。，；：,;:]$/u', $line)) {
            return null;
        }

        $n = self::CN_NUMBER;

        return match (true) {
            preg_match("/^第\s*{$n}\s*[章篇部編]/u", $line) === 1            => 1,
            preg_match("/^第\s*{$n}\s*節/u", $line) === 1                   => 2,
            preg_match('/^[一二三四五六七八九十]+、\s*\S/u', $line) === 1    => 2,
            preg_match("/^第\s*{$n}\s*[條款項]/u", $line) === 1             => 3,
            preg_match('/^[（(][一二三四五六七八九十]+[）)]\s*\S/u', $line) === 1 => 3,
            // "1.1 Scope", "2.3.1 ..." — a lone "1." is as likely to be a list item, so it is not counted,
            // and a number followed only by a unit ("6.2 kg", "1.2 億", "3.5 cm") is a value.
            preg_match('/^(\d+(?:\.\d+){1,3})\s+\S/u', $line, $m) === 1
                && !preg_match('/^\d+(?:\.\d+)+\s*(?:(?:k?g|mg|[mck]?m|ml|l|k?w|v|mah|[kmg]?hz|db|h|min|s|[kmgt]b|°c|%)(?:[³²]|\/\w+)*|[億萬千百元倍％]+|公[斤分里尺升]|分貝|小時|個月|[天日年週坪])$/iu', $line) => substr_count($m[1], '.') + 1,
            default                                                         => null,
        };
    }

    public function isEmpty(): bool
    {
        return $this->headings === [];
    }

    /**
     * Titles of the document's chapters, in order.
     *
     * @return string[]
     */
    public function chapters(): array
    {
        return array_values(array_column(
            array_filter($this->headings, fn($h) => $h['level'] === $this->chapterLevel),
            'title',
        ));
    }

    /**
     * Where a position in the text belongs.
     *
     * @param  int $offset  byte offset into the parsed text
     * @return array{id: int, path: string}  id is the chapter's number (0 before the first one);
     *                                       path is the headings above the position, outermost first
     */
    public function sectionAt(int $offset): array
    {
        $id     = 0;
        $active = [];

        foreach ($this->headings as $heading) {
            if ($heading['offset'] > $offset) break;

            // A heading closes every heading at its own level or deeper.
            $active = array_filter($active, fn($level) => $level < $heading['level'], ARRAY_FILTER_USE_KEY);
            $active[$heading['level']] = $heading['title'];

            if ($heading['level'] === $this->chapterLevel) $id++;
        }

        ksort($active);

        return ['id' => $id, 'path' => implode(' › ', $active)];
    }

    private static function title(string $line): string
    {
        return trim((string) preg_replace('/^#{1,6}\s+/u', '', trim($line)));
    }
}
