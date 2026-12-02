<?php

namespace NoPanic\Client\Store;

use NoPanic\Client\Contracts\Store;

final class ApcuStore implements Store
{
    public static function isAvailable(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = apcu_fetch($key, $success);

        return $success ? $value : $default;
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        apcu_store($key, $value, $seconds);
    }

    public function increment(string $key, int $amount, int $seconds): ?int
    {
        apcu_add($key, 0, $seconds);

        $value = apcu_inc($key, $amount);

        return is_int($value) ? $value : null;
    }

    public function pull(string $key): mixed
    {
        $value = $this->get($key);

        apcu_delete($key);

        return $value;
    }
}
