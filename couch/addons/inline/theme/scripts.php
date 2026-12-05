<?php
if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly
?>
<link rel="stylesheet" href="<?php echo K_ADMIN_URL; ?>includes/quill/quill.bubble.css?v=<?php echo K_COUCH_BUILD; ?>">
<script src="<?php echo K_ADMIN_URL; ?>includes/quill/quill.js?v=<?php echo K_COUCH_BUILD; ?>"></script>
<script>
document.addEventListener("DOMContentLoaded", function() {
    var nodes = document.querySelectorAll("[data-k-inline]");
    if (!nodes.length || !window.Quill) return;

    window.k_inline_editors = [];

    nodes.forEach(function(el) {
        var saveUrl = el.getAttribute("data-k-inline");
        var toolbar = el.getAttribute("data-k-toolbar") || "default";
        var toolbarModules;

        if (toolbar === "small") {
            toolbarModules = [["bold", "italic", "underline"]];
        } else if (toolbar === "full") {
            toolbarModules = [[{"header": [1, 2, 3, false]}], ["bold", "italic", "underline", "strike"], ["blockquote", {"list": "ordered"}, {"list": "bullet"}], ["link"], ["clean"]];
        } else if (toolbar === "custom") {
            try {
                var parsed = JSON.parse(el.getAttribute("data-k-custom-toolbar") || "[]");
                toolbarModules = Array.isArray(parsed) ? parsed : [["bold", "italic", "underline"], ["link"]];
            } catch (e) {
                toolbarModules = [["bold", "italic", "underline"], ["link"]];
            }
        } else {
            toolbarModules = [["bold", "italic", "underline", "strike"], ["blockquote", {"list": "ordered"}, {"list": "bullet"}], ["link"], ["clean"]];
        }

        var quill = new window.Quill(el, {
            theme: "bubble",
            modules: { toolbar: toolbarModules }
        });

        var dirty = false;
        quill.on("text-change", function(delta, oldDelta, source) {
            if (source === "user") {
                dirty = true;
            }
        });

        var saveBtn = document.createElement("button");
        saveBtn.type = "button";
        saveBtn.textContent = "Save";
        saveBtn.style.cssText = "font-size:11px;padding:2px 8px;margin-top:4px;display:inline-block;";
        saveBtn.addEventListener("click", function() {
            var body = new URLSearchParams();
            body.set("content", quill.getSemanticHTML ? quill.getSemanticHTML() : quill.root.innerHTML);
            fetch(saveUrl, { method: "POST", body: body, credentials: "same-origin" })
                .then(function(r) { if (!r.ok) throw new Error("Save failed"); dirty = false; });
        });
        el.insertAdjacentElement("afterend", saveBtn);

        window.k_inline_editors.push({ isDirty: function() { return dirty; } });
    });

    window.onbeforeunload = function() {
        for (var i = 0; i < window.k_inline_editors.length; i++) {
            if (window.k_inline_editors[i].isDirty()) {
                return <?php echo json_encode($prompt_text, JSON_THROW_ON_ERROR); ?>;
            }
        }
    };
});
</script>
<?php if( !$no_border ): ?>
<style>
    [data-k-inline] {
        border: 1px solid #F1CA7F;
    }
</style>
<?php endif; ?>
