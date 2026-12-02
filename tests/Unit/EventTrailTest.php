<?php

use NoPanic\Client\Config;
use NoPanic\Client\Context\EventTrail;

it('keeps only the newest events up to max events', function () {
    $trail = new EventTrail(Config::fromArray(['maxEvents' => 2]));

    $trail->record('log', ['n' => 1]);
    $trail->record('log', ['n' => 2]);
    $trail->record('log', ['n' => 3]);

    expect(array_column(array_column($trail->all(), 'data'), 'n'))->toBe([2, 3]);
});

it('records the type, a millisecond timestamp and capped strings', function () {
    $trail = new EventTrail(Config::fromArray());

    $trail->record('query', ['sql' => str_repeat('a', 3000)]);

    $event = $trail->all()[0];

    expect($event['type'])->toBe('query')
        ->and($event['at'])->toBeGreaterThan(1_000_000_000_000)
        ->and(mb_strlen($event['data']['sql']))->toBe(2000);
});

it('flushes all events', function () {
    $trail = new EventTrail(Config::fromArray());
    $trail->record('log', []);
    $trail->flush();

    expect($trail->all())->toBe([]);
});
