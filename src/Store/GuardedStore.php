<?php

namespace NoPanic\Client\Store;

use Closure;
use ErrorException;
use NoPanic\Client\Contracts\Store;
use Throwable;

final class GuardedStore implements Store
{
    private bool $disabled = false;

    private MemoryStore $fallback;

    public function __construct(private Store $inner, ?MemoryStore $fallback = null)
    {
        $this->fallback = $fallback ?? new MemoryStore;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->attempt(fn (Store $store): mixed => $store->get($key, $default));
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        $this->attempt(function (Store $store) use ($key, $value, $seconds): void {
            $store->put($key, $value, $seconds);
        });
    }

    public function increment(string $key, int $amount, int $seconds): ?int
    {
        return $this->attempt(fn (Store $store): ?int => $store->increment($key, $amount, $seconds));
    }

    public function pull(string $key): mixed
    {
        return $this->attempt(fn (Store $store): mixed => $store->pull($key));
    }

    /**
     * @template T
     *
     * @param  Closure(Store): T  $operation
     * @return T
     */
    private function attempt(Closure $operation): mixed
    {
        if ($this->disabled) {
            return $operation($this->fallback);
        }

        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return $operation($this->inner);
        } catch (Throwable) {
            $this->disabled = true;

            return $operation($this->fallback);
        } finally {
            restore_error_handler();
        }
    }
}
