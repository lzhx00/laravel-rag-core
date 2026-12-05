<?php

namespace Lzhx00\RagCore\Tests\Unit;

use Lzhx00\RagCore\LLM\KeywordParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class KeywordParserTest extends TestCase
{
    #[DataProvider('replies')]
    public function test_parse(string $reply, array $expected, int $limit = 8): void
    {
        $this->assertSame($expected, KeywordParser::parse($reply, $limit));
    }

    public static function replies(): array
    {
        return [
            // Replies captured from llama3
            'json wrapped in prose' => [
                "After analyzing the question, I extracted the following 5 key tags that can help with searching:\n\n{\"tags\": [\"RAG\", \"Code\", \"Standard\"]}\n\nThese tags are most relevant to the question and can be used for searching. Let me know if you need any further assistance! 😊",
                ['RAG', 'Code', 'Standard'],
            ],
            'lead-in line before a comma list' => [
                "Here are 3-5 key tags that represent the content:\n\n企業知識庫, RAG系統, 向量資料庫, OpenAIAPI, 語意分段",
                ['企業知識庫', 'RAG系統', '向量資料庫', 'OpenAIAPI', '語意分段'],
            ],

            'bare json object'       => ['{"tags":["潔淨室","溫濕度"]}', ['潔淨室', '溫濕度']],
            'json in a code fence'   => ["```json\n{\"tags\": [\"A-100\", \"B200\"]}\n```", ['A-100', 'B200']],
            'bare json array'        => ['["向量", "檢索"]', ['向量', '檢索']],
            'plain comma list'       => ['向量資料庫, 語意分段', ['向量資料庫', '語意分段']],
            'full-width separators'  => ['向量資料庫，語意分段、雙軌搜尋', ['向量資料庫', '語意分段', '雙軌搜尋']],
            'label on the same line' => ['標籤：Laravel, PHP', ['Laravel', 'PHP']],
            'bullet list'            => ["以下是標籤：\n- Laravel\n- PHP 8.2\n* Qdrant", ['Laravel', 'PHP 8.2', 'Qdrant']],
            'numbered list'          => ["1. Laravel\n2) Ollama", ['Laravel', 'Ollama']],
            'chatter around a list'  => ["Sure\nLaravel, PHP\nHope this helps", ['Laravel', 'PHP']],
            'quotes and punctuation' => ['"RAG", **向量檢索**, 語言。', ['RAG', '向量檢索', '語言']],
            'duplicates ignore case' => ['RAG, rag, Rag系統', ['RAG', 'Rag系統']],
            'too short or numeric'   => ['A, 2024, RAG', ['RAG']],
            'sentence is not a tag'  => ['Here are 3-5 key tags that represent the content', []],
            'limit'                  => ['甲乙, 丙丁, 戊己', ['甲乙', '丙丁'], 2],
            'empty'                  => ['', []],
        ];
    }

    public function test_key_ignores_case_and_spacing(): void
    {
        $this->assertSame('open ai', KeywordParser::key("  Open   AI "));
        $this->assertSame(KeywordParser::key('RAG系統'), KeywordParser::key('rag系統'));
    }
}
