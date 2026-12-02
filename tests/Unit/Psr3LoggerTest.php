<?php

use NoPanic\Client\Client;
use NoPanic\Client\Config;
use NoPanic\Client\Integrations\Psr3Logger;
use NoPanic\Client\Store\MemoryStore;
use NoPanic\Client\Tests\Support\FakeSender;

/**
 * @return array{0: Psr3Logger, 1: callable(): list<array<string, mixed>>}
 */
function makeLogger(): array
{
    $sender = new FakeSender;
    $client = new Client(Config::fromArray(['key' => 'np_test', 'stage' => 'production']), $sender, new MemoryStore, true);

    $recordedEvents = function () use ($client, $sender): array {
        $client->report(new RuntimeException('Boom'));

        return array_map(fn (array $event) => $event['data'], $sender->payloads[0]['events']);
    };

    return [new Psr3Logger($client), $recordedEvents];
}

it('records a log line with its interpolated message', function () {
    [$logger, $events] = makeLogger();

    $logger->warning('Order {id} slow', ['id' => 42, 'password' => 'x']);

    expect($events())->toBe([['level' => 'warning', 'message' => 'Order 42 slow']]);
});

it('masks sensitive context values and leaves unsupported values untouched', function () {
    [$logger, $events] = makeLogger();

    $logger->info('{password} {list} {missing} {name} {nothing} {flag}', [
        'password' => 'hunter2',
        'list' => [1],
        'name' => new class
        {
            public function __toString(): string
            {
                return 'Danny';
            }
        },
        'nothing' => null,
        'flag' => true,
    ]);

    expect($events()[0]['message'])->toBe('[censored] {list} {missing} Danny  1');
});

it('accepts any level without throwing', function () {
    [$logger, $events] = makeLogger();

    $logger->log('verbose', 'Hello');
    $logger->log(5, new class
    {
        public function __toString(): string
        {
            return 'Stringable';
        }
    });

    expect($events())->toBe([
        ['level' => 'verbose', 'message' => 'Hello'],
        ['level' => '5', 'message' => 'Stringable'],
    ]);
});

it('does not throw on a message that is neither a string nor stringable', function () {
    [$logger, $events] = makeLogger();

    $logger->log('error', ['not', 'a string']);
    $logger->log('error', 42);

    expect($events())->toBe([
        ['level' => 'error', 'message' => ''],
        ['level' => 'error', 'message' => ''],
    ]);
});
