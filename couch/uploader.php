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
    define( 'K_ADMIN', 1 );

    if ( !defined('K_COUCH_DIR') ) define( 'K_COUCH_DIR', str_replace( '\\', '/', dirname(realpath(__FILE__) ).'/') );

    require_once( K_COUCH_DIR.'header.php' );
    header( 'Content-Type: text/html; charset='.K_CHARSET );

    $AUTH->check_access( K_ACCESS_LEVEL_ADMIN, 1 );

    $tpl = ( isset($_GET['tpl']) && $FUNCS->is_non_zero_natural($_GET['tpl']) ) ? (int)$_GET['tpl'] : null;
    if( is_null($tpl) ) die( 'No template specified' );
    $fid = ( isset($_GET['fid']) && $FUNCS->is_non_zero_natural($_GET['fid']) ) ? (int)$_GET['fid'] : -1;
    $cid = ( isset($_GET['cid']) && $FUNCS->is_non_zero_natural($_GET['cid']) ) ? (int)$_GET['cid'] : null;
    $rid = ( isset($_GET['rid']) && $FUNCS->is_non_zero_natural($_GET['rid']) ) ? (int)$_GET['rid'] : null;
    $fn = ( isset($_GET['fn']) ) ? $_GET['fn'] : '/';
    $FUNCS->validate_nonce( 'bulk_upload_'.$tpl.'_'.$fid.'_'.$fn );

    // HTTP headers for no cache etc
    header("Expires: Mon, 26 Jul 1997 05:00:00 GMT");
    header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
    header("Cache-Control: no-store, no-cache, must-revalidate");
    header("Cache-Control: post-check=0, pre-check=0", false);
    header("Pragma: no-cache");

    // Settings
    $targetDir = dirname(K_COUCH_DIR) . '/storage/tmp/plupload';

    $cleanupTargetDir = true; // Remove old files
    $maxFileAge = 5 * 3600; // Temp file age in seconds

    @set_time_limit( 0 );

    // Uncomment this one to fake upload time
    // usleep(5000);

    // Get parameters
    $chunk = isset($_REQUEST["chunk"]) ? intval($_REQUEST["chunk"]) : 0;
    $chunks = isset($_REQUEST["chunks"]) ? intval($_REQUEST["chunks"]) : 0;
    $fileName = isset($_REQUEST["name"]) ? basename((string)$_REQUEST["name"]) : '';

    // Clean the fileName for security reasons
    $fileName = preg_replace('/[^\w\._-]+/', '_', $fileName) ?? 'upload.bin';
    if ($fileName === '' || $fileName === '.' || $fileName === '..') {
        $fileName = 'upload.bin';
    }

    // Make sure the fileName is unique but only if chunking is disabled
    if ($chunks < 2 && file_exists($targetDir . DIRECTORY_SEPARATOR . $fileName)) {
        $ext = strrpos($fileName, '.');
        $fileName_a = substr($fileName, 0, $ext);
        $fileName_b = substr($fileName, $ext);

        $count = 1;
        while (file_exists($targetDir . DIRECTORY_SEPARATOR . $fileName_a . '_' . $count . $fileName_b))
            $count++;

        $fileName = $fileName_a . '_' . $count . $fileName_b;
    }

    $filePath = $targetDir . DIRECTORY_SEPARATOR . $fileName;

    // Create target dir
    if (!file_exists($targetDir)){
        @mkdir( $targetDir, 0750, true );
    }

    // Remove old temp files
    if ($cleanupTargetDir && is_dir($targetDir) && ($dir = opendir($targetDir))) {
        while (($file = readdir($dir)) !== false) {
            $tmpfilePath = $targetDir . DIRECTORY_SEPARATOR . $file;

            // Remove temp file if it is older than the max age and is not the current file
            if (preg_match('/\.part$/', $file) && (filemtime($tmpfilePath) < time() - $maxFileAge) && ($tmpfilePath != "{$filePath}.part")) {
                @unlink($tmpfilePath);
            }
        }

        closedir($dir);
    } else
        die('Failed to open temp directory.');


    // No temp file is to outlive a request that fails. Every error path below ends in die() (also within the
    // included uploader) and PHP does not run 'finally' blocks upon die/exit - a shutdown function, however,
    // always runs. On success the assembled file has been moved to its destination by then.
    $k_tmp_state = new stdClass();
    $k_tmp_state->keep_part = false; // set once a chunk has been stored with more chunks to follow
    $k_tmp_state->assembled = false; // set once all the chunks have been put together as $filePath
    register_shutdown_function( static function() use ( $filePath, $k_tmp_state ): void {
        if( !$k_tmp_state->keep_part && is_file("{$filePath}.part") ){
            @unlink( "{$filePath}.part" );
        }
        if( $k_tmp_state->assembled && is_file($filePath) ){
            @unlink( $filePath );
        }
    });

    // Look for the content type header
    if (isset($_SERVER["HTTP_CONTENT_TYPE"]))
        $contentType = $_SERVER["HTTP_CONTENT_TYPE"];

    if (isset($_SERVER["CONTENT_TYPE"]))
        $contentType = $_SERVER["CONTENT_TYPE"];

    // Handle non multipart uploads older WebKit versions didn't support multipart in HTML5
    if (strpos($contentType, "multipart") !== false) {
        if (isset($_FILES['NewFile']['tmp_name']) && @is_uploaded_file($_FILES['NewFile']['tmp_name'])) {
            // Open temp file
            $out = fopen("{$filePath}.part", $chunk == 0 ? "wb" : "ab");
            if ($out) {
                // Read binary input stream and append it to temp file
                $in = fopen($_FILES['NewFile']['tmp_name'], "rb");

                if ($in) {
                    while ($buff = fread($in, 4096)){
                        fwrite($out, $buff);
                    }
                } else{
                    die('Failed to open input stream.');
                }
                fclose($in);
                fclose($out);
                @unlink($_FILES['NewFile']['tmp_name']);
            } else{
                die('Failed to open output stream.');
            }
        } else{
            die('Failed to move uploaded file.');
        }
    } else {
        // Open temp file
        $out = fopen("{$filePath}.part", $chunk == 0 ? "wb" : "ab");
        if ($out) {
            // Read binary input stream and append it to temp file
            $in = fopen("php://input", "rb");

            if ($in) {
                while ($buff = fread($in, 4096)){
                    fwrite($out, $buff);
                }
            } else{
                die('Failed to open input stream.');
            }

            fclose($in);
            fclose($out);
        } else{
            die('Failed to open output stream.');
        }
    }

    // Check if complete file has been uploaded
    if (!$chunks || $chunk == $chunks - 1) {
        @unlink( $filePath ); // delete any previous tmp file of this name
        // Strip the temp .part suffix off
        @rename("{$filePath}.part", $filePath);

        $k_tmp_state->assembled = true;

        // Time to move the assembled file to the gallery's folder: the media browser's code checks the name,
        // the extension and the content and never leaves the folder for images.
        $fn = trim( implode('/', array_map(array($FUNCS,'get_clean_url'), explode('/', $fn))), '/' );
        try{
            $k_media = new \CouchCMS\Admin\MediaManagerController( (string)$Config['UserFilesAbsolutePath'], (string)$Config['k_append_url'] . (string)$Config['UserFilesPath'] );

            // create destination folder if required
            $k_folder = '';
            foreach( explode('/', $fn) as $k_segment ){
                if( $k_segment !== '' ){
                    $k_folder = $k_media->createFolder( 'image', $k_folder, $k_segment );
                }
            }

            $k_stored = $k_media->storeUploadedFile( 'image', $k_folder, array('name'=>$fileName, 'tmp_name'=>$filePath, 'size'=>(int)@filesize($filePath), 'error'=>UPLOAD_ERR_OK), false );
        }
        catch( \InvalidArgumentException | \RuntimeException $e ){
            die( htmlspecialchars($e->getMessage(), ENT_QUOTES, K_CHARSET) ); // the reason, in the words of the media browser
        }
        $_K_IMAGE = $k_stored['url']; // full url of the uploaded image

        // Move on to create a cloned page using the uploaded image
        $path_parts = $FUNCS->pathinfo( $fileName );
        $res = create_cloned_page( $tpl, $fid, $cid, $rid, $path_parts['filename'], $_K_IMAGE );
        if( $FUNCS->is_error($res) ){
            die( $res->err_msg );
        }

    }
    else{
        // more chunks to follow - the partial file has to stay
        $k_tmp_state->keep_part = true;
    }

    function create_cloned_page( $tpl_id, $fid, $cid, $rid, $page_title, $img_url ){
        global $FUNCS;

        // create a single cloned page
        $pg = new KWebpage( $tpl_id, -1 );

        if( $pg->error ){
            return $FUNCS->raise_error( $pg->err_msg );
        }
        // fill fields
        $f = &$pg->_fields['k_page_title']; // title
        $f->store_posted_changes( $page_title );
        unset( $f );
        $f = &$pg->_fields['k_page_folder_id']; // folder
        $f->store_posted_changes( $fid );
        unset( $f );
        $f = &$pg->_fields['k_publish_date']; // publish date
        $f->store_posted_changes( $FUNCS->get_current_desktop_time() );
        unset( $f );

        // find the image field (set 'required' off for all other fields as we go)
        // also find the relation field if specified
        $find_related = ( $cid && $rid ) ? 1 : 0;
        for( $x=0; $x<count($pg->fields); $x++ ){
            $f = &$pg->fields[$x];
            if( !$f->system ){
                if( $f->k_type=='image' && $f->name=='gg_image' ){
                    $f->store_posted_changes( $img_url );
                }
                // related?
                if( $find_related ){
                    if( $f->id==$rid && $f->k_type=='relation'){
                        $f->store_posted_changes( $cid );
                        $find_related=0;
                    }
                }
            }
            $f->required = 0;
            unset( $f );
        }

        // save
        $errors = $pg->save();
        if( $errors ){
            $sep = '';
            $str_err = '';
            for( $x=0; $x<count($pg->fields); $x++ ){
                $f = &$pg->fields[$x];
                if( $f->err_msg ){
                    $str_err .= $sep . '<b>' . $f->name . ':</b> ' . $f->err_msg;
                    $sep = '<br/>';
                }
            }
            return $FUNCS->raise_error( $str_err );
        }
        $page_id = $pg->id;
        $pg->destroy();
        unset( $pg );
        return $page_id;
    }
