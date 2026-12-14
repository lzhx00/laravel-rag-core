<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Rag\QueryOptions;
use Lzhx00\RagCore\Rag\RagAnswer;
use Lzhx00\RagCore\Rag\RagService;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Mockery;
use Lzhx00\RagCore\Tests\TestCase;

class RagRetrievalTest extends TestCase
{
    private const NOT_MENTIONED = '文件中未提及此內容';

    /** The keywords the last question was searched with. */
    private array $searchedKeywords = [];

    /** The filters surrounding passages were fetched with. */
    private array $fetched = [];

    /** What the last ask() returned, and the messages the chat model was sent. */
    private ?RagAnswer $answer = null;
    private array $messages = [];

    public function test_passages_with_equal_keyword_score_are_ordered_by_similarity(): void
    {
        [, $prompt] = $this->ask([['較不相關的段落', 0.2], ['最相關的段落', 0.9], ['次相關的段落', 0.6]]);

        $this->assertSame(
            ['最相關的段落', '次相關的段落', '較不相關的段落'],
            $this->passagesInOrder($prompt, ['最相關的段落', '次相關的段落', '較不相關的段落'])
        );
    }

    public function test_a_passage_containing_a_question_keyword_outranks_a_more_similar_one(): void
    {
        [, $prompt] = $this->ask(
            [['一般說明段落', 0.9], ['退貨流程段落', 0.4]],
            keywordsReply: '{"keywords":["退貨"]}',
            question: '退貨要怎麼辦理？',
        );

        $this->assertSame(['退貨流程段落', '一般說明段落'], $this->passagesInOrder($prompt, ['一般說明段落', '退貨流程段落']));
    }

    public function test_passages_without_the_questions_identifier_follow_the_ones_that_have_it(): void
    {
        // The part number is in a stock list that never mentions the machine's model.
        [, $prompt] = $this->ask(
            [['庫存表：吸嘴濾芯，料號 P-20417', 0.8], ['一般說明段落', 0.3], ['MX-4500 貼片機每日保養項目', 0.5]],
            question: 'MX-4500 的吸嘴濾芯料號是什麼？',
        );

        $this->assertSame(
            ['MX-4500 貼片機每日保養項目', '庫存表：吸嘴濾芯，料號 P-20417', '一般說明段落'],
            $this->passagesInOrder($prompt, ['庫存表：吸嘴濾芯，料號 P-20417', '一般說明段落', 'MX-4500 貼片機每日保養項目'])
        );
    }

    public function test_keywords_that_are_not_words_of_the_question_are_not_searched_for(): void
    {
        // A small model translates: "return", "procedure". Those match nothing in Chinese documents.
        $this->ask([['退貨流程段落', 0.4]], keywordsReply: '{"keywords":["return","退貨","procedure","辦理"]}', question: '退貨要怎麼辦理？');

        $this->assertSame(['退貨', '辦理'], $this->searchedKeywords);
    }

    public function test_keywords_are_asked_for_with_thinking_off_and_the_answer_is_left_to_the_setting(): void
    {
        $keywordOptions = null;
        $answerOptions  = null;

        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('chat')->andReturnUsing(function (array $messages, array $options) use (&$keywordOptions) {
            $keywordOptions = $options;
            return '{"keywords":[]}';
        });
        $llm->shouldReceive('complete')->andReturnUsing(function (array $messages, array $options) use (&$answerOptions) {
            $answerOptions = $options;
            return ['content' => '回答。<END>', 'finish_reason' => 'stop'];
        });
        $llm->shouldReceive('embed')->andReturn([0.1, 0.2]);
        $llm->shouldReceive('chatModel', 'keywordModel')->andReturn('test-model');
        $llm->shouldReceive('keywordReasoningEffort')->andReturn('none');

        (new RagService($llm, $this->mockVectorDb([['段落', 0.5]])))->query('問題', 'c');

        $this->assertSame('none', $keywordOptions['reasoning_effort']);
        $this->assertArrayNotHasKey('reasoning_effort', $answerOptions);
    }

    public function test_strict_and_creative_answers_may_calculate_from_the_passages_numbers(): void
    {
        foreach (['strict', 'creative'] as $mode) {
            $this->ask([['滿 5 年給 15 天，之後每滿 1 年加 1 天', 0.9]], ['mode' => $mode], question: '滿 7 年有幾天特休？');
            $system = $this->messages[0]['content'];

            $this->assertStringContainsString('計算', $system, $mode);
            $this->assertStringContainsString('算式', $system, $mode);
        }

        // Calculating only with stated rules: no inferring, no examples nobody asked for.
        $this->ask([['段落', 0.9]], ['mode' => 'strict']);
        $this->assertStringNotContainsString('推算', $this->messages[0]['content']);
        $this->assertStringContainsString('只能套用段落明確寫出的規則', $this->messages[0]['content']);
        $this->assertStringContainsString('不要自己舉例', $this->messages[0]['content']);
        $this->ask([['段落', 0.9]], ['mode' => 'creative']);
        $this->assertStringContainsString('不能把兩件不同的事當成同一件事', $this->messages[0]['content']);

        // Still no facts from outside the passages.
        $this->ask([['段落', 0.9]], ['mode' => 'strict']);
        $this->assertStringContainsString('不得加入段落和問題都沒有的事實或數字', $this->messages[0]['content']);
        $this->assertStringContainsString('問題裡給的數字', $this->messages[0]['content']);
    }

    public function test_passages_are_labelled_by_document_and_section_so_the_answer_cites_what_a_reader_can_see(): void
    {
        [, $prompt] = $this->ask([
            ['特休假：滿 1 年給 7 天。', 0.9, ['source_file' => '員工手冊.docx', 'section' => '第三章 請假規定']],
            ['住宿費上限 2,800 元。', 0.8, ['source_file' => '差旅辦法.pdf']],
        ]);

        $this->assertStringContainsString("### 出處：員工手冊.docx › 第三章 請假規定\n特休假：滿 1 年給 7 天。", $prompt);
        $this->assertStringContainsString("### 出處：差旅辦法.pdf\n住宿費上限 2,800 元。", $prompt);
        $this->assertDoesNotMatchRegularExpression('/段落\s*\d/u', $prompt);
        $this->assertStringContainsString('不要寫「段落 1」這類編號', $this->messages[0]['content']);
    }

    public function test_the_model_is_told_what_a_record_of_a_file_without_text_is_only_when_one_is_given(): void
    {
        [, $prompt] = $this->ask([["檔案：產品情境圖-客廳.jpg\n這個檔案沒有可讀取的文字內容。", 0.9, ['source_file' => '產品情境圖-客廳.jpg', 'chunk_type' => 'file']]]);
        $this->assertStringContainsString('請回答它的檔名', $prompt);

        [, $prompt] = $this->ask([['一般段落', 0.9]]);
        $this->assertStringNotContainsString('請回答它的檔名', $prompt);
    }

    public function test_an_answer_naming_a_file_without_text_counts_as_found_even_if_it_opens_with_a_refusal(): void
    {
        $record = [["檔案：產品情境圖-客廳.jpg\n這個檔案沒有可讀取的文字內容。", 0.9, ['source_file' => '產品情境圖-客廳.jpg', 'chunk_type' => 'file']]];

        $this->ask($record, reply: "文件中沒有提及此內容。\n\n檔案：產品情境圖-客廳.jpg，沒有文字內容。<END>");
        $this->assertTrue($this->answer->found);

        $this->ask($record, reply: '文件中沒有提及此內容。<END>');
        $this->assertFalse($this->answer->found);
    }

    public function test_with_keyword_search_off_only_similarity_decides(): void
    {
        config(['rag.keyword_search' => false]);

        [, $prompt] = $this->ask(
            [['庫存表：吸嘴濾芯，料號 P-20417', 0.8], ['MX-4500 貼片機每日保養項目', 0.5]],
            keywordsReply: '{"keywords":["MX-4500","吸嘴濾芯"]}',
            question: 'MX-4500 的吸嘴濾芯料號是什麼？',
        );

        // The passage naming the code no longer jumps ahead, and nothing was searched by keyword.
        $this->assertSame(
            ['庫存表：吸嘴濾芯，料號 P-20417', 'MX-4500 貼片機每日保養項目'],
            $this->passagesInOrder($prompt, ['MX-4500 貼片機每日保養項目', '庫存表：吸嘴濾芯，料號 P-20417'])
        );
        $this->assertSame([], $this->searchedKeywords);
    }

    public function test_no_more_passages_than_top_k_reach_the_model(): void
    {
        $hits = array_map(fn(int $i) => ["第{$i}名的段落", 1 - $i / 10], range(1, 8));

        [, $prompt] = $this->ask($hits, ['top_k' => 3]);

        $this->assertSame(3, substr_count($prompt, '### 出處：'));
        $this->assertStringContainsString('第3名的段落', $prompt);
        $this->assertStringNotContainsString('第4名的段落', $prompt);
    }

    public function test_top_k_comes_from_config_when_the_request_sets_none(): void
    {
        config(['rag.top_k' => 2]);
        $hits = array_map(fn(int $i) => ["第{$i}名的段落", 1 - $i / 10], range(1, 8));

        [, $prompt] = $this->ask($hits);

        $this->assertSame(2, substr_count($prompt, '### 出處：'));
    }

    // ── Small-to-big ──────────────────────────────────────────────────────────

    public function test_a_listing_question_gets_the_whole_short_document_in_order(): void
    {
        // Only the passage about sick leave ranks; the list needs the other two as well.
        [, $prompt] = $this->ask(
            [['病假：全年三十天。', 0.8, $this->placed('handbook.pdf', 1, 60)]],
            question: '有哪些假別？',
            stored: [
                ['事假：全年十四天。', $this->placed('handbook.pdf', 2, 60)],
                ['特別休假：每年七天。', $this->placed('handbook.pdf', 0, 60)],
                ['病假：全年三十天。', $this->placed('handbook.pdf', 1, 60)],
                ['文件：handbook.pdf\n章節：…', ['source_file' => 'handbook.pdf', 'chunk_type' => 'doc_outline']],
            ],
        );

        $this->assertStringContainsString("### 出處：handbook.pdf（全文）\n特別休假：每年七天。\n\n病假：全年三十天。\n\n事假：全年十四天。", $prompt);
        $this->assertSame(1, substr_count($prompt, '病假：全年三十天。'), 'the passage is not repeated after the document');
        $this->assertStringNotContainsString('章節：', $prompt);
        $this->assertSame([['source_file' => 'handbook.pdf']], $this->fetched);
    }

    public function test_a_long_document_gives_only_the_chapter_the_best_passage_is_in(): void
    {
        [, $prompt] = $this->ask(
            [['病假：全年三十天。', 0.8, $this->placed('handbook.pdf', 4, 90000, [2], '第二章 請假')], ['別份文件的段落', 0.5]],
            question: '有哪些假別？',
            stored: [
                ['特別休假：每年七天。', $this->placed('handbook.pdf', 3, 90000, [2])],
                ['病假：全年三十天。', $this->placed('handbook.pdf', 4, 90000, [2])],
            ],
        );

        $this->assertStringContainsString("### 出處：handbook.pdf › 第二章 請假（整節）\n特別休假：每年七天。\n\n病假：全年三十天。", $prompt);
        $this->assertStringContainsString('### 出處：doc.txt', $prompt);
        $this->assertSame([['source_file' => 'handbook.pdf', 'section_ids' => [2]]], $this->fetched);
    }

    public function test_an_ordinary_question_is_not_given_a_long_document(): void
    {
        // Three of the best passages are from one file, but 4,000 characters of it would bury the answer.
        $hits = array_map(fn(int $i) => ["第{$i}段", 1 - $i / 10, $this->placed('guide.md', $i, 4000)], range(0, 2));

        [, $prompt] = $this->ask($hits, question: '回焊爐的溫度是多少？', stored: [
            ['不該被取用', $this->placed('guide.md', 9, 4000, [2])],
            ['同一章但太長' . str_repeat('字', 2000), $this->placed('guide.md', 3, 4000)],
        ]);

        $this->assertStringNotContainsString('（全文）', $prompt);
        $this->assertStringNotContainsString('不該被取用', $prompt);
        $this->assertStringNotContainsString('同一章但太長', $prompt);
    }

    public function test_a_listing_question_in_a_long_chapter_gets_the_passages_around_the_best_one(): void
    {
        // A document with few headings: the chapter is 9,000 characters, far more than fits.
        config(['rag.max_context_chars' => 6000]);
        $passage = fn(int $i) => "第{$i}段：" . str_repeat('字', 296);
        $stored  = array_map(fn(int $i) => [$passage($i), $this->placed('deck.pdf', $i, 90000, [3], '第三章')], range(0, 29));

        [, $prompt] = $this->ask([[$passage(15), 0.8, $this->placed('deck.pdf', 15, 90000, [3], '第三章')]], question: '有哪些注意事項？', stored: $stored);

        $this->assertStringContainsString('### 出處：deck.pdf › 第三章（前後文）', $prompt);
        // 4,800 of the 6,000 characters: the best passage and seven on each side, in document order.
        $inPrompt = array_values(array_filter(range(0, 29), fn(int $i) => str_contains($prompt, "第{$i}段：")));
        $this->assertSame(range(8, 22), $inPrompt);
        $this->assertLessThan(mb_strpos($prompt, '第15段：'), mb_strpos($prompt, '第8段：'));
        $this->assertSame(1, substr_count($prompt, '第15段：'));
    }

    public function test_an_ordinary_question_gets_a_short_document_when_the_best_passages_agree_on_it(): void
    {
        $hits = array_map(fn(int $i) => ["第{$i}段", 1 - $i / 10, $this->placed('handbook.pdf', $i, 300)], range(0, 2));

        [, $prompt] = $this->ask($hits, question: '病假可以請幾天？', stored: array_map(fn(int $i) => ["第{$i}段", $this->placed('handbook.pdf', $i, 300)], range(0, 3)));

        $this->assertStringContainsString("handbook.pdf（全文）\n第0段\n\n第1段\n\n第2段\n\n第3段", $prompt);
    }

    public function test_passages_stored_without_their_order_are_used_as_they_are(): void
    {
        // Spreadsheet rows, and anything ingested before passages recorded their place.
        [, $prompt] = $this->ask([['庫存表第 12 列', 0.8]], question: '有哪些料號？');

        $this->assertStringContainsString('庫存表第 12 列', $prompt);
        $this->assertSame([], $this->fetched);
    }

    public function test_expansion_can_be_turned_off(): void
    {
        config(['rag.expand_context' => false]);

        [, $prompt] = $this->ask([['病假：全年三十天。', 0.8, $this->placed('handbook.pdf', 1, 60)]], question: '有哪些假別？');

        $this->assertStringNotContainsString('（全文）', $prompt);
        $this->assertSame([], $this->fetched);
    }

    public function test_everything_is_kept_when_no_threshold_is_set(): void
    {
        [, $prompt] = $this->ask([['幾乎無關的段落', 0.05]]);

        $this->assertStringContainsString('幾乎無關的段落', $prompt);
    }

    public function test_only_the_best_passages_that_fit_the_configured_budget_reach_the_model(): void
    {
        config(['rag.max_context_chars' => 120]);

        $best   = '最相關：' . str_repeat('甲', 60);
        $second = '次相關：' . str_repeat('乙', 60);

        [, $prompt] = $this->ask([[$second, 0.6], [$best, 0.9]]);

        $this->assertStringContainsString($best, $prompt);
        $this->assertStringNotContainsString($second, $prompt);
    }

    public function test_threshold_drops_passages_that_are_not_similar_enough(): void
    {
        [, $prompt] = $this->ask([['夠相關的段落', 0.8], ['不夠相關的段落', 0.3]], ['min_score' => 0.5]);

        $this->assertStringContainsString('夠相關的段落', $prompt);
        $this->assertStringNotContainsString('不夠相關的段落', $prompt);
    }

    public function test_threshold_keeps_a_passage_that_contains_a_question_keyword(): void
    {
        [, $prompt] = $this->ask([['退貨流程段落', 0.1]], ['min_score' => 0.5], keywordsReply: '{"keywords":["退貨"]}', question: '退貨要怎麼辦理？');

        $this->assertStringContainsString('退貨流程段落', $prompt);
    }

    public function test_threshold_comes_from_config_when_the_request_sets_none(): void
    {
        config(['rag.min_score' => 0.5]);

        [$answer, $prompt] = $this->ask([['不夠相關的段落', 0.3]]);

        $this->assertNull($prompt);
        $this->assertStringStartsWith(self::NOT_MENTIONED, $answer);
    }

    public function test_query_answers_not_mentioned_without_calling_the_model_when_nothing_qualifies(): void
    {
        [$answer, $prompt] = $this->ask([['不相關的段落甲', 0.3], ['不相關的段落乙', 0.2]], ['min_score' => 0.5]);

        $this->assertNull($prompt, 'the chat model should not be called');
        $this->assertStringStartsWith(self::NOT_MENTIONED, $answer);
    }

    public function test_stream_answers_not_mentioned_without_calling_the_model_when_nothing_qualifies(): void
    {
        $llm = $this->mockLlm('{"keywords":[]}');
        $llm->shouldNotReceive('stream');

        $pieces = [];
        $answer = (new RagService($llm, $this->mockVectorDb([['不相關的段落', 0.3]])))
            ->stream('問題', 'c', function (string $text) use (&$pieces) {
                $pieces[] = $text;
            }, ['min_score' => 0.5]);

        $this->assertStringStartsWith(self::NOT_MENTIONED, $pieces[0]);
        $this->assertFalse($answer->found);
        $this->assertSame([], $answer->sources);
    }

    // ── What comes back ───────────────────────────────────────────────────────

    public function test_the_answer_names_the_passages_the_model_was_given_best_first(): void
    {
        $this->ask([
            ['次相關的段落', 0.6, ['source_file' => 'sop.docx', 'section' => '二、每日保養', 'chunk_index' => 4, 'doc_chars' => 90000]],
            ['最相關的段落', 0.9, ['source_file' => 'handbook.pdf']],
        ]);

        $answer = $this->answer;
        $this->assertTrue($answer->found);
        $this->assertSame('回答。', $answer->text);
        $this->assertSame('回答。', (string) $answer);
        $this->assertSame(['handbook.pdf', 'sop.docx'], $answer->files());

        $this->assertSame('最相關的段落', $answer->sources[0]->text);
        $this->assertSame(0.9, $answer->sources[0]->similarity);
        $this->assertSame('passage', $answer->sources[0]->scope);
        $this->assertSame('二、每日保養', $answer->sources[1]->section);
        $this->assertSame(4, $answer->sources[1]->chunkIndex);
        $this->assertSame(['id', 'answer', 'found', 'sources'], array_keys($answer->toArray()));
    }

    public function test_passages_that_did_not_fit_in_the_prompt_are_not_listed_as_sources(): void
    {
        config(['rag.max_context_chars' => 120]);

        $this->ask([['次相關：' . str_repeat('乙', 60), 0.6], ['最相關：' . str_repeat('甲', 60), 0.9]]);

        $this->assertCount(1, $this->answer->sources);
        $this->assertStringStartsWith('最相關', $this->answer->sources[0]->text);
    }

    public function test_a_widened_source_says_how_it_was_widened(): void
    {
        $this->ask(
            [['病假：全年三十天。', 0.8, $this->placed('handbook.pdf', 1, 60)]],
            question: '有哪些假別？',
            stored: [['特別休假：每年七天。', $this->placed('handbook.pdf', 0, 60)], ['病假：全年三十天。', $this->placed('handbook.pdf', 1, 60)]],
        );

        $this->assertSame('document', $this->answer->sources[0]->scope);
        $this->assertSame("特別休假：每年七天。\n\n病假：全年三十天。", $this->answer->sources[0]->text);
    }

    public function test_a_reply_saying_the_documents_do_not_cover_it_is_not_counted_as_found(): void
    {
        $this->ask([['不相干的段落', 0.4]], reply: '文件中沒有提及此內容。<END>');

        $this->assertFalse($this->answer->found);
        $this->assertCount(1, $this->answer->sources, 'what the model was shown is still reported');
    }

    public function test_an_answer_that_ends_by_saying_nothing_else_is_mentioned_still_counts_as_found(): void
    {
        $this->ask([['手冊段落', 0.6]], reply: "根據提供的段落資料，員工手冊有以下三章：\n\n1. 第一章 請假規定\n2. 第二章 出差與費用報銷\n3. 第三章 資訊安全\n\n文件中沒有提及其他章節。<END>");
        $this->assertTrue($this->answer->found);

        $this->ask([['手冊段落', 0.6]], reply: '根據提供的段落資料，文件中沒有提及 MX-4500 的吸嘴濾芯料號。<END>');
        $this->assertFalse($this->answer->found);
    }

    public function test_earlier_turns_of_the_conversation_are_sent_with_the_question(): void
    {
        $this->ask([['病假：全年三十天。', 0.8]], history: [
            ['role' => 'user', 'content' => '病假可以請幾天？'],
            ['role' => 'assistant', 'content' => '全年三十天。<END>'],
        ]);

        $this->assertSame(['system', 'user', 'assistant', 'user'], array_column($this->messages, 'role'));
        $this->assertSame('全年三十天。', $this->messages[2]['content']);
    }

    // ── Options ───────────────────────────────────────────────────────────────

    public function test_a_misspelt_option_is_an_error_not_ignored(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/Unknown query option 'topk'.*top_k/");

        $this->ask([['段落', 0.5]], ['topk' => 3]);
    }

    public function test_an_unknown_mode_is_an_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/Unknown mode 'strickt'/");

        new QueryOptions(mode: 'strickt');
    }

    public function test_options_can_be_given_as_an_object_and_blank_values_mean_the_default(): void
    {
        $hits = array_map(fn(int $i) => ["第{$i}名的段落", 1 - $i / 10], range(1, 8));

        [, $prompt] = $this->ask($hits, new QueryOptions(topK: 3));
        $this->assertSame(3, substr_count($prompt, '### 出處：'));

        // What a form sends for a field left empty.
        [, $prompt] = $this->ask($hits, ['top_k' => null, 'min_score' => '']);
        $this->assertSame(8, substr_count($prompt, '### 出處：'));
    }

    /**
     * @param  array<int, array{0: string, 1: float}> $hits  [passage, similarity], in the order the DB returns them
     * @return array{0: string, 1: ?string}  [answer, prompt sent to the chat model or null if it was not called]
     */
    private function ask(
        array $hits,
        QueryOptions|array $options = [],
        string $keywordsReply = '{"keywords":[]}',
        string $question = '問題',
        array $stored = [],
        string $reply = '回答。<END>',
        array $history = [],
    ): array
    {
        $prompt = null;

        $llm = $this->mockLlm($keywordsReply);
        $llm->shouldReceive('complete')->andReturnUsing(function (array $messages) use (&$prompt, $reply) {
            $this->messages = $messages;
            $prompt = end($messages)['content'];
            return ['content' => $reply, 'finish_reason' => 'stop'];
        });

        $this->answer = (new RagService($llm, $this->mockVectorDb($hits, $stored)))->query($question, 'c', $options, $history);

        return [$this->answer->text, $prompt];
    }

    /** The given passages, in the order they appear in the prompt. */
    private function passagesInOrder(string $prompt, array $passages): array
    {
        usort($passages, fn($a, $b) => mb_strpos($prompt, $a) <=> mb_strpos($prompt, $b));

        return $passages;
    }

    private function mockLlm(string $keywordsReply): Mockery\MockInterface
    {
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('chat')->andReturn($keywordsReply);
        $llm->shouldReceive('embed')->andReturn([0.1, 0.2]);
        $llm->shouldReceive('chatModel')->andReturn('test-model');
        $llm->shouldReceive('keywordModel')->andReturn('test-model');
        $llm->shouldReceive('keywordReasoningEffort')->andReturn('none');

        return $llm;
    }

    /** Metadata of a passage that knows where it sits in its document. */
    private function placed(string $file, int $index, int $docChars, array $sections = [1], string $section = ''): array
    {
        return ['source_file' => $file, 'chunk_index' => $index, 'doc_chars' => $docChars, 'section_ids' => $sections, 'section' => $section];
    }

    /**
     * @param array<int, array{0: string, 1: float, 2?: array}> $hits    what the searches return
     * @param array<int, array{0: string, 1: array}>            $stored  what fetching a document or chapter returns
     */
    private function mockVectorDb(array $hits, array $stored = []): Mockery\MockInterface
    {
        $result = [
            'documents' => [array_column($hits, 0)],
            'metadatas' => [array_map(fn(array $hit) => $hit[2] ?? ['source_file' => 'doc.txt'], $hits)],
            'scores'    => [array_column($hits, 1)],
        ];

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true);
        $db->shouldReceive('getOrCreateCollection')->andReturn('cid');
        $db->shouldReceive('queryByVector')->andReturn($result);
        // In these tests the keyword search adds nothing to what the vector search returned.
        $db->shouldReceive('queryByKeywords')->andReturnUsing(function (string $cid, array $keywords) {
            $this->searchedKeywords = $keywords;

            return ['documents' => [[]], 'metadatas' => [[]], 'scores' => [[]]];
        });
        $db->shouldReceive('fetchByWhere')->andReturnUsing(function (string $cid, array $where) use ($stored) {
            $this->fetched[] = $where;

            $matches = function (array $meta) use ($where): bool {
                foreach ($where as $field => $wanted) {
                    $has = (array) ($meta[$field] ?? []);
                    if (array_intersect($has, (array) $wanted) === []) return false;
                }

                return true;
            };

            return array_values(array_map(
                fn(array $passage) => ['text' => $passage[0], 'metadata' => $passage[1]],
                array_filter($stored, fn(array $passage) => $matches($passage[1])),
            ));
        });

        return $db;
    }
}
