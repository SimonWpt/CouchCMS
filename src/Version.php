<?php

declare(strict_types=1);

namespace CouchCMS;

final class Version
{
    public const string COUCH_VERSION = '3.0.0-dev';

    /**
     * Version of the legacy couch_* schema, stored as `k_couch_version` in the settings table.
     * Has to match K_COUCH_VERSION in couch/header.php, which compares against it to decide
     * whether couch/upgrade.php must run.
     */
    public const string LEGACY_SCHEMA_VERSION = '2.4';

    public const string MIN_PHP_VERSION = '8.5.0';
}
