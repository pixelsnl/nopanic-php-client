<?php

namespace NoPanic\Client\Transport;

use Closure;
use NoPanic\Client\Config;
use NoPanic\Client\Contracts\Sender;
use NoPanic\Client\Contracts\Store;
use Throwable;

final class Transport
{
    private const MAX_BYTES = 900000;

    private const PAUSE_KEY = 'nopanic:paused-until';

    private const NETWORK_FAILURE_PAUSE_SECONDS = 60;

    private int $pausedUntil = 0;

    private bool $isUnreachable = false;

    private Closure $clock;

    /**
     * @param  (callable(): int)|null  $clock  Returns the current unix time.
     */
    public function __construct(
        private Config $config,
        private Sender $sender,
        private Store $store,
        ?callable $clock = null,
    ) {
        $this->clock = Closure::fromCallable($clock ?? 'time');
    }

    public static function defaultSender(): Sender
    {
        return function_exists('curl_init') ? new CurlSender : new StreamSender;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendReport(array $payload): ?int
    {
        try {
            if ($this->isUnreachable || $this->isPaused()) {
                return null;
            }

            $body = $this->encode($payload);

            if ($body === null) {
                return null;
            }

            $response = $this->sender->send(
                $this->config->endpoint,
                $this->headers(),
                $body,
                $this->timeout(),
            );

            if ($response === null) {
                // A network failure or timeout: do not let every further report
                // of this process, nor of the next requests during the outage,
                // wait for the endpoint as well.
                $this->isUnreachable = true;
                $this->pauseFor(self::NETWORK_FAILURE_PAUSE_SECONDS);

                return null;
            }

            if ($response->status === 429) {
                $this->pauseFor((int) ($response->headers['retry-after'] ?? 0));
            }

            return $response->status;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function post(string $path, array $data, float $timeoutSeconds): ?Response
    {
        try {
            return $this->sender->send(
                $this->config->apiUrl($path),
                $this->headers(),
                $this->toJson($data),
                max(0.1, $timeoutSeconds),
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'X-NoPanic-Key' => (string) $this->config->key,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    private function timeout(): float
    {
        return max(0.1, (float) $this->config->timeoutSeconds);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encode(array $payload): ?string
    {
        $body = $this->toJson($payload);

        if (strlen($body) <= self::MAX_BYTES) {
            return $body;
        }

        $payload['events'] = [];
        $body = $this->toJson($payload);

        if (strlen($body) <= self::MAX_BYTES) {
            return $body;
        }

        if (isset($payload['attributes']) && is_array($payload['attributes']) && isset($payload['attributes']['request']) && is_array($payload['attributes']['request'])) {
            unset($payload['attributes']['request']['body']);
        }

        $body = $this->toJson($payload);

        return strlen($body) <= self::MAX_BYTES ? $body : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function toJson(array $payload): string
    {
        $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return is_string($json) ? $json : '{}';
    }

    private function isPaused(): bool
    {
        $now = ($this->clock)();

        if ($this->pausedUntil > $now) {
            return true;
        }

        $storedUntil = $this->store->get(self::PAUSE_KEY, 0);
        $storedUntil = is_numeric($storedUntil) ? (int) $storedUntil : 0;

        if ($storedUntil > $now) {
            $this->pausedUntil = $storedUntil;

            return true;
        }

        return false;
    }

    private function pauseFor(int $seconds): void
    {
        $seconds = min(max($seconds, 1), 3600);
        $this->pausedUntil = ($this->clock)() + $seconds;

        $this->store->put(self::PAUSE_KEY, $this->pausedUntil, $seconds);
    }
}
