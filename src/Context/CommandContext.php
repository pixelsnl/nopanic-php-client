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

        $identifier = basename($this->argv[0]);

        if (isset($this->argv[1])) {
            $identifier .= ' '.$this->argv[1];
        }

        return [
            'attributes' => [
                'command' => ['argv' => array_map([$this, 'maskArgument'], $this->argv)],
            ],
            'entry_point' => [
                'type' => 'cli',
                'identifier' => $identifier,
                'handler' => null,
                'url' => null,
            ],
        ];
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
