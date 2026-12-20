"use strict";

if ( !window.COUCH ) var COUCH = {};

/* Data */

COUCH.data = {};

/* Elements */

COUCH.el = {};

/* Methods */

/**
 * Add leave listener
 */
COUCH.addLeaveListener = function() {
    $( function(){
        var form = COUCH.el.$content.find( "#k_admin_frm" );
        if( form.length ){
            COUCH.updateRichTextContent();
            var orig_data = form.find( ":input" ).serialize();

            form.on( "submit", function() {
                COUCH.updateRichTextContent();
                window.onbeforeunload = null;
            });

            window.onbeforeunload = function() {
                COUCH.updateRichTextContent();
                var cur_data = form.find( ":input" ).serialize();

                var quill_dirty = false;
                if ( COUCH.quillInstances ) {
                    for ( var id in COUCH.quillInstances ) {
                        var ta = document.getElementById( id );
                        if ( ta && ta.dataset.kDirty === "1" ) {
                            quill_dirty = true;
                            break;
                        }
                    }
                }

                if ( orig_data !== cur_data || quill_dirty ) return COUCH.lang.leave;
            };
        }
    });
};

/**
 * Add media query listeners
 */
COUCH.addMediaQueryListeners = function() {
    this.mediaQuery = {
        currentView:  "?"
    };

    if ( window.matchMedia ) {
        this.mediaQuery.medium = window.matchMedia( "(max-width: 950px)" );
        this.mediaQuery.small  = window.matchMedia( "(max-width: 761px)" );

        this.configViewInitial( this.mediaQuery.medium, this.mediaQuery.small );

        this.mediaQuery.medium.addListener( this.configViewMedium );
        this.mediaQuery.small.addListener( this.configViewSmall );
    } else {
        this.configViewInitial( { matches: false }, { matches: false } );
    }
};

/**
 * Bind navigation menu toggle action
 */
COUCH.bindNavMenuToggle = function() {
    this.el.$menuBtn.on( "click", function( e ) {
        e.preventDefault();

        COUCH.toggleNavMenu();
    });
};

/**
 * Bind Magnific Popup AJAX
 * @param {jQuery Object} $elements
 * @param {Boolean}       [code]
 */
COUCH.bindPopupAJAX = function( $elements, code ) {
    $elements.magnificPopup({
        callbacks: {
            parseAjax: code ? function( response ) {
                response.data = '<div class="popup-blank popup-code"><div class="popup-code-content">' + response.data.replace( /</g, "&lt;" ).replace( />/g, "&gt;" ).replace( /(?:\r\n|\r|\n)/g, "<br/>" ) + '</div></div>';
            } : false
        },
        closeOnBgClick: false,
        preloader:      false,
        type:           "ajax"
    });
};

/**
 * Bind Magnific Popup gallery
 */
COUCH.bindPopupGallery = function() {
    this.el.$content.find( "#gallery-listing" ).magnificPopup({
        delegate: ".popup-gallery",
        gallery: {
            enabled: true
        },
        type: "image"
    });
};

/**
 * Bind Magnific Popup iframe
 * @param {jQuery Object} $elements
 * @param {Function}      [callbackOpen]
 * @param {Function}      [callbackClosed]
 * @param {String}        [mainClass]
 */
COUCH.bindPopupIframe = function( $elements, callbackBeforeOpen, callbackClosed, mainClass, modal, iframe_name, callbackOpen ) {
    var config = {
        callbacks: {
            afterClose: callbackClosed,
            beforeOpen: callbackBeforeOpen,
            open: callbackOpen
        },
        mainClass: mainClass ? mainClass : "",
        closeOnBgClick: false,
        preloader:      false,
        type:           "iframe",
        modal: modal ? true : false,
    };
    if( modal ){
        iframe_name = iframe_name ? iframe_name : 'k-iframe';
        config.iframe = {
                markup: '<div class="mfp-iframe-scaler">'+
                        '<iframe class="mfp-iframe" name="'+iframe_name+'" frameborder="0" allowfullscreen>    </iframe>'+
                        '</div>',
            };
    }
    $elements.magnificPopup(config);
};

/**
 * Bind Magnific Popup image preview
 * @param {jQuery Object} $elements
 */
COUCH.bindPopupImage = function( $elements ) {
    $elements.magnificPopup({
        type: "image"
    });
};

/**
 * Bind Magnific Popup inline
 * @param {jQuery Object} $elements
 */
COUCH.bindPopupInline = function( $elements ) {
    $elements.magnificPopup({
        preloader: false,
        type:      "inline"
    });
};


/**
 * Browse choose file action
 * @param {jQuery Object} $button
 * @param {String}        file
 */
COUCH.browseChooseFile = function( $button, file ) {
    var id = $button.attr( "data-kc-finder" );

    $( "#" + id ).val( file ).trigger( "k_change" );
    $( "#" + id ).val( file ).trigger( "change" );
    $( "#" + id + "_preview" ).attr( "href", file );
    $( "#" + id + "_img_preview" ).attr( "src", file );

    $.magnificPopup.close();
};

/* @couch-quill:start */
/**
 * Quill richtext editor registry and helpers.
 *
 * NOTE: everything between the "@couch-quill" markers has to remain self-contained plain JS
 * that needs nothing but window.Quill - couch/field.php (KField::_quill_helper_js) emits this
 * very block inline on front-end pages (DataBound forms, inline editing) where neither this
 * file nor jQuery is available.
 */
( function( window, document ) {
    var COUCH = window.COUCH = window.COUCH || {};

    COUCH.quillInstances = COUCH.quillInstances || {};

    /**
     * One-time global configuration of Quill (has to run before any editor is created).
     * @return {Boolean} false if Quill is not available
     */
    COUCH.quillSetup = function() {
        var Quill = window.Quill;
        if ( !Quill ) return false;
        if ( Quill.__couchSetup ) return true;
        Quill.__couchSetup = true;

        // By default Quill expresses alignment and text direction through classes ("ql-align-center",
        // "ql-direction-rtl") that mean nothing on pages that do not load Quill's stylesheet (i.e. the
        // public site). Use the inline-style variants instead. Content saved earlier with the classes
        // is still recognized when loaded and gets converted upon the next edit.
        try {
            Quill.register( "formats/align", Quill.import( "attributors/style/align" ), true );
            Quill.register( "formats/direction", Quill.import( "attributors/style/direction" ), true );
        } catch ( e ) {
            if ( window.console ) console.error( e );
        }

        return true;
    };

    /**
     * Quill (2.0.x) getSemanticHTML() returns every single space as "&nbsp;".
     * Turns those back into ordinary spaces (only every other one in a run of several spaces
     * remains non-breaking so that the run is not collapsed) while real no-break spaces typed
     * or pasted into the text (which Quill returns as the U+00A0 character) are kept as "&nbsp;".
     * @param  {String} html
     * @return {String}
     */
    COUCH.quillCleanHTML = function( html ) {
        var out = "", len = html.length, i = 0, run = 0, inTag = false, quote = "", ch;

        while ( i < len ) {
            ch = html.charAt( i );

            if ( inTag ) {
                if ( quote ) {
                    if ( ch === quote ) quote = "";
                } else if ( ch === "\"" || ch === "'" ) {
                    quote = ch;
                } else if ( ch === ">" ) {
                    inTag = false;
                }
                out += ch;
                i++;
                continue;
            }

            if ( ch === "&" && html.substr( i, 6 ) === "&nbsp;" ) {
                out += ( run % 2 ) ? "&nbsp;" : " ";
                run++;
                i += 6;
                continue;
            }
            run = 0;

            if ( ch === "<" ) {
                inTag = true;
                out += ch;
            } else if ( ch === "\u00a0" ) {
                out += "&nbsp;";
            } else {
                out += ch;
            }
            i++;
        }

        return out;
    };

    /**
     * Get the HTML of an editor in the form it should be saved.
     * @param  {Quill}   quill
     * @param  {Boolean} [allowEmpty] - return "" if the editor holds nothing visible (default true)
     * @return {String}
     */
    COUCH.quillGetHTML = function( quill, allowEmpty ) {
        var html, inline = quill.__couch && quill.__couch.inline;

        if ( allowEmpty !== false && quill.getText().trim() === "" && !quill.root.querySelector( "img,video,iframe" ) ) {
            return "";
        }

        html = quill.getSemanticHTML ? COUCH.quillCleanHTML( quill.getSemanticHTML() ) : quill.root.innerHTML;

        return inline ? COUCH.quillBlocksToLines( html, inline ) : html;
    };

    /**
     * Elements that form a line of their own (as far as an editor of inline content can come across them)
     */
    COUCH.quillIsBlock = function( node ) {
        return node.nodeType === 1 && /^(P|DIV|H[1-6]|BLOCKQUOTE|PRE|OL|UL|LI|TABLE|HR)$/.test( node.nodeName );
    };

    /**
     * Regions with class='enter-br' or 'single-line' hold inline markup only: the paragraphs the editor
     * works with are saved as lines - "<p>One</p><p>Two</p>" becomes "One<br>Two" ("br") or
     * "One Two" ("single"). The server does the same to whatever gets posted (RichTextLineMode).
     * @param  {String} html
     * @param  {String} mode - "br" or "single"
     * @return {String}
     */
    COUCH.quillBlocksToLines = function( html, mode ) {
        var doc = new window.DOMParser().parseFromString( String( html ), "text/html" );
        var run = doc.createElement( "div" ), lines = [], out = [], i, line;

        function endRun() {
            if ( run.firstChild ) {
                lines.push( run.innerHTML );
                run.innerHTML = "";
            }
        }

        function collect( parent ) {
            var node, next;

            for ( node = parent.firstChild; node; node = next ) {
                next = node.nextSibling;
                if ( !COUCH.quillIsBlock( node ) ) {
                    run.appendChild( node ); // text and inline elements side by side are one line
                } else {
                    endRun();
                    if ( node.querySelector( "p,div,h1,h2,h3,h4,h5,h6,blockquote,pre,ol,ul,li,table" ) ) {
                        collect( node ); // e.g. the items of a list
                        endRun();
                    } else {
                        lines.push( node.innerHTML );
                    }
                }
            }
        }

        collect( doc.body );
        endRun();

        for ( i = 0; i < lines.length; i++ ) {
            line = lines[ i ].trim();
            if ( /^<br\s*\/?>$/i.test( line ) ) line = ""; // an empty line
            if ( mode === "single" ) {
                line = line.replace( /\s*(?:<br\s*\/?>|[\r\n]+)\s*/gi, " " ).trim();
                if ( line === "" ) continue;
            }
            out.push( line );
        }
        while ( out.length && out[ 0 ] === "" ) out.shift();
        while ( out.length && out[ out.length - 1 ] === "" ) out.pop();

        return out.join( mode === "single" ? " " : "<br>" );
    };

    /**
     * The opposite for loading: "One<br>Two" becomes "<p>One</p><p>Two</p>", which is what the editor
     * works with. Content saved as paragraphs earlier is kept the way it is.
     * @param  {String} html
     * @return {String}
     */
    COUCH.quillLinesToBlocks = function( html ) {
        var doc, run, out = "", filled = false, node, next;

        html = String( html );
        if ( html.trim() === "" ) return html;

        doc = new window.DOMParser().parseFromString( html, "text/html" );
        run = doc.createElement( "p" );

        function endRun() {
            if ( run.textContent.trim() !== "" || run.querySelector( "*" ) ) {
                out += run.outerHTML;
                filled = true;
            }
            run.innerHTML = "";
        }

        function endLine() {
            endRun();
            if ( !filled ) out += "<p><br></p>"; // nothing between two line breaks: an empty line
            filled = false;
        }

        for ( node = doc.body.firstChild; node; node = next ) {
            next = node.nextSibling;
            if ( node.nodeName === "BR" ) {
                endLine();
            } else if ( COUCH.quillIsBlock( node ) ) {
                endRun();
                out += node.outerHTML;
                filled = true;
            } else {
                run.appendChild( node );
            }
        }
        endRun();

        return out;
    };

    /**
     * Keeps the content of a 'single-line' editor on one line: line breaks that got in
     * (pasted text) are replaced by spaces.
     * @param {Quill} quill
     */
    COUCH.quillFlattenLines = function( quill ) {
        var ops = quill.getContents().ops, breaks = [], pos = 0, i, j, text;

        for ( i = 0; i < ops.length; i++ ) {
            text = ops[ i ].insert;
            if ( typeof text !== "string" ) {
                pos++; // an embed
                continue;
            }
            for ( j = 0; j < text.length; j++ ) {
                if ( text.charAt( j ) === "\n" ) breaks.push( pos + j );
            }
            pos += text.length;
        }
        breaks.pop(); // the one that ends the content

        for ( i = breaks.length - 1; i >= 0; i-- ) {
            quill.deleteText( breaks[ i ], 1, "silent" );
            quill.insertText( breaks[ i ], " ", "silent" );
        }
    };

    /**
     * Load HTML into an editor without it counting as an edit.
     *
     * Quill (2.0.x) silently turns every no-break space into an ordinary space while converting
     * HTML - to keep the real ones, they are hidden behind a placeholder during the conversion.
     * @param {Quill}  quill
     * @param {String} html
     */
    COUCH.quillSetHTML = function( quill, html ) {
        var NBSP = "\u00a0", placeholder = "", delta, code, doc, walker, node;

        html = String( html );
        if ( /\u00a0|&nbsp;|&#0*160;|&#x0*a0;|&NonBreakingSpace;/i.test( html ) && window.DOMParser && document.createTreeWalker ) {
            // a (private use) character that does not occur in the content
            for ( code = 0xE000; code < 0xE100; code++ ) {
                if ( html.indexOf( String.fromCharCode( code ) ) === -1 ) {
                    placeholder = String.fromCharCode( code );
                    break;
                }
            }
        }

        if ( placeholder ) {
            doc = new window.DOMParser().parseFromString( html, "text/html" );
            walker = doc.createTreeWalker( doc.body, 4 /* NodeFilter.SHOW_TEXT */ );
            while ( ( node = walker.nextNode() ) ) {
                if ( node.data.indexOf( NBSP ) !== -1 ) {
                    node.data = node.data.split( NBSP ).join( placeholder );
                }
            }

            delta = quill.clipboard.convert( { html: doc.body.innerHTML, text: "" } );
            delta = new ( window.Quill.import( "delta" ) )( JSON.parse( JSON.stringify( delta.ops ).split( placeholder ).join( NBSP ) ) );
        } else {
            delta = quill.clipboard.convert( { html: html, text: "" } );
        }

        quill.setContents( delta, "silent" );
        if ( quill.history && quill.history.clear ) {
            quill.history.clear(); // loading content is not something to undo
        }
    };

    /**
     * Copy the content of editors into their textareas.
     * Only editors actually modified by the user are copied - the others leave their textareas
     * untouched so that unedited content gets submitted exactly the way it was stored.
     * @param {String} [textareaId] - limit to one editor
     */
    COUCH.syncQuill = function( textareaId ) {
        var id, quill, state;

        for ( id in COUCH.quillInstances ) {
            if ( !Object.prototype.hasOwnProperty.call( COUCH.quillInstances, id ) ) continue;
            if ( typeof textareaId === "string" && textareaId !== id ) continue;

            quill = COUCH.quillInstances[ id ];
            state = quill && quill.__couch;
            if ( state && state.edited && state.textarea ) {
                state.textarea.value = COUCH.quillGetHTML( quill );
            }
        }
    };

    /**
     * Open/close the media browser used to pick images for an editor
     */
    COUCH.quillOpenBrowser = function( url ) {
        var $ = window.jQuery, overlay, frame, close;

        if ( $ && $.magnificPopup && $.magnificPopup.open ) {
            $.magnificPopup.open({
                items: { src: url },
                type: "iframe",
                closeOnBgClick: false
            });
            return;
        }

        COUCH.quillCloseBrowser();

        overlay = document.createElement( "div" );
        overlay.id = "k-quill-browser";
        overlay.style.cssText = "position:fixed;top:0;right:0;bottom:0;left:0;z-index:100000;background:rgba(0,0,0,.6);";

        frame = document.createElement( "iframe" );
        frame.src = url;
        frame.style.cssText = "position:absolute;top:5%;left:5%;width:90%;height:90%;border:0;background:#fff;";

        close = document.createElement( "button" );
        close.type = "button";
        close.textContent = "\u00d7";
        close.setAttribute( "aria-label", "Close" );
        close.style.cssText = "position:absolute;top:1%;right:5%;font-size:24px;line-height:1;color:#fff;background:none;border:0;cursor:pointer;";
        close.addEventListener( "click", COUCH.quillCloseBrowser );

        overlay.appendChild( frame );
        overlay.appendChild( close );
        document.body.appendChild( overlay );
    };

    COUCH.quillCloseBrowser = function() {
        var $ = window.jQuery, overlay = document.getElementById( "k-quill-browser" );

        if ( overlay && overlay.parentNode ) {
            overlay.parentNode.removeChild( overlay );
        } else if ( $ && $.magnificPopup && $.magnificPopup.close ) {
            $.magnificPopup.close();
        }
    };

    /**
     * Turn a richtext textarea (rendered by KField::_render_richtext) into a Quill editor
     * @param {String} textareaId
     */
    COUCH.initQuill = function( textareaId ) {
        var textarea = document.getElementById( textareaId );
        var container = document.getElementById( textareaId + "_quill" );
        var existing = COUCH.quillInstances[ textareaId ];

        if ( !textarea || !container || !COUCH.quillSetup() ) return;
        if ( existing && existing.root && document.documentElement.contains( existing.root ) ) return;

        var config = {};
        try {
            config = JSON.parse( textarea.getAttribute( "data-k-quill" ) || "{}" ) || {};
        } catch ( e ) {}

        var quill, handlers = {};
        if ( config.browseUrl ) {
            handlers.image = function() {
                COUCH._activeQuillTarget = { quill: quill, range: quill.getSelection( true ) };
                COUCH.quillOpenBrowser( config.browseUrl );
            };
        }

        // class='enter-br' ("br") or 'single-line' ("single"): the region holds inline markup only
        var inline = ( config.inline === "br" || config.inline === "single" ) ? config.inline : "";
        var options = {
            theme: "snow",
            modules: {
                toolbar: {
                    container: config.toolbar || [ [ "bold", "italic", "underline" ], [ "link" ], [ "clean" ] ],
                    handlers: handlers
                }
            }
        };
        if ( inline ) {
            // nothing that formats a whole line (headings, lists, alignment..) - also not when pasted
            options.formats = [ "bold", "italic", "underline", "strike", "script", "color", "background", "link", "code" ];
        }
        if ( inline === "single" ) {
            options.modules.keyboard = {
                bindings: {
                    couchSingleLine: { key: "Enter", shiftKey: null, handler: function() { return false; } }
                }
            };
        }

        quill = new window.Quill( container, options );

        // The textarea is the single source of truth: it keeps the stored value, byte for byte,
        // until the user actually changes something in the editor.
        var state = quill.__couch = { textarea: textarea, edited: false, inline: inline };
        textarea.dataset.kDirty = "0";

        if ( textarea.value ) {
            COUCH.quillSetHTML( quill, inline === "br" ? COUCH.quillLinesToBlocks( textarea.value ) : textarea.value );
        } else if ( config.rtl && !inline ) {
            quill.formatLine( 0, 1, { direction: "rtl", align: "right" }, "silent" );
        }

        quill.on( "text-change", function( delta, oldDelta, source ) {
            if ( source === "user" ) {
                state.edited = true;
                textarea.dataset.kDirty = "1";
                if ( inline === "single" ) {
                    COUCH.quillFlattenLines( quill );
                }
            }
            if ( state.edited ) {
                textarea.value = COUCH.quillGetHTML( quill );
            }
        });

        COUCH.quillInstances[ textareaId ] = quill;

        // make sure the content is up-to-date when the form gets submitted
        if ( textarea.form && !textarea.form.__couchQuillSubmit ) {
            textarea.form.__couchQuillSubmit = true;
            textarea.form.addEventListener( "submit", function() { COUCH.syncQuill(); }, true );
        }

        if ( !COUCH._quillMessageBound ) {
            COUCH._quillMessageBound = true;
            window.addEventListener( "message", function( ev ) {
                if ( ev.origin !== window.location.origin || !ev.data || ev.data.type !== "couch_media_selected" ) {
                    return;
                }
                if ( COUCH._activeQuillTarget && COUCH._activeQuillTarget.quill && ev.data.url ) {
                    var target = COUCH._activeQuillTarget;
                    var idx = target.range ? target.range.index : target.quill.getLength();
                    target.quill.insertEmbed( idx, "image", String( ev.data.url ), "user" );
                    COUCH._activeQuillTarget = null;
                    COUCH.quillCloseBrowser();
                }
            });
        }
    };
})( window, document );
/* @couch-quill:end */

/**
 * Plupload bulk file upload finish
 * @param {jQuery Object} $button
 * @param {String}        result
 */
COUCH.bulkPluploadFinish = function( $button, result ) {
    var msg = $.trim( result );

    if ( msg.length ) {
        $.magnificPopup.dialog({
            icon:     "x",
            iconType: "error",
            text:     msg,
            closedCallback: function() {
                $button.focus();
            }
        });
    } else {
        window.location.reload();
    }
};

/**
 * Bind relation click select action
 */
COUCH.bindRelationSelect = function() {
    this.el.$content.find( ".checklist" ).not( ".checklist-disabled" ).on( "change", "input", function() {
        $( this ).parent().toggleClass( "selected" );
    });
};

/**
 * Bind sidebar click toggle actions
 */
COUCH.bindSidebarToggles = function() {
    $( "#sidebar-toggle" ).on( "click", function( e ) {
        e.preventDefault();

        $( this ).blur();

        COUCH.toggleSidebar();
    });

    this.el.$menuContent.on( "click", ".nav-heading-toggle", function() {
        var $this = $( this ),
            target = $this.data( "id" ),
            position = COUCH.state.collapsedGroups.indexOf( target );

        $this.parent().toggleClass( "collapsed" ).next().slideToggle( 150 );

        if ( position === -1 ) {
            COUCH.state.collapsedGroups.push( target );
        } else {
            COUCH.state.collapsedGroups.splice( position, 1 );

            if ( !COUCH.state.collapsedGroups.length ) {
                $.removeCookie( "collapsed_groups" );

                return;
            }
        }

        $.setCookie( "collapsed_groups", COUCH.state.collapsedGroups.join( "," ), 86400, null, null, document.location.protocol === "https:" );
    });
};

/**
 * Bind table toggle all checkbox and row click select action
 */
COUCH.bindTableSelect = function() {
    this.el.$table.on( "change", ".checkbox-item, .checkbox-all", function() {
        var $checkboxes = COUCH.el.$table.find( ".checkbox-item" ).not( ":disabled" ),
            $this = $( this );

        if ( $this.hasClass( "checkbox-item" ) ) {
            var $checkboxAll = COUCH.el.$table.find( ".checkbox-all" );

            if ( $checkboxes.length === $checkboxes.filter( ":checked" ).length ) {
                $checkboxAll.prop( "checked", true );
            } else {
                $checkboxAll.prop( "checked", false );
            }

            if ( $this.prop( "checked" ) ) {
                $this.closest( "tr" ).addClass( "selected" );
            } else {
                $this.closest( "tr" ).removeClass( "selected" );
            }
        } else {
            $checkboxes.prop( "checked", $this.prop( "checked" ) ).trigger( "change" );
        }
    }).on( "click", "td", function( e ) {
        if ( e.target === this || /INPUT|LI|SPAN|STRONG/.test( e.target.nodeName ) ) {
            $( this ).closest( "tr" ).find( ".checkbox-item" ).not( ":disabled" ).prop( "checked", function( i, val ) {
                return !val;
            }).trigger( "change" );
        }
    });
};

/**
 * Bind comment item click select action
 */
COUCH.bindCommentsSelect = function() {
    this.el.$content.find( "#comments-listing" ).on( "click", ".comment-heading", function( e ) {
        if ( e.target === this ) {
            var $checkboxAll = COUCH.el.$content.find( ".checkbox-all" ),
                $checkboxes = COUCH.el.$content.find( ".checkbox-item" ).not( ":disabled" ),
                $this = $( this );

            $this.find( ".checkbox-item" ).not( ":disabled" ).prop( "checked", function( i, val ) {
                return !val;
            }).trigger( "change" );

            if ( $checkboxes.length === $checkboxes.filter( ":checked" ).length ) {
                $checkboxAll.prop( "checked", true );
            } else {
                $checkboxAll.prop( "checked", false );
            }
        }
    });

    this.el.$content.find( "#comments-listing" ).on( "change", ".checkbox-all", function( e ) {
        var $this = $( this ),
            $checkboxes = COUCH.el.$content.find( ".checkbox-item" ).not( ":disabled" ),
            checked = $this.prop( "checked" );

        $checkboxes.prop( "checked", checked );
    });
};

/**
 * Bind gallery item click select action
 */
COUCH.bindGallerySelect = function() {
    this.el.$content.find( "#gallery-listing" ).on( "click", ".gallery-item:not(.gallery-folder)", function( e ) {
        var $checkboxAll = COUCH.el.$content.find( ".checkbox-all" ),
            $checkboxes = COUCH.el.$content.find( ".checkbox-item" ).not( ":disabled" ),
            $this = $( this );

        if ( e.target === this || /DIV|STRONG/.test( e.target.nodeName ) ) {
            $this.find( ".checkbox-item" ).not( ":disabled" ).prop( "checked", function( i, val ) {
                $this.toggleClass( "selected" );

                return !val;
            }).trigger( "change" );
        } else if ( e.target.nodeName === "INPUT" && !$( e.target ).is( ":disabled" ) ) {
            $this.toggleClass( "selected" );
        }

        if ( $checkboxes.length === $checkboxes.filter( ":checked" ).length ) {
            $checkboxAll.prop( "checked", true );
        } else {
            $checkboxAll.prop( "checked", false );
        }
    });

    this.el.$content.find( "#gallery-listing" ).on( "change", ".checkbox-all", function( e ) {
        var $this = $( this ),
            $checkboxes = COUCH.el.$content.find( ".checkbox-item" ).not( ":disabled" ),
            checked = $this.prop( "checked" );

        $checkboxes.prop( "checked", checked ).trigger( "change" ).closest( ".gallery-item" ).toggleClass( "selected", checked );
    });
};

/**
 * Bind scroll to top click scroll action
 */
COUCH.bindTopScroll = function() {
    $( "#top" ).on( "click", function( e ) {
        e.preventDefault();

        $( this ).blur();

        $( "html, body, #scroll-content" ).animate({
            scrollTop: 0
        }, 400 );
    });
};

/**
 * Configure initial view
 * @param {MediaQueryList Object} medium
 * @param {MediaQueryList Object} small
 */
COUCH.configViewInitial = function( medium, small ) {
    if ( small.matches ) {
        this.mediaQuery.currentView = "S";

        this.createActionPopovers();
    } else if ( medium.matches ) {
        this.mediaQuery.currentView = "M";

        if ( !this.data.overflowScrolling ) this.createSidebarScrollbar();

        this.createTooltips( $( "body" ), ".tt" );

        this.createTooltips( this.el.$navCount );

        this.createTooltips( this.el.$collapseTooltips );
    } else {
        this.mediaQuery.currentView = "L";

        if ( !this.data.overflowScrolling ) this.createSidebarScrollbar();

        this.createTooltips( $( "body" ), ".tt" );

        this.createTooltips( this.el.$navCount );

        this.createTooltips( this.el.$tabErrors );
    }
};

/**
 * Configure medium view
 * @param {MediaQueryList Object} mediaQuery
 */
COUCH.configViewMedium = function( mediaQuery ) {
    if ( mediaQuery.matches ) {
        COUCH.mediaQuery.currentView = "M";

        COUCH.destroyTooltips( COUCH.el.$tabErrors );

        COUCH.createTooltips( COUCH.el.$collapseTooltips );
    } else {
        COUCH.mediaQuery.currentView = "L";

        COUCH.createTooltips( COUCH.el.$tabErrors );

        COUCH.destroyTooltips( COUCH.el.$collapseTooltips );
    }
};

/**
 * Configure small view
 * @param {MediaQueryList Object} mediaQuery
 */
COUCH.configViewSmall = function( mediaQuery ) {
    if ( mediaQuery.matches ) {
        COUCH.mediaQuery.currentView = "S";

        if ( !COUCH.data.overflowScrolling ) COUCH.destroySidebarScrollbar();

        COUCH.createActionPopovers();

        COUCH.destroyTooltips( $( "body" ) );

        COUCH.destroyTooltips( COUCH.el.$navCount );

        COUCH.destroyTooltips( COUCH.el.$collapseTooltips );
    } else {
        COUCH.mediaQuery.currentView = "M";

        if ( !COUCH.data.overflowScrolling ) COUCH.createSidebarScrollbar();

        COUCH.destroyActionPopovers();

        COUCH.createTooltips( $( "body" ), ".tt" );

        COUCH.createTooltips( COUCH.el.$navCount );

        COUCH.createTooltips( COUCH.el.$collapseTooltips );
    }
};

/**
 * Create list action popovers
 */
COUCH.createActionPopovers = function() {
    this.el.$content.popover({
        container: "body",
        html:      true,
        placement: "top",
        selector:  ".btn-actions",
        trigger:   "focus",
        content:   function() {
            var $this = $( this ),
                $content = $this.siblings( "a" ),
                $actions = $content.filter( ".approve-comment, .disapprove-comment, .up, .down" ).add( $this.parent().siblings( ".col-up-down" ).children( ".up, .down" ) );

            if ( $actions.length ) {
                return $( '<div class="popover-actions"></div>' ).append( $actions.clone() ).append( '<span class="popover-actions-sep"></span>' ).append( $content.not( $actions ).clone() );
            } else {
                return $( '<div class="popover-actions"></div>' ).append( $content.clone() );
            }
        }
    });
};

/**
 * Create edit help popovers
 */
COUCH.createHelpPopovers = function() {
    this.el.$content.parent().popover({
        container: "body",
        placement: "top",
        selector:  ".field-help",
        trigger:   "hover focus"
    });
};

/**
 * Create relation scrollbars
 */
COUCH.createRelationScrollbars = function() {
    var relation_fields = this.el.$content.find( ".scroll-relation" );

    if( relation_fields.length ){
        relation_fields.mCustomScrollbar({
            advanced: {
                autoScrollOnFocus:      "input",
                updateOnImageLoad:      false,
                updateOnSelectorChange: false
            },
            keyboard: {
                enable: false
            },
            mouseWheel: {
                scrollAmount: 64
            },
            scrollInertia: 300,
            snapAmount:    32,
            theme:         "dark-thick"
        });

        COUCH.bindRelationSelect();
    }
};

/**
 * Create sidebar scrollbar
 */
COUCH.createSidebarScrollbar = function() {
    var scrollbar = $( "#scroll-sidebar" );
    if( !scrollbar.length ){ return; }

    scrollbar.mCustomScrollbar({
        advanced: {
            autoScrollOnFocus:      "",
            updateOnImageLoad:      false,
            updateOnSelectorChange: false
        },
        autoHideScrollbar: true,
        keyboard: {
            enable: false
        },
        mouseWheel: {
            scrollAmount: 64
        },
        scrollInertia: 350,
        theme:         "light-thick"
    });
};

/**
 * Create tooltips
 * @param {jQuery Object} $element
 * @param {String}        [selector]
 */
COUCH.createTooltips = function( $element, selector ) {
    $element.doOnce(function() {
        $( this ).tooltip({
            animation: false,
            container: "body",
            selector: selector ? selector : false
        });
    });
};

/**
 * Destroy list action popovers
 */
COUCH.destroyActionPopovers = function() {
    this.el.$content.popover( "destroy" );
};

/**
 * Destroy sidebar scrollbar
 */
COUCH.destroySidebarScrollbar = function() {
    $( "#scroll-sidebar" ).mCustomScrollbar( "destroy" );
};

/**
 * Destroy tooltips
 * @param {jQuery Object} $element
 */
COUCH.destroyTooltips = function( $element ) {
    $element.doOnce(function() {
        $( this ).tooltip( "destroy" );
    });
};

/*!
 * Check for overflow-scrolling CSS property support
 * @author Hay Kranen <https://github.com/hay/>
 * @return {Boolean}
 */
COUCH.hasOverflowScrolling = function() {
    if ( !window.getComputedStyle ) return false;

    var computedStyle, i,
        div      = document.createElement( "div" ),
        hasIt    = false,
        prefixes = [ "moz", "ms", "o", "webkit" ];

    document.body.appendChild( div );

    for ( i = 0; i < prefixes.length; i++ ) div.style[ prefixes[ i ] + "OverflowScrolling" ] = "touch";

    div.style.overflowScrolling = "touch";

    computedStyle = window.getComputedStyle( div );

    hasIt = !!computedStyle.overflowScrolling;

    for ( i = 0; i < prefixes.length; i++ ) {
        if ( !!computedStyle[ prefixes[ i ] + "OverflowScrolling" ] ) {
            hasIt = true;
            break;
        }
    }

    div.parentNode.removeChild( div );

    return hasIt;
};

/**
 * Set Magnific Popup default settings
 */
COUCH.setMagnificPopupDefaults = function() {
    if ( !$.magnificPopup ) return;

    $.extend( true, $.magnificPopup.defaults, {
        ajax: {
            tError: COUCH.lang.popup.ajaxError
        },
        gallery: {
            tCounter: COUCH.lang.popup.counter,
            tNext:    COUCH.lang.popup.next,
            tPrev:    COUCH.lang.popup.previous
        },
        image: {
            titleSrc: "data-popup-title",
            tError:   COUCH.lang.popup.imgError
        },
        mainClass:    "mfp-fade",
        removalDelay: 210,
        tClose:       COUCH.lang.popup.close,
        tLoading:     COUCH.lang.popup.loading
    });
};

/**
 * Slide up, fade out, and hide the element, then optionally call the callback function
 * @param {jQuery Object} $element
 * @param {Number|String} speed
 * @param {Function}      [callback]
 */
COUCH.slideFadeHide = function( $element, speed, callback ) {
    $element.removeClass( "in" );

    setTimeout(function() {
        $element.slideUp( speed, function() {
            if ( $.isFunction( callback ) ) callback.call( this );
        });
    }, speed );
};

/**
 * Slide down, fade in, and show the element, then optionally call the callback function
 * @param {jQuery Object} $element
 * @param {Number|String} speed
 * @param {Function}      [callback]
 */
COUCH.slideFadeShow = function( $element, speed, callback ) {
    $element.slideDown( speed, function() {
        $( this ).addClass( "in" );

        if ( $.isFunction( callback ) ) {
            setTimeout(function() {
                callback.call( this );
            }, speed );
        }
    });
};

/**
 * Toggle sidebar navigation menu
 */
COUCH.toggleNavMenu = $.debounce(function() {
    this.el.$menuBtn.toggleClass( "toggled" );

    this.el.$menuContent.animate({
        height: "toggle"
    }, 400, function() {
        var $this = $( this );

        if ( !$this.is( ":visible" ) ) $this.removeAttr( "style" );
    });
}, 200, true );

/**
 * Toggle sidebar
 */
COUCH.toggleSidebar = $.debounce(function() {
    if ( this.el.$sidebar.hasClass( "collapsed" ) ) {
        this.el.$sidebar.removeClass( "collapsed" );

        $.removeCookie( "collapsed_sidebar" );
    } else {
        this.el.$sidebar.addClass( "collapsed" );

        $.setCookie( "collapsed_sidebar", "1", 86400, null, null, document.location.protocol === "https:" );
    }
}, 200, true );

/**
 * Update rich text form content
 */
COUCH.updateRichTextContent = function() {
    // Quill: only editors the user has actually modified are copied into their textareas
    if ( COUCH.syncQuill ) {
        COUCH.syncQuill();
    }

    if ( window.nicEditors ) {
        var i = nicEditors.editors.length - 1;

        do {
            try {
                nicEditors.editors[ i ].nicInstances[ 0 ].saveContent();
            } catch ( e ) {}

            i--;
        } while ( i > -1 );
    }
};


/**
 * Initialize Couch application
 */
COUCH.init = function() {
    $(function() {
        COUCH.data.overflowScrolling = COUCH.hasOverflowScrolling();

        COUCH.el.$collapseTooltips = $( ".tt-collapse" );
        COUCH.el.$content          = $( "#content" );
        COUCH.el.$menuContent      = $( "#menu-content" );
        COUCH.el.$sidebar          = $( "#sidebar" );
        COUCH.el.$tabs             = $( "#tabs" );
        COUCH.el.$table            = COUCH.el.$content.find( ".table-list" );
        COUCH.el.$menuBtn          = COUCH.el.$sidebar.find( ".btn-primary.btn-menu" );
        COUCH.el.$navCount         = COUCH.el.$sidebar.find( ".nav-count" );
        COUCH.el.$tabErrors        = COUCH.el.$tabs.find( ".tab-error" );

        COUCH.state.collapsedGroups = $.hasCookie( "collapsed_groups" ) ? $.getCookie( "collapsed_groups" ).split( "," ) : [];

        COUCH.setMagnificPopupDefaults();
        COUCH.addMediaQueryListeners();
        COUCH.bindSidebarToggles();
        COUCH.bindNavMenuToggle();
        COUCH.createHelpPopovers();
        COUCH.bindTopScroll();
        COUCH.bindTableSelect();
        COUCH.addLeaveListener();
        COUCH.bindPopupAJAX( COUCH.el.$sidebar.find( ".popup-ajax" ), true );
        COUCH.bindPopupInline( COUCH.el.$content.find( ".popup-inline" ) );
        if ( !COUCH.data.overflowScrolling ) COUCH.createRelationScrollbars();
    });
};

COUCH.lang = {
    leave:             "Any unsaved changes will be lost.",

    popup: {
        ajaxError: "<a href='%url%' target='_blank'>The content</a> could not be loaded.",
        close:     "Close (Esc)",
        counter:   "%curr% of %total%",
        imgError:  "<a href='%url%' target='_blank'>The image</a> could not be loaded.",
        loading:   "Loading\u2026",
        next:      "Next",
        previous:  "Previous"
    }
};

COUCH.state = {};

COUCH.init();
