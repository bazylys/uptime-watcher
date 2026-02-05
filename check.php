<?php

require __DIR__ . '/vendor/autoload.php';

use Dotenv\Dotenv;

$dotenv = Dotenv::createImmutable(__DIR__);
$dotenv->load();

$host = $_ENV['HOST'];
$port = 80;

$botToken = $_ENV['TG_BOT_TOKEN'] ?: '';
$chatId   = $_ENV['TG_CHAT_ID'] ?: '';


$stateFile = __DIR__ . "/state/host_state_" . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $host) . "_{$port}.json";


function loadState(string $file): array
{
    if (!is_file($file)) return ['last_ok' => null, 'last_change_at' => null];
    $data = json_decode((string)file_get_contents($file), true);
    return is_array($data) ? $data : ['last_ok' => null, 'last_change_at' => null];
}

function saveState(string $file, array $state): void
{
    file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT));
}

function checkHost(string $host, int $port = 443, float $timeoutSec = 1.0): array
{
    $start = microtime(true);
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeoutSec);
    $latencyMs = (microtime(true) - $start) * 1000;

    if (is_resource($fp)) {
        fclose($fp);
        return ['ok' => true, 'latency_ms' => $latencyMs, 'error' => null];
    }

    return ['ok' => false, 'latency_ms' => $latencyMs, 'error' => $errstr ?: ("errno=" . $errno)];
}

function tgSend(string $botToken, string $chatId, string $text): void
{
    if ($botToken === '' || $chatId === '') return;

    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    $payload = [
        'chat_id' => $chatId,
        'text' => $text,
        'disable_web_page_preview' => true,
    ];

    $context = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($payload),
            'timeout' => 5,
        ],
    ]);

    @file_get_contents($url, false, $context);
}

$state = loadState($stateFile);
$result = checkHost($host, $port, 1.0);

$now = date('c');
$lastOk = $state['last_ok'];

if ($lastOk === null) {
    // first run: store state, optionally send initial status
    $state['last_ok'] = $result['ok'];
    $state['last_change_at'] = $now;
    saveState($stateFile, $state);

    tgSend($botToken, $chatId, "Monitor started: {$host}:{$port} is " . ($result['ok'] ? "UP" : "DOWN"));
    exit;
}

if ($result['ok'] !== $lastOk) {
    $state['last_ok'] = $result['ok'];
    $state['last_change_at'] = $now;
    saveState($stateFile, $state);

    $msg = ($result['ok'] ? "✅ UP" : "🚨 DOWN") .
        " {$host}:{$port}\n" .
        "Latency: " . number_format($result['latency_ms'], 1) . "ms\n" .
        "Time: {$now}";

    if (!$result['ok'] && $result['error']) {
        $msg .= "\nError: {$result['error']}";
    }

    tgSend($botToken, $chatId, $msg);
} else {
    // no change: just update file with last check time if you want (optional)
    // do nothing to avoid spam
}
