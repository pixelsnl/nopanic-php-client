<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\NoPanic;

set_error_handler(function (int $level, string $message): void {
    echo "handled:{$message}\n";
});

NoPanic::init(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']);

trigger_error('careful now', E_USER_WARNING);
