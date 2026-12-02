<?php

use NoPanic\Client\Config;
use NoPanic\Client\Context\Censor;
use NoPanic\Client\Context\CommandContext;
use NoPanic\Client\Context\EnvironmentContext;
use NoPanic\Client\Context\RequestContext;

function requestContext(array $options = [], array $server = [], ?array $post = null, ?string $rawBody = null, bool $isCli = false): RequestContext
{
    $config = Config::fromArray($options);

    return new RequestContext(new Censor($config), $config, $server + [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/orders/42/items/550e8400-e29b-41d4-a716-446655440000?token=x',
        'HTTP_HOST' => 'example.test',
        'REMOTE_ADDR' => '10.0.0.1',
    ], ['token' => 'x', 'page' => '2'], $post ?? [], $rawBody, $isCli);
}

it('describes a web request without its query string', function () {
    $result = requestContext()->provide();

    expect($result['entry_point'])->toBe([
        'type' => 'web',
        'identifier' => 'GET /orders/{id}/items/{id}',
        'handler' => null,
        'url' => 'http://example.test/orders/42/items/550e8400-e29b-41d4-a716-446655440000',
    ])
        ->and($result['attributes']['request']['query'])->toBe(['token' => '[censored]', 'page' => '2'])
        ->and($result['attributes']['request']['ip'])->toBe('10.0.0.1')
        ->and($result['attributes']['request']['method'])->toBe('GET');
});

it('uses https from the server flags or a forwarding header', function () {
    expect(requestContext(server: ['HTTPS' => 'on'])->provide()['entry_point']['url'])->toStartWith('https://')
        ->and(requestContext(server: ['HTTPS' => 'off'])->provide()['entry_point']['url'])->toStartWith('http://')
        ->and(requestContext(server: ['HTTP_X_FORWARDED_PROTO' => 'https'])->provide()['entry_point']['url'])->toStartWith('https://');
});

it('masks sensitive headers and lowercases header names', function () {
    $headers = requestContext(server: [
        'HTTP_AUTHORIZATION' => 'Bearer abc',
        'HTTP_USER_AGENT' => 'Pest',
        'CONTENT_TYPE' => 'text/plain',
        'HTTP_REFERER' => 'https://a.test/x?token=1',
    ])->provide()['attributes']['request']['headers'];

    expect($headers['authorization'])->toBe(['[censored]'])
        ->and($headers['user-agent'])->toBe(['Pest'])
        ->and($headers['content-type'])->toBe(['text/plain'])
        ->and($headers['referer'])->toBe(['https://a.test/x']);
});

it('leaves out the body unless sending it is enabled', function () {
    expect(requestContext(post: ['a' => 'b'])->provide()['attributes']['request'])->not->toHaveKey('body');
});

it('sends a censored form or json body when enabled', function () {
    $form = requestContext(['sendRequestBody' => true], post: ['name' => 'Jan', 'password' => 'x'])->provide();
    $json = requestContext(['sendRequestBody' => true], ['CONTENT_TYPE' => 'application/json'], rawBody: '{"api_key":"k","a":1}')->provide();

    expect($form['attributes']['request']['body'])->toBe(['name' => 'Jan', 'password' => '[censored]'])
        ->and($json['attributes']['request']['body'])->toBe(['api_key' => '[censored]', 'a' => 1]);
});

it('drops a body larger than 64 KB', function () {
    $raw = json_encode(['a' => str_repeat('x', 70000)]);
    $result = requestContext(['sendRequestBody' => true], ['CONTENT_TYPE' => 'application/json'], rawBody: $raw)->provide();

    expect($result['attributes']['request'])->not->toHaveKey('body');
});

it('provides nothing for a request in the CLI', function () {
    expect(requestContext(isCli: true)->provide())->toBe([]);
});

it('describes a command and masks sensitive options', function () {
    $censor = new Censor(Config::fromArray());
    $result = (new CommandContext($censor, ['bin/import', 'orders', '--password=geheim', '--limit=5'], true))->provide();

    expect($result['entry_point'])->toBe(['type' => 'cli', 'identifier' => 'import orders', 'handler' => null, 'url' => null])
        ->and($result['attributes']['command']['argv'])->toBe(['bin/import', 'orders', '--password=[censored]', '--limit=5']);
});

it('masks the value of a sensitive option that is passed as the next argument', function () {
    $censor = new Censor(Config::fromArray());
    $argv = ['bin/import', '--password', 'geheim', '--token', '--force', '--limit', '5', '--secret', 'abc', 'orders'];

    expect((new CommandContext($censor, $argv, true))->provide()['attributes']['command']['argv'])
        ->toBe(['bin/import', '--password', '[censored]', '--token', '--force', '--limit', '5', '--secret', '[censored]', 'orders'])
        ->and((new CommandContext($censor, ['bin/import', '--token=geheim'], true))->provide()['entry_point']['identifier'])
        ->toBe('import --token=[censored]');
});

it('uses only the script name for a command without arguments', function () {
    $censor = new Censor(Config::fromArray());

    expect((new CommandContext($censor, ['/usr/bin/worker'], true))->provide()['entry_point']['identifier'])->toBe('worker');
});

it('provides no command context outside the CLI', function () {
    expect((new CommandContext(new Censor(Config::fromArray()), ['x'], false))->provide())->toBe([]);
});

it('describes the environment', function () {
    $environment = (new EnvironmentContext)->provide()['attributes']['environment'];

    expect($environment)->toMatchArray(['php_version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'os' => PHP_OS_FAMILY])
        ->and($environment)->toHaveKey('memory_limit');
});
