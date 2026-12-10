<?php

namespace Lzhx00\RagCore\Tests\Unit;

use Lzhx00\RagCore\TextSplitter\LineUnwrapper;
use PHPUnit\Framework\TestCase;

class LineUnwrapperTest extends TestCase
{
    public function test_a_line_that_filled_the_page_is_joined_to_the_next(): void
    {
        $text = "特別休假：到職滿一年者每年七天，滿三年者每年十四天，滿十年者每年二十\n"
              . "天。特休須於年度結束前休畢，未休完的天數折算工資，不得遞延至次年度使\n"
              . "用。";

        $this->assertSame(
            '特別休假：到職滿一年者每年七天，滿三年者每年十四天，滿十年者每年二十天。特休須於年度結束前休畢，未休完的天數折算工資，不得遞延至次年度使用。',
            LineUnwrapper::unwrap($text),
        );
    }

    public function test_titles_list_items_and_finished_sentences_keep_their_line(): void
    {
        $full = str_repeat('這一行寫滿了整個頁面的寬度', 3);
        $text = "第一章 請假規定\n"
              . "{$full}。\n"
              . "{$full}，下列事項須注意\n"
              . "1. 第一個項目\n"
              . "（二）第二個項目\n"
              . "短的一行\n"
              . "另一行";

        $this->assertSame($text, LineUnwrapper::unwrap($text));
    }

    public function test_two_latin_words_keep_a_space_between_them(): void
    {
        $filler = str_repeat('x', 30);
        $text   = "Please read the following maintenance manual {$filler} very\ncarefully before use.\n" . str_repeat("{$filler} {$filler} {$filler}.\n", 3);

        $this->assertStringContainsString('very carefully before use.', LineUnwrapper::unwrap($text));
    }

    public function test_a_short_line_that_is_plainly_mid_sentence_is_joined_too(): void
    {
        // Some PDF writers break a line early before a long run of Chinese.
        $full = str_repeat('這一行寫滿了整個頁面的寬度', 3) . '。';
        $text = "{$full}\n國外出差：須於出發前 14\n天提出申請，並由部門副總核准。\n{$full}";

        $this->assertStringContainsString('須於出發前 14 天提出申請', LineUnwrapper::unwrap($text));
    }

    public function test_a_number_joined_to_chinese_follows_the_documents_own_spacing(): void
    {
        $full    = str_repeat('這一行寫滿了整個頁面的寬度', 3);
        $spaced  = "到職滿 3 年者每年 14 天，滿 10 年者每年 20 天。\n{$full}{$full}每日 600\n元，交通費實報實銷。";
        $compact = "到職滿3年者每年14天，滿10年者每年20天。\n{$full}{$full}每日600\n元，交通費實報實銷。";

        $this->assertStringContainsString('每日 600 元，', LineUnwrapper::unwrap($spaced));
        $this->assertStringContainsString('每日600元，', LineUnwrapper::unwrap($compact));
    }

    public function test_a_blank_line_always_separates(): void
    {
        $full = str_repeat('這一行寫滿了整個頁面的寬度', 3);
        $text = "{$full}\n\n{$full}";

        $this->assertSame($text, LineUnwrapper::unwrap($text));
    }

    public function test_a_code_at_the_end_of_a_line_is_not_joined_to_a_code_on_the_next(): void
    {
        // "PM 12" is text drawn in a picture under the document number.
        $text = "示範科技股份有限公司 產品部 文件編號 SPEC-X1-2026\nPM 12\n\n"
              . "AirPure X1 是示範科技的第三代智慧空氣清淨機，採用 H13 等級\n"
              . "HEPA 濾網與活性碳複合濾網，最高風速的噪音比 X1 低 5\n"
              . "分貝。";

        $this->assertSame(
            "示範科技股份有限公司 產品部 文件編號 SPEC-X1-2026\nPM 12\n\nAirPure X1 是示範科技的第三代智慧空氣清淨機，採用 H13 等級 HEPA 濾網與活性碳複合濾網，最高風速的噪音比 X1 低 5 分貝。",
            LineUnwrapper::unwrap($text),
        );
    }
}
