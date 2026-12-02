<?php

namespace NoPanic\Client\Context;

use NoPanic\Client\Config;

class EventTrail
{
    /** @var list<array{type: string, at: int, data: array<string, mixed>}> */
    protected array $events = [];

    public function __construct(protected Config $config) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function record(string $type, array $data): void
    {
        $this->events[] = [
            'type' => $type,
            'at' => (int) (microtime(true) * 1000),
            'data' => $this->capStrings($data),
        ];

        $maxEvents = max(0, $this->config->maxEvents);

        if (count($this->events) > $maxEvents) {
            $this->events = array_slice($this->events, count($this->events) - $maxEvents);
        }
    }

    /**
     * @return list<array{type: string, at: int, data: array<string, mixed>}>
     */
    public function all(): array
    {
        return $this->events;
    }

    public function flush(): void
    {
        $this->events = [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function capStrings(array $data): array
    {
        $maxLength = 2000;

        return array_map(function ($value) use ($maxLength) {
            return is_string($value) ? self::capString($value, $maxLength, function_exists('mb_substr')) : $value;
        }, $data);
    }

    /**
     * Caps a string to a number of characters without needing ext-mbstring.
     */
    public static function capString(string $value, int $maxLength, bool $useMbstring = true): string
    {
        if ($useMbstring) {
            return mb_substr($value, 0, $maxLength);
        }

        if (preg_match('/^.{0,'.max(0, $maxLength).'}/us', $value, $matches) === 1) {
            return $matches[0];
        }

        return substr($value, 0, $maxLength);
    }
}
