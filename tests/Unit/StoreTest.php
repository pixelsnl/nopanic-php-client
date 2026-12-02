<?php

use NoPanic\Client\Config;
use NoPanic\Client\Contracts\Store;
use NoPanic\Client\Store\ApcuStore;
use NoPanic\Client\Store\FileStore;
use NoPanic\Client\Store\GuardedStore;
use NoPanic\Client\Store\MemoryStore;
use NoPanic\Client\Store\StoreFactory;

function removeDirectory(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }

    chmod($directory, 0700);

    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        is_dir("$directory/$entry") ? removeDirectory("$directory/$entry") : unlink("$directory/$entry");
    }

    rmdir($directory);
}

function makeStore(string $type, callable $clock): Store
{
    if ($type === 'memory') {
        return new MemoryStore($clock);
    }

    $directory = sys_get_temp_dir().'/nopanic-test-'.bin2hex(random_bytes(4));
    mkdir($directory);
    register_shutdown_function('removeDirectory', $directory);

    return new FileStore($directory, $clock);
}

dataset('stores', ['memory', 'file']);

function clockAt(int &$now): Closure
{
    return function () use (&$now): int {
        return $now;
    };
}

it('stores and returns a value', function (string $type) {
    $now = 1000;
    $store = makeStore($type, clockAt($now));

    expect($store->get('a', 'fallback'))->toBe('fallback');

    $store->put('a', ['x' => 1], 60);

    expect($store->get('a'))->toBe(['x' => 1]);
})->with('stores');

it('forgets a value after its ttl', function (string $type) {
    $now = 1000;
    $store = makeStore($type, clockAt($now));

    $store->put('a', 'value', 10);
    $now = 1009;
    expect($store->get('a'))->toBe('value');

    $now = 1010;
    expect($store->get('a'))->toBeNull();
})->with('stores');

it('increments from empty and keeps the first ttl', function (string $type) {
    $now = 1000;
    $store = makeStore($type, clockAt($now));

    expect($store->increment('n', 1, 60))->toBe(1);

    $now = 1030;
    expect($store->increment('n', 2, 60))->toBe(3);

    $now = 1061;
    expect($store->increment('n', 1, 60))->toBe(1);
})->with('stores');

it('removes a value when pulled', function (string $type) {
    $now = 1000;
    $store = makeStore($type, clockAt($now));

    $store->put('a', 'value', 60);

    expect($store->pull('a'))->toBe('value')
        ->and($store->get('a'))->toBeNull()
        ->and($store->pull('a'))->toBeNull();
})->with('stores');

it('treats a corrupt file as missing', function () {
    $directory = sys_get_temp_dir().'/nopanic-test-'.bin2hex(random_bytes(4));
    mkdir($directory);
    register_shutdown_function('removeDirectory', $directory);

    $store = new FileStore($directory);
    file_put_contents($directory.'/'.sha1('a').'.json', '{"broken');

    expect($store->get('a', 'fallback'))->toBe('fallback')
        ->and($store->increment('a', 1, 60))->toBe(1);
});

it('falls back to memory for good after the first failure', function () {
    $inner = new class implements Store
    {
        public int $calls = 0;

        public function get(string $key, mixed $default = null): mixed
        {
            $this->calls++;

            throw new RuntimeException('boom');
        }

        public function put(string $key, mixed $value, int $seconds): void
        {
            $this->calls++;
        }

        public function increment(string $key, int $amount, int $seconds): ?int
        {
            $this->calls++;

            return 99;
        }

        public function pull(string $key): mixed
        {
            $this->calls++;

            return 'inner';
        }
    };
    $store = new GuardedStore($inner);

    expect($store->isDisabled())->toBeFalse()
        ->and($store->get('a', 'fallback'))->toBe('fallback')
        ->and($store->isDisabled())->toBeTrue();

    expect($store->increment('n', 1, 60))->toBe(1)
        ->and($store->increment('n', 1, 60))->toBe(2);

    $store->put('a', 'value', 60);

    expect($store->get('a'))->toBe('value')
        ->and($store->pull('a'))->toBe('value')
        ->and($inner->calls)->toBe(1);
});

it('disables itself on a php warning', function () {
    $inner = new class implements Store
    {
        public function get(string $key, mixed $default = null): mixed
        {
            trigger_error('disk trouble', E_USER_WARNING);

            return 'inner';
        }

        public function put(string $key, mixed $value, int $seconds): void {}

        public function increment(string $key, int $amount, int $seconds): ?int
        {
            return null;
        }

        public function pull(string $key): mixed
        {
            return null;
        }
    };
    $store = new GuardedStore($inner);

    expect($store->get('a', 'fallback'))->toBe('fallback')
        ->and($store->isDisabled())->toBeTrue();
});

it('chooses a file store in the given directory', function () {
    $directory = sys_get_temp_dir().'/nopanic-test-'.bin2hex(random_bytes(4));
    register_shutdown_function('removeDirectory', $directory);

    $store = StoreFactory::make(Config::fromArray(), $directory);
    $store->put('a', 'value', 60);

    expect($store)->toBeInstanceOf(GuardedStore::class)
        ->and($store->get('a'))->toBe('value')
        ->and(is_dir($directory))->toBeTrue()
        ->and(glob($directory.'/*.json'))->toHaveCount(1);
});

it('falls back to a memory store when the directory is not writable', function () {
    $parent = sys_get_temp_dir().'/nopanic-test-'.bin2hex(random_bytes(4));
    mkdir($parent);
    chmod($parent, 0500);
    register_shutdown_function('removeDirectory', $parent);

    if (is_writable($parent)) {
        $this->markTestSkipped('Running with privileges that ignore directory permissions.');
    }

    $warnings = [];
    set_error_handler(function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $store = StoreFactory::make(Config::fromArray(), $parent.'/nested');
        $store->put('a', 'value', 60);
        $value = $store->get('a');
        $count = $store->increment('n', 1, 60);
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBe([])
        ->and($value)->toBe('value')
        ->and($count)->toBe(1)
        ->and($store->isDisabled())->toBeFalse();
});

it('only uses apcu when the extension is enabled', function () {
    expect(ApcuStore::isAvailable())->toBe(function_exists('apcu_enabled') && apcu_enabled());
});

it('scopes apcu keys to the project, because apcu is shared by every site on the server', function () {
    $prefix = StoreFactory::apcuPrefix(Config::fromArray(['key' => 'project-a']));

    expect($prefix)->toBe('nopanic:'.substr(sha1('project-a'), 0, 12).':')
        ->and(StoreFactory::apcuPrefix(Config::fromArray(['key' => 'project-b'])))->not->toBe($prefix)
        ->and((new ApcuStore($prefix))->prefixedKey('nopanic:paused-until'))->toBe($prefix.'nopanic:paused-until');
});
