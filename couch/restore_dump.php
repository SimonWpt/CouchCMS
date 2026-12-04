<?php

    ob_start();
    define( 'K_ADMIN', 1 );

    if ( !defined('K_COUCH_DIR') ) define( 'K_COUCH_DIR', str_replace( '\\', '/', dirname(realpath(__FILE__) ).'/') );
    require_once( K_COUCH_DIR.'header.php' );

    $AUTH->check_access( K_ACCESS_LEVEL_SUPER_ADMIN, 1 );

    $dumpFile = K_COUCH_DIR . 'snapshot.json';
    $nonce = (string)($_GET['nonce'] ?? '');
    $FUNCS->validate_nonce( 'restore_dump_0_0', $nonce );

    if( !is_file($dumpFile) ){
        die( '<h3>No snapshot.json file found to restore. Use bin/couch dump:import instead.</h3>' );
    }

    $raw = file_get_contents( $dumpFile );
    if( $raw === false ){
        die( '<h3>Unable to read snapshot file.</h3>' );
    }

    $decoded = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
    if( !is_array($decoded) || !is_array($decoded['tables'] ?? null) ){
        die( '<h3>Invalid snapshot JSON format.</h3>' );
    }

    $DB->restoreTables( $decoded['tables'] );
    die( 'Database snapshot restored cleanly.' );
