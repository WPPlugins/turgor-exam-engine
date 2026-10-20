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

	reflectEmpty();
}());

/**
 * The question composer: add answer rows, and keep "single choice" single.
 *
 * A SEPARATE IIFE, ON PURPOSE. The builder above returns early when there is
 * no question list - a quiz post with no imported row draws no builder at all -
 * and the composer is not in that markup either, so this simply finds nothing
 * and stops. Sharing the closure would have tied one to the other's guard.
 */
(function () {
	'use strict';

	var answers = document.querySelector('[data-tg-answers]');

	if (!answers) {
		return;
	}

	var add = document.querySelector('[data-tg-add-answer]');
	var type = document.querySelector('[data-tg-q-type]');
	var cloze = document.querySelector('[data-tg-cloze]');
	var choice = document.querySelector('[data-tg-choice]');

	/**
	 * A fill-in-the-blank question is one sentence with braces in it; a choice
	 * question is a list of options. Showing both at once asks the editor to
	 * work out which half applies to them.
	 *
	 * Both keep posting while hidden - hiding a field does not remove it from
	 * the form - which is why the writer decides what to read from the TYPE
	 * rather than from what happens to be filled in.
	 */
	function showFieldsForType() {
		var current = type ? type.value : '';
		var isCloze = current === 'cloze_answer';

		if (cloze) {
			cloze.hidden = !isCloze;
		}

		if (choice) {
			// An essay has no rows at all: a student writes it, a teacher
			// marks it.
			choice.hidden = isCloze || current === 'essay' || current === 'true_false';

			// CSS keys off this: a free-answer row is something typed, so
			// it has no "Add image" button.
			choice.setAttribute('data-type', current);
		}

		// Words and fields that only make sense for one type - "Accepted
		// answers" and the range syntax for free answer, partial marks for
		// multiple choice. Hidden rather than removed, so they still post.
		// Each attribute holds a space-separated list of types.
		function listed(el, attribute) {
			return el.getAttribute(attribute).split(/\s+/).indexOf(current) !== -1;
		}

		Array.prototype.forEach.call(document.querySelectorAll('[data-tg-only-type]'), function (el) {
			el.hidden = !listed(el, 'data-tg-only-type');
		});

		Array.prototype.forEach.call(document.querySelectorAll('[data-tg-not-type]'), function (el) {
			el.hidden = listed(el, 'data-tg-not-type');
		});
	}

	/**
	 * Names have to stay unique across the whole form, and the index in the
	 * name is what groups a checkbox with its text box in $_POST. Counting the
	 * rows that exist would reuse an index after a row is removed.
	 */
	var next = answers.querySelectorAll('[data-tg-answer]').length;

	if (add) {
		add.addEventListener('click', function () {
			var row = answers.querySelector('[data-tg-answer]');

			if (!row) {
				return;
			}

			// Cloned from a row PHP rendered rather than built here, so the
			// markup, the classes and the accessible label cannot drift from
			// the ones above it.
			var copy = row.cloneNode(true);

			Array.prototype.forEach.call(copy.querySelectorAll('input'), function (input) {
				input.name = input.name.replace(/\[answers\]\[\d+\]/, '[answers][' + next + ']');
				input.checked = false;
				input.value = input.type === 'checkbox' ? '1' : '';

				// "Answer 1" is that row's own label; "Its match" and
				// "Second language" say what the box is for and stay.
				if (/\[text\]$/.test(input.name)) {
					input.placeholder = '';
				}
			});

			answers.appendChild(copy);
			next++;

			var field = copy.querySelector('input[type="text"]');

			if (field) {
				field.focus();
			}
		});
	}

	/**
	 * Single choice means ONE right answer, so ticking a second unticks the
	 * first.
	 *
	 * They stay checkboxes rather than becoming radios. A radio group cannot
	 * be cleared once a button is pressed, so an editor who ticked the wrong
	 * one could never get back to "none chosen" - and switching the type from
	 * multiple to single would have to rebuild every input's type attribute
	 * mid-form.
	 *
	 * The writer refuses a single-choice question with two correct answers, so
	 * this is the same rule enforced where it can be seen rather than after
	 * the save.
	 */
	answers.addEventListener('change', function (event) {
		var box = event.target;

		if (!box.hasAttribute || !box.hasAttribute('data-tg-correct') || !box.checked) {
			return;
		}

		if (!type || type.value !== 'single') {
			return;
		}

		Array.prototype.forEach.call(
			answers.querySelectorAll('[data-tg-correct]'),
			function (other) {
				if (other !== box) {
					other.checked = false;
				}
			}
		);
	});

	/**
	 * Switching to single choice with several ticked leaves only the first.
	 *
	 * Doing nothing here would let a form sit in a state the writer refuses,
	 * with the reason only arriving after Update.
	 */
	if (type) {
		type.addEventListener('change', showFieldsForType);

		type.addEventListener('change', function () {
			if (type.value !== 'single') {
				return;
			}

			var seen = false;

			Array.prototype.forEach.call(
				answers.querySelectorAll('[data-tg-correct]'),
				function (box) {
					if (!box.checked) {
						return;
					}

					if (seen) {
						box.checked = false;
					}

					seen = true;
				}
			);
		});
	}

	showFieldsForType();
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
 * "Add image" on the question composer - opens WordPress's own media
 * library and inserts the chosen image into whichever textarea the button
 * names, via QuizBuilder::mediaButton().
 *
 * wp.media(), NOT a file input of our own. Re-implementing upload, crop and
 * alt-text handling here would duplicate a flow WordPress already gets
 * right, and this is the same object the classic editor's own "Add Media"
 * button opens.
 *
 * A SEPARATE IIFE, same reasoning as the composer's own block above: this
 * finds nothing and quietly does nothing on a quiz post with no composer
 * drawn at all, rather than assuming the elements it wants exist.
 */
(function () {
	'use strict';

	var selector = '[data-tg-insert-media], [data-tg-insert-media-answer]';

	if (!document.querySelector(selector) || typeof wp === 'undefined' || !wp.media) {
		return;
	}

	function insertAtCursor(field, markup) {
		var start = field.selectionStart;
		var end = field.selectionEnd;

		if (typeof start !== 'number') {
			field.value += markup;
			return;
		}

		field.value = field.value.slice(0, start) + markup + field.value.slice(end);
		field.selectionStart = field.selectionEnd = start + markup.length;
		field.focus();
	}

	/**
	 * The field a button writes into. Question, explanation and the like
	 * name theirs by id; an answer row's button has no id to name, because
	 * "Add another answer" clones the row - it writes into the [text] box of
	 * the row it sits in.
	 */
	function targetFor(button) {
		if (button.hasAttribute('data-tg-insert-media-answer')) {
			var row = button.closest('[data-tg-answer]');

			return row ? row.querySelector('input[name$="[text]"]') : null;
		}

		return document.getElementById(button.getAttribute('data-tg-insert-media'));
	}

	// ONE frame, opened lazily and reused - wp.media() is not free to
	// construct - remembering which field the click came from. Listening on
	// the document rather than on each button is what reaches answer rows
	// cloned after this ran.
	var frame = null;
	var target = null;

	document.addEventListener('click', function (event) {
		var button = event.target.closest(selector);

		if (!button) {
			return;
		}

		event.preventDefault();
		target = targetFor(button);

		if (!target) {
			return;
		}

		if (!frame) {
			frame = wp.media({ multiple: false });

			frame.on('select', function () {
				var attachment = frame.state().get('selection').first().toJSON();
				var alt = String(attachment.alt || '').replace(/"/g, '&quot;');

				if (target) {
					insertAtCursor(target, '<img src="' + attachment.url + '" alt="' + alt + '">');
				}
			});
		}

		frame.open();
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
