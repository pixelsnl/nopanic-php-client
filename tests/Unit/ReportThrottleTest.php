<?php

use NoPanic\Client\Config;
use NoPanic\Client\Contracts\Store;
use NoPanic\Client\Store\GuardedStore;
use NoPanic\Client\Store\MemoryStore;
use NoPanic\Client\Transport\ReportThrottle;

function minuteKey(string $signature, int $now): string
{
    return 'nopanic:throttle:'.sha1($signature).':'.gmdate('YmdHi', $now);
}

beforeEach(function () {
    $this->now = 1_700_000_000;
    $this->clock = fn () => $this->now;
    $this->config = Config::fromArray([]);
    $this->store = new GuardedStore(new MemoryStore($this->clock));
    $this->throttle = fn () => new ReportThrottle($this->config, $this->store, $this->clock);
});

it('sends at most three reports per error per minute and carries the suppressed count', function () {
    $throttle = ($this->throttle)();
    $results = array_map(fn () => $throttle->attempt('RuntimeException|/app/Foo.php|1'), range(1, 5));

    expect($results)->toBe([0, 0, 0, null, null]);

    $this->now += 60;

    expect($throttle->attempt('RuntimeException|/app/Foo.php|1'))->toBe(2);
    expect($throttle->attempt('RuntimeException|/app/Foo.php|1'))->toBe(0);
});

it('throttles each signature separately', function () {
    $throttle = ($this->throttle)();

    foreach (range(1, 3) as $ignored) {
        $throttle->attempt('A|/a.php|1');
    }

    expect($throttle->attempt('A|/a.php|1'))->toBeNull();
    expect($throttle->attempt('B|/b.php|2'))->toBe(0);
});

it('shares the counter through the store between processes', function () {
    $signature = 'RuntimeException|/app/Foo.php|1';
    $this->store->put(minuteKey($signature, $this->now), 3, 120);

    expect(($this->throttle)()->attempt($signature))->toBeNull();
});

it('falls back to memory when the store fails', function () {
    $broken = new class implements Store
    {
        public function get(string $key, mixed $default = null): mixed
        {
            throw new RuntimeException('store down');
        }

        public function put(string $key, mixed $value, int $seconds): void
        {
            throw new RuntimeException('store down');
        }

        public function increment(string $key, int $amount, int $seconds): ?int
        {
            throw new RuntimeException('store down');
        }

        public function pull(string $key): mixed
        {
            throw new RuntimeException('store down');
        }
    };
    $store = new GuardedStore($broken, new MemoryStore($this->clock));
    $throttle = new ReportThrottle($this->config, $store, $this->clock);

    $results = array_map(fn () => $throttle->attempt('X|/x.php|1'), range(1, 4));

    expect($results)->toBe([0, 0, 0, null]);
    expect($store->isDisabled())->toBeTrue();

    $this->now += 60;

    expect($throttle->attempt('X|/x.php|1'))->toBe(1);
});

it('keeps the suppressed count in the store for the next request', function () {
    $signature = 'RuntimeException|/app/Foo.php|1';
    $firstRequest = ($this->throttle)();

    $results = array_map(fn () => $firstRequest->attempt($signature), range(1, 5));
    expect($results)->toBe([0, 0, 0, null, null]);

    $this->now += 60;

    expect(($this->throttle)()->attempt($signature))->toBe(2);
    expect(($this->throttle)()->attempt($signature))->toBe(0);
});

it('adds skips recorded before sending to the suppressed count', function () {
    ($this->throttle)()->recordSkipped('A|/a.php|1', 4);

    expect(($this->throttle)()->attempt('A|/a.php|1'))->toBe(4);
});

it('ignores recorded skips below one', function () {
    ($this->throttle)()->recordSkipped('A|/a.php|1', 0);

    expect(($this->throttle)()->attempt('A|/a.php|1'))->toBe(0);
});

it('does not keep counters of earlier minutes in memory', function () {
    $throttle = ($this->throttle)();

    $throttle->attempt('A|/a.php|1');
    $this->now += 60;
    $throttle->attempt('B|/b.php|1');

    $counters = (new ReflectionProperty($throttle, 'counts'))->getValue($throttle);

    expect($counters)->toHaveCount(1);
});

it('does not count skips twice when several long running workers share the store', function () {
    $this->config->reportsPerErrorPerMinute = 1;
    $firstWorker = ($this->throttle)();
    $secondWorker = ($this->throttle)();
    $signature = 'RuntimeException|/app/Foo.php|1';

    $firstWorker->attempt($signature);
    $firstWorker->attempt($signature);
    $firstWorker->attempt($signature);

    $this->now += 60;
    expect($secondWorker->attempt($signature))->toBe(2);

    $this->now += 60;
    expect($firstWorker->attempt($signature))->toBe(0);
});
