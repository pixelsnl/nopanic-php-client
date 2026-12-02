<?php

namespace NoPanic\Client\Store;

use NoPanic\Client\Contracts\Store;

/**
 * APCu is shared by every site on the server, so each key is prefixed with a
 * value that is unique to the project.
 */
final class ApcuStore implements Store
{
    public function __construct(private string $prefix) {}

    public static function isAvailable(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    public function prefixedKey(string $key): string
    {
        return $this->prefix.$key;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = apcu_fetch($this->prefixedKey($key), $success);

        return $success ? $value : $default;
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        apcu_store($this->prefixedKey($key), $value, $seconds);
    }

    public function increment(string $key, int $amount, int $seconds): ?int
    {
        $key = $this->prefixedKey($key);

        apcu_add($key, 0, $seconds);

        $value = apcu_inc($key, $amount);

        return is_int($value) ? $value : null;
    }

    public function pull(string $key): mixed
    {
        $value = $this->get($key);

        apcu_delete($this->prefixedKey($key));

        return $value;
    }
}
