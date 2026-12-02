<?php

namespace NoPanic\Client\Transport;

final class Response
{
    /**
     * @param  array<string, string>  $headers  Lowercase names.
     */
    public function __construct(
        public int $status,
        public array $headers = [],
        public string $body = '',
    ) {}
}
