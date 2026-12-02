<?php

namespace NoPanic\Client\Store;

use NoPanic\Client\Config;
use NoPanic\Client\Contracts\Store;

final class StoreFactory
{
    public static function make(Config $config, ?string $directory = null): GuardedStore
    {
        return new GuardedStore(self::choose($config, $directory));
    }

    public static function apcuPrefix(Config $config): string
    {
        return 'nopanic:'.self::projectHash($config).':';
    }

    private static function choose(Config $config, ?string $directory): Store
    {
        if (ApcuStore::isAvailable()) {
            return new ApcuStore(self::apcuPrefix($config));
        }

        $directory ??= sys_get_temp_dir().'/nopanic-'.self::projectHash($config);

        if (! self::isUsable($directory)) {
            return new MemoryStore;
        }

        return new FileStore($directory);
    }

    private static function projectHash(Config $config): string
    {
        return substr(sha1((string) $config->key), 0, 12);
    }

    private static function isUsable(string $directory): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            if (! is_dir($directory)) {
                mkdir($directory, 0700, true);
            }

            return is_dir($directory) && is_writable($directory);
        } finally {
            restore_error_handler();
        }
    }
}
