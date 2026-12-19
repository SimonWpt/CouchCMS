<?php

declare(strict_types=1);

namespace CouchCMS\Template;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
final readonly class AsTag
{
    public function __construct(
        public string $name,
        public bool $selfClosing = false,
    ) {}
}
