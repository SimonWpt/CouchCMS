<?php
    /*
    The contents of this file are subject to the Common Public Attribution License
    Version 1.0 (the "License"); you may not use this file except in compliance with
    the License. You may obtain a copy of the License at
    http://www.couchcms.com/cpal.html. The License is based on the Mozilla
    Public License Version 1.1 but Sections 14 and 15 have been added to cover use
    of software over a computer network and provide for limited attribution for the
    Original Developer. In addition, Exhibit A has been modified to be consistent with
    Exhibit B.

    Software distributed under the License is distributed on an "AS IS" basis, WITHOUT
    WARRANTY OF ANY KIND, either express or implied. See the License for the
    specific language governing rights and limitations under the License.

    The Original Code is the CouchCMS project.

    The Original Developer is the Initial Developer.

    The Initial Developer of the Original Code is Kamran Kashif (kksidd@couchcms.com).
    All portions of the code written by Initial Developer are Copyright (c) 2009, 2010
    the Initial Developer. All Rights Reserved.

    Contributor(s):

    Alternatively, the contents of this file may be used under the terms of the
    CouchCMS Commercial License (the CCCL), in which case the provisions of
    the CCCL are applicable instead of those above.

    If you wish to allow use of your version of this file only under the terms of the
    CCCL and not to allow others to use your version of this file under the CPAL, indicate
    your decision by deleting the provisions above and replace them with the notice
    and other provisions required by the CCCL. If you do not delete the provisions
    above, a recipient may use your version of this file under either the CPAL or the
    CCCL.
    */

    error_reporting(E_ALL);
    if( !defined('K_DEBUG') || !K_DEBUG ){
        @ini_set( 'display_errors', '0' );
    }
    // Since PHP 5.1.0 every call to a date/time function generates a E_NOTICE if the timezone isn't valid,
    if( !ini_get('date.timezone') || !date_default_timezone_set(ini_get('date.timezone')) ){
        date_default_timezone_set( "America/New_York" );
    }


    if( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly

    $k_autoload = dirname(K_COUCH_DIR) . '/vendor/autoload.php';
    if( file_exists($k_autoload) ){
        require_once $k_autoload;
    }

    // Last line of defence: an uncaught exception (e.g. a database error) must never end in a blank
    // page or leak details to visitors. Log it and answer with a generic 500.
    if( PHP_SAPI !== 'cli' ){
        set_exception_handler( static function( \Throwable $e ): void {
            error_log( 'CouchCMS: uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
            while( ob_get_level() > 0 ){ ob_end_clean(); }
            if( !headers_sent() ){
                http_response_code( 500 );
                header( 'Content-Type: text/html; charset=utf-8' );
            }
            echo '<h1>Internal error</h1><p>The request could not be completed.</p>';
            if( defined('K_DEBUG') && K_DEBUG ){
                echo '<pre>' . htmlspecialchars( (string)$e, ENT_QUOTES, 'UTF-8' ) . '</pre>';
            }
        } );
    }

    \CouchCMS\Security\SecurityHeaders::emitBase();
    if( defined('K_ADMIN') ){
        \CouchCMS\Security\SecurityHeaders::emitAdminNoCache();
    }

    define( 'K_COUCH_VERSION', '2.4' ); // Changes with every release
    define( 'K_COUCH_BUILD', '20231006' ); // YYYYMMDD - do -
    define( 'K_SQLITE_SCHEMA_REV', 2 ); // Bump when LegacyDatabaseBridge::installLegacySchema() changes

    if( file_exists(K_COUCH_DIR.'config.php') ){
        require_once( K_COUCH_DIR.'config.php' );
    }
    else{
        die( '<h3>"config.php" not found. Perhaps you forgot to rename the "config.example.php" file to "config.php" after editing it?</h3>' );
    }
    if( function_exists('mb_internal_encoding') ) mb_internal_encoding( K_CHARSET );
    define( 'K_CACHE_OPCODES', '1' );
    define( 'K_CACHE_SETTINGS', '0' );
    if( !defined('K_CACHE_DIR') ) define( 'K_CACHE_DIR', dirname(K_COUCH_DIR) . '/storage/cache/' );

    // Check license
    // Ultra-simplified now that there is no IonCube involved :)
    if( !defined('K_PAID_LICENSE') ) define( 'K_PAID_LICENSE', 0 );
    if( !defined('K_REMOVE_FOOTER_LINK') ) define( 'K_REMOVE_FOOTER_LINK', 0 );

    $k_is_trusted_proxy = defined('K_TRUSTED_PROXIES') && is_array(K_TRUSTED_PROXIES) && in_array($_SERVER['REMOTE_ADDR'] ?? '', K_TRUSTED_PROXIES, true);
    if( !defined('K_HTTPS') ) define( 'K_HTTPS', (
        ( isset($_SERVER['HTTPS']) && (strtolower((string)$_SERVER['HTTPS'])=='on' || strval($_SERVER['HTTPS'])=='1') ) ||
        ( isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT']=='443' ) ||
        ( $k_is_trusted_proxy && isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO'])=='https' ) ||
        ( $k_is_trusted_proxy && isset($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL'])=='on')
    ) ? 1 : 0 );

    $k_url_validator = new \CouchCMS\Security\UrlValidator();
    $k_allowed_hosts = (defined('K_ALLOWED_HOSTS') && is_array(K_ALLOWED_HOSTS)) ? K_ALLOWED_HOSTS : [ (string)($_SERVER['SERVER_NAME'] ?? 'localhost') ];
    $k_safe_host = $k_url_validator->resolveAllowedHost((string)($_SERVER['HTTP_HOST'] ?? ''), $k_allowed_hosts, (string)($k_allowed_hosts[0] ?? 'localhost'));

    // Check if a cached version of the requested page may be used
    if ( !K_SITE_OFFLINE && !defined('K_ADMIN') && K_USE_CACHE && ($_SERVER['REQUEST_METHOD'] ?? 'GET')!='POST' ){

        $auth = 0; $no_cache = 0;
        $k_session_cookie = session_name();
        foreach( $_COOKIE as $k=>$v ){
            if( $k === $k_session_cookie || preg_match("/^couchcms_\w{11,}/", (string)$k) ){
                $auth = 1;
                break;
            }
        }

        if( isset($_GET['nc']) && trim((string)$_GET['nc'])=='1' ){
            $no_cache = 1;
        }

        // Authenticated or session-bound users will always be served dynamically generated pages
        // Same if no_cache explicity asked for.
        if( !$auth && !$no_cache ){
            $k_cache_dir = K_CACHE_DIR;
            if( is_writable($k_cache_dir) ){

                $k_server_port = (string)($_SERVER['SERVER_PORT'] ?? '80');
                $k_cache_url = 'http' . ((K_HTTPS) ? 's://' : '://') . $k_safe_host .
                                (($k_server_port!='80' && $k_server_port!='443' && (strpos($k_safe_host, ':')===false)) ? ':' . $k_server_port : '') .
                                (string)($_SERVER['REQUEST_URI'] ?? '/');

                $k_cache_file = $k_cache_dir . hash('sha256', $k_cache_url) . '.json';
                if( file_exists($k_cache_file) ){

                    // Check if the cache has not expired
                    $file_time = @filemtime( $k_cache_file );
                    $cache_invalidated_time = @filemtime( $k_cache_dir . 'cache_invalidate.dat' );

                    if( $file_time > $cache_invalidated_time ){
                        // Send back the cached contents
                        $raw_cache = @file_get_contents($k_cache_file);
                        $pg = is_string($raw_cache) ? json_decode($raw_cache, true) : null;
                        if( is_array($pg) ){
                            if( !empty($pg['redirect_url']) ){
                                if( $pg['redirect_url']===$k_cache_url ){ // corner case
                                    @unlink( $k_cache_file );
                                }
                                else{
                                    header( "Location: ".$pg['redirect_url'], TRUE, 301 );
                                    die();
                                }
                            }
                            else{
                                $html = isset( $pg['cached_html_b64'] )
                                    ? (string)base64_decode( (string)$pg['cached_html_b64'], true )
                                    : (string)($pg['cached_html'] ?? '');
                                $mime_type = (string)($pg['mime_type'] ?? 'Content-Type: text/html; charset=utf-8');
                                $res_404 = !empty($pg['res_404']);
                                if( strlen(trim($html)) ){
                                    if( $res_404 ){
                                        header('HTTP/1.1 404 Not Found');
                                        header('Status: 404 Not Found');
                                    }

                                    header( $mime_type );
                                    echo $html;
                                    //echo 'Cached copy: ' . k_timer_stop();
                                    flush();

                                    // Check if time for the periodic purging of stale pages in cache
                                    if( K_CACHE_PURGE_INTERVAL ){
                                        $cache_purge_interval = K_CACHE_PURGE_INTERVAL * 60 * 60;
                                        $max_cache_age = K_MAX_CACHE_AGE * 60 * 60;
                                        $cache_purged_time = @filemtime( $k_cache_dir . 'cache_purge.dat' ); //last purge
                                        $cur_time = time();

                                        if( $cur_time - $cache_purged_time > $cache_purge_interval ){
                                            // Mark the cache as purged
                                            $file = $k_cache_dir . 'cache_purge.dat';
                                            if( file_exists($file) ) @unlink( $file );
                                            @fclose( @fopen($file, 'a') );

                                            // delete all stale files
                                            $dir = @opendir( $k_cache_dir );
                                            if( $dir ){
                                                while( $file = readdir($dir) ){
                                                    if( $file == '.' || $file == '..' ) continue;
                                                    $file = $k_cache_dir . $file;
                                                    $file_time = @filemtime( $file );
                                                    if( $file_time < $cache_invalidated_time || ($cur_time - $file_time > $max_cache_age) ){
                                                        @unlink( $file );
                                                    }
                                                }
                                                closedir( $dir );
                                            }

                                        }
                                    }

                                    die();
                                }
                            }
                        }
                    }
                    else{
                        // Delete the stale cached copy
                        @unlink( $k_cache_file );
                    }
                }
            }
        }
    }
    if( !defined('K_HTML4_SELFCLOSING_TAGS') ) define( 'K_HTML4_SELFCLOSING_TAGS', 0 );

    if( version_compare( '8.5.0', PHP_VERSION, '>' ) ) {
        die( 'You are using PHP version '. PHP_VERSION .' but the CMS requires at least 8.5.0' );
    }

    // Refuse to run on IIS
    $web_server = strtolower( (string)($_SERVER['SERVER_SOFTWARE'] ?? '') );
    if( (strpos($web_server, 'microsoft')!==false) && (strpos($web_server, 'iis')!==false) ){
        die( 'Microsoft-IIS Web Server not supported by CMS' );
    }

    if( !defined('K_DB_TABLES_PREFIX') ) define( 'K_DB_TABLES_PREFIX', '' );
    if( !defined('K_TBL_TEMPLATES') ) define( 'K_TBL_TEMPLATES', K_DB_TABLES_PREFIX . 'couch_templates' );
    if( !defined('K_TBL_FIELDS') ) define( 'K_TBL_FIELDS', K_DB_TABLES_PREFIX . 'couch_fields' );
    if( !defined('K_TBL_PAGES') ) define( 'K_TBL_PAGES', K_DB_TABLES_PREFIX . 'couch_pages' );
    if( !defined('K_TBL_FOLDERS') ) define( 'K_TBL_FOLDERS', K_DB_TABLES_PREFIX . 'couch_folders' );
    if( !defined('K_TBL_USERS') ) define( 'K_TBL_USERS', K_DB_TABLES_PREFIX . 'couch_users' );
    if( !defined('K_TBL_USER_LEVELS') ) define( 'K_TBL_USER_LEVELS', K_DB_TABLES_PREFIX . 'couch_levels' );
    if( !defined('K_TBL_SETTINGS') ) define( 'K_TBL_SETTINGS', K_DB_TABLES_PREFIX . 'couch_settings' );
    if( !defined('K_TBL_DATA_TEXT') ) define( 'K_TBL_DATA_TEXT', K_DB_TABLES_PREFIX . 'couch_data_text' );
    if( !defined('K_TBL_DATA_NUMERIC') ) define( 'K_TBL_DATA_NUMERIC', K_DB_TABLES_PREFIX . 'couch_data_numeric' );
    if( !defined('K_TBL_FULLTEXT') ) define( 'K_TBL_FULLTEXT', K_DB_TABLES_PREFIX . 'couch_fulltext' );
    if( !defined('K_TBL_COMMENTS') ) define( 'K_TBL_COMMENTS', K_DB_TABLES_PREFIX . 'couch_comments' );
    if( !defined('K_TBL_RELATIONS') ) define( 'K_TBL_RELATIONS', K_DB_TABLES_PREFIX . 'couch_relations' );
    if( !defined('K_TBL_ATTACHMENTS') ) define( 'K_TBL_ATTACHMENTS', K_DB_TABLES_PREFIX . 'couch_attachments' );
    if( !defined('K_TBL_SUB_TEMPLATES') ) define( 'K_TBL_SUB_TEMPLATES', K_DB_TABLES_PREFIX . 'couch_sub_templates' );
    if( !class_exists('KDB', false) ){
        class_alias( \CouchCMS\Storage\Sqlite\LegacyDatabaseBridge::class, 'KDB' );
    }

    if ( !defined('K_SITE_DIR') ) define( 'K_SITE_DIR', dirname( K_COUCH_DIR ) . '/' );

    //unset($_SERVER['DOCUMENT_ROOT']); //testing
    if ( !defined('K_SITE_URL') ){
        $url = 'http';
        if( K_HTTPS ){
            $url .= 's';
        }
        $url .= '://';
        $port = '';
        if( $_SERVER['SERVER_PORT']!='80' && $_SERVER['SERVER_PORT']!='443' ){
            $port = ':' . $_SERVER['SERVER_PORT'];
        }

        // find sub-domain
        $subdomain = '';
        if( !isset($_SERVER['DOCUMENT_ROOT']) ){
            unset( $subdomain );
        }
        else{
            $path = str_replace( '\\', '/', $_SERVER['DOCUMENT_ROOT'] );
            if( $path[strlen($path)-1]=='/' ){
                $path = substr( $path, 0, strlen($path)-1);
            }

            // subdomain = K_SITE_DIR - DOCUMENT_ROOT
            // Assumption is that K_SITE_DIR will be below DOCUMENT_ROOT. This fails in NFS.
            if( strpos(K_SITE_DIR, $path) === 0 ){
                $subdomain = substr( K_SITE_DIR, strlen($path) );
            }
            else{
                unset( $subdomain );
            }
        }

        if( !isset($subdomain) ){
            // try the alternative method of finding sub-domain
            if( $_SERVER['SCRIPT_NAME'] ){
                if( strpos($_SERVER['SCRIPT_NAME'], '.')!==false ){
                    $path = dirname( $_SERVER['SCRIPT_NAME'] );
                }
                else{
                    $path = $_SERVER['SCRIPT_NAME'];
                }
                $path = str_replace( '\\', '/', trim($path) );
                if( $path[strlen($path)-1]=='/' ){
                    $path = substr( $path, 0, strlen($path)-1);
                }

                $path2 = str_replace( '\\', '/', realpath('./') );
                if( $path2[strlen($path2)-1]=='/' ){
                    $path2 = substr( $path2, 0, strlen($path2)-1);
                }

                if( $path ){
                    $path2 = str_replace( $path, '', $path2 );
                }

                //$path2 should be equivalent to DOCUMENT_ROOT here
                if( strpos(K_SITE_DIR, $path2) === 0 ){
                    $subdomain = substr( K_SITE_DIR, strlen($path2) );
                }
            }
        }

        if( !isset($subdomain) ){
            die( 'Please define your website\'s URL in config.php' );
        }

        $url .= $k_safe_host;
        $k_port_check = (string)($_SERVER['SERVER_PORT'] ?? '80');
        if( strpos($k_safe_host, ':')===false && $k_port_check!='80' && $k_port_check!='443' ) $url .= $port;
        $url .= $subdomain;

        define( 'K_SITE_URL', $url );
        define( 'K_SITE_URL_IS_EXPLICIT', false );
    }
    else{
        define( 'K_SITE_URL_IS_EXPLICIT', true );
    }

    // Dreamhost PHP-CGI problem
    if( strpos($_SERVER['SCRIPT_FILENAME'], 'php.cgi') !== false ){
        $_SERVER['SCRIPT_FILENAME'] = $_SERVER['PATH_TRANSLATED'];
    }
    if( strpos($_SERVER['SCRIPT_NAME'], 'php.cgi') !== false ){ //unused in Couch
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
    }

    if ( !defined('K_ADMIN_URL') ) define( 'K_ADMIN_URL', K_SITE_URL . basename(K_COUCH_DIR). '/' );
    if ( !defined('K_ADMIN_PAGE') ) define( 'K_ADMIN_PAGE', '' );
    if ( !defined('K_GMT_OFFSET') ) define( 'K_GMT_OFFSET', +5.5 );
    define( 'K_SYSTEM_THEME_DIR', K_COUCH_DIR . 'theme/_system/' );
    define( 'K_SYSTEM_THEME_URL', K_ADMIN_URL . 'theme/_system/' );

    require_once( K_COUCH_DIR.'functions.php' );
    $FUNCS = new KFuncs();

    // Language file
    global $t;
    $t = array();
    require_once( K_COUCH_DIR.'lang/EN.php' );
    $FUNCS->_t = $t;
    if( K_ADMIN_LANG != 'EN' && file_exists(K_COUCH_DIR . 'lang/' . K_ADMIN_LANG . '.php') ){
        $t = array();
        require_once( K_COUCH_DIR . 'lang/' . K_ADMIN_LANG . '.php' );
        $FUNCS->_t = array_merge( $FUNCS->_t, $t );
    }
    unset( $t );

    $__GET = $_GET; // save a pristine copy of $_GET before sanitizing the values
    // No markup comes in through a link: every tag in the query string is turned into text, so that a crafted
    // link cannot place formatting, links or images of its author's choice in a page that shows a parameter.
    $_GET = $FUNCS->sanitize_deep( $_GET, 'none' );

    $sqlitePath = defined('K_SQLITE_PATH') ? (string)K_SQLITE_PATH : (dirname(K_COUCH_DIR) . '/storage/database/couch.sqlite');
    $DB = new \CouchCMS\Storage\Sqlite\LegacyDatabaseBridge( $sqlitePath );
    if( !$DB->connect() ){
        error_log('CouchCMS database connection failed');
        http_response_code(503);
        die( '<h1>Service temporarily unavailable</h1>' );
    }

    // get Couch's version
    $_rs = array();
    try{
        if( $DB->is_table_exists(K_TBL_SETTINGS) ){
            $_rs = $DB->raw_select( "SELECT k_key, k_value FROM ".K_TBL_SETTINGS." WHERE k_key='k_couch_version' OR k_key='k_sqlite_schema_rev'", 'k_key' );
        }
    }
    catch( Exception $e ){ $_rs = array(); }
    if( isset($_rs['k_couch_version']['k_value']) ){
        $_ver = $_rs['k_couch_version']['k_value'];
        // Revision of the SQLite schema itself (indexes etc.), independent of the Couch version number.
        $_rev = (int)( $_rs['k_sqlite_schema_rev']['k_value'] ?? 0 );
        if( version_compare(K_COUCH_VERSION, $_ver, ">") || $_rev < K_SQLITE_SCHEMA_REV ){ // Upgrade required
            require_once( K_COUCH_DIR.'upgrade.php' );
        }
    }
    else{
        // Prevent anonymous web takeover on uninitialized databases
        $k_can_install = (PHP_SAPI === 'cli')
            || (defined('K_ALLOW_WEB_INSTALL') && K_ALLOW_WEB_INSTALL)
            || (defined('K_INSTALL_TOKEN') && K_INSTALL_TOKEN !== '' && isset($_GET['install_token']) && hash_equals((string)K_INSTALL_TOKEN, (string)$_GET['install_token']));
        if( !$k_can_install ){
            http_response_code(503);
            die( '<h1>CMS installation is locked</h1><p>Enable K_ALLOW_WEB_INSTALL or provide a valid install token in config.php.</p>' );
        }
        // Couch not yet installed or is the database corrupt?
        // Invoke installation routine and it will fail if any table already exists (i.e. database corrupt)
        define( 'K_INSTALLATION_IN_PROGRESS', 1 );
        require_once( K_COUCH_DIR.'install.php' );
        die();
    }

    require_once( K_COUCH_DIR.'auth/auth.php' );

    // set paths for uploaded images
    global $Config;

    if( defined('K_UPLOAD_DIR') ){
        $k_upload_dir = K_UPLOAD_DIR;
        $k_upload_dir = trim( $k_upload_dir, "/\\" );
        $k_upload_dir = str_replace( '\\', '/', $k_upload_dir );
        $Config['UserFilesPath'] = $k_upload_dir . '/';

        //real path
        $site_dir = K_SITE_DIR;
        $Config['UserFilesAbsolutePath'] = $site_dir . $k_upload_dir . '/';

        $Config['k_append_url'] = K_SITE_URL;

    }
    else{
        $Config['UserFilesPath'] = 'uploads' . '/';

        $couch_dir = K_COUCH_DIR;
        $Config['UserFilesAbsolutePath'] = $couch_dir . 'uploads' . '/';

        $Config['k_append_url'] = K_ADMIN_URL;
    }

    if( !defined('K_PRETTY_URLS') ) define( 'K_PRETTY_URLS', 0 );
    if( !defined('K_EXTRACT_EXIF_DATA') ) define( 'K_EXTRACT_EXIF_DATA', 0 );
    define( 'K_MASQUERADE_ON', (K_PRETTY_URLS && extension_loaded('curl')) );

    // full boot of core
    require_once( K_COUCH_DIR.'page.php' );
    require_once( K_COUCH_DIR.'tags.php' );
    require_once( K_COUCH_DIR.'route.php' );

    $TAGS = new KTags();
    $CTX = new KContext();
    require_once( K_COUCH_DIR.'twig-bridge.php' ); // templates written in Twig
    $PAGE; // Current page being handled

    // addons to 1.3
    define( 'K_ADDONS_DIR',  K_COUCH_DIR . 'addons/' );
    require_once( K_ADDONS_DIR . 'nicedit/nicedit.php' );
    require_once( K_ADDONS_DIR . 'repeatable/repeatable.php' );
    require_once( K_ADDONS_DIR . 'relation/relation.php' );
    require_once( K_ADDONS_DIR . 'cart/session.php' );
    require_once( K_ADDONS_DIR . 'data-bound-form/data-bound-form.php' );

    // addons to 2.0
    require_once( K_ADDONS_DIR . 'recaptcha/recaptcha.php' );
    if ( defined('K_USE_ALTERNATIVE_MTA') && K_USE_ALTERNATIVE_MTA ){
        require_once( K_ADDONS_DIR . 'phpmailer/phpmailer.php' );
    }
    require_once( K_COUCH_DIR.'addons/mosaic/mosaic.php' );

    // Current user's authentication info
    $AUTH = new KAuth( );

    require_once( K_SYSTEM_THEME_DIR . 'register.php' );
    if( defined('K_ADMIN_THEME') ){
        $k_admin_theme = trim( K_ADMIN_THEME, " /\\" );

        if( $k_admin_theme ){
            if( !KFuncs::is_title_clean($k_admin_theme) ){
                die( "K_ADMIN_THEME setting in config.php contains invalid characters" );
            }
            if( is_dir(K_COUCH_DIR . 'theme/' . $k_admin_theme) ){
                define( 'K_THEME_NAME', $k_admin_theme );
                define( 'K_THEME_DIR', K_COUCH_DIR . 'theme/' . $k_admin_theme . '/' );
                define( 'K_THEME_URL', K_ADMIN_URL . 'theme/' . $k_admin_theme . '/' );
            }
        }
    }
    if( !defined('K_THEME_NAME') ) define( 'K_THEME_NAME', '' );
    if( !defined('K_THEME_DIR') ) define( 'K_THEME_DIR', '' );
    if( !defined('K_THEME_URL') ) define( 'K_THEME_URL', '' );

    // include custom functions/addons if any
    if( file_exists(K_ADDONS_DIR . 'kfunctions.php') ){
        include_once( K_ADDONS_DIR . 'kfunctions.php' );
    }
    if( file_exists(K_SITE_DIR . 'kfunctions.php') ){
        include_once( K_SITE_DIR . 'kfunctions.php' );
    }
    if( K_THEME_DIR && file_exists(K_THEME_DIR . 'kfunctions.php') ){
        include_once( K_THEME_DIR . 'kfunctions.php' );
    }
    if( K_THEME_DIR && file_exists(K_THEME_DIR . 'icons.php') ){ // translated icon names used by theme
        global $t;
        $t = array();
        include_once( K_THEME_DIR . 'icons.php' );
        $FUNCS->_ti =  array_filter( array_map("trim", $t) );
        unset( $t );
    }

    // initialize theming (for the admin panel we'll defer this till the current route is selected)
    if( !defined('K_ADMIN') ){
        $FUNCS->init_render();
    }

    // Wire automatic sync between KWebpage mutations and Hybrid Filesystem + SQLite indexes
    if( class_exists(\CouchCMS\Storage\Filesystem\LegacyPageSyncBridge::class) ){
        $k_content_dir = defined('K_CONTENT_DIR') ? (string)K_CONTENT_DIR : (dirname(K_COUCH_DIR) . '/content/');
        $k_sync_bridge = new \CouchCMS\Storage\Filesystem\LegacyPageSyncBridge(
            new \CouchCMS\Storage\Filesystem\ContentSyncService(
                new \CouchCMS\Storage\Filesystem\ContentFileStore( $k_content_dir ),
                new \CouchCMS\Storage\Sqlite\SqliteIndexRepository( $DB->connection() ),
            ),
        );
        // The content/ tree and its index are a projection of the legacy tables. A failure while
        // writing the projection must never abort (and thereby roll back) the page save itself;
        // it is logged and can be repaired later with the CLI rebuild/sync commands.
        $FUNCS->add_event_listener( 'page_saved', static function( $page, $errors ) use ( $k_sync_bridge ){
            if( !$errors && is_object($page) ){
                try{
                    $k_sync_bridge->onPageSaved( $page );
                }
                catch( \Throwable $e ){
                    error_log( 'CouchCMS: content sync failed for page ' . (int)($page->id ?? 0) . ': ' . $e->getMessage() );
                }
            }
        } );
        // The default page of a template is created by KWebpage itself while it loads (no 'page_saved'
        // follows), so it has to be projected from here. Pages created through save() arrive with
        // id -1 and are handled by 'page_saved' above.
        $FUNCS->add_event_listener( 'page_inserted', static function( $page_id, $title, $is_clone, $page ) use ( $k_sync_bridge ){
            if( !is_object($page) || !is_null($page->id ?? null) ){ return; }
            try{
                $pg = new KWebpage( $page->tpl_id, (int)$page_id );
                if( !$pg->error ){
                    $k_sync_bridge->onPageSaved( $pg );
                }
            }
            catch( \Throwable $e ){
                error_log( 'CouchCMS: content sync failed for new default page ' . (int)$page_id . ': ' . $e->getMessage() );
            }
        } );
        $FUNCS->add_event_listener( 'page_deleted', static function( $page ) use ( $k_sync_bridge ){
            if( is_object($page) ){
                try{
                    $k_sync_bridge->onPageDeleted( $page );
                }
                catch( \Throwable $e ){
                    error_log( 'CouchCMS: content sync failed while deleting page ' . (int)($page->id ?? 0) . ': ' . $e->getMessage() );
                }
            }
        } );
    }

    // All addons loaded at this point
    $FUNCS->dispatch_event( 'init' );
