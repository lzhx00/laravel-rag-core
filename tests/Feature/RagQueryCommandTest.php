<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\Rag\RagAnswer;
use Lzhx00\RagCore\Rag\RagService;
use Lzhx00\RagCore\Rag\RagSource;
use Lzhx00\RagCore\Tests\TestCase;

class RagQueryCommandTest extends TestCase
{
    public function test_the_answer_and_its_sources_are_printed(): void
    {
        $answer = new RagAnswer('全年三十天。', [
            new RagSource('handbook.pdf', '第一章 請假規定', '病假：全年以 30 天為限。', 'document', 0.71),
            new RagSource('sop.docx', '', '無關段落', 'passage', 0.33),
        ]);
        $this->mock(RagService::class)->shouldReceive('query')->once()
            ->with('病假幾天？', 'kb', ['mode' => 'strict', 'top_k' => '5', 'min_score' => null])
            ->andReturn($answer);

        $this->artisan('rag:query', ['question' => '病假幾天？', '--collection' => 'kb', '--top-k' => '5', '--no-stream' => true, '--sources' => true])
            ->expectsOutputToContain('全年三十天。')
            ->expectsOutputToContain('1. handbook.pdf › 第一章 請假規定 [document] (0.71)')
            ->expectsOutputToContain('2. sop.docx (0.33)')
            ->assertSuccessful();
    }

    public function test_a_failure_is_reported_as_an_error(): void
    {
        $this->mock(RagService::class)->shouldReceive('stream')->andThrow(new \RuntimeException('LLM chat failed: HTTP 500'));

        $this->artisan('rag:query', ['question' => '病假幾天？', '--collection' => 'kb'])
            ->expectsOutputToContain('LLM chat failed: HTTP 500')
            ->assertFailed();
    }
}
