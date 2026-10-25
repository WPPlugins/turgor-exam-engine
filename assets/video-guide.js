(function () {
    document.addEventListener('click', function (event) {
        var button = event.target.closest('.tg-videoguide__play');

        if (!button) {
            return;
        }

        var card = button.closest('.tg-videoguide');
        var frame = document.createElement('iframe');

        frame.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(card.getAttribute('data-video-id')) + '?autoplay=1&rel=0';
        frame.title = 'Turgor Exam Engine video guide';
        frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
        frame.setAttribute('allowfullscreen', '');
        frame.className = 'tg-videoguide__frame';

        card.innerHTML = '';
        card.appendChild(frame);
    });
})();
