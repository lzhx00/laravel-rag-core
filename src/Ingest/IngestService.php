<?php

namespace Lzhx00\RagCore\Ingest;

use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Ocr\NoOcr;
use Lzhx00\RagCore\Ocr\OcrEngine;
use Lzhx00\RagCore\Ocr\OcrResult;
use Lzhx00\RagCore\Rag\VerifiedAnswers;
use Lzhx00\RagCore\TextSplitter\CjkCompatibility;
use Lzhx00\RagCore\TextSplitter\DocumentOutline;
use Lzhx00\RagCore\TextSplitter\LineUnwrapper;
use Lzhx00\RagCore\TextSplitter\StructureSplitter;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Lzhx00\RagCore\Exceptions\CollectionNotFoundException;
use Lzhx00\RagCore\Exceptions\DocumentException;
use Lzhx00\RagCore\Exceptions\NoTextException;
use Lzhx00\RagCore\Exceptions\RagException;
use Lzhx00\RagCore\Exceptions\ServiceException;

use Smalot\PdfParser\Parser as PdfParser;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use PhpOffice\PhpSpreadsheet\IOFactory as SpreadsheetIOFactory;

class IngestService
{
    /** Texts per embedding request. */
    private const EMBED_BATCH = 32;

    /** Longer than any single step (one chat or embedding request); refreshed between steps. */
    private const LOCK_SECONDS = 600;

    /** Files read with OCR. In a PDF, only the pages without text of their own go through OCR. */
    private const IMAGE_EXTS = ['png', 'jpg', 'jpeg', 'bmp', 'webp', 'tif', 'tiff'];

    /** PDF pages turned into images at a time, so a long scan never fills the disk. */
    private const OCR_PAGE_BATCH = 10;

    /** A PDF page with fewer characters than this has no text of its own to speak of: a scan, a picture, a blank. */
    private const PDF_BARE_PAGE_CHARS = 20;

    /** This many pages failing one after another means the OCR engine is down, not that a page is bad. */
    private const OCR_MAX_FAILURES_IN_A_ROW = 3;

    /** Held while a file is being ingested. */
    private ?Lock $lock = null;

    private OcrEngine $ocr;

    /** What read the current file's text; stored with its chunks. */
    private string $extractedWith = '';

    /** The current file's text came from the PDF's layout, with its headings already marked. */
    private bool $fromLayout = false;

    /** Things about the current file the person ingesting it should check. */
    private array $warnings = [];

    /** The name the current file is stored under. */
    private string $docName = '';

    /** Chapter titles of the current file. */
    private array $chapters = [];

    public function __construct(
        private LLMClient        $llm,
        private VectorDbInterface $vectorDb,
        ?OcrEngine               $ocr = null,
        private ?VerifiedAnswers $verified = null,
    ) {
        $this->ocr = $ocr ?? new NoOcr();
    }

    // ── Public API ────────────────────────────────────────────────────────────

    /** File types that can be ingested, lower case, without the dot. */
    public const EXTENSIONS = ['txt', 'md', 'pdf', 'docx', 'xls', 'xlsx', ...self::IMAGE_EXTS];

    /**
     * Read a file, cut it into passages and store them in a collection. The file itself is left
     * where it is.
     *
     * A document is identified by its name: ingesting the same name again replaces what was
     * stored, and only once the new passages are ready to be written.
     *
     * @param string      $path  a full path (an uploaded file's temporary path, for instance), or just a
     *                           name, which is looked for in the documents folder (RAG_DOCUMENTS_DIR)
     * @param string|null $name  what to call the document; defaults to the file's own name. Give it when
     *                           the path does not carry the real name, as with an uploaded temporary file.
     *                           The file type is taken from this name.
     *
     * @throws \InvalidArgumentException when there is no such file
     * @throws CollectionBusyException   when another ingest holds the collection
     */
    public function ingestFile(string $path, string $collection, ?string $name = null): IngestResult
    {
        $file = DocumentsFolder::locate($path);

        if ($file === null || !is_file($file)) {
            throw new \InvalidArgumentException(DocumentsFolder::notFound($path));
        }

        return $this->withLock($collection, fn() => $this->doIngestFile($file, $collection, $name ?? basename($file)));
    }

    /**
     * The documents a collection holds, in order of name.
     *
     * It reads what is stored at that moment and does not wait for an ingest. While a document is
     * being ingested again, its old and its new passages are both there and both counted.
     *
     * @return array<int, array{name: string, passages: int}>
     *
     * @throws CollectionNotFoundException when there is no such collection
     */
    public function listDocuments(string $collection): array
    {
        if (!$this->vectorDb->collectionExists($collection)) {
            throw CollectionNotFoundException::named($collection);
        }

        $counts = $this->vectorDb->countByField($this->vectorDb->getOrCreateCollection($collection), 'source_file');

        $documents = [];
        foreach ($counts as $name => $passages) {
            // PHP turns a key such as "2024" into a number; a document's name is always text.
            $documents[] = ['name' => (string) $name, 'passages' => $passages];
        }

        usort($documents, fn(array $a, array $b) => strcmp($a['name'], $b['name']));

        return $documents;
    }

    /**
     * Remove a document from a collection.
     *
     * @return int  how many passages were removed; 0 when the collection has no such document
     *
     * @throws CollectionBusyException when an ingest holds the collection
     */
    public function removeDocument(string $name, string $collection): int
    {
        return $this->withLock($collection, function () use ($name, $collection) {
            if (!$this->vectorDb->collectionExists($collection)) {
                throw CollectionNotFoundException::named($collection);
            }

            $removed = $this->vectorDb->deleteByWhere($this->vectorDb->getOrCreateCollection($collection), ['source_file' => $name]);

            if ($removed > 0) {
                $this->markStale($collection, $name, "{$name} was removed");
            }

            return $removed;
        });
    }

    /**
     * Remove every document from a collection. Answers confirmed for it go stale with them.
     *
     * @throws CollectionBusyException when an ingest holds the collection
     */
    public function clearCollection(string $collection): void
    {
        $this->withLock($collection, function () use ($collection) {
            $this->vectorDb->clearCollection($collection);
            $this->markStale($collection, null, "Collection '{$collection}' was cleared");
        });
    }

    /** The documents are already gone when this runs, so a failure here says so. */
    private function markStale(string $collection, ?string $name, string $done): void
    {
        try {
            $this->verified?->invalidate($collection, $name);
        } catch (\Throwable $e) {
            throw new RagException("{$done}, but the answers confirmed against it could not be marked out of date and may still be used: " . $e->getMessage(), 0, $e);
        }
    }

    /** One writer per collection at a time. */
    private function withLock(string $collection, \Closure $work): mixed
    {
        $lock = Cache::lock('rag:ingest:' . md5($collection), self::LOCK_SECONDS);

        try {
            $lock->block((int) config('rag.ingest_lock_wait', 10));
        } catch (LockTimeoutException) {
            throw new CollectionBusyException(
                "Collection '{$collection}' is being ingested by another process. If that run was interrupted, "
                . 'its lock clears by itself within ' . (int) ceil(self::LOCK_SECONDS / 60) . ' minutes.'
            );
        }

        $this->lock = $lock;

        try {
            return $work();
        } finally {
            $this->lock = null;
            $lock->release();
        }
    }

    /**
     * Called between the slow steps so a long ingest keeps its lock, while the lock of a run
     * that died still expires on its own.
     */
    private function keepLock(): void
    {
        try {
            $this->lock?->refresh(self::LOCK_SECONDS);
        } catch (\Throwable) {
            // Not every cache store can extend a lock; the ingest itself is unaffected.
        }
    }

    // ── Core pipeline ────────────────────────────────────────────────────────

    private function doIngestFile(string $path, string $collection, string $name): IngestResult
    {
        $ext           = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $this->docName = $name;

        $this->extractedWith = '';
        $this->fromLayout    = false;
        $this->warnings      = [];
        $this->chapters      = [];

        if (!in_array($ext, self::EXTENSIONS, true)) {
            throw new DocumentException("Unsupported file type '{$ext}' ({$name}). Supported: " . implode(', ', self::EXTENSIONS) . '.');
        }

        // A name the vector DB cannot use, or a vector DB that is not there, is found out now
        // rather than after a long document has been read and embedded. Nothing is created yet.
        $this->vectorDb->collectionExists($collection);

        // 1. Extract text / build raw items
        try {
            $items = in_array($ext, ['xls', 'xlsx'], true)
                ? $this->buildExcelItems($path)
                : $this->buildTextItems($path, $ext);

            $items = array_values(array_filter(
                array_map(fn(array $item) => array_merge($item, ['text' => trim((string) ($item['text'] ?? ''))]), $items),
                fn(array $item) => $item['text'] !== '',
            ));

            if ($items === []) {
                throw new NoTextException("No usable content extracted from {$name}");
            }
        } catch (NoTextException $e) {
            if (!config('rag.index_files_without_text', true)) throw $e;

            // Found by its name, rather than not at all.
            $this->warnings[] = $e->getMessage() . '. Only its name was stored, so it can be found by name (RAG_INDEX_FILES_WITHOUT_TEXT).';
            $items = [$this->fileItem($name)];
        } catch (RagException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // What is left are errors of the libraries that read PDF, Word and Excel files.
            throw new DocumentException("{$name} could not be read: " . $e->getMessage(), 0, $e);
        }

        $fileOnly = ($items[0]['meta']['chunk_type'] ?? '') === 'file';

        if (!$fileOnly && config('rag.outline', true) && !in_array($ext, ['xls', 'xlsx'], true) && ($outline = $this->outlineItem($name, $items)) !== null) {
            $items[] = $outline;
        }

        // The file's name is often the best clue to what is in it ("產品情境圖-客廳.jpg"). It is added
        // to what is embedded, not to the stored text.
        $title = $this->nameForSearch($name);
        foreach ($items as $i => $item) {
            if ($title !== '' && !$fileOnly && ($item['meta']['chunk_type'] ?? '') !== 'doc_outline') {
                $items[$i]['embed_text'] = $title . "\n" . ($item['embed_text'] ?? $item['text']);
            }
        }

        // 2. Embedding. Every passage has to succeed, or nothing is stored.
        $embedded = $this->embedItems($items, $name);

        // 3. Write to vector DB. A file is identified by its name. The new passages are written
        //    first, marked with this ingest's id; only when all of them are in are the passages
        //    of earlier ingests removed. If writing fails part-way, what was written is taken
        //    back and the earlier version is still complete.
        $collectionId = $this->vectorDb->getOrCreateCollection($collection);
        $ingestId     = (string) Str::uuid();
        $sourceMeta   = $this->buildSourceMeta($path, $ext, $collection) + ['ingest_id' => $ingestId];

        try {
            $written = $this->writeEmbedded($collectionId, $embedded, $sourceMeta);
        } catch (\Throwable $e) {
            try {
                $this->vectorDb->deleteByWhere($collectionId, ['source_file' => $name, 'ingest_id' => $ingestId]);
            } catch (\Throwable $cleanup) {
                Log::warning('IngestService: could not take back a partly written ingest', ['file' => $name, 'ingest_id' => $ingestId, 'error' => $cleanup->getMessage()]);

                throw new ServiceException(
                    "Writing {$name} to the vector DB failed, and the part that was written could not be taken back. "
                    . 'An earlier version of it is still there; ingest the file again to clear the leftover. ' . $e->getMessage(),
                    0,
                    $e,
                );
            }

            throw new ServiceException("Writing {$name} to the vector DB failed, so nothing was changed; an earlier version of it is still there. " . $e->getMessage(), 0, $e);
        }

        try {
            $replaced = $this->vectorDb->deleteByWhere($collectionId, ['source_file' => $name], ['ingest_id' => $ingestId]);
        } catch (\Throwable $e) {
            throw new ServiceException("{$name} was written, but its earlier version could not be removed, so both are stored now. Ingest it again to clear the old one. " . $e->getMessage(), 0, $e);
        }

        if ($replaced > 0 && $fileOnly) {
            $this->warnings[] = "the {$replaced} passages of the earlier version were replaced by this record of its name";
        }

        // The document changed: answers confirmed against its old text can no longer be trusted.
        if ($replaced > 0) {
            try {
                $this->verified?->invalidate($collection, $name);
            } catch (\Throwable $e) {
                $this->warnings[] = 'answers confirmed against the earlier version could not be marked out of date: ' . mb_substr($e->getMessage(), 0, 200);
            }
        }

        return new IngestResult($name, $collection, $written, $replaced, $this->warnings, $fileOnly);
    }

    // ── Text extraction ───────────────────────────────────────────────────────

    private function buildTextItems(string $path, string $ext): array
    {
        $text = $this->normalizeText($this->extractPlainText($path, $ext));

        // Text read from the layout is already in paragraphs, with its headings marked; guessing
        // either from the text alone would only undo that.
        if (!$this->fromLayout && ($ext === 'pdf' || in_array($ext, self::IMAGE_EXTS, true))) {
            $text = LineUnwrapper::unwrap($text);
        }

        $chunks = (new StructureSplitter((int) config('rag.chunk_chars', 400), $this->fromLayout))->split($text);

        $chunks = array_values(array_filter(
            array_map(fn($chunk) => trim((string) $chunk), $chunks),
            fn(string $chunk) => mb_strlen($chunk, 'UTF-8') >= 10,
        ));

        $outline        = DocumentOutline::parse($text, $this->fromLayout);
        $this->chapters = $outline->chapters();
        $docChars       = array_sum(array_map(fn(string $chunk) => mb_strlen($chunk, 'UTF-8'), $chunks));

        // Each passage records where it sits in the document, so a query can put the document
        // or one of its chapters back together.
        $items  = [];
        $cursor = 0;
        foreach ($chunks as $index => $chunk) {
            $at = strpos($text, $chunk, $cursor);
            if ($at === false) {
                $at = $cursor;
            } else {
                $cursor = $at + 1;
            }

            $from = $outline->sectionAt($at);
            $to   = $outline->sectionAt($at + max(0, strlen($chunk) - 1));
            $path = $from['path'] !== '' ? $from['path'] : $to['path'];

            $item = ['text' => $chunk, 'meta' => [
                'chunk_type'  => 'text',
                'chunk_index' => $index,
                'doc_chars'   => $docChars,
                'section'     => $path,
                'section_ids' => range($from['id'], max($from['id'], $to['id'])),
            ]];

            // A passage from the middle of a chapter does not say what it is about; its headings
            // are added for the embedding only, the stored text stays as it is in the document.
            $titles = $path === '' ? [] : explode(' › ', $path);
            if ($titles !== [] && !str_contains(mb_substr($chunk, 0, 120, 'UTF-8'), end($titles))) {
                $item['embed_text'] = $path . "\n" . $chunk;
            }

            $items[] = $item;
        }

        return $items;
    }

    /** A file without text, stored so that it can be found by its name. */
    private function fileItem(string $name): array
    {
        return [
            'text'       => "檔案：{$name}\n這個檔案沒有可讀取的文字內容（例如沒有文字的圖片），只能依檔名找到。",
            'embed_text' => $this->nameForSearch($name) . "\n" . $name,
            'meta'       => ['chunk_type' => 'file'],
        ];
    }

    /** "產品情境圖-客廳.jpg" as words: 產品情境圖 客廳. */
    private function nameForSearch(string $name): string
    {
        return trim((string) preg_replace('/[\s\-_.]+/u', ' ', pathinfo($name, PATHINFO_FILENAME)));
    }

    /**
     * One extra passage per document listing its chapters. This is what a question about the
     * document as a whole can find.
     */
    private function outlineItem(string $name, array $items): ?array
    {
        if (count($items) < 3 || $this->chapters === []) return null;

        $lines = ["文件：{$name}", '章節：'];
        foreach (array_slice($this->chapters, 0, 80) as $chapter) {
            $lines[] = "- {$chapter}";
        }

        return [
            'text' => implode("\n", $lines),
            'meta' => ['chunk_type' => 'doc_outline', 'doc_chars' => $items[0]['meta']['doc_chars'] ?? 0],
        ];
    }

    private function extractPlainText(string $path, string $ext): string
    {
        return match ($ext) {
            'txt', 'md' => $this->readTextFile($path),
            'pdf'       => $this->extractPdfText($path),
            'docx'      => $this->extractDocxText($path),
            default     => in_array($ext, self::IMAGE_EXTS, true)
                ? $this->extractImageText($path)
                : throw new DocumentException("Unsupported extension: {$ext}"),
        };
    }

    /**
     * The PDF is read from its layout with Poppler's pdftohtml (RAG_PDF_READER=layout, the default):
     * where each piece of text sits, its size and boldness give the paragraphs, headings and table
     * rows. When that program is missing, fails, or finds no text, pdftotext reads the plain text,
     * and the PHP parser is the last resort: pdftotext reads fonts the PHP parser returns nothing
     * for, and needs a fraction of the memory on large files.
     */
    private function extractPdfText(string $path): string
    {
        $pages = config('rag.pdf_reader', 'layout') === 'layout' ? $this->pdftohtml($path) : null;
        if ($pages !== null) {
            $this->extractedWith = 'pdftohtml';
            $this->fromLayout    = true;
        } else {
            $pages = $this->pdftotext($path);
            $this->extractedWith = 'pdftotext';
        }

        if ($pages === null) {
            $pages = array_map(fn($page) => (string) $page->getText(), (new PdfParser())->parseFile($path)->getPages());
            $this->extractedWith = 'smalot/pdfparser';
        }

        $text = implode("\n\n", $pages);
        $bare = $this->barePages($pages);

        if ($bare === []) {
            return $text;
        }

        if ($this->ocr instanceof NoOcr) {
            if (trim($text) === '') {
                throw new NoTextException(
                    $this->docName . ' contains no text that can be read. It is probably a scan (pages stored as images), which needs OCR, '
                    . 'and OCR is turned off. Set OCR_DRIVER to "vision" or "tesseract" to read it.'
                );
            }

            // Scanned pages inside a document that otherwise has text would go missing without a word.
            $this->warnings[] = $this->pageList($bare) . (count($bare) === 1
                ? ' has little or no text. If it is a scan or a picture of text, what is on it was left out, '
                : ' have little or no text. If they are scans or pictures of text, what is on them was left out, ')
                . 'because OCR is turned off (OCR_DRIVER).';

            return $text;
        }

        if (trim($text) === '') {
            return $this->ocrPdf($path);
        }

        // Partly scanned: only the pages without text are read with OCR, and put back in their place.
        $ocrUsed = false;
        $missing = [];
        foreach ($this->ocrPages($path, $bare) as $number => $read) {
            $own = trim($pages[$number - 1]);

            if ($read === '') {
                if ($own === '') $missing[] = $number;
                continue;
            }

            // What OCR read has the line breaks of the page; the layout text around it has not.
            $merged = $this->withOcrText($own, $this->fromLayout ? LineUnwrapper::unwrap($read) : $read);
            if ($merged !== $own) {
                $pages[$number - 1] = $merged;
                $ocrUsed = true;
            }
        }

        if ($ocrUsed) {
            $this->extractedWith .= '+ocr:' . $this->ocr->name();
        }
        if ($missing !== []) {
            $this->warnings[] = $this->pageList($missing) . ': no text was found, with OCR either (blank pages, or pages OCR could not read)';
        }

        return implode("\n\n", $pages);
    }

    /**
     * A page's few characters of its own together with what OCR read on it. The page's own text is
     * exact (a caption, a stamped page number) and OCR may have missed it, so it is kept unless OCR
     * read it too; a short title page on which OCR found nothing more stays as it is.
     */
    private function withOcrText(string $own, string $read): string
    {
        $squash = fn(string $text) => (string) preg_replace('/\s+/u', '', mb_scrub($text, 'UTF-8'));
        $seen   = $squash($read);

        if ($seen === '' || str_contains($squash($own), $seen)) {
            return $own;
        }

        $kept = array_filter(
            array_map('trim', explode("\n", $own)),
            fn(string $line) => $squash($line) !== '' && !str_contains($seen, $squash($line)),
        );

        return $kept === [] ? $read : implode("\n", $kept) . "\n\n" . $read;
    }

    /**
     * @param  string[] $pages
     * @return int[]    numbers, counted from 1, of the pages with next to no text
     */
    private function barePages(array $pages): array
    {
        $bare = [];
        foreach ($pages as $index => $text) {
            $visible = (string) preg_replace('/\s+/u', '', mb_scrub((string) $text, 'UTF-8'));
            if (mb_strlen($visible, 'UTF-8') < self::PDF_BARE_PAGE_CHARS) {
                $bare[] = $index + 1;
            }
        }

        return $bare;
    }

    /**
     * Page numbers in ascending order as runs: [3, 4, 5, 9] is [[3, 5], [9, 9]].
     *
     * @return array<int, array{int, int}>
     */
    private function pageRuns(array $numbers, int $longest = PHP_INT_MAX): array
    {
        $runs = [];
        foreach ($numbers as $number) {
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last][1] === $number - 1 && $number - $runs[$last][0] < $longest) {
                $runs[$last][1] = $number;
            } else {
                $runs[] = [$number, $number];
            }
        }

        return $runs;
    }

    /** "page 4", "pages 3–5, 9", and for a long list "52 pages (3–5, 9, … and more)". */
    private function pageList(array $numbers): string
    {
        $runs  = $this->pageRuns($numbers);
        $parts = implode(', ', array_map(
            fn(array $run) => $run[0] === $run[1] ? (string) $run[0] : "{$run[0]}–{$run[1]}",
            array_slice($runs, 0, 12),
        ));

        return match (true) {
            count($numbers) === 1 => "page {$parts}",
            count($runs) > 12     => count($numbers) . " pages ({$parts} and more)",
            default               => "pages {$parts}",
        };
    }

    // ── OCR ───────────────────────────────────────────────────────────────────

    private function extractImageText(string $path): string
    {
        if ($this->ocr instanceof NoOcr) {
            throw new NoTextException(
                $this->docName . ' is an image, which needs OCR, and OCR is turned off. Set OCR_DRIVER to "vision" or "tesseract" to read it.'
            );
        }

        $this->extractedWith = 'ocr:' . $this->ocr->name();
        $this->keepLock();
        $result = $this->ocr->recognize($path);
        $this->noteOcr($result);

        if ($result->truncated) {
            $this->warnings[] = 'the OCR model stopped before the end of the image, so text is missing';
        }
        if (trim($result->text) === '') {
            throw new NoTextException('OCR (' . $this->ocr->name() . ') found no text in ' . $this->docName);
        }

        return $result->text;
    }

    /** Every page is turned into an image and read; pages are joined in order. */
    private function ocrPdf(string $path): string
    {
        $this->extractedWith = 'ocr:' . $this->ocr->name();

        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rag-ocr-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($dir);

        $texts    = [];
        $page     = 0;
        $failures = 0;
        $failed   = 0;

        try {
            for ($first = 1; ; $first += self::OCR_PAGE_BATCH) {
                $this->keepLock();
                $images = $this->renderPdfPages($path, $first, $first + self::OCR_PAGE_BATCH - 1, $dir);

                foreach ($images as $image) {
                    $text = $this->ocrPage($image, ++$page, $failures);

                    if ($text === '') {
                        $this->warnings[] = "page {$page}: no text was recognised";
                    } elseif ($text !== null) {
                        $texts[] = $text;
                    } else {
                        $failed++;
                    }
                }

                if (count($images) < self::OCR_PAGE_BATCH) break;
            }
        } finally {
            File::deleteDirectory($dir);
        }

        if ($texts === [] && $failed > 0) {
            // OCR failing is not the same as a page without text: stored by its name, it would look done.
            throw new ServiceException("OCR (" . $this->ocr->name() . ") failed on {$failed} of {$page} pages of {$this->docName} and read nothing on the others.");
        }
        if ($texts === []) {
            throw new NoTextException('OCR (' . $this->ocr->name() . ') found no text in ' . $this->docName);
        }

        return implode("\n\n", $texts);
    }

    /**
     * Read chosen pages of a PDF with OCR.
     *
     * @param  int[] $numbers  page numbers, counted from 1, ascending
     * @return array<int, string>  by page number: what was read, '' when nothing was; a page OCR failed on is absent
     */
    private function ocrPages(string $path, array $numbers): array
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rag-ocr-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($dir);

        $texts    = [];
        $failures = 0;

        try {
            foreach ($this->pageRuns($numbers, self::OCR_PAGE_BATCH) as [$first, $last]) {
                $this->keepLock();
                $images = $this->renderPdfPages($path, $first, $last, $dir);

                if (count($images) !== $last - $first + 1) {
                    $this->warnings[] = $this->pageList(range($first, $last)) . ': could not all be turned into images for OCR, so some of it may be missing';
                }

                foreach ($images as $offset => $image) {
                    // pdftoppm puts the page number in the file name; going by position would shift
                    // every page after one that did not come out.
                    $number = preg_match('/-(\d+)\.png$/', $image, $m) === 1 ? (int) $m[1] : $first + $offset;

                    $text = $this->ocrPage($image, $number, $failures);
                    if ($text !== null) {
                        $texts[$number] = $text;
                    }
                }
            }
        } finally {
            File::deleteDirectory($dir);
        }

        return $texts;
    }

    /**
     * One page image through OCR; the image is deleted afterwards.
     *
     * @param  int $failures  pages that failed one after another so far, kept up to date here
     * @return string|null    the text, '' when none was recognised, null when OCR failed on the page
     */
    private function ocrPage(string $image, int $page, int &$failures): ?string
    {
        $this->keepLock();

        try {
            $result   = $this->ocr->recognize($image);
            $failures = 0;
        } catch (\Exception $e) {
            // One unreadable page should not cost a long scan; a dead engine should stop it.
            if (++$failures >= self::OCR_MAX_FAILURES_IN_A_ROW) {
                throw new ServiceException("OCR failed on {$failures} pages in a row (up to page {$page}) of {$this->docName}: " . $e->getMessage(), 0, $e);
            }
            $this->warnings[] = "page {$page}: OCR failed, the page was left out (" . mb_substr($e->getMessage(), 0, 200) . ')';

            return null;
        } finally {
            File::delete($image);
        }

        $this->noteOcr($result);

        if ($result->truncated) {
            $this->warnings[] = "page {$page}: the OCR model stopped before the end of the page, so text is missing";
        }

        return trim($result->text);
    }

    /** What the engine had to say about its own set-up: once a document, however many pages said it. */
    private function noteOcr(OcrResult $result): void
    {
        foreach ($result->notes as $note) {
            $note = trim((string) $note);
            if ($note !== '' && !in_array($note, $this->warnings, true)) {
                $this->warnings[] = $note;
            }
        }
    }

    /**
     * @return string[]  image files for the pages in the range that exist, in page order
     */
    private function renderPdfPages(string $path, int $first, int $last, string $dir): array
    {
        $binary = trim((string) config('rag.pdftoppm_bin', 'pdftoppm')) ?: 'pdftoppm';
        $prefix = $dir . DIRECTORY_SEPARATOR . 'page';

        try {
            $result = Process::timeout(300)->run([
                $binary, '-r', (string) max(50, (int) config('rag.ocr_pdf_dpi', 200)),
                '-f', (string) $first, '-l', (string) $last, '-png', $path, $prefix,
            ]);
        } catch (\Throwable $e) {
            throw new RagException(
                $e instanceof ProcessTimedOutException
                    ? "pdftoppm took more than 300 seconds on pages {$first} to {$last} of {$this->docName}."
                    : "pdftoppm could not be run ({$binary}). It is part of Poppler and is needed to turn PDF pages into images for OCR: " . $e->getMessage(),
                0,
                $e,
            );
        }

        if (!$result->successful()) {
            $error = trim($result->errorOutput());

            // Asking for pages past the end is an error to pdftoppm; here it just means the PDF is
            // finished. Anything else is a real failure: stopping quietly would store half a document.
            if ($first > 1 && stripos($error, 'page range') !== false) {
                return [];
            }

            throw new DocumentException("pdftoppm could not turn pages {$first} to {$last} of {$this->docName} into images for OCR: " . mb_substr($error, 0, 300));
        }

        $images = glob($prefix . '-*.png') ?: [];
        natsort($images);

        return array_values($images);
    }

    /**
     * The PDF's text read from its layout, one entry per page, or null when pdftohtml is not
     * available, could not read the file, or found no text (a scan) — pdftotext is tried then.
     *
     * @return string[]|null
     */
    private function pdftohtml(string $path): ?array
    {
        $binary = trim((string) config('rag.pdftohtml_bin', 'pdftohtml'));
        if ($binary === '') return null;

        try {
            // -i leaves the images out; -stdout keeps it from writing files next to the PDF.
            $result = Process::timeout(300)->run([$binary, '-xml', '-i', '-stdout', '-q', '-enc', 'UTF-8', $path]);
        } catch (\Throwable $e) {
            Log::info('IngestService: pdftohtml could not be run, reading the PDF with pdftotext', ['error' => $e->getMessage()]);
            return null;
        }

        if (!$result->successful()) {
            Log::info('IngestService: pdftohtml failed, reading the PDF with pdftotext', ['exit' => $result->exitCode(), 'error' => mb_substr($result->errorOutput(), 0, 300)]);
            return null;
        }

        $pages = PdfLayoutReader::pages($result->output());
        if ($pages === null) {
            Log::info('IngestService: what pdftohtml returned could not be read as XML, reading the PDF with pdftotext', ['file' => $this->docName]);
            return null;
        }
        if (trim(implode('', $pages)) === '') {
            return null;
        }

        return $pages;
    }

    /**
     * The PDF's text, one entry per page, or null when pdftotext is not available or could not read the file.
     *
     * @return string[]|null
     */
    private function pdftotext(string $path): ?array
    {
        $binary = trim((string) config('rag.pdftotext_bin', 'pdftotext'));
        if ($binary === '') return null;

        try {
            $result = Process::timeout(300)->run([$binary, '-enc', 'UTF-8', $path, '-']);
        } catch (\Throwable $e) {
            Log::info('IngestService: pdftotext could not be run, using the PHP parser', ['error' => $e->getMessage()]);
            return null;
        }

        if (!$result->successful()) {
            Log::info('IngestService: pdftotext failed, using the PHP parser', ['exit' => $result->exitCode(), 'error' => mb_substr($result->errorOutput(), 0, 300)]);
            return null;
        }

        // A form feed ends each page, the last one too.
        $pages = explode("\f", $result->output());
        if (count($pages) > 1 && trim((string) end($pages)) === '') {
            array_pop($pages);
        }

        return $pages;
    }

    private function extractDocxText(string $path): string
    {
        $phpWord = WordIOFactory::load($path, 'Word2007');
        $writer  = WordIOFactory::createWriter($phpWord, 'HTML');

        // The writer prints the HTML; the buffer is closed whatever happens while it does.
        ob_start();
        try {
            $writer->save('php://output');
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return HtmlToText::convert($html);
    }

    /**
     * A text file as UTF-8. Windows tools save UTF-16, and older Traditional Chinese files are
     * Big5 (code page 950); both are converted. Anything else that is not UTF-8 is refused
     * rather than guessed at.
     */
    private function readTextFile(string $path): string
    {
        $text = (string) file_get_contents($path);
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $encoding = match (true) {
            str_starts_with($text, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($text, "\xFE\xFF") => 'UTF-16BE',
            $this->looksLikeBig5($text)        => 'CP950',
            default                            => null,
        };

        if ($encoding === null) {
            throw new DocumentException("{$this->docName} is not UTF-8 text and its encoding could not be recognised. Save it as UTF-8 and ingest it again.");
        }

        $this->warnings[] = "the file is {$encoding} text, not UTF-8; it was converted";

        return mb_convert_encoding($text, 'UTF-8', $encoding);
    }

    /**
     * Western European text (Windows-1252) is often valid Big5 byte for byte: "üß" reads as one
     * Chinese character. Real Chinese text has its characters next to each other, so most of
     * what the conversion produces must be in runs of two or more.
     */
    private function looksLikeBig5(string $text): bool
    {
        if (!mb_check_encoding($text, 'CP950')) {
            return false;
        }

        $converted = mb_convert_encoding($text, 'UTF-8', 'CP950');
        $wide      = preg_match_all('/[^\x00-\x7F]/u', $converted);
        preg_match_all('/[^\x00-\x7F]{2,}/u', $converted, $runs);
        $inRuns    = array_sum(array_map(fn(string $run) => mb_strlen($run, 'UTF-8'), $runs[0]));

        return $wide > 0 && $inRuns / $wide >= 0.8;
    }

    private function normalizeText(string $text): string
    {
        // Stray bytes in what a PDF or OCR returned would make every later text function give up.
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        if (substr($text, 0, 3) === "\xEF\xBB\xBF") $text = substr($text, 3);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/\x{FEFF}|\x{200B}|\x{200C}|\x{200D}|\x{2060}/u', '', $text);
        // "⽰範" from a PDF font is not found by "示範".
        return CjkCompatibility::normalize((string) $text);
    }

    // ── Excel extraction ──────────────────────────────────────────────────────

    private function buildExcelItems(string $path): array
    {
        $reader      = SpreadsheetIOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $items       = [];

        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $sheetName = trim((string) $sheet->getTitle());
            $rows      = $sheet->toArray(null, true, true, true);
            $rows      = $this->trimEmptyRows($rows);
            if (empty($rows)) continue;

            $headerIdx = $this->detectHeaderRow($rows);
            $headers   = $this->buildHeaders($rows[$headerIdx] ?? []);
            $dataRows  = $this->extractDataRows($rows, $headerIdx, $headers);
            if (empty($dataRows)) continue;

            // Sheet summary
            $summary = $this->buildSheetSummary($sheetName, $headers, $dataRows);
            if ($summary !== '') {
                $items[] = ['text' => $summary, 'meta' => ['chunk_type' => 'excel_sheet_summary', 'sheet_name' => $sheetName]];
            }

            // Per-row items
            foreach ($dataRows as $row) {
                $text = $this->buildRowText($sheetName, $row['row_number'], $row['data']);
                if ($text === '' || mb_strlen($text, 'UTF-8') < 10) continue;
                $items[] = ['text' => $text, 'meta' => ['chunk_type' => 'excel_row', 'sheet_name' => $sheetName, 'row_number' => $row['row_number']]];
            }
        }

        return $items;
    }

    private function trimEmptyRows(array $rows): array
    {
        while (!empty($rows)) {
            $last = end($rows);
            $hasValue = false;
            foreach ($last as $v) {
                if (trim((string) $v) !== '') { $hasValue = true; break; }
            }
            if ($hasValue) break;
            array_pop($rows);
        }
        return $rows;
    }

    private function detectHeaderRow(array $rows): int
    {
        $best = ['idx' => array_key_first($rows) ?? 1, 'score' => -999];
        foreach (array_slice($rows, 0, 10, true) as $idx => $row) {
            $score = 0;
            $nonEmpty = 0;
            foreach ($row as $v) {
                $v = trim((string) $v);
                if ($v === '') continue;
                $nonEmpty++;
                if (mb_strlen($v, 'UTF-8') <= 30) $score++;
                if (!is_numeric($v)) $score++;
                if (preg_match('/[[:alpha:]\x{4E00}-\x{9FFF}]/u', $v)) $score++;
            }
            if ($nonEmpty === 0) $score -= 10;
            if ($score > $best['score']) $best = ['idx' => (int)$idx, 'score' => $score];
        }
        return $best['idx'];
    }

    private function buildHeaders(array $row): array
    {
        $headers = [];
        $used    = [];
        foreach ($row as $col => $value) {
            $h = trim((string) $value) ?: "Col_{$col}";
            if (isset($used[$h])) { $used[$h]++; $h .= '_' . $used[$h]; } else { $used[$h] = 1; }
            $headers[$col] = $h;
        }
        return $headers;
    }

    private function extractDataRows(array $rows, int $headerIdx, array $headers): array
    {
        $dataRows = [];
        foreach ($rows as $rowIdx => $row) {
            if ($rowIdx <= $headerIdx) continue;
            $assoc = [];
            foreach ($headers as $col => $header) {
                $v = trim((string) ($row[$col] ?? ''));
                if ($v !== '') $assoc[$header] = $v;
            }
            if (!empty($assoc)) {
                $dataRows[] = ['row_number' => $rowIdx, 'data' => $assoc];
            }
        }
        return $dataRows;
    }

    private function buildSheetSummary(string $sheetName, array $headers, array $dataRows): string
    {
        $headerText  = implode('、', array_values($headers));
        $rowCount    = count($dataRows);
        $sampleLines = [];
        foreach (array_slice($dataRows, 0, 3) as $r) {
            $parts = [];
            foreach ($r['data'] as $k => $v) $parts[] = "{$k}：{$v}";
            $sampleLines[] = implode('；', $parts);
        }
        $lines = ["工作表：{$sheetName}", "包含 {$rowCount} 筆資料。", "主要欄位：{$headerText}。"];
        if (!empty($sampleLines)) { $lines[] = '資料範例：'; $lines = array_merge($lines, $sampleLines); }
        return $this->truncate(trim(implode("\n", $lines)), (int) config('rag.excel_summary_max_chars', 2000));
    }

    private function buildRowText(string $sheetName, int $rowNumber, array $data): string
    {
        $lines = ["工作表：{$sheetName}", "第 {$rowNumber} 列"];
        foreach ($data as $k => $v) $lines[] = "{$k}：{$v}";
        return $this->truncate(trim(implode("\n", $lines)), (int) config('rag.excel_row_max_chars', 1500));
    }

    private function truncate(string $text, int $max): string
    {
        return mb_strlen($text, 'UTF-8') <= $max
            ? $text
            : rtrim(mb_substr($text, 0, $max, 'UTF-8')) . '...';
    }

    // ── Embedding ─────────────────────────────────────────────────────────────

    /**
     * A batch that fails is retried one passage at a time, which gets past a hiccup or one
     * awkward batch. If a passage still cannot be embedded the ingest stops: a document stored
     * with passages missing would give wrong answers without anyone knowing why.
     */
    private function embedItems(array $items, string $filename): array
    {
        $items = array_values($items);
        $out   = [];

        foreach (array_chunk($items, self::EMBED_BATCH) as $batch) {
            $this->keepLock();
            try {
                $vectors = $this->llm->embedMany(array_map(fn(array $item) => $item['embed_text'] ?? $item['text'], $batch));
                foreach ($batch as $i => $item) {
                    $out[] = array_merge($item, ['embedding' => $vectors[$i]]);
                }
                continue;
            } catch (\Exception $e) {
                Log::warning('IngestService: batch embedding failed, retrying one text at a time', [
                    'file'  => $filename,
                    'error' => mb_substr($e->getMessage(), 0, 300),
                ]);
            }

            foreach ($batch as $item) {
                $this->keepLock();
                try {
                    $vec = $this->llm->embed($item['embed_text'] ?? $item['text']);
                    if (!is_array($vec) || empty($vec) || !is_numeric($vec[0])) {
                        throw new ServiceException('The embedding model returned something that is not a vector.');
                    }
                    $out[] = array_merge($item, ['embedding' => array_map('floatval', $vec)]);
                } catch (\Exception $e) {
                    throw new ServiceException(
                        "A passage of {$filename} could not be embedded (" . count($out) . ' of ' . count($items) . ' were done), so nothing was stored; '
                        . 'an earlier version of the document is unchanged. ' . $e->getMessage(),
                        0,
                        $e,
                    );
                }
            }
        }

        return $out;
    }

    // ── Vector DB write ───────────────────────────────────────────────────────

    private function writeEmbedded(string $collectionId, array $embedded, array $sourceMeta): int
    {
        $payload   = [];
        foreach ($embedded as $row) {
            $payload[] = [
                'text'      => $row['text'],
                'embedding' => $row['embedding'],
                'metadata'  => array_merge($sourceMeta, $row['meta'] ?? []),
            ];
        }

        if (empty($payload)) return 0;

        $batchSize = 30;
        $written   = 0;

        foreach (array_chunk($payload, $batchSize) as $batch) {
            $this->keepLock();
            $this->vectorDb->add($collectionId, $batch);
            $written += count($batch);
        }

        return $written;
    }

    private function buildSourceMeta(string $path, string $ext, string $collection): array
    {
        $extractEngine = $this->extractedWith !== '' ? $this->extractedWith : match ($ext) {
            'docx'        => 'phpoffice/phpword',
            'xls', 'xlsx' => 'phpoffice/phpspreadsheet',
            default       => 'plain',
        };

        return [
            'source_file'      => $this->docName,
            'source_path'      => $path,
            'source_ext'       => $ext,
            'source_mtime'     => date('c', (int) filemtime($path)),
            'extract_engine'   => $extractEngine,
            'chunk_source'     => in_array($ext, ['xls', 'xlsx'], true) ? 'excel_structured' : 'structure',
            'embed_model'      => $this->llm->embedModel(),
            'collection'       => $collection,
        ];
    }
}
