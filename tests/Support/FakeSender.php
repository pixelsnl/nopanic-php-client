<?php

namespace NoPanic\Client\Tests\Support;

use NoPanic\Client\Contracts\Sender;
use NoPanic\Client\Transport\Response;

class FakeSender implements Sender
{
    /** @var list<array<string, mixed>> */
    public array $payloads = [];

    public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response
    {
        $this->payloads[] = json_decode($body, true);

        return new Response(202);
    }
}
