<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\VectorDb\QdrantClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Lzhx00\RagCore\Tests\TestCase;

class QdrantClientTest extends TestCase
{
    public function test_add_upserts_points_with_their_text_and_metadata(): void
    {
        Http::fake(['*' => Http::response([])]);

        (new QdrantClient())->add('kb', [[
            'id'        => 'point-1',
            'text'      => 'doc',
            'embedding' => [0.1, 0.2],
            'metadata'  => ['source_file' => 'a.txt'],
        ]]);

        Http::assertSent(fn(Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/collections/kb/points?wait=true')
            && $request->data()['points'] === [[
                'id'      => 'point-1',
                'vector'  => [0.1, 0.2],
                'payload' => ['source_file' => 'a.txt', '_text' => 'doc'],
            ]]);
    }

    public function test_query_by_keywords_finds_passages_whose_text_contains_one(): void
    {
        Http::fake(['*' => Http::response([])]);

        (new QdrantClient())->queryByKeywords('kb', ['請假', '核准'], [0.1, 0.2], 5, ['source_file' => 'a.txt']);

        Http::assertSent(fn(Request $request) => str_ends_with($request->url(), '/collections/kb/points/query')
            && $request->data()['filter'] === [
                'should' => [
                    ['key' => '_text', 'match' => ['text' => '請假']],
                    ['key' => '_text', 'match' => ['text' => '核准']],
                    // A passage of a file named for what is asked counts too.
                    ['key' => 'source_file', 'match' => ['text' => '請假']],
                    ['key' => 'source_file', 'match' => ['text' => '核准']],
                ],
                'must' => [['key' => 'source_file', 'match' => ['value' => 'a.txt']]],
            ]);
    }

    public function test_a_latin_keyword_is_looked_for_in_the_ways_it_may_be_capitalised(): void
    {
        Http::fake(['*' => Http::response([])]);

        // Qdrant's substring match is case-sensitive; a one-character keyword is in almost every passage.
        (new QdrantClient())->queryByKeywords('kb', ['Usb', '線'], [0.1, 0.2], 5);

        Http::assertSent(function (Request $request) {
            return array_column(array_column($request->data()['filter']['should'], 'match'), 'text') === ['Usb', 'USB', 'usb', 'Usb', 'USB', 'usb'];
        });
    }

    public function test_fetch_returns_every_matching_passage_across_pages(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['result' => ['points' => [['payload' => ['_text' => '第一段', 'chunk_index' => 0]]], 'next_page_offset' => 'next-id']])
            ->push(['result' => ['points' => [['payload' => ['_text' => '第二段', 'chunk_index' => 1]]], 'next_page_offset' => null]])]);

        $found = (new QdrantClient())->fetchByWhere('kb', ['source_file' => 'a.md', 'section_ids' => [2, 3]]);

        $this->assertSame([
            ['text' => '第一段', 'metadata' => ['chunk_index' => 0]],
            ['text' => '第二段', 'metadata' => ['chunk_index' => 1]],
        ], $found);

        Http::assertSent(fn(Request $request) => str_ends_with($request->url(), '/collections/kb/points/scroll')
            && $request->data()['filter'] === ['must' => [
                ['key' => 'source_file', 'match' => ['value' => 'a.md']],
                // A list matches a passage that belongs to any of the chapters.
                ['key' => 'section_ids', 'match' => ['any' => [2, 3]]],
            ]]);
        Http::assertSent(fn(Request $request) => ($request->data()['offset'] ?? null) === 'next-id');
    }

    public function test_count_by_field_counts_every_passage_across_pages(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['result' => ['points' => [
                ['payload' => ['source_file' => 'a.md']],
                ['payload' => ['source_file' => 'b.pdf']],
            ], 'next_page_offset' => 'next-id']])
            ->push(['result' => ['points' => [
                ['payload' => ['source_file' => 'a.md']],
                // A passage that does not have the field is not counted under any value.
                ['payload' => []],
            ], 'next_page_offset' => null]])]);

        $this->assertSame(['a.md' => 2, 'b.pdf' => 1], (new QdrantClient())->countByField('kb', 'source_file'));

        // Only the one field is asked for: no text, no vectors, and no filter.
        Http::assertSent(fn(Request $request) => str_ends_with($request->url(), '/collections/kb/points/scroll')
            && $request->data()['with_payload'] === ['include' => ['source_file']]
            && $request->data()['with_vector'] === false
            && !isset($request->data()['filter']));
        Http::assertSent(fn(Request $request) => ($request->data()['offset'] ?? null) === 'next-id');
        Http::assertSentCount(2);
    }

    public function test_a_vector_size_mismatch_says_what_to_change(): void
    {
        // What Qdrant answers when the embedding model was switched without re-ingesting.
        Http::fake(['*' => Http::response(['status' => ['error' => 'Wrong input: Vector dimension error: expected dim: 1024, got 768']], 400)]);

        try {
            (new QdrantClient())->queryByVector('kb', array_fill(0, 768, 0.1), 5);
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('returns vectors of 768 numbers, but the collection holds vectors of 1024', $e->getMessage());
            $this->assertStringContainsString('QDRANT_VECTOR_SIZE=768', $e->getMessage());
            $this->assertStringContainsString('rag:ingest --clear', $e->getMessage());
        }
    }

    public function test_query_by_keywords_without_usable_keywords_sends_no_filter(): void
    {
        Http::fake(['*' => Http::response([])]);

        (new QdrantClient())->queryByKeywords('kb', ['  ', '線'], [0.1, 0.2], 5);

        Http::assertSent(fn(Request $request) => !array_key_exists('filter', $request->data()));
    }

    public function test_query_returns_documents_metadata_and_scores(): void
    {
        Http::fake(['*' => Http::response(['result' => ['points' => [
            ['id' => 'point-1', 'score' => 0.87, 'payload' => ['_text' => '段落', 'source_file' => 'a.txt']],
        ]]])]);

        $result = (new QdrantClient())->queryByVector('kb', [0.1, 0.2], 5);

        $this->assertSame([
            'documents' => [['段落']],
            'metadatas' => [[['source_file' => 'a.txt']]],
            'scores'    => [[0.87]],
        ], $result);
    }

    public function test_delete_by_where_reports_how_many_points_matched(): void
    {
        Http::fake([
            '*/points/count'  => Http::response(['result' => ['count' => 3]]),
            '*/points/delete*' => Http::response(['result' => ['status' => 'completed']]),
        ]);

        $deleted = (new QdrantClient())->deleteByWhere('kb', ['source_file' => 'a.txt']);

        $this->assertSame(3, $deleted);
        Http::assertSent(fn(Request $request) => str_contains($request->url(), '/points/delete')
            && $request->data()['filter'] === ['must' => [['key' => 'source_file', 'match' => ['value' => 'a.txt']]]]);
    }
}
