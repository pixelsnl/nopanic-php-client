<?php

namespace NoPanic\Client\Security;

use NoPanic\Client\Config;

final class SecurityPayload
{
    /**
     * @return array{stage: string, composer: list<array{name: string, version: string}>, npm: list<array{name: string, version: string, dev: bool}>|null, environment: array{php_version: string, environment: string, framework: string, framework_version: string|null, app_version: string|null}}
     */
    public static function build(Config $config): array
    {
        $path = rtrim($config->applicationPath, '/');

        return [
            'stage' => $config->stage,
            'composer' => LockfileReader::composer($path.'/composer.lock'),
            'npm' => LockfileReader::npm($path.'/package-lock.json'),
            'environment' => [
                'php_version' => PHP_VERSION,
                'environment' => $config->stage,
                'framework' => $config->framework,
                'framework_version' => $config->frameworkVersion,
                'app_version' => $config->applicationVersion,
            ],
        ];
    }
}
