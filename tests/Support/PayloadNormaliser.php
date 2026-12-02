<?php

namespace NoPanic\Client\Tests\Support;

class PayloadNormaliser
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function normalise(array $payload): array
    {
        $payload['seen_at'] = 1700000000000;
        $payload['notifier'] = 'nopanic/php x.y.z';
        $payload['language_version'] = 'x.y.z';
        $payload['attributes']['environment']['php_version'] = 'x.y.z';
        $payload['attributes']['environment']['memory_limit'] = '128M';
        $payload['attributes']['environment']['os'] = 'Linux';
        $payload['frames'] = self::normaliseFrames($payload['frames']);

        foreach ($payload['exception']['previous'] ?? [] as $index => $previous) {
            $payload['exception']['previous'][$index]['frames'] = self::normaliseFrames($previous['frames']);
        }

        foreach ($payload['events'] as $index => $event) {
            $payload['events'][$index]['at'] = 1700000000000;
        }

        return $payload;
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     * @return list<array<string, mixed>>
     */
    protected static function normaliseFrames(array $frames): array
    {
        $normalised = [];

        foreach ($frames as $frame) {
            $frame['line'] = 1;
            $frame['method'] = preg_replace('/\{closure:.*\}/', '{closure}', (string) $frame['method']);

            if ($frame['code_snippet'] !== []) {
                $frame['code_snippet'] = ['1' => '<code>'];
            }

            $normalised[] = $frame;

            if ($frame['file'] === '/tests/Feature/FixtureTest.php') {
                break;
            }
        }

        return $normalised;
    }
}
