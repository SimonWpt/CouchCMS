<?php

declare(strict_types=1);

namespace CouchCMS\Security;

/**
 * Keeps folders that are not part of the web site out of reach of the web server.
 *
 * Folders shipped with the CMS carry their "deny all" .htaccess in the repository. vendor/ is created
 * by Composer and cannot, so the file is written for it: by Composer after every install/update
 * (bin/protect-vendor.php) and by both installers.
 */
final class DirectoryGuard
{
    /**
     * Same rules as the .htaccess files shipped in src/, tests/ and deploy/ (Apache 2.4 and 2.2).
     */
    public const string DENY_ALL = <<<'HTACCESS'
        <IfModule mod_authz_core.c>
            Require all denied
        </IfModule>
        <IfModule !mod_authz_core.c>
            Order allow,deny
            Deny from all
        </IfModule>

        HTACCESS;

    /**
     * Makes sure $directory holds a .htaccess that denies all web access.
     *
     * A file that is already there is left alone (it may have been tightened or adapted by the site's
     * owner), unless it does not deny access at all.
     *
     * @return bool true if the folder is protected afterwards, false if the file could not be written
     */
    public static function denyWebAccess(string $directory): bool
    {
        $directory = rtrim($directory, '/\\');
        if ($directory === '' || !is_dir($directory)) {
            return false;
        }

        $file = $directory . DIRECTORY_SEPARATOR . '.htaccess';
        if (is_file($file)) {
            $current = (string) @file_get_contents($file);
            if (stripos($current, 'Require all denied') !== false || stripos($current, 'Deny from all') !== false) {
                return true;
            }
        }

        if (@file_put_contents($file, self::DENY_ALL, LOCK_EX) === false) {
            return false;
        }
        @chmod($file, 0o644);

        return true;
    }
}
