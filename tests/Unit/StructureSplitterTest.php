<?php

namespace Lzhx00\RagCore\Tests\Unit;

use Lzhx00\RagCore\TextSplitter\StructureSplitter;
use PHPUnit\Framework\TestCase;

class StructureSplitterTest extends TestCase
{
    public function test_a_new_heading_starts_a_new_passage(): void
    {
        $text = "## 第一章 請假\n\n" . str_repeat('甲', 150) . "\n\n## 第二章 出差\n\n" . str_repeat('乙', 150);

        $chunks = (new StructureSplitter(300))->split($text);

        $this->assertSame(["## 第一章 請假\n\n" . str_repeat('甲', 150), "## 第二章 出差\n\n" . str_repeat('乙', 150)], $chunks);
    }

    public function test_very_short_sections_share_a_passage(): void
    {
        $text = "## 甲\n\n短內容一。\n\n## 乙\n\n短內容二。\n\n## 丙\n\n短內容三。";

        $this->assertSame([$text], (new StructureSplitter(300))->split($text));
    }

    public function test_paragraphs_are_kept_whole_and_a_passage_closes_once_it_is_long_enough(): void
    {
        $paragraphs = array_map(fn(string $char) => str_repeat($char, 120) . '。', ['甲', '乙', '丙', '丁', '戊']);

        $chunks = (new StructureSplitter(200))->split(implode("\n\n", $paragraphs));

        $this->assertSame([
            $paragraphs[0] . "\n\n" . $paragraphs[1],
            $paragraphs[2] . "\n\n" . $paragraphs[3],
            $paragraphs[4],
        ], $chunks);
    }

    public function test_a_heading_is_never_left_at_the_end_of_a_passage(): void
    {
        // The first passage is too short to be closed by the heading, and the paragraph after
        // the heading does not fit in it either.
        $text = str_repeat('甲', 60) . "\n\n## 第二章 出差\n\n" . str_repeat('乙', 330);

        $chunks = (new StructureSplitter(200))->split($text);

        $this->assertSame([str_repeat('甲', 60), "## 第二章 出差\n\n" . str_repeat('乙', 330)], $chunks);
    }

    public function test_a_paragraph_too_long_for_one_passage_is_cut_at_sentence_ends(): void
    {
        $sentence = str_repeat('這是一個句子', 10) . '。';   // 61 characters
        $text     = str_repeat($sentence, 12);                  // one paragraph, no line breaks

        $chunks = (new StructureSplitter(200))->split($text);

        $this->assertGreaterThan(1, count($chunks));
        $this->assertSame($text, implode('', $chunks));
        foreach ($chunks as $chunk) {
            $this->assertStringEndsWith('。', $chunk);
            $this->assertLessThanOrEqual(350, mb_strlen($chunk));
        }
    }

    public function test_text_with_nothing_to_cut_at_is_still_cut(): void
    {
        $text   = str_repeat('字', 1000);
        $chunks = (new StructureSplitter(200))->split($text);

        $this->assertSame($text, implode('', $chunks));
        $this->assertLessThanOrEqual(350, max(array_map('mb_strlen', $chunks)));
    }

    public function test_passages_are_the_text_as_written(): void
    {
        $text = "# 手冊\n\n第一段，有 English words 和數字 3,200。\n第二行接著寫。\n\n- 項目一\n- 項目二\n\n## 下一章\n\n結尾。";

        $squash = fn(string $s) => preg_replace('/\s+/u', '', $s);

        $this->assertSame($squash($text), $squash(implode('', (new StructureSplitter(50))->split($text))));
    }
}
