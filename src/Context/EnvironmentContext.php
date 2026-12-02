<?php

namespace NoPanic\Client\Context;

use NoPanic\Client\Contracts\ContextProvider;

class EnvironmentContext implements ContextProvider
{
    public function provide(): array
    {
        return [
            'attributes' => [
                'environment' => [
                    'php_version' => PHP_VERSION,
                    'sapi' => PHP_SAPI,
                    'os' => PHP_OS_FAMILY,
                    'memory_limit' => ini_get('memory_limit'),
                ],
            ],
        ];
    }
}
