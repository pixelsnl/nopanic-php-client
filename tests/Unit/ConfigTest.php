<?php

use NoPanic\Client\Config;

it('falls back to environment variables', function () {
    putenv('NOPANIC_KEY=abc');
    putenv('NOPANIC_STAGE=staging');
    putenv('NOPANIC_APP_VERSION=2.1.0');

    $config = Config::fromArray();

    expect($config->key)->toBe('abc')
        ->and($config->stage)->toBe('staging')
        ->and($config->applicationVersion)->toBe('2.1.0')
        ->and($config->isActive())->toBeTrue();
});

it('uses APP_ENV and then production as stage', function () {
    putenv('APP_ENV=local');
    expect(Config::fromArray(['key' => 'k'])->stage)->toBe('local')
        ->and(Config::fromArray(['key' => 'k'])->isActive())->toBeFalse();

    putenv('APP_ENV');
    expect(Config::fromArray(['key' => 'k'])->stage)->toBe('production');
});

it('is inactive without a key', function () {
    expect(Config::fromArray()->isActive())->toBeFalse();
});

it('derives other api urls from the endpoint', function () {
    expect(Config::fromArray(['endpoint' => 'http://127.0.0.1:8123/api/v1/reports'])->apiUrl('security/sync'))
        ->toBe('http://127.0.0.1:8123/api/v1/security/sync');
});

it('prefers explicit options over environment variables', function () {
    putenv('NOPANIC_KEY=env');

    expect(Config::fromArray(['key' => 'given'])->key)->toBe('given');
});

it('has the documented defaults', function () {
    $config = Config::fromArray();

    expect($config->endpoint)->toBe('https://ingest.nopanic.app/api/v1/reports')
        ->and($config->enabledEnvironments)->toBe(['production', 'staging'])
        ->and($config->maxEvents)->toBe(50)
        ->and($config->maxFrames)->toBe(50)
        ->and($config->snippetLines)->toBe(10)
        ->and($config->timeoutSeconds)->toBe(2)
        ->and($config->reportsPerErrorPerMinute)->toBe(3)
        ->and($config->sendUser)->toBeTrue()
        ->and($config->sendRequestBody)->toBeFalse()
        ->and($config->framework)->toBe('php')
        ->and($config->frameworkVersion)->toBeNull()
        ->and($config->notifier)->toBeNull()
        ->and($config->ignore)->toBe([])
        ->and($config->censor)->toContain('password', 'signature')
        ->and($config->censorHeaders)->toContain('authorization', 'x-nopanic-key')
        ->and($config->errorLevels)->toBe(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE & ~E_USER_NOTICE);
});

it('resolves the application path to an existing directory', function () {
    expect(is_dir(Config::fromArray()->applicationPath))->toBeTrue();
});

it('applies an explicit application path', function () {
    expect(Config::fromArray(['applicationPath' => '/srv/app'])->applicationPath)->toBe('/srv/app');
});

it('ignores unknown options and falls back to the default endpoint host for a broken endpoint', function () {
    $config = Config::fromArray(['nonsense' => 1, 'endpoint' => 'not a url']);

    expect($config->apiUrl('/security/sync'))->toBe('https://ingest.nopanic.app/api/v1/security/sync');
});
