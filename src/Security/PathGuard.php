<?php

declare(strict_types=1);

namespace CouchCMS\Security;

use NoDiscard;

final class PathGuard
{
    /**
     * Resolves a user-supplied relative path safely inside $baseDir.
     * Returns null on null-bytes, absolute escape attempts, symlink/dot-dot traversal, or invalid baseDir.
     */
    #[NoDiscard]
    public function confine(string $baseDir, string $relativePath, bool $mustExist = true): ?string
    {
        if ($baseDir === '' || $relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }

        $resolvedBase = realpath($baseDir);
        if ($resolvedBase === false || !is_dir($resolvedBase)) {
            return null;
        }

        $normalizedRel = str_replace('\\', '/', $relativePath);
        if (str_starts_with($normalizedRel, '/') || preg_match('#^[A-Za-z]:/#', $normalizedRel) === 1) {
            return null;
        }

        $segments = array_filter(explode('/', $normalizedRel), static fn(string $seg): bool => $seg !== '' && $seg !== '.');
        foreach ($segments as $segment) {
            if ($segment === '..') {
                return null;
            }
        }

        $candidate = $resolvedBase . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);

        if ($mustExist) {
            $resolvedTarget = realpath($candidate);
            if ($resolvedTarget === false) {
                return null;
            }

            return $this->isWithinBase($resolvedBase, $resolvedTarget) ? $resolvedTarget : null;
        }

        $parentDir = dirname($candidate);
        $resolvedParent = realpath($parentDir);
        if ($resolvedParent === false || !is_dir($resolvedParent)) {
            return null;
        }

        if (!$this->isWithinBase($resolvedBase, $resolvedParent) && $resolvedParent !== $resolvedBase) {
            return null;
        }

        return $resolvedParent . DIRECTORY_SEPARATOR . basename($candidate);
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
