<?php

namespace Lzhx00\RagCore\LLM;

class KeywordParser
{
    private const MAX_LENGTH = 30;

    /**
     * Extracts keywords from an LLM reply, which may wrap them in prose, JSON, or a bullet list.
     *
     * @return string[]
     */
    public static function parse(string $response, int $limit): array
    {
        $keywords = [];

        foreach (self::fromJson($response) ?? self::fromLines($response) as $raw) {
            $keyword = self::clean($raw);
            if ($keyword === null) continue;
            $keywords['k:' . self::key($keyword)] ??= $keyword;
        }

        return array_slice(array_values($keywords), 0, $limit);
    }

    /**
     * Canonical form used wherever two keywords have to compare equal.
     */
    public static function key(string $keyword): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $keyword) ?? $keyword), 'UTF-8');
    }

    private static function fromJson(string $response): ?array
    {
        foreach (['/\{.*\}/su', '/\[.*\]/su'] as $pattern) {
            if (!preg_match($pattern, $response, $m)) continue;

            $decoded = json_decode($m[0], true);
            if (!is_array($decoded)) continue;

            $list = $decoded['keywords'] ?? $decoded['tags'] ?? (array_is_list($decoded) ? $decoded : null);
            if (is_array($list)) return array_values(array_filter($list, 'is_string'));
        }

        return null;
    }

    private static function fromLines(string $response): array
    {
        $listed = [];
        $plain  = [];

        foreach (preg_split('/\R/u', $response) ?: [] as $line) {
            $line = trim($line);

            // Blank, or a lead-in such as "Here are the keywords:"
            if ($line === '' || preg_match('/[:：]$/u', $line)) continue;

            $item  = preg_replace('/^(?:[-*•]\s+|\d+[.)、]\s*)/u', '', $line, 1, $isListItem) ?? $line;
            $item  = preg_replace('/^[^,，、:：]*[:：]\s*/u', '', $item) ?? $item;
            $parts = preg_split('/[,，、]/u', $item) ?: [];

            if ($isListItem || count($parts) > 1) {
                array_push($listed, ...$parts);
            } else {
                $plain[] = $item;
            }
        }

        // Lines that are clearly lists win over stray sentences around them.
        return $listed ?: $plain;
    }

    private static function clean(string $raw): ?string
    {
        $keyword    = preg_replace('/^[\s"\'`*#「『]+|[\s"\'`*」』。.,，;；:：、！!？?]+$/u', '', $raw) ?? '';
        $length = mb_strlen($keyword, 'UTF-8');

        if ($length < 2 || $length > self::MAX_LENGTH || preg_match('/^\d+$/', $keyword)) return null;

        return $keyword;
    }
}
