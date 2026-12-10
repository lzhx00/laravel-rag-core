<?php

/*
 * A stand-in chat model for StreamFailureTest, run with PHP's built-in server. The first part
 * of the path says how it behaves: /ok/v1/chat/completions, /silent/v1/chat/completions, …
 */

$case  = explode('/', trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'))[0] ?? '';
$delta = fn(string $text, ?string $finish = null) => 'data: ' . json_encode([
    'choices' => [['delta' => ['content' => $text], 'finish_reason' => $finish]],
], JSON_UNESCAPED_UNICODE) . "\n\n";

if ($case === 'error') {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'model runner has unexpectedly stopped']]);
    return;
}

$request = json_decode((string) file_get_contents('php://input'), true) ?: [];

if ($case === 'cannot-think' && isset($request['reasoning_effort'])) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => '"some-model" does not support thinking']]);
    return;
}

if ($case === 'only-thinks') {
    // Thinks, then stops without a word of the answer.
    header('Content-Type: text/event-stream');
    echo 'data: ' . json_encode(['choices' => [['delta' => ['content' => '', 'reasoning' => 'Hmm'], 'finish_reason' => null]]]) . "\n\n";
    echo 'data: ' . json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]]) . "\n\n";
    echo "data: [DONE]\n\n";
    return;
}

if ($case === 'thinks') {
    // A thinking model that uses up max_tokens before it writes a word of the answer.
    header('Content-Type: text/event-stream');
    foreach (['Okay', ', the user', ' is asking'] as $thought) {
        echo 'data: ' . json_encode(['choices' => [['delta' => ['content' => '', 'reasoning' => $thought], 'finish_reason' => null]]]) . "\n\n";
    }
    echo 'data: ' . json_encode(['choices' => [['delta' => [], 'finish_reason' => 'length']]]) . "\n\n";
    echo "data: [DONE]\n\n";
    return;
}

if ($case === 'silent') {
    // Connected, and then nothing. The test stops this server long before the sleep is over.
    sleep(60);
    return;
}

header('Content-Type: text/event-stream');

echo $delta('病假一年');

if ($case === 'stalls') {
    // An answer that starts and then hangs.
    @ob_end_flush();
    flush();
    sleep(60);
    return;
}

if ($case === 'cut') {
    return;   // the connection closes with no finish_reason and no [DONE]
}

if ($case === 'event-error') {
    echo 'data: ' . json_encode(['error' => ['message' => 'out of memory']]) . "\n\n";
    return;
}

echo $delta(' 30 天。', 'stop');
echo "data: [DONE]\n\n";
