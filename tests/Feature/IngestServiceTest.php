<?php

namespace Lzhx00\RagCore\Tests\Feature;

use Lzhx00\RagCore\Exceptions\CollectionNotFoundException;
use Lzhx00\RagCore\Exceptions\DocumentException;
use Lzhx00\RagCore\Exceptions\ServiceException;
use Lzhx00\RagCore\Ingest\CollectionBusyException;
use Lzhx00\RagCore\Ingest\IngestResult;
use Lzhx00\RagCore\Ingest\IngestService;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Ocr\OcrEngine;
use Lzhx00\RagCore\Ocr\OcrException;
use Lzhx00\RagCore\Ocr\OcrResult;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Mockery;
use Lzhx00\RagCore\Tests\TestCase;

class IngestServiceTest extends TestCase
{
    private const DOCS = 'storage/framework/testing/rag-ingest';

    /** What the last ingest() returned. */
    private ?IngestResult $result = null;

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

    public function test_ingest_replaces_chunks_left_by_an_earlier_ingest_of_the_same_file(): void
    {
        $added = [];

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldReceive('getOrCreateCollection')->andReturn('cid');
        // The new passages go in first; the earlier ones are removed only once they are all there.
        $db->shouldReceive('add')->once()->ordered()->andReturnUsing(function (string $cid, array $items) use (&$added) {
            $added = $items;
        });
        $db->shouldReceive('deleteByWhere')->once()->ordered()
            ->withArgs(function (string $cid, array $where, array $whereNot) use (&$added) {
                return $where === ['source_file' => 'manual.txt'] && $whereNot === ['ingest_id' => $added[0]['metadata']['ingest_id']];
            })
            ->andReturn(3);

        $result = (new IngestService($this->mockLlm(), $db))->ingestFile($this->document('manual.txt'), 'kb');

        $this->assertSame(3, $result->replaced);
        $this->assertSame(1, $result->passages);
        $this->assertSame('manual.txt', $result->file);
        $this->assertSame('manual.txt', $added[0]['metadata']['source_file']);
    }

    public function test_old_chunks_are_kept_when_the_new_version_cannot_be_embedded(): void
    {
        $llm = $this->mockLlm(embedFails: true);

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldReceive('getOrCreateCollection')->andReturn('cid');
        $db->shouldNotReceive('deleteByWhere');
        $db->shouldNotReceive('add');

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('could not be embedded');

        (new IngestService($llm, $db))->ingestFile($this->document('manual.txt'), 'kb');
    }

    public function test_a_collection_held_by_another_ingest_is_reported_as_busy(): void
    {
        config(['rag.ingest_lock_wait' => 0]);
        Cache::lock('rag:ingest:' . md5('kb'), 60)->get();

        $path = $this->document('manual.txt');

        try {
            $this->ingest($path);
            $this->fail('expected the collection to be busy');
        } catch (CollectionBusyException $e) {
            $this->assertStringContainsString("Collection 'kb' is being ingested by another process", $e->getMessage());
        }

        $this->assertFileExists($path);
    }

    public function test_the_file_is_left_where_it_is(): void
    {
        $path = $this->document('manual.txt');

        $this->ingest($path);

        $this->assertFileExists($path);
        $this->assertSame(['manual.txt'], array_map(fn($file) => $file->getFilename(), File::allFiles(base_path(self::DOCS))));
    }

    public function test_a_document_can_be_stored_under_a_name_its_path_does_not_carry(): void
    {
        // An uploaded file sits in a temporary path with no extension.
        $path = $this->document('phpA1b2C3');

        $added = $this->ingest($path, name: '請假規定.md');

        $this->assertSame('請假規定.md', $this->result->file);
        $this->assertSame('請假規定.md', $added[0]['metadata']['source_file']);
        $this->assertSame('md', $added[0]['metadata']['source_ext']);
    }

    public function test_a_file_given_by_name_alone_is_looked_for_in_the_documents_folder(): void
    {
        config(['rag.documents_dir' => self::DOCS . '/input']);
        $this->document('manual.txt');

        $added = $this->ingest('manual.txt');

        $this->assertSame('manual.txt', $this->result->file);
        $this->assertSame(base_path(self::DOCS . '/input') . DIRECTORY_SEPARATOR . 'manual.txt', $added[0]['metadata']['source_path']);
    }

    public function test_a_full_path_is_used_as_it_is_wherever_the_file_sits(): void
    {
        // An uploaded file: in the system's temporary folder, nowhere near the documents folder.
        config(['rag.documents_dir' => self::DOCS . '/input']);
        $upload = tempnam(sys_get_temp_dir(), 'php');
        File::put($upload, '這是一份上傳的文件內容，長度足夠成為一個段落。');

        // Removed whether or not the ingest goes through: a failing run must not leave it behind.
        try {
            $added = $this->ingest($upload, name: '上傳的文件.txt');
        } finally {
            unlink($upload);
        }

        $this->assertSame('上傳的文件.txt', $this->result->file);
        $this->assertSame($upload, $added[0]['metadata']['source_path']);
    }

    public function test_a_path_starting_with_a_dot_means_the_current_directory_not_the_documents_folder(): void
    {
        config(['rag.documents_dir' => self::DOCS . '/input']);
        $this->document('manual.txt', '這一份放在預設資料夾裡，內容長度足夠成為一個段落。');

        $here = getcwd();
        File::ensureDirectoryExists(base_path(self::DOCS . '/elsewhere'));
        File::put(base_path(self::DOCS . '/elsewhere/manual.txt'), '這一份放在目前所在的資料夾，內容長度足夠成為一個段落。');
        chdir(base_path(self::DOCS . '/elsewhere'));

        try {
            $fromDot  = $this->ingest('./manual.txt');
            $fromName = $this->ingest('manual.txt');
        } finally {
            chdir($here);
        }

        $this->assertStringContainsString('目前所在的資料夾', $fromDot[0]['text']);
        $this->assertStringContainsString('預設資料夾', $fromName[0]['text']);
    }

    public function test_a_file_that_is_nowhere_is_reported_with_where_it_was_looked_for(): void
    {
        config(['rag.documents_dir' => self::DOCS . '/input']);

        try {
            $this->ingest('missing.pdf');
            $this->fail('expected an error');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('File not found: missing.pdf. Looked in the documents folder (' . base_path(self::DOCS . '/input') . ')', $e->getMessage());
            $this->assertStringContainsString('Give the full path', $e->getMessage());
        }

        $this->expectExceptionMessage('File not found: /no/such/upload.tmp');
        $this->ingest('/no/such/upload.tmp');
    }

    public function test_an_unsupported_file_type_is_named_with_what_is_supported(): void
    {
        $this->expectExceptionMessageMatches("/Unsupported file type 'pptx' \\(slides\\.pptx\\)\\. Supported: txt, md, pdf/");

        $this->ingest($this->document('slides.pptx'));
    }

    public function test_a_write_that_fails_part_way_is_taken_back_and_the_earlier_version_is_left_alone(): void
    {
        $ingestId = null;

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldReceive('getOrCreateCollection')->andReturn('cid');
        $db->shouldReceive('add')->once()->andReturnUsing(function (string $cid, array $items) use (&$ingestId) {
            $ingestId = $items[0]['metadata']['ingest_id'];

            throw new ServiceException('Qdrant error [500]: disk full');
        });
        // The only delete is of this ingest's own passages; the earlier version is never touched.
        $db->shouldReceive('deleteByWhere')->once()
            ->withArgs(function (string $cid, array $where, array $whereNot = []) use (&$ingestId) {
                return $where === ['source_file' => 'manual.txt', 'ingest_id' => $ingestId] && $whereNot === [];
            })
            ->andReturn(0);

        try {
            (new IngestService($this->mockLlm(), $db))->ingestFile($this->document('manual.txt'), 'kb');
            $this->fail('no exception');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('manual.txt', $e->getMessage());
            $this->assertStringContainsString('disk full', $e->getMessage());
        }
    }

    public function test_one_passage_that_cannot_be_embedded_stops_the_whole_ingest(): void
    {
        $calls = 0;
        $llm   = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('embedModel')->andReturn('test-embed');
        $llm->shouldReceive('embedMany')->andThrow(new \RuntimeException('batch too large'));
        $llm->shouldReceive('embed')->andReturnUsing(function () use (&$calls) {
            return ++$calls === 2 ? throw new \RuntimeException('input too long') : [0.1, 0.2];
        });

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldNotReceive('add');
        $db->shouldNotReceive('deleteByWhere');

        try {
            (new IngestService($llm, $db))->ingestFile($this->document('guide.md', $this->threeChapters()), 'kb');
            $this->fail('no exception');
        } catch (ServiceException $e) {
            $this->assertStringContainsString('guide.md', $e->getMessage());
            $this->assertStringContainsString('input too long', $e->getMessage());
            $this->assertStringContainsString('nothing was stored', $e->getMessage());
        }
    }

    public function test_a_big5_text_file_is_converted_instead_of_being_stored_as_garbage(): void
    {
        $utf8  = '這是一份用舊系統存檔的請假規定，病假全年以三十天為限，須附醫師證明。';
        $added = $this->ingest($this->document('old.txt', mb_convert_encoding($utf8, 'CP950', 'UTF-8')));

        $this->assertStringContainsString('病假全年以三十天為限', $added[0]['text']);
        $this->assertStringContainsString('CP950', implode(' ', $this->result->warnings));
    }

    public function test_western_european_text_is_not_mistaken_for_big5(): void
    {
        $german = mb_convert_encoding(str_repeat('Grüße aus München, schöne Straße. Die Bäckerei öffnet früh. ', 20), 'Windows-1252', 'UTF-8');
        $this->assertTrue(mb_check_encoding($german, 'CP950'), 'the bytes alone do pass for Big5');

        $this->expectException(DocumentException::class);
        $this->expectExceptionMessage('encoding could not be recognised');

        $this->ingest($this->document('brief.txt', $german));
    }

    public function test_a_big5_file_that_mixes_chinese_and_english_is_still_recognised(): void
    {
        $utf8  = "Model FN-1108 濾芯更換說明\n\n每六個月更換一次 RO 膜，更換前請先關閉進水閥 (inlet valve) 並洩壓。";
        $added = $this->ingest($this->document('filter.txt', mb_convert_encoding($utf8, 'CP950', 'UTF-8')));

        $this->assertStringContainsString('每六個月更換一次 RO 膜', implode("\n", array_column($added, 'text')));
    }

    public function test_a_wrong_collection_name_is_found_out_before_the_document_is_embedded(): void
    {
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldNotReceive('embedMany');
        $llm->shouldNotReceive('embed');

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andThrow(new \InvalidArgumentException("'a/b' cannot be used as a collection name"));

        $this->expectException(\InvalidArgumentException::class);

        (new IngestService($llm, $db))->ingestFile($this->document('manual.txt'), 'a/b');
    }

    public function test_a_text_file_in_an_encoding_that_cannot_be_recognised_is_refused(): void
    {
        $this->expectException(DocumentException::class);
        $this->expectExceptionMessage('blob.txt is not UTF-8 text');

        $this->ingest($this->document('blob.txt', "\x80\xff\xff\x00\xfe binary"));
    }

    public function test_a_file_the_parser_cannot_open_is_reported_as_a_bad_document(): void
    {
        $level = ob_get_level();

        try {
            $this->ingest($this->document('broken.docx', 'this is not a zip archive'));
            $this->fail('no exception');
        } catch (DocumentException $e) {
            $this->assertStringContainsString('broken.docx could not be read', $e->getMessage());
        }

        $this->assertSame($level, ob_get_level(), 'no output buffer is left open');
    }

    public function test_a_scanned_pdf_whose_pages_stop_rendering_part_way_is_an_error_not_a_shorter_document(): void
    {
        Process::fake(function ($process) {
            $command = $process->command;
            if ($command[0] !== 'pdftoppm') {
                return Process::result(str_repeat("\f", 25));
            }

            $first = (int) $command[array_search('-f', $command, true) + 1];
            if ($first > 1) {
                return Process::result('', 'Syntax Error: Couldn\'t read xref table', 1);
            }
            for ($page = 1; $page <= 10; $page++) {
                file_put_contents(sprintf('%s-%02d.png', end($command), $page), 'png');
            }

            return Process::result('');
        });

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldNotReceive('add');
        $db->shouldNotReceive('deleteByWhere');

        try {
            (new IngestService($this->mockLlm(), $db, $this->ocr(fn() => new OcrResult('這一頁的文字內容。'))))->ingestFile($this->document('scan.pdf', '%PDF-1.4'), 'kb');
            $this->fail('no exception');
        } catch (DocumentException $e) {
            $this->assertStringContainsString('pages 11 to 20 of scan.pdf', $e->getMessage());
            $this->assertStringContainsString('xref', $e->getMessage());
        }
    }

    public function test_the_documents_of_a_collection_are_listed_in_order_of_name_with_their_passages(): void
    {
        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->with('kb')->andReturn(true);
        $db->shouldReceive('getOrCreateCollection')->with('kb')->andReturn('cid');
        // PHP has already turned the key "2024" into a number here.
        $db->shouldReceive('countByField')->once()->with('cid', 'source_file')->andReturn(['員工手冊.pdf' => 42, 'manual.txt' => 7, '2024' => 3]);

        $this->assertSame([
            ['name' => '2024', 'passages' => 3],
            ['name' => 'manual.txt', 'passages' => 7],
            ['name' => '員工手冊.pdf', 'passages' => 42],
        ], (new IngestService($this->mockLlm(), $db))->listDocuments('kb'));
    }

    public function test_a_collection_without_documents_lists_nothing(): void
    {
        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->with('kb')->andReturn(true);
        $db->shouldReceive('getOrCreateCollection')->with('kb')->andReturn('cid');
        $db->shouldReceive('countByField')->andReturn([]);

        $this->assertSame([], (new IngestService($this->mockLlm(), $db))->listDocuments('kb'));
    }

    public function test_listing_a_collection_that_does_not_exist_is_an_error_and_creates_nothing(): void
    {
        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->with('kbb')->andReturn(false);
        $db->shouldNotReceive('getOrCreateCollection');
        $db->shouldNotReceive('countByField');

        $this->expectException(CollectionNotFoundException::class);

        (new IngestService($this->mockLlm(), $db))->listDocuments('kbb');
    }

    public function test_documents_can_be_listed_while_the_collection_is_being_ingested(): void
    {
        config(['rag.ingest_lock_wait' => 0]);
        Cache::lock('rag:ingest:' . md5('kb'), 60)->get();

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->with('kb')->andReturn(true);
        $db->shouldReceive('getOrCreateCollection')->with('kb')->andReturn('cid');
        $db->shouldReceive('countByField')->andReturn(['manual.txt' => 7]);

        $this->assertSame([['name' => 'manual.txt', 'passages' => 7]], (new IngestService($this->mockLlm(), $db))->listDocuments('kb'));
    }

    public function test_removing_from_a_collection_that_does_not_exist_is_an_error_and_creates_nothing(): void
    {
        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldReceive('collectionExists')->with('kbb')->andReturn(false);
        $db->shouldNotReceive('getOrCreateCollection');
        $db->shouldNotReceive('deleteByWhere');

        $this->expectException(CollectionNotFoundException::class);

        (new IngestService($this->mockLlm(), $db))->removeDocument('manual.txt', 'kbb');
    }

    public function test_a_document_can_be_removed_by_name(): void
    {
        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldReceive('collectionExists')->with('kb')->andReturn(true);
        $db->shouldReceive('getOrCreateCollection')->with('kb')->andReturn('cid');
        $db->shouldReceive('deleteByWhere')->once()->with('cid', ['source_file' => 'manual.txt'])->andReturn(7);

        $this->assertSame(7, (new IngestService($this->mockLlm(), $db))->removeDocument('manual.txt', 'kb'));
    }

    public function test_a_document_is_not_removed_while_the_collection_is_being_ingested(): void
    {
        config(['rag.ingest_lock_wait' => 0]);
        Cache::lock('rag:ingest:' . md5('kb'), 60)->get();

        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldNotReceive('deleteByWhere');

        $this->expectException(CollectionBusyException::class);

        (new IngestService($this->mockLlm(), $db))->removeDocument('manual.txt', 'kb');
    }

    public function test_the_collection_is_free_again_after_an_ingest_whether_it_worked_or_not(): void
    {
        $this->ingest($this->document('manual.txt'));
        $lock = Cache::lock('rag:ingest:' . md5('kb'), 60);
        $this->assertTrue($lock->get(), 'lock was not released after a successful ingest');
        $lock->release();

        try {
            $this->ingest($this->document('broken.txt'), $this->mockLlm(embedFails: true));
        } catch (\RuntimeException) {
        }
        $this->assertTrue(Cache::lock('rag:ingest:' . md5('kb'), 60)->get(), 'lock was not released after a failed ingest');
    }

    public function test_a_pdf_is_read_from_its_layout_with_headings_tables_and_ordinary_characters(): void
    {
        $this->requireProgram('pdftohtml');

        $added    = $this->ingest(dirname(__DIR__) . '/Fixtures/documents/產品與技術/AirPure-X1產品規格書.pdf');
        $passages = array_values(array_filter($added, fn(array $item) => $item['metadata']['chunk_type'] === 'text'));
        $text     = implode("\n", array_column($passages, 'text'));
        $outline  = array_values(array_filter($added, fn(array $item) => $item['metadata']['chunk_type'] === 'doc_outline'))[0]['text'];

        $this->assertSame('pdftohtml', $added[0]['metadata']['extract_engine']);
        // Headings come from size and boldness: the table's "6.2 kg" is a value, not a chapter.
        $this->assertSame("文件：AirPure-X1產品規格書.pdf\n章節：\n- 一、規格\n- 二、效能\n- 三、濾網\n- 四、保固", $outline);
        $sections = array_column(array_column($passages, 'metadata'), 'section');
        $this->assertContains('AirPure X1 產品規格書 › 一、規格', $sections);
        $this->assertEmpty(array_filter($sections, fn(string $section) => str_contains($section, 'kg')));
        $this->assertStringContainsString('重量 | 6.2 kg | 7.0 kg', $text);
        // The document number and the "PM12" drawn in the product picture stay apart.
        $this->assertStringContainsString('SPEC-X1-2026', $text);
        $this->assertDoesNotMatchRegularExpression('/SPEC-X1-2026[ \t]*PM/u', $text);
        // The font maps 示 and 文 to Kangxi radicals.
        $this->assertStringContainsString('示範科技', $text);
        $this->assertDoesNotMatchRegularExpression('/[\x{2F00}-\x{2FDF}]/u', $text);
    }

    public function test_a_word_processor_export_keeps_its_one_line_paragraphs_apart(): void
    {
        // Exported from Pages: nearly every paragraph is one line, so the most common distance between
        // lines is the one between paragraphs.
        $this->requireProgram('pdftohtml');

        $added = $this->ingest(dirname(__DIR__) . '/Fixtures/pdf/員工手冊-Pages匯出.pdf');
        $text  = implode("\n", array_column($added, 'text'));

        $this->assertStringContainsString("連續 3 天以上需附醫療證明。\n\n事假：一年內合計不超過 14 天，不給薪。", $text);
        $this->assertStringContainsString('滿 3 年給 14 天，滿 5 年給 15 天，之後每滿 1 年加 1 天', $text, 'a wrapped line is still joined');
        $this->assertStringContainsString('## 第三章 請假規定', $text);
    }

    public function test_a_scan_whose_text_layer_pdftohtml_does_not_report_is_read_with_pdftotext(): void
    {
        // Tesseract writes its text layer invisibly; pdftohtml reports the page without any text.
        Process::fake([
            'pdftohtml *' => Process::result('<?xml version="1.0"?><pdf2xml><page number="1" height="1262" width="892"></page></pdf2xml>'),
            '*'           => Process::result("AirPure X1 安裝說明，將主機放在平穩的地面，四周至少保留 30 公分空間。\f"),
        ]);

        $added = $this->ingest($this->document('scan-with-text.pdf', '%PDF-1.4'), ocr: $this->ocr(fn() => $this->fail('OCR was used')));

        $this->assertSame('pdftotext', $added[0]['metadata']['extract_engine']);
        $this->assertStringContainsString('四周至少保留 30 公分空間', $added[0]['text']);
    }

    public function test_the_plain_text_reader_can_be_chosen_and_still_keeps_codes_on_separate_lines_apart(): void
    {
        $this->requireProgram('pdftotext');
        config(['rag.pdf_reader' => 'text']);

        $added = $this->ingest(dirname(__DIR__) . '/Fixtures/documents/產品與技術/AirPure-X1產品規格書.pdf');
        $text  = implode("\n", array_column($added, 'text'));

        $this->assertSame('pdftotext', $added[0]['metadata']['extract_engine']);
        $this->assertDoesNotMatchRegularExpression('/SPEC-X1-2026[ \t]*PM/u', $text);
        // Without the layout the headings are guessed from the text, but "6.2 kg" is still a value.
        $this->assertStringNotContainsString('kg', implode(' ', array_column(array_column($added, 'metadata'), 'section')));
        $this->assertStringContainsString('示範科技', $text);
    }

    public function test_a_pdf_pdftohtml_cannot_read_is_read_with_pdftotext(): void
    {
        Process::fake([
            'pdftohtml *' => Process::result('', 'pdftohtml: command not found', 127),
            '*'           => Process::result("第一頁的內容，說明請假規定與流程。\f"),
        ]);

        $added = $this->ingest($this->document('handbook.pdf', '%PDF-1.4 not read in this test'));

        Process::assertRan(fn($process) => $process->command[0] === 'pdftohtml' && in_array('-xml', $process->command, true));
        $this->assertSame('pdftotext', $added[0]['metadata']['extract_engine']);
        $this->assertStringContainsString('第一頁的內容', $added[0]['text']);
    }

    public function test_pdf_text_comes_from_pdftotext_one_page_after_another(): void
    {
        config(['rag.pdf_reader' => 'text']);
        Process::fake(['*' => Process::result("第一頁的內容，說明請假規定與流程。\f第二頁的內容，說明出差費用的報銷方式。\f")]);

        $added = $this->ingest($this->document('handbook.pdf', '%PDF-1.4 not read in this test'));

        Process::assertRan(fn($process) => $process->command[0] === 'pdftotext' && in_array('-enc', $process->command, true));
        $text = implode("\n", array_column($added, 'text'));
        $this->assertStringContainsString('第一頁的內容', $text);
        $this->assertStringContainsString('第二頁的內容', $text);
        $this->assertStringNotContainsString("\f", $text);
    }

    public function test_pdf_falls_back_to_the_php_parser_when_pdftotext_is_missing(): void
    {
        Process::fake(['*' => Process::result('', 'pdftotext: command not found', 127)]);

        $added = $this->ingest($this->document('plain.pdf', $this->minimalPdf('Vacation policy for all employees')));

        $this->assertStringContainsString('Vacation policy for all employees', implode("\n", array_column($added, 'text')));
    }

    public function test_a_pdf_without_any_text_is_reported_as_needing_ocr(): void
    {
        config(['rag.index_files_without_text' => false]);
        Process::fake(['*' => Process::result("\f\f\f")]);

        $this->expectExceptionMessageMatches('/scan\.pdf contains no text.*OCR/');

        $this->ingest($this->document('scan.pdf', '%PDF-1.4 image only'));
    }

    public function test_a_pdf_whose_pages_all_have_text_does_not_go_through_ocr(): void
    {
        Process::fake(['*' => Process::result("這份文件本來就有文字層，內容是請假規定與流程。\f")]);

        $added = $this->ingest($this->document('text.pdf', '%PDF-1.4'), ocr: $this->ocr(fn() => $this->fail('OCR was used')));

        $this->assertSame('pdftotext', $added[0]['metadata']['extract_engine']);
    }

    public function test_scanned_pages_inside_a_pdf_with_text_are_read_with_ocr_and_put_back_in_place(): void
    {
        $ranges = $this->fakePdf([
            1 => '第一章 請假規定。員工請假應事先提出申請，並經主管核准後生效。',
            2 => '第二章 出差規定。出差前應填寫申請單，返回後七日內辦理報銷。',
            3 => '',
            4 => '',
            5 => '第三章 附則。本辦法經總經理核定後公布實施，修正時亦同。',
        ]);
        $seen = [];

        $added = $this->ingest($this->document('mixed.pdf', '%PDF-1.4'), ocr: $this->ocr(function (string $image) use (&$seen) {
            $seen[] = (int) preg_replace('/\D/', '', basename($image));

            return new OcrResult('附件掃描頁：這是第 ' . end($seen) . ' 頁蓋章簽核後掃描進來的內容。');
        }));

        // Only the two pages without text were turned into images and read.
        $this->assertSame([[3, 4]], $ranges->all());
        $this->assertSame([3, 4], $seen);

        $text = implode("\n", array_column($added, 'text'));
        $this->assertLessThan(mb_strpos($text, '第 3 頁蓋章'), mb_strpos($text, '第二章'));
        $this->assertLessThan(mb_strpos($text, '第 4 頁蓋章'), mb_strpos($text, '第 3 頁蓋章'));
        $this->assertLessThan(mb_strpos($text, '第三章'), mb_strpos($text, '第 4 頁蓋章'));

        $this->assertSame('pdftotext+ocr:fake', $added[0]['metadata']['extract_engine']);
        $this->assertSame([], $this->result->warnings);
        $this->assertSame([], glob(sys_get_temp_dir() . '/rag-ocr-*'));
    }

    public function test_scanned_pages_inside_a_pdf_with_text_are_pointed_out_when_ocr_is_off(): void
    {
        $this->fakePdf([
            1 => '第一章 請假規定。員工請假應事先提出申請，並經主管核准後生效。',
            2 => '',
            3 => "\n 3 \n",
            4 => '',
            5 => '第二章 出差規定。出差前應填寫申請單，返回後七日內辦理報銷。',
            6 => '',
        ]);

        $added = $this->ingest($this->document('mixed.pdf', '%PDF-1.4'));

        $this->assertStringContainsString('第二章 出差規定', implode("\n", array_column($added, 'text')));
        $this->assertSame('pdftotext', $added[0]['metadata']['extract_engine']);
        $this->assertCount(1, $this->result->warnings);
        $this->assertStringStartsWith('pages 2–4, 6 have little or no text.', $this->result->warnings[0]);
        $this->assertStringContainsString('OCR_DRIVER', $this->result->warnings[0]);
        Process::assertDidntRun(fn($process) => $process->command[0] === 'pdftoppm');
    }

    public function test_the_warning_about_pages_without_text_reads_right_for_one_page_and_for_many(): void
    {
        $text = '這一頁有文字層，內容是公司的各項規定與說明事項。';

        $this->fakePdf([1 => $text, 2 => '', 3 => $text]);
        $this->ingest($this->document('one.pdf', '%PDF-1.4'));
        $this->assertStringStartsWith('page 2 has little or no text. If it is a scan', $this->result->warnings[0]);

        // Every other page of 40: twenty separate pages, more than the list spells out.
        $pages = [];
        for ($page = 1; $page <= 40; $page++) {
            $pages[$page] = $page % 2 === 0 ? '' : $text;
        }
        $this->fakePdf($pages);
        $this->ingest($this->document('many.pdf', '%PDF-1.4'));
        $this->assertStringStartsWith('20 pages (2, 4, 6, 8, 10, 12, 14, 16, 18, 20, 22, 24 and more) have little or no text.', $this->result->warnings[0]);
    }

    public function test_a_page_that_could_not_be_rendered_does_not_shift_the_pages_after_it(): void
    {
        $text = '這一頁有文字層，內容是公司的各項規定與說明事項。';
        $this->fakePdf([1 => $text, 2 => '', 3 => '', 4 => '', 5 => $text], unrenderable: [3]);

        $added = $this->ingest($this->document('mixed.pdf', '%PDF-1.4'), ocr: $this->ocr(
            fn(string $image) => new OcrResult('掃描頁第 ' . (int) preg_replace('/\D/', '', basename($image)) . ' 頁辨識出來的文字，長度足夠成為段落。')
        ));

        $text = implode("\n", array_column($added, 'text'));
        $this->assertStringContainsString('掃描頁第 2 頁', $text);
        $this->assertStringContainsString('掃描頁第 4 頁', $text);
        $this->assertStringNotContainsString('掃描頁第 3 頁', $text);
        $this->assertSame(['pages 2–4: could not all be turned into images for OCR, so some of it may be missing'], $this->result->warnings);
    }

    public function test_a_pages_own_few_characters_are_kept_unless_ocr_read_them_too(): void
    {
        $this->fakePdf([
            1 => '員工手冊',                                                       // a title page: OCR finds nothing more
            2 => '第一章 請假規定。員工請假應事先提出申請，並經主管核准後生效。',
            3 => '第 3 頁',                                                        // a stamped page number, which OCR reads as well
            4 => '',                                                              // a blank page
            5 => "附件一\n第 5 頁",                                                // a caption OCR misses, and a page number it reads
        ]);

        $added = $this->ingest($this->document('mixed.pdf', '%PDF-1.4'), ocr: $this->ocr(fn(string $image) => match ((int) preg_replace('/\D/', '', basename($image))) {
            1 => new OcrResult('員 工'),
            3 => new OcrResult('這一頁是簽核完成後掃描進來的出差申請單。 第3頁'),
            4 => new OcrResult(''),
            5 => new OcrResult('這一頁是蓋章之後掃描進來的年度營業報告書。 第 5 頁'),
        }));

        $text = implode("\n", array_column($added, 'text'));
        $this->assertStringContainsString('員工手冊', $text);
        $this->assertStringNotContainsString('員 工', $text);
        $this->assertStringContainsString('掃描進來的出差申請單', $text);
        $this->assertSame(1, mb_substr_count(preg_replace('/\s+/u', '', $text), '第3頁'));
        $this->assertSame(1, mb_substr_count(preg_replace('/\s+/u', '', $text), '第5頁'));
        $this->assertLessThan(mb_strpos($text, '年度營業報告書'), mb_strpos($text, '附件一'));
        $this->assertSame(['page 4: no text was found, with OCR either (blank pages, or pages OCR could not read)'], $this->result->warnings);
    }

    public function test_pages_to_read_with_ocr_are_rendered_run_by_run_ten_at_most(): void
    {
        $pages = array_fill(1, 18, '這一頁有文字層，內容是公司的各項規定與說明事項。');
        foreach ([2, ...range(5, 16)] as $scanned) {
            $pages[$scanned] = '';
        }
        $ranges = $this->fakePdf($pages);

        $this->ingest($this->document('mixed.pdf', '%PDF-1.4'), ocr: $this->ocr(fn() => new OcrResult('這是掃描頁辨識出來的文字內容，長度足夠成為一個段落。')));

        $this->assertSame([[2, 2], [5, 14], [15, 16]], $ranges->all());
        $this->assertSame([], $this->result->warnings);
    }

    public function test_a_scanned_pdf_is_read_page_by_page_in_order(): void
    {
        $this->fakeScannedPdf(pages: 12);
        $seen = [];

        $added = $this->ingest($this->document('scan.pdf', '%PDF-1.4'), ocr: $this->ocr(function (string $image) use (&$seen) {
            $seen[] = basename($image);

            return new OcrResult('這是掃描檔第 ' . count($seen) . ' 頁辨識出來的文字內容。');
        }));

        $this->assertSame(range(1, 12), array_map(fn($name) => (int) preg_replace('/\D/', '', $name), $seen));

        $text = implode("\n", array_column($added, 'text'));
        $this->assertLessThan(mb_strpos($text, '第 2 頁'), mb_strpos($text, '第 1 頁'));
        $this->assertLessThan(mb_strpos($text, '第 12 頁'), mb_strpos($text, '第 11 頁'));
        $this->assertSame('ocr:fake', $added[0]['metadata']['extract_engine']);
        $this->assertSame([], $this->result->warnings);

        // Pages are turned into images ten at a time, and none are left behind.
        Process::assertRanTimes(fn($process) => $process->command[0] === 'pdftoppm', 2);
        $this->assertSame([], glob(sys_get_temp_dir() . '/rag-ocr-*'));
    }

    public function test_pages_ocr_could_not_fully_read_are_listed_as_warnings(): void
    {
        $this->fakeScannedPdf(pages: 4);
        $page = 0;

        $this->ingest($this->document('scan.pdf', '%PDF-1.4'), ocr: $this->ocr(function () use (&$page) {
            return match (++$page) {
                2       => new OcrResult(''),
                3       => new OcrResult('這一頁只辨識到一半，後面的內容被截斷了。', truncated: true),
                4       => throw new OcrException('request timed out'),
                default => new OcrResult('這一頁辨識正常，內容是請假規定與流程。'),
            };
        }));

        $this->assertSame([
            'page 2: no text was recognised',
            'page 3: the OCR model stopped before the end of the page, so text is missing',
            'page 4: OCR failed, the page was left out (request timed out)',
        ], $this->result->warnings);
    }

    public function test_what_the_ocr_engine_says_about_its_own_set_up_is_a_warning_once_a_document(): void
    {
        $this->fakeScannedPdf(pages: 4);
        $page = 0;

        $this->ingest($this->document('scan.pdf', '%PDF-1.4'), ocr: $this->ocr(function () use (&$page) {
            return new OcrResult('這是掃描檔第 ' . ++$page . ' 頁辨識出來的文字內容。', notes: $page === 2 ? [] : ['the engine could not tell which way up the pages are']);
        }));

        $this->assertSame(['the engine could not tell which way up the pages are'], $this->result->warnings);
    }

    public function test_an_images_ocr_note_is_a_warning_too(): void
    {
        $this->ingest($this->document('notice.jpg', 'image bytes'), ocr: $this->ocr(
            fn() => new OcrResult('公告：下週一起調整上班時間，詳情請見內文。', notes: ['the engine could not tell which way up the pages are'])
        ));

        $this->assertSame(['the engine could not tell which way up the pages are'], $this->result->warnings);
    }

    public function test_a_short_scan_ocr_failed_on_is_an_error_not_a_file_without_text(): void
    {
        $this->fakeScannedPdf(pages: 2);

        $this->expectException(\Lzhx00\RagCore\Exceptions\ServiceException::class);
        $this->expectExceptionMessageMatches('/failed on 2 of 2 pages of scan\.pdf/');

        $this->ingest($this->document('scan.pdf', '%PDF-1.4'), ocr: $this->ocr(fn() => throw new OcrException('connection refused')));
    }

    public function test_a_scan_is_given_up_when_ocr_keeps_failing(): void
    {
        $this->fakeScannedPdf(pages: 8);
        $calls = 0;

        try {
            $this->ingest($this->document('scan.pdf', '%PDF-1.4'), ocr: $this->ocr(function () use (&$calls) {
                $calls++;
                throw new OcrException('connection refused');
            }));
            $this->fail('The ingest should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/OCR failed on 3 pages in a row.*connection refused/', $e->getMessage());
        }

        $this->assertSame(3, $calls);
        $this->assertSame([], glob(sys_get_temp_dir() . '/rag-ocr-*'));
    }

    public function test_an_image_file_is_read_with_ocr(): void
    {
        $added = $this->ingest($this->document('notice.jpg', 'image bytes'), ocr: $this->ocr(fn() => new OcrResult('公告：下週一起調整上班時間，詳情請見內文。')));

        $this->assertStringContainsString('調整上班時間', $added[0]['text']);
        $this->assertSame('ocr:fake', $added[0]['metadata']['extract_engine']);
        $this->assertSame('jpg', $added[0]['metadata']['source_ext']);
    }

    public function test_an_image_file_is_rejected_with_a_reason_when_ocr_is_off(): void
    {
        config(['rag.index_files_without_text' => false]);
        $this->expectExceptionMessageMatches('/notice\.png is an image, which needs OCR.*OCR_DRIVER/');

        $this->ingest($this->document('notice.png', 'image bytes'));
    }

    public function test_an_image_with_no_text_in_it_is_not_ingested_when_files_without_text_are_turned_off(): void
    {
        config(['rag.index_files_without_text' => false]);
        $this->expectExceptionMessageMatches('/found no text in photo\.png/');

        $this->ingest($this->document('photo.png', 'image bytes'), ocr: $this->ocr(fn() => new OcrResult("  \n")));
    }

    public function test_a_file_without_text_is_stored_by_its_name_with_a_warning(): void
    {
        $added = $this->ingest($this->document('產品情境圖-客廳.jpg', 'image bytes'), ocr: $this->ocr(fn() => new OcrResult("  \n")));

        $this->assertCount(1, $added);
        $this->assertSame('file', $added[0]['metadata']['chunk_type']);
        $this->assertStringContainsString('產品情境圖-客廳.jpg', $added[0]['text']);
        $this->assertTrue($this->result->fileOnly);
        $this->assertMatchesRegularExpression('/found no text in 產品情境圖-客廳\.jpg\. Only its name was stored/', $this->result->warnings[0]);
    }

    public function test_an_image_and_a_scan_with_ocr_off_are_stored_by_their_names_too(): void
    {
        $this->ingest($this->document('notice.png', 'image bytes'));
        $this->assertTrue($this->result->fileOnly);
        $this->assertStringContainsString('needs OCR', $this->result->warnings[0]);

        Process::fake(['*' => Process::result("\f\f\f")]);
        $added = $this->ingest($this->document('scan.pdf', '%PDF-1.4 image only'));
        $this->assertSame('file', $added[0]['metadata']['chunk_type']);
        $this->assertStringContainsString('contains no text', $this->result->warnings[0]);
    }

    public function test_a_document_with_text_is_not_marked_file_only_and_its_name_is_embedded_with_each_passage(): void
    {
        $embedded = [];
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('embedModel')->andReturn('test-embed');
        $llm->shouldReceive('embedMany')->andReturnUsing(function (array $texts) use (&$embedded) {
            $embedded = array_merge($embedded, $texts);

            return array_fill(0, count($texts), [0.1, 0.2]);
        });

        $added = $this->ingest($this->document('請假_規定-2026.txt', '病假全年以三十天為限，超過三天要附醫療證明。'), $llm);

        $this->assertFalse($this->result->fileOnly);
        $this->assertSame('病假全年以三十天為限，超過三天要附醫療證明。', $added[0]['text'], 'the stored text is unchanged');
        $this->assertSame("請假 規定 2026\n病假全年以三十天為限，超過三天要附醫療證明。", $embedded[0]);
    }

    public function test_a_failed_embedding_batch_is_retried_one_text_at_a_time(): void
    {
        $llm = $this->mockLlm(embedManyFails: true);

        $added = $this->ingest($this->document('manual.txt'), $llm);

        $this->assertCount(1, $added);
        $this->assertSame([0.1, 0.2], $added[0]['embedding']);
    }

    public function test_word_documents_are_stored_without_their_style_definitions(): void
    {
        $dir = base_path(self::DOCS . '/input');
        File::ensureDirectoryExists($dir);

        $word    = new \PhpOffice\PhpWord\PhpWord();
        $section = $word->addSection();
        $section->addTitle('保養作業標準書', 1);
        $section->addText('每月第一個星期一由設備工程師執行保養，並記錄於保養紀錄表。');
        $table = $section->addTable();
        $table->addRow();
        $table->addCell(2000)->addText('E-101');
        $table->addCell(4000)->addText('更換吸嘴濾芯');
        \PhpOffice\PhpWord\IOFactory::createWriter($word, 'Word2007')->save($dir . '/sop.docx');

        $added = [];
        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldReceive('getOrCreateCollection')->andReturn('cid');
        $db->shouldReceive('deleteByWhere')->andReturn(0);
        $db->shouldReceive('add')->andReturnUsing(function (string $cid, array $items) use (&$added) {
            $added = array_merge($added, $items);
        });

        (new IngestService($this->mockLlm(), $db))->ingestFile($dir . '/sop.docx', 'kb');

        $text = implode("\n", array_column($added, 'text'));
        $this->assertStringContainsString('每月第一個星期一由設備工程師執行保養', $text);
        $this->assertStringContainsString('E-101 | 更換吸嘴濾芯', $text);
        $this->assertStringNotContainsString('{', $text, 'style rules leaked into the text');
        $this->assertStringNotContainsString('PHPWord', $text);
    }

    // ── Splitting, passage order, chapters ────────────────────────────────────

    public function test_documents_are_cut_at_their_headings(): void
    {
        config(['rag.chunk_chars' => 200]);
        $llm = $this->mockLlm();

        $added = $this->ingest($this->document('guide.md', $this->threeChapters()), $llm);

        $llm->shouldNotHaveReceived('chat');

        $passages = array_values(array_filter($added, fn($item) => $item['metadata']['chunk_type'] === 'text'));
        $this->assertCount(3, $passages);
        // The title is too short to stand alone, so it stays with the first chapter.
        $this->assertStringStartsWith("# 員工手冊\n\n## 第一章 請假", $passages[0]['text']);
        $this->assertStringStartsWith('## 第二章 出差', $passages[1]['text']);
        $this->assertSame('structure', $passages[0]['metadata']['chunk_source']);
    }

    public function test_each_passage_records_its_order_its_chapter_and_the_size_of_its_document(): void
    {
        config(['rag.chunk_chars' => 200]);

        $added    = $this->ingest($this->document('guide.md', $this->threeChapters()));
        $passages = array_values(array_filter($added, fn($item) => isset($item['metadata']['chunk_index'])));
        $meta     = array_column($passages, 'metadata');

        $this->assertSame([0, 1, 2], array_column($meta, 'chunk_index'));
        // Chapter 0 is whatever comes before the first chapter: here, the title.
        $this->assertSame([[0, 1], [2], [3]], array_column($meta, 'section_ids'));
        $this->assertSame('員工手冊 › 第二章 出差', $meta[1]['section']);
        $this->assertSame(array_sum(array_map('mb_strlen', array_column($passages, 'text'))), $meta[0]['doc_chars']);
    }

    public function test_a_document_gets_one_extra_passage_listing_its_chapters(): void
    {
        config(['rag.chunk_chars' => 200]);

        $added   = $this->ingest($this->document('guide.md', $this->threeChapters()));
        $outline = array_values(array_filter($added, fn($item) => $item['metadata']['chunk_type'] === 'doc_outline'));

        $this->assertCount(1, $outline);
        $this->assertSame("文件：guide.md\n章節：\n- 第一章 請假\n- 第二章 出差\n- 第三章 資安", $outline[0]['text']);
        // It is not part of the document's text, so it has no place in the order.
        $this->assertArrayNotHasKey('chunk_index', $outline[0]['metadata']);
    }

    public function test_a_passage_from_the_middle_of_a_chapter_is_embedded_with_its_headings(): void
    {
        config(['rag.chunk_chars' => 100]);
        $embedded = [];
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('embedModel')->andReturn('test-embed');
        $llm->shouldReceive('embedMany')->andReturnUsing(function (array $texts) use (&$embedded) {
            $embedded = array_merge($embedded, $texts);

            return array_fill(0, count($texts), [0.1, 0.2]);
        });

        $content = "# 員工手冊\n\n## 第一章 請假\n\n" . str_repeat('特別休假的天數依年資計算。', 12) . "\n\n" . str_repeat('病假全年以三十天為限。', 12);
        $added   = $this->ingest($this->document('guide.md', $content), $llm);

        $second = $added[1];
        $this->assertStringStartsWith('病假全年', $second['text'], 'the stored text is the document as written');
        $this->assertContains("guide\n員工手冊 › 第一章 請假\n" . $second['text'], $embedded);
    }

    public function test_lines_a_pdf_page_broke_in_mid_sentence_are_joined(): void
    {
        Process::fake(['*' => Process::result(
            "第一章 請假規定\n"
            . "特別休假：到職滿一年者每年七天，滿三年者每年十四天，滿十年者每年二十\n"
            . "天。特休須於年度結束前休畢，未休完的天數折算工資，不得遞延至次年度使\n"
            . "用。\n\f"
        )]);

        $added = $this->ingest($this->document('handbook.pdf', '%PDF-1.4'));

        $this->assertStringContainsString('每年二十天。特休須於', $added[0]['text']);
        $this->assertStringContainsString('至次年度使用。', $added[0]['text']);
        $this->assertStringContainsString("第一章 請假規定\n特別休假", $added[0]['text']);
    }

    public function test_an_ingest_never_asks_the_chat_model(): void
    {
        config(['rag.chunk_chars' => 200]);
        $llm = $this->mockLlm();

        $this->ingest($this->document('guide.md', $this->threeChapters()), $llm);

        $llm->shouldNotHaveReceived('chat');
    }

    public function test_the_outline_passage_can_be_left_out(): void
    {
        config(['rag.chunk_chars' => 200, 'rag.outline' => false]);

        $added = $this->ingest($this->document('guide.md', $this->threeChapters()));

        $this->assertCount(3, $added);
        $this->assertNotContains('doc_outline', array_map(fn($item) => $item['metadata']['chunk_type'], $added));
    }

    public function test_a_document_without_headings_gets_no_outline_passage(): void
    {
        config(['rag.chunk_chars' => 100]);

        $added = $this->ingest($this->document('notes.txt', implode("\n\n", array_fill(0, 5, str_repeat('沒有任何標題的一段文字。', 12)))));

        $this->assertGreaterThanOrEqual(3, count($added));
        $this->assertNotContains('doc_outline', array_map(fn($item) => $item['metadata']['chunk_type'], $added));
    }

    private function threeChapters(): string
    {
        $body = fn(string $sentence) => str_repeat($sentence, 12);

        return "# 員工手冊\n\n"
            . "## 第一章 請假\n\n" . $body('特別休假的天數依年資計算。') . "\n\n"
            . "## 第二章 出差\n\n" . $body('出差費用須於十個工作天內報銷。') . "\n\n"
            . "## 第三章 資安\n\n" . $body('密碼每九十天須更換一次。');
    }

    private function requireProgram(string $name): void
    {
        if (trim((string) shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null')) === '') {
            $this->markTestSkipped("{$name} (Poppler) is not installed.");
        }
    }

    /** Ingest one file with a vector DB that records what was added. */
    private function ingest(string $path, ?Mockery\MockInterface $llm = null, ?OcrEngine $ocr = null, ?string $name = null): array
    {
        $added = [];
        $db = Mockery::mock(VectorDbInterface::class);
        $db->shouldReceive('collectionExists')->andReturn(true)->byDefault();
        $db->shouldReceive('getOrCreateCollection')->andReturn('cid');
        $db->shouldReceive('deleteByWhere')->andReturn(0);
        $db->shouldReceive('add')->andReturnUsing(function (string $cid, array $items) use (&$added) {
            $added = array_merge($added, $items);
        });

        $this->result = (new IngestService($llm ?? $this->mockLlm(), $db, $ocr))->ingestFile($path, 'kb', $name);

        return $added;
    }

    /** An OCR engine that answers with whatever $read returns for each image. */
    private function ocr(\Closure $read): OcrEngine
    {
        return new class($read) implements OcrEngine {
            public function __construct(private \Closure $read) {}

            public function name(): string
            {
                return 'fake';
            }

            public function recognize(string $imagePath): OcrResult
            {
                return ($this->read)($imagePath);
            }
        };
    }

    /** pdftotext finds no text; pdftoppm writes one image per page, the way the real program names them. */
    private function fakeScannedPdf(int $pages): void
    {
        Process::fake(function ($process) use ($pages) {
            $command = $process->command;
            if ($command[0] !== 'pdftoppm') {
                return Process::result(str_repeat("\f", $pages));
            }

            $first = (int) $command[array_search('-f', $command, true) + 1];
            $last  = (int) $command[array_search('-l', $command, true) + 1];
            if ($first > $pages) {
                return Process::result('', "Wrong page range given: the first page ({$first}) can not be after the last page ({$pages}).", 99);
            }

            for ($page = $first; $page <= min($last, $pages); $page++) {
                file_put_contents(sprintf('%s-%0' . strlen((string) $pages) . 'd.png', end($command), $page), 'png');
            }

            return Process::result('');
        });
    }

    /**
     * A PDF whose pages have the given text ('' for a scanned page); pdftoppm writes an image for
     * each page asked for, named the way the real program names them.
     *
     * @param  array<int, string> $pages  by page number, from 1
     * @return \Illuminate\Support\Collection  the page ranges pdftoppm was asked for, filled in as it runs
     */
    private function fakePdf(array $pages, array $unrenderable = []): \Illuminate\Support\Collection
    {
        $ranges = collect();

        Process::fake(function ($process) use ($pages, $ranges, $unrenderable) {
            $command = $process->command;
            if ($command[0] !== 'pdftoppm') {
                return Process::result(implode("\f", $pages) . "\f");
            }

            $first = (int) $command[array_search('-f', $command, true) + 1];
            $last  = (int) $command[array_search('-l', $command, true) + 1];
            $ranges->push([$first, $last]);

            for ($page = $first; $page <= min($last, count($pages)); $page++) {
                if (in_array($page, $unrenderable, true)) continue;
                file_put_contents(sprintf('%s-%0' . strlen((string) count($pages)) . 'd.png', end($command), $page), 'png');
            }

            return Process::result('');
        });

        return $ranges;
    }

    /** A one-page PDF with a text layer, small enough to build by hand. */
    private function minimalPdf(string $text): string
    {
        $stream  = "BT /F1 12 Tf 72 720 Td ({$text}) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf     = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$object}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private function document(string $name, string $content = '這是一份用來測試重複入庫的文件內容，長度足夠成為一個段落。'): string
    {
        $dir = base_path(self::DOCS . '/input');
        File::ensureDirectoryExists($dir);
        File::put($dir . '/' . $name, $content);

        return $dir . '/' . $name;
    }

    private function mockLlm(bool $embedFails = false, bool $embedManyFails = false): Mockery\MockInterface
    {
        $llm = Mockery::mock(LLMClient::class);
        // An ingest has no reason to talk to the chat model; tests that care assert it was not called.
        $llm->shouldReceive('chat')->andReturn('')->byDefault();
        $llm->shouldReceive('chatModel')->andReturn('test-model');
        $llm->shouldReceive('embedModel')->andReturn('test-embed');

        $embed = $llm->shouldReceive('embed');
        $embedFails ? $embed->andThrow(new \RuntimeException('embedding down')) : $embed->andReturn([0.1, 0.2]);

        $embedMany = $llm->shouldReceive('embedMany');
        $embedFails || $embedManyFails
            ? $embedMany->andThrow(new \RuntimeException('embedding down'))
            : $embedMany->andReturnUsing(fn(array $texts) => array_fill(0, count($texts), [0.1, 0.2]));

        return $llm;
    }
}
