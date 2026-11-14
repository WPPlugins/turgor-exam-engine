/*
 * "Lesson videos" box: "Choose video" / "Choose image" open the media
 * library and write the chosen file's URL (and, for a video, its media
 * library id) into the row, "Insert into lesson" puts a video's tag where
 * the cursor is in the lesson text, "Copy" copies it, and "Add another
 * video" adds a row. Without this script every field is still a plain
 * input, an empty row is always there for the next video, and the form
 * saves the same way.
 */
(function () {
    'use strict';

    var list = document.querySelector('[data-tg-videos]');
    var add = document.querySelector('[data-tg-video-add]');

    function rowOf(element) {
        return element.closest('[data-tg-video-row]');
    }

    function tagOf(element) {
        var code = rowOf(element).querySelector('[data-tg-video-tag]');
        return code ? code.textContent : '';
    }

    // Translated strings from LessonVideoBox::enqueue().
    function text(key, fallback) {
        var strings = window.turgeeLessonVideo || {};
        return strings[key] || fallback;
    }

    function flash(button, label) {
        var original = button.getAttribute('data-tg-label') || button.textContent;
        button.setAttribute('data-tg-label', original);
        button.textContent = label;
        window.setTimeout(function () { button.textContent = original; }, 1500);
    }

    // ---------------------------------------------------------------
    // Insert into the lesson text: the block editor, the classic editor's
    // Visual tab, or its Text tab - whichever this screen has.
    // ---------------------------------------------------------------

    function blockEditor() {
        var data = window.wp && wp.data;
        return data && wp.blocks && data.select('core/block-editor') && document.body.classList.contains('block-editor-page')
            ? data
            : null;
    }

    // The block the editor was last in. Clicking a button down here in the
    // box can clear the selection before the click arrives.
    var lastBlock = null;
    if (blockEditor()) {
        wp.data.subscribe(function () {
            var id = wp.data.select('core/block-editor').getSelectedBlockClientId();
            if (id) {
                lastBlock = id;
            }
        });
    }

    function insertIntoBlockEditor(data, tag) {
        var select = data.select('core/block-editor');
        var block = wp.blocks.createBlock('core/shortcode', { text: tag });
        var after = lastBlock && select.getBlock(lastBlock) ? lastBlock : null;

        if (after) {
            data.dispatch('core/block-editor').insertBlocks(block, select.getBlockIndex(after) + 1, select.getBlockRootClientId(after) || undefined);
        } else {
            data.dispatch('core/block-editor').insertBlocks(block);
        }
    }

    function insertIntoTextarea(textarea, tag) {
        var start = textarea.selectionStart || 0;
        var end = textarea.selectionEnd || start;
        var text = '\n' + tag + '\n';

        textarea.value = textarea.value.slice(0, start) + text + textarea.value.slice(end);
        textarea.selectionStart = textarea.selectionEnd = start + text.length;
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function insert(tag) {
        var data = blockEditor();
        if (data) {
            insertIntoBlockEditor(data, tag);
            return true;
        }

        var tiny = window.tinymce && tinymce.get('content');
        if (tiny && !tiny.isHidden()) {
            tiny.execCommand('mceInsertContent', false, '<p>' + tag + '</p>');
            return true;
        }

        var textarea = document.getElementById('content');
        if (textarea && textarea.tagName === 'TEXTAREA') {
            insertIntoTextarea(textarea, tag);
            return true;
        }

        return false;
    }

    // The older way, for an admin over plain http (no clipboard API) or a
    // browser that refuses the clipboard. True if the browser says it copied.
    function copyByCommand(tag) {
        var field = document.createElement('textarea');
        var copied = false;

        field.value = tag;
        field.setAttribute('readonly', '');
        field.style.position = 'fixed';
        field.style.opacity = '0';
        document.body.appendChild(field);
        field.select();
        try { copied = document.execCommand('copy'); } catch (e) { copied = false; }
        document.body.removeChild(field);

        return copied;
    }

    // Nothing could copy: select the tag on screen so Ctrl+C / Cmd+C does.
    function selectTag(button) {
        var code = rowOf(button).querySelector('[data-tg-video-tag]');
        var range = document.createRange();

        range.selectNodeContents(code);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
    }

    function copy(tag, button) {
        function fallback() {
            if (copyByCommand(tag)) {
                flash(button, text('copied', 'Copied'));
            } else {
                selectTag(button);
            }
        }

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(tag).then(function () {
                flash(button, text('copied', 'Copied'));
            }, fallback);
            return;
        }

        fallback();
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-tg-video-insert], [data-tg-video-copy]'), function (button) {
        button.hidden = false;
    });

    document.addEventListener('click', function (event) {
        var insertButton = event.target.closest('[data-tg-video-insert]');
        var copyButton = event.target.closest('[data-tg-video-copy]');

        if (insertButton) {
            event.preventDefault();
            if (insert(tagOf(insertButton))) {
                flash(insertButton, text('inserted', 'Inserted'));
            } else {
                copy(tagOf(insertButton), insertButton);
            }
            return;
        }

        if (copyButton) {
            event.preventDefault();
            copy(tagOf(copyButton), copyButton);
        }
    });

    // ---------------------------------------------------------------
    // Media library pickers.
    // ---------------------------------------------------------------

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-tg-video-pick]');

        if (!button || !window.wp || !wp.media) {
            return;
        }

        event.preventDefault();

        var type = button.getAttribute('data-tg-video-pick');
        var field = button.parentNode.querySelector('input');
        var attachment = type === 'video' ? rowOf(button).querySelector('[data-tg-video-attachment]') : null;
        var frame = wp.media({
            title: button.textContent,
            library: { type: type },
            multiple: false
        });

        frame.on('select', function () {
            var file = frame.state().get('selection').first().toJSON();

            if (field && file && file.url) {
                field.value = file.url;
            }
            // The file's id, so the lesson keeps finding it if the site's
            // address changes. The server keeps it only while the field
            // still holds this file's URL.
            if (attachment && file && file.id) {
                attachment.value = String(file.id);
            }
        });

        frame.open();
    });

    // Typing over a chosen file's URL means it is no longer that file.
    document.addEventListener('input', function (event) {
        if (event.target.matches && event.target.matches('[data-tg-video-source]')) {
            var attachment = rowOf(event.target).querySelector('[data-tg-video-attachment]');
            if (attachment) {
                attachment.value = '';
            }
        }
    });

    // ---------------------------------------------------------------
    // Add another video.
    // ---------------------------------------------------------------

    if (!list || !add) {
        return;
    }

    add.hidden = false;

    add.addEventListener('click', function () {
        var rows = list.querySelectorAll('[data-tg-video-row]');
        var index = rows.length;
        var position = 1;

        Array.prototype.forEach.call(list.querySelectorAll('[data-tg-video-position]'), function (input) {
            position = Math.max(position, (parseInt(input.value, 10) || 0) + 1);
        });

        var row = rows[rows.length - 1].cloneNode(true);

        Array.prototype.forEach.call(row.querySelectorAll('input, textarea'), function (input) {
            input.name = input.name.replace(/\[\d+\]/, '[' + index + ']');
            if (input.id) {
                input.id = input.id.replace(/-\d+-/, '-' + index + '-');
            }
            input.value = input.hasAttribute('data-tg-video-position') ? String(position) : '';
        });
        Array.prototype.forEach.call(row.querySelectorAll('label[for]'), function (label) {
            label.htmlFor = label.htmlFor.replace(/-\d+-/, '-' + index + '-');
        });
        // A note or preview about the copied row's video does not apply to an empty one.
        Array.prototype.forEach.call(row.querySelectorAll('.tg-video-warning, .description[style], video'), function (node) {
            var preview = node.tagName === 'VIDEO' ? node.closest('tr') : node;
            if (preview && preview.parentNode) {
                preview.parentNode.removeChild(preview);
            }
        });

        var legend = row.querySelector('legend');
        legend.textContent = legend.textContent.replace(/\d+/, String(position));
        row.querySelector('[data-tg-video-tag]').textContent = '[turgee_video n="' + position + '"]';

        list.appendChild(row);
        row.querySelector('input[type="text"]').focus();
    });
})();
