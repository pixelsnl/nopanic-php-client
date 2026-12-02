<?php

use Composer\InstalledVersions;
use NoPanic\Client\Client;
use NoPanic\Client\Config;
use NoPanic\Client\Contracts\ContextProvider;
use NoPanic\Client\Exceptions\TestException;
use NoPanic\Client\Handlers\ErrorHandlers;
use NoPanic\Client\Internal\OwnFailure;
use NoPanic\Client\Store\MemoryStore;
use NoPanic\Client\Tests\Support\FakeSender;
use NoPanic\Client\Tests\Support\PayloadContract;

/**
 * @param  array<string, mixed>  $options
 * @return array{0: Client, 1: FakeSender, 2: MemoryStore}
 */
function makeClient(array $options = [], bool $isCli = false): array
{
    $config = Config::fromArray($options + ['key' => 'np_test', 'stage' => 'production']);
    $sender = new FakeSender;
    $store = new MemoryStore;

    return [new Client($config, $sender, $store, $isCli), $sender, $store];
}

/**
 * The version that ReportFactory puts in the notifier: the installed version, or
 * "dev" on a branch checkout. On a tag checkout it is the tag.
 */
function expectedPackageVersion(): string
{
    $version = InstalledVersions::getPrettyVersion('nopanic/php');

    return $version === null || str_starts_with($version, 'dev-') ? 'dev' : $version;
}

class ClientTestIgnoredException extends RuntimeException {}

class ClientTestIgnoredChild extends ClientTestIgnoredException {}

it('sends a report that satisfies the payload contract', function () {
    [$client, $sender] = makeClient();

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads)->toHaveCount(1);
    PayloadContract::assertValid($sender->payloads[0]);
    expect($sender->payloads[0])->toHaveKeys(['notifier', 'seen_at', 'stage', 'application_version', 'language_version', 'framework', 'framework_version', 'exception', 'frames', 'entry_point', 'attributes', 'user', 'events', 'suppressed_count']);
    expect($sender->payloads[0]['framework'])->toBe('php');
});

it('defers reports outside the cli until flushed', function () {
    [$client, $sender] = makeClient();

    $client->report(new RuntimeException('Boom'));
    expect($sender->payloads)->toBe([]);

    $client->flush();
    expect($sender->payloads)->toHaveCount(1);

    $client->flush();
    expect($sender->payloads)->toHaveCount(1);
});

it('sends immediately in the cli', function () {
    [$client, $sender] = makeClient([], true);

    $client->report(new RuntimeException('Boom'));

    expect($sender->payloads)->toHaveCount(1);
});

it('does nothing when the config is inactive', function () {
    [$client, $sender] = makeClient(['stage' => 'local']);

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads)->toBe([]);
});

it('drops a report when beforeSend returns null', function () {
    [$client, $sender] = makeClient();
    $client->beforeSend(fn (array $payload) => null);

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads)->toBe([]);
});

it('drops a report when beforeSend throws', function () {
    [$client, $sender] = makeClient();
    $client->beforeSend(function (array $payload) {
        throw new LogicException('nope');
    });

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads)->toBe([]);
});

it('sends what beforeSend returns', function () {
    [$client, $sender] = makeClient();
    $client->beforeSend(function (array $payload) {
        $payload['stage'] = 'changed';

        return $payload;
    });

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads[0]['stage'])->toBe('changed');
});

it('ignores configured classes and their subclasses', function () {
    [$client, $sender] = makeClient(['ignore' => [ClientTestIgnoredException::class]]);

    $client->report(new ClientTestIgnoredException('a'), true);
    $client->report(new ClientTestIgnoredChild('b'), true);

    expect($sender->payloads)->toBe([]);
});

it('never reports exceptions from its own namespace except the test exception', function () {
    [$client, $sender] = makeClient();

    $client->report(new class extends RuntimeException {}, true);
    expect($sender->payloads)->toHaveCount(1);

    eval('namespace NoPanic\Client\Internal; class OwnFailure extends \RuntimeException {}');
    $client->report(new OwnFailure('own'), true);
    expect($sender->payloads)->toHaveCount(1);

    $client->report(new TestException('Hello'), true);
    expect($sender->payloads)->toHaveCount(2);
});

it('leaves the user out when sendUser is false', function () {
    [$client, $sender] = makeClient(['sendUser' => false]);
    $client->user(['id' => 7]);

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads[0]['user'])->toBeNull();
});

it('sends the user when sendUser is true', function () {
    [$client, $sender] = makeClient();
    $client->user(['id' => 7]);

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads[0]['user'])->toBe(['id' => 7]);
});

it('merges context with later sources winning per group and key', function () {
    [$client, $sender] = makeClient([], true);

    $client->addContextProvider(new class implements ContextProvider
    {
        public function provide(): array
        {
            return [
                'attributes' => ['environment' => ['sapi' => 'provider', 'extra' => 'kept'], 'custom' => ['a' => 1]],
                'entry_point' => ['type' => 'job', 'identifier' => 'Provider', 'handler' => 'ProviderHandler', 'url' => null],
                'user' => ['id' => 1, 'name' => 'Provider'],
            ];
        }
    });
    $client->context('custom', ['a' => 2, 'b' => 3]);
    $client->user(['name' => 'Manual']);
    $client->entryPoint('queue', 'Manual');

    $client->report(new RuntimeException('Boom'));

    $payload = $sender->payloads[0];
    expect($payload['attributes']['environment']['sapi'])->toBe('provider');
    expect($payload['attributes']['environment']['extra'])->toBe('kept');
    expect($payload['attributes']['environment'])->toHaveKey('php_version');
    expect($payload['attributes']['custom'])->toBe(['a' => 2, 'b' => 3]);
    expect($payload['user'])->toBe(['id' => 1, 'name' => 'Manual']);
    expect($payload['entry_point'])->toBe(['type' => 'queue', 'identifier' => 'Manual', 'handler' => 'ProviderHandler', 'url' => null]);
});

it('skips a context provider that throws and still sends', function () {
    [$client, $sender] = makeClient();

    $client->addContextProvider(new class implements ContextProvider
    {
        public function provide(): array
        {
            throw new LogicException('provider failed');
        }
    });

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads)->toHaveCount(1);
    expect($sender->payloads[0]['attributes'])->toHaveKey('environment');
});

it('skips context from providers that return the wrong shape without warnings', function () {
    [$client, $sender] = makeClient();
    $wrongShapes = [
        ['attributes' => 'x'],
        ['attributes' => ['g' => 'x'], 'user' => 'bob', 'entry_point' => 5],
    ];

    foreach ($wrongShapes as $shape) {
        $client->addContextProvider(new class($shape) implements ContextProvider
        {
            public function __construct(private array $shape) {}

            public function provide(): array
            {
                return $this->shape;
            }
        });
    }
    $client->addContextProvider(new class implements ContextProvider
    {
        public function provide(): array
        {
            return ['attributes' => ['custom' => ['a' => 1]]];
        }
    });

    $warnings = [];
    set_error_handler(function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $client->report(new RuntimeException('Boom'), true);
        $client->report(new RuntimeException('Again'), true);
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBe([]);
    expect($sender->payloads)->toHaveCount(2);
    expect($sender->payloads[0]['attributes']['custom'])->toBe(['a' => 1]);
    expect($sender->payloads[0]['user'])->toBeNull();
    expect($sender->payloads[0]['entry_point']['type'])->toBe('web');
});

it('still sends when the frame detector throws', function () {
    [$client, $sender] = makeClient();
    $client->applicationFrames(function (string $path): bool {
        throw new LogicException('detector failed');
    });

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads)->toHaveCount(1);
});

it('records events in the payload', function () {
    [$client, $sender] = makeClient();
    $client->event('log', ['message' => 'hello']);

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads[0]['events'])->toHaveCount(1);
    expect($sender->payloads[0]['events'][0]['type'])->toBe('log');
});

it('sends three of four identical errors in one request and counts the fourth as suppressed', function () {
    [$client, $sender, $store] = makeClient();
    $make = fn () => new RuntimeException('Same');

    foreach (range(1, 4) as $ignored) {
        $client->report($make());
    }
    $client->flush();

    expect($sender->payloads)->toHaveCount(3);

    $probe = $make();
    $signature = RuntimeException::class.'|'.$probe->getFile().'|'.$probe->getLine();
    expect($store->get('nopanic:skipped:'.sha1($signature)))->toBe(1);
});

it('adds the suppressed count of earlier skips to the next report', function () {
    [$client, $sender, $store] = makeClient();
    $exception = new RuntimeException('Same');
    $signature = RuntimeException::class.'|'.$exception->getFile().'|'.$exception->getLine();
    $store->put('nopanic:skipped:'.sha1($signature), 2, 60);

    $client->report($exception, true);

    expect($sender->payloads[0]['suppressed_count'])->toBe(2);
});

it('adds the package to a custom notifier', function () {
    [$client, $sender] = makeClient(['notifier' => 'nopanic/wordpress 1.0.0']);

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads[0]['notifier'])->toBe('nopanic/wordpress 1.0.0 (nopanic/php '.expectedPackageVersion().')');
});

it('names the client version a bundled copy is given', function () {
    [$client, $sender] = makeClient(['notifier' => 'nopanic/wordpress 1.0.0', 'clientVersion' => '0.1.0']);

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads[0]['notifier'])->toBe('nopanic/wordpress 1.0.0 (nopanic/php 0.1.0)');
});

it('sends a fatal that a platform hands over, together with the deferred reports', function () {
    [$client, $sender] = makeClient();
    ErrorHandlers::useClient($client);

    $client->report(new RuntimeException('deferred'));
    ErrorHandlers::handleFatal(['type' => E_ERROR, 'message' => 'handed over', 'file' => __FILE__, 'line' => 1]);

    expect(array_column(array_column($sender->payloads, 'exception'), 'message'))->toBe(['handed over', 'deferred'])
        ->and($sender->payloads[0]['exception']['class'])->toBe('ErrorException');
});

it('sends the deferred reports once when the handed over error itself is not reported again', function () {
    [$client, $sender] = makeClient();
    ErrorHandlers::useClient($client);
    $currentExceptionHandler = set_exception_handler(null);
    restore_exception_handler();

    // The exception handler reports an uncaught exception and rethrows it, which PHP turns into an "Uncaught ..." fatal.
    $exception = new LogicException('went wrong');

    try {
        ErrorHandlers::handleException($exception);
    } catch (LogicException) {
    } finally {
        set_exception_handler($currentExceptionHandler);
    }

    $uncaught = ['type' => E_ERROR, 'message' => "Uncaught LogicException: went wrong in {$exception->getFile()}:{$exception->getLine()}", 'file' => $exception->getFile(), 'line' => $exception->getLine()];
    $userError = ['type' => E_USER_ERROR, 'message' => 'user error', 'file' => __FILE__, 'line' => 5];

    $sentMessages = fn (): array => array_column(array_column($sender->payloads, 'exception'), 'message');

    $client->report(new RuntimeException('deferred before the uncaught exception'));
    ErrorHandlers::handleFatal($uncaught);

    expect($sentMessages())->toBe(['went wrong', 'deferred before the uncaught exception']);

    $client->report(new RuntimeException('deferred before the user error'));
    ErrorHandlers::handleFatal($userError);

    expect($sentMessages())->toBe(['went wrong', 'deferred before the uncaught exception', 'deferred before the user error']);

    ErrorHandlers::handleFatal($uncaught);
    ErrorHandlers::handleFatal($userError);
    $client->flush();

    expect($sentMessages())->toBe(['went wrong', 'deferred before the uncaught exception', 'deferred before the user error']);
});

it('does not report a handed over error that is no fatal, is malformed or was sent already, without warnings', function () {
    [$client, $sender] = makeClient();
    ErrorHandlers::useClient($client);
    $warnings = [];
    set_error_handler(function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $fatal = ['type' => E_COMPILE_ERROR, 'message' => 'handed over twice', 'file' => __FILE__, 'line' => 2];
        ErrorHandlers::handleFatal($fatal);
        ErrorHandlers::handleFatal($fatal);
        ErrorHandlers::handleFatal(['type' => E_WARNING, 'message' => 'no fatal', 'file' => __FILE__, 'line' => 3]);
        ErrorHandlers::handleFatal(['message' => 'no type']);
        ErrorHandlers::handleFatal(['type' => E_ERROR, 'message' => ['not a string'], 'file' => null, 'line' => '4']);
        ErrorHandlers::handleFatal(null);
    } finally {
        restore_error_handler();
    }

    expect(array_column(array_column($sender->payloads, 'exception'), 'message'))->toBe(['handed over twice'])
        ->and($warnings)->toBe([]);
});

it('names itself as notifier without a custom notifier', function () {
    [$client, $sender] = makeClient();

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads[0]['notifier'])->toBe('nopanic/php '.expectedPackageVersion());
});

it('does not report a report that is being reported', function () {
    [$client, $sender] = makeClient();
    $client->beforeSend(function (array $payload) use ($client) {
        $client->report(new RuntimeException('Nested'), true);

        return $payload;
    });

    $client->report(new RuntimeException('Boom'), true);

    expect($sender->payloads)->toHaveCount(1);
});

/**
 * A context provider that counts how often a payload is built.
 */
function countingProvider(): ContextProvider
{
    return new class implements ContextProvider
    {
        public int $calls = 0;

        public function provide(): array
        {
            $this->calls++;

            return [];
        }
    };
}

it('builds a deferred payload only for the reports that fit under the per-error cap', function () {
    [$client, $sender, $store] = makeClient();
    $provider = countingProvider();
    $client->addContextProvider($provider);
    $make = fn () => new ErrorException('Undefined variable $x', 0, E_WARNING, __FILE__, 1);

    foreach (range(1, 50) as $ignored) {
        $client->report($make());
    }

    expect($provider->calls)->toBe(3);

    $client->flush();

    expect($sender->payloads)->toHaveCount(3);
    expect(array_column($sender->payloads, 'suppressed_count'))->toBe([0, 0, 0]);
    $signature = ErrorException::class.'|'.__FILE__.'|1';
    expect($store->get('nopanic:skipped:'.sha1($signature)))->toBe(47);
});

it('builds a payload to send right away only when the throttle lets it through', function () {
    [$client, $sender, $store] = makeClient([], true);
    $provider = countingProvider();
    $client->addContextProvider($provider);
    $make = fn () => new ErrorException('Undefined variable $x', 0, E_WARNING, __FILE__, 1);

    foreach (range(1, 50) as $ignored) {
        $client->report($make());
    }

    expect($provider->calls)->toBe(3);
    expect($sender->payloads)->toHaveCount(3);
    $signature = ErrorException::class.'|'.__FILE__.'|1';
    expect($store->get('nopanic:skipped:'.sha1($signature)))->toBe(47);
});

it('drops identical warnings cheaply', function () {
    [$client] = makeClient();
    $make = fn () => new ErrorException('Undefined variable $x', 0, E_WARNING, __FILE__, 1);
    $exceptions = array_map(fn () => $make(), range(1, 10000));

    $started = microtime(true);
    foreach ($exceptions as $exception) {
        $client->report($exception);
    }
    $elapsed = microtime(true) - $started;

    // Building every payload took over a second here; dropping them takes a few milliseconds.
    expect($elapsed)->toBeLessThan(0.2);
});
