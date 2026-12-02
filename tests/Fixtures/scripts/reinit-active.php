<?php

require __DIR__.'/../../../vendor/autoload.php';

use NoPanic\Client\NoPanic;

NoPanic::init(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']);
NoPanic::init(['key' => (string) getenv('NOPANIC_KEY'), 'endpoint' => (string) getenv('NOPANIC_ENDPOINT'), 'stage' => 'production']);

trigger_error('careful now', E_USER_WARNING);

echo "done\n";
