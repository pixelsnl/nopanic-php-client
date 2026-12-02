<?php

$statusFile = getenv('NOPANIC_TEST_STATUS');
$logFile = getenv('NOPANIC_TEST_LOG');

$headers = [];

foreach (getallheaders() as $name => $value) {
    $headers[strtolower($name)] = $value;
}

if (is_string($logFile) && $logFile !== '') {
    file_put_contents($logFile, json_encode([
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'uri' => $_SERVER['REQUEST_URI'] ?? '',
        'headers' => $headers,
        'body' => file_get_contents('php://input'),
    ], JSON_INVALID_UTF8_SUBSTITUTE)."\n", FILE_APPEND | LOCK_EX);
}

$status = 202;
$extra = [];
$sleep = 0;

if (is_string($statusFile) && $statusFile !== '' && is_file($statusFile)) {
    $config = json_decode((string) file_get_contents($statusFile), true);

    if (is_array($config) && isset($config['status']) && is_int($config['status'])) {
        $status = $config['status'];
        $sleep = is_int($config['sleep'] ?? null) ? $config['sleep'] : 0;
        $extra = is_array($config['headers'] ?? null) ? $config['headers'] : [];
    }
}

if ($sleep > 0) {
    sleep($sleep);
}

http_response_code($status);

foreach ($extra as $name => $value) {
    header("{$name}: {$value}");
}

header('Content-Type: application/json');
echo '{}';
