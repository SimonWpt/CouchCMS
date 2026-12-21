<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Support;

/** What the test site answered. */
final readonly class Response
{
    public function __construct(
        public int $status,
        public string $body,
        /** The address that was answered, after redirects within the site. */
        public string $url,
        /** A redirect that was not followed, because it leaves the site. */
        public string $location = '',
    ) {}

    /** The body with every run of whitespace collapsed: what matters for HTML. */
    public function html(): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $this->body));
    }
}
