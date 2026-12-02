<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\NoPanic;

set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $level, $file, $line);
});

NoPanic::init(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']);

try {
    trigger_error('converted', E_USER_WARNING);
} catch (ErrorException $exception) {
    echo "caught:{$exception->getMessage()}\n";
}
