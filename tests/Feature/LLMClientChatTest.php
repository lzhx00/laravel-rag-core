<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Lzhx00\RagCore\Exceptions\ServiceException;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Tests\TestCase;

/** What a chat request carries, and what an empty reply is reported as. */
class LLMClientChatTest extends TestCase
{
    private array $sent = [];

    public function test_reasoning_effort_is_not_sent_unless_it_is_set(): void
    {
        $this->reply('答案');

        (new LLMClient())->chat($this->question());

        $this->assertArrayNotHasKey('reasoning_effort', $this->sent[0]);
    }

    public function test_the_configured_reasoning_effort_is_sent_and_a_call_can_override_or_drop_it(): void
    {
        config(['rag.chat_reasoning_effort' => 'low']);
        $this->reply('答案');
        $llm = new LLMClient();

        $llm->chat($this->question());
        $llm->chat($this->question(), ['reasoning_effort' => 'none']);
        $llm->chat($this->question(), ['reasoning_effort' => null]);

        $this->assertSame('low', $this->sent[0]['reasoning_effort']);
        $this->assertSame('none', $this->sent[1]['reasoning_effort']);
        $this->assertArrayNotHasKey('reasoning_effort', $this->sent[2]);
    }

    public function test_helper_calls_turn_thinking_off_by_default(): void
    {
        $this->assertSame('none', (new LLMClient())->keywordReasoningEffort());

        config(['rag.chat_keyword_reasoning_effort' => '']);
        $this->assertNull((new LLMClient())->keywordReasoningEffort());
    }

    public function test_extra_fields_are_sent_as_they_are_but_cannot_replace_the_messages(): void
    {
        $this->reply('答案');

        (new LLMClient())->chat($this->question(), ['extra' => ['top_p' => 0.9, 'messages' => [], 'stream' => true]]);

        $this->assertSame(0.9, $this->sent[0]['top_p']);
        $this->assertFalse($this->sent[0]['stream']);
        $this->assertCount(1, $this->sent[0]['messages']);
    }

    public function test_a_model_that_refuses_reasoning_effort_is_asked_again_without_it_and_not_sent_it_again(): void
    {
        config(['rag.chat_model' => 'cannot-think']);
        Http::fake(function (Request $request) {
            $this->sent[] = $request->data();

            return isset($request->data()['reasoning_effort'])
                ? Http::response(['error' => ['message' => '"cannot-think" does not support thinking']], 400)
                : Http::response(['choices' => [['message' => ['content' => '答案'], 'finish_reason' => 'stop']]]);
        });
        $llm = new LLMClient();

        $this->assertSame('答案', $llm->chat($this->question(), ['reasoning_effort' => 'low']));
        $this->assertSame('答案', $llm->chat($this->question(), ['reasoning_effort' => 'low']));

        $this->assertCount(3, $this->sent);
        $this->assertArrayHasKey('reasoning_effort', $this->sent[0]);
        $this->assertArrayNotHasKey('reasoning_effort', $this->sent[1]);
        $this->assertArrayNotHasKey('reasoning_effort', $this->sent[2]);
    }

    public function test_a_refused_value_is_remembered_not_the_parameter(): void
    {
        // gpt-5 refuses "none" but takes "low": the keyword calls must not cost the answers their setting.
        config(['rag.chat_model' => 'refuses-none']);
        Http::fake(function (Request $request) {
            $this->sent[] = $request->data();

            return ($request->data()['reasoning_effort'] ?? null) === 'none'
                ? Http::response(['error' => ['message' => "Unsupported value: 'reasoning_effort' does not support 'none'"]], 400)
                : Http::response(['choices' => [['message' => ['content' => '答案'], 'finish_reason' => 'stop']]]);
        });
        $llm = new LLMClient();

        $llm->chat($this->question(), ['reasoning_effort' => 'none']);
        $llm->chat($this->question(), ['reasoning_effort' => 'low']);

        $this->assertSame('low', end($this->sent)['reasoning_effort']);
    }

    public function test_other_errors_are_not_retried(): void
    {
        config(['rag.chat_model' => 'some-model']);
        Http::fake(function (Request $request) {
            $this->sent[] = $request->data();

            return Http::response(['error' => ['message' => 'model not found']], 404);
        });

        try {
            (new LLMClient())->chat($this->question(), ['reasoning_effort' => 'none']);
            $this->fail('no exception');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('answered HTTP 404: model not found', $e->getMessage());
        }

        $this->assertCount(1, $this->sent);
    }

    public function test_an_answer_cut_off_while_the_model_was_still_thinking_says_so(): void
    {
        config(['rag.chat_model' => 'thinker']);
        Http::fake(['*' => Http::response(['choices' => [[
            'message'       => ['content' => '', 'reasoning' => 'Okay, the user is asking'],
            'finish_reason' => 'length',
        ]]])]);

        try {
            (new LLMClient())->chat($this->question(), ['max_tokens' => 120]);
            $this->fail('no exception');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('The chat model (thinker) reached its length limit (max_tokens 120) before writing any answer', $e->getMessage());
            $this->assertStringContainsString('spent the tokens thinking', $e->getMessage());
        }
    }

    public function test_a_plain_empty_answer_is_reported_as_before(): void
    {
        config(['rag.chat_model' => 'quiet']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => ''], 'finish_reason' => 'stop']]])]);

        $this->expectExceptionMessage('The chat model (quiet) returned an empty answer.');

        (new LLMClient())->chat($this->question());
    }

    private function reply(string $text): void
    {
        Http::fake(function (Request $request) use ($text) {
            $this->sent[] = $request->data();

            return Http::response(['choices' => [['message' => ['content' => $text], 'finish_reason' => 'stop']]]);
        });
    }

    private function question(): array
    {
        return [['role' => 'user', 'content' => '病假一年可以請幾天？']];
    }
}
