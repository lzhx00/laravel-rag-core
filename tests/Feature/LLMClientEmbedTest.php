<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\LLM\LLMClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Lzhx00\RagCore\Tests\TestCase;

class LLMClientEmbedTest extends TestCase
{
    public function test_embed_many_sends_one_request_and_keeps_the_order_of_the_texts(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['index' => 1, 'embedding' => [0.3, 0.4]],
            ['index' => 0, 'embedding' => [0.1, 0.2]],
        ]])]);

        $vectors = (new LLMClient())->embedMany(['第一段', '第二段']);

        $this->assertSame([[0.1, 0.2], [0.3, 0.4]], $vectors);
        Http::assertSentCount(1);
        Http::assertSent(fn(Request $request) => $request->data()['input'] === ['第一段', '第二段']);
    }

    public function test_embed_many_rejects_a_reply_with_the_wrong_number_of_vectors(): void
    {
        Http::fake(['*' => Http::response(['data' => [['index' => 0, 'embedding' => [0.1, 0.2]]]])]);

        $this->expectExceptionMessage('1 vectors for 2 texts');

        (new LLMClient())->embedMany(['第一段', '第二段']);
    }

    public function test_embed_many_with_nothing_to_embed_makes_no_request(): void
    {
        Http::fake();

        $this->assertSame([], (new LLMClient())->embedMany([]));
        Http::assertNothingSent();
    }
}
