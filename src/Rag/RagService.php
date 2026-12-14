<?php

namespace Lzhx00\RagCore\Rag;

use Lzhx00\RagCore\Exceptions\CollectionNotFoundException;
use Lzhx00\RagCore\Exceptions\ServiceException;
use Lzhx00\RagCore\Models\RagQuery;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\LLM\KeywordParser;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Illuminate\Support\Facades\Log;

class RagService
{
    private const END_MARKER = '<END>';

    /** Suffix of streamed text to hold back: whitespace, complete end-marker variants, and the start of one. */
    private const HELD_BACK = '/(?:\s*(?:' . self::WRAPPED_MARKER . '|END[.。]?|[*_`]{2,}))*\s*(?:[(（\[【<*_`\-=~]{1,3}\s*(?:E|EN|END)?\s*[)）\]】>*_`\-=~]{0,2}|E|EN)?\z/iu';

    /** END inside brackets, Markdown emphasis or dashes: (END), [END], 【END】, **END**, `END`, -END-, == END ==. */
    private const WRAPPED_MARKER = '[(（\[【<*_`\-=~]{1,3}\s*END\s*[)）\]】>*_`\-=~]{1,3}';

    /** How many passages on each side of the best one a listing question may be given. */
    private const NEIGHBOUR_REACH = 8;

    /** Questions that ask for every item of something rather than for one fact. */
    private const LISTING_QUESTION = '/有哪些|哪些|哪幾|列出|列舉|所有|全部|總共|一共|幾種|幾個|幾項|幾類|清單|一覽/u';

    private const NOT_MENTIONED = '文件中未提及此內容。可能是問法或用詞與文件不一致，請試著換個方式提問。';

    /** Repeated at the end of every prompt: small models drift into English when only the system prompt says it. */
    private const ANSWER_LANGUAGE = '請用繁體中文回答。';

    public function __construct(
        private LLMClient        $llm,
        private VectorDbInterface $vectorDb,
        private ?VerifiedAnswers  $verified = null,
    ) {}

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Answer a question from the documents in a collection.
     *
     * @param array $history  earlier turns of the conversation: [['role' => 'user'|'assistant', 'content' => '...'], ...]
     */
    public function query(string $question, string $collection, QueryOptions|array $options = [], array $history = []): RagAnswer
    {
        $options = QueryOptions::from($options);
        $started = microtime(true);

        [$system, $prompt, $sources] = $this->buildRagPrompts($question, $collection, $options);

        if ($options->mode !== 'adaptive' && $sources === []) {
            return $this->record(new RagAnswer(self::NOT_MENTIONED, [], false), $question, $collection, $options, $started);
        }

        $answer = trim($this->cleanAnswer(
            $this->generateWithAutoContinue($this->messages($system, $prompt, $history), $options)
        ));

        return $this->record($this->answer($answer, $sources), $question, $collection, $options, $started);
    }

    /**
     * The same as query(), with the answer handed to $onText piece by piece as the model writes it.
     * The pieces put together are the returned answer's text.
     *
     * @param callable(string): void $onText
     */
    public function stream(string $question, string $collection, callable $onText, QueryOptions|array $options = [], array $history = []): RagAnswer
    {
        $options = QueryOptions::from($options);
        $started = microtime(true);

        [$system, $prompt, $sources] = $this->buildRagPrompts($question, $collection, $options);

        if ($options->mode !== 'adaptive' && $sources === []) {
            $onText(self::NOT_MENTIONED);

            return $this->record(new RagAnswer(self::NOT_MENTIONED, [], false), $question, $collection, $options, $started);
        }

        $messages     = $this->messages($system, $prompt, $history);
        $baseMessages = $messages;
        $chatOptions  = ['model' => $this->llm->chatModel(), 'temperature' => $options->temperature, 'max_tokens' => $options->maxTokens ?? 8192];

        $accum   = '';
        $pending = '';
        $shown   = '';

        for ($round = 0; ; $round++) {
            try {
                $finish = $this->llm->stream($messages, $chatOptions, function (string $delta) use (&$accum, &$pending, &$shown, $onText) {
                    if ($delta === '') return;
                    $accum  .= $delta;
                    $visible = $this->stripEndMarker($pending, $delta);
                    if ($visible === '') return;
                    $shown .= $visible;
                    $onText($visible);
                });
            } catch (ServiceException $e) {
                // Part of the answer has been shown already; it is kept, and recorded, as it is.
                if ($round === 0 || trim($accum) === '') throw $e;
                Log::warning('RagService: asking the model to go on failed; the answer is kept as far as it got', ['error' => $e->getMessage()]);
                break;
            }

            if (!$this->isTruncated($accum, $finish) || $round >= 20) break;

            $messages = $this->continuationMessages($baseMessages, $accum, $options->mode);
        }

        // What was held back is either the end of the answer or an end marker; the cleaned
        // full text tells which.
        $clean = $this->cleanAnswer($accum);
        if (strlen($clean) > strlen($shown) && str_starts_with($clean, $shown)) {
            $onText(substr($clean, strlen($shown)));
        }

        if (trim($clean) === '') {
            $onText(self::NOT_MENTIONED);
        }

        return $this->record($this->answer(trim($clean), $sources), $question, $collection, $options, $started);
    }

    /**
     * Keep the question and its answer, so feedback can be given on it by id. A failure here
     * (the table has not been migrated, say) must not cost the user their answer.
     */
    private function record(RagAnswer $answer, string $question, string $collection, QueryOptions $options, float $started): RagAnswer
    {
        if (!$options->log || !config('rag.log_queries', true)) return $answer;

        $documents = array_filter($answer->sources, fn(RagSource $source) => $source->scope !== 'verified_answer' && $source->file !== '');

        try {
            $row = RagQuery::create([
                'collection'   => $collection,
                'question'     => $question,
                'answer'       => $answer->text,
                'found'        => $answer->found,
                'mode'         => $options->mode,
                'options'      => array_filter(['top_k' => $options->topK, 'max_context_chars' => $options->maxContextChars, 'min_score' => $options->minScore], fn($v) => $v !== null),
                'sources'      => array_map(fn(RagSource $source) => array_diff_key($source->toArray(), ['text' => 0]), $answer->sources),
                'source_files' => array_values(array_unique(array_map(fn(RagSource $source) => $source->file, $documents))),
                'duration_ms'  => (int) round((microtime(true) - $started) * 1000),
            ]);

            return $answer->withId($row->id);
        } catch (\Throwable $e) {
            Log::warning('RagService: the question could not be recorded (has the rag_queries migration been run?)', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return $answer;
        }
    }

    /**
     * What the model would be given for this question, without asking it: the passages (and any
     * confirmed answers), best first. Nothing is recorded.
     *
     * @return RagSource[]
     */
    public function retrieve(string $question, string $collection, QueryOptions|array $options = []): array
    {
        return $this->buildRagPrompts($question, $collection, QueryOptions::from($options))[2];
    }

    private function messages(string $system, string $prompt, array $history): array
    {
        return array_merge(
            [['role' => 'system', 'content' => $system]],
            $this->normalizeHistory($history),
            [['role' => 'user', 'content' => $prompt]],
        );
    }

    /** A model that replies with nothing but the end marker has nothing to say; a blank is never returned. */
    private function answer(string $text, array $sources): RagAnswer
    {
        if ($text === '') {
            return new RagAnswer(self::NOT_MENTIONED, $sources, false);
        }

        // Only at the start: "…共有三章。文件中沒有提及其他章節。" is an answer, not a refusal.
        $notMentioned = preg_match('/文件中?(?:沒有|未|並未|並沒有)提及/u', mb_substr($text, 0, 40, 'UTF-8')) === 1;

        // A file without text was found when the answer names it, even if the model opened with
        // "文件中沒有提及此內容" because the record holds no content.
        foreach ($sources as $source) {
            if ($notMentioned && ($source->metadata['chunk_type'] ?? null) === 'file' && $source->file !== '' && str_contains($text, $source->file)) {
                $notMentioned = false;
            }
        }

        return new RagAnswer($text, $sources, $sources !== [] && !$notMentioned);
    }

    /**
     * The text of a streamed delta that is safe to show now.
     *
     * Trailing whitespace and anything that may still become an end marker ("<EN", "(END", a bare
     * "END") stay in $pending until later text shows what they are.
     */
    private function stripEndMarker(string &$pending, string $delta): string
    {
        $text = str_replace(self::END_MARKER, '', $pending . $delta);

        $hold = preg_match(self::HELD_BACK, $text, $match) === 1 ? strlen($match[0]) : 0;

        $pending = $hold > 0 ? substr($text, -$hold) : '';

        return $hold > 0 ? substr($text, 0, -$hold) : $text;
    }

    /**
     * The answer without end markers. Besides <END> anywhere, this drops what models write in its
     * place at the very end: (END), [END], 【END】, **END**, or END alone on the last line. Emphasis
     * marks left on a line of their own (from "**<END>**") go too.
     */
    private function cleanAnswer(string $raw): string
    {
        $text = rtrim(str_replace(self::END_MARKER, '', $raw));

        do {
            $before = $text;
            $text   = rtrim(preg_replace('/' . self::WRAPPED_MARKER . '\z/iu', '', $text) ?? $text);
            $text   = rtrim(preg_replace('/(^|\n)[ \t]*(?:END[.。]?|[*_`]{2,})\z/u', '$1', $text) ?? $text);
        } while ($text !== $before);

        return $text;
    }

    private function hasEndMarker(string $raw): bool
    {
        return str_contains($raw, self::END_MARKER) || $this->cleanAnswer($raw) !== rtrim($raw);
    }

    // ── RAG retrieval + prompt ────────────────────────────────────────────────

    /**
     * @return array{0: string, 1: string, 2: RagSource[]}  system prompt, user prompt, and what the prompt contains
     */
    private function buildRagPrompts(string $question, string $collection, QueryOptions $options): array
    {
        $mode     = $options->mode;
        $topK     = $options->topK ?? (int) config('rag.top_k', 15);
        $maxChars = $options->maxContextChars ?? (int) config('rag.max_context_chars', 2500);
        $minScore = $options->minScore ?? (float) config('rag.min_score', 0.0);

        $q = $this->normalizeText($question);
        if (trim($q) === '') {
            throw new \InvalidArgumentException('A question is required.');
        }
        // Asking must not create anything: a mistyped name would otherwise leave an empty
        // collection behind and answer "not found" as if the documents had been searched.
        if (!$this->vectorDb->collectionExists($collection)) {
            throw CollectionNotFoundException::named($collection);
        }

        // With keyword search off, retrieval is by vector similarity alone.
        $useKeywords = (bool) config('rag.keyword_search', true);
        $keywords    = $useKeywords ? $this->extractKeywords($q) : [];
        $exactIds    = $useKeywords ? $this->extractExactIdentifiers($q) : [];
        $queryVec    = $this->llm->embed($q);

        $known = $options->useVerified && $this->verified !== null && config('rag.verified_answers', true)
            ? $this->verified->similarTo($collection, $q, $queryVec)
            : [];

        $collectionId = $this->vectorDb->getOrCreateCollection($collection);
        $queryTopK    = !empty($exactIds) ? max($topK * 8, 120) : max($topK * 3, 30);

        Log::info('rag.query.params', ['q' => $q, 'keywords' => $keywords, 'exact' => $exactIds, 'topK' => $queryTopK]);

        $keywordResults = $keywords !== [] ? $this->vectorDb->queryByKeywords($collectionId, $keywords, $queryVec, $queryTopK) : [];
        $vecResults = $this->vectorDb->queryByVector($collectionId, $queryVec, $queryTopK);

        $candidates = $this->mergeResults($keywordResults, $vecResults);

        Log::info('rag.merged', ['count' => count($candidates)]);

        [$docs, $metas, $rankDebug] = $this->rerank($q, $keywords, $exactIds, $candidates, $topK, $minScore);

        Log::info('rag.filtered', ['count' => count($docs), 'min_score' => $minScore, 'top' => $rankDebug['top_samples']]);

        [$docs, $metas] = $this->expandContext($q, $collectionId, $docs, $metas, $maxChars);

        [$system, $prompt, $used] = $this->makePrompts($mode, $q, $docs, $metas, $maxChars, $this->knownAnswersBlock($known));

        $sources = array_map(fn(array $k) => new RagSource(
            file:       '',
            section:    '',
            text:       "問：{$k['question']}\n答：{$k['answer']}",
            scope:      'verified_answer',
            similarity: $k['similarity'],
            metadata:   ['query_id' => $k['id']],
        ), $known);
        for ($i = 0; $i < $used; $i++) {
            $meta      = $metas[$i] ?? [];
            $sources[] = new RagSource(
                file:       (string) ($meta['source_file'] ?? ''),
                section:    (string) ($meta['section'] ?? ''),
                text:       (string) $docs[$i],
                scope:      (string) ($meta['expanded'] ?? 'passage'),
                similarity: isset($meta['similarity']) ? (float) $meta['similarity'] : null,
                chunkIndex: isset($meta['chunk_index']) ? (int) $meta['chunk_index'] : null,
                metadata:   array_diff_key($meta, ['similarity' => 0, 'expanded' => 0, 'title' => 0]),
            );
        }

        return [$system, $prompt, $sources];
    }

    // ── Merging & reranking ───────────────────────────────────────────────────

    /**
     * One candidate per distinct passage, keeping the best similarity either track reported.
     *
     * @return array<int, array{doc: string, meta: array, sim: ?float}>
     */
    private function mergeResults(array ...$results): array
    {
        $candidates = [];

        foreach ($results as $res) {
            $metas  = $res['metadatas'][0] ?? [];
            $scores = $res['scores'][0] ?? [];

            foreach ($res['documents'][0] ?? [] as $i => $doc) {
                if (!is_string($doc) || trim($doc) === '') continue;

                $meta = is_array($metas[$i] ?? null) ? $metas[$i] : [];
                $sim  = isset($scores[$i]) ? (float) $scores[$i] : null;
                $key  = md5(json_encode([$doc, $meta['source_path'] ?? ''], JSON_UNESCAPED_UNICODE));

                if (!isset($candidates[$key])) {
                    $candidates[$key] = ['doc' => $doc, 'meta' => $meta, 'sim' => $sim];
                } elseif ($sim !== null && $sim > ($candidates[$key]['sim'] ?? -INF)) {
                    $candidates[$key]['sim'] = $sim;
                }
            }
        }

        return array_values($candidates);
    }

    /**
     * Order: passages matching the question's identifiers and keywords first, then by vector similarity.
     *
     * With $minScore above zero, a passage that matches none of the identifiers or keywords must reach
     * that similarity to be used. What counts as "similar enough" depends on the embedding model,
     * so there is no universal value; zero keeps everything.
     */
    private function rerank(string $q, array $keywords, array $exact, array $merged, int $topK, float $minScore = 0.0): array
    {
        $candidates = [];

        foreach ($merged as $candidate) {
            $haystack = $this->buildHaystack($candidate['doc'], $candidate['meta']);

            $exactMatches = array_filter($exact, fn($id) => $this->containsNormalized($haystack, $id));
            $keywordHits  = count(array_filter($keywords, fn($k) => $this->containsNormalized($haystack, $k)));

            $score  = count($exactMatches) * 1000 + $keywordHits * 100;
            if (!empty($exact) && count($exactMatches) >= count($exact)) $score += 5000;

            $candidates[] = $candidate + [
                'score'       => $score,
                'exact_count' => count($exactMatches),
                'keyword_hits' => $keywordHits,
            ];
        }

        usort($candidates, fn($a, $b) => $b['score'] <=> $a['score']
            ?: $b['exact_count'] <=> $a['exact_count']
            ?: ($b['sim'] ?? -INF) <=> ($a['sim'] ?? -INF));

        if ($minScore > 0) {
            $candidates = array_values(array_filter(
                $candidates,
                fn($c) => $c['score'] > 0 || $c['sim'] === null || $c['sim'] >= $minScore
            ));
        }

        $candidates = array_slice($candidates, 0, max(1, $topK));

        return [
            array_column($candidates, 'doc'),
            array_map(fn(array $c) => $c['meta'] + ['similarity' => $c['sim']], $candidates),
            ['top_samples' => array_map(fn($c) => [
                'score'       => $c['score'],
                'exact_count' => $c['exact_count'],
                'keyword_hits' => $c['keyword_hits'],
                'sim'         => $c['sim'] === null ? null : round($c['sim'], 3),
            ], array_slice($candidates, 0, 5))],
        ];
    }

    // ── Small-to-big ──────────────────────────────────────────────────────────

    /**
     * Passages are small so that the right one can be found; the answer may need what surrounds
     * it. When the best passages point at one document, the best one is replaced by the whole
     * document if that is short, otherwise by the chapter it is in.
     *
     * A question that asks for a list ("有哪些", "列出") gets most of the prompt for this, because
     * a list cut off after the passages that happened to rank highest is a wrong answer. Other
     * questions only get a short document or chapter: a small model given a lot of surrounding
     * text loses the one line it needed.
     */
    private function expandContext(string $q, string $collectionId, array $docs, array $metas, int $maxChars): array
    {
        if (!config('rag.expand_context', true)) return [$docs, $metas];

        // The best passage that knows its place in a document (spreadsheet rows and outlines do not).
        $lead = null;
        foreach (array_slice($metas, 0, 3, true) as $i => $meta) {
            if (isset($meta['chunk_index'], $meta['source_file'])) {
                $lead = $i;
                break;
            }
        }
        if ($lead === null) return [$docs, $metas];

        $file     = $metas[$lead]['source_file'];
        $listing  = preg_match(self::LISTING_QUESTION, $q) === 1;
        $fromFile = count(array_filter(array_slice($metas, 0, 5), fn($m) => ($m['source_file'] ?? null) === $file));
        if (!$listing && $fromFile < 3) return [$docs, $metas];

        $limit = $listing ? (int) ($maxChars * 0.8) : (int) min(1500, $maxChars * 0.3);

        $block = $this->surroundingPassages($collectionId, $docs[$lead], $metas[$lead], $limit, $listing);
        if ($block === null) return [$docs, $metas];

        Log::info('rag.expanded', ['file' => $file, 'scope' => $block['scope'], 'passages' => count($block['indexes']), 'listing' => $listing]);

        $section = (string) ($metas[$lead]['section'] ?? '');
        $where   = $section === '' ? $file : "{$file} › {$section}";
        $meta    = $metas[$lead];
        $meta['expanded'] = $block['scope'];
        $meta['title']    = match ($block['scope']) {
            'document' => "{$file}（全文）",
            'section'  => "{$where}（整節）",
            default    => "{$where}（前後文）",
        };

        // The block goes first; passages it already contains are dropped, the rest keep their order.
        $outDocs  = [$block['text']];
        $outMetas = [$meta];
        foreach ($docs as $i => $doc) {
            $m = $metas[$i] ?? [];
            if (($m['source_file'] ?? null) === $file && isset($m['chunk_index']) && in_array($m['chunk_index'], $block['indexes'], true)) {
                continue;
            }

            $outDocs[]  = $doc;
            $outMetas[] = $m;
        }

        return [$outDocs, $outMetas];
    }

    /**
     * The largest of these that fits in $limit characters: the passage's whole document, the
     * chapter it is in, or (for a listing question) the passages on either side of it. A document
     * with few headings has chapters too long to use, which is what the last one is for.
     *
     * @return array{scope: string, text: string, indexes: int[]}|null
     */
    private function surroundingPassages(string $collectionId, string $leadText, array $leadMeta, int $limit, bool $listing): ?array
    {
        $file     = $leadMeta['source_file'];
        $index    = (int) $leadMeta['chunk_index'];
        $sections = array_values((array) ($leadMeta['section_ids'] ?? []));

        $scopes = [];
        if ((int) ($leadMeta['doc_chars'] ?? PHP_INT_MAX) <= $limit) $scopes['document'] = [];
        if ($sections !== []) $scopes['section'] = ['section_ids' => $sections];
        if ($listing) $scopes['neighbours'] = ['chunk_index' => range(max(0, $index - self::NEIGHBOUR_REACH), $index + self::NEIGHBOUR_REACH)];

        foreach ($scopes as $scope => $where) {
            try {
                $found = $this->vectorDb->fetchByWhere($collectionId, ['source_file' => $file] + $where);
            } catch (\Throwable $e) {
                Log::warning('RagService: could not fetch surrounding passages', ['error' => $e->getMessage()]);
                return null;
            }

            $byIndex = [$index => $leadText];
            foreach ($found as $passage) {
                if (isset($passage['metadata']['chunk_index'])) {
                    $byIndex[(int) $passage['metadata']['chunk_index']] = $passage['text'];
                }
            }
            ksort($byIndex);

            if ($scope === 'neighbours') {
                $byIndex = $this->closestThatFit($byIndex, $index, $limit);
            }

            $text = implode("\n\n", $byIndex);
            if (count($byIndex) >= 2 && mb_strlen($text, 'UTF-8') <= $limit) {
                return ['scope' => $scope, 'text' => $text, 'indexes' => array_keys($byIndex)];
            }
        }

        return null;
    }

    /**
     * Passages next to $index, added one before and one after in turn while they are adjacent
     * and the total stays within $limit.
     *
     * @param  array<int, string> $byIndex
     * @return array<int, string>
     */
    private function closestThatFit(array $byIndex, int $index, int $limit): array
    {
        $kept   = [$index => $byIndex[$index]];
        $length = mb_strlen($byIndex[$index], 'UTF-8');
        $open   = [-1 => true, 1 => true];

        for ($step = 1; $open[-1] || $open[1]; $step++) {
            foreach ([-1, 1] as $side) {
                if (!$open[$side]) continue;

                $next = $index + $side * $step;
                $size = isset($byIndex[$next]) ? mb_strlen($byIndex[$next], 'UTF-8') + 2 : null;
                if ($size === null || $length + $size > $limit) {
                    $open[$side] = false;
                    continue;
                }

                $kept[$next] = $byIndex[$next];
                $length     += $size;
            }
        }

        ksort($kept);

        return $kept;
    }

    // ── Prompt building ───────────────────────────────────────────────────────

    /**
     * Answers already confirmed for questions like this one, put ahead of the passages.
     *
     * @param array<int, array{question: string, answer: string}> $known
     */
    private function knownAnswersBlock(array $known): string
    {
        if ($known === []) return '';

        $block = "以下是先前經人工確認正確的問答。若本次問題問的是同一件事，請直接採用它的答案；若問的不是同一件事，請忽略它。\n\n";
        foreach ($known as $k) {
            $block .= "問：{$k['question']}\n答：{$k['answer']}\n\n";
        }

        return $block;
    }

    private function makePrompts(string $mode, string $q, array $docs, array $metas, int $maxChars, string $known = ''): array
    {
        [$body, $usedCount] = $this->buildPromptBody($docs, $metas, max(0, $maxChars - mb_strlen($known, 'UTF-8')));

        // A confirmed answer counts as material to answer from, even when no passage qualified.
        $hasMaterial = $usedCount > 0 || $known !== '';
        $body        = $known . ($usedCount > 0 ? $body : '');

        // A record of a file without text holds only its name; without being told, a model asked
        // to find that file answers that the documents do not mention it.
        $files = array_filter(array_slice($metas, 0, $usedCount), fn($m) => is_array($m) && ($m['chunk_type'] ?? null) === 'file') !== []
            ? "標示「檔案：」的資料是沒有文字內容的檔案（例如圖片），只能從檔名判斷內容；問題要找的是這類檔案時，請回答它的檔名，並說明它沒有文字內容，不要回答「文件中沒有提及此內容」。\n"
            : '';

        if ($mode === 'adaptive') {
            $system = $hasMaterial
                ? "你是一個思維清晰、表達流暢的高階助理。知識庫段落是你的資料來源，但你是用自己的話把事情說清楚，而不是「引用文件」。\n直接切入重點，把核心講完後繼續展開：原因、背後邏輯、影響、注意事項。長度要夠，全程繁體中文，完成後輸出 <END>。"
                : "你是一個思維清晰的高階助理。直接切入重點，把事情講清楚。全程繁體中文，完成後輸出 <END>。";

            $prompt = $hasMaterial
                ? $body . "---\n問題：{$q}\n\n請直接回答，把事情講清楚。\n" . self::ANSWER_LANGUAGE . "\n"
                : "問題：{$q}\n\n請直接回答。\n" . self::ANSWER_LANGUAGE;

            return [$system, $prompt, $usedCount];
        }

        if ($mode === 'creative') {
            $system = "你是主動型專業助理，允許自由發揮，但不得捏造文件中不存在的具體事實或數據。依文件寫明的規則與數字計算出來的結果不算捏造，請寫出算式；但不能把兩件不同的事當成同一件事（例如「申請截止日」不等於「生效日」），舉例時也要照文件的規則算對。使用繁體中文，完成後輸出 <END>。";
            $prompt = $body . "---\n問題：{$q}\n\n請直接作答。\n" . $files . self::ANSWER_LANGUAGE . "\n";
            return [$system, $prompt, $usedCount];
        }

        // Rules and numbers in the passages may be calculated with: without this, small models refuse
        // "滿 7 年幾天" because no passage says "7 年", or guess. Only rules the passages state, though:
        // "推算" let qwen3 take a gift's payout date for a holiday, and add wrong examples unasked.
        // Measured with rag:eval: small models react to single sentences here (one more clause cost
        // qwen2.5 eight of 36 answers), so change the wording only with an eval before and after.
        $system = "你是專業助理。請**僅依提供的段落資料**回答；段落裡的規則與數字可以拿來計算或比較（例如依年資級距算天數、單價乘以數量），問題裡給的數字（例如時薪、年資）也可以直接代入，請寫出算式；但不要用常識或慣例補上段落沒寫的前提，也不要把兩件不同的事當成同一件事（例如「申請截止日」不等於「生效日」）。不要自己舉例。說明依據時，寫出段落標題裡的文件名稱與章節（例如「員工手冊.docx › 第三章 請假規定」），不要寫「段落 1」這類編號。資料不足時請說明「文件中沒有提及此內容」，**不要捏造**。使用繁體中文與 Markdown，**完成後務必輸出 <END>**。";
        $prompt = $body . "---\n問題：{$q}\n\n請**僅根據上述段落內容作答**，問題需要時可依段落寫明的規則計算；若段落沒有足夠資訊可回答或算出，請回答：「文件中沒有提及此內容」。\n" . $files . self::ANSWER_LANGUAGE . "\n";

        return [$system, $prompt, $usedCount];
    }

    private function buildPromptBody(array $docs, array $metas, int $maxChars): array
    {
        $header = "以下是來自知識庫的段落資料：\n\n";
        $buf    = $header;
        $used   = 0;

        for ($i = 0; $i < count($docs); $i++) {
            $m     = is_array($metas[$i] ?? null) ? $metas[$i] : [];
            $title = $m['title'] ?? (($m['source_file'] ?? '未知來源') . (($m['section'] ?? '') !== '' ? " › {$m['section']}" : ''));
            $text  = (string) ($docs[$i] ?? '');
            // Labelled by where it comes from, not by a number: a model cites what it is shown, and
            // "段落 3" means nothing to someone reading the answer.
            $chunk = "### 出處：{$title}\n{$text}\n\n";
            if (mb_strlen($buf . $chunk, 'UTF-8') > $maxChars) break;
            $buf .= $chunk;
            $used++;
        }

        return [$buf, $used];
    }

    // ── Auto-continue (non-streaming) ─────────────────────────────────────────

    private function generateWithAutoContinue(array $messages, QueryOptions $options): string
    {
        $mode         = $options->mode;
        $accum        = '';
        $round        = 0;
        $baseMessages = $messages;

        $chatOptions = ['model' => $this->llm->chatModel(), 'temperature' => $options->temperature, 'max_tokens' => $options->maxTokens ?? 4096];

        do {
            $resp   = $this->llm->complete($messages, $chatOptions);
            $accum .= $resp['content'];

            if (!$this->isTruncated($accum, $resp['finish_reason']) || $round >= 5) break;

            $round++;
            $messages = $this->continuationMessages($baseMessages, $accum, $mode);
        } while (true);

        return $accum;
    }

    /**
     * An answer is unfinished when the model hit its token limit, or stopped mid-sentence on a short answer.
     */
    private function isTruncated(string $accum, ?string $finish): bool
    {
        if ($this->hasEndMarker($accum)) return false;
        if (in_array($finish, ['length', 'max_tokens', 'max_output_tokens'], true)) return true;

        $text = trim($accum);

        return mb_strlen($text, 'UTF-8') < 1200 && preg_match('/[，、：；（【「\-]$/u', $text) === 1;
    }

    /**
     * Continuation keeps the original request so the model still sees the retrieved passages.
     */
    private function continuationMessages(array $baseMessages, string $accum, string $mode): array
    {
        $tail = mb_substr($accum, max(0, mb_strlen($accum, 'UTF-8') - 4000), null, 'UTF-8');

        $instruction = in_array($mode, ['creative', 'adaptive'], true)
            ? '請從上句繼續，不要重複已輸出的句子。若尚未完整回答請繼續，完成後輸出 <END>。'
            : '請從上句繼續，**只根據給定段落內容**，不要重複已輸出的句子。完成後務必輸出 <END>。';

        return array_merge($baseMessages, [
            ['role' => 'assistant', 'content' => $tail],
            ['role' => 'user', 'content' => $instruction],
        ]);
    }

    // ── Text utils ────────────────────────────────────────────────────────────

    private function normalizeText(string $text): string
    {
        $text = trim($text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/\x{FEFF}|\x{200B}|\x{200C}|\x{200D}|\x{2060}/u', '', $text) ?? $text;
        $text = str_replace(['－', '–', '—', '﹣', '‒', '−'], '-', $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        return $text;
    }

    /**
     * Search keywords for a question: its identifiers, plus words the model picks out of it.
     *
     * The keywords have to be the question's own words. A small model asked for keywords tends to
     * translate them into English, which then match nothing in Chinese documents; worked examples
     * given as earlier turns keep it copying, and anything that is still not in the question is dropped.
     */
    private function extractKeywords(string $text): array
    {
        $codes = $this->extractByRegex($text);

        try {
            $resp = $this->llm->chat([
                ['role' => 'system', 'content' => '你是查詢關鍵詞抽取器。從使用者的問題中挑出 2~6 個最有助於檢索的關鍵詞。關鍵詞必須是問題裡原本出現的字詞，照抄原文，不要翻譯、不要改寫；代碼、案號、型號原樣保留；不要挑疑問詞。只輸出 JSON：{"keywords":[...]}'],
                ['role' => 'user', 'content' => '新進人員的試用期是多久？'],
                ['role' => 'assistant', 'content' => '{"keywords":["新進人員","試用期"]}'],
                ['role' => 'user', 'content' => 'PO-3301 這張採購單是誰簽核的？'],
                ['role' => 'assistant', 'content' => '{"keywords":["PO-3301","採購單","簽核"]}'],
                ['role' => 'user', 'content' => $text],
            ], ['model' => $this->llm->keywordModel(), 'temperature' => 0.0, 'max_tokens' => 120, 'reasoning_effort' => $this->llm->keywordReasoningEffort()]);

            $picked = array_values(array_filter(
                KeywordParser::parse((string) $resp, 8),
                fn(string $keyword) => $this->containsNormalized($text, $keyword),
            ));
        } catch (\Throwable $e) {
            Log::warning('RagService: keyword extraction failed', ['error' => $e->getMessage()]);
            $picked = [];
        }

        return array_slice($this->unique(array_merge($codes, $picked)), 0, 8);
    }

    private function extractByRegex(string $text): array
    {
        $patterns = [
            '/\b[A-Z]{1,10}\d{1,10}[A-Z]{0,10}(?:-\d{1,10}[A-Z]{0,10})?\b/u',
            '/\b[A-Z]{1,10}-[A-Z0-9\-]{2,30}\b/u',
            '/\b[IMD]\d{4,12}\b/u',
        ];
        $codes = [];
        foreach ($patterns as $p) {
            if (preg_match_all($p, $text, $m)) $codes = array_merge($codes, $m[0]);
        }
        return $this->unique($codes);
    }

    private function extractExactIdentifiers(string $text): array
    {
        return $this->extractByRegex($text);
    }

    private function unique(array $words): array
    {
        $out  = [];
        $seen = [];
        foreach ($words as $t) {
            $t = trim((string) $t);
            if ($t === '') continue;
            $key = mb_strtolower($t, 'UTF-8');
            if (!isset($seen[$key])) { $seen[$key] = true; $out[] = $t; }
        }
        return array_values($out);
    }

    private function buildHaystack(string $doc, array $meta): string
    {
        $parts = [$doc, (string)($meta['title'] ?? ''), (string)($meta['source_file'] ?? '')];
        return $this->normalizeText(implode("\n", $parts));
    }

    private function containsNormalized(string $haystack, string $needle): bool
    {
        if ($haystack === '' || $needle === '') return false;
        if (mb_strpos($haystack, $needle, 0, 'UTF-8') !== false) return true;
        $hl = preg_replace('/[^A-Z0-9\p{Han}]+/u', '', mb_strtoupper($haystack, 'UTF-8')) ?? '';
        $nl = preg_replace('/[^A-Z0-9\p{Han}]+/u', '', mb_strtoupper($needle, 'UTF-8')) ?? '';
        return $hl !== '' && $nl !== '' && mb_strpos($hl, $nl, 0, 'UTF-8') !== false;
    }

    private function normalizeHistory(array $history): array
    {
        $out    = [];
        $expect = 'user';
        foreach ($history as $m) {
            $role    = (string) ($m['role'] ?? '');
            $content = trim(str_replace('<END>', '', (string) ($m['content'] ?? '')));
            if (!in_array($role, ['user', 'assistant'], true) || $content === '') continue;
            if ($role !== $expect) continue;
            $out[]  = ['role' => $role, 'content' => mb_substr($content, 0, $role === 'assistant' ? 4000 : 2000, 'UTF-8')];
            $expect = $expect === 'user' ? 'assistant' : 'user';
        }
        if (!empty($out) && $out[count($out) - 1]['role'] === 'user') array_pop($out);
        return array_slice($out, -16);
    }
}
