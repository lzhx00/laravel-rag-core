<?php

namespace Lzhx00\RagCore\Rag;

use Lzhx00\RagCore\Models\RagQuery;
use Lzhx00\RagCore\LLM\LLMClient;
use Lzhx00\RagCore\VectorDb\VectorDbInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Answers someone confirmed as right, findable by the question they answer.
 *
 * Each document collection has a companion collection holding the questions' vectors; the
 * answers themselves are in the rag_queries table. A new question that is close enough to a
 * confirmed one is given that answer as its first reference.
 */
class VerifiedAnswers
{
    public function __construct(
        private LLMClient        $llm,
        private VectorDbInterface $vectorDb,
    ) {}

    /** The collection holding the confirmed questions of a document collection. */
    public static function collectionFor(string $collection): string
    {
        return $collection . '__verified';
    }

    public function put(RagQuery $query): void
    {
        $this->vectorDb->add($this->vectorDb->getOrCreateCollection(self::collectionFor($query->collection)), [[
            'id'        => $query->id,
            'text'      => $query->verifiedQuestion(),
            'embedding' => $this->llm->embed($query->verifiedQuestion()),
            'metadata'  => ['query_id' => $query->id, 'source_files' => $query->source_files ?? []],
        ]]);
    }

    public function forget(RagQuery $query): void
    {
        $companion = self::collectionFor($query->collection);
        if (!$this->vectorDb->collectionExists($companion)) return;

        $this->vectorDb->deleteByWhere($this->vectorDb->getOrCreateCollection($companion), ['query_id' => $query->id]);
    }

    /**
     * Confirmed answers to questions like this one, closest first.
     *
     * Never throws: a missing table or collection means there is nothing confirmed yet.
     *
     * @param  float[] $questionVector
     * @return array<int, array{id: int, question: string, answer: string, similarity: float}>
     */
    public function similarTo(string $collection, string $question, array $questionVector, int $limit = 2): array
    {
        try {
            if (!RagQuery::verified($collection)->exists()) return [];
            if (!$this->vectorDb->collectionExists(self::collectionFor($collection))) return [];

            $hits = $this->vectorDb->queryByVector(
                $this->vectorDb->getOrCreateCollection(self::collectionFor($collection)),
                $questionVector,
                $limit * 3,
            );

            $minScore = (float) config('rag.verified_min_score', 0.88);
            $found    = [];

            foreach ($hits['metadatas'][0] ?? [] as $i => $meta) {
                $similarity = (float) ($hits['scores'][0][$i] ?? 0);
                if ($similarity < $minScore || !isset($meta['query_id'])) continue;

                $record = RagQuery::verified($collection)->find($meta['query_id']);
                if ($record === null || !self::sameSpecifics($record->verifiedQuestion(), $question)) continue;

                $found[] = ['id' => $record->id, 'question' => $record->verifiedQuestion(), 'answer' => $record->verifiedAnswer(), 'similarity' => $similarity];
                if (count($found) >= $limit) break;
            }

            return $found;
        } catch (\Throwable $e) {
            Log::warning('VerifiedAnswers: lookup failed, answering without confirmed answers', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * A document changed or was removed: answers that drew on it can no longer be trusted. They
     * stay in the table, marked stale, so they can be checked again.
     *
     * The table decides whether an answer is used, so it is updated first and in one statement;
     * a failure there is thrown. The question vectors are only an index into the table, and
     * one left behind is harmless, so removing them is best effort.
     *
     * @param  string|null $file  null when the whole collection was cleared
     * @return int  how many answers were marked stale
     */
    public function invalidate(string $collection, ?string $file = null): int
    {
        try {
            $stale = RagQuery::verified($collection)->get()
                ->filter(fn(RagQuery $query) => $file === null || in_array($file, $query->source_files ?? [], true));
        } catch (QueryException $e) {
            // No table: the host project does not keep a question log, so nothing was ever confirmed.
            if (!Schema::connection((new RagQuery())->getConnectionName())->hasTable((new RagQuery())->getTable())) {
                return 0;
            }

            throw $e;
        }

        if ($stale->isEmpty()) return 0;

        RagQuery::whereKey($stale->modelKeys())->update(['stale_at' => now()]);

        try {
            foreach ($stale as $query) {
                $this->forget($query);
            }
        } catch (\Throwable $e) {
            Log::warning('VerifiedAnswers: answers were marked stale, but their question vectors could not be removed', [
                'collection' => $collection, 'file' => $file, 'error' => $e->getMessage(),
            ]);
        }

        return $stale->count();
    }

    /**
     * Two questions that name different codes or different numbers are different questions, however
     * alike they read: "特休假滿 8 年有幾天？" scores 0.90 against "特休假滿 7 年有幾天？" with bge-m3.
     *
     * The numbers have to be the same set. A number only one of them has ("2026 年中秋節" against
     * "中秋節") also keeps them apart: that costs a confirmed answer the question could have used,
     * where letting it through could hand a question the answer to another.
     */
    public static function sameSpecifics(string $a, string $b): bool
    {
        return self::codes($a) === self::codes($b) && self::numbers($a) === self::numbers($b);
    }

    /** Han numeral characters. */
    private const HAN_DIGITS = '零〇一二兩三四五六七八九十百千萬億';

    /** Units a count is written before: "七年", "三晚", "兩小時". */
    private const HAN_UNIT = '(?:個月|小時|公里|公斤|公分|年|個|天|日|月|週|周|次|時|分|秒|歲|人|名|位|元|塊|晚|夜|樓|層|倍|成|折|號|項|條|章|節|台|臺|件|張|份|頁|坪|點)';

    /**
     * The numbers a question names, as values: "13,500" and "13500" are one number, and so are
     * "7" and "七" when the Han numeral is written before a unit or after 第 or 滿. Digits inside
     * a code count with the code.
     *
     * @return string[]  sorted
     */
    private static function numbers(string $text): array
    {
        $text = mb_convert_kana($text, 'n', 'UTF-8');   // full-width digits
        $text = (string) preg_replace('/\b[A-Z]{1,10}-?\d{2,10}[A-Z]{0,10}(?:-\d{1,10})?\b/iu', ' ', $text);

        // "10萬" is the number "十萬" is.
        preg_match_all('/(\d+(?:,\d{3})*(?:\.\d+)?)\s*(萬|億)?/u', $text, $m, PREG_SET_ORDER);
        $numbers = array_map(fn(array $n) => self::plain(match ($n[2] ?? '') {
            '萬'    => (string) round((float) str_replace(',', '', $n[1]) * 10_000, 4),
            '億'    => (string) round((float) str_replace(',', '', $n[1]) * 100_000_000, 4),
            default => str_replace(',', '', $n[1]),
        }), $m);

        // A run of Han numerals never starts right after a digit (the 萬 of "10萬" is taken above),
        // nor with 萬 or 億 ("萬一" is "in case").
        $run = '(?<![\d' . self::HAN_DIGITS . '])(?!萬|億)([' . self::HAN_DIGITS . ']+)';
        preg_match_all('/(第|滿)?\s*' . $run . '(?=\s*' . self::HAN_UNIT . ')|(第|滿)\s*' . $run . '/u', $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $marked = ($match[1] ?? '') !== '' || ($match[3] ?? '') !== '';
            $han    = ($match[2] ?? '') !== '' ? $match[2] : $match[4];

            // A lone 一 before a unit is mostly "a" or "per", not a count: "病假一年可以請幾天"
            // asks what "病假最多能請幾天" asks. After 第 or 滿 it is a count.
            if ($han === '一' && !$marked) continue;

            $value = self::hanValue($han);
            if ($value !== null) $numbers[] = (string) $value;
        }

        $numbers = array_values(array_unique($numbers));
        sort($numbers);

        return $numbers;
    }

    /** "007" is 7, "2.50" is 2.5. */
    private static function plain(string $number): string
    {
        if (str_contains($number, '.')) {
            $number = rtrim(rtrim($number, '0'), '.');
        }

        $number = ltrim($number, '0');

        return $number === '' || $number[0] === '.' ? '0' . $number : $number;
    }

    /**
     * 七 → 7, 十七 → 17, 一百二十 → 120, 三百五 → 350, 三百零五 → 305, 二十萬 → 200000,
     * 二〇二六 → 2026 (digits alone are read one by one); null for what is not a number.
     */
    private static function hanValue(string $han): ?int
    {
        $digits = ['零' => 0, '〇' => 0, '一' => 1, '二' => 2, '兩' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
        $units  = ['十' => 10, '百' => 100, '千' => 1000];
        $large  = ['萬' => 10_000, '億' => 100_000_000];
        $chars  = mb_str_split($han, 1, 'UTF-8');

        if (count($chars) >= 2 && array_diff($chars, array_keys($digits)) === []) {
            return (int) implode('', array_map(fn(string $c) => $digits[$c], $chars));
        }

        $total = $section = 0;
        $digit = null;
        $unit  = 1;
        $zero  = false;
        foreach ($chars as $char) {
            if (isset($digits[$char])) {
                $zero  = $zero || $digits[$char] === 0;
                $digit = $digits[$char];
            } elseif (isset($units[$char])) {
                $section += ($digit ?? 1) * $units[$char];
                [$digit, $unit, $zero] = [null, $units[$char], false];
            } elseif (isset($large[$char])) {
                $total  += max(1, $section + ($digit ?? 0)) * $large[$char];
                [$section, $digit, $unit, $zero] = [0, null, $large[$char], false];
            } else {
                return null;
            }
        }

        // A last digit straight after 百 or 千 counts in the next place down: 三百五 is 350.
        if ($digit !== null && !$zero && $unit >= 100) {
            $digit *= intdiv($unit, 10);
        }

        return $total + $section + ($digit ?? 0);
    }

    /** @return string[]  identifiers such as FN-1108 or E-101, upper case, sorted */
    private static function codes(string $text): array
    {
        preg_match_all('/\b[A-Z]{1,10}-?\d{2,10}[A-Z]{0,10}(?:-\d{1,10})?\b/u', mb_strtoupper($text, 'UTF-8'), $m);
        $codes = array_values(array_unique($m[0]));
        sort($codes);

        return $codes;
    }
}
