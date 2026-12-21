<?php
    /*
     * Templates written in Twig.
     *
     * Twig reads and compiles a .twig file. Where the file uses a Couch tag, the compiled code builds the
     * node the legacy parser would have built (name, parameters, children) and runs it, so every tag works
     * in Twig files without having been written for it. This file holds what the compiled code calls at
     * run time; the compile-time side is in src/Template/Twig/.
     */

    if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly

    /*
     * A compiled piece of Twig standing where the legacy tree has text between tags. Directly inside
     * cms:tile and cms:globals {{ embed(…) }} is a piece of its own called "embed", as <cms:embed> is a child
     * of its own: these tags run the children called "embed" to collect fields and pass over the text.
     */
    class KTwigChunk extends KNode{
        var $twig_body;

        function __construct( $body, $name='' ){
            // (a code node: "each" looks for a break only behind children that are tags)
            parent::__construct( K_NODE_TYPE_CODE, $name, array(), '' );
            $this->twig_body = $body;
        }

        function get_HTML(){
            $html = '';
            foreach( call_user_func($this->twig_body) as $piece ){
                $html .= $piece;
                // {{ break() }} and {{ continue() }} end this pass of the loop at once
                if( KTwig::$loop_signals && KTwig::loop_signalled() ) break;
            }
            return $html;
        }
    }

    /* A Twig expression standing where the legacy tree has a parameter made of tags ("<cms:show x />"). */
    class KTwigExpr{
        var $expr;

        function __construct( $expr ){
            $this->expr = $expr;
        }

        /* As text, the way a parameter made of tags arrives (and what a condition is evaluated on). */
        function get_HTML(){
            $value = call_user_func( $this->expr );
            if( is_array($value) ) return count( $value ) ? '1' : '';
            return KTwig::to_text( $value );
        }

        /* As a parameter of a tag: arrays stay arrays (cms:each, a data-bound form), the rest is text. */
        function get_value(){
            $value = call_user_func( $this->expr );
            return is_array( $value ) ? $value : KTwig::to_text( $value );
        }
    }

    /*
     * A tag with parameters written as a hash: {{ input(name='q', ...{'data-id': id, 'aria-label': 'Search'}) }}.
     * The hash is read every time the tag runs, because the tag may sit inside a loop.
     */
    class KTwigNode extends KNode{
        var $twig_attributes = array();
        var $twig_expanded = array();

        function get_HTML(){
            // A parent tag may have rewritten the parameters in the meantime (a group puts "group" on the
            // editables inside it): then they stay as they are.
            if( $this->attributes===$this->twig_expanded ){
                $this->attributes = $this->twig_expanded = KTwig::expand( $this->twig_attributes );
            }
            return parent::get_HTML();
        }
    }

    class KTwig{
        static $env = null;

        // Tags that store their content and run it in a later request (the admin panel's list and form
        // configuration). Twig inside them is compiled into named blocks. An addon whose tag does the
        // same adds its name here.
        static $storing_tags = array( 'config_list_view', 'config_form_view' );

        // tags whose PHP method carries a prefix because their name is a PHP keyword (see KNode::get_HTML)
        static $prefixed_tags = array( 'if', 'else', 'while', 'extends', 'break', 'continue' );

        // tags that read their parameters as a condition
        static $condition_tags = array( 'if', 'else_if', 'while', 'not' );

        static $source_hashes = array();

        // how often break or continue ran in this request (none: nothing to look for)
        static $loop_signals = 0;
        static $depth = 0;

        static function is_tag( $name ){
            global $TAGS, $FUNCS;

            $name = (string)$name;
            if( $name==='' || $name[0]==='_' || $name==='twig_part' ) return false;
            if( in_array($name, self::$prefixed_tags, true) ) return method_exists( $TAGS, 'k_' . $name );
            return method_exists( $TAGS, $name ) || array_key_exists( $name, $FUNCS->tags );
        }

        // every name is_tag() knows
        static function tag_names(){
            global $TAGS, $FUNCS;

            $names = array_keys( $FUNCS->tags );
            foreach( get_class_methods($TAGS) as $method ){
                $name = ( strpos($method, 'k_')===0 ) ? substr( $method, 2 ) : '';
                $names[] = in_array( $name, self::$prefixed_tags, true ) ? $name : $method;
            }

            return array_values( array_unique(array_filter($names, array('KTwig', 'is_tag'))) );
        }

        static function snippets_dir(){
            return defined('K_SNIPPETS_DIR') ? K_SITE_DIR . K_SNIPPETS_DIR . '/' : K_COUCH_DIR . 'snippets/';
        }

        static function env(){
            global $FUNCS;

            if( self::$env===null ){
                // a tag registered after the function (by an addon loaded later) would be hidden by it
                foreach( $FUNCS->twig_functions as $name=>$function ){
                    if( self::is_tag($name) ){
                        ob_end_clean();
                        die( "ERROR function register_function(): \"".$name."\" is the name of a tag" );
                    }
                }
                self::$env = \CouchCMS\Template\Twig\EnvironmentFactory::create(
                    self::snippets_dir(),
                    K_CACHE_DIR . 'twig',
                    K_CHARSET,
                    static function( $name ){ return KTwig::is_tag( $name ); },
                    array_values( self::$storing_tags ),
                    $FUNCS->twig_functions
                );
            }
            return self::$env;
        }

        /* Renders a Twig file of the snippets directory. Errors of the outermost call end the request. */
        static function render( $file, $context=array() ){
            self::$depth++;
            try{
                $html = self::env()->render( (string)$file, $context );
            }
            catch( \Throwable $e ){
                self::$depth--;
                if( self::$depth > 0 || !($e instanceof \Twig\Error\Error) ) throw $e;
                self::fail( $e );
            }
            self::$depth--;
            return $html;
        }

        /*
         * A template error. The super-admin, who is the one working on the template, gets the message
         * with file and line. Everyone else gets the generic error page; the message goes to the log.
         */
        static function fail( $e ){
            global $AUTH;

            if( isset($AUTH->user) && $AUTH->user->access_level >= K_ACCESS_LEVEL_SUPER_ADMIN ){
                $source = $e->getSourceContext();
                $where = $source ? $source->getName() . ( $e->getTemplateLine() > 0 ? ':' . $e->getTemplateLine() : '' ) : '';
                while( ob_get_level() > 0 ){ ob_end_clean(); }
                die( 'ERROR: Twig: ' . htmlspecialchars( $e->getRawMessage(), ENT_QUOTES, K_CHARSET ) . ( $where!=='' ? ' (' . htmlspecialchars( $where, ENT_QUOTES, K_CHARSET ) . ')' : '' ) );
            }
            throw $e;
        }

        /*
         * HTML that must not be escaped. Text without a character that escaping would change stays a plain
         * string: an object is always true in PHP, and "0", "" and numbers have to keep their meaning in
         * {% if exists(x) %} or {% if add(a, 1) > 2 %}.
         */
        static function markup( $value ){
            if( $value instanceof \Twig\Markup ) return $value;
            if( !is_scalar($value) && !($value instanceof \Stringable) ) return $value;

            $value = (string)$value;
            return ( strpbrk($value, '&<>"\'')===false ) ? $value : new \Twig\Markup( $value, K_CHARSET );
        }

        static function to_text( $value ){
            if( is_bool($value) ) return $value ? '1' : '0';
            return ( is_scalar($value) || $value instanceof \Stringable ) ? (string)$value : '';
        }

        // ------------------------------------------------------------------ variables

        /* Twig's own variables (loop variables, macro arguments) first, then Couch's context. */
        static function get( $context, $name ){
            global $CTX;

            $name = (string)$name;
            if( array_key_exists($name, $context) ) return $context[$name];

            $value = $CTX->get( $name );
            if( is_string($value) && $value!=='' && $CTX->is_markup($name) ){
                return self::markup( $value );
            }
            return $value;
        }

        static function has( $context, $name ){
            global $CTX;
            return array_key_exists( (string)$name, $context ) || $CTX->get( (string)$name )!==null;
        }

        static function set( $name, $value ){
            global $CTX;

            $is_markup = ( $value instanceof \Twig\Markup );
            if( $value instanceof \Stringable ) $value = (string)$value;
            $CTX->set_from_twig( (string)$name, $value, $is_markup ? 1 : 0 );
        }

        // ------------------------------------------------------------------ nodes

        static function attr( $name, $type, $value, $context=array() ){
            // A bare name is handed to the tag as a variable (some tags need the name, not the value) -
            // unless it is one of Twig's own variables, which Couch's context does not know.
            if( $type===K_VAL_TYPE_VARIABLE && array_key_exists($value, $context) ){
                $type = K_VAL_TYPE_LITERAL;
                $value = is_array( $context[$value] ) ? $context[$value] : self::to_text( $context[$value] );
            }
            // the shape the legacy parser gives a parameter (the tags of a condition: see node())
            $attr = array();
            if( $name!==null ) $attr['name'] = $name;
            $attr['op'] = '=';
            $attr['value'] = $value;
            $attr['value_type'] = $type;
            if( $type===K_VAL_TYPE_LITERAL ) $attr['quote_type'] = "'";
            return $attr;
        }

        /*
         * One term of a condition in the shape the legacy parser gives it (<cms:if a=='1' && b>):
         * name, operator and value, or an operator alone, or a value alone.
         */
        static function condition( $name, $op, $type, $value ){
            $attr = array();
            if( $name!==null ) $attr['name'] = $name;
            if( $op!==null ) $attr['op'] = $op;
            if( $type!==null ){
                $attr['value'] = $value;
                $attr['value_type'] = $type;
                if( $type===K_VAL_TYPE_LITERAL ) $attr['quote_type'] = "'";
            }
            return $attr;
        }

        /* The parameters with every hash ("...{…}") replaced by the parameters it holds. */
        static function expand( $attrs ){
            $out = array();
            foreach( $attrs as $attr ){
                if( ($attr['name'] ?? '')!=='...' ){ $out[] = $attr; continue; }

                $hash = $attr['value']->get_value();
                if( !is_array($hash) ) continue;
                foreach( $hash as $k=>$v ){
                    if( $v instanceof \Stringable ) $v = (string)$v;
                    $out[] = self::attr( is_string($k) ? $k : null, K_VAL_TYPE_LITERAL, is_array($v) ? $v : self::to_text($v) );
                }
            }
            return $out;
        }

        static function node( $name, $attrs, $children, $line, $id='', $stored=false ){
            $has_hash = false;
            foreach( $attrs as $attr ){
                if( ($attr['name'] ?? '')==='...' ){ $has_hash = true; break; }
            }
            if( $has_hash && !$stored ){
                $node = new KTwigNode( K_NODE_TYPE_CODE, $name, self::expand($attrs) );
                $node->twig_attributes = $attrs;
                $node->twig_expanded = $node->attributes;
            }
            else{
                // (a tag that is stored keeps what the hash holds at that moment: stored nodes are plain data)
                $node = new KNode( K_NODE_TYPE_CODE, $name, $has_hash ? self::expand($attrs) : $attrs );
            }
            $node->line_num = $line;
            $node->ID = $id;

            if( in_array($name, self::$condition_tags, true) ){
                // in a condition a value on its own carries no operator: {% cms_if flag %}
                foreach( $node->attributes as $k=>$attr ){
                    if( !isset($attr['name']) && isset($attr['value_type']) ) unset( $node->attributes[$k]['op'] );
                }
            }

            if( $name==='extends' ){
                // The legacy parser hands "extends" the blocks that follow it and nothing else.
                $children = array_values( array_filter( $children, function( $child ){
                    return $child->type===K_NODE_TYPE_CODE && $child->name==='block';
                } ) );
                $node->processed = 1;
            }
            $node->children = $children;
            return $node;
        }

        static function chunk( $body, $name='' ){
            return new KTwigChunk( $body, $name );
        }

        static function text( $text ){
            return new KNode( K_NODE_TYPE_TEXT, '', array(), $text );
        }

        /* A node that only names a block of a Twig file: plain data, so a tag can store it. */
        static function part( $template, $block, $hash ){
            return new KNode( K_NODE_TYPE_CODE, 'twig_part', array(
                self::attr( null, K_VAL_TYPE_LITERAL, $template ),
                self::attr( null, K_VAL_TYPE_LITERAL, $block ),
                self::attr( null, K_VAL_TYPE_LITERAL, $hash ),
            ) );
        }

        /*
         * The same for a parameter. The legacy parser hands a parameter made of tags over as a tree of
         * its own, and tags that store parameters keep the children of that tree.
         */
        static function part_param( $template, $block, $hash ){
            $root = new KNode( K_NODE_TYPE_ROOT );
            $root->children = array( self::part( $template, $block, $hash ) );
            return $root;
        }

        /* Runs a tag. What a tag puts out is HTML, wherever it ends up. */
        static function run( $node ){
            $html = (string)$node->get_HTML();
            if( $node->name==='break' || $node->name==='continue' ) self::$loop_signals++;
            return self::markup( $html );
        }

        /* Whether a break or continue is waiting for the nearest "each" to act on it. */
        static function loop_signalled(){
            global $CTX;

            $config = &$CTX->get_object( '__config', 'each' );
            return is_array( $config ) && ( !empty($config['break']) || !empty($config['continue']) );
        }

        static function render_part( $template, $block, $hash ){
            $refresh = 'This part of the template "' . htmlspecialchars( (string)$template, ENT_QUOTES, K_CHARSET ) . '" has changed: open the template in the browser as super-admin to refresh its configuration.';
            try{
                $env = self::env();
                if( !isset(self::$source_hashes[$template]) ){
                    self::$source_hashes[$template] = md5( $env->getLoader()->getSourceContext( $template )->getCode() );
                }
                if( self::$source_hashes[$template]!==$hash ) return $refresh;

                $tpl = $env->load( $template );
                if( !$tpl->hasBlock($block) ) return $refresh;
                return $tpl->renderBlock( $block, array() );
            }
            catch( \Twig\Error\LoaderError $e ){
                return $refresh;
            }
        }

        // ------------------------------------------------------------------ embed

        /*
         * {{ embed('fe/head.twig') }} or {{ embed('fe/old.html') }}: a .twig file is rendered by Twig, anything
         * else is a legacy snippet. Either way it shares the variables of the embedding template. Named
         * arguments are set as variables first, as cms:embed does. (Twig matches the names of arguments with
         * the names of these parameters: they are written so that no variable of a template can hit them.)
         */
        static function embed( $k_twig_context, $k_twig_file, array $k_twig_vars = array() ){
            global $CTX;

            $context = $k_twig_context;
            $vars = $k_twig_vars;
            $file = (string)$k_twig_file;
            if( substr($file, -5)==='.twig' ){
                foreach( $vars as $k=>$v ){
                    if( is_string($k) ) $CTX->set( $k, ( $v instanceof \Stringable ) ? (string)$v : $v );
                }
                return self::render( $file, $context );
            }

            $attrs = array( self::attr( null, K_VAL_TYPE_LITERAL, $file ) );
            foreach( $vars as $k=>$v ){
                if( is_string($k) ) $attrs[] = self::attr( $k, K_VAL_TYPE_LITERAL, ( $v instanceof \Stringable ) ? (string)$v : $v );
            }
            return self::run( self::node( 'embed', $attrs, array(), 0 ) );
        }
    }

    // <cms:twig 'fe/part.twig' /> hands over from a legacy file; COUCH::render() uses it for a whole page.
    $FUNCS->register_tag( 'twig', function( $params, $node ){
        if( count($node->children) ) { die("ERROR: Tag \"".$node->name."\" is a self closing tag"); }
        $file = isset($params[0]['rhs']) ? trim( (string)$params[0]['rhs'] ) : '';
        if( $file==='' ) { die("ERROR: Tag \"".$node->name."\" needs the name of a Twig file"); }

        return KTwig::render( $file );
    } );

    // What a storing tag (see KTwig::$storing_tags) keeps instead of compiled Twig.
    $FUNCS->register_tag( 'twig_part', function( $params, $node ){
        return KTwig::render_part( (string)($params[0]['rhs'] ?? ''), (string)($params[1]['rhs'] ?? ''), (string)($params[2]['rhs'] ?? '') );
    } );
