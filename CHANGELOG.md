Unreleased - PHP 8.5 / SQLite fork (based on 2.4)
------------------

- Requires PHP 8.5; dependencies are managed with Composer
- Storage moved from MySQL to SQLite (WAL) behind a compatibility layer for the legacy SQL;
  a readable projection of all pages is written to `content/`
- Added the `bin/couch` command line tool (install, MySQL migration, users, snapshots, static export)
- Replaced CKEditor with Quill and KCFinder with a built-in media browser
- Replaced the bundled PHPMailer, JSON and EXIF libraries with Composer packages / PHP extensions
- Security:
  * Argon2id password hashing with transparent upgrade of old hashes, revocable sessions,
    login throttling with exponential back-off
  * CSRF tokens on login, logout and admin actions; origin check for cart actions
  * Rich text is sanitized with HTML Purifier; file paths are confined to the upload folders
  * Security headers on all responses; the web installer is locked unless explicitly enabled
  * Removed `eval()`: conditions are evaluated by an expression evaluator, `<cms:php>` is gone
  * Database snapshots no longer contain the settings table (secret keys, session tokens)
- Removed `<cms:php>`; use `$FUNCS->register_tag()` in `couch/addons/kfunctions.php` instead
- Uploads are stored as 0644/0755; the upload limit follows `php.ini`; root `.htaccess` and the Nginx
  example deny all internal directories; uploaded SVG/HTML is served sandboxed
- `vendor/` gets a "deny all" `.htaccess` from Composer and from the installers
- `cms:pages`, `cms:comments`, `cms:nested_pages`, `cms:menu` and the tags built on them take
  `show_restricted='1'`: they list protected pages as well, which they leave out by default for visitors
  without the access level (see UPGRADE.md)
- `cms:aggregate` leaves out pages scheduled for a future date (`show_future_entries='1'` includes them)
- The automatically created default page of a template is part of `content/` and its index right away;
  a default page with a restricted access level keeps that level after `bin/couch content:rebuild`
- `cms:show` / `cms:get` on an array output the word `Array` without raising a PHP warning
- Richtext regions for inline content: `class='enter-br'` saves lines joined by `<br>` instead of
  paragraphs, `class='single-line'` allows a single line (replacement for CKEditor's `enterMode`);
  a `quill_alter_config` listener can set the height of a region
- Redirects to the login page no longer send the unparsed template as response body
- Search and `LIKE` comparisons are case-insensitive for non-ASCII characters (e.g. umlauts)
- `cms:search` finds and ranks pages the way MySQL's full-text search did: whole words of at least four
  characters (`word*` for words beginning with it), accents and case ignored, results ordered by relevance.
  MySQL's list of English stop words is not applied
- `bin/couch migrate:mysql-to-flatfile` accepts sites running CouchCMS 2.2 or later (was: 2.4 only) and
  refuses a source with two fields of the same name in one template
- The class `ck-enter-br` of the former CKEditor tweak no longer switches a richtext region to `<br>`
  lines (use `class='enter-br'`): sites carrying the class without the tweak keep their paragraphs
- Fixed PHP warnings in folder views, in the page list of the admin panel, in `cms:db_fields` and in
  the definition of Mosaic regions
- Security: values coming from visitors (query string, front-end forms, comments) and the regions saved
  in the admin panel keep known-harmless HTML attributes only. The former word list let event handlers it
  did not know through (`onbeforetoggle`, ...), and an encoded `">` in an attribute value could open a tag
  of the visitor's choice such as `<iframe>` or `<base>` (upstream issue #95). `style` is limited to text
  formatting (no `position`, no `url()`); words like "description" are no longer rewritten to "desxxxcription"
- Security: the bulk upload dialog of galleries encodes the folder name for its script block (upstream
  issue #126); the Flash and Silverlight uploaders (`Moxie.swf`, `Moxie.xap`) are removed
- Security: every tag in a query string parameter reaches the templates as text (`cms:gpc`, `$_GET`): a link
  can no longer place formatting, links or images in a page that shows one of its parameters
- Removed the last bundled third-party code of 2008-2010:
  * Securimage: the image of `<cms:input type='captcha' />` is drawn by `CouchCMS\Security\Captcha`
    (code from `random_int()`, a code is good for one attempt)
  * the FCKeditor file connector: the bulk upload of galleries stores its images through the media browser's
    code (same checks of name, type and content; upload limit from `php.ini` instead of a fixed 2 MB;
    JPEG, PNG, GIF and WebP)
  * NicEdit: regions of `type='nicedit'` are edited with the richtext editor (Quill), their `buttons` are
    mapped to its toolbar
- Security: stored settings, list/form configurations and template caches are unserialized without letting
  them instantiate classes other than the template nodes they are made of
- Fixed PHP warnings in the bulk upload of galleries and in `cms:field` with a `header`
- Extended comments: a comment whose custom fields fail validation is rejected (it used to be stored
  without them); a visitor can set only the custom fields the comment form shows, and their input is
  treated as untrusted (no markup in text fields, sanitized markup in richtext)
- Concurrent use: two logins of one account at the same moment no longer cancel each other's session;
  `cms:pages` and `cms:search` leave out a page that is deleted while the list is built instead of
  ending with "ERROR: Page not found"; the list view of a template stays available to visitors while
  its default page is missing
- `cms:pp_payment_gateway` shows the page instead of sending an empty cart to PayPal;
  `cms:paypal_processor` sends the notification back to PayPal unchanged (values with a backslash
  were answered with INVALID)
- Requests with an array where a single value is expected (`name[]=..`) are ignored instead of raising
  PHP warnings or an error page (form fields, `download.php`, routes, activation and reset links)
- Fixed PHP warnings when saving repeatable regions, secure files, folders and extended users
- `cms:incr` and `cms:decr` count from 0 when the variable is not set or holds text (was an error 500)
- `cms:date` with `%` format specifiers uses the `intl` extension; the legacy locale names
  (`german`, `french`, `de_DE.UTF-8`, ...) are still understood

- Templates can be written in Twig (`.twig` files in the snippets folder), next to the `<cms:...>` notation
  and file by file; see `docs/templates-twig.md`
  * every registered tag is available: `{% pages ... %}...{% endpages %}` for a tag with content,
    `{{ link('news.php') }}` for one without, `cms_<name>` where Twig has the name itself
  * `{{ ... }}` escapes for HTML, except what is HTML by its nature (richtext fields, the output of tags)
  * a variable set with `{% set %}` is valid to the end of the request; embedded files share variables
  * a page file becomes `<?php require_once( 'couch/cms.php' ); COUCH::render( 'pages/news.twig' );`,
    a legacy file embeds a Twig file with `<cms:twig 'part.twig' />`, a Twig file a legacy one with `embed()`
  * `$FUNCS->register_function()` adds PHP functions to Twig files
  * `bin/couch template:lint` checks Twig files; the web server rules refuse to serve `.twig`
  * `bin/couch template:convert` writes legacy templates in Twig: a snippet gets a `.twig` file next to
    it, a page file becomes the line that renders its Twig file (PHP code in front of the template, such
    as a `header()` call, stays; the original goes to `storage/template-backup/`), and a report names
    what to look at. What cannot be written in Twig with the same result stays legacy code or is named in
    the report
  * `bin/couch template:format-config` writes the configuration (`.djlintrc`) with which the formatter
    djLint knows Couch's tags, those of addons included; `template:convert` marks what a formatter must
    not touch with `{# djlint:off #}`. Setup of the editors: `docs/templates-twig.md`
- `embed()` in a Twig file takes parameters of any name; a parameter called `file` ended the page with an
  error
- Richtext fields of extended folders and extended comments are marked as HTML: Twig files put them out as
  they are
- Conditional fields work again: the function of a field (`not_active`) was no longer read back after
  the restriction of `unserialize()`, which ended the edit form of the admin panel with an error
- Fixed PHP warnings in `cms:dump` with an array in scope, in `cms:get_field` / `cms:get_global` for a
  field that does not exist, in `cms:parentfolders`, in inputs inside `cms:fieldset`, in the
  parameter backup of an editable with a function, and for a logged-in user without a website who comments
- Error messages of the template parser name the right line (the line break that is dropped behind a
  tag was not counted)
- Twig: a tile (`{% tile %}`) or `{% globals %}` takes the fields of a snippet it embeds with `embed()`,
  as with `<cms:embed>`. They were not defined, and the next visit of a super-admin marked the fields
  of existing tiles as deleted. Compiled Twig templates are rebuilt when the compiler changes, not only
  when the file does
- Fixed PHP warnings with data from before: pages without a menu text and templates without parameters
  (NULL after the migration from MySQL; the menu and the generator of the .htaccess file), rows of a
  repeatable region saved before a column was added, tiles with a list view of their own, and saving a
  page whose "points to another page" box is not ticked

2.0 - (2016/m/d)
------------------

...


1.4.7 - (2015/11/24)
------------------

- Remove attribution link
- Fix security issues
  * http://seclists.org/fulldisclosure/2015/Dec/110
  * http://seclists.org/fulldisclosure/2015/Dec/111


1.4.5 - (2015/07/07)
------------------

- Added Extended Entities module
- Added events and hooks
- Added Custom Routes module introducing several new tags:
  * `route`, `route_constraints`, `route_validators`, `match_route`, and `route_link`

- Added three new tags:
  * `else_if`, `is_ajax`, and `validate`

- Added `searchable` parameter for editable regions
- Added `link_only` parameter for `gravatar` tag
- Added `html` parameter for `send_mail` tag
- Made `pages` tag relation-aware
- Updated Google Maps API to v3
- Added transliteration of titles
- Added prompt for unsaved changes in admin panel
- Improved HTTPS support
- Dropped support for PHP 4
- Fixed miscellaneous bugs


1.4 - (2013/10/15)
------------------

- Added On Page Editing module
- Added support for KCFinder as a new file manager
- Added Front-end submission module introducing several new tags:
  * `db_persist_form`, `db_persist`, `db_delete`, `db_begin_trans`, `db_commit_trans`, `db_rollback_trans`, `db_fields`, `create_nonce`, `validate_nonce`, `check_nonce`, `check_spam`, and `show_securefile`

- Added two new editable region types:
  * `securefile` and `datetime`

- Added three new form input types:
  * `bound`, `datetime`, and `throttle`

- Added custom admin screens functionality that allows executing regular Couch tags in the admin-panel
- Beefed-up the security of all editable regions in view of their possible use from the front-end
- Modified IPN handler in accordance to the new directives issued by PayPal
- Added Dutch translation
- Upgraded CKEditor to version 4.1.3


1.3.5 - (2013/05/16)
--------------------

- Open source


1.3.5 - (2013/02/10)
--------------------

- Added Shopping Cart module
- Added Session module - makes available the following tags:
  * `set_session`, `get_session`, `delete_session`, `set_flash`, and `get_flash`

- Added `query` tag to execute raw SQL `SELECT` statements
- Added `no_results` tag
  * Works when the `pages`, `comments`, `search`, `related_pages`, `reverse_related_pages`, and `query` tags don't find any records to show

- Added `addslashes` tag for use within `php` tag
  * Helps when setting a php variable using Couch's `show` tag

- Added `not` tag (for use with `if`)


1.3 - (2012/06/22)
------------------

- Added Repeatable Regions
- Added Relationships
- Added NicEdit editable region
- Added `thumbnail` tag


1.2.5 - (2012/02/22)
--------------------

- Added Image Gallery module


1.2 - (2011/12/16)
------------------

- Fixed all reported bugs since version 1.1.1
- Added the ability to create Shortcodes (http://docs.couchcms.com/miscellaneous/shortcodes.html)
  * This is the first of several steps meant to open up Couch's architecture to allow extenting it with external code

- Added support for Nested Pages (http://docs.couchcms.com/concepts/nested-pages-aka-menu-maker.html)
  * This feature can also double up as a menu-maker

- Added `random` as an acceptable value for the `orderby` parameter of the `pages` tag
- Added a parameter to the `excerpt` tag that makes it truncate the input based on characters instead of whole words


1.1.1 - (2011/05/30)
--------------------

- Added the ability to create drafts of already published pages
  * The end-user can now make changes to live pages without the fear of messing up anything or his incomplete changes being visible to the world

- Added support for dynamic folders
  * The `template` tag now has a new parameter named `dynamic_folders` that can be set to `1` to allow end users the ability to create and manage folders through the admin panel

- Made several changes that will now make migration of a Couch-managed site to a different machine easier (e.g. from local test machine to production server)
  * Items uploaded through the `image`, `thumbnail`, and `file` type of editable regions are no longer stored with the domain names in their paths
  * Added an import utility script - `gen_dump.php`
    - This may be used to create a dump file that will be applied automatically during installation (see documentation for details)

- Enhanced security by now allowing the `index.php` file within the `couch` folder to be renamed
  * This will allow only users knowing the new file name to access the admin panel

- Fixed the error that occurred when the `send_mail` tag was used more than once in a template
- Fixed the bug where the parser was stripping off all backslash characters that had a single quote following them
- Fixed the bug that was causing the captcha in forms to not appear
- Increased the length of the field storing names of templates to allow names up to 256 characters in length
- Removed the `options` directives from `.htaccess` files
  * This was causing errors on GoDaddy servers

- Fixed the bug occurring on some installations of WampServer that truncated the `ckeditor.js` file, causing the editor not to show up
  * Now using PHP to deliver the JavaScript file

- Upgraded CKEditor to version 3.5.4
  * Language files may be downloaded from http://www.couchcms.com/ckeditor_354_lang.zip

- Added option in `config.php` to set the location of the default folder to store snippets used by the `embed` tag


1.0.1 - (2011/01/11)
--------------------

- Added rebranding feature to CouchCMS
  * Users with a commercial license can replace Couch's name and logos with that of their own business
  * Added lines to `config.example.php` that can be changed by users to utilize their own information

- Added localization to the admin panel
  * Strings used in the admin panel have been moved to a separate file stored in the `lang` folder
    - Added three locales: `EN` (default), `DE`, and `FR`
    - Users can create their own language files

- CKEditor
  * Fixed the bug where CKEditor did not appear on non-English locales
  * Upgraded CKEditor to version 3.5
  * Added CKEditor `DE` and `FR` language files
    - The rest can be downloaded from http://www.couchcms.com/ckeditor_lang.zip

  * Added `spellchecker` as a valid toolbar button that can be used with the `custom_toolbar` parameter of `editable` tags of type `richtext`
  * Added the provision of creating toolbar buttons not natively supported by the `richtext` type by prefixing their names with a `#` character
    - This can be used to create, for example, buttons like Scayt, BidiRtl, BidiLtr, etc&hellip;:
    ```
custom_toolbar='cut,copy,paste,pastetext,-,spellchecker,#Scayt,#BidiRtl'
```

    - Note that these names are case-sensitive and should be used exactly as given in the CKEditor documentation
    - These buttons are not supported by Couch and might not work properly
    - They also may require further tweaks to the `couch/includes/ckeditor/config.js` file

- Fixed some warnings that appeared in `PasswordHash.php` on hosts with paranoid-level security
  * This was happening on hosts with functions `getmypid` and `is_readable` disabled

- Added `enforce_max` parameter to `editable` tags of type `thumbnail`
  * This will allow the created thumbnails to be simply scaled instead of always being cropped

- Modified the `start_on` parameter of the `pages` tag to use `>=` instead of `>`
  * This will cause the tag to fetch pages that match the exact time given in `start_on` also

- Added `return_url`, `cancel_url`, and `custom` parameters to the `paypal_button` tag
- Added `cc` and `bcc` parameters to the `send_mail` tag


1.0.0 - (2010/12/05)
--------------------

- First beta release
