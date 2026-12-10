<?php

namespace Lzhx00\RagCore\Tests\Unit;

use Lzhx00\RagCore\Ingest\PdfLayoutReader;
use PHPUnit\Framework\TestCase;

/**
 * Pages are written the way `pdftohtml -xml -i` describes them: pieces of text with a position,
 * a size and a font. Body text is 16 high on a 892 × 1262 page.
 */
class PdfLayoutReaderTest extends TestCase
{
    public function test_lines_of_one_paragraph_are_joined_and_a_wider_gap_starts_the_next(): void
    {
        $page = $this->page([
            [100, 76, '特休假：到職滿 6 個月給 3 天，滿 1 年給 7 天，滿 2 年給'],
            [129, 76, '10 天。之後每滿 1 年加 1 天。'],
            // Two blank lines' worth of space: a new paragraph.
            [190, 76, '病假：一年內合計不超過 30 天。'],
        ]);

        $this->assertSame(
            "特休假：到職滿 6 個月給 3 天，滿 1 年給 7 天，滿 2 年給 10 天。之後每滿 1 年加 1 天。\n\n病假：一年內合計不超過 30 天。",
            $this->read($page)[0],
        );
    }

    public function test_pieces_of_one_line_are_put_together_by_position_whatever_their_order(): void
    {
        $page = $this->page([
            [100, 110, '規格書'],
            [101, 76, '產品'],
            [100, 150, ' SPEC-X1'],
        ]);

        $this->assertSame('產品規格書 SPEC-X1', $this->read($page)[0]);
    }

    public function test_larger_text_and_short_bold_lines_are_headings_with_levels_by_size(): void
    {
        $page = $this->page([
            [60, 76, '員工手冊', 'title'],
            [120, 76, '第一章 總則', 'bold'],
            [160, 76, '本手冊適用於全體員工。'],
            [220, 76, '第二章 請假', 'bold'],
            [260, 76, '請假需事先申請。'],
        ]);

        $this->assertSame("# 員工手冊\n\n## 第一章 總則\n\n本手冊適用於全體員工。\n\n## 第二章 請假\n\n請假需事先申請。", $this->read($page)[0]);
    }

    public function test_numbers_in_the_body_font_are_values_not_headings(): void
    {
        // pdftotext gives "6.2 kg" a line of its own, and its shape is that of "1.1 適用範圍".
        $page = $this->page([
            [100, 76, '重量'],
            [140, 76, '6.2 kg'],
            [180, 76, '1.1 適用範圍', 'bold'],
            [220, 76, '本規格適用於 X1。'],
        ]);

        $text = $this->read($page)[0];

        $this->assertStringContainsString("\n6.2 kg\n", "\n{$text}\n");
        $this->assertStringContainsString('# 1.1 適用範圍', $text);
        $this->assertStringNotContainsString('# 6.2', $text);
    }

    public function test_a_wide_gap_inside_a_line_separates_table_cells_and_rows_stay_together(): void
    {
        $page = $this->page([
            [100, 87, '地區'], [100, 395, '膳雜費'], [100, 586, '住宿費上限'],
            [144, 87, '台灣本島'], [144, 395, '600 元'], [144, 586, '2,800 元'],
            [188, 87, '日本、韓國'], [188, 395, '3,000 日圓等值'], [188, 586, '4,500 元'],
        ]);

        $this->assertSame("地區 | 膳雜費 | 住宿費上限\n台灣本島 | 600 元 | 2,800 元\n日本、韓國 | 3,000 日圓等值 | 4,500 元", $this->read($page)[0]);
    }

    public function test_text_inside_a_picture_stays_apart_from_the_line_above_it(): void
    {
        $page = $this->page([
            [149, 76, '示範科技股份有限公司 產品部 文件編號 SPEC-X1-2026'],
            [229, 150, 'PM12', 'bold'],
            [273, 76, 'AirPure X1 是第三代智慧空氣清淨機。'],
        ]);

        $this->assertSame("示範科技股份有限公司 產品部 文件編號 SPEC-X1-2026\n\nPM12\n\nAirPure X1 是第三代智慧空氣清淨機。", $this->read($page)[0]);
    }

    public function test_kangxi_radicals_become_ordinary_characters(): void
    {
        $this->assertSame('示範科技文件', $this->read($this->page([[100, 76, '⽰範科技⽂件']]))[0]);
    }

    public function test_headers_and_footers_repeated_on_every_page_and_page_numbers_are_left_out(): void
    {
        $pages = [];
        foreach ([1, 2, 3] as $n) {
            $pages[] = $this->page([
                [30, 76, '示範科技 內部文件'],
                [200, 76, "第 {$n} 頁的內容，說明公司的規定。"],
                [1220, 420, "- {$n} -"],
            ]);
        }

        $this->assertSame(['第 1 頁的內容，說明公司的規定。', '第 2 頁的內容，說明公司的規定。', '第 3 頁的內容，說明公司的規定。'], $this->read(...$pages));
    }

    public function test_a_page_in_two_columns_is_read_one_column_after_the_other(): void
    {
        $left  = '左欄的內文，這一行寫得夠長，佔了半頁寬。';
        $right = '右欄的內文，這一行寫得夠長，佔了半頁寬。';
        $rows  = [[60, 76, '雙欄文件的標題', 'title']];
        for ($i = 0; $i < 6; $i++) {
            $rows[] = [150 + $i * 29, 60, $left . $i];
            $rows[] = [150 + $i * 29, 470, $right . $i];
        }

        $text = $this->read($this->page($rows))[0];

        $this->assertStringStartsWith('# 雙欄文件的標題', $text);
        $this->assertLessThan(mb_strpos($text, $right . '0'), mb_strpos($text, $left . '5'), 'the whole left column comes first');
    }

    public function test_a_page_without_text_is_an_empty_page_and_unreadable_xml_is_null(): void
    {
        $this->assertSame(['', '示範'], $this->read($this->page([]), $this->page([[100, 76, '示範']])));
        $this->assertNull(PdfLayoutReader::pages('not xml'));
    }

    public function test_list_items_and_short_lines_keep_their_own_line(): void
    {
        $page = $this->page([
            [100, 76, '員工請假請依下列規定辦理，所有假別都要在系統上申請，並經主管核准：'],
            [129, 76, '1. 事假需提前三天申請。'],
            [158, 76, '2. 病假連續三天以上要附證明。'],
            [187, 76, '型號：X1'],
            [216, 76, '重量：6.2 kg'],
        ]);

        $this->assertSame(
            "員工請假請依下列規定辦理，所有假別都要在系統上申請，並經主管核准：\n\n1. 事假需提前三天申請。\n\n2. 病假連續三天以上要附證明。\n\n型號：X1\n\n重量：6.2 kg",
            $this->read($page)[0],
        );
    }

    public function test_a_page_of_short_label_lines_keeps_each_on_its_own(): void
    {
        $page = $this->page([[100, 76, '型號：X1'], [129, 76, '重量：6.2 kg'], [158, 76, '顏色：白色']]);

        $this->assertSame("型號：X1\n\n重量：6.2 kg\n\n顏色：白色", $this->read($page)[0]);
    }

    public function test_one_tightly_set_caption_does_not_stop_paragraphs_from_joining(): void
    {
        $long = '這是一般段落的內文，寫得很長很長很長，一直寫到右邊界才換行';
        $rows = [];
        $top  = 100;
        foreach ([0, 1, 2] as $p) {
            // Lines 23 or 24 apart, as pdftohtml rounds them; 12 more between paragraphs.
            foreach (["第{$p}段{$long}", "接著{$long}", '段落的最後一行。'] as $i => $line) {
                $rows[] = [$top, 76, $line];
                $top   += $i % 2 ? 23 : 24;
            }
            $top += 12;
        }
        // A two-line caption set at 16.
        $rows[] = [$top, 76, '圖一說明：第一行'];
        $rows[] = [$top + 16, 76, '圖一說明：第二行'];

        $paragraphs = explode("\n\n", $this->read($this->page($rows))[0]);

        $this->assertCount(5, $paragraphs);
        $this->assertStringEndsWith('段落的最後一行。', $paragraphs[0]);
        $this->assertSame('圖一說明：第一行', $paragraphs[3]);
    }

    public function test_a_paragraph_set_at_one_and_a_half_lines_is_joined_like_the_others(): void
    {
        $long = '這是一般段落的內文，寫得很長很長很長，一直寫到右邊界才換行';
        $rows = [[100, 76, "第一段{$long}"], [121, 76, '第一段的最後一行。'],
                 [163, 76, "第二段{$long}"], [184, 76, '第二段的最後一行。'],
                 // Set at 1.5 lines: 32 apart.
                 [226, 76, "第三段{$long}"], [258, 76, "接著{$long}"], [290, 76, '第三段的最後一行。'],
                 [340, 76, "第四段{$long}"], [361, 76, '第四段的最後一行。']];

        $paragraphs = explode("\n\n", $this->read($this->page($rows))[0]);

        $this->assertCount(4, $paragraphs);
        $this->assertStringEndsWith('第三段的最後一行。', $paragraphs[2]);
    }

    public function test_paragraphs_whose_last_line_fills_the_width_stay_apart_at_a_paragraph_gap(): void
    {
        $long = '這是一般段落的內文，寫得很長很長很長，一直寫到右邊界才換行';
        // Lines 21 apart, paragraphs 37 apart (1.76 lines), every line full and unpunctuated.
        $rows = [[100, 76, "第一段{$long}"], [121, 76, "第一段{$long}"], [158, 76, "第二段{$long}"], [179, 76, "第二段{$long}"]];

        $this->assertCount(2, explode("\n\n", $this->read($this->page($rows))[0]));
    }

    public function test_a_single_wider_gap_is_between_paragraphs_whatever_the_last_line_ends_with(): void
    {
        $long = '這是一般段落的內文，寫得很長很長很長，一直寫到右邊界才換行';
        // Lines 21 apart, paragraphs 31 apart (Word's single spacing with 6pt after); the last lines
        // fill the width and end in a closing quote, a bracket, a letter.
        foreach (['」', '）', 'A'] as $end) {
            $rows = [[100, 76, "第一段{$long}"], [121, 76, "第一段{$long}{$end}"], [152, 76, "第二段{$long}"], [173, 76, "第二段{$long}{$end}"]];

            $this->assertCount(2, explode("\n\n", $this->read($this->page($rows))[0]), $end);
        }
    }

    public function test_a_two_line_paragraph_set_at_one_and_a_half_lines_stays_one(): void
    {
        $long = '這是一般段落的內文，寫得很長很長很長，一直寫到右邊界才換行';
        $rows = [[100, 76, "第一段{$long}"], [121, 76, '第一段的最後一行。'],
                 // Set at 1.5 lines: 32 apart, its second line the end of it.
                 [163, 76, "第二段{$long}"], [195, 76, '短句結尾。'],
                 [240, 76, "第三段{$long}"], [261, 76, '第三段的最後一行。']];

        $paragraphs = explode("\n\n", $this->read($this->page($rows))[0]);

        $this->assertCount(3, $paragraphs);
        $this->assertStringEndsWith('短句結尾。', $paragraphs[1]);
    }

    public function test_two_headings_one_under_the_other_stay_two_and_unnumbered_ones_rank_with_the_numbered(): void
    {
        $page = $this->page([
            [100, 76, '第一章 總則', 'bold'],
            [129, 76, '第一節 目的', 'bold'],
            [170, 76, '本手冊說明公司的規定。'],
            [220, 76, '前言', 'bold'],
            [260, 76, '這是前言。'],
            [300, 76, '第二章 請假', 'bold'],
            [340, 76, '請假需事先申請。'],
        ]);

        $text = $this->read($page)[0];

        $this->assertStringContainsString("# 第一章 總則\n\n## 第一節 目的", $text);
        $this->assertStringContainsString("\n# 前言\n", $text);
        $this->assertStringContainsString("\n# 第二章 請假\n", $text);
    }

    public function test_a_large_watermark_repeated_on_every_page_is_left_out(): void
    {
        $pages = [];
        foreach ([1, 2] as $n) {
            $pages[] = $this->page([
                [500, 200, '機密文件', 'title'],
                [200, 76, "第 {$n} 頁的內容，說明公司的規定。"],
            ]);
        }

        $this->assertSame(['第 1 頁的內容，說明公司的規定。', '第 2 頁的內容，說明公司的規定。'], $this->read(...$pages));
    }

    public function test_rotated_text_and_a_pale_watermark_on_a_single_page_are_left_out(): void
    {
        // As pdftohtml reports them: "機密文件" turned 45° is 255 wide where flat it would be 360;
        // "草稿 DRAFT" is set large in light grey, over a line of the text.
        $xml = '<?xml version="1.0" encoding="UTF-8"?><pdf2xml><page number="1" height="1262" width="892">'
            . '<fontspec id="0" size="17" family="ArialUnicodeMS" color="#000000"/>'
            . '<fontspec id="1" size="90" family="ArialUnicodeMS" color="#000000"/>'
            . '<fontspec id="2" size="81" family="ArialUnicodeMS" color="#d8d8d8"/>'
            . '<text top="168" left="108" width="462" height="15" font="0">本辦法適用於全體員工。</text>'
            . '<text top="693" left="319" width="255" height="84" font="1">機密文件</text>'
            . '<text top="754" left="225" width="454" height="76" font="2">草稿 DRAFT</text>'
            . '<text top="780" left="108" width="180" height="15" font="0">請假需事先申請。</text>'
            . '</page></pdf2xml>';

        $this->assertSame(["本辦法適用於全體員工。\n\n請假需事先申請。"], PdfLayoutReader::pages($xml));
    }

    public function test_a_large_white_cover_title_condensed_text_and_scaled_text_are_kept(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><pdf2xml><page number="1" height="1262" width="892">'
            . '<fontspec id="0" size="16" family="PingFangTC" color="#000000"/>'
            . '<fontspec id="1" size="42" family="PingFangTC" color="#ffffff"/>'
            . '<text top="80" left="76" width="252" height="50" font="1">年度營運報告</text>'
            // 0.89 of the characters side by side: -1pt spacing, or 90% scaling.
            . '<text top="300" left="76" width="114" height="20" font="0">表頭欄位名稱</text>'
            . '<text top="340" left="76" width="200" height="20" font="0">本報告說明今年的營運。</text>'
            . '</page></pdf2xml>';

        $text = PdfLayoutReader::pages($xml)[0];

        $this->assertStringContainsString('年度營運報告', $text);
        $this->assertStringContainsString('表頭欄位名稱', $text);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @param array<int, array{0: int, 1: int, 2: string, 3?: string}> $pieces  [top, left, text, style] */
    private function page(array $pieces): array
    {
        return $pieces;
    }

    /** @return string[] */
    private function read(array ...$pages): array
    {
        $fonts = [
            'body'  => ['id' => 0, 'size' => 16, 'family' => 'PingFangTC'],
            'bold'  => ['id' => 1, 'size' => 16, 'family' => 'PingFangTC-Semibold'],
            'title' => ['id' => 2, 'size' => 30, 'family' => 'PingFangTC-Semibold'],
        ];

        $xml = '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE pdf2xml SYSTEM "pdf2xml.dtd"><pdf2xml producer="poppler">';
        foreach ($pages as $n => $pieces) {
            $xml .= '<page number="' . ($n + 1) . '" position="absolute" top="0" left="0" height="1262" width="892">';
            if ($n === 0) {
                foreach ($fonts as $font) {
                    $xml .= "<fontspec id=\"{$font['id']}\" size=\"{$font['size']}\" family=\"{$font['family']}\" color=\"#000000\"/>";
                }
            }
            foreach ($pieces as $piece) {
                $font   = $fonts[$piece[3] ?? 'body'];
                $width  = (int) round(mb_strwidth($piece[2], 'UTF-8') * $font['size'] / 2);
                $height = $font['size'] + 5;
                $text   = htmlspecialchars($piece[2], ENT_XML1);
                $xml   .= "<text top=\"{$piece[0]}\" left=\"{$piece[1]}\" width=\"{$width}\" height=\"{$height}\" font=\"{$font['id']}\">"
                    . (($piece[3] ?? 'body') === 'body' ? $text : "<b>{$text}</b>") . '</text>';
            }
            $xml .= '</page>';
        }

        return PdfLayoutReader::pages($xml . '</pdf2xml>');
    }
}
