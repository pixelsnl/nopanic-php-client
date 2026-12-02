<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\Client;
use NoPanic\Client\Config;
use NoPanic\Client\Handlers\ErrorHandlers;
use NoPanic\Client\Store\MemoryStore;

// Reported as a web request, the way most out-of-memory fatals happen.
$client = new Client(
    Config::fromArray(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']),
    null,
    new MemoryStore,
    false,
);
ErrorHandlers::register($client);

function grow(): void
{
    $chunks = [];

    while (true) {
        $chunks[] = str_repeat('x', 64 * 1024);
    }
}

grow();
