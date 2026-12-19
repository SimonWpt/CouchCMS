<?php

declare(strict_types=1);

namespace CouchCMS\Http;

use NoDiscard;

final readonly class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $post = [],
        public array $cookies = [],
        public array $headers = [],
        public array $server = [],
        public array $files = [],
    ) {}

    public static function fromGlobals(): self
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;
        /** @var array<string, mixed> $query */
        $query = $_GET;
        /** @var array<string, mixed> $post */
        $post = $_POST;
        /** @var array<string, mixed> $files */
        $files = $_FILES;

        $cookies = [];
        foreach ($_COOKIE as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $cookies[$k] = $v;
            }
        }

        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headerName = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$headerName] = $value;
            }
        }

        $rawUri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $parsedPath = parse_url($rawUri, PHP_URL_PATH);
        $path = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';

        $rawMethod = is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET';

        return new self(
            method: strtoupper($rawMethod),
            path: $path,
            query: $query,
            post: $post,
            cookies: $cookies,
            headers: $headers,
            server: $server,
            files: $files,
        );
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    #[NoDiscard]
    public function queryString(string $key, string $default = ''): string
    {
        $val = $this->query[$key] ?? null;

        return is_scalar($val) ? (string) $val : $default;
    }

    #[NoDiscard]
    public function postString(string $key, string $default = ''): string
    {
        $val = $this->post[$key] ?? null;

        return is_scalar($val) ? (string) $val : $default;
    }

    #[NoDiscard]
    public function inputString(string $key, string $default = ''): string
    {
        if (array_key_exists($key, $this->post) && is_scalar($this->post[$key])) {
            return (string) $this->post[$key];
        }

        return $this->queryString($key, $default);
    }

    #[NoDiscard]
    public function cookie(string $key, string $default = ''): string
    {
        return $this->cookies[$key] ?? $default;
    }

    #[NoDiscard]
    public function header(string $name, string $default = ''): string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function clientIp(): string
    {
        $remote = $this->server['REMOTE_ADDR'] ?? null;

        return is_string($remote) && filter_var($remote, FILTER_VALIDATE_IP) !== false
            ? $remote
            : '0.0.0.0';
    }
}
