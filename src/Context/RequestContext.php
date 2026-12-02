<?php

namespace NoPanic\Client\Context;

use NoPanic\Client\Config;
use NoPanic\Client\Contracts\ContextProvider;

class RequestContext implements ContextProvider
{
    protected const MAX_BODY_BYTES = 65536;

    protected const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    protected bool $isCli;

    /**
     * @param  array<array-key, mixed>|null  $server
     * @param  array<array-key, mixed>|null  $query
     * @param  array<array-key, mixed>|null  $post
     */
    public function __construct(
        protected Censor $censor,
        protected Config $config,
        protected ?array $server = null,
        protected ?array $query = null,
        protected ?array $post = null,
        protected ?string $rawBody = null,
        ?bool $isCli = null,
    ) {
        $this->isCli = $isCli ?? PHP_SAPI === 'cli';
    }

    public function provide(): array
    {
        if ($this->isCli) {
            return [];
        }

        $server = $this->server ?? $_SERVER;
        $method = strtoupper($this->string($server, 'REQUEST_METHOD') ?? 'GET');
        $path = $this->path($server);
        $url = $this->url($server, $path);

        $request = [
            'method' => $method,
            'url' => $url,
            'query' => $this->censor->values($this->query ?? $_GET),
        ];

        if ($this->config->sendRequestBody) {
            $body = $this->body($server);

            if ($body !== null) {
                $request['body'] = $this->censor->values($body);
            }
        }

        $request['headers'] = $this->withoutRefererQuery($this->censor->headers($this->headers($server)));
        $request['ip'] = $this->string($server, 'REMOTE_ADDR');

        return [
            'attributes' => ['request' => $request],
            'entry_point' => [
                'type' => 'web',
                'identifier' => $method.' '.$this->normalizedPath($path),
                'handler' => null,
                'url' => $url,
            ],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $server
     */
    protected function string(array $server, string $key): ?string
    {
        $value = $server[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $server
     */
    protected function path(array $server): string
    {
        $uri = $this->string($server, 'REQUEST_URI') ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    protected function normalizedPath(string $path): string
    {
        $segments = explode('/', $path);

        foreach ($segments as $index => $segment) {
            if (preg_match('/^\d+$/D', $segment) === 1 || preg_match(self::UUID_PATTERN, $segment) === 1) {
                $segments[$index] = '{id}';
            }
        }

        return implode('/', $segments);
    }

    /**
     * @param  array<array-key, mixed>  $server
     */
    protected function url(array $server, string $path): string
    {
        $https = $this->string($server, 'HTTPS');
        $isHttps = ($https !== null && strtolower($https) !== 'off')
            || strtolower($this->string($server, 'HTTP_X_FORWARDED_PROTO') ?? '') === 'https';

        $host = $this->string($server, 'HTTP_HOST') ?? $this->string($server, 'SERVER_NAME') ?? 'localhost';

        return ($isHttps ? 'https' : 'http').'://'.$host.$path;
    }

    /**
     * @param  array<array-key, mixed>  $server
     * @return array<string, list<string>>
     */
    protected function headers(array $server): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (! is_string($key) || ! is_scalar($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $name = substr($key, 5);
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $name = $key;
            } else {
                continue;
            }

            $headers[strtolower(str_replace('_', '-', $name))] = [(string) $value];
        }

        return $headers;
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, mixed>
     */
    protected function withoutRefererQuery(array $headers): array
    {
        if (! isset($headers['referer'])) {
            return $headers;
        }

        $headers['referer'] = array_map(
            fn ($referer) => is_string($referer) ? preg_replace('/[?#].*$/', '', $referer) : $referer,
            (array) $headers['referer'],
        );

        return $headers;
    }

    /**
     * @param  array<array-key, mixed>  $server
     * @return ?array<array-key, mixed>
     */
    protected function body(array $server): ?array
    {
        $post = $this->post ?? $_POST;

        if ($post !== []) {
            return strlen((string) json_encode($post)) > self::MAX_BODY_BYTES ? null : $post;
        }

        $contentType = strtolower($this->string($server, 'CONTENT_TYPE') ?? '');

        if (! str_contains($contentType, 'json')) {
            return null;
        }

        $raw = $this->rawBody ?? $this->readInput();

        if ($raw === null || $raw === '' || strlen($raw) > self::MAX_BODY_BYTES) {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    protected function readInput(): ?string
    {
        $contents = @file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);

        return is_string($contents) ? $contents : null;
    }
}
