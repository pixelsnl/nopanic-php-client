<?php

namespace NoPanic\Client\Store;

use Closure;
use NoPanic\Client\Contracts\Store;
use RuntimeException;

final class FileStore implements Store
{
    private Closure $clock;

    /**
     * @param  (callable(): int)|null  $clock  Returns the current unix time.
     */
    public function __construct(private string $directory, ?callable $clock = null)
    {
        $this->clock = Closure::fromCallable($clock ?? 'time');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->read($this->path($key));

        return $entry === null ? $default : $entry[1];
    }

    public function put(string $key, mixed $value, int $seconds): void
    {
        $this->write($this->path($key), [($this->clock)() + $seconds, $value]);
    }

    public function increment(string $key, int $amount, int $seconds): int
    {
        return $this->quietly(function () use ($key, $amount, $seconds): int {
            $handle = fopen($this->path($key), 'c+');

            if ($handle === false) {
                throw new RuntimeException('Could not open the counter file.');
            }

            try {
                if (! flock($handle, LOCK_EX)) {
                    throw new RuntimeException('Could not lock the counter file.');
                }

                $entry = $this->decode((string) stream_get_contents($handle));
                $expiresAt = ($this->clock)() + $seconds;
                $value = 0;

                if ($entry !== null && is_int($entry[1])) {
                    [$expiresAt, $value] = $entry;
                }

                $value += $amount;

                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) json_encode([$expiresAt, $value]));
                fflush($handle);

                return $value;
            } finally {
                fclose($handle);
            }
        });
    }

    public function pull(string $key): mixed
    {
        $path = $this->path($key);
        $entry = $this->read($path);

        $this->quietly(function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });

        return $entry === null ? null : $entry[1];
    }

    private function path(string $key): string
    {
        return $this->directory.'/'.sha1($key).'.json';
    }

    /**
     * @return array{0: int, 1: mixed}|null
     */
    private function read(string $path): ?array
    {
        $contents = $this->quietly(fn (): string|false => is_file($path) ? file_get_contents($path) : false);

        if (! is_string($contents)) {
            return null;
        }

        return $this->decode($contents);
    }

    /**
     * @return array{0: int, 1: mixed}|null
     */
    private function decode(string $contents): ?array
    {
        $entry = json_decode($contents, true);

        if (! is_array($entry) || ! array_key_exists(0, $entry) || ! array_key_exists(1, $entry) || ! is_int($entry[0])) {
            return null;
        }

        if ($entry[0] <= ($this->clock)()) {
            return null;
        }

        return [$entry[0], $entry[1]];
    }

    /**
     * @param  array{0: int, 1: mixed}  $entry
     */
    private function write(string $path, array $entry): void
    {
        $written = $this->quietly(fn (): int|false => file_put_contents($path, (string) json_encode($entry), LOCK_EX));

        if ($written === false) {
            throw new RuntimeException('Could not write to the store directory.');
        }
    }

    /**
     * Runs filesystem calls without PHP warnings reaching the app's error handler.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function quietly(callable $operation): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
