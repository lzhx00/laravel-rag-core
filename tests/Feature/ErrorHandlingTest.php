<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Lzhx00\RagCore\Exceptions\CollectionNotFoundException;
use Lzhx00\RagCore\Exceptions\RagException;
use Lzhx00\RagCore\Exceptions\ServiceException;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Ocr\OcrException;
use Lzhx00\RagCore\Rag\QueryOptions;
use Lzhx00\RagCore\Rag\RagService;
use Lzhx00\RagCore\Tests\TestCase;
use Lzhx00\RagCore\VectorDb\QdrantClient;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Mockery;

/** What a caller is told when a server is down, a name is wrong or an input is unusable. */
class ErrorHandlingTest extends TestCase
{
    // ── Vector DB ─────────────────────────────────────────────────────────────

    public function test_a_vector_db_that_cannot_be_reached_says_where_it_was_looked_for(): void
    {
        config(['rag.qdrant_base_url' => 'http://qdrant.test:6333']);
        Http::fake(fn() => throw new ConnectionException('Connection refused'));

        try {
            (new QdrantClient())->collectionExists('kb');
            $this->fail('no exception');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('http://qdrant.test:6333', $e->getMessage());
            $this->assertStringContainsString('QDRANT_BASE_URL', $e->getMessage());
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }
    }

    public function test_a_collection_name_that_would_change_the_request_path_is_refused(): void
    {
        Http::fake();

        foreach (['', ' ', 'a/b', 'kb?x=1', 'kb#1', 'my docs', '../kb'] as $name) {
            try {
                (new QdrantClient())->collectionExists($name);
                $this->fail("'{$name}' was accepted");
            } catch (InvalidArgumentException) {
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_chinese_collection_name_is_encoded_in_the_path(): void
    {
        Http::fake(['*' => Http::response([])]);

        (new QdrantClient())->add('人資文件', [['text' => 'doc', 'embedding' => [0.1, 0.2]]]);

        Http::assertSent(fn(Request $request) => str_contains($request->url(), '/collections/' . rawurlencode('人資文件') . '/points'));
    }

    public function test_clearing_a_collection_that_does_not_exist_only_creates_it(): void
    {
        Http::fake(['*' => Http::response(['result' => ['collections' => [['name' => 'other']]]])]);

        (new QdrantClient())->clearCollection('kb');

        Http::assertNotSent(fn(Request $request) => $request->method() === 'DELETE');
        Http::assertSent(fn(Request $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/collections/kb'));
    }

    public function test_an_error_while_clearing_is_not_swallowed(): void
    {
        Http::fake([
            '*/collections'    => Http::response(['result' => ['collections' => [['name' => 'kb']]]]),
            '*/collections/kb' => Http::response(['status' => ['error' => 'forbidden']], 403),
        ]);

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('forbidden');

        (new QdrantClient())->clearCollection('kb');
    }

    public function test_delete_can_leave_out_the_points_of_one_ingest(): void
    {
        Http::fake(['*' => Http::response(['result' => ['count' => 4]])]);

        $deleted = (new QdrantClient())->deleteByWhere('kb', ['source_file' => 'a.txt'], ['ingest_id' => 'new']);

        $this->assertSame(4, $deleted);
        Http::assertSent(fn(Request $request) => str_ends_with($request->url(), '/points/delete?wait=true')
            && $request->data()['filter']['must'] === [['key' => 'source_file', 'match' => ['value' => 'a.txt']]]
            && $request->data()['filter']['must_not'] === [['key' => 'ingest_id', 'match' => ['value' => 'new']]]);
    }

    public function test_a_delete_without_a_condition_is_refused(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);

        (new QdrantClient())->deleteByWhere('kb', []);
    }

    // ── Model servers ─────────────────────────────────────────────────────────

    public function test_a_model_server_that_cannot_be_reached_names_the_setting(): void
    {
        config(['rag.chat_base_url' => 'http://chat.test/v1', 'rag.embed_base_url' => 'http://embed.test/v1']);
        Http::fake(fn() => throw new ConnectionException('Connection refused'));

        try {
            (new LLMClient())->embed('文字');
            $this->fail('no exception');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('http://embed.test/v1/embeddings', $e->getMessage());
            $this->assertStringContainsString('EMBED_BASE_URL', $e->getMessage());
        }

        try {
            (new LLMClient())->chat([['role' => 'user', 'content' => '你好']]);
            $this->fail('no exception');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('CHAT_BASE_URL', $e->getMessage());
        }
    }

    public function test_a_model_servers_error_is_passed_on_in_its_own_words(): void
    {
        config(['rag.chat_model' => 'no-such-model']);
        Http::fake(['*' => Http::response(['error' => ['message' => 'model "no-such-model" not found, try pulling it first']], 404)]);

        try {
            (new LLMClient())->chat([['role' => 'user', 'content' => '你好']]);
            $this->fail('no exception');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('HTTP 404', $e->getMessage());
            $this->assertStringContainsString('try pulling it first', $e->getMessage());
            $this->assertStringNotContainsString('{"error"', $e->getMessage());
        }
    }

    // ── Asking ────────────────────────────────────────────────────────────────

    public function test_asking_a_collection_that_does_not_exist_is_an_error_and_creates_nothing(): void
    {
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldNotReceive('embed');
        $llm->shouldNotReceive('chat');

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->with('hr_doc')->andReturn(false);
        $db->shouldNotReceive('getOrCreateCollection');

        $rag = new RagService($llm, $db);

        foreach ([fn() => $rag->query('病假幾天？', 'hr_doc'), fn() => $rag->retrieve('病假幾天？', 'hr_doc'), fn() => $rag->stream('病假幾天？', 'hr_doc', fn() => null)] as $ask) {
            try {
                $ask();
                $this->fail('no exception');
            } catch (CollectionNotFoundException $e) {
                $this->assertStringContainsString("'hr_doc'", $e->getMessage());
            }
        }
    }

    public function test_an_empty_question_is_refused_before_anything_is_asked(): void
    {
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldNotReceive('embed');
        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldNotReceive('collectionExists');

        $this->expectException(InvalidArgumentException::class);

        (new RagService($llm, $db))->query("  \n ", 'kb');
    }

    public function test_an_option_that_should_be_a_number_is_not_silently_turned_into_zero(): void
    {
        foreach ([['top_k' => 'abc'], ['top_k' => '2.7'], ['min_score' => 'high'], ['temperature' => []], ['temperature' => -1], ['mode' => ['strict']]] as $options) {
            try {
                QueryOptions::from($options);
                $this->fail(json_encode($options) . ' was accepted');
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(8, QueryOptions::from(['top_k' => '8'])->topK);
        $this->assertSame(0.5, QueryOptions::from(['min_score' => '0.5'])->minScore);
    }

    public function test_every_error_of_the_package_can_be_caught_as_one_type(): void
    {
        $this->assertInstanceOf(RagException::class, new ServiceException('x'));
        $this->assertInstanceOf(RagException::class, CollectionNotFoundException::named('kb'));
        $this->assertInstanceOf(RagException::class, new OcrException('x'));
        $this->assertInstanceOf(\RuntimeException::class, new RagException('x'));
    }
}
