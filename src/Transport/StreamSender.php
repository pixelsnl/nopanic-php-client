<?php

namespace NoPanic\Client\Transport;

use NoPanic\Client\Contracts\Sender;
use Throwable;

final class StreamSender implements Sender
{
    public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $lines[] = 'Content-Length: '.strlen($body);
        $lines[] = 'Connection: close';

        set_error_handler(static fn (): bool => true);

        try {
            $context = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
            ]]);

            $result = file_get_contents($url, false, $context);
            $rawHeaders = function_exists('http_get_last_response_headers')
                ? http_get_last_response_headers()
                : ($http_response_header ?? null); // @phpstan-ignore nullCoalesce.variable

            if ($result === false || ! is_array($rawHeaders)) {
                return null;
            }

            return $this->parse($rawHeaders, $result);
        } catch (Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param  array<array-key, mixed>  $rawHeaders
     */
    private function parse(array $rawHeaders, string $body): ?Response
    {
        $status = null;
        $headers = [];

        foreach ($rawHeaders as $line) {
            if (! is_string($line)) {
                continue;
            }

            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int) $matches[1];
                $headers = [];

                continue;
            }

            $parts = explode(':', $line, 2);

            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return $status === null ? null : new Response($status, $headers, $body);
    }
}
