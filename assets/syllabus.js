/**
 * "Collapse all / Expand all" for a course syllabus.
 *
 * A long course is a tall list of sections, each its own <details>. Folding
 * them one at a time to find a place is the friction this removes. The button
 * is added by script, so the syllabus is exactly the same, and still fully
 * usable, with JavaScript off. It only appears when there is more than one
 * group to fold. No dependencies.
 */
(function () {
	'use strict';

	var text = window.turgeeSyllabus || { collapse: 'Collapse all', expand: 'Expand all' };

	function setUp(container) {
		var groups = container.querySelectorAll('details');

		if (groups.length < 2 || container.querySelector('.tg-course-content__toggle')) {
			return;
		}

		var button = document.createElement('button');

		button.type = 'button';
		button.className = 'tg-course-content__toggle';

		function paint() {
			var anyOpen = false;

			for (var i = 0; i < groups.length; i++) {
				if (groups[i].open) {
					anyOpen = true;
					break;
				}
			}

			button.textContent = anyOpen ? text.collapse : text.expand;
		}

		button.addEventListener('click', function () {
			var open = button.textContent === text.expand;

			for (var i = 0; i < groups.length; i++) {
				groups[i].open = open;
			}

			paint();
		});

		for (var i = 0; i < groups.length; i++) {
			groups[i].addEventListener('toggle', paint);
		}

		paint();
		container.insertBefore(button, container.firstChild);
	}

	var all = document.querySelectorAll('.tg-course-content');

	for (var i = 0; i < all.length; i++) {
		setUp(all[i]);
	}
}());
