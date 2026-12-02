<?php

namespace NoPanic\Client;

use NoPanic\Client\Handlers\ErrorHandlers;
use Throwable;

final class NoPanic
{
    private static ?Client $client = null;

    /**
     * @param  array<string, mixed>  $options
     */
    public static function init(array $options = []): Client
    {
        $client = new Client(Config::fromArray($options));
        self::$client = $client;

        try {
            ErrorHandlers::useClient($client);

            if ($client->config()->isActive()) {
                ErrorHandlers::register($client);
            }
        } catch (Throwable) {
        }

        return $client;
    }

    public static function client(): ?Client
    {
        return self::$client;
    }

    public static function report(Throwable $exception, bool $sendNow = false): void
    {
        self::$client?->report($exception, $sendNow);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function context(string $group, array $values): void
    {
        self::$client?->context($group, $values);
    }

    /**
     * @param  array<string, mixed>  $user
     */
    public static function user(array $user): void
    {
        self::$client?->user($user);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function event(string $type, array $data): void
    {
        self::$client?->event($type, $data);
    }

    public static function entryPoint(string $type, string $identifier, ?string $handler = null): void
    {
        self::$client?->entryPoint($type, $identifier, $handler);
    }
}
