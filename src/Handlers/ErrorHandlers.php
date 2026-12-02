<?php

namespace NoPanic\Client\Handlers;

use ErrorException;
use NoPanic\Client\Client;
use Throwable;

/**
 * Registers the exception handler, error handler and shutdown function once per
 * process. Every handler hands control back to whatever was registered before
 * it, so the app behaves exactly as it did without NoPanic.
 */
final class ErrorHandlers
{
    private const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;

    private const MAX_REMEMBERED_EXCEPTIONS = 20;

    private const OUT_OF_MEMORY_HEADROOM = 5 * 1024 * 1024;

    private static bool $registered = false;

    private static ?Client $client = null;

    /** @var list<array{class: string, message: string, file: string, line: int}> */
    private static array $reported = [];

    private static bool $isHandling = false;

    private static ?string $memoryReserve = null;

    /** @var (callable(int, string, string, int): mixed)|null */
    private static $previousErrorHandler = null;

    /** @var (callable(Throwable): void)|null */
    private static $previousExceptionHandler = null;

    /**
     * Makes the handlers report through this client, whether or not they are registered yet.
     */
    public static function useClient(Client $client): void
    {
        self::$client = $client;
    }

    public static function register(Client $client): void
    {
        self::useClient($client);

        if (self::$registered) {
            return;
        }

        self::$registered = true;
        self::$memoryReserve = str_repeat(' ', 32 * 1024);

        /** @var (callable(int, string, string, int): mixed)|null $previousError */
        $previousError = set_error_handler([self::class, 'handleError']);
        self::$previousErrorHandler = $previousError;

        /** @var (callable(Throwable): void)|null $previousException */
        $previousException = set_exception_handler([self::class, 'handleException']);
        self::$previousExceptionHandler = $previousException;

        register_shutdown_function([self::class, 'handleShutdown']);
    }

    /**
     * The previous handler runs first. When it converts the error to an exception,
     * that exception is left to the app: the exception handler reports it if it
     * ends uncaught, and nothing is reported when the app catches it.
     */
    public static function handleError(int $level, string $message, string $file = '', int $line = 0): mixed
    {
        $previous = self::$previousErrorHandler;
        $result = $previous === null ? false : $previous($level, $message, $file, $line);

        try {
            if (self::shouldReportError($level, $file)) {
                self::report(new ErrorException($message, 0, $level, $file, $line), false);
            }
        } catch (Throwable) {
        }

        return $result;
    }

    public static function handleException(Throwable $exception): void
    {
        try {
            self::remember($exception);
            self::report($exception, true);
        } catch (Throwable) {
        }

        $previous = self::$previousExceptionHandler;

        if ($previous !== null) {
            $previous($exception);

            return;
        }

        // Inside a running handler, restore_exception_handler() reinstates this very
        // handler, which would loop. Clearing it gives PHP's default behaviour.
        set_exception_handler(null);

        throw $exception;
    }

    public static function handleShutdown(): void
    {
        if (self::$memoryReserve !== null) {
            self::$memoryReserve = null;
        }

        try {
            $error = error_get_last();

            if ($error !== null && ($error['type'] & self::FATAL_TYPES) !== 0 && ! self::wasAlreadyReported($error)) {
                if (str_starts_with($error['message'], 'Allowed memory size of')) {
                    self::raiseMemoryLimit();
                }

                self::report(new ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']), true);
            }

            self::$client?->flush();
        } catch (Throwable) {
        }
    }

    /**
     * Building a report after an out-of-memory fatal needs more than the released
     * reserve, so give the rest of the shutdown a little room.
     */
    private static function raiseMemoryLimit(): void
    {
        $limit = self::bytes((string) ini_get('memory_limit'));

        if ($limit === null || $limit <= 0) {
            return;
        }

        set_error_handler(static fn (): bool => true);

        try {
            ini_set('memory_limit', (string) ($limit + self::OUT_OF_MEMORY_HEADROOM));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Converts a memory_limit value such as "128M" to bytes. Returns null for an
     * unlimited (-1) or unreadable value.
     */
    private static function bytes(string $value): ?int
    {
        if (preg_match('/^\s*(\d+)\s*([kmg]?)\s*$/i', $value, $matches) !== 1) {
            return null;
        }

        $multipliers = ['' => 1, 'k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3];

        return (int) $matches[1] * $multipliers[strtolower($matches[2])];
    }

    private static function shouldReportError(int $level, string $file): bool
    {
        if (self::$client === null || ($level & error_reporting()) === 0) {
            return false;
        }

        if (($level & self::$client->config()->errorLevels) === 0) {
            return false;
        }

        return $file === '' || ! str_starts_with($file, dirname(__DIR__).DIRECTORY_SEPARATOR);
    }

    private static function report(Throwable $exception, bool $sendNow): void
    {
        if (self::$isHandling || self::$client === null) {
            return;
        }

        self::$isHandling = true;

        try {
            self::$client->report($exception, $sendNow);
        } finally {
            self::$isHandling = false;
        }
    }

    private static function remember(Throwable $exception): void
    {
        self::$reported[] = [
            'class' => $exception::class,
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ];

        self::$reported = array_slice(self::$reported, -self::MAX_REMEMBERED_EXCEPTIONS);
    }

    /**
     * PHP turns an exception that is rethrown out of the exception handler into
     * an "Uncaught ..." fatal. That one has been reported already.
     *
     * @param  array{type: int, message: string, file: string, line: int}  $error
     */
    private static function wasAlreadyReported(array $error): bool
    {
        if (! str_starts_with($error['message'], 'Uncaught ')) {
            return false;
        }

        foreach (self::$reported as $exception) {
            if (str_starts_with($error['message'], "Uncaught {$exception['class']}: {$exception['message']}")) {
                return true;
            }

            if ($error['file'] === $exception['file'] && $error['line'] === $exception['line']) {
                return true;
            }
        }

        return false;
    }
}
