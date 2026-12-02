<?php

use NoPanic\Client\Config;
use NoPanic\Client\Contracts\Sender;
use NoPanic\Client\Store\MemoryStore;
use NoPanic\Client\Tests\Support\IngestServer;
use NoPanic\Client\Transport\CurlSender;
use NoPanic\Client\Transport\Response;
use NoPanic\Client\Transport\StreamSender;
use NoPanic\Client\Transport\Transport;

function transportConfig(string $endpoint, int|float $timeout = 2): Config
{
    $config = Config::fromArray(['key' => 'np_test', 'endpoint' => $endpoint]);
    $config->timeoutSeconds = $timeout;

    return $config;
}

/** @return array<string, array{0: Sender}> */
function senders(): array
{
    return ['curl' => [new CurlSender], 'stream' => [new StreamSender]];
}

dataset('senders', fn () => senders());

it('delivers a report with the key header', function (Sender $sender) {
    $server = new IngestServer;
    $transport = new Transport(transportConfig($server->url()), $sender, new MemoryStore);

    expect($transport->sendReport(['exception' => ['class' => 'RuntimeException']]))->toBe(202);

    $requests = $server->requests();
    expect($requests)->toHaveCount(1);
    expect($requests[0]['method'])->toBe('POST');
    expect($requests[0]['headers']['x-nopanic-key'])->toBe('np_test');
    expect($requests[0]['headers']['content-type'])->toBe('application/json');
    expect(json_decode($requests[0]['body'], true)['exception']['class'])->toBe('RuntimeException');
})->with('senders');

it('returns status and lowercase headers from the response', function (Sender $sender) {
    $server = new IngestServer;
    $server->respondWith(429, ['Retry-After' => '30']);

    $response = $sender->send($server->url(), ['X-NoPanic-Key' => 'k'], '{}', 2.0);

    expect($response)->toBeInstanceOf(Response::class);
    expect($response->status)->toBe(429);
    expect($response->headers['retry-after'])->toBe('30');
})->with('senders');

it('pauses after a 429, also for a new transport on the same store', function (Sender $sender) {
    $server = new IngestServer;
    $server->respondWith(429, ['Retry-After' => '30']);
    $store = new MemoryStore;
    $config = transportConfig($server->url());

    expect((new Transport($config, $sender, $store))->sendReport(['a' => 1]))->toBe(429);
    expect((new Transport($config, $sender, $store))->sendReport(['a' => 1]))->toBeNull();
    expect($server->requests())->toHaveCount(1);
})->with('senders');

it('sends again once the pause has passed', function () {
    $server = new IngestServer;
    $server->respondWith(429, ['Retry-After' => '30']);
    $now = 1000;
    $clock = function () use (&$now) {
        return $now;
    };
    $transport = new Transport(transportConfig($server->url()), new CurlSender, new MemoryStore($clock), $clock);

    $transport->sendReport(['a' => 1]);
    $transport->sendReport(['a' => 1]);
    expect($server->requests())->toHaveCount(1);

    $now = 1031;
    $transport->sendReport(['a' => 1]);
    expect($server->requests())->toHaveCount(2);
});

it('drops the events when the payload is too large', function (Sender $sender) {
    $server = new IngestServer;
    $transport = new Transport(transportConfig($server->url(), 10), $sender, new MemoryStore);

    $transport->sendReport([
        'exception' => ['class' => 'RuntimeException'],
        'events' => [['type' => 'log', 'data' => ['message' => str_repeat('a', 1000000)]]],
        'attributes' => ['request' => ['body' => ['small' => 'value']]],
    ]);

    $body = json_decode($server->requests()[0]['body'], true);
    expect($body['events'])->toBe([]);
    expect($body['attributes']['request']['body'])->toBe(['small' => 'value']);
})->with('senders');

it('drops the request body when the payload is still too large', function () {
    $server = new IngestServer;
    $transport = new Transport(transportConfig($server->url(), 10), new CurlSender, new MemoryStore);

    $transport->sendReport([
        'exception' => ['class' => 'RuntimeException'],
        'events' => [],
        'attributes' => ['request' => ['method' => 'POST', 'body' => ['big' => str_repeat('a', 950000)]]],
    ]);

    $body = json_decode($server->requests()[0]['body'], true);
    expect($body['attributes']['request'])->toBe(['method' => 'POST']);
});

it('does not send a payload that stays too large', function () {
    $server = new IngestServer;
    $transport = new Transport(transportConfig($server->url()), new CurlSender, new MemoryStore);

    expect($transport->sendReport([
        'exception' => ['class' => 'RuntimeException', 'message' => str_repeat('a', 950000)],
        'events' => [],
    ]))->toBeNull();
    expect($server->requests())->toBe([]);
});

it('substitutes invalid utf8 instead of failing', function (Sender $sender) {
    $server = new IngestServer;
    $transport = new Transport(transportConfig($server->url()), $sender, new MemoryStore);

    $transport->sendReport(['exception' => ['class' => 'RuntimeException', 'message' => "bad \xB1\x31 byte"]]);

    $body = json_decode($server->requests()[0]['body'], true);
    expect($body['exception']['message'])->toBe("bad \u{FFFD}1 byte");
})->with('senders');

it('returns null quickly and without warnings when nothing listens', function (Sender $sender) {
    $transport = new Transport(
        transportConfig('http://127.0.0.1:'.IngestServer::freePort().'/api/v1/reports'),
        $sender,
        new MemoryStore,
    );
    $warnings = [];
    set_error_handler(function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    $started = microtime(true);
    $status = $transport->sendReport(['a' => 1]);
    restore_error_handler();

    expect($status)->toBeNull();
    expect(microtime(true) - $started)->toBeLessThan(2.0);
    expect($warnings)->toBe([]);
})->with('senders');

it('returns null within the timeout plus the connect timeout when the endpoint is slow', function (Sender $sender) {
    $server = new IngestServer;
    $server->respondWith(202, [], 3);
    $transport = new Transport(transportConfig($server->url(), 1), $sender, new MemoryStore);

    $started = microtime(true);
    $status = $transport->sendReport(['a' => 1]);

    expect($status)->toBeNull();
    expect(microtime(true) - $started)->toBeLessThan(2.5);
})->with('senders');

it('waits for an unreachable endpoint only once per process', function (Sender $sender) {
    $server = new IngestServer;
    $server->respondWith(202, [], 3);
    $transport = new Transport(transportConfig($server->url(), 1), $sender, new MemoryStore);

    $started = microtime(true);
    $statuses = [$transport->sendReport(['a' => 1]), $transport->sendReport(['a' => 2]), $transport->sendReport(['a' => 3])];

    expect($statuses)->toBe([null, null, null]);
    expect(microtime(true) - $started)->toBeLessThan(2.5);
})->with('senders');

it('skips further reports after a network failure, also for a new transport on the same store, but keeps posting for the cli', function () {
    $sender = new class implements Sender
    {
        /** @var list<string> */
        public array $urls = [];

        public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response
        {
            $this->urls[] = $url;

            return null;
        }
    };
    $store = new MemoryStore;
    $transport = new Transport(transportConfig('http://127.0.0.1:1/api/v1/reports'), $sender, $store);

    $transport->sendReport(['a' => 1]);
    $transport->sendReport(['a' => 2]);
    $transport->post('deploys', ['a' => 3], 1.0);

    expect($sender->urls)->toBe(['http://127.0.0.1:1/api/v1/reports', 'http://127.0.0.1:1/api/v1/deploys']);

    // The next request skips sending during the outage as well.
    (new Transport(transportConfig('http://127.0.0.1:1/api/v1/reports'), $sender, $store))->sendReport(['a' => 4]);

    expect($sender->urls)->toHaveCount(2);
});

it('tries again a minute after a network failure', function () {
    $sender = new class implements Sender
    {
        public int $calls = 0;

        public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response
        {
            $this->calls++;

            return null;
        }
    };
    $store = new MemoryStore;
    $now = 1_000_000;
    $clock = function () use (&$now): int {
        return $now;
    };
    $config = transportConfig('http://127.0.0.1:1/api/v1/reports');

    (new Transport($config, $sender, $store, $clock))->sendReport(['a' => 1]);
    $now += 59;
    (new Transport($config, $sender, $store, $clock))->sendReport(['a' => 2]);
    expect($sender->calls)->toBe(1);

    $now += 1;
    (new Transport($config, $sender, $store, $clock))->sendReport(['a' => 3]);
    expect($sender->calls)->toBe(2);
});

it('never throws when the sender throws', function () {
    $sender = new class implements Sender
    {
        public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response
        {
            throw new RuntimeException('boom');
        }
    };
    $transport = new Transport(transportConfig('http://127.0.0.1:1/'), $sender, new MemoryStore);

    expect($transport->sendReport(['a' => 1]))->toBeNull();
    expect($transport->post('deploys', ['a' => 1], 1.0))->toBeNull();
});

it('clamps the timeout to at least a tenth of a second', function () {
    $received = [];
    $sender = new class($received) implements Sender
    {
        /** @param array<int, float> $received */
        public function __construct(public array &$received) {}

        public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response
        {
            $this->received[] = $timeoutSeconds;

            return new Response(202);
        }
    };
    $transport = new Transport(transportConfig('http://127.0.0.1:1/', 0), $sender, new MemoryStore);

    $transport->sendReport(['a' => 1]);

    expect($received)->toBe([0.1]);
});

it('posts to an api path of the endpoint host', function () {
    $server = new IngestServer;
    $transport = new Transport(transportConfig($server->url()), new CurlSender, new MemoryStore);

    $response = $transport->post('deploys', ['version' => '1'], 2.0);

    expect($response?->status)->toBe(202);
    expect($server->requests()[0]['uri'])->toBe('/api/v1/deploys');
});
