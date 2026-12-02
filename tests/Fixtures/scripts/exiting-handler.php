<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\NoPanic;

// A legacy error page: render something and end the process.
set_error_handler(function (int $level, string $message): bool {
    echo "error-page:{$message}\n";

    exit(1);
});

NoPanic::init(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']);

trigger_error('careful now', E_USER_WARNING);

echo "not reached\n";
