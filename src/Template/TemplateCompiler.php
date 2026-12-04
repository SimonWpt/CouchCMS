<?php

declare(strict_types=1);

namespace CouchCMS\Template;

use NoDiscard;
use RuntimeException;

/**
 * Compiles parsed template strings into OPcache-friendly PHP files in storage/cache/templates/.
 */
final readonly class TemplateCompiler
{
    private string $cacheDir;

    public function __construct(string $cacheDir)
    {
        $this->cacheDir = rtrim($cacheDir, DIRECTORY_SEPARATOR);
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0o750, true)) {
            throw new RuntimeException('Unable to initialize compiled template cache directory.');
        }
    }

    #[NoDiscard]
    public function compileExpression(string $templateKey, string $phpLiteralPayload): string
    {
        $cachePath = $this->cachePath($templateKey);
        $source = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($phpLiteralPayload, true) . ";\n";

        $tmp = tempnam($this->cacheDir, 'tpl_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to create temporary compiled template file.');
        }

        file_put_contents($tmp, $source);
        @chmod($tmp, 0o640);
        if (!@rename($tmp, $cachePath)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to atomically persist compiled template.');
        }

        return $cachePath;
    }

    #[NoDiscard]
    public function isFresh(string $templateKey, int $sourceMtime): bool
    {
        $cachePath = $this->cachePath($templateKey);
        if (!is_file($cachePath)) {
            return false;
        }

        $cacheMtime = filemtime($cachePath);

        return $cacheMtime !== false && $cacheMtime >= $sourceMtime;
    }

    #[NoDiscard]
    public function loadCompiled(string $templateKey): ?string
    {
        $cachePath = $this->cachePath($templateKey);
        if (!is_file($cachePath)) {
            return null;
        }

        /** @var mixed $loaded */
        $loaded = require $cachePath;

        return is_string($loaded) ? $loaded : null;
    }

    #[NoDiscard]
    public function cachePath(string $templateKey): string
    {
        return $this->cacheDir . DIRECTORY_SEPARATOR . hash('sha256', $templateKey) . '.php';
    }
}
