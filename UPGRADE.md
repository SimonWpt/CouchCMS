Upgrading
=========

Moving a site from upstream CouchCMS (MySQL) to this fork
---------------------------------------------------------

This fork stores its data in SQLite and requires PHP 8.5, so an existing site is migrated rather than
upgraded in place. Work on a copy of the site and keep the MySQL database until the result has been checked.

1. Check the version of the old site (`K_COUCH_VERSION` in its `couch/header.php`). Sites running
   upstream CouchCMS 2.2 or later can be migrated as they are. An older site has to be brought to upstream
   CouchCMS 2.4 first (install it over the old site and log in to its admin panel once), because the data
   conversions of those releases are not part of this code base. Take a backup of the MySQL database and
   of `couch/uploads/`.

2. Set up the new code base as described in INSTALL.md (steps 1 to 3), but do not run the installer.
   Take over your settings from the old `couch/config.php` by hand: the `K_DB_*` settings no longer
   exist; `K_SQLITE_PATH` and `K_CONTENT_DIR` are new.

3. Copy `couch/uploads/`, `couch/snippets/` (or your custom folders) and your `couch/addons/kfunctions.php`
   from the old site.

4. Import the data:

   ```sh
   COUCH_MYSQL_PASSWORD='...' bin/couch migrate:mysql-to-flatfile \
       --dsn='mysql:host=localhost;dbname=couch;charset=utf8mb4' --user=couch
   ```

   Users, templates, pages, folders, comments, relations and settings are copied. Existing password
   hashes keep working and are upgraded to Argon2id the next time each user logs in.

5. Log in and check the site. Things that need manual attention:

   * **`<cms:php>`** no longer exists. Move such code into `couch/addons/kfunctions.php` and register
     it as a tag (see INSTALL.md).
   * **Rich text** is edited with Quill instead of CKEditor. Stored HTML is displayed unchanged, but
     markup Quill does not know (custom classes, complex tables, embedded scripts) is dropped when such a
     field is edited and saved again. CKEditor-specific `config.js` customizations and custom toolbars no longer apply.
     - The event `ckeditor_alter_config` became `quill_alter_config` (toolbar and height of single regions;
       example in `couch/addons/kfunctions.example.php`).
     - Quill has no `enterMode`. A region that is output inside a heading, a link or the like and
       therefore must not contain `<p>` gets one of two classes instead:
       `<cms:editable type='richtext' class='enter-br' ... />` saves the lines joined by `<br>`,
       `class='single-line'` allows one line only. Both offer inline formats only (bold, italic, link, ...).
       The classes of the widespread CKEditor tweak (`ck-enter-br` etc.) have no effect: to get the
       behaviour, rename `class='ck-enter-br'` to `class='enter-br'` in the template. Content that was
       saved with paragraphs is then converted the next time its page is saved.
   * **Search**: `cms:search` selects and ranks pages like MySQL did (whole words of four characters or
     more, `word*` for the beginning of a word, accents and case ignored). The one difference: MySQL's list
     of English stop words is not applied, so words like "also" or "will" can be found.
   * **HTML attributes** in visitor input and in regions saved from the admin panel are reduced to a list
     of harmless ones (`href`, `src`, `alt`, `title`, `class`, `id`, `style` with text formatting, table and
     list attributes ...). Event handlers, `data-*` attributes other than those of the editor, and `style`
     properties such as `position` are dropped when a page is saved. A region that has to hold arbitrary
     markup is a `textarea` with `no_xss_check='1'`, as before.
   * **Query string**: a parameter read with `cms:gpc` (or `$_GET` in custom PHP) holds every tag as text
     (`&lt;b&gt;`). A template that deliberately passed markup in a link has to pass plain text instead.
   * **`type='nicedit'`** regions are edited with the richtext editor. Their content is kept as it is until a
     region is edited and saved; markup Quill does not know (`<font>`, `<hr>`) is dropped then. The buttons
     `hr`, `fontsize`, `fontfamily`, `unlink` and `source` have no counterpart; `maxheight` has no effect.
   * **Captcha**: the image looks different (four characters as before). Custom code that read
     `$_SESSION['securimage_code_value...']` has to use `CouchCMS\Security\Captcha::check()`.
   * **Extended comments**: a comment form has to contain an input for every custom field a visitor may
     fill in (posted values without an input are ignored), and markup in such a text field is removed.
     Fields set by the template itself (parameters of `cms:process_comment`) work as before.
   * **Gallery bulk upload**: accepts JPEG, PNG, GIF and WebP (no BMP) up to the upload limit of `php.ini`;
     file names keep their case.
   * **File browser**: KCFinder is gone; the built-in media browser uses the same `couch/uploads/` folders.
   * **Addons** that send their own SQL keep working as long as they use the `$DB` object; the most
     common MySQL constructs are translated. Direct `mysql_*`/`mysqli_*` calls must be rewritten.
   * **Date formats** with `%` specifiers and a `locale` (e.g. `locale='german'`) are rendered through
     the `intl` extension; the output can differ slightly from the old `strftime()` (e.g. abbreviations).
   * **Pages are framed by the same origin only** (`X-Frame-Options: SAMEORIGIN`,
     `Content-Security-Policy: frame-ancestors 'self'`). The headers are sent by PHP
     (`CouchCMS\Security\SecurityHeaders`), not by the web server configuration; a second policy set in
     the web server can only tighten it. Remove old `X-Frame-Options "DENY"` / `frame-ancestors 'none'`
     lines from existing Apache/Nginx configurations, otherwise the media browser and the page preview
     inside the admin panel stay blank.
   * **Uploads are stored with mode 0644 (folders 0755)** so the web server can serve them. The upload
     size limit follows `upload_max_filesize` / `post_max_size` from `php.ini`.
   * **Repeatable regions** are limited to a number of rows only when `max_rows` is set.
   * **`cms:securefile_link`** returns a signed `couch/download.php` link.
   * **`cms:pages`, `cms:comments`, `cms:nested_pages` and `cms:menu`** list only pages the current
     visitor's access level may see.
     `show_restricted='1'` lists the others as well, as CouchCMS did - for a site that keeps data in
     protected pages, such as the target of a menu item. Every visitor sees whatever the template puts out
     of them; opening such a page still needs the access level. `cms:related_pages`,
     `cms:reverse_related_pages`, `cms:calendar`, `cms:nested_crumbs` and `cms:parent_nested_pages` take
     the parameter as well; `cms:search` never finds protected pages.

--------------------------------

**IMPORTANT:** If you have chosen as a security measure to rename the `index.php` file to something else, do make sure to rename the new `couch/index.php` to your name of choice and set `K_ADMIN_PAGE` in `couch/config.php`.


Updating an installation of this fork
-------------------------------------

1. Back up `storage/database/`, `couch/uploads/` and `couch/config.php`.
2. Replace the code (everything except `couch/config.php`, `couch/uploads/`, `couch/snippets/`,
   `couch/addons/kfunctions.php`, `storage/` and `content/`) and run `composer install --no-dev --optimize-autoloader`.
3. Open the admin panel once; pending schema changes are applied automatically.
4. If `content/` is out of date or was not deployed, run `bin/couch content:rebuild`
   (add `--force` when running it non-interactively, e.g. from a deploy script).
5. Web server rules: the repository root now ships a `.htaccess` that denies `vendor/`, `src/`, `tests/`,
   `bin/`, `storage/`, `content/`, `deploy/`, hidden folders and metadata files. If your site already has
   a root `.htaccess` (e.g. pretty URLs generated by `gen_htaccess.php`), do not overwrite it: put the new
   deny rules **above** the existing rewrite rules. Nginx users re-include
   `deploy/nginx-couchcms.conf.example`.
6. Templates in Twig: nothing changes for existing sites, Twig is opt-in per file
   (see `docs/templates-twig.md`). Before the first `.twig` file goes into the snippets folder, make
   sure the web server refuses to serve `*.twig`: the shipped `.htaccess` and the Nginx example do; a
   site with its own rules (step 5) has to take that rule over. Compiled templates go to
   `storage/cache/twig`, which has to be writable like the rest of `storage/`.
   `bin/couch template:convert` writes existing templates in Twig, file by file or all at once; it
   keeps the legacy snippets and puts the original of a converted page file into
   `storage/template-backup/`.
