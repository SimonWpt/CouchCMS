<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

use RuntimeException;

/** The legacy parser refused a file: it would not run as a template either. */
final class LegacySyntaxError extends RuntimeException
{
    public function __construct(string $message, public readonly int $templateLine)
    {
        parent::__construct($message);
    }
}
