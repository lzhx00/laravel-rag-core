<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\Exceptions\ServiceException;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * A streamed answer goes through curl directly, so Http::fake() cannot stand in for the model.
 * These tests talk to a small real server (tests/Fixtures/chat-server.php) on a spare local port.
 */
class StreamFailureTest extends TestCase
{
    private ?Process $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop(0);
        $this->server = null;

        parent::tearDown();
    }

    public function test_a_finished_stream_passes_the_text_on_and_says_why_it_ended(): void
    {
        $this->serve('ok');

        $text   = '';
        $reason = (new LLMClient())->stream($this->question(), [], function (string $delta) use (&$text) {
            $text .= $delta;
        });

        $this->assertSame('病假一年 30 天。', $text);
        $this->assertSame('stop', $reason);
    }

    public function test_a_model_that_connects_and_then_says_nothing_is_given_up_as_too_slow_not_as_unreachable(): void
    {
        $this->serve('silent');

        $message = $this->failure();

        $this->assertStringContainsString('sent nothing for more than 1 seconds (CHAT_TIMEOUT)', $message);
        $this->assertStringNotContainsString('Could not reach', $message);
    }

    public function test_an_answer_that_starts_and_then_hangs_is_given_up_the_same_way(): void
    {
        $this->serve('stalls');

        $text    = '';
        $message = $this->failure(function (string $delta) use (&$text) {
            $text .= $delta;
        });

        $this->assertSame('病假一年', $text);
        $this->assertStringContainsString('sent nothing for more than 1 seconds (CHAT_TIMEOUT)', $message);
    }

    public function test_an_error_answer_is_reported_with_its_status_and_the_models_own_words(): void
    {
        $this->serve('error');
        config(['rag.chat_model' => 'some-model']);

        $message = $this->failure();

        $this->assertStringContainsString('The chat model (some-model) answered HTTP 500', $message);
        $this->assertStringContainsString('model runner has unexpectedly stopped', $message);
        $this->assertStringNotContainsString('{"error"', $message);
    }

    public function test_an_error_sent_in_the_middle_of_the_stream_stops_it(): void
    {
        $this->serve('event-error');

        $this->assertStringContainsString('The chat model stopped with an error: out of memory', $this->failure());
    }

    public function test_a_stream_that_ends_without_saying_it_is_finished_is_not_taken_as_a_whole_answer(): void
    {
        $this->serve('cut');

        $this->assertStringContainsString('ended before the chat model said it was finished', $this->failure());
    }

    public function test_a_stream_cut_off_while_the_model_was_still_thinking_says_so(): void
    {
        $this->serve('thinks');

        $message = $this->failure();

        $this->assertStringContainsString('reached its length limit', $message);
        $this->assertStringContainsString('spent the tokens thinking', $message);
    }

    public function test_a_stream_that_only_thinks_says_so_instead_of_passing_as_an_empty_answer(): void
    {
        $this->serve('only-thinks');

        $this->assertStringContainsString('only thought and wrote no answer', $this->failure());
    }

    public function test_a_model_that_refuses_reasoning_effort_is_streamed_again_without_it(): void
    {
        $this->serve('cannot-think');
        config(['rag.chat_model' => 'stream-cannot-think']);

        $text   = '';
        $reason = (new LLMClient())->stream($this->question(), ['reasoning_effort' => 'low'], function (string $delta) use (&$text) {
            $text .= $delta;
        });

        $this->assertSame('病假一年 30 天。', $text);
        $this->assertSame('stop', $reason);
    }

    public function test_an_address_nothing_listens_on_names_the_setting(): void
    {
        $base = 'http://127.0.0.1:' . $this->sparePort() . '/v1';
        config(['rag.chat_base_url' => $base]);

        $message = $this->failure();

        $this->assertStringContainsString("Could not reach the chat model at {$base} (CHAT_BASE_URL)", $message);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** The message of the ServiceException the stream ends with. */
    private function failure(?callable $onDelta = null): string
    {
        try {
            (new LLMClient())->stream($this->question(), [], $onDelta ?? fn() => null);
        } catch (ServiceException $e) {
            return $e->getMessage();
        }

        $this->fail('The stream did not fail.');
    }

    private function question(): array
    {
        return [['role' => 'user', 'content' => '病假一年可以請幾天？']];
    }

    /** Start the stand-in model and point the package at the behaviour wanted. */
    private function serve(string $case): void
    {
        $port = $this->sparePort();

        $this->server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__) . '/Fixtures/chat-server.php']);
        $this->server->start();

        for ($tries = 0; $tries < 50; $tries++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);
                config(['rag.chat_base_url' => "http://127.0.0.1:{$port}/{$case}/v1", 'rag.chat_timeout' => 1]);

                return;
            }
            usleep(100_000);
        }

        $this->markTestSkipped('The stand-in chat server could not be started on a local port.');
    }

    private function sparePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
