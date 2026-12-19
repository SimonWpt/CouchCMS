<?php

declare(strict_types=1);

namespace CouchCMS\Template;

use InvalidArgumentException;
use NoDiscard;
use ReflectionClass;
use ReflectionMethod;

final class TagRegistry
{
    /** @var array<string, array{handler: callable, selfClosing: bool}> */
    private array $tags = [];

    public function register(string $name, callable $handler, bool $selfClosing = false): void
    {
        $normalized = strtolower(trim($name));
        if ($normalized === '') {
            throw new InvalidArgumentException('Tag name cannot be empty.');
        }

        $this->tags[$normalized] = [
            'handler' => $handler,
            'selfClosing' => $selfClosing,
        ];
    }

    public function registerFromProvider(object $provider): void
    {
        $refClass = new ReflectionClass($provider);

        foreach ($refClass->getAttributes(AsTag::class) as $attr) {
            $meta = $attr->newInstance();
            if (is_callable($provider)) {
                $this->register($meta->name, $provider, $meta->selfClosing);
            }
        }

        foreach ($refClass->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(AsTag::class) as $attr) {
                $meta = $attr->newInstance();
                $callable = [$provider, $method->getName()];
                if (is_callable($callable)) {
                    $this->register($meta->name, $callable, $meta->selfClosing);
                }
            }
        }
    }

    public function has(string $name): bool
    {
        return isset($this->tags[strtolower(trim($name))]);
    }

    /**
     * @return list<string>
     */
    #[NoDiscard]
    public function registeredNames(): array
    {
        $names = array_keys($this->tags);
        sort($names);

        return $names;
    }

    /**
     * @param array<string, mixed> $params
     */
    #[NoDiscard]
    public function dispatch(string $name, array $params = [], mixed $node = null): mixed
    {
        $normalized = strtolower(trim($name));
        if (!isset($this->tags[$normalized])) {
            throw new InvalidArgumentException("Unknown CMS tag '{$name}'.");
        }

        return ($this->tags[$normalized]['handler'])($params, $node);
    }
}
