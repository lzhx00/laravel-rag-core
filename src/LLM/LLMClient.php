<?php

namespace Lzhx00\RagCore\LLM;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Lzhx00\RagCore\Exceptions\ServiceException;

class LLMClient
{
    /** Server, model and value combinations refused in this process; that value is no longer sent to that model. */
    private static array $noReasoningEffort = [];

    /**
     * Options, all optional:
     *   model             defaults to CHAT_MODEL
     *   temperature       defaults to 0.7
     *   max_tokens        defaults to 4096; a thinking model's thinking counts towards it
     *   reasoning_effort  how much a thinking model thinks first: "none" turns thinking off, or
     *                     low, medium, high. Defaults to CHAT_REASONING_EFFORT; null or "" sends
     *                     nothing. A server or model that refuses the parameter is asked again
     *                     without it. Short helper calls usually want keywordReasoningEffort().
     *   extra             any other request fields, sent as they are (e.g. ['top_p' => 0.9])
     */
    public function chat(array $messages, array $options = []): string
    {
        return $this->complete($messages, $options)['content'];
    }

    /**
     * @return array{content: string, finish_reason: string}
     */
    public function complete(array $messages, array $options = []): array
    {
        $payload  = $this->buildPayload($messages, $options, false);
        $response = $this->postChat($payload);

        $text = $response->json('choices.0.message.content', '');
        if ($text === '' || $text === null) {
            throw new ServiceException($this->emptyAnswer(
                $payload,
                (string) $response->json('choices.0.finish_reason', ''),
                (string) ($response->json('choices.0.message.reasoning') ?? $response->json('choices.0.message.reasoning_content') ?? '') !== '',
            ));
        }

        return [
            'content'       => (string) $text,
            'finish_reason' => (string) $response->json('choices.0.finish_reason', ''),
        ];
    }

    /**
     * Stream a chat response, calling $onDelta for each text chunk.
     * Returns the finish_reason string.
     */
    public function stream(array $messages, array $options, callable $onDelta): string
    {
        return $this->streamPayload($this->buildPayload($messages, $options, true), $onDelta);
    }

    private function streamPayload(array $payload, callable $onDelta): string
    {
        $ch = curl_init($this->chatUrl('/chat/completions'));

        $apiKey = $this->chatApiKey();
        $headers = array_values(array_filter([
            $apiKey !== '' ? 'Authorization: Bearer ' . $apiKey : null,
            'Content-Type: application/json',
            'Accept: text/event-stream',
        ]));

        $buffer       = '';
        $body         = '';
        $finishReason = null;
        $done         = false;
        $wrote        = false;
        $thought      = false;
        $idle         = max(1, $this->chatTimeout());

        curl_setopt_array($ch, [
            CURLOPT_POST            => true,
            CURLOPT_HTTPHEADER      => $headers,
            CURLOPT_POSTFIELDS      => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER  => false,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_CONNECTTIMEOUT  => 15,
            // A long answer is not a stuck one: the stream is given up only after CHAT_TIMEOUT
            // seconds with nothing arriving, not after that long in total.
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME  => $idle,
            CURLOPT_WRITEFUNCTION   => function ($ch, $data) use (&$buffer, &$body, &$finishReason, &$done, &$wrote, &$thought, $onDelta) {
                // An error answer is plain JSON, not events; keep the start of it for the message.
                if (strlen($body) < 2000) $body .= $data;

                $buffer .= str_replace("\r\n", "\n", $data);

                while (($pos = strpos($buffer, "\n\n")) !== false) {
                    $block = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 2);

                    foreach (explode("\n", trim($block)) as $line) {
                        if (!str_starts_with($line, 'data:')) continue;
                        $raw = trim(substr($line, 5));
                        if ($raw === '[DONE]') {
                            $done = true;
                            continue;
                        }

                        $event = json_decode($raw, true);
                        if (!is_array($event)) continue;

                        $err = data_get($event, 'error.message') ?? (is_string($event['error'] ?? null) ? $event['error'] : null);
                        if ($err) throw new ServiceException('The chat model stopped with an error: ' . $err);

                        $delta = (string) data_get($event, 'choices.0.delta.content', '');
                        if ($delta !== '') {
                            $wrote = true;
                            $onDelta($delta);
                        }
                        // Thinking models stream their thinking separately; it is not part of the answer.
                        if ((string) (data_get($event, 'choices.0.delta.reasoning') ?? data_get($event, 'choices.0.delta.reasoning_content') ?? '') !== '') {
                            $thought = true;
                        }

                        $reason = data_get($event, 'choices.0.finish_reason');
                        if (is_string($reason) && $reason !== '') $finishReason = $reason;
                    }
                }

                return strlen($data);
            },
        ]);

        $ok       = curl_exec($ch);
        $err      = curl_error($ch);
        $no       = curl_errno($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $connected = (float) curl_getinfo($ch, CURLINFO_CONNECT_TIME) > 0;
        curl_close($ch);

        $base = rtrim((string) config('rag.chat_base_url'), '/');

        // Nothing was passed on yet, so the request can be made again without the parameter.
        if ($httpCode >= 400 && $this->refusesReasoningEffort($payload, $httpCode, $this->errorText($body))) {
            return $this->streamPayload($this->withoutReasoningEffort($payload), $onDelta);
        }

        // An error answer is reported as such, even when the connection then broke or stalled.
        if ($httpCode >= 400) {
            throw new ServiceException("The chat model ({$payload['model']}) answered HTTP {$httpCode}: " . $this->errorText($body));
        }

        if ($ok === false) {
            throw new ServiceException(match (true) {
                // Connected and then silent: a model still loading, or one that is stuck. Not a wrong address.
                $no === CURLE_OPERATION_TIMEDOUT && $connected
                    => "The chat model sent nothing for more than {$idle} seconds (CHAT_TIMEOUT), so the answer was given up.",
                !$connected
                    => "Could not reach the chat model at {$base} (CHAT_BASE_URL): {$err}",
                default
                    => "The connection to the chat model broke before the answer was finished: cURL {$no} - {$err}",
            });
        }

        if ($finishReason === null && !$done) {
            throw new ServiceException('The answer stream ended before the chat model said it was finished, so the answer is incomplete.');
        }

        // Cut off before a word of the answer, or only thinking: asking it to go on would only start
        // the thinking again, and an empty answer would read as "not in the documents".
        if (!$wrote && ($thought || $this->isLengthLimit((string) $finishReason))) {
            throw new ServiceException($this->emptyAnswer($payload, (string) $finishReason, $thought));
        }

        return (string) $finishReason;
    }

    public function embed(string $text): array
    {
        $response = $this->post($this->embedRequest(), $this->embedUrl('/embeddings'), [
            'model' => $this->embedModel(),
            'input' => $text,
        ], 'embedding model', 'EMBED_BASE_URL');

        $vec = $response->json('data.0.embedding');
        if (!is_array($vec) || $vec === []) {
            throw new ServiceException("The embedding model ({$this->embedModel()}) did not return a vector.");
        }

        return array_values(array_map('floatval', $vec));
    }

    // ── Accessors ────────────────────────────────────────────────────

    public function chatModel(): string
    {
        return (string) config('rag.chat_model', 'llama3');
    }

    /** The model that picks keywords out of a question. */
    public function keywordModel(): string
    {
        return (string) config('rag.chat_keyword_model', $this->chatModel());
    }

    /**
     * reasoning_effort for short helper calls (picking keywords, rewriting a question): "none" by
     * default, because a thinking model can spend a small max_tokens on thinking and write nothing.
     * Pass it as the reasoning_effort option. Null when CHAT_KEYWORD_REASONING_EFFORT is empty.
     */
    public function keywordReasoningEffort(): ?string
    {
        $effort = trim((string) config('rag.chat_keyword_reasoning_effort', 'none'));

        return $effort === '' ? null : $effort;
    }

    public function embedModel(): string
    {
        return (string) config('rag.embed_model', 'bge-m3');
    }

    // ── Private helpers ────────────────────────────────────────────────

    /** A chat request; one refused because of reasoning_effort is made again without it. */
    private function postChat(array $payload): Response
    {
        try {
            return $this->post($this->chatRequest(), $this->chatUrl('/chat/completions'), $payload, 'chat model', 'CHAT_BASE_URL');
        } catch (ServiceException $e) {
            if (!preg_match('/answered HTTP (\d+): (.*)$/s', $e->getMessage(), $m) || !$this->refusesReasoningEffort($payload, (int) $m[1], $m[2])) {
                throw $e;
            }
        }

        return $this->post($this->chatRequest(), $this->chatUrl('/chat/completions'), $this->withoutReasoningEffort($payload), 'chat model', 'CHAT_BASE_URL');
    }

    /**
     * Servers that do not know reasoning_effort, or models that cannot think, answer 400 and say so
     * ("does not support thinking", "Unrecognized request argument supplied: reasoning_effort").
     * Ollama ignores "none" for a model that cannot think, but refuses low, medium and high.
     */
    private function refusesReasoningEffort(array $payload, int $status, string $error): bool
    {
        if (!isset($payload['reasoning_effort']) || !in_array($status, [400, 422], true)) return false;
        if (!preg_match('/reasoning|think/i', $error)) return false;

        self::$noReasoningEffort[$this->chatUrl('') . '|' . $payload['model'] . '|' . $payload['reasoning_effort']] = true;
        Log::warning('LLMClient: the chat model refused reasoning_effort; it is sent without it from now on', [
            'model' => $payload['model'], 'reasoning_effort' => $payload['reasoning_effort'], 'error' => mb_substr($error, 0, 200),
        ]);

        return true;
    }

    private function withoutReasoningEffort(array $payload): array
    {
        unset($payload['reasoning_effort']);

        return $payload;
    }

    private function isLengthLimit(string $finishReason): bool
    {
        return in_array($finishReason, ['length', 'max_tokens', 'max_output_tokens'], true);
    }

    /** Why the model gave no answer, as far as its reply tells. */
    private function emptyAnswer(array $payload, string $finishReason, bool $thought): string
    {
        $model = $payload['model'];

        if ($this->isLengthLimit($finishReason)) {
            return "The chat model ({$model}) reached its length limit (max_tokens {$payload['max_tokens']}) before writing any answer"
                . ($thought
                    ? ': it spent the tokens thinking. Send a lower reasoning_effort (CHAT_REASONING_EFFORT for answers, CHAT_KEYWORD_REASONING_EFFORT for helper calls; none turns thinking off), or allow more max_tokens.'
                    : '.');
        }

        return $thought
            ? "The chat model ({$model}) only thought and wrote no answer (finish_reason: " . ($finishReason ?: 'none') . ').'
            : "The chat model ({$model}) returned an empty answer.";
    }

    /**
     * One request to a model server. A server that cannot be reached, takes too long or answers
     * with an error becomes a ServiceException that says which server and which setting.
     */
    private function post(PendingRequest $request, string $url, array $payload, string $what, string $setting): Response
    {
        try {
            $response = $request->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new ServiceException("Could not reach the {$what} at {$url} ({$setting}), or it took too long to answer: " . $e->getMessage(), 0, $e);
        }

        if (!$response->successful()) {
            throw new ServiceException("The {$what} ({$payload['model']}) answered HTTP {$response->status()}: " . $this->errorText($response->body()));
        }

        return $response;
    }

    /** The server's own words for what went wrong, short enough for a log line. */
    private function errorText(string $body): string
    {
        $json    = json_decode($body, true);
        $message = is_array($json) ? (data_get($json, 'error.message') ?? (is_string($json['error'] ?? null) ? $json['error'] : null)) : null;

        return mb_substr(trim((string) ($message ?? $body)), 0, 500) ?: '(no message)';
    }

    private function chatRequest(): PendingRequest
    {
        $req = Http::acceptJson()->timeout($this->chatTimeout())->connectTimeout(15);
        $key = $this->chatApiKey();
        if ($key !== '') $req = $req->withToken($key);
        return $req;
    }

    private function chatUrl(string $path): string
    {
        return rtrim((string) config('rag.chat_base_url'), '/') . '/' . ltrim($path, '/');
    }

    private function chatApiKey(): string
    {
        return (string) config('rag.chat_api_key', '');
    }

    private function chatTimeout(): int
    {
        return (int) config('rag.chat_timeout', 300);
    }

    /**
     * Embed several texts in one request. Vectors come back in the order of $texts.
     *
     * @param  string[] $texts
     * @return array<int, array<int, float>>
     */
    public function embedMany(array $texts): array
    {
        $texts = array_values($texts);
        if (empty($texts)) return [];

        $response = $this->post($this->embedRequest(), $this->embedUrl('/embeddings'), [
            'model' => $this->embedModel(),
            'input' => $texts,
        ], 'embedding model', 'EMBED_BASE_URL');

        $data = $response->json('data');
        if (!is_array($data) || count($data) !== count($texts)) {
            throw new ServiceException("The embedding model ({$this->embedModel()}) returned " . (is_array($data) ? count($data) : 0) . ' vectors for ' . count($texts) . ' texts.');
        }

        usort($data, fn($x, $y) => ($x['index'] ?? 0) <=> ($y['index'] ?? 0));

        return array_map(function ($row) {
            if (!is_array($row['embedding'] ?? null) || empty($row['embedding'])) {
                throw new ServiceException("The embedding model ({$this->embedModel()}) did not return a vector.");
            }
            return array_values(array_map('floatval', $row['embedding']));
        }, $data);
    }

    private function embedRequest(): PendingRequest
    {
        $req = Http::acceptJson()->timeout(120)->connectTimeout(15);
        $key = (string) config('rag.embed_api_key', '');
        if ($key !== '') $req = $req->withToken($key);
        return $req;
    }

    private function embedUrl(string $path): string
    {
        return rtrim((string) config('rag.embed_base_url'), '/') . '/' . ltrim($path, '/');
    }

    private function buildPayload(array $messages, array $options, bool $stream): array
    {
        $filtered = [];
        foreach ($messages as $m) {
            $role    = (string) ($m['role'] ?? 'user');
            $content = (string) ($m['content'] ?? '');
            if ($content === '') continue;
            $filtered[] = ['role' => $role, 'content' => $content];
        }

        $payload = [
            'model'       => (string) ($options['model'] ?? $this->chatModel()),
            'messages'    => $filtered,
            'stream'      => $stream,
            'temperature' => (float) ($options['temperature'] ?? 0.7),
            'max_tokens'  => (int) ($options['max_tokens'] ?? 4096),
        ];

        $effort = trim((string) (array_key_exists('reasoning_effort', $options) ? $options['reasoning_effort'] : config('rag.chat_reasoning_effort', '')));
        // A model that refused "none" may still take "low": what is remembered is the value.
        if ($effort !== '' && !isset(self::$noReasoningEffort[$this->chatUrl('') . '|' . $payload['model'] . '|' . $effort])) {
            $payload['reasoning_effort'] = $effort;
        }

        foreach ((array) ($options['extra'] ?? []) as $key => $value) {
            if (!in_array($key, ['model', 'messages', 'stream'], true)) $payload[$key] = $value;
        }

        return $payload;
    }
}
