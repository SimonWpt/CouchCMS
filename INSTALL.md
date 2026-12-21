Requirements
------------
* PHP 8.5 with the extensions `pdo_sqlite`, `intl`, `mbstring`, `gd`, `exif`, `fileinfo`, `sodium`, `openssl`, `curl`, `json` and `tokenizer`
* [Composer](https://getcomposer.org/)
* Apache (the bundled `.htaccess` files are used) or Nginx (see `deploy/nginx-couchcms.conf.example`)
* No database server: data is stored in a SQLite file


Installation
------------
1. Copy the files to the web root and install the dependencies:

   ```sh
   composer install --no-dev --optimize-autoloader
   ```

2. Copy `couch/config.example.php` to `couch/config.php` and set at least:

   ```PHP
   define( 'K_SITE_URL', 'https://www.example.com/' );  // full URL with trailing slash
   define( 'K_HTTPS', '1' );                             // when the URL starts with https://
   ```

   `K_SITE_URL` should always be set explicitly on a production site. Password-reset and invitation
   e-mails are only sent when it is, because their links must not depend on the request's `Host` header.
   Without it the URL is derived from the server name, and Apache takes that name from the request's
   `Host` header unless `UseCanonicalName On` is set: on a server that answers for any host name, links
   in a page then follow whatever host the visitor sent. If the URL cannot be fixed, list the valid host
   names in `K_ALLOWED_HOSTS`.
   `K_SQLITE_PATH` and `K_CONTENT_DIR` point to `storage/database/couch.sqlite` and `content/` by default.

3. Make `storage/`, `content/`, `couch/uploads/` and `couch/cache/` writable for the web server user.

4. Create the database and the super-admin account. On the command line (recommended):

   ```sh
   COUCH_ADMIN_PASSWORD='choose-a-long-password' bin/couch install --admin-user=admin --admin-email=you@example.com
   ```

   The web installer is locked by default. To use it instead, temporarily add
   `define( 'K_ALLOW_WEB_INSTALL', 1 );` to `couch/config.php`, open the site in a browser,
   complete the form and remove the line again.

5. Log in at `couch/` and start adding the Couch tags to your templates as described in the
   [tutorial](http://docs.couchcms.com/tutorials/portfolio-site/building-a-real-world-site.html).


Protecting internal directories
-------------------------------
`storage/`, `content/`, `vendor/`, `src/`, `tests/`, `bin/` and `deploy/` (and metadata files such as
`composer.json`) must not be reachable over HTTP.
With Apache the bundled `.htaccess` files take care of this (`AllowOverride All` is required). `vendor/`
gets its own `.htaccess` from `composer install` and from the installer; if you upload `vendor/` by hand,
check that `vendor/.htaccess` is part of the upload.
With Nginx, include the rules from `deploy/nginx-couchcms.conf.example` in your server block.
After installation, request `https://www.example.com/storage/database/couch.sqlite` once and make sure the answer is 403 or 404.


Command line tool
-----------------
`bin/couch list` shows all commands. The most important ones:

| Command | Purpose |
| --- | --- |
| `bin/couch install` | Create the database schema and the super-admin |
| `bin/couch user:create <name> <email>` | Create a user (password from `COUCH_USER_PASSWORD` or a prompt) |
| `bin/couch migrate:mysql-to-flatfile` | Import an existing MySQL/MariaDB CouchCMS database (see UPGRADE.md) |
| `bin/couch content:rebuild` | Regenerate `content/` and its index from the database (`--force` skips the confirmation) |
| `bin/couch dump:export <file>` / `dump:import <file>` | Write / restore a JSON snapshot of the database (`dump:import` needs `--force` when non-interactive) |
| `bin/couch export:static [dir]` | Export the public pages as a static bundle |


Backups
-------
Back up `storage/database/` (the SQLite file together with its `-wal` and `-shm` companions, or a
`bin/couch dump:export` snapshot), `couch/uploads/` and `couch/config.php`. `content/` and `storage/cache/` can be regenerated.


Custom PHP in templates
-----------------------
The `<cms:php>` tag has been removed because it executed template-supplied code. Put the code into
`couch/addons/kfunctions.php` (copy `kfunctions.example.php`) and register it as a tag:

```PHP
$FUNCS->register_tag( 'my_tag', function( $params, $node ){
    return date( 'Y' );
} );
```

and use it as `<cms:my_tag />`.


Rebranding
----------
Please see http://docs.couchcms.com/miscellaneous/white-label.html


Localizing the Admin Panel
--------------------------
The default locale of Couch's admin panel is English.
It can be localized to German, French, Spanish, or Dutch by changing the following line in `couch/config.php` to `DE`, `FR`, `ES`, or `NL` respectively.

```PHP
define( 'K_ADMIN_LANG', 'EN' );
```

All these locales have their respective language files (`DE.php`, `FR.php`, etc...) present in the `couch/lang/` folder.
For locales other than these, any of these files can be renamed and modified to create the locale that suits you.
Please see https://github.com/CouchCMS/Translations for a collection of additional community-contributed language files.
