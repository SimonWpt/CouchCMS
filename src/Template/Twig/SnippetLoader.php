<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use CouchCMS\Security\PathGuard;
use Twig\Error\LoaderError;
use Twig\Loader\FilesystemLoader;

/**
 * Loads Twig templates from the snippets directory and from nowhere else: only `.twig` files, and only
 * names that stay inside the directory (no `..`, no absolute path, no symlink leading out).
 *
 * This holds for everything that names a template: `COUCH::render()`, `<cms:twig>`, `embed()`, and
 * Twig's own `include`, `extends`, `import` and `source()`.
 */
final class SnippetLoader extends FilesystemLoader
{
    private readonly PathGuard $guard;

    /** @var array<string, true> */
    private array $refused = [];

    public function __construct(private readonly string $root)
    {
        parent::__construct([$root]);
        $this->guard = new PathGuard();
    }

    protected function findTemplate(string $name, bool $throw = true): ?string
    {
        if (!isset($this->refused[$name]) && $this->allowed($name)) {
            $path = parent::findTemplate($name, $throw);

            return is_string($path) ? $path : null;
        }

        $this->refused[$name] = true;
        if (!$throw) {
            return null;
        }

        throw new LoaderError(sprintf('"%s" is not a .twig file of the snippets folder.', $name));
    }

    private function allowed(string $name): bool
    {
        if (!str_ends_with($name, '.twig') || str_contains($name, "\0") || str_starts_with($name, '@')) {
            return false;
        }

        // a file that does not exist is left to Twig, which reports it as not found
        return $this->guard->isContained($this->root, $name);
    }
}
