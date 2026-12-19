<?php

    if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly
    define( 'K_INLINE_BUILD', '20250122i' );

    class Inline{

        static function load_edit_handler( $params, $node ){
            global $AUTH, $FUNCS, $CTX;
            if( ($AUTH->user->access_level < K_ACCESS_LEVEL_ADMIN) || $CTX->get('k_disable_edit') ) return;

            extract( $FUNCS->get_named_vars(
                array(
                    'skip_ckeditor'=>'0',
                    'no_border'=>'0',
                    'prompt_text'=>'',
                ),
                $params)
            );
            $skip_ckeditor = ( trim($skip_ckeditor)==1 ) ? 1 : 0;
            $no_border = ( trim($no_border)==1 ) ? 1 : 0; // border around contenteditable areas
            $prompt_text = trim( $prompt_text );
            $prompt_text = strlen( $prompt_text ) ? $prompt_text : 'Inline-edit has unsaved changes';

            $js_link = K_ADMIN_URL . 'addons/inline/tinybox2/tinybox.js?ver='.K_INLINE_BUILD;
            $css_link = K_ADMIN_URL . 'addons/inline/tinybox2/style.css?ver='.K_INLINE_BUILD;

            ob_start();
            ?>
            <script type="text/javascript" src="<?php echo $js_link; ?>"></script>
            <link rel="stylesheet" href="<?php echo $css_link; ?>" />
            <?php
            if( !$skip_ckeditor ){
                require_once( K_ADDONS_DIR.'inline/theme/scripts.php' );
            }
            else{
                $CTX->set( 'k_disable_inline_edit', '1', 'global' );
            }
            $html = ob_get_contents();
            ob_end_clean();

            return $html;
        }

        static function no_edit_handler( $params, $node ){
            global $CTX;

            $CTX->set( 'k_disable_edit', '1', 'global' );
        }

        static function inline_handler( $params, $node ){
            global $CTX, $FUNCS, $AUTH;
            if( ($AUTH->user->access_level < K_ACCESS_LEVEL_ADMIN) || $CTX->get('k_disable_edit') ) return;

            extract( $FUNCS->get_named_vars(
                array(
                    'fields'=>'',
                    'link_text'=>'Edit',
                    'prompt_text'=>'',
                    'toolbar'=>'',
                    'custom_toolbar'=>'',
                    'custom_styles'=>'',
                    'class'=>'',
                    'url_only'=>'0', /* for cms:inline_link */
                    'responsive'=>'1', /* for cms:popup_edit */
                    'width'=>'0',      /* -do- */
                    'height'=>'0',     /* -do- */
                    'skip'=>'',
                ),
                $params)
            );

            // sanitize params
            $fields = trim( $fields );
            if( !$fields ){
                die( "ERROR: Tag \"".$node->name."\": no fields specified" );
            }
            $link_text = trim( $link_text ); // can be set to empty
            $prompt_text = trim( $prompt_text );
            $prompt_text = strlen( $prompt_text ) ? str_replace( "'", "\'", $prompt_text ) : 'Please save the inline-edit changes first';
            $toolbar = strtolower( trim($toolbar) );
            if( !in_array($toolbar, array('small', 'basic', 'medium', 'full', 'custom')) ) $toolbar='default';
            $custom_toolbar = trim( $custom_toolbar );
            $custom_styles = trim( $custom_styles );
            $class = trim( $class );
            if( strlen($class) ) $class = ' ' . $class;
            $url_only = ( trim($url_only)==1 ) ? 1 : 0;
            $responsive = ( $node->name=='popup_edit_ex' ) ? 1 : ( (trim($responsive)==0) ? 0 : 1 );
            $width = ( $FUNCS->is_non_zero_natural($width) ) ? intval( $width ) : ( ($responsive && (trim($width)=='full') ) ? "'none'" : 795 );
            $height = ( $FUNCS->is_non_zero_natural($height) ) ? intval( $height ) : ( ($responsive && (trim($height)=='full') ) ? "'none'" : 535 );
            $skip = trim( $skip );

            // get page_id (return if used in context of list_view)
            if( $CTX->get('k_is_page') ){
                $page_id = $CTX->get('k_page_id');
            }
            elseif( $CTX->get('k_is_list_page') ){ // non-clonable template
                $page_id = 0;
            }
            else return; // happens in list_view

            // template_id
            $tpl_id = $CTX->get('k_template_id');

            $obj_id = ( $page_id ) ? $page_id : $tpl_id;
            $nonce = $FUNCS->create_nonce( 'edit_page_' . $obj_id );

            // create link
            $url = K_ADMIN_URL.K_ADMIN_PAGE."?o=inline&q=edit&tpl=".$tpl_id."&p=".$page_id."&nonce=".$nonce."&flist=".urlencode($fields);
            if( $node->name!='inline_link' && strlen($skip) ){ $url = $url . '&skip='.urlencode($skip); }
            if( $responsive ){
                $onclick = "TINY2.box.show({iframe:'".$url."',width:".$width.",height:".$height.",boxid:'k_inline'});";
            }
            else{
                $onclick = "TINY.box.show({iframe:'".$url."',animate:false,width:795,height:535,boxid:'k_inline',modal:1});";
            }
            if( !$CTX->get('k_disable_inline_edit') ){
                $onclick = "TINY.checkDirty('".$prompt_text."');" . $onclick;
            }

            if( $node->name=='inline_link' ){
                $html = ( $url_only ) ? $url : $onclick;
            }
            elseif( $node->name=='inline_edit' ){
                if( $CTX->get('k_disable_inline_edit') ) return;

                $url = $url . '&ajax=1';
                $html = ' data-k-inline="'.$url.'" data-k-toolbar="'.$toolbar.'" contenteditable="true" ';
                if( $toolbar=='custom' ){
                    $custom_toolbar = Inline::_toolbar( $custom_toolbar );
                    $html .= 'data-k-custom-toolbar="' . htmlspecialchars( $custom_toolbar, ENT_QUOTES, K_CHARSET ) . '" ';
                }
                if( strlen($custom_styles) ){
                    list( $custom_style_name, $custom_style_file ) = array_map( "trim", explode( '=', $custom_styles ) );
                    if( strpos($custom_style_file, '://')===false ){
                        $custom_style_file = K_SITE_URL . (( $custom_style_file[0]=='/' ) ? substr($custom_style_file, 1) : $custom_style_file);
                    }
                    $custom_styles = $custom_style_name . ':' . $custom_style_file;
                    $html .= "data-k-custom-styles='$custom_styles' ";
                }
            }
            else{ //popup_edit
                $html = "<a href=\"#\" class=\"k_inline".$class."\" onclick=\"".$onclick."return false;\">".$link_text."</a>";
            }

            return $html;
        }

        // Converts the 'custom_toolbar' parameter (rows separated by '|', buttons by ',') into the
        // JSON definition of a Quill toolbar. The parameter uses the button names of the CKEditor the
        // inline editor was originally built upon: those that have a counterpart in Quill are translated,
        // all others (as well as custom '#' buttons and '-' separators) are dropped.
        static function _toolbar( $str_toolbar ){
            $available_buttons = array(
                'bold'=>'bold',
                'italic'=>'italic',
                'underline'=>'underline',
                'strike'=>'strike',
                'subscript'=>array( 'script'=>'sub' ),
                'superscript'=>array( 'script'=>'super' ),
                'justifyleft'=>array( 'align'=>'' ),
                'justifycenter'=>array( 'align'=>'center' ),
                'justifyright'=>array( 'align'=>'right' ),
                'justifyblock'=>array( 'align'=>'justify' ),
                'numberedlist'=>array( 'list'=>'ordered' ),
                'bulletedlist'=>array( 'list'=>'bullet' ),
                'outdent'=>array( 'indent'=>'-1' ),
                'indent'=>array( 'indent'=>'+1' ),
                'blockquote'=>'blockquote',
                'removeformat'=>'clean',
                'link'=>'link',
                'format'=>array( 'header'=>array(1, 2, 3, 4, false) ),
                'textcolor'=>array( 'color'=>array() ),
                'bgcolor'=>array( 'background'=>array() ),
            );

            $arr_tb = array();
            $arr_toolbars = array_map( "trim", explode( '|', (string)$str_toolbar ) );
            foreach( $arr_toolbars as $toolbar ){
                $arr_buttons = array_map( "trim", explode( ',', $toolbar ) );
                $arr_tmp = array();
                foreach( $arr_buttons as $btn ){
                    $btn = strtolower( $btn );
                    if( array_key_exists($btn, $available_buttons) && !in_array($available_buttons[$btn], $arr_tmp, true) ){
                        $arr_tmp[] = $available_buttons[$btn];
                    }
                }
                if( count($arr_tmp) ) $arr_tb[] = $arr_tmp;
            }

            $json = json_encode( $arr_tb, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP );
            return ( $json===false ) ? '[]' : $json;
        }

        static function register_admin_routes(){
            global $FUNCS, $DB;

            $route = array(
                'name'=>'edit',
                'path'=>'edit',
                'include_file'=>K_ADDONS_DIR.'inline/inline_ex.php',
                'class'=> 'InlineEx',
                'action'=>'edit_action',
                'module'=>'inline', /* owner module of this route */
            );

            $FUNCS->register_route( 'inline', $route );
        }

        // renderable theme functions
        static function register_renderables(){
            global $FUNCS;

            $FUNCS->register_render( 'inline_content_form', array('template_path'=>K_ADDONS_DIR.'inline/theme/') );
        }

    } // end class

    $FUNCS->register_tag( 'load_edit', array('Inline', 'load_edit_handler') );
    $FUNCS->register_tag( 'no_edit', array('Inline', 'no_edit_handler') );
    $FUNCS->register_tag( 'popup_edit', array('Inline', 'inline_handler') );
    $FUNCS->register_tag( 'popup_edit_ex', array('Inline', 'inline_handler') );
    $FUNCS->register_tag( 'inline_edit', array('Inline', 'inline_handler') );
    $FUNCS->register_tag( 'inline_link', array('Inline', 'inline_handler') );
    if( defined('K_ADMIN') ){
        $FUNCS->add_event_listener( 'register_admin_routes',  array('Inline', 'register_admin_routes') );
    }
    $FUNCS->add_event_listener( 'register_renderables',  array('Inline', 'register_renderables') );
