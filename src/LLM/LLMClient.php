<?php

namespace Lzhx00\RagCore\LLM;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Lzhx00\RagCore\Exceptions\ServiceException;

class LLMClient
{
    public function chat(array $messages, array $options = []): string
    {
        return $this->complete($messages, $options)['content'];
    }

    /**
     * @return array{content: string, finish_reason: string}
     */
    public function complete(array $messages, array $options = []): array
    {
        $payload = $this->buildPayload($messages, $options, false);
        $response = $this->post($this->chatRequest(), $this->chatUrl('/chat/completions'), $payload, 'chat model', 'CHAT_BASE_URL');

        $text = $response->json('choices.0.message.content', '');
        if ($text === '' || $text === null) {
            throw new ServiceException("The chat model ({$payload['model']}) returned an empty answer.");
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
        $payload = $this->buildPayload($messages, $options, true);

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
            CURLOPT_WRITEFUNCTION   => function ($ch, $data) use (&$buffer, &$body, &$finishReason, &$done, $onDelta) {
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
                        if ($delta !== '') $onDelta($delta);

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

    public function embedModel(): string
    {
        return (string) config('rag.embed_model', 'bge-m3');
    }

    // ── Private helpers ────────────────────────────────────────────────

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

        return [
            'model'       => (string) ($options['model'] ?? $this->chatModel()),
            'messages'    => $filtered,
            'stream'      => $stream,
            'temperature' => (float) ($options['temperature'] ?? 0.7),
            'max_tokens'  => (int) ($options['max_tokens'] ?? 4096),
        ];
    }
}
