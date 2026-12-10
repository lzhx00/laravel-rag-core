<?php

namespace Lzhx00\RagCore\Tests\Unit;

use Lzhx00\RagCore\TextSplitter\DocumentOutline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DocumentOutlineTest extends TestCase
{
    #[DataProvider('lines')]
    public function test_which_lines_are_headings(string $line, ?int $level): void
    {
        $this->assertSame($level, DocumentOutline::headingLevel($line));
    }

    public static function lines(): array
    {
        return [
            'markdown title'                 => ['# 員工手冊', 1],
            'markdown section'               => ['## 第 1 站：錫膏印刷', 2],
            'chapter'                        => ['第一章 請假規定', 1],
            'chapter with a digit'           => ['第 2 章 出差', 1],
            'section'                        => ['第三節 病假', 2],
            'numbered with a comma'          => ['一、目的', 2],
            'article'                        => ['第五條 適用範圍', 3],
            'parenthesised number'           => ['（二）申請流程', 3],
            'dotted number'                  => ['2.3 保養項目', 2],
            'three dotted numbers'           => ['2.3.1 每日保養', 3],
            'a list item, not a heading'     => ['1. 更換吸嘴濾芯', null],
            'a sentence that starts like one' => ['第一章規定的特別休假天數依年資計算，未休完的天數折算工資。', null],
            'a long line that starts like one' => ['一、' . str_repeat('很長的說明文字', 8), null],
            'ordinary text'                  => ['本手冊適用於全體正職員工', null],
            'a blank line'                   => ['   ', null],
        ];
    }

    public function test_chapters_are_the_highest_level_that_repeats(): void
    {
        $outline = DocumentOutline::parse("# 員工手冊\n\n前言\n\n## 第一章 請假\n\n內容\n\n## 第二章 出差\n\n內容\n");

        $this->assertSame(['第一章 請假', '第二章 出差'], $outline->chapters());
    }

    public function test_a_position_knows_its_chapter_and_the_headings_above_it(): void
    {
        $text    = "# 員工手冊\n\n前言\n\n## 第一章 請假\n\n（一）特別休假\n\n七天\n\n## 第二章 出差\n\n住宿費\n";
        $outline = DocumentOutline::parse($text);

        $this->assertSame(['id' => 0, 'path' => '員工手冊'], $outline->sectionAt(strpos($text, '前言')));
        $this->assertSame(['id' => 1, 'path' => '員工手冊 › 第一章 請假 › （一）特別休假'], $outline->sectionAt(strpos($text, '七天')));
        // A new chapter closes the sub-heading of the one before it.
        $this->assertSame(['id' => 2, 'path' => '員工手冊 › 第二章 出差'], $outline->sectionAt(strpos($text, '住宿費')));
    }

    public function test_a_text_without_headings_is_one_section(): void
    {
        $outline = DocumentOutline::parse("第一段文字。\n\n第二段文字。");

        $this->assertTrue($outline->isEmpty());
        $this->assertSame([], $outline->chapters());
        $this->assertSame(['id' => 0, 'path' => ''], $outline->sectionAt(10));
    }

    public function test_a_number_followed_only_by_a_unit_is_a_value_not_a_heading(): void
    {
        foreach (['6.2 kg', '1.2 億', '4.5 m³/h', '2.4 GHz', '1.5 KG', '1.2 億元', '0.5 天', '1.5 年'] as $value) {
            $this->assertNull(\Lzhx00\RagCore\TextSplitter\DocumentOutline::headingLevel($value), $value);
        }
        $this->assertSame(3, \Lzhx00\RagCore\TextSplitter\DocumentOutline::headingLevel('2.3.1 Scope'));
    }
}
