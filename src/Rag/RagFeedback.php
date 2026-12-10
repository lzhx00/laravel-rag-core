<?php

namespace Lzhx00\RagCore\Rag;

use Lzhx00\RagCore\Models\RagQuery;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Feedback on an answer, by the id that came back with it (RagAnswer::$id).
 *
 * Whoever calls these is trusted: the core has no users or review steps. A host project that
 * wants answers reviewed before they count keeps its own queue and calls this once approved.
 *
 * @param string|null $note  free text kept with the record (who judged it, why); not interpreted
 */
class RagFeedback
{
    public function __construct(private VerifiedAnswers $verified) {}

    /**
     * The answer was right. Similar questions will be given it as their first reference.
     *
     * @param string|null $question  the question to find it by, when the recorded one is a poor key: a
     *                               follow-up such as "那要多久？" that says nothing on its own, or a
     *                               rewrite that went wrong. Null keeps the question as it was asked.
     */
    public function markCorrect(int $id, ?string $note = null, ?string $question = null): RagQuery
    {
        return $this->judge($id, RagQuery::CORRECT, null, $note, $question);
    }

    /**
     * The answer was wrong, and this is the right one. Similar questions will be given the correction.
     *
     * @param string|null $question  as for markCorrect()
     */
    public function correct(int $id, string $answer, ?string $note = null, ?string $question = null): RagQuery
    {
        if (trim($answer) === '') {
            throw new InvalidArgumentException('The corrected answer is empty. Use markWrong() when there is no right answer to record.');
        }

        return $this->judge($id, RagQuery::CORRECTED, trim($answer), $note, $question);
    }

    /** The answer was wrong. It is kept for review and never reused. */
    public function markWrong(int $id, ?string $note = null): RagQuery
    {
        return $this->judge($id, RagQuery::WRONG, null, $note);
    }

    /** Take the feedback back; the record returns to unjudged. */
    public function retract(int $id): RagQuery
    {
        return $this->judge($id, null, null, null);
    }

    private function judge(int $id, ?string $verdict, ?string $corrected, ?string $note, ?string $question = null): RagQuery
    {
        $query = RagQuery::find($id);
        if ($query === null) {
            throw new InvalidArgumentException("There is no recorded answer with id {$id}.");
        }

        $wasStored  = in_array($query->verdict, [RagQuery::CORRECT, RagQuery::CORRECTED], true);
        $willStore  = in_array($verdict, [RagQuery::CORRECT, RagQuery::CORRECTED], true);
        $question   = $willStore && trim((string) $question) !== '' ? trim((string) $question) : null;

        // Written only when there is something to write or clear, so a project that has not run the
        // migration adding the column can still give feedback without a key question.
        // (Read from the attributes: a model in strict mode throws for a column that is not there.)
        $changes = ($question !== null || ($query->getAttributes()['verified_question'] ?? null) !== null) ? ['verified_question' => $question] : [];
        $query->forceFill($changes);

        // The question's vector is stored before the record says "confirmed". If the embedding
        // model or the vector DB is down, this throws and the record is left as it was, rather
        // than being marked confirmed while nothing can find it.
        if ($willStore) {
            $this->verified->put($query);
        }

        $query->update($changes + [
            'verdict'          => $verdict,
            'corrected_answer' => $corrected,
            'note'             => $note,
            'judged_at'        => $verdict === null ? null : now(),
            // Judging an answer again is a fresh confirmation against the documents as they are now.
            'stale_at'         => null,
        ]);

        if (!$willStore && $wasStored) {
            try {
                $this->verified->forget($query);
            } catch (\Throwable $e) {
                // The record already says the answer is not confirmed, and that is what lookups go by.
                Log::warning('RagFeedback: the feedback was saved, but the question vector could not be removed', ['id' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $query;
    }
}
