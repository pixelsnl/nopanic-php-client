<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\Handlers\ErrorHandlers;
use NoPanic\Client\NoPanic;

// A platform fatal handler, registered before NoPanic like the one of WordPress:
// it hands the fatal over, shows an error page and ends the process, so no
// shutdown function after it runs.
register_shutdown_function(function (): void {
    ErrorHandlers::handleFatal(error_get_last());

    echo "error-page\n";

    exit(1);
});

NoPanic::init(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']);

if (getenv('NOPANIC_TEST_FATAL') === 'out-of-memory') {
    $buffer = '';

    while (true) {
        $buffer .= str_repeat('x', 1024 * 1024);
    }
}

nopanic_test_function_that_does_not_exist();
