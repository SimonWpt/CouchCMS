<?php
if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly

//require_once( K_COUCH_DIR.'addons/cart/cart.php' );
//require_once( K_COUCH_DIR.'addons/inline/inline.php' );
//require_once( K_COUCH_DIR.'addons/extended/extended-folders.php' );
//require_once( K_COUCH_DIR.'addons/extended/extended-comments.php' );
//require_once( K_COUCH_DIR.'addons/extended/extended-users.php' );
//require_once( K_COUCH_DIR.'addons/routes/routes.php' );
//require_once( K_COUCH_DIR.'addons/jcropthumb/jcropthumb.php' );
//require_once( K_COUCH_DIR.'addons/page-builder/page-builder.php' );
//require_once( K_COUCH_DIR.'addons/sub-templates/sub-templates.php' );


/*
 * Richtext editor: change the configuration of single regions
 *
 * The toolbar uses the names of Quill (https://quilljs.com/docs/modules/toolbar), one array per group
 * of buttons. This example gives all regions with class='compact' a small toolbar and less height:
 *
 *     <cms:editable type='richtext' name='intro' label='Intro' class='compact' />
 *
 * Whether a region holds paragraphs or inline markup only is not set here but with the class
 * 'enter-br' or 'single-line' (see UPGRADE.md).

$FUNCS->add_event_listener( 'quill_alter_config', function( &$config, $f ){
    $classes = preg_split( '/\s+/', (string)$f->class, -1, PREG_SPLIT_NO_EMPTY );

    if( in_array('compact', $classes, true) ){
        $config['toolbar'] = array( array('bold', 'italic'), array('link'), array('clean') );
        $config['height'] = 120;
    }
} );
*/


/*
 * Admin panel: group templates under headings of your own in the sidebar
 *
 * Register a heading here and name it as 'parent' of the templates that belong to it:
 *
 *     <cms:template title='History' parent='about-us' icon='people' />

$FUNCS->add_event_listener( 'register_admin_menuitems', function(){
    global $FUNCS;

    $FUNCS->register_admin_menuitem( array('name'=>'about-us', 'title'=>'About us', 'is_header'=>'1', 'weight'=>'0') );
    $FUNCS->register_admin_menuitem( array('name'=>'services', 'title'=>'Services', 'is_header'=>'1', 'weight'=>'0') );
} );
*/
