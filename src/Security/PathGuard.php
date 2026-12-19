<?php

declare(strict_types=1);

namespace CouchCMS\Security;

use NoDiscard;

final class PathGuard
{
    /**
     * Resolves a user-supplied relative path safely inside $baseDir.
     * Returns null on null-bytes, absolute escape attempts, symlink/dot-dot traversal, or invalid baseDir.
     *
     * Paths that reach us from URLs may still be percent-encoded ("my%20folder/a.jpg"). If the path
     * does not resolve as given, its decoded form is tried too (subject to exactly the same checks).
     */
    #[NoDiscard]
    public function confine(string $baseDir, string $relativePath, bool $mustExist = true): ?string
    {
        if ($baseDir === '' || $relativePath === '') {
            return null;
        }

        $resolvedBase = realpath($baseDir);
        if ($resolvedBase === false || !is_dir($resolvedBase)) {
            return null;
        }

        $readings = [];
        foreach ($this->candidateForms($relativePath) as $form) {
            $segments = $this->safeSegments($form);
            if ($segments === null) {
                // An unsafe reading of the path taints the whole request.
                return null;
            }
            $readings[] = $segments;
        }

        foreach ($readings as $segments) {
            $resolved = $this->resolveSegments($resolvedBase, $segments, $mustExist);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }

    /**
     * Tells whether a relative path stays inside $baseDir, without requiring the path
     * (or even $baseDir itself) to exist yet.
     *
     * Use this to vet a stored or posted reference that is not about to be opened; use confine()
     * to obtain a path for an actual filesystem operation. Only real escape attempts are rejected:
     * null-bytes, absolute paths, dot-dot segments (also in percent-encoded form) and existing
     * components that resolve, e.g. through a symlink, to a location outside $baseDir.
     */
    #[NoDiscard]
    public function isContained(string $baseDir, string $relativePath): bool
    {
        if ($baseDir === '' || $relativePath === '') {
            return false;
        }

        $resolvedBase = realpath($baseDir);
        if ($resolvedBase !== false && !is_dir($resolvedBase)) {
            return false;
        }

        foreach ($this->candidateForms($relativePath, 3) as $form) {
            $segments = $this->safeSegments($form);
            if ($segments === null) {
                return false;
            }

            if ($resolvedBase === false) {
                // Nothing exists yet that could redirect the path elsewhere.
                continue;
            }

            // Resolve the deepest component that exists and make sure it has not left the base.
            for ($depth = count($segments); $depth > 0; --$depth) {
                $partial = $resolvedBase . DIRECTORY_SEPARATOR
                    . implode(DIRECTORY_SEPARATOR, array_slice($segments, 0, $depth));
                $resolvedPartial = realpath($partial);
                if ($resolvedPartial === false) {
                    if (is_link($partial)) {
                        // Dangling symlink: cannot tell where it leads.
                        return false;
                    }

                    continue;
                }

                if (!$this->isWithinBase($resolvedBase, $resolvedPartial)) {
                    return false;
                }

                break;
            }
        }

        return true;
    }

    /**
     * The path as given, followed by its percent-decoded forms (if they differ).
     *
     * @return list<string>
     */
    private function candidateForms(string $relativePath, int $maxDecodes = 1): array
    {
        $forms = [$relativePath];
        $current = $relativePath;
        for ($i = 0; $i < $maxDecodes; ++$i) {
            $decoded = rawurldecode($current);
            if ($decoded === $current) {
                break;
            }
            $forms[] = $decoded;
            $current = $decoded;
        }

        return $forms;
    }

    /**
     * Splits a relative path into its segments, or returns null if it is not a plain relative path.
     *
     * @return list<string>|null
     */
    private function safeSegments(string $relativePath): ?array
    {
        if (str_contains($relativePath, "\0")) {
            return null;
        }

        $normalizedRel = str_replace('\\', '/', $relativePath);
        if (str_starts_with($normalizedRel, '/') || preg_match('#^[A-Za-z]:/#', $normalizedRel) === 1) {
            return null;
        }

        $segments = [];
        foreach (explode('/', $normalizedRel) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return null;
            }
            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * @param list<string> $segments
     */
    private function resolveSegments(string $resolvedBase, array $segments, bool $mustExist): ?string
    {
        $candidate = $segments === []
            ? $resolvedBase
            : $resolvedBase . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);

        if ($mustExist) {
            $resolvedTarget = realpath($candidate);
            if ($resolvedTarget === false) {
                return null;
            }

            return $this->isWithinBase($resolvedBase, $resolvedTarget) ? $resolvedTarget : null;
        }

        if ($segments === []) {
            return null;
        }

        $resolvedParent = realpath(dirname($candidate));
        if ($resolvedParent === false || !is_dir($resolvedParent)) {
            return null;
        }

        if (!$this->isWithinBase($resolvedBase, $resolvedParent)) {
            return null;
        }

        $target = $resolvedParent . DIRECTORY_SEPARATOR . basename($candidate);
        if (is_link($target)) {
            // The final component exists as a symlink: it must not lead out of the base either.
            $resolvedTarget = realpath($target);
            if ($resolvedTarget === false || !$this->isWithinBase($resolvedBase, $resolvedTarget)) {
                return null;
            }
        }

        return $target;
    }

    private function isWithinBase(string $resolvedBase, string $resolvedTarget): bool
    {
        if ($resolvedTarget === $resolvedBase) {
            return true;
        }

        $prefix = rtrim($resolvedBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($resolvedTarget, $prefix);
    }
}
