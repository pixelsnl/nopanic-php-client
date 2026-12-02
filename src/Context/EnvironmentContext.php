<?php

namespace NoPanic\Client\Context;

use NoPanic\Client\Contracts\ContextProvider;

class EnvironmentContext implements ContextProvider
{
    public function provide(): array
    {
        $environment = [
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'os' => PHP_OS_FAMILY,
        ];

        // ini_get can be listed in disable_functions.
        if (function_exists('ini_get')) {
            $environment['memory_limit'] = ini_get('memory_limit');
        }

        return ['attributes' => ['environment' => $environment]];
    }
}
