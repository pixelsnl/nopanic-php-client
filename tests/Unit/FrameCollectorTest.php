<?php

use NoPanic\Client\Config;
use NoPanic\Client\Report\FrameCollector;

function collectorFor(array $options = []): FrameCollector
{
    return new FrameCollector(Config::fromArray($options + ['applicationPath' => dirname(__DIR__, 2)]));
}

it('marks frames inside the app as application frames and vendor frames not', function () {
    $exception = (fn () => new RuntimeException('boom'))();

    $frames = collectorFor()->collect($exception);
    $applicationFrames = array_filter($frames, fn (array $frame) => $frame['application_frame']);
    $vendorFrames = array_filter($frames, fn (array $frame) => str_starts_with($frame['file'], '/vendor/'));

    expect($frames[0]['file'])->toStartWith('/tests/');
    expect($frames[0]['line'])->toBe($exception->getLine());
    expect($applicationFrames)->not->toBeEmpty();
    expect(array_unique(array_column($vendorFrames, 'application_frame')))->toBe([false]);
});

it('adds code snippets around application frame lines', function () {
    $exception = new RuntimeException('boom');

    $firstFrame = collectorFor()->collect($exception)[0];

    expect($firstFrame['application_frame'])->toBeTrue();
    expect($firstFrame['code_snippet'])->toHaveKey($exception->getLine());
    expect(count($firstFrame['code_snippet']))->toBeLessThanOrEqual(10);
});

it('caps the number of frames', function () {
    expect(collectorFor(['maxFrames' => 3])->collect(new RuntimeException('boom')))->toHaveCount(3);
});

it('keeps absolute paths for frames outside the application path', function () {
    $exception = new RuntimeException('boom');

    $firstFrame = collectorFor(['applicationPath' => dirname(__DIR__, 2).'/src'])->collect($exception)[0];

    expect($firstFrame['file'])->toBe(__FILE__);
    expect($firstFrame['application_frame'])->toBeFalse();
    expect($firstFrame['code_snippet'])->toBe([]);
});

it('returns an empty snippet for an unreadable file', function () {
    $thrown = new RuntimeException('boom');
    (new ReflectionProperty(Exception::class, 'file'))->setValue($thrown, dirname(__DIR__, 2).'/tests/missing.php');

    $firstFrame = collectorFor()->collect($thrown)[0];

    expect($firstFrame['file'])->toBe('/tests/missing.php');
    expect($firstFrame['code_snippet'])->toBe([]);
});

it('uses the class and method of the function that contains the line', function () {
    $collector = collectorFor();

    $frames = (new class($collector)
    {
        public function __construct(private FrameCollector $collector) {}

        public function fail(): array
        {
            return $this->collector->collect(new RuntimeException('boom'));
        }
    })->fail();

    expect($frames[0]['method'])->toBe('fail');
});

it('lets a detector replace the application frame rule', function () {
    $thrown = new RuntimeException('boom');
    (new ReflectionProperty(Exception::class, 'file'))->setValue($thrown, '/var/www/html/wp-content/plugins/x.php');

    $collector = collectorFor();
    expect($collector->collect($thrown)[0]['application_frame'])->toBeFalse();

    $collector->detectApplicationFramesUsing(fn (string $path) => str_contains($path, '/wp-content/'));
    $frame = $collector->collect($thrown)[0];

    expect($frame['application_frame'])->toBeTrue();
    expect($frame['file'])->toBe('/var/www/html/wp-content/plugins/x.php');
});

it('does not treat vendor files as application frames without a detector', function () {
    $thrown = new RuntimeException('boom');
    (new ReflectionProperty(Exception::class, 'file'))->setValue($thrown, dirname(__DIR__, 2).'/vendor/acme/lib.php');

    expect(collectorFor()->collect($thrown)[0]['application_frame'])->toBeFalse();
});
