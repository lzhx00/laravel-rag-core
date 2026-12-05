<?php

namespace Lzhx00\RagCore\Tests\Unit;

use Lzhx00\RagCore\Ingest\HtmlToText;
use PHPUnit\Framework\TestCase;

class HtmlToTextTest extends TestCase
{
    public function test_style_rules_and_head_are_not_content(): void
    {
        $html = '<html><head><title>PHPWord</title><style>.Quote {color: #000000;}</style></head>'
            . '<body><style>p {margin: 0;}</style><p>正文內容</p><script>alert(1)</script></body></html>';

        $this->assertSame('正文內容', HtmlToText::convert($html));
    }

    public function test_headings_become_markdown_headings_of_the_same_depth(): void
    {
        $html = '<body><h0>文件標題</h0><p>說明</p><h1>第一節</h1><p>內文</p><h3>小節</h3></body>';

        $this->assertSame("# 文件標題\n\n說明\n\n## 第一節\n\n內文\n\n#### 小節", HtmlToText::convert($html));
    }

    public function test_each_table_row_is_one_line(): void
    {
        $html = "<p>前言</p>\n<table>\n<tr>\n<td>\n<p>代碼</p>\n</td>\n<td>\n<p>處理方式</p>\n</td>\n</tr>\n"
            . "<tr>\n<td>\n<p>E-101</p>\n</td>\n<td>\n<p>更換 <b>濾芯</b></p>\n</td>\n</tr>\n</table>\n<p>結語</p>";

        $this->assertSame("前言\n\n代碼 | 處理方式\nE-101 | 更換 濾芯\n\n結語", HtmlToText::convert($html));
    }

    public function test_entities_are_decoded_and_spacing_is_tidied(): void
    {
        $html = '<p>A &amp; B&nbsp;&nbsp; C</p><p></p><p></p><p>第二段<br/>換行</p>';

        $this->assertSame("A & B C\n\n第二段\n換行", HtmlToText::convert($html));
    }
}
