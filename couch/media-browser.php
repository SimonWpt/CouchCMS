<?php

    ob_start();
    define( 'K_ADMIN', 1 );

    if ( !defined('K_COUCH_DIR') ) define( 'K_COUCH_DIR', str_replace( '\\', '/', dirname(__FILE__) . '/' ) );
    require_once( K_COUCH_DIR . 'header.php' );

    global $AUTH, $FUNCS, $Config;

    $AUTH->check_access( K_ACCESS_LEVEL_ADMIN );
    \CouchCMS\Security\SecurityHeaders::emitAdminNoCache();
    // (this page is shown in an iframe by the admin-panel: the headers sent by header.php allow same-origin framing)

    $uploadsRoot = (string)$Config['UserFilesAbsolutePath'];
    $uploadsUrl  = (string)$Config['k_append_url'] . (string)$Config['UserFilesPath'];

    // upload size is limited by php.ini (upload_max_filesize / post_max_size)
    $controller = new \CouchCMS\Admin\MediaManagerController( $uploadsRoot, $uploadsUrl );
    $maxUploadBytes = $controller->maxFileSizeBytes();
    $maxUploadLabel = $controller->maxFileSizeLabel(); // e.g. "8 MB"
    $tooLargeMsg = 'The upload is larger than this server accepts' . ( $maxUploadLabel !== '' ? ' (limit: ' . $maxUploadLabel . ' per file)' : '' ) . '.';

    $isAjaxRequest = ( strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest' ) || ( isset($_POST['ajax']) && $_POST['ajax'] === '1' );
    $sendJson = static function( array $payload, int $status = 200 ): never {
        while( ob_get_level() > 0 ){ ob_end_clean(); }
        http_response_code( $status );
        header( 'Content-Type: application/json; charset=' . K_CHARSET );
        echo json_encode( $payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE );
        exit;
    };

    // A request body larger than post_max_size is thrown away by PHP altogether: no fields, no files, no nonce.
    // Nothing can be (or is) done with such a request other than to report what happened.
    $postDiscarded = \CouchCMS\Admin\MediaManagerController::isPostBodyDiscarded(
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), (int)($_SERVER['CONTENT_LENGTH'] ?? 0), $_POST, $_FILES
    );
    if( $postDiscarded && $isAjaxRequest ){
        $sendJson( array('ok' => false, 'error' => $tooLargeMsg), 413 );
    }

    $rawType = isset($_REQUEST['type']) ? (string)$_REQUEST['type'] : (isset($_REQUEST['Type']) ? (string)$_REQUEST['Type'] : 'file');
    $type = $controller->normalizeType( $rawType );

    $dirParam = isset($_REQUEST['dir']) ? (string)$_REQUEST['dir'] : '';
    if( str_starts_with($dirParam, $type . '/') ){
        $dirParam = substr( $dirParam, strlen($type) + 1 );
    }
    elseif( $dirParam === $type ){
        $dirParam = '';
    }

    $fieldId = preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string)($_REQUEST['KField'] ?? ($_REQUEST['field'] ?? '')) );
    $mode    = ( isset($_REQUEST['mode']) && $_REQUEST['mode'] === 'quill' ) ? 'quill' : 'field';
    $nonce   = (string)($_REQUEST['nonce'] ?? '');

    if( $_SERVER['REQUEST_METHOD'] === 'POST' && !$postDiscarded ){
        if( !isset($_POST['nonce']) || !is_string($_POST['nonce']) || $_POST['nonce'] === '' ){
            // the token has to come with the posted data itself (the one in the URL does not count)
            if( $isAjaxRequest ){ $sendJson( array('ok' => false, 'error' => 'Security token missing. Please reload and try again.'), 403 ); }
            if( ob_get_level() > 0 ){ ob_end_clean(); }
            http_response_code( 403 );
            die( 'Security token missing. Please reload and try again.' );
        }
        $FUNCS->validate_nonce( 'media_manager', $_POST['nonce'] );
    }
    elseif( $nonce !== '' ){
        $FUNCS->validate_nonce( 'media_manager', $nonce );
    }
    else{
        $nonce = $FUNCS->create_nonce( 'media_manager' );
    }

    $flashError   = '';
    $flashSuccess = '';

    if( $postDiscarded ){
        $flashError = $tooLargeMsg;
    }
    elseif( $_SERVER['REQUEST_METHOD'] === 'POST' ){
        $action = (string)($_POST['action'] ?? '');
        $isAjax = $isAjaxRequest;
        try{
            if( $action === 'upload' ){
                if( !isset($_FILES['media_file']) || !is_array($_FILES['media_file']) || is_array($_FILES['media_file']['name'] ?? null) ){
                    throw new \InvalidArgumentException( 'No file was uploaded.' );
                }
                $stored = $controller->storeUploadedFile( $type, $dirParam, $_FILES['media_file'], true );
                if( $isAjax ){
                    $sendJson( array('ok' => true, 'file' => $stored) );
                }
                $flashSuccess = 'Uploaded: ' . $stored['name'];
            }
            elseif( $action === 'mkdir' ){
                $newFolder = (string)($_POST['folder_name'] ?? '');
                $created = $controller->createFolder( $type, $dirParam, $newFolder );
                $dirParam = $created;
                $flashSuccess = 'Folder created.';
            }
            elseif( $action === 'delete' ){
                $relPath = (string)($_POST['file_path'] ?? '');
                $controller->deleteFile( $type, $relPath );
                $flashSuccess = 'File deleted.';
            }
            elseif( $action === 'rmdir' ){
                $folderToDelete = (string)($_POST['folder_path'] ?? '');
                $parentFolderAfterDelete = $controller->deleteFolder( $type, $folderToDelete );
                if( $dirParam === $folderToDelete || str_starts_with($dirParam, $folderToDelete . '/') ){
                    $dirParam = $parentFolderAfterDelete;
                }
                $flashSuccess = 'Folder deleted.';
            }
            elseif( $action === 'move' ){
                $relPath = (string)($_POST['file_path'] ?? '');
                $targetFolder = (string)($_POST['target_folder'] ?? '');
                $moved = $controller->moveFile( $type, $relPath, $targetFolder );
                if( $isAjax ){
                    $sendJson( array('ok' => true, 'file' => $moved) );
                }
                $flashSuccess = 'Moved: ' . $moved['name'];
            }
            elseif( $isAjax ){
                throw new \InvalidArgumentException( 'Unknown action.' );
            }
        }
        catch( \Throwable $e ){
            if( $isAjax ){
                $sendJson( array('ok' => false, 'error' => $e->getMessage()), 400 );
            }
            $flashError = $e->getMessage();
        }
    }

    $listing = $controller->listDirectory( $type, $dirParam );
    $allFolders = $controller->listAllFolders( $type );
    $currentFolder = $listing['folder'];
    $csrfNonce = $FUNCS->create_nonce( 'media_manager' );

    $buildUrl = static function( string $folder ) use ( $type, $fieldId, $mode, $csrfNonce ): string {
        return K_ADMIN_URL . 'media-browser.php?' . http_build_query( array(
            'type'   => $type,
            'dir'    => $folder,
            'KField' => $fieldId,
            'mode'   => $mode,
            'nonce'  => $csrfNonce,
        ) );
    };

    $h = static fn( string $val ): string => htmlspecialchars( $val, ENT_QUOTES, K_CHARSET );

    ob_end_flush();
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>CouchCMS Media Manager (<?php echo $h(ucfirst($type)); ?>)</title>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; font-size: 13px; color: #222; background: #f5f7f9; height: 100vh; display: flex; flex-direction: column; }
    .mm-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; padding: 10px 14px; background: #fff; border-bottom: 1px solid #d9e0e7; }
    .mm-crumb { display: flex; align-items: center; flex-wrap: wrap; gap: 4px; }
    .mm-crumb a { color: #2b6cb0; text-decoration: none; font-weight: 600; }
    .mm-crumb a:hover { text-decoration: underline; }
    .mm-target-badge { margin-left: 8px; padding: 2px 7px; border-radius: 999px; background: #edf2f7; color: #475569; font-size: 11px; font-weight: 600; }
    .mm-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .mm-actions form { display: inline-flex; gap: 6px; align-items: center; margin: 0; }
    .mm-btn { padding: 5px 10px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; cursor: pointer; font-size: 12px; font-weight: 600; color: #1e293b; }
    .mm-btn-primary { background: #2b6cb0; border-color: #2b6cb0; color: #fff; }
    .mm-btn-danger { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
    .mm-btn-xs { padding: 2px 6px; font-size: 11px; line-height: 1.2; }
    .mm-input { padding: 5px 8px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 12px; min-width: 0; }
    .mm-msg { margin: 10px 14px 0; padding: 8px 12px; border-radius: 4px; font-size: 12px; }
    .mm-err { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
    .mm-ok { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
    .mm-layout { display: flex; flex: 1; min-height: 0; }
    .mm-sidebar { width: 230px; flex-shrink: 0; background: #fff; border-right: 1px solid #d9e0e7; display: flex; flex-direction: column; padding: 12px; overflow-y: auto; }
    .mm-sidebar-title { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: #64748b; font-weight: 700; margin: 0 0 8px; }
    .mm-mkdir-form { display: flex; gap: 4px; margin-bottom: 12px; }
    .mm-mkdir-form .mm-input { flex: 1; }
    .mm-tree { list-style: none; margin: 0; padding: 0; }
    .mm-tree-item { display: flex; align-items: center; justify-content: space-between; gap: 4px; border-radius: 4px; margin-bottom: 2px; }
    .mm-tree-link { flex: 1; display: flex; align-items: center; gap: 6px; padding: 5px 8px; text-decoration: none; color: #1e293b; border-radius: 4px; font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .mm-tree-link:hover { background: #f1f5f9; }
    .mm-tree-link.active { background: #ebf4ff; color: #1d4ed8; font-weight: 600; }
    .mm-tree-link.is-drop-target { background: #dbeafe; outline: 2px dashed #2b6cb0; color: #1d4ed8; }
    .mm-tree-del { margin: 0; flex-shrink: 0; opacity: 0.65; }
    .mm-tree-del:hover { opacity: 1; }
    .mm-main { flex: 1; overflow-y: auto; transition: background-color .15s, box-shadow .15s; }
    .mm-main.is-dragover { background: #ebf4ff; box-shadow: inset 0 0 0 2px #2b6cb0; }
    .mm-dropzone { margin: 12px 14px 0; padding: 14px 16px; border: 2px dashed #cbd5e1; border-radius: 6px; background: #fff; text-align: center; color: #475569; font-size: 12px; cursor: pointer; transition: border-color .15s, background-color .15s; }
    .mm-dropzone:hover, .mm-main.is-dragover .mm-dropzone { border-color: #2b6cb0; background: #f8fbff; color: #1d4ed8; }
    .mm-drop-status { margin: 8px 14px 0; padding: 8px 12px; border-radius: 4px; font-size: 12px; display: none; }
    .mm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; padding: 14px; }
    .mm-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px; display: flex; flex-direction: column; justify-content: space-between; transition: border-color .15s, opacity .15s; }
    .mm-card[draggable="true"] { cursor: grab; }
    .mm-card.is-dragging { opacity: 0.45; cursor: grabbing; }
    .mm-card.is-drop-target { border-color: #2b6cb0; background: #ebf4ff; box-shadow: 0 0 0 2px #93c5fd; }
    .mm-card:hover { border-color: #2b6cb0; }
    .mm-file-locked { opacity: 0.7; background: #f8fafc; }
    .mm-file-locked .mm-thumb { cursor: default; }
    .mm-thumb { height: 96px; display: flex; align-items: center; justify-content: center; background: #f8fafc; border-radius: 4px; overflow: hidden; cursor: pointer; margin-bottom: 6px; }
    .mm-thumb img { max-width: 100%; max-height: 100%; object-fit: contain; }
    .mm-name { font-size: 12px; font-weight: 600; word-break: break-all; margin-bottom: 4px; }
    .mm-meta { font-size: 11px; color: #64748b; display: flex; justify-content: space-between; align-items: center; }
    .mm-folder-link { display: flex; flex-direction: column; align-items: center; justify-content: center; height: 110px; text-decoration: none; color: #1e293b; font-weight: 600; }
    .mm-empty { padding: 36px; text-align: center; color: #64748b; }
    @media (max-width: 640px) { .mm-layout { flex-direction: column; } .mm-sidebar { width: 100%; border-right: 0; border-bottom: 1px solid #d9e0e7; max-height: 200px; } }
</style>
</head>
<body>
<div class="mm-bar">
    <div class="mm-crumb">
        <a href="<?php echo $h($buildUrl('')); ?>"><?php echo $h($type); ?></a>
        <?php
            if( $currentFolder !== '' ){
                $acc = '';
                foreach( explode('/', $currentFolder) as $seg ){
                    $acc = $acc === '' ? $seg : $acc . '/' . $seg;
                    echo ' / <a href="' . $h($buildUrl($acc)) . '">' . $h($seg) . '</a>';
                }
            }
        ?>
        <span class="mm-target-badge">Folder: /<?php echo $h($currentFolder); ?></span>
    </div>
    <div class="mm-actions">
        <form method="post" action="<?php echo $h($buildUrl($currentFolder)); ?>" enctype="multipart/form-data">
            <input type="hidden" name="nonce" value="<?php echo $h($csrfNonce); ?>">
            <input type="hidden" name="action" value="upload">
            <input class="mm-input" type="file" name="media_file" required>
            <button class="mm-btn mm-btn-primary" type="submit">Upload to /<?php echo $h($currentFolder); ?></button>
        </form>
    </div>
</div>

<?php if( $flashError !== '' ): ?>
    <div class="mm-msg mm-err"><?php echo $h($flashError); ?></div>
<?php elseif( $flashSuccess !== '' ): ?>
    <div class="mm-msg mm-ok"><?php echo $h($flashSuccess); ?></div>
<?php endif; ?>

<div class="mm-layout">
    <aside class="mm-sidebar">
        <div class="mm-sidebar-title">Folders</div>
        <form class="mm-mkdir-form" method="post" action="<?php echo $h($buildUrl($currentFolder)); ?>">
            <input type="hidden" name="nonce" value="<?php echo $h($csrfNonce); ?>">
            <input type="hidden" name="action" value="mkdir">
            <input class="mm-input" type="text" name="folder_name" placeholder="New subfolder..." required>
            <button class="mm-btn" type="submit">+ Create</button>
        </form>

        <ul class="mm-tree">
            <li class="mm-tree-item">
                <a class="mm-tree-link mm-folder-drop<?php echo $currentFolder === '' ? ' active' : ''; ?>" data-folder-path="" href="<?php echo $h($buildUrl('')); ?>">
                    <span>&#128193;</span>
                    <span>/ (Root)</span>
                </a>
            </li>
            <?php foreach( $allFolders as $treeFolder ):
                $depth = substr_count($treeFolder, '/');
                $parts = explode('/', $treeFolder);
                $folderLabel = end($parts);
                $padPx = 8 + ($depth * 14);
            ?>
                <li class="mm-tree-item">
                    <a class="mm-tree-link mm-folder-drop<?php echo $currentFolder === $treeFolder ? ' active' : ''; ?>" data-folder-path="<?php echo $h($treeFolder); ?>" style="padding-left: <?php echo $padPx; ?>px;" href="<?php echo $h($buildUrl($treeFolder)); ?>" title="<?php echo $h($treeFolder); ?>">
                        <span>&#128193;</span>
                        <span><?php echo $h((string)$folderLabel); ?></span>
                    </a>
                    <form class="mm-tree-del mm-confirm" method="post" action="<?php echo $h($buildUrl($currentFolder)); ?>" data-confirm="<?php echo $h('Delete empty folder ' . $treeFolder . '?'); ?>">
                        <input type="hidden" name="nonce" value="<?php echo $h($csrfNonce); ?>">
                        <input type="hidden" name="action" value="rmdir">
                        <input type="hidden" name="folder_path" value="<?php echo $h($treeFolder); ?>">
                        <button type="submit" class="mm-btn mm-btn-danger mm-btn-xs" title="Delete empty folder">&times;</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    </aside>

    <main class="mm-main" id="mmDropArea">
        <div class="mm-dropzone" id="mmDropzone" title="Click or drag &amp; drop files here">
            Drag &amp; drop files here to upload to <strong>/<?php echo $h($currentFolder); ?></strong>, or click here to choose files
            <?php if( $maxUploadLabel !== '' ): ?>(max. <?php echo $h($maxUploadLabel); ?> per file)<?php endif; ?>

        </div>
        <div class="mm-drop-status" id="mmDropStatus"></div>
<?php if( empty($listing['folders']) && empty($listing['files']) ): ?>
    <div class="mm-empty">
        <?php if( $currentFolder === '' ): ?>
            No media files yet. Create a folder on the left or upload a file above.
        <?php else: ?>
            Folder <strong>/<?php echo $h($currentFolder); ?></strong> is empty. Upload a file above into this folder or create a subfolder on the left.
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="mm-grid">
        <?php if( $currentFolder !== '' ):
            $parentParts = explode('/', $currentFolder);
            array_pop($parentParts);
            $parentFolder = implode('/', $parentParts);
        ?>
            <div class="mm-card mm-folder-drop" data-folder-path="<?php echo $h($parentFolder); ?>">
                <a class="mm-folder-link" draggable="false" href="<?php echo $h($buildUrl($parentFolder)); ?>">
                    <span style="font-size:28px;">&#8593;</span>
                    <span>.. (Up)</span>
                </a>
            </div>
        <?php endif; ?>

        <?php foreach( $listing['folders'] as $sub ):
            $nextPath = $currentFolder === '' ? $sub : $currentFolder . '/' . $sub;
        ?>
            <div class="mm-card mm-folder-drop" data-folder-path="<?php echo $h($nextPath); ?>">
                <a class="mm-folder-link" draggable="false" href="<?php echo $h($buildUrl($nextPath)); ?>">
                    <span style="font-size:28px;">&#128193;</span>
                    <span><?php echo $h($sub); ?></span>
                </a>
            </div>
        <?php endforeach; ?>

        <?php foreach( $listing['files'] as $file ): ?>
            <?php if( $file['selectable'] ): ?>
            <div class="mm-card mm-file-card" draggable="true" data-file-path="<?php echo $h($file['relativePath']); ?>">
                <div class="mm-thumb mm-select" data-url="<?php echo $h($file['url']); ?>" title="Click to select, drag onto a folder to move">
                    <?php if( $file['isImage'] ): ?>
                        <img src="<?php echo $h($file['url']); ?>" alt="<?php echo $h($file['name']); ?>" loading="lazy" draggable="false">
                    <?php else: ?>
                        <span style="font-size:26px;">&#128196;</span>
                    <?php endif; ?>
                </div>
            <?php else: ?>
            <div class="mm-card mm-file-locked" title="This type of file is not permitted here: it can only be deleted">
                <div class="mm-thumb">
                    <span style="font-size:26px;">&#128683;</span>
                </div>
            <?php endif; ?>
                <div class="mm-name"><?php echo $h($file['name']); ?></div>
                <div class="mm-meta">
                    <span><?php echo $h((string)max(1, (int)round($file['size'] / 1024))); ?> KB</span>
                    <div style="display:flex;gap:4px;">
                        <?php if( $file['selectable'] ): ?>
                        <button type="button" class="mm-btn mm-btn-primary mm-select" data-url="<?php echo $h($file['url']); ?>">Select</button>
                        <?php endif; ?>
                        <form class="mm-confirm" method="post" action="<?php echo $h($buildUrl($currentFolder)); ?>" data-confirm="<?php echo $h('Delete ' . $file['name'] . '?'); ?>">
                            <input type="hidden" name="nonce" value="<?php echo $h($csrfNonce); ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="file_path" value="<?php echo $h($file['relativePath']); ?>">
                            <button type="submit" class="mm-btn mm-btn-danger" title="Delete">&times;</button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
    </main>
</div>

<script>
<?php $jsFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR; ?>
function selectMedia(url) {
    var fieldId = <?php echo json_encode($fieldId, $jsFlags); ?>;
    var mode = <?php echo json_encode($mode, $jsFlags); ?>;
    try {
        if (window.parent && window.parent !== window) {
            if (mode !== 'quill' && fieldId && typeof window.parent.k_browse_result === 'function') {
                window.parent.k_browse_result(fieldId, url);
                return;
            }
            window.parent.postMessage({ type: 'couch_media_selected', fieldId: fieldId, url: url }, window.location.origin);
        }
    } catch (e) {
        console.error(e);
    }
}

// File and folder names never become part of any script: they are carried in data-attributes.
document.querySelectorAll('.mm-select').forEach(function(el) {
    el.addEventListener('click', function() {
        var url = el.getAttribute('data-url');
        if (url) selectMedia(url);
    });
});
document.querySelectorAll('form.mm-confirm').forEach(function(form) {
    form.addEventListener('submit', function(e) {
        if (!window.confirm(form.getAttribute('data-confirm') || 'Are you sure?')) {
            e.preventDefault();
        }
    });
});

(function() {
    var dropArea = document.getElementById('mmDropArea');
    var dropzone = document.getElementById('mmDropzone');
    var dropStatus = document.getElementById('mmDropStatus');
    var uploadUrl = <?php echo json_encode($buildUrl($currentFolder), $jsFlags); ?>;
    var csrfNonce = <?php echo json_encode($csrfNonce, $jsFlags); ?>;
    var maxUploadBytes = <?php echo json_encode($maxUploadLabel !== '' ? $maxUploadBytes : 0, $jsFlags); ?>; // 0: no limit
    var maxUploadLabel = <?php echo json_encode($maxUploadLabel, $jsFlags); ?>;
    var dragDepth = 0;

    if (!dropArea || !dropzone) return;

    function showStatus(msg, isError) {
        dropStatus.style.display = 'block';
        dropStatus.className = 'mm-drop-status ' + (isError ? 'mm-err' : 'mm-ok');
        dropStatus.textContent = msg;
    }

    // POSTs the form data and always resolves to { ok: Boolean, error: String, data: Object }.
    // An answer that is not the expected JSON (e.g. an error page of the web-server
    // for a request it refused) is reported as what it is and not as a 'network error'.
    async function postAction(fd) {
        var resp;
        try {
            resp = await fetch(uploadUrl, {
                method: 'POST',
                body: fd,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            });
        } catch (err) {
            return { ok: false, error: 'Network error (the server could not be reached or closed the connection)' };
        }

        var data = null;
        try {
            data = JSON.parse(await resp.text());
        } catch (err) {}

        if (data && data.ok && resp.ok) {
            return { ok: true, data: data };
        }
        if (data && data.error) {
            return { ok: false, error: String(data.error) };
        }
        if (resp.status === 413) {
            return { ok: false, error: 'Too large for this server' + (maxUploadLabel ? ' (limit: ' + maxUploadLabel + ' per file)' : '') };
        }
        return { ok: false, error: 'Unexpected answer from the server (HTTP ' + resp.status + ')' };
    }

    async function uploadFilesList(fileList) {
        var files = Array.prototype.slice.call(fileList || []);
        if (!files.length) return;

        var uploaded = 0;
        var errors = [];
        for (var i = 0; i < files.length; i++) {
            if (maxUploadBytes > 0 && files[i].size > maxUploadBytes) {
                errors.push(files[i].name + ': larger than the ' + maxUploadLabel + ' this server accepts');
                continue;
            }

            showStatus('Uploading ' + (i + 1) + ' of ' + files.length + ': ' + files[i].name + '...', false);
            var fd = new FormData();
            fd.append('nonce', csrfNonce);
            fd.append('action', 'upload');
            fd.append('ajax', '1');
            fd.append('media_file', files[i]);

            var res = await postAction(fd);
            if (res.ok) {
                uploaded++;
            } else {
                errors.push(files[i].name + ': ' + res.error);
            }
        }

        if (errors.length) {
            showStatus((uploaded ? 'Uploaded ' + uploaded + ' file(s). ' : '') + 'Errors: ' + errors.join(' | '), true);
            if (uploaded > 0) {
                setTimeout(function() { window.location.href = uploadUrl; }, 4000);
            }
        } else {
            showStatus('Uploaded ' + uploaded + ' file(s). Refreshing...', false);
            window.location.href = uploadUrl;
        }
    }

    window.addEventListener('dragover', function(e) { e.preventDefault(); });
    window.addEventListener('drop', function(e) { e.preventDefault(); });

    dropArea.addEventListener('dragenter', function(e) {
        if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1) {
            e.preventDefault();
            dragDepth++;
            dropArea.classList.add('is-dragover');
        }
    });

    dropArea.addEventListener('dragover', function(e) {
        if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
        }
    });

    dropArea.addEventListener('dragleave', function() {
        dragDepth = Math.max(0, dragDepth - 1);
        if (dragDepth === 0) {
            dropArea.classList.remove('is-dragover');
        }
    });

    dropArea.addEventListener('drop', function(e) {
        e.preventDefault();
        dragDepth = 0;
        dropArea.classList.remove('is-dragover');
        if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
            uploadFilesList(e.dataTransfer.files);
        }
    });

    dropzone.addEventListener('click', function() {
        var picker = document.createElement('input');
        picker.type = 'file';
        picker.multiple = true;
        picker.addEventListener('change', function() {
            if (picker.files && picker.files.length) {
                uploadFilesList(picker.files);
            }
        });
        picker.click();
    });

    // Internal drag-and-drop: move file cards onto sidebar or grid folders
    var MEDIA_MIME = 'application/x-couch-media-file';
    var draggedFilePath = '';

    document.querySelectorAll('.mm-file-card').forEach(function(card) {
        card.addEventListener('dragstart', function(e) {
            var filePath = card.getAttribute('data-file-path') || '';
            if (!filePath || !e.dataTransfer) return;
            draggedFilePath = filePath;
            e.dataTransfer.setData(MEDIA_MIME, filePath);
            e.dataTransfer.setData('text/plain', filePath);
            e.dataTransfer.effectAllowed = 'move';
            card.classList.add('is-dragging');
        });
        card.addEventListener('dragend', function() {
            draggedFilePath = '';
            card.classList.remove('is-dragging');
            document.querySelectorAll('.is-drop-target').forEach(function(el) {
                el.classList.remove('is-drop-target');
            });
        });
    });

    function hasMediaDrag(e) {
        if (draggedFilePath !== '') return true;
        var types = e.dataTransfer ? e.dataTransfer.types : null;
        return !!types && Array.prototype.indexOf.call(types, MEDIA_MIME) !== -1;
    }

    async function moveFileToFolder(filePath, targetFolder) {
        showStatus('Moving ' + filePath + ' to /' + targetFolder + '...', false);
        var fd = new FormData();
        fd.append('nonce', csrfNonce);
        fd.append('action', 'move');
        fd.append('ajax', '1');
        fd.append('file_path', filePath);
        fd.append('target_folder', targetFolder);

        var res = await postAction(fd);
        if (!res.ok) {
            showStatus('Move failed: ' + res.error, true);
            return;
        }
        window.location.href = uploadUrl;
    }

    document.querySelectorAll('.mm-folder-drop').forEach(function(targetEl) {
        targetEl.addEventListener('dragenter', function(e) {
            if (!hasMediaDrag(e)) return;
            e.preventDefault();
            e.stopPropagation();
            targetEl.classList.add('is-drop-target');
        });
        targetEl.addEventListener('dragover', function(e) {
            if (!hasMediaDrag(e)) return;
            e.preventDefault();
            e.stopPropagation();
            if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
            targetEl.classList.add('is-drop-target');
        });
        targetEl.addEventListener('dragleave', function(e) {
            if (e.relatedTarget && targetEl.contains(e.relatedTarget)) return;
            targetEl.classList.remove('is-drop-target');
        });
        targetEl.addEventListener('drop', function(e) {
            if (!hasMediaDrag(e)) return;
            e.preventDefault();
            e.stopPropagation();
            targetEl.classList.remove('is-drop-target');
            var filePath = (e.dataTransfer && e.dataTransfer.getData(MEDIA_MIME)) || draggedFilePath;
            var targetFolder = targetEl.getAttribute('data-folder-path') || '';
            if (filePath) {
                moveFileToFolder(filePath, targetFolder);
            }
        });
    });
})();
</script>
</body>
</html>
<?php
    if( isset($DB) ){
        // noop cleanup hook
    }
?>
