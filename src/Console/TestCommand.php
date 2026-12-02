<?php

namespace NoPanic\Client\Console;

use NoPanic\Client\Config;
use NoPanic\Client\Exceptions\TestException;
use NoPanic\Client\Report\ExceptionSerializer;
use NoPanic\Client\Report\FrameCollector;
use NoPanic\Client\Report\ReportFactory;
use NoPanic\Client\Store\MemoryStore;
use NoPanic\Client\Transport\Transport;

final class TestCommand
{
    public function __construct(private Output $output) {}

    public function run(Config $config): int
    {
        if ($config->key === null) {
            $this->output->error('No NoPanic key. Set NOPANIC_KEY or pass --key.');

            return 1;
        }

        if (! $config->isActive()) {
            $this->output->line("NoPanic is not active for stage \"{$config->stage}\" (active: ".implode(', ', $config->enabledEnvironments).'). Sending the test exception anyway.');
        }

        $factory = new ReportFactory($config, new ExceptionSerializer(new FrameCollector($config)));
        $payload = $factory->make(new TestException('This is a test exception from the NoPanic CLI.'));
        // A fresh store, so a pause after a 429 in the app's store cannot swallow the diagnostic.
        $transport = new Transport($config, Transport::defaultSender(), new MemoryStore);

        $status = $transport->sendReport($payload);

        if ($status === null) {
            $this->output->error('Could not reach NoPanic.');

            return 1;
        }

        if ($status === 202) {
            $this->output->line("Test exception sent (HTTP {$status}). It should appear in NoPanic shortly.");

            return 0;
        }

        $this->output->error($status === 401
            ? 'NoPanic rejected the key. Check NOPANIC_KEY.'
            : "NoPanic responded with HTTP status {$status}.");

        return 1;
    }
}
