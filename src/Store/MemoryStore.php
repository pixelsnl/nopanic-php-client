<?php

namespace NoPanic\Client\Store;

use Closure;
use NoPanic\Client\Contracts\Store;

final class MemoryStore implements Store
{
    /** @var array<string, array{0: int, 1: mixed}> */
    private array $items = [];

    private Closure $clock;

    /**
     * @param  (callable(): int)|null  $clock  Returns the current unix time.
     */
    public function __construct(?callable $clock = null)
    {
        $this->clock = Closure::fromCallable($clock ?? 'time');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (! $this->isLive($key)) {
            return $default;
        }

        return $this->items[$key][1];
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        $this->items[$key] = [($this->clock)() + $seconds, $value];
    }

    public function increment(string $key, int $amount, int $seconds): int
    {
        if (! $this->isLive($key) || ! is_int($this->items[$key][1])) {
            $this->put($key, 0, $seconds);
        }

        $value = $this->items[$key][1];
        $value = (is_int($value) ? $value : 0) + $amount;
        $this->items[$key][1] = $value;

        return $value;
    }

    public function pull(string $key): mixed
    {
        $value = $this->get($key);

        unset($this->items[$key]);

        return $value;
    }

    private function isLive(string $key): bool
    {
        if (! isset($this->items[$key])) {
            return false;
        }

        if ($this->items[$key][0] <= ($this->clock)()) {
            unset($this->items[$key]);

            return false;
        }

        return true;
    }
}
