<?php

namespace NoPanic\Client\Contracts;

interface Store
{
    public function get(string $key, mixed $default = null): mixed;

    public function put(string $key, mixed $value, int $seconds): void;

    /**
     * Adds to a counter that lives for $seconds from the moment it is created.
     */
    public function increment(string $key, int $amount, int $seconds): ?int;

    public function pull(string $key): mixed;
}
