<?php

namespace NoPanic\Client\Report;

use Throwable;

class ExceptionSerializer
{
    private const MAX_PREVIOUS = 10;

    public function __construct(private FrameCollector $frames) {}

    /**
     * @return array{exception: array{class: class-string<Throwable>, message: string, code: int|string, level: string, previous: list<array{class: class-string<Throwable>, message: string, frames: list<array<string, mixed>>}>}, frames: list<array<string, mixed>>}
     */
    public function serialize(Throwable $exception): array
    {
        $previous = [];
        $current = $exception->getPrevious();

        while ($current !== null && count($previous) < self::MAX_PREVIOUS) {
            $previous[] = [
                'class' => $current::class,
                'message' => $current->getMessage(),
                'frames' => $this->frames->collect($current),
            ];
            $current = $current->getPrevious();
        }

        return [
            'exception' => [
                'class' => $exception::class,
                'message' => $exception->getMessage(),
                'code' => $exception->getCode(),
                'level' => 'error',
                'previous' => $previous,
            ],
            'frames' => $this->frames->collect($exception),
        ];
    }
}
