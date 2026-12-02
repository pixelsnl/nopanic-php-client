<?php

namespace NoPanic\Client\Console;

use NoPanic\Client\Config;
use NoPanic\Client\Store\StoreFactory;
use NoPanic\Client\Transport\Transport;

final class DeployCommand
{
    public function __construct(private Output $output, private string $workingDirectory) {}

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
            $this->output->line("NoPanic is not active for stage \"{$config->stage}\". No deploy recorded.");

            return 0;
        }

        $commit = $this->stringOption($options, 'commit') ?? $this->git(['rev-parse', 'HEAD']);
        $version = $this->stringOption($options, 'version')
            ?? $config->applicationVersion
            ?? $this->git(['rev-parse', '--short', 'HEAD']);

        if ($version === null) {
            $this->output->error('No version. Pass --version, set NOPANIC_APP_VERSION or run this inside a git repository.');

            return 1;
        }

        $transport = new Transport($config, Transport::defaultSender(), StoreFactory::make($config));
        $response = $transport->post('deploys', [
            'version' => $version,
            'commit' => $commit,
            'stage' => $config->stage,
        ], 10);

        if ($response === null) {
            $this->output->error('Could not reach NoPanic.');

            return 1;
        }

        if ($response->status === 202) {
            $this->output->line("Deploy {$version} recorded.");

            return 0;
        }

        $this->output->error($response->status === 401
            ? 'NoPanic rejected the key. Check NOPANIC_KEY.'
            : "NoPanic responded with HTTP status {$response->status}.");

        return 1;
    }

    /**
     * @param  array<string, string|bool>  $options
     */
    private function stringOption(array $options, string $name): ?string
    {
        $value = $options[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments): ?string
    {
        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open(
                array_merge(['git'], $arguments),
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                $this->workingDirectory,
            );

            if (! is_resource($process)) {
                return null;
            }

            $output = trim((string) stream_get_contents($pipes[1]));
            fclose($pipes[1]);

            return proc_close($process) === 0 && $output !== '' ? $output : null;
        } finally {
            restore_error_handler();
        }
    }
}
