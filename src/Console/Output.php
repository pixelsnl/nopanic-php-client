<?php

namespace NoPanic\Client\Console;

final class Output
{
    /** @var resource */
    private $out;

    /** @var resource */
    private $err;

    /**
     * @param  resource|null  $out  Defaults to STDOUT.
     * @param  resource|null  $err  Defaults to STDERR.
     */
    public function __construct($out = null, $err = null)
    {
        $this->out = $out ?? STDOUT;
        $this->err = $err ?? STDERR;
    }

    public function line(string $text = ''): void
    {
        fwrite($this->out, $text."\n");
    }

    public function error(string $text): void
    {
        fwrite($this->err, $text."\n");
    }
}
