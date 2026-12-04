<?php

declare(strict_types=1);

namespace CouchCMS\Security;

use HTMLPurifier;
use HTMLPurifier_Config;
use NoDiscard;

final readonly class HtmlSanitizer
{
    private HTMLPurifier $purifier;

    public function __construct(?string $cacheDir = null)
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
        $config->set('URI.AllowedSchemes', [
            'http' => true,
            'https' => true,
            'mailto' => true,
            'tel' => true,
        ]);
        $config->set('Attr.AllowedFrameTargets', ['_blank', '_self']);
        $config->set('HTML.Nofollow', true);

        if ($cacheDir !== null && $cacheDir !== '') {
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0750, true);
            }
            if (is_dir($cacheDir) && is_writable($cacheDir)) {
                $config->set('Cache.SerializerPath', $cacheDir);
            } else {
                $config->set('Cache.DefinitionImpl', null);
            }
        } else {
            $config->set('Cache.DefinitionImpl', null);
        }

        $this->purifier = new HTMLPurifier($config);
    }

    #[NoDiscard]
    public function sanitize(string $dirtyHtml): string
    {
        $clean = str_replace("\0", '', $dirtyHtml);

        return $this->purifier->purify($clean);
    }
}
