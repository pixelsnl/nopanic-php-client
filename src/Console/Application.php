<?php

namespace NoPanic\Client\Console;

use NoPanic\Client\Config;
use Throwable;

final class Application
{
    private const OPTIONS_WITH_VALUE = ['key', 'version', 'commit'];

    private const FLAGS = ['force'];

    /**
     * Environment variables that take priority over nopanic.php, per option.
     *
     * @var array<string, list<string>>
     */
    private const ENVIRONMENT = [
        'key' => ['NOPANIC_KEY'],
        'endpoint' => ['NOPANIC_ENDPOINT'],
        'stage' => ['NOPANIC_STAGE', 'APP_ENV'],
        'applicationVersion' => ['NOPANIC_APP_VERSION'],
    ];

    private Output $output;

    private string $workingDirectory;

    public function __construct(?Output $output = null, ?string $workingDirectory = null)
    {
        $this->output = $output ?? new Output;
        $this->workingDirectory = $workingDirectory ?? (getcwd() ?: '.');
    }

    /**
     * @param  list<string>  $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;

        if ($command === '--help' || $command === '-h' || $command === 'help') {
            $this->help();

            return 0;
        }

        if (! in_array($command, ['test', 'deploy', 'security-sync'], true)) {
            $this->help();

            return 1;
        }

        $options = $this->parseOptions(array_slice($argv, 2));

        if ($options === null) {
            $this->help();

            return 1;
        }

        $config = $this->config($options);

        return match ($command) {
            'test' => (new TestCommand($this->output))->run($config),
            'deploy' => (new DeployCommand($this->output, $this->workingDirectory))->run($config, $options),
            default => (new SecuritySyncCommand($this->output))->run($config, $options),
        };
    }

    /**
     * @param  list<string>  $arguments
     * @return array<string, string|bool>|null
     */
    private function parseOptions(array $arguments): ?array
    {
        $options = [];

        foreach ($arguments as $argument) {
            if (! str_starts_with($argument, '--')) {
                $this->output->error("Unexpected argument: {$argument}");

                return null;
            }

            [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);

            if (in_array($name, self::FLAGS, true) && $value === null) {
                $options[$name] = true;
            } elseif (in_array($name, self::OPTIONS_WITH_VALUE, true) && $value !== null) {
                $options[$name] = $value;
            } else {
                $this->output->error("Unknown or incomplete option: {$argument}");

                return null;
            }
        }

        return $options;
    }

    /**
     * Precedence, lowest first: nopanic.php, environment variables, --key.
     * Config gives explicit options priority over the environment, so a value
     * from nopanic.php is only passed on when its environment variables are unset.
     *
     * @param  array<string, string|bool>  $options
     */
    private function config(array $options): Config
    {
        $fromFile = Config::normaliseOptionNames($this->loadFile());

        foreach (self::ENVIRONMENT as $name => $variables) {
            foreach ($variables as $variable) {
                $value = getenv($variable);

                if (is_string($value) && $value !== '') {
                    unset($fromFile[$name]);
                }
            }
        }

        if (isset($options['key']) && is_string($options['key'])) {
            $fromFile['key'] = $options['key'];
        }

        return Config::fromArray($fromFile);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFile(): array
    {
        $path = rtrim($this->workingDirectory, '/').'/nopanic.php';

        if (! is_file($path)) {
            return [];
        }

        ob_start();

        try {
            $result = (static fn () => require $path)();
        } catch (Throwable $exception) {
            $this->output->error("Ignoring nopanic.php: {$exception->getMessage()}");

            return [];
        } finally {
            ob_end_clean();
        }

        if (! is_array($result)) {
            $this->output->error('Ignoring nopanic.php: it must return an array.');

            return [];
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    private function help(): void
    {
        $this->output->line('NoPanic CLI');
        $this->output->line();
        $this->output->line('Usage:');
        $this->output->line('  nopanic test [--key=KEY]');
        $this->output->line('  nopanic deploy [--version=VERSION] [--commit=SHA] [--key=KEY]');
        $this->output->line('  nopanic security-sync [--force] [--key=KEY]');
        $this->output->line();
        $this->output->line('The key comes from --key, then NOPANIC_KEY, then a nopanic.php in the current directory that returns an array of options.');
    }
}
