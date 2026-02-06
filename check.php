<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Dotenv\Dotenv;

$dotenv = Dotenv::createImmutable(__DIR__);
$dotenv->load();

$host = (string)($_ENV['HOST'] ?? '');
$port = (int)($_ENV['PORT'] ?? 80); // allow override from .env
$timeoutSec = (float)($_ENV['TIMEOUT_SEC'] ?? 1.0);

$botToken = (string)($_ENV['TG_BOT_TOKEN'] ?? '');
$chatId   = (string)($_ENV['TG_CHAT_ID'] ?? '');

if ($host === '') {
    fwrite(STDERR, "HOST is empty. Set HOST in .env\n");
    exit(2);
}

$stateDir = __DIR__ . '/state';
if (!is_dir($stateDir)) {
    mkdir($stateDir, 0775, true);
}

$stateFile = $stateDir . "/host_state_" . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $host) . "_{$port}.json";

function loadState(string $file): array
{
    if (!is_file($file)) {
        return [
            'last_ok' => null,
            'last_change_at' => null,
            'last_check_at' => null,
            'last_method' => null,
            'last_latency_ms' => null,
            'last_error' => null,
        ];
    }

    $data = json_decode((string)file_get_contents($file), true);

    if (!is_array($data)) {
        return [
            'last_ok' => null,
            'last_change_at' => null,
            'last_check_at' => null,
            'last_method' => null,
            'last_latency_ms' => null,
            'last_error' => null,
        ];
    }

    return array_merge(
        [
            'last_ok' => null,
            'last_change_at' => null,
            'last_check_at' => null,
            'last_method' => null,
            'last_latency_ms' => null,
            'last_error' => null,
        ],
        $data
    );
}

function saveState(string $file, array $state): void
{
    file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function checkHostTcp(string $host, int $port, float $timeoutSec): array
{
    $start = microtime(true);
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeoutSec);
    $latencyMs = (microtime(true) - $start) * 1000;

    if (is_resource($fp)) {
        fclose($fp);
        return ['ok' => true, 'latency_ms' => $latencyMs, 'error' => null, 'method' => "tcp:{$port}"];
    }

    $err = $errstr ?: ("errno=" . $errno);
    return ['ok' => false, 'latency_ms' => $latencyMs, 'error' => $err, 'method' => "tcp:{$port}"];
}

function checkHostIcmpPing(string $host, float $timeoutSec): array
{
    // Use system ping for ICMP. Works without raw sockets in PHP.
    // Linux: ping -c 1 -W <seconds> host
    // Note: On some systems ping may require special permissions (cap_net_raw / setuid).
    $timeoutInt = (int)max(1, ceil($timeoutSec));

    $cmd = sprintf(
        'ping -n -c 1 -W %d %s 2>&1',
        $timeoutInt,
        escapeshellarg($host)
    );

    $start = microtime(true);
    $output = [];
    $exitCode = 0;
    @exec($cmd, $output, $exitCode);
    $latencyMs = (microtime(true) - $start) * 1000;

    if ($exitCode === 0) {
        $out = implode("\n", $output);

        // Try to parse "time=XX ms"
        $parsedLatency = null;
        if (preg_match('/time[=<]([\d.]+)\s*ms/i', $out, $m)) {
            $parsedLatency = (float)$m[1];
        }

        return [
            'ok' => true,
            'latency_ms' => $parsedLatency ?? $latencyMs,
            'error' => null,
            'method' => 'icmp:ping',
        ];
    }

    $err = trim(implode("\n", $output));
    if ($err === '') {
        $err = "ping exitCode={$exitCode}";
    }

    return [
        'ok' => false,
        'latency_ms' => $latencyMs,
        'error' => $err,
        'method' => 'icmp:ping',
    ];
}

function tgSend(string $botToken, string $chatId, string $text): void
{
    if ($botToken === '' || $chatId === '') {
        return;
    }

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

function formatLine(array $result, array $state, string $host, int $port, string $now): string
{
    $status = $result['ok'] ? 'UP' : 'DOWN';
    $lat = number_format((float)$result['latency_ms'], 1);
    $method = (string)$result['method'];
    $lastChange = $state['last_change_at'] ?? null;

    $line = "[{$now}] {$host}:{$port} {$status} | {$lat}ms | {$method}";
    if ($lastChange) {
        $line .= " | last_change_at={$lastChange}";
    }
    if (!$result['ok'] && !empty($result['error'])) {
        $line .= " | error=" . preg_replace('/\s+/', ' ', (string)$result['error']);
    }

    return $line;
}

$state = loadState($stateFile);
$now = date('c');

// 1) Try ICMP ping
$result = checkHostIcmpPing($host, $timeoutSec);

// 2) Fallback to TCP check if ping is not usable (permission, command missing, etc.)
if ($result['ok'] === false) {
    // If you want to fallback only on "permission/command" errors, you can filter here.
    $tcp = checkHostTcp($host, $port, $timeoutSec);
    // Use TCP result if it succeeds or if ping produced a likely "not available" error.
    $result = $tcp;
}

// Update "last check" ALWAYS
$state['last_check_at'] = $now;
$state['last_method'] = $result['method'];
$state['last_latency_ms'] = $result['latency_ms'];
$state['last_error'] = $result['error'];

$lastOk = $state['last_ok'];

if ($lastOk === null) {
    // first run: store initial status and notify once
    $state['last_ok'] = $result['ok'];
    $state['last_change_at'] = $now;
    saveState($stateFile, $state);

    echo formatLine($result, $state, $host, $port, $now) . PHP_EOL;

    tgSend($botToken, $chatId, "Monitor started: {$host}:{$port} is " . ($result['ok'] ? "✅ UP" : "🚨 DOWN") . "\nTime: {$now}");
    exit(0);
}

if ($result['ok'] !== $lastOk) {
    $state['last_ok'] = $result['ok'];
    $state['last_change_at'] = $now;
    saveState($stateFile, $state);

    echo formatLine($result, $state, $host, $port, $now) . PHP_EOL;

    $msg = ($result['ok'] ? "✅ UP" : "🚨 DOWN") .
        " {$host}:{$port}\n" .
        "Method: {$result['method']}\n" .
        "Latency: " . number_format((float)$result['latency_ms'], 1) . "ms\n" .
        "Time: {$now}";

    if (!$result['ok'] && !empty($result['error'])) {
        $msg .= "\nError: " . (string)$result['error'];
    }

    tgSend($botToken, $chatId, $msg);
} else {
    // No change: still persist last_check_at
    saveState($stateFile, $state);

    echo formatLine($result, $state, $host, $port, $now) . PHP_EOL;
}

exit($result['ok'] ? 0 : 1);
