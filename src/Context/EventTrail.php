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
            return is_string($value) ? mb_substr($value, 0, $maxLength) : $value;
        }, $data);
    }
}
