/**
 * Show / hide password on the sign-in, sign-up and reset forms.
 *
 * A password typed on a phone keyboard is the commonest reason a sign-in
 * fails, and the only way to find the typo is to be able to see it. The
 * button sits inside the field, is a real <button> (keyboard and screen reader
 * reachable, with aria-pressed) and does nothing but flip the input's type.
 *
 * The sign-in popup draws its forms after the page has loaded, so this watches
 * for new password fields rather than looking once. No dependencies.
 */
(function () {
	'use strict';

	var text = window.turgeePasswordToggle || { show: 'Show password', hide: 'Hide password' };
	var SELECTOR = '.tg-login input[type="password"], .tg-auth-form input[type="password"]';

	function enhance(input) {
		if (input.getAttribute('data-tg-pw') === '1') {
			return;
		}

		input.setAttribute('data-tg-pw', '1');

		var wrap = document.createElement('span');
		var button = document.createElement('button');

		wrap.className = 'tg-pw';
		button.type = 'button';
		button.className = 'tg-pw__toggle';
		button.textContent = text.show;
		button.setAttribute('aria-pressed', 'false');

		input.parentNode.insertBefore(wrap, input);
		wrap.appendChild(input);
		wrap.appendChild(button);

		button.addEventListener('click', function () {
			var showing = input.type === 'text';

			input.type = showing ? 'password' : 'text';
			button.textContent = showing ? text.show : text.hide;
			button.setAttribute('aria-pressed', showing ? 'false' : 'true');
			input.focus();
		});
	}

	function scan(root) {
		var inputs = (root || document).querySelectorAll(SELECTOR);

		for (var i = 0; i < inputs.length; i++) {
			enhance(inputs[i]);
		}
	}

	scan();

	if (window.MutationObserver) {
		new MutationObserver(function () {
			scan();
		}).observe(document.body, { childList: true, subtree: true });
	}
}());
