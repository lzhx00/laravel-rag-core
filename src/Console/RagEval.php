<?php

namespace Lzhx00\RagCore\Console;

use Lzhx00\RagCore\Models\RagQuery;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\Rag\RagAnswer;
use Lzhx00\RagCore\Rag\RagService;
use Illuminate\Console\Command;

class RagEval extends Command
{
    protected $signature = 'rag:eval
                            {--collection= : Vector DB collection name (default: VECTOR_COLLECTION)}
                            {--file= : JSON file of questions: [{"question": "...", "expect": ["text the answer must contain", ...]}, ...]; "not": [...] lists text it must not contain; "found": false marks a question the documents do not answer}
                            {--output= : Write every question, answer and verdict to this JSON file}
                            {--top-k= : Most passages given to the model (default: RAG_TOP_K)}
                            {--judge : For confirmed answers: also ask the chat model whether the new answer agrees}
                            {--retrieval : With --file: do not ask the chat model; check only that the passages it would be given contain each question\'s "evidence" snippets}';

    protected $description = 'Ask a set of questions again and check the answers, to see whether a change made things better or worse';

    public function handle(RagService $rag, LLMClient $llm): int
    {
        $collection = $this->option('collection') ?: config('rag.vector_collection', 'rag');
        // Confirmed answers are left out, or every confirmed question would pass by being handed its own answer.
        // Temperature 0, so that a difference between two runs comes from what was changed.
        $options = ['top_k' => $this->option('top-k'), 'use_verified' => false, 'log' => false, 'temperature' => 0];

        $cases = $this->option('file') ? $this->fromFile((string) $this->option('file')) : $this->fromConfirmedAnswers($collection);
        if ($cases === null) return self::FAILURE;

        if ($this->option('retrieval')) {
            return $this->option('file') ? $this->retrieval($rag, $cases, $collection, $options) : $this->failWith('--retrieval needs --file.');
        }
        if ($cases === []) {
            $this->warn($this->option('file') ? 'The file has no questions.' : "Collection '{$collection}' has no confirmed answers yet. Give feedback on some answers, or use --file.");
            return self::FAILURE;
        }

        $this->info('Collection: ' . $collection . ' | ' . count($cases) . ' questions | ' . ($this->option('file') ? 'checked against the expected text' : 'checked against confirmed answers'));
        $this->line('');

        $passed  = 0;
        $results = [];
        $byType  = [];
        foreach ($cases as $case) {
            $started = microtime(true);
            try {
                $answer  = $rag->query($case['question'], $case['collection'] ?? $collection, $options);
                $problem = isset($case['expect']) ? $this->missingText($answer, $case) : $this->differsFromConfirmed($answer, $case, $llm);
            } catch (\Throwable $e) {
                $answer  = null;
                $problem = 'error: ' . $e->getMessage();
            }

            $type = (string) ($case['type'] ?? 'all');
            $byType[$type]['total']  = ($byType[$type]['total'] ?? 0) + 1;
            $byType[$type]['passed'] = ($byType[$type]['passed'] ?? 0) + (int) ($problem === null);
            $results[] = array_diff_key($case, ['collection' => 0]) + [
                'passed'   => $problem === null,
                'problem'  => $problem,
                'response' => $answer?->text,
                'reported_found' => $answer?->found,
                'files'    => $answer?->files() ?? [],
                'seconds'  => round(microtime(true) - $started, 1),
            ];

            if ($problem === null) {
                $passed++;
                $this->line("  ✓ {$case['question']}");
                continue;
            }

            $this->warn("  ✗ {$case['question']}");
            $this->warn("      {$problem}");
            if ($answer !== null) {
                $this->line('      answer: ' . mb_substr((string) preg_replace('/\s+/u', ' ', $answer->text), 0, 160, 'UTF-8'));
            }
        }

        $this->line('');
        if (count($byType) > 1) {
            foreach ($byType as $type => $count) {
                $this->line(sprintf('  %-14s %d/%d', $type, $count['passed'], $count['total']));
            }
        }
        $this->info("Passed: {$passed}/" . count($cases));

        $this->writeOutput($results);

        return $passed === count($cases) ? self::SUCCESS : self::FAILURE;
    }

    /** The results are already on screen; a file that cannot be written is said, not thrown. */
    private function writeOutput(array $results): void
    {
        $path = (string) $this->option('output');
        if ($path === '') return;

        $json = json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || @file_put_contents($path, $json) === false) {
            $this->warn("The results could not be written to {$path}.");
        }
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    /**
     * Retrieval on its own: was what is needed to answer in front of the model? This separates
     * "not found" from "found but misread", which an answer check cannot tell apart.
     */
    private function retrieval(RagService $rag, array $cases, string $collection, array $options): int
    {
        $cases = array_values(array_filter($cases, fn(array $case) => ($case['found'] ?? true) !== false));
        foreach ($cases as $case) {
            if (!is_array($case['evidence'] ?? null) || $case['evidence'] === []) {
                return $this->failWith("Question \"{$case['question']}\" has no \"evidence\" list of text that must be retrieved.");
            }
        }

        $this->info('Collection: ' . $collection . ' | ' . count($cases) . ' questions | retrieval only: is the evidence among the passages given to the model');
        $this->line('');

        $squash   = fn(string $text) => (string) preg_replace('/\s+/u', '', $text);
        $complete = 0;
        $results  = [];
        $byType   = [];

        foreach ($cases as $case) {
            try {
                $sources = $rag->retrieve($case['question'], $case['collection'] ?? $collection, $options);
            } catch (\Throwable $e) {
                // The same error would come back for every question after this one.
                return $this->failWith("Stopped at \"{$case['question']}\": {$e->getMessage()}");
            }
            $texts = array_map(fn($source) => $squash($source->text), $sources);

            // For each snippet, the position of the first passage that contains it (1 is the best-ranked).
            $ranks = [];
            foreach ($case['evidence'] as $snippet) {
                $ranks[$snippet] = null;
                foreach ($texts as $i => $text) {
                    if (str_contains($text, $squash((string) $snippet))) {
                        $ranks[$snippet] = $i + 1;
                        break;
                    }
                }
            }
            $missing = array_keys(array_filter($ranks, fn($rank) => $rank === null));
            $found   = $missing === [];
            $complete += (int) $found;

            $type = (string) ($case['type'] ?? 'all');
            $byType[$type]['total']  = ($byType[$type]['total'] ?? 0) + 1;
            $byType[$type]['passed'] = ($byType[$type]['passed'] ?? 0) + (int) $found;
            $results[] = [
                'id' => $case['id'] ?? null, 'type' => $type, 'question' => $case['question'],
                'complete' => $found, 'ranks' => $ranks, 'passages' => count($sources),
                'context_chars' => array_sum(array_map(fn($source) => mb_strlen($source->text, 'UTF-8'), $sources)),
                'files' => array_values(array_unique(array_map(fn($source) => $source->file, $sources))),
            ];

            $found
                ? $this->line("  ✓ {$case['question']}")
                : $this->warn("  ✗ {$case['question']}\n      not retrieved: " . implode(' | ', $missing));
        }

        $this->line('');
        if (count($byType) > 1) {
            foreach ($byType as $type => $count) {
                $this->line(sprintf('  %-14s %d/%d', $type, $count['passed'], $count['total']));
            }
        }
        $this->info("Evidence retrieved: {$complete}/" . count($cases));

        $this->writeOutput($results);

        return $complete === count($cases) ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<int, array{question: string, expect: string[], collection?: string}>|null */
    private function fromFile(string $path): ?array
    {
        $cases = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($cases)) {
            $this->error("{$path} is not a JSON file of questions.");
            return null;
        }

        foreach ($cases as $i => $case) {
            // An empty "not" entry would be found in every answer.
            if (is_array($case) && array_filter((array) ($case['not'] ?? []), fn($item) => !is_string($item) || trim($item) === '') !== []) {
                $this->error('Question ' . ($i + 1) . " in {$path} has an empty or non-text entry in \"not\".");
                return null;
            }
            $unanswerable = is_array($case) && ($case['found'] ?? true) === false;
            if (!is_array($case) || !is_string($case['question'] ?? null) || !is_array($case['expect'] ?? null) || ($case['expect'] === [] && !$unanswerable)) {
                $this->error('Question ' . ($i + 1) . " in {$path} needs \"question\" and a non-empty \"expect\" list (or \"found\": false).");
                return null;
            }
        }

        return array_values($cases);
    }

    private function fromConfirmedAnswers(string $collection): array
    {
        return RagQuery::verified($collection)->orderBy('id')->get()->map(fn(RagQuery $query) => [
            'question'  => $query->verifiedQuestion(),
            'confirmed' => $query->verifiedAnswer(),
            'files'     => $query->source_files ?? [],
        ])->all();
    }

    /** Spacing is ignored: "3,200 元" and "3,200元" are the same answer. */
    private function missingText(RagAnswer $answer, array $case): ?string
    {
        $squash    = fn(string $text) => (string) preg_replace('/\s+/u', '', $text);
        $text      = $squash($answer->text);
        $forbidden = array_values(array_filter((array) ($case['not'] ?? []), fn($item) => str_contains($text, $squash((string) $item))));
        if ($forbidden !== []) {
            return 'contains what it must not: ' . implode('、', $forbidden);
        }

        // A question the documents do not answer passes when the answer says so.
        if (($case['found'] ?? true) === false) {
            return $answer->found ? 'the documents do not answer this, but an answer was given' : null;
        }

        $missing = array_values(array_filter($case['expect'], fn($item) => !str_contains($text, $squash((string) $item))));

        return $missing === [] ? null : 'missing: ' . implode('、', $missing);
    }

    /**
     * Without --judge only retrieval is checked: did the question reach the documents its
     * confirmed answer came from. Whether two differently worded answers say the same thing
     * needs a reader, which --judge gives to the chat model.
     */
    private function differsFromConfirmed(RagAnswer $answer, array $case, LLMClient $llm): ?string
    {
        if ($case['files'] !== [] && array_intersect($case['files'], $answer->files()) === []) {
            return 'none of the documents the confirmed answer came from were retrieved (' . implode(', ', $case['files']) . ')';
        }

        if (!$this->option('judge')) return null;

        $verdict = $llm->chat([
            ['role' => 'system', 'content' => '你是答案比對員。判斷「待評答案」和「標準答案」對這個問題給出的事實是否相同。用字不同沒有關係；數字、名稱、結論不同，或待評答案說找不到，就是不一致。只輸出兩個字：一致 或 不符。'],
            ['role' => 'user', 'content' => "問題：{$case['question']}\n\n標準答案：{$case['confirmed']}\n\n待評答案：{$answer->text}"],
        ], ['model' => $llm->chatModel(), 'temperature' => 0.0, 'max_tokens' => 16, 'reasoning_effort' => $llm->keywordReasoningEffort()]);

        return str_contains($verdict, '一致') && !str_contains($verdict, '不') ? null : 'the chat model judges it different from the confirmed answer: ' . mb_substr($case['confirmed'], 0, 100, 'UTF-8');
    }
}
