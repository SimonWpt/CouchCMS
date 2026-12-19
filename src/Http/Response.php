<?php

declare(strict_types=1);

namespace CouchCMS\Http;

use NoDiscard;

final readonly class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $body = '',
        public int $statusCode = 200,
        public array $headers = ['Content-Type' => 'text/html; charset=UTF-8'],
    ) {}

    #[NoDiscard]
    public static function html(string $html, int $statusCode = 200): self
    {
        return new self($html, $statusCode, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * @param array<mixed> $payload
     */
    #[NoDiscard]
    public static function json(array $payload, int $statusCode = 200): self
    {
        return new self(
            json_encode($payload, JSON_THROW_ON_ERROR),
            $statusCode,
            ['Content-Type' => 'application/json; charset=UTF-8'],
        );
    }

    #[NoDiscard]
    public static function redirect(string $location, int $statusCode = 302): self
    {
        $safeLocation = str_replace(["\r", "\n", "\0"], '', $location);

        return new self('', $statusCode, ['Location' => $safeLocation]);
    }

    #[NoDiscard]
    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[str_replace(["\r", "\n", "\0"], '', $name)] = str_replace(["\r", "\n", "\0"], '', $value);

        return new self($this->body, $this->statusCode, $headers);
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->statusCode);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        echo $this->body;
    }
}
