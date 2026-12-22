<?php

declare(strict_types=1);

require __DIR__ . '/../src/ContextPack.php';

use LaravelLsp\ContextPack;

/**
 * Ask the local model with RAG context from the installed sources.
 *
 * Usage: php bin/rag-ask.php <project> "<question>"
 */
$project = rtrim(realpath($argv[1] ?? getcwd()) ?: (string) ($argv[1] ?? getcwd()), '/');
$question = implode(' ', array_slice($argv, 2));
if ($question === '') {
    fwrite(STDERR, "usage: php bin/rag-ask.php <project> \"<question>\"\n");
    exit(1);
}

$pack = new ContextPack($project);
$context = $pack->pack($question, (int) (getenv('RAG_LIMIT') ?: 6));

$url = getenv('LARAVEL_LSP_MODEL_URL') ?: 'http://127.0.0.1:8080';
$system = 'You are a Laravel and PHP expert. Prefer the provided project context over your memory. '
    . 'If the context does not contain the answer, say so instead of inventing APIs. '
    . 'Answer concisely with working PHP code.';
$user = ($context !== '' ? "Context from the installed sources:\n\n{$context}\n\n" : '')
    . 'Question: ' . $question;

$payload = [
    'model' => 'local',
    'messages' => [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => $user],
    ],
    'max_tokens' => (int) (getenv('RAG_MAX_TOKENS') ?: 220),
    'temperature' => 0.2,
];
$ch = curl_init(rtrim($url, '/') . '/v1/chat/completions');
if ($ch === false) {
    fwrite(STDERR, "could not init curl\n");
    exit(1);
}
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 180,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload),
]);
$started = microtime(true);
$response = curl_exec($ch);
$error = curl_error($ch);
curl_close($ch);
if (!is_string($response)) {
    fwrite(STDERR, "model request failed: {$error}\n");
    exit(1);
}
$decoded = json_decode($response, true);
$content = $decoded['choices'][0]['message']['content'] ?? null;
if (!is_string($content)) {
    fwrite(STDERR, "unexpected model response: " . substr($response, 0, 300) . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $started, 1);
$tokens = (int) ($decoded['usage']['completion_tokens'] ?? 0);
fwrite(STDERR, sprintf("context: %d chars, %d tokens out, %.1fs\n", strlen($context), $tokens, $seconds));
echo $content, "\n";
