<?php

    if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly

    ob_end_clean();

    if( defined('K_ADMIN') ){
        $dest = K_SITE_URL;
        header( "Location: " . $dest );
        die();
    }

    require_once( K_COUCH_DIR.'header.php' );
    require_once( K_COUCH_DIR.'page.php' );
    require_once( K_COUCH_DIR.'tags.php' );

    $TAGS = new KTags();
    $CTX = new KContext();

    function k_install( $name, $pwd, $email ){
        global $CTX, $DB, $FUNCS;
        $err = '';

        try{
            $prefix = defined('K_DB_TABLES_PREFIX') ? (string)K_DB_TABLES_PREFIX : '';
            $DB->installLegacySchema( $prefix );

            // vendor/ cannot ship a .htaccess of its own (normally written by Composer, see bin/protect-vendor.php)
            if( !\CouchCMS\Security\DirectoryGuard::denyWebAccess( dirname(__DIR__) . '/vendor' ) ){
                error_log( 'CouchCMS: could not write vendor/.htaccess - deny web access to vendor/ in the web server configuration' );
            }

            $existingUsers = $DB->raw_select_rows( "SELECT COUNT(*) FROM " . K_TBL_USERS );
            if( isset($existingUsers[0][0]) && (int)$existingUsers[0][0] > 0 ){
                $CTX->set( 'k_install_error', 'CouchCMS is already installed in this SQLite database.' );
                return;
            }

            $hashedPwd = new \CouchCMS\Security\PasswordHasher()->hash( (string)$pwd );
            $creationTime = $FUNCS->get_current_desktop_time();

            $DB->begin();
            $DB->insert( K_TBL_SETTINGS, array(
                'k_key'   => 'k_couch_version',
                'k_value' => K_COUCH_VERSION,
            ) );
            $DB->insert( K_TBL_USERS, array(
                'name'              => (string)$name,
                'title'             => (string)$name,
                'password'          => $hashedPwd,
                'email'             => (string)$email,
                'activation_key'    => '',
                'password_reset_key'=> '',
                'registration_date' => $creationTime,
                'access_level'      => 10,
                'disabled'          => 0,
                'system'            => 1,
                'last_failed'       => 0,
                'failed_logins'     => 0,
            ) );
            $DB->commit();

            $FUNCS->dispatch_event( 'install_complete' );
        }
        catch( \Throwable $e ){
            $DB->rollback();
            $err = htmlspecialchars( $e->getMessage(), ENT_QUOTES, K_CHARSET );
        }

        $CTX->set( 'k_install_error', $err );
    }

    $FUNCS->register_tag( 'k_run_install', static function( $params, $node ){
        global $CTX;
        k_install( $CTX->get('frm_name'), $CTX->get('frm_password'), $CTX->get('frm_email') );
        return '';
    }, 1 );

    $themeUrl = htmlspecialchars( K_SYSTEM_THEME_URL, ENT_QUOTES, K_CHARSET );
    $adminLoginUrl = htmlspecialchars( K_ADMIN_URL . K_ADMIN_PAGE, ENT_QUOTES, K_CHARSET );

    ob_start();
    ?>
    <?php echo $FUNCS->login_header(); ?>
    <div class="panel-heading simple-heading">CouchCMS</div>
    <cms:form name="frm_login" class="simple-form" action="" method="post" anchor="0" onSubmit="this.k_install.disabled=true; return true;">
        <cms:if k_success >
            <cms:k_run_install />

            <cms:if k_install_error >
                <div class="alert alert-error alert-icon">
                    <svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#circle-x"></use></svg>
                    <h2>Installation failed!</h2>
                    <cms:show k_install_error />
                </div>
            <cms:else />
                <div class="alert alert-success alert-icon">
                    <svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#check"></use></svg>
                    <h2>Installation successful!</h2>
                    Please <a href="<?php echo $adminLoginUrl; ?>">log in</a> using the information you provided.
                </div>
            </cms:if>
        <cms:else />
            <cms:if k_error >
                <div class="alert alert-error alert-icon">
                    <svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#circle-x"></use></svg>
                    <cms:each k_error >
                        <cms:show item /><br/>
                    </cms:each>
                </div>
            <cms:else />
                <div class="alert alert-notice alert-icon">
                    <svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#warning"></use></svg>
                    Installation required
                </div>
            </cms:if>

            <div class="field prepend">
                <cms:input type="text" id="k_user_name" name="name" maxlength="40"
                    required="1" validator='title_ready|min_len=4'
                    validator_msg='title_ready=Only lowercase characters, numerals, hyphen and underscore permitted'
                    autofocus="autofocus" class="text" placeholder="Super-Admin Username" 'required="required"' value=""/>
                <svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#person"></use></svg>
            </div>

            <div class="field prepend">
                <cms:input type="text" id="k_user_email" name="email" required='1' validator='email'
                    class="text" placeholder="Email Address" 'required="required"' value=""/>
                <svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#envelope-closed"></use></svg>
            </div>

            <div class="field prepend">
                <cms:input type="password" id="k_user_pwd" name="password" required="1" validator='min_len=5'
                    autocorrect="off" autocapitalize="off" spellcheck="false" class="password" placeholder="Password" 'required="required"' value="" />
                <svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#lock-locked"></use></svg>
            </div>

            <div class="field prepend">
                <cms:input type="password" id="k_user_pwd_repeat" name="repeat_password" required="1" validator='matches_field=password'
                    autocorrect="off" autocapitalize="off" spellcheck="false" class="password" placeholder="Repeat Password" 'required="required"' value="" />
                <svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#lock-locked"></use></svg>
            </div>

            <div class="simple-btns">
                <button class="btn btn-primary" name="k_install" type="submit"><svg class="i"><use xlink:href="<?php echo $themeUrl; ?>assets/open-iconic.svg#check"></use></svg>Install</button>
            </div>
        </cms:if>
    </cms:form>

    <?php echo $FUNCS->login_footer(); ?>
    <?php
    $html = ob_get_contents();
    ob_end_clean();

    if( !defined('K_THEME_NAME') ) define( 'K_THEME_NAME', '' );
    $parser = new KParser( $html );
    echo $parser->get_HTML();
    die();
