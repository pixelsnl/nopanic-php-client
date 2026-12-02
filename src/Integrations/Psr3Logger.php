<?php

namespace NoPanic\Client\Integrations;

use NoPanic\Client\Client;
use NoPanic\Client\Context\Censor;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Stringable;
use Throwable;

/**
 * Records PSR-3 log lines in the event trail of the next report.
 *
 * Requires psr/log, which is only loaded when this class is used.
 */
class Psr3Logger implements LoggerInterface
{
    use LoggerTrait;

    protected Censor $censor;

    public function __construct(protected Client $client)
    {
        $this->censor = new Censor($client->config());
    }

    /**
     * Untyped parameters keep this compatible with psr/log 1, 2 and 3.
     *
     * @param  mixed  $level
     * @param  mixed  $message
     * @param  array<array-key, mixed>  $context
     */
    public function log($level, $message, array $context = []): void
    {
        try {
            $this->client->event('log', [
                'level' => is_scalar($level) || $level instanceof Stringable ? (string) $level : 'unknown',
                'message' => $this->interpolate(is_string($message) || $message instanceof Stringable ? (string) $message : '', $this->censor->values($context)),
            ]);
        } catch (Throwable) {
            // A logger must never break the application.
        }
    }

    /**
     * @param  array<array-key, mixed>  $context  Already censored.
     */
    protected function interpolate(string $message, array $context): string
    {
        $replacements = [];

        foreach ($context as $key => $value) {
            if ($value === null || is_scalar($value) || $value instanceof Stringable) {
                $replacements['{'.$key.'}'] = (string) $value;
            }
        }

        return strtr($message, $replacements);
    }
}
