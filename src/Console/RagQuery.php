<?php

namespace Lzhx00\RagCore\Console;

use Lzhx00\RagCore\Rag\RagService;
use Illuminate\Console\Command;

class RagQuery extends Command
{
    protected $signature = 'rag:query
                            {question? : The question to ask (prompted if not provided)}
                            {--collection= : Vector DB collection name}
                            {--mode=strict : Answer mode: strict | creative | adaptive}
                            {--top-k= : Most passages given to the model (default: RAG_TOP_K)}
                            {--sources : After the answer, list the passages it was given}
                            {--min-score= : Minimum vector similarity for passages with no keyword match (default: RAG_MIN_SCORE)}
                            {--no-stream : Disable streaming output}';

    protected $description = 'Query the RAG system with a question';

    public function handle(RagService $rag): int
    {
        $collection = $this->option('collection') ?: config('rag.vector_collection', 'rag');
        $mode       = (string) $this->option('mode');
        $topK       = $this->option('top-k');
        $question   = $this->argument('question');

        if (!$question) {
            $question = $this->ask('Enter your question');
        }

        if (!$question || trim($question) === '') {
            $this->error('Question cannot be empty.');
            return self::FAILURE;
        }

        $this->line('');
        $this->info("Question: {$question}");
        $this->info("Collection: {$collection}  Mode: {$mode}");
        $this->line(str_repeat('─', 60));
        $this->line('');

        try {
            $options = ['mode' => $mode, 'top_k' => $topK, 'min_score' => $this->option('min-score')];

            if ($this->option('no-stream')) {
                $answer = $rag->query($question, $collection, $options);
                $this->line($answer->text);
            } else {
                $answer = $rag->stream($question, $collection, fn(string $text) => $this->getOutput()->write($text), $options);
                $this->newLine();
            }
        } catch (\Throwable $e) {
            $this->newLine();
            $this->error("Error: {$e->getMessage()}");
            return self::FAILURE;
        }

        if ($answer->id !== null) {
            $this->line('');
            $this->line("Recorded as #{$answer->id} (php artisan rag:feedback {$answer->id} --correct | --wrong | --answer=\"...\")");
        }

        if ($this->option('sources')) {
            $this->line('');
            $this->info($answer->found ? 'Sources:' : 'Sources (the answer says the documents do not cover this):');
            foreach ($answer->sources as $i => $source) {
                $this->line(sprintf(
                    '  %d. %s%s%s%s',
                    $i + 1,
                    $source->scope === 'verified_answer' ? 'confirmed answer #' . ($source->metadata['query_id'] ?? '?') : $source->file,
                    $source->section !== '' ? " › {$source->section}" : '',
                    !in_array($source->scope, ['passage', 'verified_answer'], true) ? " [{$source->scope}]" : '',
                    $source->similarity !== null ? sprintf(' (%.2f)', $source->similarity) : '',
                ));
            }
        }

        $this->line('');
        $this->line(str_repeat('─', 60));

        return self::SUCCESS;
    }
}
