/*
 * Lesson videos on the website (see Render\LessonVideoPlayer): remembered
 * speed, per-video resume, chapter buttons, one video playing at a time, and
 * a fresh signed URL when the page has been open longer than the URL lives.
 *
 * Everything here is an enhancement - with the script off, the <video>
 * still plays with the browser's own controls.
 */
(function () {
    'use strict';

    var SPEED_KEY = 'tg_video_speed';
    var SPEEDS = ['0.75', '1', '1.25', '1.5', '2'];
    var RESTART_FRACTION = 0.95;

    function read(key) {
        try { return window.localStorage.getItem(key); } catch (e) { return null; }
    }

    function write(key, value) {
        try { window.localStorage.setItem(key, value); } catch (e) { /* private mode */ }
    }

    /*
     * A YouTube or Vimeo video (Render\LessonVideoPlayer::embed): the link
     * becomes the provider's player only when pressed, and a chapter button
     * (re)starts it at that chapter. Nothing loads from the provider before.
     */
    function setUpEmbed(figure, link) {
        var frameBox = link.parentNode;
        var buttons = Array.prototype.slice.call(figure.querySelectorAll('[data-tg-video-start]'));
        var provider = link.getAttribute('data-tg-video-provider');
        var base = link.getAttribute('data-tg-video-embed');

        function play(start) {
            var src = base + (base.indexOf('?') === -1 ? '?' : '&') + 'autoplay=1';
            if (start > 0) {
                src += provider === 'vimeo' ? '#t=' + start + 's' : '&start=' + start;
            }

            var frame = document.createElement('iframe');
            frame.src = src;
            frame.title = link.getAttribute('data-tg-video-label') || '';
            frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
            frame.setAttribute('allowfullscreen', '');
            frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');

            frameBox.innerHTML = '';
            frameBox.appendChild(frame);
            frame.focus();
        }

        link.addEventListener('click', function (event) {
            event.preventDefault();
            play(0);
        });

        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                var start = parseInt(button.getAttribute('data-tg-video-start'), 10) || 0;
                buttons.forEach(function (other) {
                    if (other === button) {
                        other.setAttribute('aria-current', 'true');
                    } else {
                        other.removeAttribute('aria-current');
                    }
                });
                play(start);
            });
        });
    }

    function setUp(figure) {
        var embedLink = figure.querySelector('[data-tg-video-embed]');
        if (embedLink) {
            setUpEmbed(figure, embedLink);
            return;
        }

        var video = figure.querySelector('video');
        var speedSelect = figure.querySelector('[data-tg-video-speed]');
        var buttons = Array.prototype.slice.call(figure.querySelectorAll('[data-tg-video-start]'));
        var step = figure.getAttribute('data-tg-step');
        var n = figure.getAttribute('data-tg-video-n') || '1';
        // Video 1 keeps the key it had when a lesson had only one.
        var positionKey = 'tg_video_pos_' + step + (n === '1' ? '' : '_' + n);
        var lastSaved = 0;

        if (!video) {
            return;
        }

        // No "Save video as..." on right click.
        video.addEventListener('contextmenu', function (event) { event.preventDefault(); });

        // Speed: one choice for every video, like the app.
        var speed = read(SPEED_KEY);
        if (SPEEDS.indexOf(speed) === -1) {
            speed = '1';
        }
        if (speedSelect) {
            speedSelect.value = speed;
            speedSelect.addEventListener('change', function () {
                video.playbackRate = parseFloat(speedSelect.value);
                write(SPEED_KEY, speedSelect.value);
            });
        }
        video.addEventListener('loadedmetadata', function () {
            video.playbackRate = parseFloat(speed);

            // Resume, unless it was all but finished - then start again.
            var saved = parseFloat(read(positionKey) || '0');
            if (saved > 0 && video.duration && saved < video.duration * RESTART_FRACTION) {
                video.currentTime = saved;
            }
        });
        // Some browsers reset the rate when playback starts. One video at a
        // time: starting this one pauses any other on the page.
        video.addEventListener('play', function () {
            Array.prototype.forEach.call(document.querySelectorAll('[data-tg-video] video'), function (other) {
                if (other !== video && !other.paused) {
                    other.pause();
                }
            });
            if (speedSelect) {
                video.playbackRate = parseFloat(speedSelect.value);
            }
        });

        function savePosition() {
            if (video.currentTime > 0) {
                write(positionKey, String(Math.floor(video.currentTime)));
            }
        }

        video.addEventListener('timeupdate', function () {
            var now = Date.now();
            if (now - lastSaved > 5000) {
                lastSaved = now;
                savePosition();
            }
            highlight();
        });
        video.addEventListener('pause', savePosition);
        video.addEventListener('ended', function () {
            if (video.duration) {
                write(positionKey, String(Math.floor(video.duration)));
            }
        });
        window.addEventListener('pagehide', savePosition);

        // Chapters.
        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                video.currentTime = parseInt(button.getAttribute('data-tg-video-start'), 10) || 0;
                video.play();
            });
        });

        function highlight() {
            var current = -1;
            buttons.forEach(function (button, index) {
                if (parseInt(button.getAttribute('data-tg-video-start'), 10) <= video.currentTime) {
                    current = index;
                }
            });
            buttons.forEach(function (button, index) {
                if (index === current) {
                    button.setAttribute('aria-current', 'true');
                } else {
                    button.removeAttribute('aria-current');
                }
            });
        }

        // The video URL is signed and expires. A page left open past that
        // gets a refusal from the CDN: reload once for a fresh URL, keeping
        // the place (saved above), and never loop.
        var source = video.querySelector('source');
        (source || video).addEventListener('error', function () {
            var retriedKey = 'tg_video_retried_' + step;
            var retried = false;
            try { retried = window.sessionStorage.getItem(retriedKey) === '1'; } catch (e) { retried = true; }
            if (retried) {
                return;
            }
            try { window.sessionStorage.setItem(retriedKey, '1'); } catch (e) { return; }
            savePosition();
            window.location.reload();
        });
        video.addEventListener('playing', function () {
            try { window.sessionStorage.removeItem('tg_video_retried_' + step); } catch (e) { /* ignore */ }
        });
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-tg-video]'), setUp);
})();
