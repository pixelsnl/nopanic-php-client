<?php

namespace NoPanic\Client\Transport;

use NoPanic\Client\Contracts\Sender;
use Throwable;

final class CurlSender implements Sender
{
    public function send(string $url, array $headers, string $body, float $timeoutSeconds): ?Response
    {
        try {
            $handle = curl_init($url);

            if ($handle === false) {
                return null;
            }

            $responseHeaders = [];
            $lines = [];

            foreach ($headers as $name => $value) {
                $lines[] = "{$name}: {$value}";
            }

            curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 1000,
                CURLOPT_TIMEOUT_MS => max(1, (int) round($timeoutSeconds * 1000)),
                CURLOPT_NOSIGNAL => true,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                    $parts = explode(':', $line, 2);

                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return strlen($line);
                },
            ]);

            $result = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            curl_close($handle);

            if ($result === false || $status < 100) {
                return null;
            }

            return new Response($status, $responseHeaders, is_string($result) ? $result : '');
        } catch (Throwable) {
            return null;
        }
    }
}
