<?php

namespace NoPanic\Client\Console;

use NoPanic\Client\Config;
use NoPanic\Client\Security\SecurityPayload;
use NoPanic\Client\Store\GuardedStore;
use NoPanic\Client\Store\StoreFactory;
use NoPanic\Client\Transport\Transport;

final class SecuritySyncCommand
{
    private const HASH_KEY = 'nopanic:security:hash';

    private const SENT_AT_KEY = 'nopanic:security:sent_at';

    private const KEEP_SECONDS = 60 * 60 * 24 * 30;

    private const RESEND_SECONDS = 60 * 60 * 24;

    public function __construct(private Output $output) {}

    /**
     * @param  array<string, string|bool>  $options
     */
    public function run(Config $config, array $options): int
    {
        if ($config->key === null) {
            $this->output->error('No NoPanic key. Set NOPANIC_KEY or pass --key.');

            return 1;
        }

        if (! $config->isActive()) {
            $this->output->line("NoPanic is not active for stage \"{$config->stage}\". Nothing was synced.");

            return 0;
        }

        $payload = SecurityPayload::build($config);
        $encoded = json_encode($payload);
        $hash = sha1($encoded === false ? '' : $encoded);
        $store = StoreFactory::make($config);

        if (($options['force'] ?? false) !== true && ! $this->isDue($store, $hash)) {
            $this->output->line('Nothing changed since the last security sync.');

            return 0;
        }

        $transport = new Transport($config, Transport::defaultSender(), $store);
        $response = $transport->post('security/sync', $payload, 10);

        if ($response === null) {
            $this->output->error('Could not reach NoPanic.');

            return 1;
        }

        if ($response->status === 401) {
            $this->output->error('NoPanic rejected the key. Check NOPANIC_KEY.');

            return 1;
        }

        if ($response->status === 413 || $response->status === 422) {
            $this->output->error("NoPanic rejected the security data (HTTP {$response->status}): {$response->body}");

            return 1;
        }

        if ($response->status < 200 || $response->status >= 300) {
            $this->output->error("NoPanic responded with HTTP status {$response->status}.");

            return 1;
        }

        $store->put(self::HASH_KEY, $hash, self::KEEP_SECONDS);
        $store->put(self::SENT_AT_KEY, time(), self::KEEP_SECONDS);

        $this->output->line('Sent '.count($payload['composer']).' composer packages and '.count($payload['npm'] ?? []).' npm packages to NoPanic.');

        return 0;
    }

    private function isDue(GuardedStore $store, string $hash): bool
    {
        $sentAt = $store->get(self::SENT_AT_KEY);

        if ($store->get(self::HASH_KEY) !== $hash || ! is_int($sentAt)) {
            return true;
        }

        return time() - $sentAt >= self::RESEND_SECONDS;
    }
}
