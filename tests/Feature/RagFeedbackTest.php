<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\Models\RagQuery;
use Lzhx00\RagCore\Ingest\IngestService;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Rag\RagFeedback;
use Lzhx00\RagCore\Rag\RagService;
use Lzhx00\RagCore\Rag\VerifiedAnswers;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Lzhx00\RagCore\Tests\TestCase;

class RagFeedbackTest extends TestCase
{
    use RefreshDatabase;

    /** Points written to and removed from the vector DB, by collection. */
    private array $added   = [];
    private array $deleted = [];

    /** What a search of the confirmed questions returns: [query id, similarity]. */
    private array $similar = [];

    /** The last prompt sent to the chat model. */
    private ?string $prompt = null;

    // ── Recording ─────────────────────────────────────────────────────────────

    public function test_every_question_is_recorded_and_the_answer_carries_its_id(): void
    {
        $answer = $this->rag()->query('病假可以請幾天？', 'kb', ['top_k' => 5]);

        $row = RagQuery::sole();
        $this->assertSame($row->id, $answer->id);
        $this->assertSame('病假可以請幾天？', $row->question);
        $this->assertSame('全年三十天。', $row->answer);
        $this->assertTrue($row->found);
        $this->assertSame('kb', $row->collection);
        $this->assertSame(['top_k' => 5], $row->options);
        $this->assertSame(['handbook.pdf'], $row->source_files);
        $this->assertSame('handbook.pdf', $row->sources[0]['file']);
        $this->assertArrayNotHasKey('text', $row->sources[0], 'passage text is not copied into the log');
        $this->assertNull($row->verdict);
    }

    public function test_a_streamed_answer_is_recorded_too(): void
    {
        $answer = $this->rag()->stream('病假可以請幾天？', 'kb', fn(string $text) => null);

        $this->assertSame('全年三十天。', RagQuery::findOrFail($answer->id)->answer);
    }

    public function test_recording_can_be_turned_off_for_one_question_or_altogether(): void
    {
        $this->assertNull($this->rag()->query('病假可以請幾天？', 'kb', ['log' => false])->id);

        config(['rag.log_queries' => false]);
        $this->assertNull($this->rag()->query('病假可以請幾天？', 'kb')->id);

        $this->assertSame(0, RagQuery::count());
    }

    public function test_the_answer_still_comes_back_when_the_table_is_missing(): void
    {
        Schema::drop('rag_queries');

        $answer = $this->rag()->query('病假可以請幾天？', 'kb');

        $this->assertSame('全年三十天。', $answer->text);
        $this->assertNull($answer->id);
    }

    // ── Feedback ──────────────────────────────────────────────────────────────

    public function test_an_answer_marked_correct_becomes_findable_by_its_question(): void
    {
        $id = $this->rag()->query('病假可以請幾天？', 'kb')->id;

        $row = $this->feedback()->markCorrect($id, 'reviewed by HR');

        $this->assertSame('correct', $row->verdict);
        $this->assertSame('reviewed by HR', $row->note);
        $this->assertNotNull($row->judged_at);
        $this->assertSame('病假可以請幾天？', $this->added['kb__verified'][0]['text']);
        $this->assertSame($id, $this->added['kb__verified'][0]['id']);
        $this->assertSame(['query_id' => $id, 'source_files' => ['handbook.pdf']], $this->added['kb__verified'][0]['metadata']);
    }

    public function test_a_correction_replaces_the_answer_that_is_reused(): void
    {
        $id = $this->rag()->query('病假可以請幾天？', 'kb')->id;

        $row = $this->feedback()->correct($id, ' 全年三十天，超過三天要附診斷證明。 ');

        $this->assertSame('corrected', $row->verdict);
        $this->assertSame('全年三十天。', $row->answer, 'what the model said is kept');
        $this->assertSame('全年三十天，超過三天要附診斷證明。', $row->verifiedAnswer());
        $this->assertCount(1, $this->added['kb__verified']);
    }

    public function test_an_answer_marked_wrong_is_never_reused(): void
    {
        $id = $this->rag()->query('病假可以請幾天？', 'kb')->id;

        $this->feedback()->markWrong($id);
        $this->assertSame([], $this->added, 'nothing was stored');
        $this->assertSame([], $this->deleted, 'and there was nothing to remove');

        // Marked correct by mistake, then wrong: it is taken out again.
        $this->feedback()->markCorrect($id);
        $this->feedback()->markWrong($id);

        $this->assertSame([['query_id' => $id]], $this->deleted['kb__verified']);
        $this->assertFalse(RagQuery::find($id)->isVerified());
    }

    public function test_feedback_can_be_taken_back(): void
    {
        $id = $this->rag()->query('病假可以請幾天？', 'kb')->id;
        $this->feedback()->markCorrect($id);

        $row = $this->feedback()->retract($id);

        $this->assertNull($row->verdict);
        $this->assertNull($row->judged_at);
        $this->assertSame([['query_id' => $id]], $this->deleted['kb__verified']);
    }

    public function test_an_answer_can_be_confirmed_under_a_better_question_than_the_one_asked(): void
    {
        // A follow-up rewritten badly: confirmed under it, the answer would never be found again.
        $id = $this->rag()->query('滿 1 年給 7 天，滿 3 年給 14 天，滿 7 年是幾天？', 'kb')->id;

        $row = $this->feedback()->markCorrect($id, null, ' 特休假滿 7 年有幾天？ ');

        $this->assertSame('特休假滿 7 年有幾天？', $row->verified_question);
        $this->assertSame('特休假滿 7 年有幾天？', $row->verifiedQuestion());
        $this->assertSame('滿 1 年給 7 天，滿 3 年給 14 天，滿 7 年是幾天？', $row->question, 'what was asked is kept');
        $this->assertSame('特休假滿 7 年有幾天？', $this->added['kb__verified'][0]['text']);

        // And it is what the next question is shown.
        $this->similar = [[$id, 0.95]];
        $this->rag()->query('工作滿七年特休有幾天', 'kb');
        $this->assertStringContainsString("問：特休假滿 7 年有幾天？\n答：全年三十天。", $this->prompt);
    }

    public function test_a_correction_takes_a_question_too_and_judging_again_without_one_goes_back_to_the_asked_question(): void
    {
        $id = $this->rag()->query('那要多久？', 'kb')->id;

        $this->feedback()->correct($id, '試用期三個月。', null, '新進人員試用期多久？');
        $this->assertSame('新進人員試用期多久？', $this->added['kb__verified'][0]['text']);

        $row = $this->feedback()->markCorrect($id);
        $this->assertNull($row->verified_question);
        $this->assertSame('那要多久？', $this->added['kb__verified'][1]['text']);

        $this->feedback()->markCorrect($id, null, '新進人員試用期多久？');
        $this->assertNull($this->feedback()->markWrong($id)->verified_question, 'a wrong answer is found by nothing');
    }

    public function test_feedback_without_a_question_still_works_before_the_new_column_is_migrated(): void
    {
        $id = $this->rag()->query('病假可以請幾天？', 'kb')->id;
        Schema::table('rag_queries', fn($table) => $table->dropColumn('verified_question'));

        $this->assertSame('correct', $this->feedback()->markCorrect($id)->verdict);
        $this->assertSame('病假可以請幾天？', $this->added['kb__verified'][0]['text']);
    }

    public function test_feedback_on_an_unknown_id_or_with_an_empty_correction_is_an_error(): void
    {
        try {
            $this->feedback()->markCorrect(999);
            $this->fail('expected an error');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('no recorded answer with id 999', $e->getMessage());
        }

        $id = $this->rag()->query('病假可以請幾天？', 'kb')->id;
        $this->expectExceptionMessageMatches('/corrected answer is empty/');
        $this->feedback()->correct($id, '   ');
    }

    // ── Reuse ─────────────────────────────────────────────────────────────────

    public function test_a_similar_question_is_given_the_confirmed_answer_first(): void
    {
        $id = $this->confirmed('病假一年可以請幾天？', '全年以三十天為限。');
        $this->similar = [[$id, 0.92]];

        $answer = $this->rag()->query('病假最多能請幾天', 'kb');

        $this->assertStringStartsWith('以下是先前經人工確認正確的問答', $this->prompt);
        $this->assertStringContainsString("問：病假一年可以請幾天？\n答：全年以三十天為限。", $this->prompt);
        $this->assertLessThan(mb_strpos($this->prompt, '以下是來自知識庫的段落資料'), mb_strpos($this->prompt, '問：病假一年可以請幾天？'));

        $this->assertSame('verified_answer', $answer->sources[0]->scope);
        $this->assertSame(['query_id' => $id], $answer->sources[0]->metadata);
        $this->assertSame('passage', $answer->sources[1]->scope);
        $this->assertSame(['handbook.pdf'], RagQuery::find($answer->id)->source_files, 'only documents count as source files');
    }

    public function test_a_question_that_is_not_close_enough_gets_no_confirmed_answer(): void
    {
        $id = $this->confirmed('病假一年可以請幾天？', '全年以三十天為限。');
        $this->similar = [[$id, 0.81]];   // "病假期間薪水怎麼算？" scored 0.81 against it

        $this->rag()->query('病假期間薪水怎麼算？', 'kb');

        $this->assertStringNotContainsString('人工確認', $this->prompt);
    }

    public function test_a_rewording_that_scores_0_84_is_close_enough_by_default(): void
    {
        $id = $this->confirmed('E-03 是什麼問題，要怎麼處理？', '風扇馬達異常，關機十分鐘後重開。');

        $this->similar = [[$id, 0.837]];   // "螢幕出現 E-03 怎麼辦" with bge-m3
        $this->rag()->query('螢幕出現 E-03 怎麼辦', 'kb');
        $this->assertStringNotContainsString('人工確認', $this->prompt);

        $this->similar = [[$id, 0.841]];   // "E-03 代表什麼？"
        $this->rag()->query('E-03 代表什麼？', 'kb');
        $this->assertStringContainsString('答：風扇馬達異常', $this->prompt);
    }

    public function test_questions_naming_different_codes_are_different_questions(): void
    {
        $id = $this->confirmed('E-101 故障碼要怎麼處理？', '更換吸嘴濾芯。');
        $this->similar = [[$id, 0.95]];

        $this->rag()->query('E-205 故障碼要怎麼處理？', 'kb');
        $this->assertStringNotContainsString('人工確認', $this->prompt);

        $this->rag()->query('e-101 這個故障碼怎麼處理', 'kb');
        $this->assertStringContainsString('答：更換吸嘴濾芯。', $this->prompt);
    }

    public function test_questions_naming_different_numbers_are_different_questions(): void
    {
        $id = $this->confirmed('特休假滿 7 年有幾天？', '17 天。');
        $this->similar = [[$id, 0.896]];   // what "特休假滿 8 年有幾天？" scored against it with bge-m3

        foreach (['特休假滿 8 年有幾天？', '特休假滿 6 年有幾天？', '特休假有幾天？'] as $question) {
            $this->rag()->query($question, 'kb');
            $this->assertStringNotContainsString('人工確認', $this->prompt, $question);
        }

        // The same number written another way is the same question.
        foreach (['工作滿七年可以休幾天特休？', '我到職 7 年了，特休幾天？'] as $question) {
            $this->rag()->query($question, 'kb');
            $this->assertStringContainsString('答：17 天。', $this->prompt, $question);
        }
    }

    public function test_numbers_written_in_han_numerals_are_read_as_values(): void
    {
        $same = fn(string $a, string $b) => VerifiedAnswers::sameSpecifics($a, $b);

        $this->assertFalse($same('二〇一六年的規定', '二〇二六年的規定'));
        $this->assertTrue($same('二〇二六年的規定', '2026 年的規定'));
        $this->assertFalse($same('獎金十萬元', '獎金二十萬元'));
        $this->assertTrue($same('三百五十元', '三百五元'));
        $this->assertTrue($same('三百零五元', '305 元'));
        $this->assertTrue($same('滿一年有幾天', '滿1年有幾天'));
        $this->assertTrue($same('病假一年可以請幾天？', '病假最多能請幾天'));
        $this->assertTrue($same('預算10萬元能買幾台', '預算十萬元能買幾台'));
        $this->assertTrue($same('萬一天氣不好怎麼辦', '天氣不好怎麼辦'));
    }

    public function test_feedback_works_for_a_strict_model_before_the_new_column_is_migrated(): void
    {
        $id = $this->rag()->query('病假可以請幾天？', 'kb')->id;
        Schema::table('rag_queries', fn($table) => $table->dropColumn('verified_question'));
        RagQuery::shouldBeStrict();

        try {
            $this->assertSame('correct', $this->feedback()->markCorrect($id)->verdict);
            $this->assertSame('病假可以請幾天？', RagQuery::find($id)->verifiedQuestion());
        } finally {
            RagQuery::shouldBeStrict(false);
        }
    }

    public function test_a_confirmed_answer_alone_is_enough_to_answer_from(): void
    {
        $id = $this->confirmed('病假一年可以請幾天？', '全年以三十天為限。');
        $this->similar = [[$id, 0.92]];

        $answer = $this->rag(passages: [])->query('病假最多能請幾天', 'kb');

        $this->assertTrue($answer->found);
        $this->assertStringNotContainsString('以下是來自知識庫的段落資料', $this->prompt);
    }

    public function test_confirmed_answers_can_be_left_out(): void
    {
        $id = $this->confirmed('病假一年可以請幾天？', '全年以三十天為限。');
        $this->similar = [[$id, 0.99]];

        $this->rag()->query('病假一年可以請幾天？', 'kb', ['use_verified' => false]);
        $this->assertStringNotContainsString('人工確認', $this->prompt);

        config(['rag.verified_answers' => false]);
        $this->rag()->query('病假一年可以請幾天？', 'kb');
        $this->assertStringNotContainsString('人工確認', $this->prompt);
    }

    public function test_services_taken_from_the_container_use_confirmed_answers(): void
    {
        // The way a host project gets them. Built by hand, as in the other tests, they would work
        // even if the container left the confirmed answers out.
        $this->app->instance(VectorDbInterface::class, $this->db(replaces: 2));
        $this->app->instance(LLMClient::class, $this->llm());
        $id = $this->confirmed('病假一年可以請幾天？', '全年以三十天為限。', ['handbook.txt']);
        $this->similar = [[$id, 0.92]];

        $answer = $this->app->make(RagService::class)->query('病假最多能請幾天', 'kb');
        $this->assertSame('verified_answer', $answer->sources[0]->scope);

        $path = base_path('storage/framework/testing/handbook.txt');
        File::put($path, '這是一份用來測試重複入庫的文件內容，長度足夠成為一個段落。');
        $this->app->make(IngestService::class)->ingestFile($path, 'kb');
        File::delete($path);

        $this->assertFalse(RagQuery::find($id)->isVerified());
    }

    // ── Going stale ───────────────────────────────────────────────────────────

    public function test_replacing_a_document_makes_the_answers_drawn_from_it_stale(): void
    {
        $fromHandbook = $this->confirmed('病假一年可以請幾天？', '三十天。', ['handbook.pdf']);
        $fromSop      = $this->confirmed('每日保養有哪些項目？', '擦拭吸嘴。', ['sop.docx']);

        $path = base_path('storage/framework/testing/handbook.txt');
        File::put($path, '這是一份用來測試重複入庫的文件內容，長度足夠成為一個段落。');
        $this->ingest(replaces: 3)->ingestFile($path, 'kb', 'handbook.pdf.txt');
        $this->assertTrue(RagQuery::find($fromHandbook)->isVerified(), 'a different document was replaced');

        $this->ingest(replaces: 3)->ingestFile($path, 'kb', 'handbook.txt');
        $this->assertTrue(RagQuery::find($fromHandbook)->isVerified());

        RagQuery::find($fromHandbook)->update(['source_files' => ['handbook.txt']]);
        $this->ingest(replaces: 3)->ingestFile($path, 'kb', 'handbook.txt');
        File::delete($path);

        $this->assertFalse(RagQuery::find($fromHandbook)->isVerified());
        $this->assertNotNull(RagQuery::find($fromHandbook)->stale_at);
        $this->assertSame('correct', RagQuery::find($fromHandbook)->verdict, 'the verdict is kept so the answer can be checked again');
        $this->assertSame([['query_id' => $fromHandbook]], $this->deleted['kb__verified']);
        $this->assertTrue(RagQuery::find($fromSop)->isVerified());
    }

    public function test_a_first_ingest_makes_nothing_stale(): void
    {
        $id = $this->confirmed('病假一年可以請幾天？', '三十天。', ['handbook.txt']);

        $path = base_path('storage/framework/testing/handbook.txt');
        File::put($path, '這是一份用來測試重複入庫的文件內容，長度足夠成為一個段落。');
        $this->ingest(replaces: 0)->ingestFile($path, 'kb');
        File::delete($path);

        $this->assertTrue(RagQuery::find($id)->isVerified());
    }

    public function test_removing_a_document_or_clearing_the_collection_makes_answers_stale(): void
    {
        $handbook = $this->confirmed('病假一年可以請幾天？', '三十天。', ['handbook.pdf']);
        $sop      = $this->confirmed('每日保養有哪些項目？', '擦拭吸嘴。', ['sop.docx']);
        $other    = $this->confirmed('別的知識庫的問題', '答案。', ['x.pdf'], collection: 'other');

        $this->ingest(replaces: 4)->removeDocument('handbook.pdf', 'kb');
        $this->assertFalse(RagQuery::find($handbook)->isVerified());
        $this->assertTrue(RagQuery::find($sop)->isVerified());

        $this->ingest()->clearCollection('kb');
        $this->assertFalse(RagQuery::find($sop)->isVerified());
        $this->assertTrue(RagQuery::find($other)->isVerified(), 'another collection is not touched');
    }

    public function test_answers_are_marked_stale_even_when_their_vectors_cannot_be_removed(): void
    {
        $first  = $this->confirmed('病假一年可以請幾天？', '三十天。', ['handbook.pdf']);
        $second = $this->confirmed('病假要附什麼證明？', '醫師證明。', ['handbook.pdf']);

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andThrow(new \RuntimeException('vector DB down'));

        $marked = (new VerifiedAnswers($this->llm(), $db))->invalidate('kb', 'handbook.pdf');

        $this->assertSame(2, $marked);
        $this->assertFalse(RagQuery::find($first)->isVerified());
        $this->assertFalse(RagQuery::find($second)->isVerified());
    }

    public function test_marking_stale_without_the_table_is_nothing_to_do(): void
    {
        Schema::drop('rag_queries');

        $this->assertSame(0, (new VerifiedAnswers($this->llm(), $this->db()))->invalidate('kb', 'handbook.pdf'));
    }

    public function test_an_answer_is_not_marked_confirmed_when_its_question_cannot_be_stored(): void
    {
        $id = RagQuery::create(['collection' => 'kb', 'question' => '病假幾天？', 'answer' => '三十天。', 'found' => true, 'mode' => 'strict'])->id;

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('getOrCreateCollection')->andThrow(new \RuntimeException('vector DB down'));

        try {
            (new RagFeedback(new VerifiedAnswers($this->llm(), $db)))->markCorrect($id);
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('vector DB down', $e->getMessage());
        }

        $this->assertNull(RagQuery::find($id)->verdict, 'the record is as it was, so the feedback can simply be given again');
    }

    public function test_feedback_that_withdraws_a_confirmation_is_saved_even_when_the_vector_cannot_be_removed(): void
    {
        $id = $this->confirmed('病假一年可以請幾天？', '三十天。');

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andThrow(new \RuntimeException('vector DB down'));

        (new RagFeedback(new VerifiedAnswers($this->llm(), $db)))->markWrong($id);

        $this->assertSame(RagQuery::WRONG, RagQuery::find($id)->verdict);
        $this->assertFalse(RagQuery::find($id)->isVerified());
    }

    public function test_judging_a_stale_answer_again_makes_it_usable_again(): void
    {
        $id = $this->confirmed('病假一年可以請幾天？', '三十天。', ['handbook.pdf']);
        RagQuery::find($id)->update(['stale_at' => now()]);

        $this->feedback()->markCorrect($id);

        $this->assertTrue(RagQuery::find($id)->isVerified());
        $this->assertSame($id, $this->added['kb__verified'][0]['id']);
    }

    // ── Commands ──────────────────────────────────────────────────────────────

    public function test_the_feedback_command(): void
    {
        $id = $this->confirmed('病假一年可以請幾天？', '三十天。');
        $this->app->instance(VectorDbInterface::class, $this->db());
        $this->app->instance(LLMClient::class, $this->llm());

        $this->artisan('rag:feedback', ['id' => $id, '--answer' => '全年三十天。', '--note' => 'HR'])
            ->expectsOutputToContain("#{$id} is now corrected")
            ->assertSuccessful();
        $this->assertSame('全年三十天。', RagQuery::find($id)->verifiedAnswer());

        $this->artisan('rag:feedback', ['id' => $id, '--correct' => true, '--question' => '病假一年最多幾天？'])
            ->expectsOutputToContain('found by: 病假一年最多幾天？')
            ->assertSuccessful();
        $this->assertSame('病假一年最多幾天？', RagQuery::find($id)->verifiedQuestion());

        $this->artisan('rag:feedback', ['id' => $id])->expectsOutputToContain('exactly one of')->assertFailed();
        $this->artisan('rag:feedback', ['id' => 999, '--wrong' => true])->expectsOutputToContain('no recorded answer with id 999')->assertFailed();
    }

    public function test_eval_checks_answers_against_expected_text_from_a_file(): void
    {
        $this->app->instance(VectorDbInterface::class, $this->db());
        $this->app->instance(LLMClient::class, $this->llm());

        $file = base_path('storage/framework/testing/questions.json');
        File::put($file, json_encode([
            ['question' => '病假可以請幾天？', 'expect' => ['三十 天']],
            ['question' => '特休有幾天？', 'expect' => ['三十', '七天']],
        ], JSON_UNESCAPED_UNICODE));

        $this->artisan('rag:eval', ['--collection' => 'kb', '--file' => $file])
            ->expectsOutputToContain('✓ 病假可以請幾天？')
            ->expectsOutputToContain('✗ 特休有幾天？')
            ->expectsOutputToContain('missing: 七天')
            ->expectsOutputToContain('Passed: 1/2')
            ->assertFailed();

        File::delete($file);
        $this->assertSame(0, RagQuery::count(), 'evaluation runs are not recorded');
    }

    public function test_eval_fails_an_answer_that_contains_what_it_must_not(): void
    {
        $this->app->instance(VectorDbInterface::class, $this->db());
        $this->app->instance(LLMClient::class, $this->llm());

        $file = base_path('storage/framework/testing/questions.json');
        File::put($file, json_encode([
            // The answer is "全年三十天。": right, but it says "全年", which this case forbids.
            ['question' => '病假可以請幾天？', 'expect' => ['三十'], 'not' => ['全年']],
            ['question' => '病假可以請幾天？', 'expect' => ['三十'], 'not' => ['例如']],
        ], JSON_UNESCAPED_UNICODE));

        $this->artisan('rag:eval', ['--collection' => 'kb', '--file' => $file])
            ->expectsOutputToContain('contains what it must not: 全年')
            ->expectsOutputToContain('Passed: 1/2')
            ->assertFailed();

        // An empty entry would be in every answer.
        File::put($file, json_encode([['question' => '病假可以請幾天？', 'expect' => ['三十'], 'not' => ['']]], JSON_UNESCAPED_UNICODE));
        $this->artisan('rag:eval', ['--collection' => 'kb', '--file' => $file])
            ->expectsOutputToContain('empty or non-text entry in "not"')
            ->assertFailed();

        File::delete($file);
    }

    public function test_eval_handles_questions_the_documents_do_not_answer_and_writes_its_results(): void
    {
        $this->app->instance(VectorDbInterface::class, $this->db(passages: []));
        $this->app->instance(LLMClient::class, $this->llm());

        $file   = base_path('storage/framework/testing/questions.json');
        $output = base_path('storage/framework/testing/results.json');
        File::put($file, json_encode([
            // Nothing is retrieved, so the system says the documents do not cover it: right for the first, wrong for the second.
            ['id' => 1, 'type' => 'unanswerable', 'question' => '公司有提供停車位嗎？', 'expect' => [], 'found' => false],
            ['id' => 2, 'type' => 'fact', 'question' => '病假可以請幾天？', 'expect' => ['三十']],
        ], JSON_UNESCAPED_UNICODE));

        $this->artisan('rag:eval', ['--collection' => 'kb', '--file' => $file, '--output' => $output])
            ->expectsOutputToContain('✓ 公司有提供停車位嗎？')
            ->expectsOutputToContain('✗ 病假可以請幾天？')
            ->expectsOutputToContain('unanswerable   1/1')
            ->expectsOutputToContain('fact           0/1')
            ->assertFailed();

        $results = json_decode(File::get($output), true);
        $this->assertSame([true, false], array_column($results, 'passed'));
        $this->assertSame([1, 2], array_column($results, 'id'));
        $this->assertStringContainsString('文件中未提及', $results[0]['response']);
        $this->assertFalse($results[0]['reported_found']);

        File::delete([$file, $output]);
    }

    public function test_eval_can_check_retrieval_alone_without_asking_the_chat_model(): void
    {
        $this->app->instance(VectorDbInterface::class, $this->db(passages: [
            ['無關的段落', 0.9, ['source_file' => 'sop.docx']],
            ['病假：全年以 30 天為限。', 0.7, ['source_file' => 'handbook.pdf']],
        ]));
        $this->app->instance(LLMClient::class, $this->llm());

        $file   = base_path('storage/framework/testing/questions.json');
        $output = base_path('storage/framework/testing/retrieval.json');
        File::put($file, json_encode([
            ['id' => 1, 'type' => 'fact', 'question' => '病假可以請幾天？', 'expect' => ['30'], 'evidence' => ['全年以30天為限']],
            ['id' => 2, 'type' => 'multi_doc', 'question' => '病假要找誰核准？', 'expect' => ['主管'], 'evidence' => ['全年以 30 天為限', '由直屬主管核准']],
            ['id' => 3, 'type' => 'unanswerable', 'question' => '今年尾牙辦在哪裡？', 'expect' => [], 'found' => false, 'evidence' => []],
        ], JSON_UNESCAPED_UNICODE));

        $this->artisan('rag:eval', ['--collection' => 'kb', '--file' => $file, '--retrieval' => true, '--output' => $output])
            ->expectsOutputToContain('✓ 病假可以請幾天？')
            ->expectsOutputToContain('not retrieved: 由直屬主管核准')
            ->expectsOutputToContain('Evidence retrieved: 1/2')
            ->assertFailed();

        $results = json_decode(File::get($output), true);
        // Spacing is ignored, and the rank says how far down the passage was.
        $this->assertSame(['全年以30天為限' => 2], $results[0]['ranks']);
        $this->assertSame(['全年以 30 天為限' => 2, '由直屬主管核准' => null], $results[1]['ranks']);
        $this->assertCount(2, $results, 'a question the documents do not answer has nothing to retrieve');
        $this->assertNull($this->prompt, 'the chat model was not asked');

        File::delete([$file, $output]);
    }

    public function test_eval_asks_the_confirmed_questions_again_without_their_confirmed_answers(): void
    {
        $kept = $this->confirmed('病假一年可以請幾天？', '三十天。', ['handbook.pdf']);
        $lost = $this->confirmed('每日保養有哪些項目？', '擦拭吸嘴。', ['sop.docx']);
        $this->similar = [[$kept, 0.99], [$lost, 0.99]];
        $this->app->instance(VectorDbInterface::class, $this->db());
        $this->app->instance(LLMClient::class, $this->llm());

        $this->artisan('rag:eval', ['--collection' => 'kb'])
            ->expectsOutputToContain('✓ 病假一年可以請幾天？')
            ->expectsOutputToContain('✗ 每日保養有哪些項目？')
            ->expectsOutputToContain('none of the documents the confirmed answer came from were retrieved (sop.docx)')
            ->expectsOutputToContain('Passed: 1/2')
            ->assertFailed();

        $this->assertStringNotContainsString('人工確認', $this->prompt);
    }

    public function test_eval_says_so_when_there_is_nothing_to_ask(): void
    {
        $this->artisan('rag:eval', ['--collection' => 'kb'])->expectsOutputToContain('has no confirmed answers yet')->assertFailed();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function rag(?array $passages = null): RagService
    {
        $llm = $this->llm();
        $db  = $this->db($passages);

        return new RagService($llm, $db, new VerifiedAnswers($llm, $db));
    }

    private function feedback(): RagFeedback
    {
        return new RagFeedback(new VerifiedAnswers($this->llm(), $this->db()));
    }

    private function ingest(int $replaces = 0): IngestService
    {
        $llm = $this->llm();
        $db  = $this->db(replaces: $replaces);

        return new IngestService($llm, $db, null, new VerifiedAnswers($llm, $db));
    }

    /** A recorded answer already marked correct. */
    private function confirmed(string $question, string $answer, array $files = ['handbook.pdf'], string $collection = 'kb'): int
    {
        return RagQuery::create([
            'collection' => $collection, 'question' => $question, 'answer' => $answer, 'found' => true, 'mode' => 'strict',
            'source_files' => $files, 'verdict' => RagQuery::CORRECT, 'judged_at' => now(),
        ])->id;
    }

    private function llm(): Mockery\MockInterface
    {
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('chat')->andReturn('{"keywords":[]}');
        $llm->shouldReceive('embed')->andReturn([0.1, 0.2]);
        $llm->shouldReceive('embedMany')->andReturnUsing(fn(array $texts) => array_fill(0, count($texts), [0.1, 0.2]));
        $llm->shouldReceive('chatModel', 'keywordModel', 'embedModel')->andReturn('test-model');
        $llm->shouldReceive('keywordReasoningEffort')->andReturn('none');
        $reply = function (array $messages) {
            $this->prompt = end($messages)['content'];

            return ['content' => '全年三十天。<END>', 'finish_reason' => 'stop'];
        };
        $llm->shouldReceive('complete')->andReturnUsing($reply);
        $llm->shouldReceive('stream')->andReturnUsing(function (array $messages, array $options, callable $onDelta) use ($reply) {
            $onDelta($reply($messages)['content']);

            return 'stop';
        });

        return $llm;
    }

    /** @param array|null $passages  what a search of the documents returns; one handbook passage by default */
    private function db(?array $passages = null, int $replaces = 0): Mockery\MockInterface
    {
        $passages ??= [['病假：全年以 30 天為限。', 0.7, ['source_file' => 'handbook.pdf']]];
        $documents = [
            'documents' => [array_column($passages, 0)],
            'metadatas' => [array_column($passages, 2)],
            'scores'    => [array_column($passages, 1)],
        ];

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true);
        $db->shouldReceive('getOrCreateCollection')->andReturnArg(0);
        $db->shouldReceive('queryByKeywords')->andReturn($documents);
        $db->shouldReceive('queryByVector')->andReturnUsing(fn(string $collection) => !str_ends_with($collection, '__verified') ? $documents : [
            'documents' => [array_fill(0, count($this->similar), '')],
            'metadatas' => [array_map(fn(array $hit) => ['query_id' => $hit[0]], $this->similar)],
            'scores'    => [array_column($this->similar, 1)],
        ]);
        $db->shouldReceive('add')->andReturnUsing(function (string $collection, array $items) {
            $this->added[$collection] = array_merge($this->added[$collection] ?? [], $items);
        });
        $db->shouldReceive('deleteByWhere')->andReturnUsing(function (string $collection, array $where) use ($replaces) {
            if (!str_ends_with($collection, '__verified')) return $replaces;
            $this->deleted[$collection][] = $where;

            return 1;
        });
        $db->shouldReceive('clearCollection');

        return $db;
    }
}
