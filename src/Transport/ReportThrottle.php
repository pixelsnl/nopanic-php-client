<?php

namespace NoPanic\Client\Transport;

use Closure;
use NoPanic\Client\Config;
use NoPanic\Client\Store\GuardedStore;

final class ReportThrottle
{
    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, int> */
    private array $skipped = [];

    private string $currentMinute = '';

    private Closure $clock;

    /**
     * @param  (callable(): int)|null  $clock  Returns the current unix time.
     */
    public function __construct(
        private Config $config,
        private GuardedStore $store,
        ?callable $clock = null,
    ) {
        $this->clock = Closure::fromCallable($clock ?? 'time');
    }

    public function attempt(string $signature): ?int
    {
        $minute = gmdate('YmdHi', ($this->clock)());
        $hash = sha1($signature);

        if ($minute !== $this->currentMinute) {
            $this->counts = [];
            $this->currentMinute = $minute;
        }

        $key = "nopanic:throttle:{$hash}:{$minute}";
        $stored = $this->store->get($key, 0);
        $count = max($this->counts[$key] ?? 0, is_numeric($stored) ? (int) $stored : 0);

        if ($count >= $this->config->reportsPerErrorPerMinute) {
            $this->rememberSkips($hash, 1);

            return null;
        }

        $this->counts[$key] = $count + 1;
        $this->store->put($key, $count + 1, 120);

        return $this->pullSkipped($hash);
    }

    public function recordSkipped(string $signature, int $times): void
    {
        if ($times < 1) {
            return;
        }

        $this->rememberSkips(sha1($signature), $times);
    }

    private function rememberSkips(string $hash, int $times): void
    {
        $this->skipped[$hash] = ($this->skipped[$hash] ?? 0) + $times;

        if (count($this->skipped) > 500) {
            $this->skipped = array_slice($this->skipped, -250, null, true);
        }

        $this->store->increment($this->skippedKey($hash), $times, 3600);
    }

    private function pullSkipped(string $hash): int
    {
        $skippedInMemory = $this->skipped[$hash] ?? 0;
        unset($this->skipped[$hash]);

        $pulled = $this->store->pull($this->skippedKey($hash));

        if ($this->store->isDisabled()) {
            return $skippedInMemory;
        }

        return is_numeric($pulled) ? (int) $pulled : 0;
    }

    private function skippedKey(string $hash): string
    {
        return "nopanic:skipped:{$hash}";
    }
}
