<?php

namespace NoPanic\Client;

use Composer\InstalledVersions;
use Throwable;

final class Config
{
    public const DEFAULT_ENDPOINT = 'https://ingest.nopanic.app/api/v1/reports';

    public ?string $key = null;

    public string $endpoint = self::DEFAULT_ENDPOINT;

    /** @var list<string> */
    public array $enabledEnvironments = ['production', 'prod', 'staging'];

    public string $stage = 'production';

    public ?string $applicationVersion = null;

    public string $applicationPath = '';

    public bool $sendUser = true;

    public bool $sendRequestBody = false;

    /** @var list<string> */
    public array $censor = [
        'password',
        'password_confirmation',
        'current_password',
        'token',
        'api_key',
        'secret',
        'credit_card',
        'card_number',
        'cvc',
        'cvv',
        'pin',
        'otp',
        'iban',
        'bsn',
        'ssn',
        'signature',
    ];

    /** @var list<string> */
    public array $censorHeaders = [
        'authorization',
        'cookie',
        'set-cookie',
        'x-csrf-token',
        'x-xsrf-token',
        'x-nopanic-key',
        'proxy-authorization',
        'x-api-key',
        'x-auth-token',
        'x-auth-key',
    ];

    public int $maxEvents = 50;

    public int $maxFrames = 50;

    public int $snippetLines = 10;

    public int $timeoutSeconds = 2;

    public int $reportsPerErrorPerMinute = 3;

    public int $errorLevels = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE & ~E_USER_NOTICE;

    /** @var list<class-string> */
    public array $ignore = [];

    public ?string $notifier = null;

    /**
     * The version of this package, for a copy that is bundled without Composer
     * metadata, such as a prefixed copy inside a WordPress plugin.
     */
    public ?string $clientVersion = null;

    public string $framework = 'php';

    public ?string $frameworkVersion = null;

    private function __construct() {}

    /**
     * Options are named in camelCase. The snake_case spelling of each option is
     * accepted too; when both are given, camelCase wins.
     *
     * @param  array<string, mixed>  $options
     */
    public static function fromArray(array $options = []): self
    {
        $options = self::normaliseOptionNames($options);
        $config = new self;

        $config->key = self::stringOption($options, 'key') ?? self::environment('NOPANIC_KEY');
        $config->endpoint = self::stringOption($options, 'endpoint') ?? self::environment('NOPANIC_ENDPOINT') ?? self::DEFAULT_ENDPOINT;
        $config->stage = self::stringOption($options, 'stage')
            ?? self::environment('NOPANIC_STAGE')
            ?? self::environment('APP_ENV')
            ?? 'production';
        $config->applicationVersion = self::stringOption($options, 'applicationVersion') ?? self::environment('NOPANIC_APP_VERSION');
        $config->applicationPath = self::stringOption($options, 'applicationPath') ?? self::defaultApplicationPath();
        $config->notifier = self::stringOption($options, 'notifier');
        $config->clientVersion = self::stringOption($options, 'clientVersion');
        $config->framework = self::stringOption($options, 'framework') ?? $config->framework;
        $config->frameworkVersion = self::stringOption($options, 'frameworkVersion');

        $config->enabledEnvironments = self::listOption($options, 'enabledEnvironments', $config->enabledEnvironments);
        $config->censor = self::listOption($options, 'censor', $config->censor);
        $config->censorHeaders = self::listOption($options, 'censorHeaders', $config->censorHeaders);
        /** @var list<class-string> $ignore */
        $ignore = self::listOption($options, 'ignore', $config->ignore);
        $config->ignore = $ignore;

        $config->sendUser = self::boolOption($options, 'sendUser', $config->sendUser);
        $config->sendRequestBody = self::boolOption($options, 'sendRequestBody', $config->sendRequestBody);

        $config->maxEvents = self::intOption($options, 'maxEvents', $config->maxEvents);
        $config->maxFrames = self::intOption($options, 'maxFrames', $config->maxFrames);
        $config->snippetLines = self::intOption($options, 'snippetLines', $config->snippetLines);
        $config->timeoutSeconds = self::intOption($options, 'timeoutSeconds', $config->timeoutSeconds);
        $config->reportsPerErrorPerMinute = self::intOption($options, 'reportsPerErrorPerMinute', $config->reportsPerErrorPerMinute);
        $config->errorLevels = self::intOption($options, 'errorLevels', $config->errorLevels);

        return $config;
    }

    public function isActive(): bool
    {
        return $this->key !== null && in_array($this->stage, $this->enabledEnvironments, true);
    }

    public function apiUrl(string $path): string
    {
        $parts = parse_url($this->endpoint);
        $parts = is_array($parts) ? $parts : [];
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? 'ingest.nopanic.app';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}/api/v1/".ltrim($path, '/');
    }

    /**
     * Turns snake_case option names into camelCase, keeping a camelCase name that is given as well.
     *
     * @param  array<array-key, mixed>  $options
     * @return array<array-key, mixed>
     */
    public static function normaliseOptionNames(array $options): array
    {
        $normalised = $options;

        foreach ($options as $name => $value) {
            if (! is_string($name) || ! str_contains($name, '_')) {
                continue;
            }

            unset($normalised[$name]);
            $camelCase = lcfirst(str_replace('_', '', ucwords(strtolower($name), '_')));

            if (! array_key_exists($camelCase, $options)) {
                $normalised[$camelCase] = $value;
            }
        }

        return $normalised;
    }

    /**
     * Reads the process environment, then $_SERVER and $_ENV, where dotenv
     * loaders such as Symfony's put variables without calling putenv().
     */
    private static function environment(string $name): ?string
    {
        $value = getenv($name);

        if ($value === false) {
            $value = null;

            foreach ([$_SERVER, $_ENV] as $variables) {
                if (isset($variables[$name]) && is_string($variables[$name])) {
                    $value = $variables[$name];

                    break;
                }
            }
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function defaultApplicationPath(): string
    {
        try {
            if (class_exists(InstalledVersions::class)) {
                $path = InstalledVersions::getRootPackage()['install_path'];
                $real = realpath($path);

                if ($real !== false) {
                    return $real;
                }
            }
        } catch (Throwable) {
            // Fall through to the location of this package.
        }

        $packageRoot = dirname(__DIR__);
        $vendor = dirname($packageRoot, 2);

        return basename($vendor) === 'vendor' ? dirname($vendor) : $packageRoot;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function stringOption(array $options, string $name): ?string
    {
        $value = $options[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  list<string>  $default
     * @return list<string>
     */
    private static function listOption(array $options, string $name, array $default): array
    {
        $value = $options[$name] ?? null;

        if (! is_array($value)) {
            return $default;
        }

        return array_values(array_filter($value, 'is_string'));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function boolOption(array $options, string $name, bool $default): bool
    {
        $value = $options[$name] ?? null;

        return is_bool($value) ? $value : $default;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function intOption(array $options, string $name, int $default): int
    {
        $value = $options[$name] ?? null;

        return is_int($value) ? $value : $default;
    }
}
