<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\Client;
use NoPanic\Client\Config;
use NoPanic\Client\Handlers\ErrorHandlers;
use NoPanic\Client\Store\MemoryStore;

// A web request defers reports to shutdown.
$client = new Client(
    Config::fromArray(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']),
    null,
    new MemoryStore,
    false,
);
ErrorHandlers::register($client);

trigger_error('during the request', E_USER_WARNING);

register_shutdown_function(function (): void {
    trigger_error('in a later shutdown function', E_USER_WARNING);
});

echo "done\n";
