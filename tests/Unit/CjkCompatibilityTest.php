<?php

namespace Lzhx00\RagCore\Tests\Unit;

use Lzhx00\RagCore\TextSplitter\CjkCompatibility;
use PHPUnit\Framework\TestCase;

class CjkCompatibilityTest extends TestCase
{
    public function test_radicals_and_ligatures_become_the_characters_they_look_like(): void
    {
        $this->assertSame('示範科技文件一、規格', CjkCompatibility::normalize('⽰範科技⽂件⼀、規格'));
        $this->assertSame('長官 民國 母親', CjkCompatibility::normalize('⻑官 ⺠國 ⺟親'));
        $this->assertSame('file', CjkCompatibility::normalize('ﬁle'));
    }

    public function test_full_width_punctuation_letters_and_digits_are_left_alone(): void
    {
        $this->assertSame('（全形），ＡＢＣ１２３　空格', CjkCompatibility::normalize('（全形），ＡＢＣ１２３　空格'));
    }
}
