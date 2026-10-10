/*
 * "Lesson videos" box: "Choose video" / "Choose image" open the media
 * library and write the chosen file's URL into the row's field, and "Add
 * another video" adds a row. Without this script every field is still a
 * plain input, an empty row is always there for the next video, and the
 * form saves the same way.
 */
(function () {
    'use strict';

    var list = document.querySelector('[data-tg-videos]');
    var add = document.querySelector('[data-tg-video-add]');

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-tg-video-pick]');

        if (!button || !window.wp || !wp.media) {
            return;
        }

        event.preventDefault();

        var type = button.getAttribute('data-tg-video-pick');
        var field = button.parentNode.querySelector('input');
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
        });

        frame.open();
    });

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
        // A warning about the copied row's video does not apply to an empty one.
        Array.prototype.forEach.call(row.querySelectorAll('.description[style]'), function (p) {
            p.parentNode.removeChild(p);
        });

        var legend = row.querySelector('legend');
        legend.textContent = legend.textContent.replace(/\d+/, String(position));
        row.querySelector('[data-tg-video-tag]').textContent = '[turgee_video n="' + position + '"]';

        list.appendChild(row);
        row.querySelector('input[type="text"]').focus();
    });
})();
