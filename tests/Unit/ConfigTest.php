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
        ->and($config->enabledEnvironments)->toBe(['production', 'prod', 'staging'])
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

it('accepts snake_case option names', function () {
    $config = Config::fromArray([
        'send_user' => false,
        'enabled_environments' => ['production'],
        'send_request_body' => true,
        'censor_headers' => ['x-secret'],
        'max_events' => 5,
        'max_frames' => 6,
        'snippet_lines' => 7,
        'timeout_seconds' => 8,
        'reports_per_error_per_minute' => 9,
        'error_levels' => E_ALL,
        'application_version' => '1.2.3',
        'application_path' => '/srv/app',
        'framework_version' => '7.1',
    ]);

    expect($config->sendUser)->toBeFalse()
        ->and($config->enabledEnvironments)->toBe(['production'])
        ->and($config->sendRequestBody)->toBeTrue()
        ->and($config->censorHeaders)->toBe(['x-secret'])
        ->and($config->maxEvents)->toBe(5)
        ->and($config->maxFrames)->toBe(6)
        ->and($config->snippetLines)->toBe(7)
        ->and($config->timeoutSeconds)->toBe(8)
        ->and($config->reportsPerErrorPerMinute)->toBe(9)
        ->and($config->errorLevels)->toBe(E_ALL)
        ->and($config->applicationVersion)->toBe('1.2.3')
        ->and($config->applicationPath)->toBe('/srv/app')
        ->and($config->frameworkVersion)->toBe('7.1');
});

it('prefers the camelCase name when both spellings are given', function () {
    $config = Config::fromArray(['send_user' => true, 'sendUser' => false, 'maxEvents' => 3, 'max_events' => 30]);

    expect($config->sendUser)->toBeFalse()
        ->and($config->maxEvents)->toBe(3);
});

it('reads variables that a dotenv loader only put in $_SERVER or $_ENV', function () {
    $_SERVER['NOPANIC_KEY'] = 'from-server';
    $_ENV['NOPANIC_KEY'] = 'from-env';
    $_ENV['NOPANIC_STAGE'] = 'staging';
    $_SERVER['NOPANIC_APP_VERSION'] = 123;

    $config = Config::fromArray();

    expect($config->key)->toBe('from-server')
        ->and($config->stage)->toBe('staging')
        ->and($config->applicationVersion)->toBeNull();
});

it('prefers the process environment over $_SERVER and $_ENV', function () {
    putenv('NOPANIC_KEY=from-process');
    $_SERVER['NOPANIC_KEY'] = 'from-server';

    expect(Config::fromArray()->key)->toBe('from-process');
});

it('is active in the prod stage that Symfony uses', function () {
    putenv('APP_ENV=prod');

    expect(Config::fromArray(['key' => 'k'])->isActive())->toBeTrue();
});

it('accepts a client version for bundled copies', function () {
    expect(Config::fromArray(['clientVersion' => '0.1.0'])->clientVersion)->toBe('0.1.0')
        ->and(Config::fromArray(['client_version' => '0.2.0'])->clientVersion)->toBe('0.2.0');
});
