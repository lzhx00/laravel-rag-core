<?php

namespace Lzhx00\RagCore\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One question and the answer it got, with the feedback on that answer if any.
 *
 * @property int         $id
 * @property string      $collection
 * @property string      $question
 * @property string      $answer
 * @property bool        $found
 * @property string|null $verdict           correct | corrected | wrong
 * @property string|null $corrected_answer
 * @property string|null $verified_question  the question a confirmed answer is found by, when one was given
 * @property string|null $note
 * @property array|null  $sources
 * @property array|null  $source_files
 */
class RagQuery extends Model
{
    public const CORRECT   = 'correct';
    public const CORRECTED = 'corrected';
    public const WRONG     = 'wrong';

    protected $table = 'rag_queries';

    protected $guarded = [];

    protected $casts = [
        'found'        => 'boolean',
        'options'      => 'array',
        'sources'      => 'array',
        'source_files' => 'array',
        'judged_at'    => 'datetime',
        'stale_at'     => 'datetime',
    ];

    /** Answers confirmed as right (as given, or as corrected) whose documents have not changed since. */
    public function scopeVerified(Builder $query, ?string $collection = null): Builder
    {
        return $query
            ->whereIn('verdict', [self::CORRECT, self::CORRECTED])
            ->whereNull('stale_at')
            ->when($collection !== null, fn(Builder $q) => $q->where('collection', $collection));
    }

    public function isVerified(): bool
    {
        return in_array($this->verdict, [self::CORRECT, self::CORRECTED], true) && $this->stale_at === null;
    }

    /** The question a confirmed answer is found by: the one given when it was confirmed, else the one asked. */
    public function verifiedQuestion(): string
    {
        // From the attributes: the column may not be migrated yet, and strict models throw for that.
        $given = trim((string) ($this->getAttributes()['verified_question'] ?? ''));

        return $given !== '' ? $given : (string) $this->question;
    }

    /** The answer to use for this question: the correction when there is one. */
    public function verifiedAnswer(): string
    {
        return $this->verdict === self::CORRECTED ? (string) $this->corrected_answer : (string) $this->answer;
    }
}
