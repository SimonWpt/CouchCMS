<?php

    if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly

    $prefix = defined('K_DB_TABLES_PREFIX') ? (string)K_DB_TABLES_PREFIX : '';
    $DB->installLegacySchema( $prefix );

    $_rs = $DB->update( K_TBL_SETTINGS, array('k_value' => K_COUCH_VERSION), "k_key='k_couch_version'" );
    if( $_rs == -1 ){
        die( "ERROR: Unable to update version number" );
    }

    // remember which revision of the SQLite schema is in place
    $DB->delete( K_TBL_SETTINGS, "k_key='k_sqlite_schema_rev'" );
    $DB->insert( K_TBL_SETTINGS, array('k_key' => 'k_sqlite_schema_rev', 'k_value' => (string)K_SQLITE_SCHEMA_REV) );
