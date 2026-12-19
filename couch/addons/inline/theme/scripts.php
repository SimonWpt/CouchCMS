<?php
if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly

$k_json_flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR;
?>
<link rel="stylesheet" href="<?php echo K_ADMIN_URL; ?>includes/quill/quill.bubble.css?v=<?php echo K_COUCH_BUILD; ?>">
<script src="<?php echo K_ADMIN_URL; ?>includes/quill/quill.js?v=<?php echo K_COUCH_BUILD; ?>"></script>
<script><?php echo KField::_quill_helper_js(); /* COUCH.quillSetup(), COUCH.quillSetHTML(), COUCH.quillGetHTML() */ ?></script>
<script>
document.addEventListener("DOMContentLoaded", function() {
    var COUCH = window.COUCH;
    var nodes = document.querySelectorAll("[data-k-inline]");
    var promptText = <?php echo json_encode( (string)$prompt_text, $k_json_flags ); ?>;

    window.k_inline_editors = window.k_inline_editors || [];

    if (!nodes.length) return;
    if (!window.Quill || !COUCH || !COUCH.quillSetup || !COUCH.quillSetup()) {
        if (window.console) console.error("Inline editing: the editor could not be loaded");
        return;
    }

    // Elements that may contain paragraphs get a full editor. All others (headings, <p>, <span> etc.)
    // are edited as a single run of inline content and are saved without any block markup
    // (that is what regions of type 'text' are expected to hold).
    var BLOCK_HOSTS = /^(div|section|article|aside|main|header|footer|nav|td|th|li|dd|blockquote|figure|figcaption|fieldset|form|details|center|body)$/;
    var INLINE_FORMATS = ["bold", "italic", "underline", "strike", "script", "link", "color", "background", "code"];

    var TOOLBARS = {
        small:  [["bold", "italic", "underline"]],
        basic:  [["bold", "italic", "underline", "strike"], [{"header": [1, 2, 3, false]}], [{"list": "ordered"}, {"list": "bullet"}, "blockquote", "link"], ["clean"]],
        medium: [["bold", "italic", "underline", "strike", {"script": "sub"}, {"script": "super"}], [{"header": [1, 2, 3, false]}], [{"align": []}], [{"list": "ordered"}, {"list": "bullet"}, "blockquote", "link"], ["clean"]],
        full:   [["bold", "italic", "underline", "strike", {"script": "sub"}, {"script": "super"}], [{"header": [1, 2, 3, 4, false]}], [{"align": []}], [{"list": "ordered"}, {"list": "bullet"}, "blockquote", "link"], [{"color": []}, {"background": []}], ["clean"]]
    };

    function formatName(item) {
        if (typeof item === "string") return item;
        if (item && typeof item === "object") {
            for (var k in item) { if (Object.prototype.hasOwnProperty.call(item, k)) return k; }
        }
        return "";
    }

    // keep only the buttons an editor of inline content can make use of
    function inlineOnly(toolbar) {
        var res = [];
        toolbar.forEach(function(group) {
            if (!Array.isArray(group)) return;
            var items = group.filter(function(item) {
                var name = formatName(item);
                return name === "clean" || INLINE_FORMATS.indexOf(name) !== -1;
            });
            if (items.length) res.push(items);
        });
        return res.length ? res : TOOLBARS.small;
    }

    // "<p>One</p><p>Two</p>" => "One<br>Two"
    function unwrapParagraphs(html) {
        html = html.replace(/<\/p>\s*<p\b[^>]*>/gi, "<br>").replace(/<\/?p\b[^>]*>/gi, "").trim();
        return /^(<br\s*\/?>\s*)*$/i.test(html) ? "" : html;
    }

    // the readable part of an error response
    function errorText(body, status) {
        var msg = "";
        try {
            msg = new DOMParser().parseFromString(String(body), "text/html").body.textContent || "";
        } catch (e) {}
        msg = msg.replace(/\s+/g, " ").trim();
        if (msg.length > 300) msg = msg.substr(0, 300) + "...";
        return msg || ("HTTP " + status);
    }

    Array.prototype.forEach.call(nodes, function(el) {
        var saveUrl = el.getAttribute("data-k-inline");
        var toolbar = el.getAttribute("data-k-toolbar") || "default";
        var blockless = !BLOCK_HOSTS.test(el.tagName.toLowerCase());
        var toolbarModules;

        if (toolbar === "custom") {
            try {
                toolbarModules = JSON.parse(el.getAttribute("data-k-custom-toolbar") || "[]");
            } catch (e) {
                toolbarModules = null;
            }
            if (!Array.isArray(toolbarModules) || !toolbarModules.length) toolbarModules = TOOLBARS.basic;
        } else if (TOOLBARS[toolbar]) {
            toolbarModules = TOOLBARS[toolbar];
        } else {
            toolbarModules = blockless ? TOOLBARS.small : TOOLBARS.basic;
        }
        if (blockless) toolbarModules = inlineOnly(toolbarModules);

        // The content as it is in the page - loaded into the editor below without
        // counting as a change.
        var origHTML = el.innerHTML;

        // The editor creates an editable element of its own within this one
        el.removeAttribute("contenteditable");

        var options = {
            theme: "bubble",
            modules: { toolbar: toolbarModules }
        };
        if (blockless) options.formats = INLINE_FORMATS;

        var quill = new window.Quill(el, options);
        COUCH.quillSetHTML(quill, origHTML);

        var dirty = false, saving = false, changes = 0;

        var saveBtn = document.createElement("button");
        saveBtn.type = "button";
        saveBtn.className = "k-inline-save";
        saveBtn.textContent = "Save";
        saveBtn.disabled = true;
        saveBtn.style.cssText = "font-size:11px;padding:2px 8px;margin-top:4px;display:inline-block;";

        var status = document.createElement("span");
        status.className = "k-inline-status";
        status.setAttribute("role", "status");
        status.style.cssText = "font-size:11px;margin-left:6px;";

        function setStatus(msg, isError) {
            status.textContent = msg;
            status.style.color = isError ? "#b91c1c" : "#166534";
        }

        quill.on("text-change", function(delta, oldDelta, source) {
            if (source === "user") {
                dirty = true;
                changes++;
                if (!saving) saveBtn.disabled = false;
                setStatus("", false);
            }
        });

        function getContent() {
            var html = COUCH.quillGetHTML(quill);
            return blockless ? unwrapParagraphs(html) : html;
        }

        function failed(msg) {
            // nothing was saved: the region remains 'dirty' and the user gets to know about it
            saving = false;
            dirty = true;
            saveBtn.disabled = false;
            saveBtn.textContent = "Save";
            setStatus("Not saved: " + msg, true);
            window.alert("The changes could NOT be saved.\n\n" + msg);
        }

        saveBtn.addEventListener("click", function() {
            if (!dirty || saving) return;

            var changesAtSave = changes;
            var body = new URLSearchParams();
            body.set("data", getContent());

            saving = true;
            saveBtn.disabled = true;
            saveBtn.textContent = "Saving...";
            setStatus("", false);

            fetch(saveUrl, {
                method: "POST",
                body: body,
                credentials: "same-origin",
                headers: { "X-Requested-With": "XMLHttpRequest" }
            }).then(function(r) {
                return r.text().then(function(text) {
                    return { ok: r.ok, status: r.status, text: text };
                });
            }).then(function(res) {
                // On success the server answers with status 200 and the saved content,
                // on failure with an error status and a message.
                if (!res.ok || /^\s*<font color="red">/i.test(res.text)) {
                    failed(errorText(res.text, res.status));
                    return;
                }

                saving = false;
                saveBtn.textContent = "Save";
                if (changes === changesAtSave) {
                    dirty = false;
                    setStatus("Saved", false);
                } else {
                    saveBtn.disabled = false; // edited again in the meantime
                }
            }).catch(function(err) {
                failed(err && err.message ? err.message : "Network error");
            });
        });

        el.insertAdjacentElement("afterend", saveBtn);
        saveBtn.insertAdjacentElement("afterend", status);

        window.k_inline_editors.push({
            isDirty: function() { return dirty; },
            checkDirty: function() { return dirty; },
            focus: function() { quill.focus(); }
        });
    });

    window.onbeforeunload = function() {
        for (var i = 0; i < window.k_inline_editors.length; i++) {
            if (window.k_inline_editors[i].isDirty()) {
                return promptText;
            }
        }
    };
});
</script>
<style>
    /* the editor must not alter the way the page's content looks */
    [data-k-inline].ql-container { font: inherit; height: auto; }
    [data-k-inline] > .ql-editor { padding: 0; height: auto; overflow: visible; line-height: inherit; text-align: inherit; }
<?php if( !$no_border ): ?>
    [data-k-inline] {
        border: 1px solid #F1CA7F;
    }
<?php endif; ?>
</style>
