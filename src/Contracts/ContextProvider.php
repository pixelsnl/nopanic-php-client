<?php

namespace NoPanic\Client\Contracts;

interface ContextProvider
{
    /**
     * @return array{attributes?: array<string, array<string, mixed>>, entry_point?: array{type: string, identifier: string, handler: ?string, url: ?string}, user?: array<string, mixed>}
     */
    public function provide(): array;
}
