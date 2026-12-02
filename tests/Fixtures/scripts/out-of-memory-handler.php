<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\Client;
use NoPanic\Client\Config;
use NoPanic\Client\Handlers\ErrorHandlers;
use NoPanic\Client\Store\MemoryStore;

// The previous error handler runs out of memory while handling a warning.
set_error_handler(function (int $level, string $message): bool {
    $GLOBALS['chunks'] = [];

    while (true) {
        $GLOBALS['chunks'][] = str_repeat('x', 1000);
    }
});

// Reported as a web request, the way most out-of-memory fatals happen.
$client = new Client(
    Config::fromArray(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']),
    null,
    new MemoryStore,
    false,
);
ErrorHandlers::register($client);

trigger_error('before running out', E_USER_WARNING);
