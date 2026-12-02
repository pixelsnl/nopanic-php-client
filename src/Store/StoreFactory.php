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

    private static function choose(Config $config, ?string $directory): Store
    {
        if (ApcuStore::isAvailable()) {
            return new ApcuStore;
        }

        $directory ??= sys_get_temp_dir().'/nopanic-'.substr(sha1((string) $config->key), 0, 12);

        if (! self::isUsable($directory)) {
            return new MemoryStore;
        }

        return new FileStore($directory);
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
