<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\NoPanic;

set_error_handler(function (int $level, string $message): bool {
    echo "previous:{$message}\n";

    return true;
});

NoPanic::init(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']);

@trigger_error('quiet', E_USER_WARNING);
trigger_error('old', E_USER_DEPRECATED);

echo "done\n";
