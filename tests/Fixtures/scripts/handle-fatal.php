<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\Client;
use NoPanic\Client\Config;
use NoPanic\Client\Handlers\ErrorHandlers;
use NoPanic\Client\Store\MemoryStore;

// A platform fatal handler, registered before NoPanic like the one of WordPress:
// it hands the fatal over, shows an error page and ends the process, so no
// shutdown function after it runs.
register_shutdown_function(function (): void {
    ErrorHandlers::handleFatal(error_get_last());

    echo "error-page\n";

    exit(1);
});

// Reported as a web request, so a handled exception is deferred until shutdown.
$client = new Client(
    Config::fromArray(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']),
    null,
    new MemoryStore,
    false,
);
ErrorHandlers::register($client);

$client->report(new RuntimeException('deferred earlier in the request'));

if (getenv('NOPANIC_TEST_FATAL') === 'out-of-memory') {
    $buffer = '';

    while (true) {
        $buffer .= str_repeat('x', 1024 * 1024);
    }
}

nopanic_test_function_that_does_not_exist();
