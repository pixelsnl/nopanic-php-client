<?php

namespace NoPanic\Client\Contracts;

use NoPanic\Client\Transport\Response;

interface Sender
{
    /**
     * Posts the body and returns the response, or null on a network failure. Never throws.
     *
     * @param  array<string, string>  $headers
     */
    public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response;
}
