<?php

declare(strict_types=1);

namespace CouchCMS\Template;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class AsEventListener
{
    public function __construct(
        public string $event,
        public int $priority = 0,
    ) {}
}
