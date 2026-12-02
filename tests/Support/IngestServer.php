<?php

namespace NoPanic\Client\Tests\Support;

use RuntimeException;

final class IngestServer
{
    /** @var resource|null */
    private $process = null;

    private int $port;

    private string $logFile;

    private string $statusFile;

    public function __construct()
    {
        $this->logFile = tempnam(sys_get_temp_dir(), 'nopanic-log-') ?: throw new RuntimeException('No temp file.');
        $this->statusFile = tempnam(sys_get_temp_dir(), 'nopanic-status-') ?: throw new RuntimeException('No temp file.');
        unlink($this->statusFile);
        file_put_contents($this->logFile, '');
        $this->port = self::freePort();

        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__.'/ingest-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            array_merge(getenv(), [
                'NOPANIC_TEST_LOG' => $this->logFile,
                'NOPANIC_TEST_STATUS' => $this->statusFile,
            ]),
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the test server.');
        }

        $this->process = $process;
        $this->waitUntilListening();
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function url(string $path = '/api/v1/reports'): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    public function port(): int
    {
        return $this->port;
    }

    /**
     * @return list<array{method: string, uri: string, headers: array<string, string>, body: string}>
     */
    public function requests(): array
    {
        $requests = [];

        foreach (file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);

            if (is_array($decoded)) {
                $requests[] = $decoded;
            }
        }

        /** @var list<array{method: string, uri: string, headers: array<string, string>, body: string}> $requests */
        return $requests;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function respondWith(int $status, array $headers = [], int $sleepSeconds = 0): void
    {
        file_put_contents($this->statusFile, json_encode(['status' => $status, 'headers' => $headers, 'sleep' => $sleepSeconds]));
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }

        foreach ([$this->logFile, $this->statusFile] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * A port on which nothing listens.
     */
    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage)
            ?: throw new RuntimeException("No free port: {$errorMessage}");
        $name = stream_socket_get_name($socket, false) ?: '';
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * @return resource|false
     */
    private static function connect(int $port)
    {
        set_error_handler(static fn (): bool => true);

        try {
            return fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.2);
        } finally {
            restore_error_handler();
        }
    }

    private function waitUntilListening(): void
    {
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline) {
            $connection = self::connect($this->port);

            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(50000);
        }

        $this->stop();

        throw new RuntimeException('The test server did not start.');
    }
}
