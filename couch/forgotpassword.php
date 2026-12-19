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

    ob_start();

    if ( !defined('K_COUCH_DIR') ) define( 'K_COUCH_DIR', str_replace( '\\', '/', dirname(realpath(__FILE__) ).'/') );
    require_once( K_COUCH_DIR.'header.php' );
    \CouchCMS\Security\SecurityHeaders::emitAdminNoCache();
    header( 'Content-Type: text/html; charset='.K_CHARSET );

    $isResetTokenFlow = !empty($_POST['k_confirm_reset']) || (isset($_GET['act'][0]) && $_GET['act'] == 'reset');

    if( !$isResetTokenFlow && $AUTH->user->id != -1 ){
        // if already logged-in and merely visiting forgot-password landing page, redirect to home
        header("Location: ".rawurldecode(K_SITE_URL));
        die;
    }

    $msg = "";
    $msg_class = 'notice';
    $showonlymsg = 0;
    if( !empty($_POST['k_submit']) ){
        $FUNCS->validate_nonce( 'forgot_password' );
        $rs = request_confirmation();
        if( $FUNCS->is_error($rs) ){
            $msg = $rs->err_msg;
            $msg_class = 'error';
        }
        else{
            // Generic response prevents account enumeration
            $msg = $FUNCS->t( 'reset_req_email_confirm' );
            $showonlymsg = 1;
        }
    }
    elseif( !empty($_POST['k_confirm_reset']) ){
        $FUNCS->validate_nonce( 'forgot_password_confirm' );
        $tokenData = (string)($_POST['key'] ?? '');
        $rs = reset_password( $tokenData, (string)($_POST['k_new_password'] ?? ''), (string)($_POST['k_new_password_confirm'] ?? '') );
        if( $FUNCS->is_error($rs) ){
            // Keep rendering the form with validation feedback if the token itself is still valid
            $verified = verify_reset_token($tokenData);
            if( !$FUNCS->is_error($verified) ){
                render_reset_confirmation_form($tokenData, is_array($verified) ? $verified : array(), $rs->err_msg);
                die();
            }
            $msg = $rs->err_msg;
            $msg_class = 'error';
        }
        else{
            $loginHref = htmlspecialchars( K_ADMIN_URL . 'login.php', ENT_QUOTES, 'UTF-8' );
            $msg = 'Your password has been updated. <a href="' . $loginHref . '">Log In</a>';
        }
        $showonlymsg = 1;
    }
    elseif( isset($_GET['act'][0]) && $_GET['act'] == 'reset' ){
        $tokenData = (string)($_GET['key'] ?? '');
        $verified = verify_reset_token($tokenData);
        if( $FUNCS->is_error($verified) ){
            $msg = $verified->err_msg;
            $msg_class = 'error';
            $showonlymsg = 1;
        }
        else{
            render_reset_confirmation_form($tokenData, is_array($verified) ? $verified : array());
            die();
        }
    }
    show_form( $msg, $msg_class, $showonlymsg );

    ////////////////////////////////////////////////////////////////////////////
    function request_confirmation(){
        global $FUNCS, $AUTH;

        if( !K_SITE_URL_IS_EXPLICIT ){
            // refuse to send email if site url is not explicitly configured — reset link could be attacker-controlled
            return $FUNCS->raise_error( 'This feature is disabled because K_SITE_URL is not defined in config.php.<br> Please contact site admin. ' );
        }
        $val = $FUNCS->cleanXSS( trim((string)($_POST['k_user_name'] ?? '')) );
        if( $val && is_string( $val ) ){

            $user = $AUTH->reset_key( $val );
            // Silently ignore unknown or disabled accounts to prevent enumeration
            if( $FUNCS->is_error($user) ){
                return;
            }

            // Send confirmation email to the user (30 min TTL)
            $AUTH->send_password_setup_email( $user, 1800, false );
            return;

        }
        else{
            $err_msg = $FUNCS->t( 'submit_error' ); //Please enter your username or email address.
        }
        return $FUNCS->raise_error( $err_msg );
    }

    function verify_reset_token( $raw_data ){
        global $FUNCS, $DB, $AUTH;

        $data = str_replace( ' ', '+', (string)$raw_data );
        $parts = explode( '|', $data );
        if( count($parts) !== 4 ){
            return $FUNCS->raise_error( $FUNCS->t('invalid_key') );
        }
        list( $user, $key, $expiry, $hash ) = $parts;

        if( time() > (int)$expiry ){
            return $FUNCS->raise_error( $FUNCS->t('invalid_key') );
        }

        $expected = $AUTH->get_hash($user, $key, $expiry);
        if( !hash_equals($expected, $data) ){
            return $FUNCS->raise_error( $FUNCS->t('invalid_key') );
        }

        $rs = $DB->select( K_TBL_USERS, array('id', 'name', 'email', 'disabled'), "name='" . $DB->sanitize( $user )."' AND password_reset_key='".$DB->sanitize( $key )."'" );
        if( !count($rs) || !empty($rs[0]['disabled']) ){
            return $FUNCS->raise_error( $FUNCS->t('invalid_key') );
        }

        return $rs[0];
    }

    function reset_password( $raw_data, $new_pwd, $confirm_pwd ){
        global $FUNCS, $DB, $AUTH;

        $verified = verify_reset_token( $raw_data );
        if( $FUNCS->is_error($verified) ){
            return $verified;
        }

        $new_pwd = trim( (string)$new_pwd );
        $confirm_pwd = trim( (string)$confirm_pwd );
        $minLen = defined('K_MIN_PASSWORD_LEN') ? max(8, (int)K_MIN_PASSWORD_LEN) : 8;
        if( strlen($new_pwd) < $minLen ){
            return $FUNCS->raise_error( 'Password must be at least ' . $minLen . ' characters long.' );
        }
        if( $new_pwd !== $confirm_pwd ){
            return $FUNCS->raise_error( 'Passwords do not match.' );
        }

        $id = (int)$verified['id'];
        // same canonical form the login verifies against (see KAuth::normalize_password)
        $hash = $AUTH->hasher->HashPassword( $AUTH->normalize_password($new_pwd) );

        $rs = $DB->update( K_TBL_USERS, array('password'=>$hash, 'password_reset_key'=>''), "id='" . $id . "'" );
        if( $rs==-1 ) die( "ERROR: Unable to update K_TBL_USERS" );

        $AUTH->revoke_user_sessions( $id );
        return true;
    }

    function render_reset_confirmation_form( $tokenData, array $targetUser = array(), string $errMsg = '' ){
        global $FUNCS;
        echo $FUNCS->render( 'reset_password', $tokenData, $targetUser, $errMsg );
    }

    function show_form( $msg, $msg_class, $msgonly=0 ){
        global $FUNCS;

        $html = $FUNCS->render( 'forgot_password', $msg, $msg_class, $msgonly );
        echo $html;
    }
