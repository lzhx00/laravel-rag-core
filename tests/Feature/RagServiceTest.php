<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Rag\RagService;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Lzhx00\RagCore\Tests\TestCase;

class RagServiceTest extends TestCase
{
    private const PASSAGE = '知識庫段落內容';

    // ── <END> marker ──────────────────────────────────────────────────────────

    public function test_stream_strips_end_marker_split_across_deltas(): void
    {
        [$chunks] = $this->runStream([[['答案。', "\n<E", 'ND', ">\n"], 'stop']]);

        $text = $this->joinResponses($chunks);

        $this->assertStringNotContainsString('<', $text);
        $this->assertStringNotContainsString('END', $text);
        $this->assertSame('答案。', trim($text));
        $this->assertSame(['done' => true], end($chunks));
    }

    public function test_stream_strips_end_marker_inside_a_single_delta(): void
    {
        [$chunks] = $this->runStream([[['答案。<END>'], 'stop']]);

        $this->assertSame('答案。', trim($this->joinResponses($chunks)));
    }

    public function test_stream_keeps_text_that_only_looks_like_a_partial_marker(): void
    {
        [$chunks] = $this->runStream([[['a <', 'EM> b', ' x <'], 'stop']]);

        $this->assertSame('a <EM> b x <', $this->joinResponses($chunks));
    }

    public function test_query_returns_answer_without_end_marker(): void
    {
        [$answer] = $this->runQuery([["答案。\n<END>", 'stop']]);

        $this->assertSame('答案。', $answer);
    }

    #[DataProvider('markerVariants')]
    public function test_query_drops_other_ways_of_writing_the_end_marker(string $reply, string $expected): void
    {
        [$answer] = $this->runQuery([[$reply, 'stop']]);

        $this->assertSame($expected, $answer);
    }

    #[DataProvider('markerVariants')]
    public function test_stream_drops_other_ways_of_writing_the_end_marker(string $reply, string $expected): void
    {
        // One character per delta: the hardest case for holding a marker back.
        [$chunks] = $this->runStream([[mb_str_split($reply), 'stop']]);

        $this->assertSame($expected, trim($this->joinResponses($chunks)));
        $this->assertSame(['done' => true], end($chunks));
    }

    public static function markerVariants(): array
    {
        return [
            'round brackets'          => ["病假期間薪資折半發給。\n(END)", '病假期間薪資折半發給。'],
            'full-width brackets'     => ['答案。（END）', '答案。'],
            'square brackets'         => ["答案。\n\n[END]\n", '答案。'],
            'lenticular brackets'     => ['答案。【END】', '答案。'],
            'bare, on its own line'   => ["供料器卡料，停機後重新安裝。\nEND", '供料器卡料，停機後重新安裝。'],
            'bare with a full stop'   => ["答案。\nEND.", '答案。'],
            'lower case in brackets'  => ['答案。(end)', '答案。'],
            'two markers'             => ["答案。\n(END)\n<END>", '答案。'],
            'bold'                    => ["不得強行拉扯。\n\n**END**", '不得強行拉扯。'],
            'italic'                  => ['答案。 *END*', '答案。'],
            'inline code'             => ["答案。\n`END`", '答案。'],
            'bold around the marker'  => ["答案。\n**<END>**", '答案。'],
            'between dashes'          => ["病假最多能請 30 天。\n\n-END-", '病假最多能請 30 天。'],
            'between double dashes'   => ['答案。 --END--', '答案。'],
            'between equals signs'    => ["答案。\n== END ==", '答案。'],

            'END as the last word of a sentence stays' => ['流程會一直執行到 END', '流程會一直執行到 END'],
            'a marker followed by text stays'          => ['(END) 是結束標記', '(END) 是結束標記'],
            'ordinary English stays'                   => ['Read to the end of the list', 'Read to the end of the list'],
            'brackets that are not a marker stay'      => ['參考 (ENDPOINT) 與 [E]', '參考 (ENDPOINT) 與 [E]'],
            'bold text at the end stays'               => ['答案是 **14 天**', '答案是 **14 天**'],
            'a list item at the end stays'             => ["注意事項：\n* 每 90 天更換密碼", "注意事項：\n* 每 90 天更換密碼"],
            'a hyphenated word stays'                  => ['請參考 FRONT-END', '請參考 FRONT-END'],
        ];
    }

    public function test_an_answer_that_ends_with_a_marker_variant_is_not_continued(): void
    {
        [$answer, $requests] = $this->runQuery([["這個答案停在逗號，\n(END)", 'stop']]);

        $this->assertCount(1, $requests);
        $this->assertSame('這個答案停在逗號，', $answer);
    }

    // ── Auto-continue ─────────────────────────────────────────────────────────

    public function test_query_never_returns_a_blank_answer(): void
    {
        [$answer] = $this->runQuery([['<END>', 'stop']]);

        $this->assertStringStartsWith('文件中未提及此內容', $answer);
    }

    public function test_stream_never_ends_without_saying_anything(): void
    {
        [$chunks] = $this->runStream([[['<EN', 'D>'], 'stop']]);

        $this->assertStringStartsWith('文件中未提及此內容', $this->joinResponses($chunks));
        $this->assertSame(['done' => true], end($chunks));
    }

    public function test_stream_does_not_continue_a_finished_answer_that_lacks_the_end_marker(): void
    {
        [$chunks, $requests] = $this->runStream([[['這是一個完整的答案。'], 'stop']]);

        $this->assertCount(1, $requests);
        $this->assertSame('這是一個完整的答案。', $this->joinResponses($chunks));
    }

    public function test_stream_continues_when_the_token_limit_was_hit(): void
    {
        [$chunks, $requests] = $this->runStream([
            [['第一段還沒寫完'], 'length'],
            [['，第二段。<END>'], 'stop'],
        ]);

        $this->assertCount(2, $requests);
        $this->assertSame('第一段還沒寫完，第二段。', trim($this->joinResponses($chunks)));
    }

    public function test_stream_continues_a_short_answer_that_stops_mid_sentence(): void
    {
        [, $requests] = $this->runStream([
            [['答案包含：'], 'stop'],
            [['兩個重點。<END>'], 'stop'],
        ]);

        $this->assertCount(2, $requests);
    }

    public function test_stream_continuation_request_still_contains_the_retrieved_passages(): void
    {
        [, $requests] = $this->runStream([
            [['第一段還沒寫完'], 'length'],
            [['，第二段。<END>'], 'stop'],
        ]);

        $this->assertContinuationKeepsPassages($requests[0], $requests[1], '第一段還沒寫完');
    }

    public function test_query_does_not_continue_a_finished_answer_that_lacks_the_end_marker(): void
    {
        [$answer, $requests] = $this->runQuery([['這是一個完整的答案。', 'stop']]);

        $this->assertCount(1, $requests);
        $this->assertSame('這是一個完整的答案。', $answer);
    }

    public function test_query_continuation_request_still_contains_the_retrieved_passages(): void
    {
        [$answer, $requests] = $this->runQuery([
            ['第一段還沒寫完', 'length'],
            ['，第二段。<END>', 'stop'],
        ]);

        $this->assertSame('第一段還沒寫完，第二段。', $answer);
        $this->assertContinuationKeepsPassages($requests[0], $requests[1], '第一段還沒寫完');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function assertContinuationKeepsPassages(array $first, array $continuation, string $soFar): void
    {
        $this->assertSame($first, array_slice($continuation, 0, count($first)));
        $this->assertStringContainsString(self::PASSAGE, $continuation[count($first) - 1]['content']);

        $added = array_slice($continuation, count($first));
        $this->assertSame(['assistant', 'user'], array_column($added, 'role'));
        $this->assertSame($soFar, $added[0]['content']);
    }

    /**
     * @param array<int, array{0: string[], 1: string}> $rounds  [deltas, finish_reason] per LLM call
     * @return array{0: array, 1: array}  [chunks sent to the caller, messages of each LLM call]
     */
    private function runStream(array $rounds): array
    {
        $requests = [];

        $llm = $this->mockLlm();
        $llm->shouldReceive('stream')->times(count($rounds))->andReturnUsing(
            function (array $messages, array $options, callable $onDelta) use (&$rounds, &$requests) {
                $requests[] = $messages;
                [$deltas, $finish] = array_shift($rounds);
                foreach ($deltas as $d) $onDelta($d);
                return $finish;
            }
        );

        $chunks = [];
        $answer = (new RagService($llm, $this->mockVectorDb()))->stream('問題', 'c', function (string $text) use (&$chunks) {
            $chunks[] = ['response' => $text];
        });

        // The pieces handed out while streaming and the returned answer are the same text.
        $this->assertSame(trim($this->joinResponses($chunks)), $answer->text);
        $chunks[] = ['done' => true];

        return [$chunks, $requests];
    }

    /**
     * @param array<int, array{0: string, 1: string}> $rounds  [content, finish_reason] per LLM call
     * @return array{0: string, 1: array}  [answer, messages of each LLM call]
     */
    private function runQuery(array $rounds): array
    {
        $requests = [];

        $llm = $this->mockLlm();
        $llm->shouldReceive('complete')->times(count($rounds))->andReturnUsing(
            function (array $messages) use (&$rounds, &$requests) {
                $requests[] = $messages;
                [$content, $finish] = array_shift($rounds);
                return ['content' => $content, 'finish_reason' => $finish];
            }
        );

        $answer = (new RagService($llm, $this->mockVectorDb()))->query('問題', 'c');

        return [$answer->text, $requests];
    }

    private function joinResponses(array $chunks): string
    {
        return implode('', array_map(fn($c) => $c['response'] ?? '', $chunks));
    }

    private function mockLlm(): Mockery\MockInterface
    {
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('chat')->andReturn('{"keywords":[]}');
        $llm->shouldReceive('embed')->andReturn([0.1, 0.2]);
        $llm->shouldReceive('chatModel')->andReturn('test-model');
        $llm->shouldReceive('keywordModel')->andReturn('test-model');
        $llm->shouldReceive('keywordReasoningEffort')->andReturn('none');

        return $llm;
    }

    private function mockVectorDb(): Mockery\MockInterface
    {
        $result = [
            'documents' => [[self::PASSAGE]],
            'metadatas' => [[['title' => '測試文件']]],
            'scores'    => [[0.9]],
        ];

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true);
        $db->shouldReceive('getOrCreateCollection')->andReturn('cid');
        $db->shouldReceive('queryByKeywords')->andReturn($result);
        $db->shouldReceive('queryByVector')->andReturn($result);

        return $db;
    }
}
