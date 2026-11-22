/**
 * Quiz builder: search the question bank, add, remove, reorder.
 *
 * WHY THIS ONE HAS A REQUEST IN IT AND THE COURSE BUILDER DOES NOT
 *
 * 194 lessons fit in a <select>. 26,937 questions do not - that would be
 * megabytes of markup on every quiz screen for a control nobody can scroll. So
 * the picker searches.
 *
 * The SEARCH is the only asynchronous thing here, and it is a read: if it fails
 * nothing is damaged and the message says to try again. The SAVE is still the
 * post form, so the list on screen is the list that saves and there is still a
 * moment where you decide.
 *
 * Reordering is the same vanilla HTML5 drag-and-drop as the course builder. The
 * two files are deliberately not shared: the overlap is forty lines of drag
 * handling, and a common module would couple two screens that are going to
 * diverge - this one already has a search and a type warning that the other has
 * no use for.
 */
(function () {
	'use strict';

	var config = window.turgeeQuizBuilder;
	var list = document.querySelector('[data-tg-builder-steps]');

	if (!config || !list) {
		return;
	}

	var search = document.querySelector('[data-tg-quiz-search]');
	var results = document.querySelector('[data-tg-quiz-results]');
	var empty = document.querySelector('.tg-builder__empty');
	var dragging = null;
	var timer = null;

	/**
	 * The request in flight. Kept so a slower earlier search cannot overwrite
	 * a faster later one - type "cell", then "cellular", and without this the
	 * results for "cell" can land second and replace the ones you asked for.
	 */
	var latest = 0;

	function text(el, value) {
		el.textContent = value;
		return el;
	}

	function chosenIds() {
		return Array.prototype.map.call(
			list.querySelectorAll('[data-tg-builder-step]'),
			function (row) {
				return row.getAttribute('data-id');
			}
		);
	}

	function reflectEmpty() {
		if (empty) {
			empty.hidden = list.querySelector('[data-tg-builder-step]') !== null;
		}
	}

	/* ---------------------------------------------------------------
	   Reordering
	   --------------------------------------------------------------- */

	function makeDraggable(row) {
		row.setAttribute('draggable', 'true');

		row.addEventListener('dragstart', function (event) {
			dragging = row;
			row.classList.add('is-dragging');

			if (event.dataTransfer) {
				event.dataTransfer.effectAllowed = 'move';
				event.dataTransfer.setData('text/plain', row.getAttribute('data-id') || '');
			}
		});

		row.addEventListener('dragend', function () {
			row.classList.remove('is-dragging');
			dragging = null;
		});
	}

	function rowAfter(y) {
		var rows = Array.prototype.slice.call(
			list.querySelectorAll('[data-tg-builder-step]:not(.is-dragging)')
		);

		for (var i = 0; i < rows.length; i++) {
			var box = rows[i].getBoundingClientRect();

			// Midpoint, not top edge: with the top edge the row changes place
			// one position early and the list feels like it is fighting you.
			if (y < box.top + box.height / 2) {
				return rows[i];
			}
		}

		return null;
	}

	list.addEventListener('dragover', function (event) {
		if (!dragging) {
			return;
		}

		event.preventDefault();

		var before = rowAfter(event.clientY);

		if (before === dragging) {
			return;
		}

		if (before) {
			list.insertBefore(dragging, before);
		} else {
			list.appendChild(dragging);
		}
	});

	list.addEventListener('drop', function (event) {
		event.preventDefault();
	});

	list.addEventListener('click', function (event) {
		var move = event.target.closest('[data-tg-q-up], [data-tg-q-down]');

		// Up and down buttons: the way to reorder with a keyboard or a finger.
		if (move) {
			var step = move.closest('[data-tg-builder-step]');

			if (!step) {
				return;
			}

			if (move.hasAttribute('data-tg-q-up')) {
				if (step.previousElementSibling) {
					list.insertBefore(step, step.previousElementSibling);
				}
			} else if (step.nextElementSibling) {
				list.insertBefore(step.nextElementSibling, step);
			}

			move.focus();
			return;
		}

		var button = event.target.closest('[data-tg-builder-remove]');

		if (!button) {
			return;
		}

		var row = button.closest('[data-tg-builder-step]');

		if (row) {
			row.parentNode.removeChild(row);
			reflectEmpty();
		}
	});

	/* ---------------------------------------------------------------
	   Adding
	   --------------------------------------------------------------- */

	function moveButton(attribute, label, glyph) {
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'button-link tg-builder__move';
		button.setAttribute(attribute, '');
		button.setAttribute('aria-label', label);
		button.title = label;
		button.textContent = glyph;
		return button;
	}

	function addRow(question) {
		var row = document.createElement('li');

		row.className = 'tg-builder__step';
		row.setAttribute('data-tg-builder-step', '');
		row.setAttribute('data-id', question.id);

		var handle = document.createElement('span');
		handle.className = 'tg-builder__handle';
		handle.setAttribute('aria-hidden', 'true');
		handle.textContent = '⋮⋮';

		// EVERY PIECE OF THIS IS textContent, never innerHTML. Question titles
		// and bodies are author-written content coming back over a request,
		// and this runs in wp-admin - innerHTML here would be the scripting
		// hole in the whole plugin.
		var name = document.createElement('span');
		name.className = 'tg-builder__name';
		name.appendChild(text(document.createElement('span'), question.title));

		if (question.type) {
			var type = document.createElement('span');
			type.className = 'tg-builder__type' + (question.markable ? '' : ' is-unmarkable');
			type.textContent = (question.type_label || question.type) + (question.warning ? ' ' + question.warning : '');
			name.appendChild(type);
		}

		if (question.snippet) {
			var meta = document.createElement('span');
			meta.className = 'tg-builder__meta';
			meta.textContent = question.snippet;
			name.appendChild(meta);
		}

		var remove = document.createElement('button');
		remove.type = 'button';
		remove.className = 'button-link tg-builder__remove';
		remove.setAttribute('data-tg-builder-remove', '');
		remove.textContent = config.strings.remove;

		var input = document.createElement('input');
		input.type = 'hidden';
		input.name = 'turgee_quiz_questions[]';
		input.value = question.id;

		row.appendChild(handle);
		row.appendChild(name);
		row.appendChild(moveButton('data-tg-q-up', config.strings.up, '↑'));
		row.appendChild(moveButton('data-tg-q-down', config.strings.down, '↓'));

		// The paper has sections: the new question gets the same picker as
		// the rows PHP drew, cloned from its hidden template.
		var template = document.querySelector('[data-tg-section-template]');

		if (template) {
			var section = template.cloneNode(true);
			section.hidden = false;
			section.removeAttribute('data-tg-section-template');
			section.name = 'turgee_quiz_question_section[' + question.id + ']';
			row.appendChild(section);
		}

		// The question bank's editor, in a new tab so the paper being built
		// here is not left with unsaved changes.
		if (config.editUrl) {
			var edit = document.createElement('a');
			edit.className = 'tg-builder__edit';
			edit.href = config.editUrl.replace('__ID__', encodeURIComponent(question.id));
			edit.target = '_blank';
			edit.rel = 'noopener';
			edit.textContent = config.strings.edit;
			row.appendChild(edit);
		}

		row.appendChild(remove);
		row.appendChild(input);

		list.appendChild(row);
		makeDraggable(row);
		reflectEmpty();
	}

	function showMessage(message) {
		results.innerHTML = '';
		results.appendChild(text(document.createElement('p'), message));
	}

	function showResults(questions) {
		results.innerHTML = '';

		if (!questions.length) {
			showMessage(config.strings.none);
			return;
		}

		var ul = document.createElement('ul');
		ul.className = 'tg-builder__found';

		questions.forEach(function (question) {
			var li = document.createElement('li');

			var button = document.createElement('button');
			button.type = 'button';
			button.className = 'button';
			button.textContent = config.strings.add;
			button.addEventListener('click', function () {
				addRow(question);
				li.parentNode.removeChild(li);
			});

			var label = document.createElement('span');
			label.className = 'tg-builder__name';
			label.appendChild(text(document.createElement('span'), question.title));

			if (question.snippet) {
				var meta = document.createElement('span');
				meta.className = 'tg-builder__meta';
				meta.textContent = question.snippet;
				label.appendChild(meta);
			}

			li.appendChild(label);
			li.appendChild(button);
			ul.appendChild(li);
		});

		results.appendChild(ul);
	}

	function run(term) {
		if (term.length < 2) {
			showMessage(config.strings.short);
			return;
		}

		var mine = ++latest;

		showMessage(config.strings.searching);

		var body = new URLSearchParams();
		body.append('action', config.action);
		body.append('nonce', config.nonce);
		body.append('term', term);

		chosenIds().forEach(function (id) {
			body.append('exclude[]', id);
		});

		fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		}).then(function (response) {
			return response.json();
		}).then(function (payload) {
			// A stale answer. Dropped rather than rendered, so typing
			// "cell" then "cellular" cannot end up showing the results for
			// "cell" because they came back second.
			if (mine !== latest) {
				return;
			}

			if (!payload || !payload.success) {
				showMessage(config.strings.failed);
				return;
			}

			showResults(payload.data.questions || []);
		}).catch(function () {
			if (mine === latest) {
				showMessage(config.strings.failed);
			}
		});
	}

	if (search) {
		search.addEventListener('input', function () {
			window.clearTimeout(timer);

			var term = search.value.trim();

			// Debounced, because this queries 26,937 rows with a leading
			// wildcard and firing on every keystroke would run it eight times
			// to answer one question.
			timer = window.setTimeout(function () {
				run(term);
			}, 300);
		});

		// Enter in a search field inside the post form would otherwise submit
		// the post - saving a quiz because somebody pressed Enter to search.
		search.addEventListener('keydown', function (event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				window.clearTimeout(timer);
				run(search.value.trim());
			}
		});
	}

	Array.prototype.forEach.call(
		list.querySelectorAll('[data-tg-builder-step]'),
		makeDraggable
	);

	// A question written in the Studio's drawer: fetch its row the way a
	// search does, and put it on the paper unless it is already there. The
	// paper is saved by Update, as for a search pick. Adding the row marks
	// the quiz unsaved (builder-guard.js watches the list).
	document.addEventListener('turgee:question-saved', function (event) {
		var id = event.detail && Number(event.detail.id);

		if (!id || chosenIds().indexOf(String(id)) !== -1) {
			return;
		}

		var body = new URLSearchParams();
		body.append('action', config.action);
		body.append('nonce', config.nonce);
		body.append('ids[]', String(id));

		fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		}).then(function (response) {
			return response.json();
		}).then(function (payload) {
			var question = payload && payload.success && payload.data && payload.data.questions[0];

			if (!question) {
				throw new Error('no row');
			}

			if (chosenIds().indexOf(String(question.id)) === -1) {
				addRow(question);
			}
		}).catch(function () {
			// Saved in the bank all the same: say so, and how to add it.
			showMessage(config.strings.notAdded.replace('%d', String(id)));
		});
	});

	reflectEmpty();
}());

/**
 * Quiz settings: dim a value field while its "use the site default" box is
 * ticked.
 *
 * VISUAL ONLY - THE FIELD STAYS ENABLED
 *
 * A disabled input does not post at all, and QuizBuilder::saveSettings()
 * needs the quiz's own value to still arrive even while the box is ticked -
 * that is what lets unticking it later reveal exactly what was there
 * before, per the design's own "unlosable" rule. The server is what
 * actually decides whether a posted value gets written; this only stops an
 * editor typing into a field that will not be used, without hiding what it
 * still holds.
 */
(function () {
	'use strict';

	Array.prototype.forEach.call(document.querySelectorAll('[data-tg-setting-row]'), function (row) {
		var value   = row.querySelector('[data-tg-setting-value]');
		var default_ = row.querySelector('[data-tg-setting-default]');

		if (!value || !default_) {
			return;
		}

		function reflect() {
			row.classList.toggle('tg-quiz-settings__row--default', default_.checked);
		}

		default_.addEventListener('change', reflect);

		// Typing a value means "use this one": left ticked, the default would
		// win on save and the number typed would be thrown away without a word.
		value.addEventListener('input', function () {
			if (value.value !== '' && default_.checked) {
				default_.checked = false;
				reflect();
			}
		});

		reflect();
	});
}());

/**
 * A destructive button asks first. The message is the button's own
 * data-tg-confirm, so the server decides the words.
 */
(function () {
	'use strict';

	document.addEventListener('click', function (event) {
		var button = event.target.closest ? event.target.closest('[data-tg-confirm]') : null;

		if (button && !window.confirm(button.getAttribute('data-tg-confirm'))) {
			event.preventDefault();
		}
	});
}());
