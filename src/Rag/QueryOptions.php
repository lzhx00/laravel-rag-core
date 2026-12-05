<?php

namespace Lzhx00\RagCore\Rag;

use InvalidArgumentException;

/**
 * How one question is answered. Anything left out falls back to config/rag.php.
 *
 *   new QueryOptions(mode: 'strict', topK: 8)
 *   QueryOptions::from(['mode' => 'strict', 'top_k' => 8])     // e.g. from request input
 */
final class QueryOptions
{
    public const MODES = ['strict', 'creative', 'adaptive'];

    private const KEYS = [
        'mode'              => 'mode',
        'top_k'             => 'topK',
        'max_context_chars' => 'maxContextChars',
        'min_score'         => 'minScore',
        'temperature'       => 'temperature',
        'max_tokens'        => 'maxTokens',
        'use_verified'      => 'useVerified',
        'log'               => 'log',
    ];

    public readonly string $mode;

    /**
     * @param string     $mode             strict: only what the passages say. creative: may elaborate, no invented facts.
     *                                     adaptive: explains in its own words, and still answers when nothing was found.
     * @param int|null   $topK             most passages the question may bring into the prompt
     * @param int|null   $maxContextChars  characters of passages put in the prompt
     * @param float|null $minScore         similarity a passage without a keyword match needs; 0 turns the check off
     * @param int|null   $maxTokens        length limit of one model reply
     * @param bool       $useVerified      give the model confirmed answers to similar questions (see RagFeedback)
     * @param bool       $log              record the question and answer, so feedback can be given on it
     */
    public function __construct(
        string                 $mode = 'strict',
        public readonly ?int   $topK = null,
        public readonly ?int   $maxContextChars = null,
        public readonly ?float $minScore = null,
        public readonly float  $temperature = 0.7,
        public readonly ?int   $maxTokens = null,
        public readonly bool   $useVerified = true,
        public readonly bool   $log = true,
    ) {
        $this->mode = match ($mode) {
            '嚴謹', 'rigid' => 'strict',
            '自由', 'free'  => 'creative',
            default         => $mode,
        };

        if (!in_array($this->mode, self::MODES, true)) {
            throw new InvalidArgumentException("Unknown mode '{$mode}'. Use " . implode(', ', self::MODES) . '.');
        }
        foreach (['topK' => $topK, 'maxContextChars' => $maxContextChars, 'maxTokens' => $maxTokens] as $name => $value) {
            if ($value !== null && $value < 1) {
                throw new InvalidArgumentException("{$name} must be at least 1, {$value} given.");
            }
        }
        if ($temperature < 0 || ($minScore !== null && $minScore < 0)) {
            throw new InvalidArgumentException('temperature and minScore cannot be negative.');
        }
    }

    /**
     * @param self|array<string, mixed> $options  keys: mode, top_k, max_context_chars, min_score, temperature, max_tokens,
     *                                            use_verified, log.
     *                                            A null value counts as not given; an unknown key is an error.
     */
    public static function from(self|array $options): self
    {
        if ($options instanceof self) return $options;

        $arguments = [];
        foreach ($options as $key => $value) {
            if (!isset(self::KEYS[$key])) {
                throw new InvalidArgumentException("Unknown query option '{$key}'. Allowed: " . implode(', ', array_keys(self::KEYS)) . '.');
            }
            if ($value === null || $value === '') continue;

            // (int) 'abc' is 0 and (float) 'abc' is 0.0: a mistyped number would quietly become a setting.
            if (!in_array($key, ['mode', 'use_verified', 'log'], true) && !is_numeric($value)) {
                throw new InvalidArgumentException("Query option '{$key}' must be a number, " . (is_scalar($value) ? "'{$value}'" : gettype($value)) . ' given.');
            }
            if (in_array($key, ['top_k', 'max_context_chars', 'max_tokens'], true) && filter_var($value, FILTER_VALIDATE_INT) === false) {
                throw new InvalidArgumentException("Query option '{$key}' must be a whole number, '{$value}' given.");
            }
            if ($key === 'mode' && !is_string($value)) {
                throw new InvalidArgumentException("Query option 'mode' must be one of " . implode(', ', self::MODES) . '.');
            }

            $arguments[self::KEYS[$key]] = match ($key) {
                'mode'                     => (string) $value,
                'min_score', 'temperature' => (float) $value,
                'use_verified', 'log'      => filter_var($value, FILTER_VALIDATE_BOOL),
                default                    => (int) $value,
            };
        }

        return new self(...$arguments);
    }
}
