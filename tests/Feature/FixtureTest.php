<?php

use NoPanic\Client\Client;
use NoPanic\Client\Config;
use NoPanic\Client\Store\MemoryStore;
use NoPanic\Client\Tests\Support\FakeSender;
use NoPanic\Client\Tests\Support\PayloadContract;
use NoPanic\Client\Tests\Support\PayloadNormaliser;

function failOrders(string $order): never
{
    throw new RuntimeException("Order {$order} could not be charged");
}

it('builds a payload that matches the v1 fixture', function () {
    $original = $_SERVER;
    $_SERVER = [
        'REQUEST_METHOD' => 'GET',
        'HTTP_HOST' => 'localhost',
        'REQUEST_URI' => '/orders/42',
        'HTTP_USER_AGENT' => 'Fixture',
        'REMOTE_ADDR' => '127.0.0.1',
    ];

    try {
        $sender = new FakeSender;
        $config = Config::fromArray(['key' => 'np_test', 'stage' => 'production', 'applicationPath' => dirname(__DIR__, 2)]);
        $client = new Client($config, $sender, new MemoryStore, false);
        $client->entryPoint('web', 'GET orders/{order}');
        $client->user(['id' => 42]);
        $client->event('log', ['level' => 'warning', 'message' => 'Order lookup was slow']);

        try {
            failOrders('42');
        } catch (Throwable $exception) {
            $client->report($exception);
        }

        $client->flush();
    } finally {
        $_SERVER = $original;
    }

    expect($sender->payloads)->toHaveCount(1);
    PayloadContract::assertValid($sender->payloads[0]);

    $actual = PayloadNormaliser::normalise($sender->payloads[0]);
    $path = __DIR__.'/../Fixtures/report-v1.json';

    if (! file_exists($path)) {
        file_put_contents($path, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        $this->fail('The fixture tests/Fixtures/report-v1.json was created. Run the test again.');
    }

    expect($actual)->toEqual(json_decode((string) file_get_contents($path), true));
});
