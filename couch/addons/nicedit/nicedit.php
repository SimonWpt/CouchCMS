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

    class Nicedit extends KUserDefinedField{
        var $buttons = '';
        var $maxheight = '';

        static function handle_params( $params ){
            global $FUNCS, $AUTH;
            if( $AUTH->user->access_level < K_ACCESS_LEVEL_SUPER_ADMIN ) return;

            $attr = $FUNCS->get_named_vars(
                array(
                    'buttons'=>'',
                    'maxheight'=>'0',
                  ),
                $params
            );
            $attr['maxheight'] = $FUNCS->is_non_zero_natural( $attr['maxheight'] ) ? intval( $attr['maxheight'] ) : 0;
            $attr['buttons'] = trim( $attr['buttons'] );
            $available_buttons = array(
                'bold'=>'bold',
                'italic'=>'italic',
                'underline'=>'underline',
                'left'=>'left',
                'center'=>'center',
                'right'=>'right',
                'justify'=>'justify',
                'ol'=>'ol',
                'ul'=>'ul',
                'subscript'=>'subscript',
                'superscript'=>'superscript',
                'strikethrough'=>'strikethrough',
                'removeformat'=>'removeformat',
                'indent'=>'indent',
                'outdent'=>'outdent',
                'hr'=>'hr',
                'fontsize'=>'fontSize',
                'fontfamily'=>'fontFamily',
                'fontformat'=>'fontFormat',
                'link'=>'link',
                'unlink'=>'unlink',
                'forecolor'=>'forecolor',
                'bgcolor'=>'bgcolor',
                'image'=>'image',
                'source'=>'xhtml',
            );
            $arr_buttons = array_map( "trim", explode( ',', $attr['buttons'] ) );
            $arr_tmp = array();
            foreach( $arr_buttons as $btn ){
                if( array_key_exists( strtolower($btn), $available_buttons ) ){
                    $arr_tmp[] = $available_buttons[strtolower($btn)];
                }
            }
            if( count($arr_tmp) ){
                $buttons=$sep='';
                foreach( $arr_tmp as $btn ){
                    $buttons .= $sep."'".$btn."'";
                    $sep=',';
                }
                $attr['buttons'] = "[".$buttons."]";
            }
            else{
                $attr['buttons']="['bold','italic','underline','ol','ul','link','unlink','image','removeformat','xhtml']"; // default set of buttons
            }

            return $attr;
        }

        // Posted data
        function store_posted_changes( $post_val ){
            global $FUNCS;
            if( $this->deleted || $this->k_inactive ) return; // no need to store

            if( is_null($this->orig_data) ) $this->orig_data = $this->data;
            if( $this->trust_mode==0 ){
                // if value submitted from front-end form, input is untrusted and so only a limited subset of HTML tags will be allowed
                $allowed_tags = '<a><br><p><strong><b><em><i><u><s><sub><sup><blockquote><pre><code><ul><ol><li><del>';
                $this->data = trim( $FUNCS->cleanXSS(strip_tags($post_val, $allowed_tags), 1) );
            }
            else{
                $this->data = $FUNCS->cleanXSS( $post_val );
            }
            $this->modified = ( strcmp( $this->orig_data, $this->data )==0 ) ? false : true; // values unchanged
        }

        function is_empty(){
            $data = trim( $this->get_data() );
            return ( strlen($data) ) ? false : true;
        }

        // The region is edited with the richtext editor (Quill). NicEdit itself, a script of 2010, is gone;
        // its buttons are mapped to the corresponding ones of the richtext toolbar.
        function _render( $input_name, $input_id, $extra1='', $dynamic_insertion=0 ){
            $map = array(
                'bold'=>'bold', 'italic'=>'italic', 'underline'=>'underline', 'strikethrough'=>'strike',
                'subscript'=>'subscript', 'superscript'=>'superscript',
                'forecolor'=>'textcolor', 'bgcolor'=>'bgcolor', 'fontformat'=>'format',
                'ol'=>'numberedlist', 'ul'=>'bulletedlist', 'outdent'=>'outdent', 'indent'=>'indent',
                'left'=>'justifyleft', 'center'=>'justifycenter', 'right'=>'justifyright', 'justify'=>'justifyblock',
                'link'=>'link', 'image'=>'image',
                'removeformat'=>'removeformat',
                // no counterpart: 'unlink' (the link button removes a link, too), 'hr', 'fontsize', 'fontfamily', 'xhtml'
            );
            $groups = array(
                array( 'format' ),
                array( 'bold', 'italic', 'underline', 'strike', 'subscript', 'superscript', 'textcolor', 'bgcolor' ),
                array( 'numberedlist', 'bulletedlist', 'outdent', 'indent' ),
                array( 'justifyleft', 'justifycenter', 'justifyright', 'justifyblock' ),
                array( 'link', 'image' ),
                array( 'removeformat' ),
            );

            // $this->buttons holds the list the way NicEdit took it: ['bold','italic',...]
            $wanted = array();
            if( preg_match_all("/'([a-zA-Z]+)'/", (string)$this->buttons, $matches) ){
                foreach( $matches[1] as $btn ){
                    $btn = strtolower( $btn );
                    if( isset($map[$btn]) ) $wanted[$map[$btn]] = 1;
                }
            }

            $toolbar = array();
            foreach( $groups as $group ){
                $buttons = array_values( array_filter($group, function($btn) use($wanted){ return isset($wanted[$btn]); }) );
                if( count($buttons) ) $toolbar[] = implode( ',', $buttons );
            }

            $this->toolbar = 'custom';
            $this->k_separator = '|';
            $this->custom_toolbar = implode( '|', $toolbar ); // empty: the editor's minimal default

            return KField::_render_richtext( $this, $input_name, $input_id, $extra1, $dynamic_insertion );
        }
    }

    // Register
    $FUNCS->register_udf( 'nicedit', 'Nicedit', 1/*repeatable*/ );
