<?php

namespace NoPanic\Client\Report;

use Composer\InstalledVersions;
use NoPanic\Client\Config;
use Throwable;

class ReportFactory
{
    private ?string $packageVersion = null;

    public function __construct(private Config $config, private ExceptionSerializer $serializer) {}

    /**
     * @param  array{entry_point?: ?array<string, mixed>, attributes?: array<string, mixed>, user?: ?array<string, mixed>}  $context
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function make(Throwable $exception, array $context = [], array $events = []): array
    {
        return array_merge([
            'notifier' => $this->notifier(),
            'seen_at' => (int) floor(microtime(true) * 1000),
            'stage' => $this->config->stage,
            'application_version' => $this->config->applicationVersion,
            'language_version' => PHP_VERSION,
            'framework' => $this->config->framework,
            'framework_version' => $this->config->frameworkVersion,
        ], $this->serializer->serialize($exception), [
            'entry_point' => $context['entry_point'] ?? null,
            'attributes' => $context['attributes'] ?? [],
            'user' => $context['user'] ?? null,
            'events' => $events,
            'suppressed_count' => 0,
        ]);
    }

    private function notifier(): string
    {
        $own = 'nopanic/php '.$this->packageVersion();

        return $this->config->notifier === null ? $own : "{$this->config->notifier} ({$own})";
    }

    private function packageVersion(): string
    {
        if ($this->packageVersion !== null) {
            return $this->packageVersion;
        }

        $version = $this->config->clientVersion;

        try {
            if ($version === null && class_exists(InstalledVersions::class)) {
                $version = InstalledVersions::getPrettyVersion('nopanic/php');
            }
        } catch (Throwable) {
            $version = null;
        }

        if ($version === null || str_starts_with($version, 'dev-')) {
            $version = 'dev';
        }

        return $this->packageVersion = $version;
    }
}
