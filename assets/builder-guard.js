/**
 * Warns before leaving a course or quiz screen with changes that are not saved.
 *
 * The builders save with the post's Update button. Rows added, moved or removed
 * on the screen, and questions written in the composer, exist only on the page
 * until then - and "Created and added" reads like a finished action. Closing the
 * tab at that point lost the placement and left the new lesson orphaned.
 *
 * WHAT COUNTS AS A CHANGE: any edit to a field inside the builders, and any row
 * added to or removed from a list. Typing in a search or filter box does not.
 * The block editor saves the post by request rather than by submitting the
 * form, so it is told apart by watching its saving state.
 */
(function () {
	'use strict';

	var dirty = false;

	var scopes = '.tg-builder, .tg-side, .tg-access, .tg-quiz-settings, .tg-compose, .tg-dripbox';
	var quiet = '[data-tg-filter], [data-tg-side-search], [data-tg-quiz-search], [data-tg-side-new], [data-tg-builder-pick]';

	function mark(event) {
		var target = event.target;

		if (!target || !target.closest || !target.closest(scopes) || target.closest(quiet)) {
			return;
		}

		dirty = true;
	}

	document.addEventListener('input', mark, true);
	document.addEventListener('change', mark, true);

	// Rows added, moved or removed by a button rather than a field.
	['[data-tg-tree]', '[data-tg-builder-steps]'].forEach(function (selector) {
		var list = document.querySelector(selector);

		if (list && window.MutationObserver) {
			new MutationObserver(function () {
				dirty = true;
			}).observe(list, { childList: true, subtree: true });
		}
	});

	// The classic editor saves by submitting the form.
	var form = document.getElementById('post');

	if (form) {
		form.addEventListener('submit', function () {
			dirty = false;
		});
	}

	// The block editor saves in the background: clear the flag when it finishes.
	if (window.wp && window.wp.data && window.wp.data.subscribe) {
		var wasSaving = false;

		window.wp.data.subscribe(function () {
			var editor = window.wp.data.select('core/editor');

			if (!editor || !editor.isSavingPost) {
				return;
			}

			var saving = editor.isSavingPost() && !editor.isAutosavingPost();

			if (wasSaving && !saving) {
				dirty = false;
			}

			wasSaving = saving;
		});
	}

	window.addEventListener('beforeunload', function (event) {
		if (!dirty) {
			return;
		}

		event.preventDefault();
		event.returnValue = '';
	});
})();
