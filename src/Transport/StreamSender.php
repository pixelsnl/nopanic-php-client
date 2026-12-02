<?php

namespace NoPanic\Client\Transport;

use NoPanic\Client\Contracts\Sender;
use Throwable;

/**
 * Sends over a plain stream socket, for hosts without ext-curl. The connect is bounded by one
 * second and the request plus response by the timeout, so the total stays within timeout + 1s.
 * It speaks HTTP/1.0 so the response is never chunked.
 */
final class StreamSender implements Sender
{
    public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'])) {
            return null;
        }

        $secure = ($parts['scheme'] ?? 'http') === 'https';
        $host = $parts['host'];
        $port = $parts['port'] ?? ($secure ? 443 : 80);
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        set_error_handler(static fn (): bool => true);

        try {
            $socket = stream_socket_client(
                ($secure ? 'ssl://' : 'tcp://').$host.':'.$port,
                $errorCode,
                $errorMessage,
                1.0,
                STREAM_CLIENT_CONNECT,
                stream_context_create($secure ? ['ssl' => ['peer_name' => $host]] : []),
            );

            if ($socket === false) {
                return null;
            }

            try {
                return $this->exchange($socket, $host.(isset($parts['port']) ? ':'.$port : ''), $path, $headers, $body, $timeoutSeconds);
            } finally {
                fclose($socket);
            }
        } catch (Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param  resource  $socket
     * @param  array<string, string>  $headers
     */
    private function exchange($socket, string $host, string $path, array $headers, string $body, float $timeoutSeconds): ?Response
    {
        $deadline = microtime(true) + $timeoutSeconds;

        $request = "POST {$path} HTTP/1.0\r\nHost: {$host}\r\n";

        foreach ($headers as $name => $value) {
            $request .= "{$name}: {$value}\r\n";
        }

        $request .= 'Content-Length: '.strlen($body)."\r\nConnection: close\r\n\r\n".$body;

        stream_set_blocking($socket, false);

        $offset = 0;
        $length = strlen($request);

        while ($offset < $length) {
            if (! $this->waitFor($socket, $deadline, true)) {
                return null;
            }

            $written = fwrite($socket, substr($request, $offset, 65536));

            if ($written === false) {
                return null;
            }

            $offset += $written;
        }

        $raw = '';

        while (! feof($socket)) {
            if (! $this->waitFor($socket, $deadline, false)) {
                return null;
            }

            $chunk = fread($socket, 65536);

            if ($chunk === false) {
                return null;
            }

            $raw .= $chunk;
        }

        return $this->parse($raw);
    }

    /**
     * @param  resource  $socket
     */
    private function waitFor($socket, float $deadline, bool $forWrite): bool
    {
        $remaining = $deadline - microtime(true);

        if ($remaining <= 0) {
            return false;
        }

        $read = $forWrite ? null : [$socket];
        $write = $forWrite ? [$socket] : null;
        $except = null;
        $seconds = (int) $remaining;
        $micro = (int) (($remaining - $seconds) * 1000000);

        $ready = stream_select($read, $write, $except, $seconds, $micro);

        return $ready !== false && $ready > 0;
    }

    private function parse(string $raw): ?Response
    {
        $split = strpos($raw, "\r\n\r\n");

        if ($split === false) {
            return null;
        }

        $lines = explode("\r\n", substr($raw, 0, $split));

        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) array_shift($lines), $matches) !== 1) {
            return null;
        }

        $headers = [];

        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);

            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return new Response((int) $matches[1], $headers, substr($raw, $split + 4));
    }
}
