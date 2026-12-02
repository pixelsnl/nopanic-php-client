<?php

namespace NoPanic\Client\Context;

use NoPanic\Client\Config;

class Censor
{
    protected string $mask = '[censored]';

    /** @var list<string> */
    protected array $sensitiveFragments = ['password', 'passwd', 'pwd', 'token', 'secret', 'apikey', 'api_key', 'private_key', 'credential'];

    /** @var list<string> */
    protected array $basicAuthHeaders = ['php-auth-user', 'php-auth-pw', 'php-auth-digest'];

    public function __construct(protected Config $config) {}

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function values(array $data): array
    {
        return $this->censor($data, $this->keys($this->config->censor));
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, mixed>
     */
    public function headers(array $headers): array
    {
        $keys = $this->keys($this->config->censorHeaders);
        $censored = [];

        foreach ($headers as $name => $value) {
            $lowercaseName = strtolower((string) $name);

            if (in_array($lowercaseName, $this->basicAuthHeaders, true)) {
                continue;
            }

            if (! $this->isSensitive($lowercaseName, $keys)) {
                $censored[$name] = $value;

                continue;
            }

            $censored[$name] = is_array($value) ? array_map(function () {
                return $this->mask;
            }, $value) : $this->mask;
        }

        return $censored;
    }

    public function isSensitiveName(string $name): bool
    {
        return $this->isSensitive(strtolower($name), $this->keys($this->config->censor));
    }

    public function mask(): string
    {
        return $this->mask;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $keys
     * @return array<array-key, mixed>
     */
    protected function censor(array $data, array $keys): array
    {
        foreach ($data as $key => $value) {
            if ($this->isSensitive(strtolower((string) $key), $keys)) {
                $data[$key] = $this->mask;

                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->censor($value, $keys);
            }
        }

        return $data;
    }

    /**
     * @param  list<string>  $keys
     */
    protected function isSensitive(string $lowercaseName, array $keys): bool
    {
        if (in_array($lowercaseName, $keys, true)) {
            return true;
        }

        foreach ($this->sensitiveFragments as $fragment) {
            if (str_contains($lowercaseName, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    protected function keys(array $names): array
    {
        return array_map('strtolower', $names);
    }
}
