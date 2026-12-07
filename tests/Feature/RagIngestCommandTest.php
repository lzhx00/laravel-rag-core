<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\Exceptions\CollectionNotFoundException;
use Lzhx00\RagCore\Exceptions\ServiceException;
use Lzhx00\RagCore\Ingest\IngestResult;
use Lzhx00\RagCore\Ingest\IngestService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Lzhx00\RagCore\Tests\TestCase;

class RagIngestCommandTest extends TestCase
{
    private const DOCS = 'storage/framework/testing/rag-command';

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory(base_path(self::DOCS));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path(self::DOCS));

        parent::tearDown();
    }

    public function test_clear_empties_the_collection_before_ingesting(): void
    {
        $path = $this->drop('a.txt');

        $ingest = $this->mock(IngestService::class);
        $ingest->shouldReceive('clearCollection')->once()->ordered()->with('kb');
        $ingest->shouldReceive('ingestFile')->once()->ordered()->andReturn(new IngestResult('a.txt', 'kb', 2));

        $this->artisan('rag:ingest', ['path' => $path, '--collection' => 'kb', '--clear' => true, '--force' => true])->assertSuccessful();
    }

    public function test_a_clear_that_fails_is_reported_and_nothing_is_ingested(): void
    {
        $path   = $this->drop('a.txt');
        $ingest = $this->mock(IngestService::class);
        $ingest->shouldReceive('clearCollection')->andThrow(new ServiceException('Could not reach Qdrant at http://localhost:6333 (QDRANT_BASE_URL)'));
        $ingest->shouldNotReceive('ingestFile');

        $this->artisan('rag:ingest', ['path' => $path, '--collection' => 'kb', '--clear' => true, '--force' => true])
            ->expectsOutputToContain("Could not clear collection 'kb': Could not reach Qdrant")
            ->assertFailed();
    }

    public function test_a_folder_ingest_stops_when_a_server_is_down_instead_of_failing_every_file(): void
    {
        $this->drop('a.md');
        $this->drop('b.md');
        $this->drop('c.md');

        $ingest = $this->mock(IngestService::class);
        $ingest->shouldReceive('ingestFile')->once()->ordered()->andReturn(new IngestResult('a.md', 'kb', 2));
        $ingest->shouldReceive('ingestFile')->once()->ordered()
            ->andThrow(new ServiceException('Could not reach the embedding model', 0, new ConnectionException('Connection refused')));

        config(['rag.documents_dir' => self::DOCS . '/input']);
        $this->artisan('rag:ingest', ['--collection' => 'kb'])
            ->expectsOutputToContain('Stopped at b.md: Could not reach the embedding model')
            ->expectsOutputToContain('1 files were ingested before it, 1 were not tried')
            ->assertFailed();
    }

    public function test_a_folder_ingest_goes_on_when_a_server_refused_one_document(): void
    {
        $this->drop('a.md');
        $this->drop('b.md');

        $ingest = $this->mock(IngestService::class);
        $ingest->shouldReceive('ingestFile')->once()->ordered()->andThrow(new ServiceException('The embedding model (bge-m3) answered HTTP 400: input too long'));
        $ingest->shouldReceive('ingestFile')->once()->ordered()->andReturn(new IngestResult('b.md', 'kb', 2));

        config(['rag.documents_dir' => self::DOCS . '/input']);
        $this->artisan('rag:ingest', ['--collection' => 'kb'])
            ->expectsOutputToContain('a.md: The embedding model (bge-m3) answered HTTP 400: input too long')
            ->expectsOutputToContain('1 files, 2 chunks written')
            ->assertFailed();
    }

    public function test_clear_does_nothing_when_the_confirmation_is_declined(): void
    {
        $path   = $this->drop('a.txt');
        $ingest = $this->mock(IngestService::class);
        $ingest->shouldNotReceive('clearCollection');
        $ingest->shouldNotReceive('ingestFile');

        $this->artisan('rag:ingest', ['path' => $path, '--collection' => 'kb', '--clear' => true])
            ->expectsConfirmation("This deletes every chunk in collection 'kb'. Continue?", 'no')
            ->assertFailed();
    }

    public function test_a_file_given_by_path_is_ingested_and_left_where_it_is(): void
    {
        $path = $this->drop('scan.pdf');
        $this->mock(IngestService::class)->shouldReceive('ingestFile')->once()->with($path, 'kb', '掃描檔.pdf')
            ->andReturn(new IngestResult('掃描檔.pdf', 'kb', 3, 5, ['page 2: no text was recognised']));

        $this->artisan('rag:ingest', ['path' => $path, '--collection' => 'kb', '--name' => '掃描檔.pdf'])
            ->expectsOutputToContain("3 chunks written to collection 'kb' as 掃描檔.pdf")
            ->expectsOutputToContain('Replaced 5 chunks')
            ->expectsOutputToContain('page 2: no text was recognised')
            ->assertSuccessful();

        $this->assertFileExists($path);
    }

    public function test_a_file_that_cannot_be_ingested_does_not_stop_the_rest_of_the_folder(): void
    {
        $good = $this->drop('a.md');
        $bad  = $this->drop('b.pdf');
        $this->drop('notes.xyz');
        config(['rag.documents_dir' => self::DOCS . '/input']);

        $ingest = $this->mock(IngestService::class);
        $ingest->shouldReceive('ingestFile')->with($good, 'kb')->andReturn(new IngestResult('a.md', 'kb', 4));
        $ingest->shouldReceive('ingestFile')->with($bad, 'kb')->andThrow(new \RuntimeException('b.pdf contains no text that can be read.'));

        $this->artisan('rag:ingest', ['--collection' => 'kb'])
            ->expectsOutputToContain('Ingesting 2 files')
            ->expectsOutputToContain('b.pdf contains no text that can be read.')
            ->expectsOutputToContain("1 files, 4 chunks written to collection 'kb'; 1 failed")
            ->assertFailed();

        $this->assertSame(['a.md', 'b.pdf', 'notes.xyz'], $this->names('input'));
    }

    public function test_a_path_that_does_not_exist_is_reported(): void
    {
        $this->mock(IngestService::class)->shouldNotReceive('ingestFile');

        $this->artisan('rag:ingest', ['path' => 'missing.pdf', '--collection' => 'kb'])
            ->expectsOutputToContain('File not found: missing.pdf. Looked in the documents folder')
            ->assertFailed();
    }

    public function test_a_file_given_by_name_alone_is_looked_for_in_the_documents_folder(): void
    {
        $path = $this->drop('handbook.pdf');
        config(['rag.documents_dir' => self::DOCS . '/input']);
        $this->mock(IngestService::class)->shouldReceive('ingestFile')->once()->with($path, 'kb', null)
            ->andReturn(new IngestResult('handbook.pdf', 'kb', 3));

        $this->artisan('rag:ingest', ['path' => 'handbook.pdf', '--collection' => 'kb'])
            ->expectsOutputToContain('3 chunks written')
            ->assertSuccessful();

        $this->assertFileExists($path);
    }

    public function test_the_documents_folder_can_be_an_absolute_path(): void
    {
        $path = $this->drop('a.md');
        config(['rag.documents_dir' => base_path(self::DOCS . '/input')]);

        $this->mock(IngestService::class)->shouldReceive('ingestFile')->once()->with($path, 'kb')
            ->andReturn(new IngestResult('a.md', 'kb', 2));

        $this->artisan('rag:ingest', ['--collection' => 'kb'])
            ->expectsOutputToContain('Ingesting 1 files')
            ->assertSuccessful();
    }

    public function test_a_folder_given_in_place_of_a_file_is_refused(): void
    {
        $inside = $this->drop('a.md');
        File::ensureDirectoryExists(dirname($inside) . '/2026');
        config(['rag.documents_dir' => self::DOCS . '/input']);

        $this->mock(IngestService::class)->shouldNotReceive('ingestFile');

        // By name inside the documents folder, and by full path.
        foreach (['2026', base_path(self::DOCS . '/input')] as $folder) {
            $this->artisan('rag:ingest', ['path' => $folder, '--collection' => 'kb'])
                ->expectsOutputToContain('is a folder. Name one file, or leave the file out')
                ->assertFailed();
        }
    }

    public function test_without_a_file_everything_in_the_documents_folder_is_ingested(): void
    {
        $first  = $this->drop('a.md');
        $second = $this->drop('b.pdf');
        $this->drop('notes.xyz');   // not a supported type
        config(['rag.documents_dir' => self::DOCS . '/input']);

        $ingest = $this->mock(IngestService::class);
        $ingest->shouldReceive('ingestFile')->once()->with($first, 'kb')->andReturn(new IngestResult('a.md', 'kb', 4));
        $ingest->shouldReceive('ingestFile')->once()->with($second, 'kb')->andReturn(new IngestResult('b.pdf', 'kb', 6));

        $this->artisan('rag:ingest', ['--collection' => 'kb'])
            ->expectsOutputToContain('Ingesting 2 files')
            ->expectsOutputToContain("2 files, 10 chunks written to collection 'kb'")
            ->assertSuccessful();

        $this->assertSame(['a.md', 'b.pdf', 'notes.xyz'], $this->names('input'));
    }

    public function test_without_a_file_an_empty_or_missing_documents_folder_is_explained(): void
    {
        $this->mock(IngestService::class)->shouldNotReceive('ingestFile');

        config(['rag.documents_dir' => self::DOCS . '/not-there']);
        $this->artisan('rag:ingest', ['--collection' => 'kb'])
            ->expectsOutputToContain('Run php artisan rag:install to create it')
            ->assertFailed();

        File::ensureDirectoryExists(base_path(self::DOCS . '/empty'));
        config(['rag.documents_dir' => self::DOCS . '/empty']);
        $this->artisan('rag:ingest', ['--collection' => 'kb'])
            ->expectsOutputToContain('There are no files to ingest')
            ->assertSuccessful();
    }

    public function test_install_creates_the_documents_folder_and_can_be_run_again(): void
    {
        config(['rag.documents_dir' => self::DOCS . '/documents']);
        $dir = base_path(self::DOCS . '/documents');
        $this->assertDirectoryDoesNotExist($dir);

        $this->artisan('rag:install')->expectsOutputToContain('Created the documents folder')->assertSuccessful();
        $this->assertDirectoryExists($dir);

        File::put($dir . '/kept.txt', 'content');
        $this->artisan('rag:install')->expectsOutputToContain('already there')->assertSuccessful();
        $this->assertFileExists($dir . '/kept.txt');
    }

    public function test_list_shows_each_document_with_how_many_chunks_it_has(): void
    {
        $this->mock(IngestService::class)->shouldReceive('listDocuments')->once()->with('kb')->andReturn([
            ['name' => 'manual.txt', 'passages' => 7],
            ['name' => '員工手冊.pdf', 'passages' => 42],
        ]);

        $this->artisan('rag:list', ['--collection' => 'kb'])
            ->expectsTable(['Document', 'Chunks'], [['manual.txt', 7], ['員工手冊.pdf', 42]])
            ->expectsOutputToContain("2 documents in collection 'kb', 49 chunks")
            ->assertSuccessful();
    }

    public function test_list_says_so_when_the_collection_has_no_documents(): void
    {
        $this->mock(IngestService::class)->shouldReceive('listDocuments')->andReturn([]);

        $this->artisan('rag:list', ['--collection' => 'kb'])
            ->expectsOutputToContain("Collection 'kb' has no documents.")
            ->assertSuccessful();
    }

    public function test_list_reports_a_collection_that_does_not_exist(): void
    {
        $this->mock(IngestService::class)->shouldReceive('listDocuments')->andThrow(CollectionNotFoundException::named('typo'));

        $this->artisan('rag:list', ['--collection' => 'typo'])
            ->expectsOutputToContain("Collection 'typo' does not exist")
            ->assertFailed();
    }

    public function test_list_uses_the_default_collection_when_none_is_given(): void
    {
        config(['rag.vector_collection' => 'main']);
        $this->mock(IngestService::class)->shouldReceive('listDocuments')->once()->with('main')->andReturn([]);

        $this->artisan('rag:list')->assertSuccessful();
    }

    public function test_remove_reports_how_much_was_removed(): void
    {
        $this->mock(IngestService::class)->shouldReceive('removeDocument')->once()->with('old.pdf', 'kb')->andReturn(12);

        $this->artisan('rag:remove', ['name' => 'old.pdf', '--collection' => 'kb'])
            ->expectsOutputToContain("Removed old.pdf from collection 'kb' (12 chunks)")
            ->assertSuccessful();
    }

    public function test_remove_says_so_when_there_is_no_such_document(): void
    {
        $this->mock(IngestService::class)->shouldReceive('removeDocument')->andReturn(0);

        $this->artisan('rag:remove', ['name' => 'typo.pdf', '--collection' => 'kb'])
            ->expectsOutputToContain("has no document named typo.pdf")
            ->assertFailed();
    }

    private function drop(string $name): string
    {
        $dir = base_path(self::DOCS . '/input');
        File::ensureDirectoryExists($dir);
        File::put($dir . '/' . $name, 'content');

        return $dir . '/' . $name;
    }

    /** @return string[] */
    private function names(string $dir): array
    {
        $path = base_path(self::DOCS . '/' . $dir);
        if (!is_dir($path)) return [];

        $names = array_map(fn($file) => $file->getFilename(), File::files($path));
        sort($names);

        return $names;
    }
}
