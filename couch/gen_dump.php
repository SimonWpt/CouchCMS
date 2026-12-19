<?php

    ob_start();

    if ( !defined('K_COUCH_DIR') ) define( 'K_COUCH_DIR', str_replace( '\\', '/', dirname(realpath(__FILE__) ).'/') );
    require_once( K_COUCH_DIR.'header.php' );

    define( 'K_ADMIN', 1 );

    if( $AUTH->user->access_level < K_ACCESS_LEVEL_ADMIN ){
        http_response_code( 403 );
        die( '<h3>Please login as admin.</h3>' );
    }

    $tbls = array(
        K_TBL_TEMPLATES,
        K_TBL_FIELDS,
        K_TBL_PAGES,
        K_TBL_FOLDERS,
        K_TBL_DATA_TEXT,
        K_TBL_DATA_NUMERIC,
        K_TBL_FULLTEXT,
        K_TBL_COMMENTS,
        K_TBL_RELATIONS,
        K_TBL_SUB_TEMPLATES,
        // K_TBL_SETTINGS is deliberately left out (as upstream did): it holds the site's secret keys
        // and the hashed session tokens, which must not end up in a downloadable file.
    );

    // Export safe JSON snapshot (eliminating legacy generated PHP code dumps)
    $payload = array(
        'version'     => K_COUCH_VERSION,
        'exported_at' => gmdate( 'c' ),
        'tables'      => $DB->exportTables( $tbls ),
    );

    ob_end_clean();
    header( 'Expires: Fri, 01 Jan 1990 00:00:00 GMT' );
    header( 'Cache-Control: no-store, no-cache, must-revalidate, private' );
    header( 'Pragma: no-cache' );
    header( 'Content-Type: application/json; charset=UTF-8' );
    header( 'Content-Disposition: attachment; filename="couchcms-snapshot-' . gmdate('Ymd-His') . '.json"' );

    echo json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
    $DB->disconnect();
