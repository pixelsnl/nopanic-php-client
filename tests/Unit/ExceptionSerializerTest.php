<?php

use NoPanic\Client\Config;
use NoPanic\Client\Report\ExceptionSerializer;
use NoPanic\Client\Report\FrameCollector;

function serializerFor(): ExceptionSerializer
{
    return new ExceptionSerializer(new FrameCollector(Config::fromArray(['applicationPath' => dirname(__DIR__, 2)])));
}

it('serializes the exception with its frames', function () {
    $result = serializerFor()->serialize(new LogicException('nope', 7));

    expect($result['exception'])->toMatchArray([
        'class' => LogicException::class,
        'message' => 'nope',
        'code' => 7,
        'level' => 'error',
        'previous' => [],
    ]);
    expect($result['frames'][0]['file'])->toStartWith('/tests/');
});

it('lists previous exceptions from the outside in', function () {
    $inner = new InvalidArgumentException('inner');
    $middle = new LogicException('middle', 0, $inner);
    $outer = new RuntimeException('outer', 0, $middle);

    $previous = serializerFor()->serialize($outer)['exception']['previous'];

    expect(array_column($previous, 'message'))->toBe(['middle', 'inner']);
    expect($previous[0]['class'])->toBe(LogicException::class);
    expect($previous[0]['frames'])->not->toBeEmpty();
});

it('limits the chain to 10 previous exceptions, starting with the direct previous', function () {
    $exception = new Exception('e0');
    for ($i = 1; $i < 12; $i++) {
        $exception = new Exception("e{$i}", 0, $exception);
    }

    $previous = serializerFor()->serialize($exception)['exception']['previous'];

    expect($previous)->toHaveCount(10);
    expect($previous[0]['message'])->toBe('e10');
    expect($previous[9]['message'])->toBe('e1');
});
