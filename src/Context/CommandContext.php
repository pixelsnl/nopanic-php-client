<?php

namespace NoPanic\Client\Context;

use NoPanic\Client\Contracts\ContextProvider;

class CommandContext implements ContextProvider
{
    /** @var list<string>|null */
    protected ?array $argv;

    protected bool $isCli;

    /**
     * @param  array<array-key, mixed>|null  $argv
     */
    public function __construct(protected Censor $censor, ?array $argv = null, ?bool $isCli = null)
    {
        $argv ??= $_SERVER['argv'] ?? [];

        $this->argv = array_values(array_filter($argv, 'is_string'));
        $this->isCli = $isCli ?? PHP_SAPI === 'cli';
    }

    public function provide(): array
    {
        if (! $this->isCli || $this->argv === null || $this->argv === []) {
            return [];
        }

        $argv = $this->maskArguments($this->argv);
        $identifier = basename($argv[0]);

        if (isset($argv[1])) {
            $identifier .= ' '.$argv[1];
        }

        return [
            'attributes' => [
                'command' => ['argv' => $argv],
            ],
            'entry_point' => [
                'type' => 'cli',
                'identifier' => $identifier,
                'handler' => null,
                'url' => null,
            ],
        ];
    }

    /**
     * Masks the value of a sensitive option, both as `--password=value` and as
     * `--password value`.
     *
     * @param  list<string>  $arguments
     * @return list<string>
     */
    protected function maskArguments(array $arguments): array
    {
        $masked = [];
        $previousIsSensitiveOption = false;

        foreach ($arguments as $argument) {
            if ($previousIsSensitiveOption && ! str_starts_with($argument, '-')) {
                $masked[] = $this->censor->mask();
                $previousIsSensitiveOption = false;

                continue;
            }

            $masked[] = $this->maskArgument($argument);
            $previousIsSensitiveOption = preg_match('/^--?([^=]+)$/', $argument, $matches) === 1
                && $this->censor->isSensitiveName($matches[1]);
        }

        return $masked;
    }

    protected function maskArgument(string $argument): string
    {
        if (preg_match('/^(--?)([^=]+)=/', $argument, $matches) !== 1) {
            return $argument;
        }

        if (! $this->censor->isSensitiveName($matches[2])) {
            return $argument;
        }

        return $matches[1].$matches[2].'='.$this->censor->mask();
    }
}
