<?php

    if ( !defined('K_ADMIN') ) die(); // cannot be loaded directly

    require_once( K_COUCH_DIR.'base.php' );

    class InlineEx extends KBaseAdmin{

        var $is_inline = 0;
        var $arr_fields = array();
        var $skip_fields = array();

        function edit_action(){
            global $FUNCS, $PAGE, $CTX;

            // validate parameters
            $tpl_id = ( isset($_GET['tpl']) && $FUNCS->is_non_zero_natural($_GET['tpl']) ) ? (int)$_GET['tpl'] : null;
            if( is_null($tpl_id) ) die( 'No template specified' );

            $page_id = ( isset($_GET['p']) && $FUNCS->is_non_zero_natural($_GET['p']) ) ? (int)$_GET['p'] : null;
            $obj_id = ( $page_id ) ? $page_id : $tpl_id;
            $FUNCS->validate_nonce( 'edit_page_' . $obj_id );

            // get fields to render
            $this->arr_fields = array_filter( array_map("trim", explode('|', $_GET['flist'])) );
            if( !count($this->arr_fields) ) die( 'No Fields specified' );

            // get fields to skip
            $this->skip_fields = array_filter( array_map("trim", explode('|', (isset($_GET['skip'])) ? $_GET['skip'] : '')) );

            // inline or popup?
            $this->is_inline = ( isset($_GET['ajax']) && $_GET['ajax']=='1' ) ? 1 : 0; // if called from 'cms:inline_link'

            // resolve page object
            $PAGE = new KWebpage( $tpl_id, $page_id );
            if( $PAGE->error ){
                ob_end_clean();
                die( 'ERROR: ' . $PAGE->err_msg );
            }
            $PAGE->set_context();

            // render
            $html = $this->form_action();
            $html = $FUNCS->render( 'main', $html, 1 /* simple */ );

            // finish output
            $FUNCS->route_fully_rendered = 1;
            return $html;
        }

        function render_form(){
            global $FUNCS, $CTX;

            $CTX->set( 'k_cur_form', $this->form_name, 'global' );

            return $FUNCS->render( 'inline_content_form' );
        }

        function _set_default_fields( &$arr_fields ){
            global $FUNCS, $PAGE;

            // expand field list if required
            if( in_array('*', $this->arr_fields) ){
                $this->arr_fields = array_filter( $this->arr_fields, function($e){return $e !== '*';} );
                $expand_list = 1;
            }
            $this->arr_fields = array_flip( $this->arr_fields );

            for( $x=0; $x<count($PAGE->fields); $x++ ){
                $f = &$PAGE->fields[$x];
                if( $f->deleted || in_array($f->name, $this->skip_fields) ){
                    unset( $f );
                    continue;
                }
                if( array_key_exists( $f->name, $this->arr_fields ) || ($expand_list && !$this->is_inline && !$f->system) ){
                    if( $this->is_inline ){
                        // can have only one field .. complete all processing here

                        // The edited content is expected in 'data'. Never save anything if it is missing
                        // (storing a missing value would wipe out the field).
                        if( ($_SERVER['REQUEST_METHOD'] ?? '')!=='POST' || !isset($_POST['data']) || !is_string($_POST['data']) ){
                            $this->_inline_response( 'No data submitted', 400 );
                        }

                        $data = $_POST['data'];
                        if( $f->k_type=='text' ){
                            $data = $this->_unwrap_paragraphs( $data ); // single-line plain field: no block markup
                        }

                        $f->store_posted_changes( $data );
                        $errors = $PAGE->save();
                        if( !$errors ){
                            $this->invalidate_cache( $PAGE );
                            $this->_inline_response( (string)$f->get_data( 1 ) );
                        }
                        else{
                            // find something meaningful to report
                            $err_msg = trim( (string)$f->err_msg );
                            if( $err_msg==='' ){
                                for( $y=0; $y<count($PAGE->fields); $y++ ){
                                    if( trim((string)$PAGE->fields[$y]->err_msg)!=='' ){
                                        $err_msg = $PAGE->fields[$y]->name . ': ' . trim( (string)$PAGE->fields[$y]->err_msg );
                                        break;
                                    }
                                }
                            }
                            if( $err_msg==='' ){ $err_msg = 'Could not be saved'; }

                            // The status code tells the script that nothing was saved (HTTP 422: content could not be processed)
                            $this->_inline_response( '<font color="red"><i>('.$FUNCS->escape_HTML( strip_tags($err_msg) ).')</i></font>', 422 );
                        }
                    }
                    else{
                        $this->arr_fields[$f->name]=&$f;
                    }
                }
                unset( $f );
            }

            foreach( $this->arr_fields as $k=>$f ){
                if( !is_object($f) ){
                    if( !in_array($k, $this->skip_fields) ){
                        die( 'Field not found: ' . $FUNCS->escape_HTML($k) );
                    }
                }
                else{
                    $f->resolve_dynamic_params();

                    $def = array(
                        'label'=>$f->label,
                        'desc'=>$f->k_desc,
                        'order'=>$f->k_order,
                        'group'=>( array_key_exists($f->k_group, $this->arr_fields) ) ? $f->k_group : '',
                        'class'=>$f->class,
                        'icon'=>'',
                        'no_wrapper'=>0,
                        'skip'=>0,
                        'hide'=>( ($f->system && $f->hidden) || ($f->deleted && $AUTH->user->access_level < K_ACCESS_LEVEL_SUPER_ADMIN) || $f->no_render ) ? 1 : 0,
                        'required'=>$f->required,
                        'content'=>"<cms:render 'form_input' />",
                        'is_compound'=>0,
                        'obj'=>&$f,
                    );
                    $f->pre_render( $def ); // allow field to change settings for itself
                    $def['group'] = ( $f->system ) ? '_system_fields_' : ( (trim($def['group'])=='') ? '_custom_fields_' : $def['group'] );

                    $arr_fields[$f->name] = $def;
                }
                unset( $f );
            }

            return;
        }

        // Outputs the response to an inline (ajax) save and ends the request.
        // Success: status 200 with the saved content of the field. Failure: an error status with a message.
        function _inline_response( $html, $status=200 ){
            while( ob_get_level() > 0 ){ ob_end_clean(); }
            if( !headers_sent() ){
                http_response_code( $status );
                header( 'Content-Type: text/html; charset=' . K_CHARSET );
                header( 'Cache-Control: no-store' );
            }
            echo $html;
            exit;
        }

        // Rich editors wrap everything in paragraphs ("<p>One</p><p>Two</p>").
        // For plain single-line fields that is turned into "One<br>Two".
        function _unwrap_paragraphs( $html ){
            $html = trim( (string)$html );
            if( stripos($html, '<p')===false ) return $html;

            $res = preg_replace( '#</p>\s*<p\b[^>]*>#i', '<br>', $html );
            if( is_string($res) ){ $res = preg_replace( '#</?p\b[^>]*>#i', '', $res ); }
            if( !is_string($res) ) return $html;

            $res = trim( $res );
            if( preg_match('#^(?:<br\s*/?>\s*)*$#i', $res) ){ $res = ''; } // nothing but line-breaks

            return $res;
        }

        function invalidate_cache( $pg ){
            global $FUNCS;

            $FUNCS->invalidate_cache();
            if( property_exists($pg, 'tpl__pb_height') && defined('PB_CACHE_DIR') ){
                KPageBuilder::_remove_from_cache( $pg->id );
            }
        }

        function _setup_form_variables(){
            global $CTX, $PAGE, $FUNCS;

            $FUNCS->add_event_listener( 'pages_form_post_action', function( &$redirect_dest, &$pg ){
                $this->invalidate_cache( $pg );
            });

            $CTX->set( 'k_selected_form_mode', 'edit', 'global' );
            $CTX->set( 'k_selected_masterpage', $PAGE->tpl_name, 'global' );
            $CTX->set( 'k_selected_page_id', $PAGE->id, 'global' );
        }
    } // end class
