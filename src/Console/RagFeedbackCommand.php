<?php

namespace Lzhx00\RagCore\Console;

use Lzhx00\RagCore\Rag\RagFeedback;
use Illuminate\Console\Command;

class RagFeedbackCommand extends Command
{
    protected $signature = 'rag:feedback
                            {id : The id that came back with the answer}
                            {--correct : The answer was right}
                            {--wrong : The answer was wrong}
                            {--answer= : The answer was wrong, and this is the right one}
                            {--retract : Take earlier feedback back}
                            {--note= : Free text kept with the record}
                            {--question= : With --correct or --answer: the question to find the answer by, instead of the one asked}';

    protected $description = 'Give feedback on a recorded answer';

    public function handle(RagFeedback $feedback): int
    {
        $id   = (int) $this->argument('id');
        $note     = $this->option('note');
        $question = $this->option('question');

        $chosen = array_filter([
            'correct' => $this->option('correct'),
            'wrong'   => $this->option('wrong'),
            'answer'  => $this->option('answer') !== null,
            'retract' => $this->option('retract'),
        ]);
        if (count($chosen) !== 1) {
            $this->error('Give exactly one of --correct, --wrong, --answer=, --retract.');
            return self::FAILURE;
        }

        try {
            $query = match (array_key_first($chosen)) {
                'correct' => $feedback->markCorrect($id, $note, $question),
                'wrong'   => $feedback->markWrong($id, $note),
                'answer'  => $feedback->correct($id, (string) $this->option('answer'), $note, $question),
                'retract' => $feedback->retract($id),
            };
        } catch (\Throwable $e) {
            $this->error("✗ {$e->getMessage()}");
            return self::FAILURE;
        }

        $this->info("✓ #{$query->id} is now " . ($query->verdict ?? 'unjudged') . ($query->isVerified() ? ' — similar questions will be given this answer' : ''));
        $this->line("  Q: {$query->question}");
        if ($query->isVerified() && $query->verifiedQuestion() !== $query->question) {
            $this->line("  found by: {$query->verifiedQuestion()}");
        }

        return self::SUCCESS;
    }
}
