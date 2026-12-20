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

    if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly
    require_once( K_COUCH_DIR.'auth/PasswordHash.php' );

    define( 'K_MIN_PASSWORD_LEN', 5 );
    define( 'K_ACCESS_LEVEL_SUPER_ADMIN', 10 );
    define( 'K_ACCESS_LEVEL_ADMIN', 7 );
    define( 'K_ACCESS_LEVEL_AUTHENTICATED_SPECIAL', 4 );
    define( 'K_ACCESS_LEVEL_AUTHENTICATED', 2 );
    define( 'K_ACCESS_LEVEL_UNAUTHENTICATED', 0 );

    require_once( K_COUCH_DIR.'auth/user.php' );

    class KAuth{
        var $hasher;
        var $cookie_name;
        var $cookie_path;
        var $cookie_domain;
        var $secret_key;
        var $error = '';
        var $user; //current user

        function __construct( $required_access_level=0, $prompt=1 ){
            global $FUNCS;

            $legacyHasher = new PasswordHash(8, TRUE);
            $modernHasher = new \CouchCMS\Security\PasswordHasher();
            $this->hasher = new class($modernHasher, $legacyHasher) {
                public function __construct(
                    private readonly \CouchCMS\Security\PasswordHasher $modern,
                    private readonly PasswordHash $legacy,
                ) {}

                public function HashPassword(string $password): string
                {
                    return $this->modern->hash($password);
                }

                public function CheckPassword(string $password, string $storedHash): bool
                {
                    return $this->modern->verify(
                        $password,
                        $storedHash,
                        fn (string $pw, string $hash): bool => (bool) $this->legacy->CheckPassword($pw, $hash),
                    );
                }

                public function NeedsRehash(string $storedHash): bool
                {
                    return $this->modern->needsRehash($storedHash);
                }

                public function get_random_bytes(int $count): string
                {
                    return random_bytes(max(1, $count));
                }
            };

            $cookie_path = '/';
            $safe_host = parse_url(K_SITE_URL, PHP_URL_HOST) ?: '';
            if( $safe_host !== '' && (($pos = strpos(K_SITE_URL, $safe_host)) !== false) ){
                $given_site_dir = substr( K_SITE_URL, $pos + strlen($safe_host) );
                if( $given_site_dir !== '' && substr(K_SITE_DIR, -(strlen($given_site_dir))) == $given_site_dir ){
                    $cookie_path = $given_site_dir;
                }
            }
            $this->cookie_name = 'couchcms_'. hash('sha256', K_SITE_URL);
            $this->cookie_path = $cookie_path;
            $this->cookie_domain = '';
            //$this->cookie_domain = preg_replace( '|^www\.(.*)$|', '.\\1', $_SERVER['HTTP_HOST'] ); //for all sub-domains too.

            $this->secret_key = $FUNCS->get_secret_key();

            // get current user, if any
            $this->user = &$this->_authenticate_cookie();
            if( !$this->user ){
                $this->user = new KUser();
            }

            // for backward compatibility .. deprecated now
            if( $required_access_level ){
                $this->check_access( $required_access_level, !$prompt );
            }
        }

        function check_access( $required_access_level=0, $kill=0 ){
            global $FUNCS;

            if( $this->user->access_level < $required_access_level ){
                if( $kill ){
                    ob_end_clean();
                    die();
                }
                else{
                    // if user is authenticated but with insufficient privileges
                    if( $this->user->id != -1 ){
                        $this->show_insufficient_privileges();
                    }
                    else{
                        // prompt for login
                        $url = $FUNCS->get_login_link();
                        $this->redirect( $url );
                    }

                }
            }
        }

        function &_authenticate_cookie(){
            global $DB, $FUNCS;

            if( !empty($_COOKIE[$this->cookie_name]) && is_string($_COOKIE[$this->cookie_name]) ){
                $cookie = trim($_COOKIE[$this->cookie_name]);
                $parts = explode( ':', $cookie );
                if( count($parts) === 4 ){
                    list( $username, $expiry, $token, $hash ) = $parts;
                    $expiryInt = (int)$expiry;
                    if( time() < $expiryInt && $token !== '' ){
                        $expectedCookie = $this->create_cookie($username, $expiryInt, $token);
                        if( hash_equals($expectedCookie, $cookie) ){
                            $user = new KUser( $username );
                            if( $user->id != -1 && !$user->disabled && $this->_is_session_token_valid((int)$user->id, $token) ){
                                return $user;
                            }
                        }
                    }
                }

                // delete invalid cookie
                $this->delete_cookie();
            }
            $null = null;
            return $null;
        }

        function login( $username='', $pwd='', $remember='' ){
            global $DB, $FUNCS;

            if( isset($_POST['k_cookie_test']) && empty($_COOKIE['couchcms_testcookie']) ){
                return $FUNCS->raise_error( $FUNCS->t('prompt_cookies') );
            }

            $now = time();

            $username = strlen( trim((string)$username) ) ? (string)$username : (string)($_POST['k_user_name'] ?? '');
            $pwd = strlen( trim((string)$pwd) ) ? (string)$pwd : (string)($_POST['k_user_pwd'] ?? '');
            $remember = strlen( trim((string)$remember) ) ? (string)$remember : (string)($_POST['k_user_remember'][0] ?? '');

            $username = trim( $username );
            $pwd = trim( $pwd );
            if( strlen($username)>1024 || strlen($pwd)>255 ){ // hack attempt?
                return $FUNCS->raise_error( $FUNCS->t('invalid_credentials') );
            }

            $username = $FUNCS->cleanXSS( $username );
            $remember = ( trim($remember)==='1' ) ? 1 : 0;

            if( empty($username) ){
                return $FUNCS->raise_error( $FUNCS->t('prompt_username') );
            }
            if( empty($pwd) ){
                return $FUNCS->raise_error( $FUNCS->t('prompt_password') );
            }

            // get user from database
            $user = new KUser( $username );
            if( $user->id == -1 ){
                return $FUNCS->raise_error( $FUNCS->t('invalid_credentials') );
            }

            // Exponential backoff lockout after 3 failed login attempts (15s -> up to 900s)
            if( $user->failed_logins >= 3 ){
                $backoff = min(900, (int)(15 * (2 ** min(6, (int)$user->failed_logins - 3))));
                if( $user->last_failed > ($now - $backoff) ){
                    return $FUNCS->raise_error( $FUNCS->t('invalid_credentials') );
                }
            }

            if( $user->disabled ){
                return $FUNCS->raise_error( $FUNCS->t('account_disabled') );
            }

            // check password
            // Every path that stores a password (admin form, front-end registration, installer) hashes the
            // value after it went through the field sanitiser, exactly as upstream always did. Verify against
            // that canonical form first; the raw form is only a fallback for hashes created from unsanitised input.
            $canonical_pwd = $this->normalize_password( $pwd );
            $check = $this->hasher->CheckPassword( $canonical_pwd, $user->password );
            $verified_raw = false;
            if( !$check && $canonical_pwd !== $pwd ){
                $check = $this->hasher->CheckPassword( $pwd, $user->password );
                $verified_raw = (bool)$check;
            }
            if( !$check ){

                // Update user record with last_failed_login time and number of failed attempts
                $sql = "UPDATE ".K_TBL_USERS." SET last_failed='".$now."', failed_logins=failed_logins+1 WHERE id='".(int)$user->id."'";
                $DB->_query( $sql );

                return $FUNCS->raise_error( $FUNCS->t('invalid_credentials') );
            }

            // Transparently upgrade legacy phpass hashes to Argon2id on login (and converge on the canonical form)
            if( $verified_raw || $this->hasher->NeedsRehash($user->password) ){
                $newHash = $this->hasher->HashPassword($canonical_pwd);
                $DB->update( K_TBL_USERS, array('password' => $newHash), "id='".(int)$user->id."'" );
                $user->password = $newHash;
            }

            // All OK .. user can login.
            // reset failed login counter for this user
            if( $user->failed_logins ){
                $sql = "UPDATE ".K_TBL_USERS." SET last_failed='0', failed_logins='0' WHERE id='".(int)$user->id."'";
                $DB->_query( $sql );
            }

            $this->user = &$user;

            // set a revocable access cookie for future visits of this user
            $this->set_cookie( $username, $remember, (int)$user->id );

        }

        // The form in which passwords are hashed and verified: what the field sanitiser makes of the input.
        function normalize_password( $pwd ){
            global $FUNCS;

            return trim( (string)$FUNCS->cleanXSS( trim((string)$pwd) ) );
        }

        function logout( $nonce='' ){
            global $FUNCS;

            $FUNCS->validate_nonce( 'logout'.$this->user->id, $nonce );
            if( !empty($_COOKIE[$this->cookie_name]) && is_string($_COOKIE[$this->cookie_name]) ){
                $parts = explode( ':', trim($_COOKIE[$this->cookie_name]) );
                if( count($parts) === 4 && $this->user->id != -1 ){
                    $this->_revoke_session_token( (int)$this->user->id, $parts[2] );
                }
            }
            $this->delete_cookie();

        }

        function set_cookie( $username, $remember=0, $user_id=0 ){
            global $FUNCS;

            $days_valid = ( $remember ) ? 14 : 1;
            $cookie_expiry = time() + (3600 * 24 * $days_valid);
            if( !$user_id && isset($this->user->id) && $this->user->id != -1 && $this->user->name === $username ){
                $user_id = (int)$this->user->id;
            }
            if( !$user_id ){
                $u = new KUser($username);
                $user_id = (int)$u->id;
            }
            $token = bin2hex(random_bytes(32));
            if( $user_id > 0 ){
                $this->_store_session_token( $user_id, $token, $cookie_expiry );
            }
            $cookie = $this->create_cookie( $username, $cookie_expiry, $token );
            setcookie( $this->cookie_name, $cookie, [
                'expires' => $remember ? $cookie_expiry : 0,
                'path' => $this->cookie_path,
                'secure' => (bool)K_HTTPS,
                'httponly' => true,
                'samesite' => 'Lax',
            ] );
        }

        function create_cookie( $username, $cookie_expiry, $token='' ){
            global $FUNCS;

            $data = $username . ':' . $cookie_expiry . ':' . $token;
            $key = $FUNCS->hash_hmac( $data, $this->secret_key );
            $hash = $FUNCS->hash_hmac( $data, $key );
            return $data . ':' . $hash;
        }

        function delete_cookie(){
            setcookie( $this->cookie_name, '', [
                'expires' => time() - (3600 * 24 * 365),
                'path' => $this->cookie_path,
                'secure' => (bool)K_HTTPS,
                'httponly' => true,
                'samesite' => 'Lax',
            ] );
        }

        function revoke_user_sessions( $user_id ){
            global $FUNCS;
            $FUNCS->delete_setting( 'auth_sessions_' . (int)$user_id );
        }

        function _store_session_token( $user_id, $token, $expiry ){
            global $FUNCS, $DB;
            $setting_key = 'auth_sessions_' . (int)$user_id;

            // The list is read and written under the database's write lock. Without it two logins of the
            // same account at the same moment each write a list without the other's token, and one of
            // the two is logged out again with its next request.
            $DB->begin();
            $raw = $FUNCS->get_setting( $setting_key );
            $sessions = is_string($raw) && $raw !== '' ? json_decode($raw, true) : array();
            if( !is_array($sessions) ) $sessions = array();
            $now = time();
            $sessions = array_filter($sessions, static fn ($exp): bool => (int)$exp > $now);
            $sessions[hash('sha256', $token)] = (int)$expiry;
            if( count($sessions) > 10 ){
                asort($sessions);
                $sessions = array_slice($sessions, -10, null, true);
            }
            $FUNCS->set_setting( $setting_key, json_encode($sessions) );
            $DB->commit();
        }

        function _is_session_token_valid( $user_id, $token ){
            global $FUNCS;
            $raw = $FUNCS->get_setting( 'auth_sessions_' . (int)$user_id );
            if( !is_string($raw) || $raw === '' ) return false;
            $sessions = json_decode($raw, true);
            if( !is_array($sessions) ) return false;
            $tokenHash = hash('sha256', $token);
            return isset($sessions[$tokenHash]) && (int)$sessions[$tokenHash] > time();
        }

        function _revoke_session_token( $user_id, $token ){
            global $FUNCS, $DB;
            $setting_key = 'auth_sessions_' . (int)$user_id;

            $DB->begin(); // see _store_session_token()
            $raw = $FUNCS->get_setting( $setting_key );
            $sessions = ( is_string($raw) && $raw !== '' ) ? json_decode($raw, true) : null;
            if( is_array($sessions) ){
                unset($sessions[hash('sha256', $token)]);
                $FUNCS->set_setting( $setting_key, json_encode($sessions) );
            }
            $DB->commit();
        }

        function redirect( $dest ){
            global $FUNCS, $DB;

            // sanity checks
            $default_dest = ( $this->user->access_level < K_ACCESS_LEVEL_ADMIN ) ? K_SITE_URL : K_ADMIN_URL . K_ADMIN_PAGE;
            $dest = $FUNCS->sanitize_url( $dest, $default_dest, 1  );

            $DB->commit( 1 );

            // The unparsed template is still sitting in the output buffer at this point. Without this it
            // would be sent as the body of the redirect and disclose the template's source to the visitor.
            while( ob_get_level() > 0 ){ ob_end_clean(); }

            header( "Location: ".$dest );
            die();
        }

        function show_login( $res ){
            global $FUNCS;

            ob_end_clean();
            header( 'Content-Type: text/html; charset='.K_CHARSET );
            setcookie( 'couchcms_testcookie', 'CouchCMS test cookie', [
                'expires' => 0,
                'path' => $this->cookie_path,
                'secure' => (bool)K_HTTPS,
                'httponly' => true,
                'samesite' => 'Lax',
            ] );

            $html = $FUNCS->render( 'login', $res );
            echo $html;

            die();
        }

        function show_insufficient_privileges(){
            global $FUNCS;

            ob_end_clean();
            header( 'Content-Type: text/html; charset='.K_CHARSET );

            $html = $FUNCS->render( 'insufficient_privileges' );
            echo $html;

            die();
        }

        // utilty functions shared with 'extended users'
        function reset_key( $username ){
            global $FUNCS, $DB;

            $user = new KUser( $username );

            if( $user->id==-1 ){
                return $FUNCS->raise_error( $FUNCS->t( 'no_such_user' ) );
            }
            if( $user->disabled ){
                return $FUNCS->raise_error( $FUNCS->t( 'account_disabled' ) );
            }

            $id = $user->id;
            $key = $user->password_reset_key;

            if( empty($key) ){
                $key = $FUNCS->generate_key( 32 );
                $rs = $DB->update( K_TBL_USERS, array('password_reset_key'=>$key), "id='" . $DB->sanitize( $id ). "'" );
                if( $rs==-1 ) die( "ERROR: Unable to update K_TBL_USERS" );

                $user->password_reset_key = $key;
            }

            return $user;

        }

        function get_hash( $user, $value, $expiry ){
            global $FUNCS;

            $data = $user . '|' . $value . '|' . $expiry;
            $key = $FUNCS->hash_hmac( $data, $FUNCS->_get_nonce_secret_key() );
            $hash = $FUNCS->hash_hmac( $data, $key );

            return $data . '|' . $hash;
        }

        function send_password_setup_email( $user, int $ttl_seconds = 1800, bool $is_invite = false ){
            global $FUNCS;

            if( !defined('K_SITE_URL_IS_EXPLICIT') || !K_SITE_URL_IS_EXPLICIT ){
                return $FUNCS->raise_error( 'This feature is disabled because K_SITE_URL is not defined in config.php.<br> Please contact site admin. ' );
            }

            if( empty($user->email) ){
                return false;
            }

            $key = $user->password_reset_key;
            if( empty($key) ){
                $refreshed = $this->reset_key( $user->name );
                if( $FUNCS->is_error($refreshed) ){
                    return $refreshed;
                }
                $key = $refreshed->password_reset_key;
            }

            $signed = $this->get_hash( $user->name, $key, time() + $ttl_seconds );
            $setup_link = K_ADMIN_URL . 'forgotpassword.php?act=reset&key=' . urlencode( $signed );

            if( $is_invite ){
                $subject = isset($FUNCS->_t['invite_email_subject']) ? $FUNCS->t('invite_email_subject') : 'Your account has been created';
                $intro = isset($FUNCS->_t['invite_email_msg_0']) ? $FUNCS->t('invite_email_msg_0') : 'An account has been created for you at the following site';
                $cta = isset($FUNCS->_t['invite_email_msg_1']) ? $FUNCS->t('invite_email_msg_1') : 'Please set your password using the following single-use link:';
            }
            else{
                $subject = $FUNCS->t( 'reset_req_email_subject' );
                $intro = $FUNCS->t( 'reset_req_email_msg_0' );
                $cta = $FUNCS->t( 'reset_req_email_msg_1' );
            }

            $msg = $intro . ": \r\n";
            $msg .= K_SITE_URL . "\r\n";
            $msg .= $FUNCS->t( 'user_name' ) . ': ' . $user->name . "\r\n\r\n";
            $msg .= $cta . "\r\n";
            $msg .= $setup_link . "\r\n";

            $headers = array();
            $headers['MIME-Version'] = '1.0';
            $headers['Content-Type'] = 'text/plain; charset=' . K_CHARSET;

            return $FUNCS->send_mail( K_EMAIL_FROM, $user->email, $subject, $msg, $headers );
        }
    }
