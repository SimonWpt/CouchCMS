#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Run by Composer after every install / update / dump-autoload (see "scripts" in composer.json):
 * writes the "deny all" .htaccess into vendor/, which Composer creates and which therefore cannot
 * ship one. Never fails the Composer run - an unwritable folder only yields a warning.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/Security/DirectoryGuard.php';

$vendorDir = dirname(__DIR__) . '/vendor';
if (!CouchCMS\Security\DirectoryGuard::denyWebAccess($vendorDir)) {
    fwrite(STDERR, "Warning: could not write {$vendorDir}/.htaccess - deny web access to vendor/ in the web server configuration.\n");
}

exit(0);
