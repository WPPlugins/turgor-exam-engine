/**
 * The quiz player.
 *
 * DELIBERATELY THIN
 *
 * Every decision that can be wrong lives in PHP, under test: whether the
 * player renders at all, what a student is told when it will not, what the
 * boot payload may contain, whether an answer is right, what a paper scores.
 * This file draws and sequences. That split is the whole reason it is safe for
 * the test suite not to reach in here - see Render\QuizPlayer.
 *
 * IT NEVER DECIDES ANYTHING ABOUT MARKS
 *
 * It cannot: the paper it is given carries no answer key, on purpose, and in
 * four separate ways (PaperReader explains all four). Correctness arrives only
 * in the review, and only after the server has graded. If this file ever grew
 * a comparison between what a student picked and what is right, the paper
 * would have had to start carrying the key - which is the exact property the
 * whole server-side grading exercise exists to buy.
 *
 * ANSWERS GO UP AS THEY ARE GIVEN
 *
 * Not batched at submit. A dropped connection or a flat battery must not cost
 * a student the answers they already gave, and they cannot re-sit from memory
 * what they have already read.
 *
 * No dependencies, no build step, no jQuery.
 */
(function () {
	'use strict';

	/** How long to wait after the last click before saving that question. */
	var SAVE_DEBOUNCE_MS = 400;

	function el(tag, className, text) {
		var node = document.createElement(tag);

		if (className) {
			node.className = className;
		}

		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}

		return node;
	}

	/**
	 * Author-written HTML, inserted as HTML.
	 *
	 * Question and answer bodies came out of LearnDash, where they were written
	 * by whoever builds the courses - the same people and the same trust level
	 * as post content, and it is full of the markup that makes a question a
	 * question: superscripts in formulae, images of diagrams, tables. Escaping
	 * it would render "<sup>2</sup>" on screen and turn every chemistry
	 * question into nonsense.
	 *
	 * So this is the same trust boundary the_content already sits on, and it is
	 * the ONLY place in this file where a string is treated as markup.
	 * Everything a student types or picks is a number.
	 */
	function html(node, markup) {
		node.innerHTML = markup === null || markup === undefined ? '' : String(markup);

		return node;
	}

	function format(template, values) {
		return String(template).replace(/%(\d+)\$s|%s/g, function (match, index) {
			return String(index ? values[Number(index) - 1] : values[0]);
		});
	}

	/**
	 * Whether a question's title says anything its text does not.
	 *
	 * A question written without a title gets one copied from the start of
	 * its text, and printing both showed every such question twice. Shown
	 * only when it differs from the text - a real heading like "Q12 (2019)".
	 */
	function titleAddsSomething(question) {
		if (!question.title) {
			return false;
		}

		var plain = function (value) {
			var box = document.createElement('div');
			box.innerHTML = String(value || '');

			return (box.textContent || '').replace(/\s+/g, ' ').trim().toLowerCase();
		};

		var title = plain(question.title).replace(/(\u2026|\.\.\.)$/, '').trim();

		return title !== '' && plain(question.text).indexOf(title) !== 0;
	}

	function Player(root) {
		this.root = root;
		this.config = JSON.parse(root.getAttribute('data-tg-quiz') || '{}');
		this.text = this.config.strings || {};
		this.paper = null;
		this.result = null;
		this.page = 0;
		this.deadline = null;
		this.ticker = null;
		this.saves = {};
		this.submitting = false;

		// Set only once a review has been drawn - see drawReview. Null here
		// so reportControl() has something falsy to test rather than reading
		// an undefined property off a player that never reached the review.
		this.reviewAttemptId = null;
	}

	Player.prototype.request = function (method, path, body) {
		var self = this;

		return fetch(this.config.root + path, {
			method: method,
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': this.config.nonce
			},
			body: body === undefined ? undefined : JSON.stringify(body)
		}).then(function (response) {
			return response.json().catch(function () {
				return null;
			}).then(function (data) {
				if (response.ok) {
					return data;
				}

				var error = new Error((data && data.message) || self.text.error);

				error.code = data && data.code;
				error.status = response.status;

				throw error;
			});
		});
	};

	Player.prototype.clear = function () {
		while (this.root.firstChild) {
			this.root.removeChild(this.root.firstChild);
		}
	};

	/**
	 * @param retry Optional. A function to offer as "Try again".
	 */
	Player.prototype.fail = function (error, retry) {
		// A stale nonce is the one failure with a specific instruction behind
		// it. The shell carries a nonce that expires, and after a long sit on
		// an open tab the answer is "reload", not "try again" - which would
		// fail identically for ever. So a stale nonce gets no retry button.
		var stale = error && (error.code === 'rest_cookie_invalid_nonce' || error.status === 403);

		this.clear();

		var box = el('div', 'tg-quiz__notice',
			stale ? this.text.stale : (error && error.message) || this.text.error);

		this.root.appendChild(box);

		if (stale || !retry) {
			return;
		}

		// A submit that failed on a flaky connection must be repeatable. Without
		// this the student is holding a finished paper, a message, and no way to
		// hand it in - and the answers are all already recorded, so the only
		// thing missing is the request that grades them.
		var again = el('button', 'tg-quiz__button tg-quiz__button--retry', this.text.retry);

		again.type = 'button';
		again.addEventListener('click', function () {
			again.disabled = true;
			retry();
		});

		this.root.appendChild(again);
	};

	// -----------------------------------------------------------------
	// Before the paper
	// -----------------------------------------------------------------

	Player.prototype.intro = function () {
		this.clear();

		var box = el('div', 'tg-quiz__intro');
		var resuming = !!this.config.openAttempt;

		// No title here - the theme already prints the quiz post's own
		// title above this shell (see the live page); repeating it would
		// be the exact "twice is worse than once in the wrong place"
		// mistake CourseContent/CourseInfobar were built to avoid.
		var meta = this.introMeta();

		if (meta.childNodes.length) {
			box.appendChild(meta);
		}

		// Only when the quiz is actually limited. "Attempt 3 of unlimited" is
		// noise, and NULL max means unlimited - see QuizAttempt::availability.
		if (this.config.attemptsMax) {
			box.appendChild(el('p', 'tg-quiz__attempts', format(this.text.attempt, [
				this.config.attemptsUsed + 1,
				this.config.attemptsMax
			])));
		}

		var button = el('button', 'tg-quiz__button tg-quiz__button--start',
			resuming ? this.text.resume : this.text.start);

		button.type = 'button';

		var self = this;

		button.addEventListener('click', function () {
			button.disabled = true;
			self.begin();
		});

		box.appendChild(button);
		this.root.appendChild(box);
	};

	/**
	 * What the quiz asks of a student, before they have committed to an
	 * attempt: how many questions, how long they get, what passes. Never
	 * anything about the paper's own content - see bootData()'s docblock
	 * for why the shell can carry this and never the paper itself.
	 *
	 * A student who saw only a bare Start button was choosing whether to
	 * begin a timed, negatively-marked, fifty-question paper blind.
	 */
	Player.prototype.introMeta = function () {
		var list = el('ul', 'tg-quiz__meta');

		if (this.config.questionCount) {
			list.appendChild(el('li', 'tg-quiz__meta-item',
				(Number(this.config.questionCount) === 1 ? this.text.questionOne : format(this.text.questions, [this.config.questionCount]))));
		}

		if (this.config.timeLimit) {
			list.appendChild(el('li', 'tg-quiz__meta-item',
				format(this.text.timeLimit, [this.asClock(this.config.timeLimit)])));
		}

		if (this.config.passingPercent !== null && this.config.passingPercent !== undefined) {
			list.appendChild(el('li', 'tg-quiz__meta-item',
				format(this.text.passMark, [this.config.passingPercent])));
		}

		return list;
	};

	/**
	 * Start OR resume - one call, because the server already treats them as one
	 * question. QuizAttempt::start() hands back an attempt that is still open
	 * rather than opening a second, so a student who closed the tab gets their
	 * own paper back with the answers already on it, and the allowance is not
	 * charged twice.
	 */
	Player.prototype.begin = function () {
		var self = this;

		this.request('POST', '/quizzes/' + this.config.quizPostId + '/attempts')
			.then(function (paper) {
				self.paper = paper;
				self.page = 0;
				self.startClock();
				self.draw();
			})
			.catch(function (error) {
				self.fail(error, function () {
					self.begin();
				});
			});
	};

	// -----------------------------------------------------------------
	// The clock
	// -----------------------------------------------------------------

	/**
	 * Counted down from the server's figure, never from the quiz's time limit.
	 *
	 * `seconds_remaining` is computed from ends_at, which was stamped when the
	 * attempt was created. A student who closes the tab for ten minutes comes
	 * back to ten fewer minutes rather than a fresh clock - and it is the
	 * server that refuses a late answer, so a client clock that drifts or is
	 * tampered with changes what is displayed and nothing that is marked.
	 */
	Player.prototype.startClock = function () {
		if (!this.paper || this.paper.seconds_remaining === null) {
			return;
		}

		this.deadline = Date.now() + this.paper.seconds_remaining * 1000;

		var self = this;

		this.ticker = window.setInterval(function () {
			self.tick();
		}, 1000);
	};

	Player.prototype.stopClock = function () {
		if (this.ticker) {
			window.clearInterval(this.ticker);
			this.ticker = null;
		}
	};

	Player.prototype.tick = function () {
		var left = this.remaining();
		var node = this.root.querySelector('.tg-quiz__clock-value');

		if (node) {
			node.textContent = this.asClock(left);
		}

		if (left > 0) {
			return;
		}

		// Out of time. Submitting is the only thing left that helps: the paper
		// is graded from what is already recorded, so an abandoned attempt
		// scores nothing while a submitted one scores what they answered.
		this.stopClock();
		this.submit(true);
	};

	Player.prototype.remaining = function () {
		return this.deadline === null ? null : Math.max(0, Math.round((this.deadline - Date.now()) / 1000));
	};

	Player.prototype.asClock = function (seconds) {
		var minutes = Math.floor(seconds / 60);
		var rest = seconds % 60;

		return (minutes < 10 ? '0' : '') + minutes + ':' + (rest < 10 ? '0' : '') + rest;
	};

	// -----------------------------------------------------------------
	// The paper
	// -----------------------------------------------------------------

	Player.prototype.pages = function () {
		var perPage = Number(this.paper.questions_per_page) || 0;
		var all = this.paper.questions;

		if (perPage <= 0) {
			return [all];
		}

		var pages = [];

		for (var i = 0; i < all.length; i += perPage) {
			pages.push(all.slice(i, i + perPage));
		}

		return pages.length ? pages : [[]];
	};

	Player.prototype.draw = function () {
		this.clear();

		var pages = this.pages();
		var current = pages[Math.min(this.page, pages.length - 1)] || [];

		this.root.appendChild(this.header());

		var list = el('ol', 'tg-quiz__questions');
		var offset = 0;
		var titles = this.sectionTitles();
		var shown = null;

		for (var p = 0; p < this.page; p++) {
			offset += pages[p].length;
		}

		for (var i = 0; i < current.length; i++) {
			// A heading over each run of one section's questions, and again
			// at the top of a page so a student always knows which part of
			// the paper they are in.
			if (titles && current[i].section_id !== shown) {
				shown = current[i].section_id;

				if (list.childNodes.length) {
					this.root.appendChild(list);
					list = el('ol', 'tg-quiz__questions');
				}

				if (titles[shown]) {
					this.root.appendChild(el('h3', 'tg-quiz__section', titles[shown]));
				}
			}

			list.appendChild(this.question(current[i], offset + i + 1));
		}

		this.root.appendChild(list);
		this.root.appendChild(this.pager(pages.length));
	};

	/**
	 * section id => title, or null when the paper has fewer than two
	 * sections - one heading over the whole paper says nothing the quiz
	 * title does not.
	 */
	Player.prototype.sectionTitles = function () {
		var sections = this.paper.sections || [];

		if (sections.length < 2) {
			return null;
		}

		var titles = {};

		for (var i = 0; i < sections.length; i++) {
			titles[sections[i].id] = sections[i].title;
		}

		return titles;
	};

	Player.prototype.header = function () {
		var head = el('div', 'tg-quiz__header');

		head.appendChild(el('h2', 'tg-quiz__title', this.paper.title || this.config.title));

		var meta = el('div', 'tg-quiz__meta');

		meta.appendChild(el('span', 'tg-quiz__progress', this.answeredLabel()));

		if (this.deadline !== null) {
			var clock = el('span', 'tg-quiz__clock');

			clock.appendChild(el('span', 'tg-quiz__clock-label', this.text.timeLeft));
			clock.appendChild(el('span', 'tg-quiz__clock-value', this.asClock(this.remaining())));
			meta.appendChild(clock);
		}

		head.appendChild(meta);

		// negative_rate is a share of each question's marks (0.25 = a
		// quarter). Questions with their own penalty say so on the question.
		if (this.paper.negative_marking && Number(this.paper.negative_rate) > 0) {
			head.appendChild(el(
				'p',
				'tg-quiz__negative',
				format(this.text.penaltyShare, [Math.round(Number(this.paper.negative_rate) * 10000) / 100 + '%'])
			));
		}

		return head;
	};

	Player.prototype.answeredLabel = function () {
		var done = 0;

		for (var i = 0; i < this.paper.questions.length; i++) {
			var question = this.paper.questions[i];

			if (isAnswered(question)) {
				done++;
			}
		}

		return format(this.text.answered, [done, this.paper.questions.length]);
	};

	/**
	 * A gap question counts as answered once ANY gap has something in it.
	 *
	 * Matching ClozeTemplate::attempted() on the server, which is what decides
	 * whether the paper records this as answered or blank - and under negative
	 * marking that is the difference between nothing and a penalty. Two
	 * definitions of "answered" would show a student a count that disagreed
	 * with the one they were marked on.
	 */
	function isAnswered(question) {
		if (question.free_text || question.gaps) {
			return hasTyped(question.filled);
		}

		// A matching answer is one slot per item, -1 for "not matched yet".
		if (question.matrix) {
			return question.selected.some(function (slot) {
				return slot >= 0;
			});
		}

		return question.selected.length > 0;
	}

	function hasTyped(filled) {
		for (var i = 0; i < (filled || []).length; i++) {
			if (String(filled[i]).trim() !== '') {
				return true;
			}
		}

		return false;
	}

	Player.prototype.refreshProgress = function () {
		var node = this.root.querySelector('.tg-quiz__progress');

		if (node) {
			node.textContent = this.answeredLabel();
		}
	};

	Player.prototype.question = function (question, number) {
		var item = el('li', 'tg-quiz__question');

		item.setAttribute('data-question', question.id);

		var head = el('div', 'tg-quiz__question-head');

		head.appendChild(el('span', 'tg-quiz__number', format(this.text.questionOf, [
			number,
			this.paper.questions.length
		])));

		// Marks and penalty are shown deliberately. Under negative marking a
		// student cannot decide whether to attempt a question without knowing
		// what a wrong answer costs, and a scheme that hides the cost is not a
		// scheme, it is a trap.
		head.appendChild(el('span', 'tg-quiz__marks', format(
			Number(question.points) === 1 && this.text.mark ? this.text.mark : this.text.marks,
			[question.points]
		)));

		if (this.paper.negative_marking && question.penalty) {
			head.appendChild(el('span', 'tg-quiz__penalty', format(this.text.penalty, [
				'-' + question.penalty
			])));
		}

		item.appendChild(head);

		if (titleAddsSomething(question)) {
			item.appendChild(el('h3', 'tg-quiz__question-title', question.title));
		}

		item.appendChild(html(el('div', 'tg-quiz__question-text'), question.text));

		if (question.essay) {
			item.appendChild(el('p', 'tg-quiz__instruction', this.text.writeEssay));
			item.appendChild(this.essayBox(question));
		} else if (question.free_text) {
			item.appendChild(el('p', 'tg-quiz__instruction', this.text.typeAnswer));
			item.appendChild(this.freeText(question));
		} else if (question.sortable) {
			item.appendChild(el('p', 'tg-quiz__instruction', this.text.putInOrder));
			item.appendChild(this.sorter(question));
		} else if (question.matrix) {
			item.appendChild(el('p', 'tg-quiz__instruction', this.text.matchEach));
			item.appendChild(this.matcher(question));
		} else if (question.scale) {
			item.appendChild(el('p', 'tg-quiz__instruction', this.text.rateIt));
			item.appendChild(this.options(question));
		} else if (question.gaps) {
			item.appendChild(el('p', 'tg-quiz__instruction', this.text.fillGaps));
			item.appendChild(this.gaps(question));
		} else {
			item.appendChild(el(
				'p',
				'tg-quiz__instruction',
				question.multiple ? this.text.chooseMany : this.text.chooseOne
			));

			item.appendChild(this.options(question));
		}

		if (question.hint) {
			var hint = el('details', 'tg-quiz__hint');

			hint.appendChild(el('summary', null, this.text.hint));
			hint.appendChild(html(el('div', 'tg-quiz__hint-body'), question.hint));
			item.appendChild(hint);
		}

		item.appendChild(el('p', 'tg-quiz__save-state'));

		return item;
	};

	/**
	 * A fill-in-the-blank sentence, drawn as text with inputs in the gaps.
	 *
	 * The server sends `cloze` with every gap already replaced by [[gap]] - the
	 * raw template has the correct words written into it in braces, and it is
	 * never sent. So this splits on a placeholder and cannot reconstruct
	 * anything it was not given.
	 *
	 * Split on TEXT, inserted as text. Everywhere else in this file question
	 * bodies go in as author-written HTML; here the string is being cut up and
	 * rejoined around inputs, and a fragment of HTML cut at an arbitrary point
	 * is not HTML any more.
	 */
	Player.prototype.gaps = function (question) {
		var wrap = el('div', 'tg-quiz__cloze');
		var parts = String(question.cloze || '').split('[[gap]]');
		var self = this;

		for (var i = 0; i < parts.length; i++) {
			wrap.appendChild(el('span', 'tg-quiz__cloze-text', parts[i]));

			// One fewer gap than there are pieces of text around them.
			if (i === parts.length - 1) {
				break;
			}

			(function (index) {
				var input = document.createElement('input');

				input.type = 'text';
				input.className = 'tg-quiz__gap';
				input.autocomplete = 'off';
				input.setAttribute('aria-label', format(self.text.gapNumber, [index + 1]));
				input.value = question.filled[index] || '';

				input.addEventListener('input', function () {
					self.fill(question, wrap);
				});

				wrap.appendChild(input);
			}(i));
		}

		return wrap;
	};

	Player.prototype.fill = function (question, wrap) {
		var inputs = wrap.querySelectorAll('.tg-quiz__gap');
		var typed = [];

		// EVERY input, including the empty ones. The position in this list is
		// which gap it answers, so skipping a blank would shift every later
		// answer onto the wrong gap.
		for (var i = 0; i < inputs.length; i++) {
			typed.push(inputs[i].value);
		}

		question.filled = typed;

		this.refreshProgress();
		this.queueSave(question.id, null, typed);
	};

	/**
	 * A free-answer question: one plain text input, saved through the exact
	 * same `filled` array `gaps()`/`fill()` already use for cloze - a
	 * free-answer question is simply that array's one-element case, and
	 * QuizAttempt::saveAnswer() on the server already reads $filled[0] for
	 * this type. No new save plumbing needed.
	 */
	Player.prototype.freeText = function (question) {
		var wrap = el('div', 'tg-quiz__free-text');
		var self = this;
		var input = document.createElement('input');

		input.type = 'text';
		input.className = 'tg-quiz__free-input';
		input.autocomplete = 'off';
		input.value = (question.filled || [])[0] || '';

		input.addEventListener('input', function () {
			question.filled = [input.value];

			self.refreshProgress();
			self.queueSave(question.id, null, question.filled);
		});

		wrap.appendChild(input);

		return wrap;
	};

	/**
	 * An essay: a text area, saved through `filled` like a free answer.
	 */
	Player.prototype.essayBox = function (question) {
		var wrap = el('div', 'tg-quiz__essay');
		var self = this;
		var input = document.createElement('textarea');

		input.className = 'tg-quiz__essay-input';
		input.rows = 8;
		input.value = (question.filled || [])[0] || '';

		input.addEventListener('input', function () {
			question.filled = [input.value];

			self.refreshProgress();
			self.queueSave(question.id, null, question.filled);
		});

		wrap.appendChild(input);

		return wrap;
	};

	/**
	 * A sorting question: the items, with buttons to move each up or down.
	 *
	 * Buttons rather than drag and drop, so it works the same with a finger,
	 * a mouse and a keyboard. The server sent SLOTS (`position`), never the
	 * items' real order, and `selected` is the student's order of slots.
	 * Untouched, the question is unanswered: the starting order is the
	 * shuffle, not an answer.
	 */
	Player.prototype.sorter = function (question) {
		var wrap = el('ol', 'tg-quiz__sort');
		var self = this;
		var text = {};
		var order = [];

		for (var i = 0; i < question.sortable.length; i++) {
			text[question.sortable[i].position] = question.sortable[i].text;
			order.push(question.sortable[i].position);
		}

		if (question.selected.length === order.length) {
			order = question.selected.slice();
		}

		function move(from, to) {
			var slot = order.splice(from, 1)[0];

			order.splice(to, 0, slot);
			question.selected = order.slice();

			draw();
			self.refreshProgress();
			self.queueSave(question.id, question.selected, null);

			// Keep focus on the button that was pressed, on the item's new row.
			var buttons = wrap.querySelectorAll('.tg-quiz__sort-item')[to];

			if (buttons) {
				var again = buttons.querySelector(to < from ? '.tg-quiz__sort-up' : '.tg-quiz__sort-down')
					|| buttons.querySelector('button');

				if (again) {
					again.focus();
				}
			}
		}

		function draw() {
			while (wrap.firstChild) {
				wrap.removeChild(wrap.firstChild);
			}

			order.forEach(function (slot, index) {
				var row = el('li', 'tg-quiz__sort-item');

				row.appendChild(html(el('span', 'tg-quiz__sort-text'), text[slot]));

				var up = el('button', 'tg-quiz__sort-up', '↑');
				up.type = 'button';
				up.disabled = index === 0;
				up.setAttribute('aria-label', self.text.moveUp);
				up.addEventListener('click', function () {
					move(index, index - 1);
				});

				var down = el('button', 'tg-quiz__sort-down', '↓');
				down.type = 'button';
				down.disabled = index === order.length - 1;
				down.setAttribute('aria-label', self.text.moveDown);
				down.addEventListener('click', function () {
					move(index, index + 1);
				});

				row.appendChild(up);
				row.appendChild(down);
				wrap.appendChild(row);
			});
		}

		draw();

		return wrap;
	};

	/**
	 * A matching question: each item with a list of the (shuffled) matches.
	 * `selected[i]` is the slot chosen for item i, -1 for none yet.
	 */
	Player.prototype.matcher = function (question) {
		var wrap = el('div', 'tg-quiz__match');
		var self = this;
		var selects = [];

		question.matrix.items.forEach(function (itemRow, index) {
			var row = el('label', 'tg-quiz__match-row');
			var select = document.createElement('select');
			var none = document.createElement('option');

			none.value = '-1';
			none.textContent = self.text.chooseMatch;
			select.appendChild(none);

			question.matrix.matches.forEach(function (match) {
				var option = document.createElement('option');

				option.value = String(match.position);
				// A partner may carry HTML from the editor; an <option> can
				// only show text, so it is read as text.
				option.textContent = stripTags(match.text);
				select.appendChild(option);
			});

			select.value = String(question.selected[index] !== undefined ? question.selected[index] : -1);

			select.addEventListener('change', function () {
				question.selected = selects.map(function (s) {
					return Number(s.value);
				});

				self.refreshProgress();
				self.queueSave(question.id, question.selected, null);
			});

			selects.push(select);

			row.appendChild(html(el('span', 'tg-quiz__match-item'), itemRow.text));
			row.appendChild(select);
			wrap.appendChild(row);
		});

		return wrap;
	};

	// DOMParser, not innerHTML on a scratch element: a parsed document is
	// inert, so nothing in the markup (an <img onerror>) can run.
	function stripTags(markup) {
		return new DOMParser().parseFromString(String(markup), 'text/html').body.textContent || '';
	}

	Player.prototype.options = function (question) {
		var wrap = el('div', 'tg-quiz__options');
		var self = this;
		var name = 'tg-q-' + question.id;

		for (var i = 0; i < question.answers.length; i++) {
			(function (answer) {
				var label = el('label', 'tg-quiz__option');
				var input = document.createElement('input');

				input.type = question.multiple ? 'checkbox' : 'radio';
				input.name = name;
				input.value = answer.position;
				input.checked = question.selected.indexOf(answer.position) !== -1;

				input.addEventListener('change', function () {
					self.choose(question, wrap);
				});

				label.appendChild(input);
				label.appendChild(html(el('span', 'tg-quiz__option-text'), answer.text));
				wrap.appendChild(label);
			}(question.answers[i]));
		}

		// Clearing is a real answer, not an absence of one. Under negative
		// marking the difference between a blank and a wrong guess is the
		// difference between nothing and a penalty, and a radio group cannot be
		// unset by clicking it.
		var clear = el('button', 'tg-quiz__clear', this.text.clear);

		clear.type = 'button';
		clear.addEventListener('click', function () {
			var inputs = wrap.querySelectorAll('input');

			for (var i = 0; i < inputs.length; i++) {
				inputs[i].checked = false;
			}

			self.choose(question, wrap);
		});

		wrap.appendChild(clear);

		return wrap;
	};

	Player.prototype.choose = function (question, wrap) {
		var inputs = wrap.querySelectorAll('input');
		var picked = [];

		for (var i = 0; i < inputs.length; i++) {
			if (inputs[i].checked) {
				picked.push(Number(inputs[i].value));
			}
		}

		question.selected = picked;

		this.refreshProgress();
		this.queueSave(question.id, picked, null);
	};

	// -----------------------------------------------------------------
	// Saving
	// -----------------------------------------------------------------

	/**
	 * Debounced per question, and serialised per question.
	 *
	 * Debounced because a student ticking three boxes on a multiple-answer
	 * question should send one request, not three. Serialised because two
	 * requests for the same question in flight at once can land in either
	 * order, and the one that lands last wins - which would mean an earlier
	 * choice quietly overwriting a later one.
	 */
	/**
	 * @param picked Answer positions, or null for a fill-in-the-blank question.
	 * @param typed  Gap answers, or null for a choice question.
	 */
	Player.prototype.queueSave = function (questionId, picked, typed) {
		var self = this;
		var state = this.saves[questionId];

		if (!state) {
			state = this.saves[questionId] = { timer: null, next: null, chain: Promise.resolve() };
		}

		state.next = { selected: picked || [], filled: typed || [] };

		if (state.timer) {
			window.clearTimeout(state.timer);
		}

		state.timer = window.setTimeout(function () {
			state.timer = null;
			self.flush(questionId);
		}, SAVE_DEBOUNCE_MS);

		this.saveState(questionId, this.text.saving, 'saving');
	};

	/**
	 * Returns a promise that settles when this question has nothing left to
	 * send, so submit() can wait for it rather than racing it.
	 */
	Player.prototype.flush = function (questionId) {
		var self = this;
		var state = this.saves[questionId];

		if (!state) {
			return Promise.resolve();
		}

		if (state.next === null) {
			return state.chain;
		}

		var sending = state.next;

		state.next = null;

		// Appended to the chain rather than fired immediately. Two requests for
		// the same question in flight at once can land in either order, and the
		// one that lands last wins - which would mean an earlier choice quietly
		// overwriting a later one.
		state.chain = state.chain.then(function () {
			return self.request('POST', '/attempts/' + self.paper.attempt_id + '/answers', {
				// Number(), because a for-in key arrives as a string and the
				// route validates an integer.
				question_id: Number(questionId),

				// Both always sent. The SERVER decides which one applies, from
				// the question's type - a client that got to choose by sending
				// one and not the other would be choosing how its own answer
				// is marked.
				selected: sending.selected,
				filled: sending.filled
			}).then(function () {
				self.saveState(questionId, self.text.saved, 'saved');
			}).catch(function (error) {
				// The server has just told us the clock ran out. It is the
				// authority on that - our countdown is only a display - so stop
				// pretending the paper is still open.
				if (error && error.code === 'tg_attempt_expired') {
					self.stopClock();
					self.expire();

					return;
				}

				// Caught, so the chain survives. A failed save must not stop
				// the next answer from being sent.
				self.saveState(questionId, self.text.saveFailed, 'failed');
			});
		});

		return state.chain;
	};

	/**
	 * Everything still queued or in flight, sent and waited for.
	 *
	 * The reason submit() cannot simply cancel the timers: the last box a
	 * student ticks before reaching for Submit is inside the debounce window,
	 * and cancelling it would drop exactly the answer they just gave.
	 */
	Player.prototype.settleSaves = function () {
		var waiting = [];

		for (var id in this.saves) {
			if (!Object.prototype.hasOwnProperty.call(this.saves, id)) {
				continue;
			}

			var state = this.saves[id];

			if (state.timer) {
				window.clearTimeout(state.timer);
				state.timer = null;
			}

			waiting.push(this.flush(id));
		}

		return Promise.all(waiting);
	};

	Player.prototype.saveState = function (questionId, message, kind) {
		var item = this.root.querySelector('[data-question="' + questionId + '"] .tg-quiz__save-state');

		if (!item) {
			return;
		}

		item.textContent = message;
		item.className = 'tg-quiz__save-state tg-quiz__save-state--' + kind;
	};

	Player.prototype.expire = function () {
		var banner = this.root.querySelector('.tg-quiz__expired');

		if (banner) {
			return;
		}

		banner = el('div', 'tg-quiz__expired', this.text.expired);
		this.root.insertBefore(banner, this.root.firstChild);
	};

	// -----------------------------------------------------------------
	// Moving about, and finishing
	// -----------------------------------------------------------------

	Player.prototype.pager = function (pageCount) {
		var bar = el('div', 'tg-quiz__pager');
		var self = this;

		if (this.page > 0) {
			var back = el('button', 'tg-quiz__button tg-quiz__button--prev', this.text.previous);

			back.type = 'button';
			back.addEventListener('click', function () {
				self.page--;
				self.draw();
			});

			bar.appendChild(back);
		}

		if (this.page < pageCount - 1) {
			var next = el('button', 'tg-quiz__button tg-quiz__button--next', this.text.next);

			next.type = 'button';
			next.addEventListener('click', function () {
				self.page++;
				self.draw();
			});

			bar.appendChild(next);
		}

		var submit = el('button', 'tg-quiz__button tg-quiz__button--submit', this.text.submit);

		submit.type = 'button';
		submit.addEventListener('click', function () {
			if (window.confirm(self.text.confirm)) {
				submit.disabled = true;
				self.submit(false);
			}
		});

		bar.appendChild(submit);

		return bar;
	};

	/**
	 * Carries no answers - everything being graded is already recorded, which
	 * is what makes the score something the server measured rather than
	 * something this file asserted.
	 *
	 * Anything still queued is flushed first, so the last click before the
	 * button is not the one that gets lost.
	 */
	Player.prototype.submit = function (automatic) {
		var self = this;

		// window.confirm BLOCKS, and timers queue up behind it. A student who
		// sat on the confirmation until the clock ran out would come back to a
		// manual submit and a queued auto-submit, one behind the other. The
		// server is idempotent about it - a graded attempt returns its existing
		// result - so this guard is about not drawing the result screen twice.
		if (this.submitting) {
			return;
		}

		this.submitting = true;

		this.stopClock();

		if (automatic) {
			this.clear();
			this.root.appendChild(el('div', 'tg-quiz__notice', this.text.timeUp));
		}

		// Waited for, not cancelled. If the clock ran out mid-save the server
		// will refuse that answer, which is correct and is its call to make -
		// but the answers given before it must still be on the paper when it is
		// graded.
		this.settleSaves()
			.then(function () {
				return self.request('POST', '/attempts/' + self.paper.attempt_id + '/submit');
			})
			.then(function (result) {
				self.result = result;
				self.showResult();
			})
			.catch(function (error) {
				// Released, so the retry below is a retry and not a no-op.
				self.submitting = false;

				self.fail(error, function () {
					self.submit(automatic);
				});
			});
	};

	Player.prototype.showResult = function () {
		this.clear();

		var box = el('div', 'tg-quiz__result tg-quiz__result--' + (this.result.passed ? 'pass' : 'fail'));

		box.appendChild(el('h2', 'tg-quiz__result-heading', this.result.passed ? this.text.passed : this.text.failed));

		box.appendChild(el('p', 'tg-quiz__score', format(this.text.score, [
			this.result.score,
			this.result.max_score
		])));

		var counts = el('ul', 'tg-quiz__counts');

		counts.appendChild(el('li', 'tg-quiz__count tg-quiz__count--correct',
			this.text.correct + ': ' + this.result.correct));
		counts.appendChild(el('li', 'tg-quiz__count tg-quiz__count--wrong',
			this.text.wrong + ': ' + this.result.wrong));
		counts.appendChild(el('li', 'tg-quiz__count tg-quiz__count--blank',
			this.text.blank + ': ' + this.result.unanswered));

		box.appendChild(counts);

		if (Number(this.result.pending) > 0) {
			box.appendChild(el('p', 'tg-quiz__pending', (this.result.pending === 1 ? this.text.awaitingNoteOne : format(this.text.awaitingNote, [this.result.pending]))));
		}

		var review = el('button', 'tg-quiz__button tg-quiz__button--review', this.text.review);
		var self = this;

		review.type = 'button';
		review.addEventListener('click', function () {
			review.disabled = true;
			self.showReview();
		});

		box.appendChild(review);
		this.root.appendChild(box);
	};

	// -----------------------------------------------------------------
	// Review - the only screen that has ever seen the answer key
	// -----------------------------------------------------------------

	Player.prototype.showReview = function () {
		var self = this;

		this.request('GET', '/attempts/' + this.result.attempt_id + '/review')
			.then(function (review) {
				self.drawReview(review);
			})
			.catch(function (error) {
				self.fail(error, function () {
					self.showReview();
				});
			});
	};

	Player.prototype.drawReview = function (review) {
		this.clear();

		// Which paper these questions came off. A question report must name
		// it - the server refuses one for an attempt that is not the
		// caller's, which is what stops anyone reporting question ids they
		// guessed rather than sat. Read from the review's own payload, never
		// from this.result, because a review can be reached for an older
		// attempt than the one just submitted.
		this.reviewAttemptId = review.attempt_id;

		var box = el('div', 'tg-quiz__review');

		box.appendChild(el('h2', 'tg-quiz__result-heading', format(this.text.score, [
			review.score,
			review.max_score
		])));

		var list = el('ol', 'tg-quiz__questions tg-quiz__questions--review');

		for (var i = 0; i < review.questions.length; i++) {
			list.appendChild(this.reviewQuestion(review.questions[i], i + 1, review.questions.length));
		}

		box.appendChild(list);
		this.root.appendChild(box);
	};

	Player.prototype.reviewQuestion = function (question, number, total) {
		var verdict = question.answered ? (question.is_correct ? 'correct' : 'wrong') : 'blank';

		// An essay nobody has marked yet is neither right nor wrong.
		if (question.essay && question.answered && !question.essay.marked) {
			verdict = 'awaiting';
		}
		var item = el('li', 'tg-quiz__question tg-quiz__question--' + verdict);

		var head = el('div', 'tg-quiz__question-head');

		head.appendChild(el('span', 'tg-quiz__number', format(this.text.questionOf, [number, total])));
		head.appendChild(el('span', 'tg-quiz__verdict', this.text[verdict]));

		// What this question actually contributed, negative included. Read from
		// the attempt rather than recomputed here, so the review cannot
		// disagree with the mark the student was given.
		head.appendChild(el('span', 'tg-quiz__awarded', question.points_awarded));

		item.appendChild(head);

		if (titleAddsSomething(question)) {
			item.appendChild(el('h3', 'tg-quiz__question-title', question.title));
		}

		item.appendChild(html(el('div', 'tg-quiz__question-text'), question.text));

		var special = null;

		if (question.essay) {
			special = el('div', 'tg-quiz__essay-review');
			special.appendChild(el('p', 'tg-quiz__tag', this.text.yourAnswer));
			special.appendChild(el('p', 'tg-quiz__essay-given', question.essay.given));
		} else if (question.sorting) {
			special = this.reviewList(this.text.yourOrder, question.sorting.given, this.text.correctOrder, question.sorting.correct);
		} else if (question.matching) {
			special = el('ul', 'tg-quiz__match-review');

			for (var m = 0; m < question.matching.length; m++) {
				var pair = question.matching[m];
				var line = el('li', 'tg-quiz__match-pair ' + (pair.correct ? 'is-correct' : 'is-wrong'));

				line.appendChild(html(el('span', 'tg-quiz__match-item'), pair.item));
				line.appendChild(el('span', 'tg-quiz__match-given', ' → ' + (pair.given ? stripTags(pair.given) : '—')));

				if (!pair.correct) {
					line.appendChild(el('span', 'tg-quiz__gap-accepted', stripTags(pair.match)));
				}

				special.appendChild(line);
			}
		}

		if (special) {
			item.appendChild(special);

			if (question.explanation) {
				item.appendChild(this.explanation(question.explanation));
			}

			item.appendChild(this.reportControl(question));

			return item;
		}

		if (question.free_answer) {
			item.appendChild(this.reviewFreeAnswer(question.free_answer));

			if (question.explanation) {
				item.appendChild(this.explanation(question.explanation));
			}

			item.appendChild(this.reportControl(question));

			return item;
		}

		if (question.cloze) {
			item.appendChild(this.reviewGaps(question.cloze));

			if (question.explanation) {
				item.appendChild(this.explanation(question.explanation));
			}

			item.appendChild(this.reportControl(question));

			return item;
		}

		var options = el('ul', 'tg-quiz__options tg-quiz__options--review');

		for (var i = 0; i < question.answers.length; i++) {
			var answer = question.answers[i];
			var picked = question.selected.indexOf(answer.position) !== -1;
			var classes = ['tg-quiz__option'];

			if (answer.is_correct) {
				classes.push('tg-quiz__option--key');
			}

			if (picked) {
				classes.push('tg-quiz__option--picked');
			}

			var row = el('li', classes.join(' '));

			row.appendChild(html(el('span', 'tg-quiz__option-text'), answer.text));

			if (picked) {
				row.appendChild(el('span', 'tg-quiz__tag', this.text.yourAnswer));
			}

			if (answer.is_correct) {
				row.appendChild(el('span', 'tg-quiz__tag', this.text.theAnswer));
			}

			options.appendChild(row);
		}

		item.appendChild(options);

		if (question.explanation) {
			item.appendChild(this.explanation(question.explanation));
		}

		item.appendChild(this.reportControl(question));

		return item;
	};

	/**
	 * "Report a problem with this question" - in the review, and nowhere else.
	 *
	 * WHY ONLY HERE
	 *
	 * A student mid-paper who thinks a question is broken cannot know: they
	 * have not seen the key. In the review they have, which makes this the
	 * one screen where "the marked answer is wrong" is a claim somebody is
	 * actually in a position to make. It is also the one screen where a
	 * report costs them nothing - a control offered mid-paper is a control
	 * offered to somebody against a clock.
	 *
	 * COLLAPSED, like the lesson-page equivalent (Render\ReportProblem) and
	 * for the same reason: it exists for the small minority of questions that
	 * are actually wrong, and open by default under every question in a fifty
	 * question review it would suggest most of them are.
	 *
	 * THIS IS THE ONE PLACE IN THE PLAYER THAT POSTS SOMETHING A STUDENT
	 * TYPED. Everything else it sends is a number - see the file docblock.
	 * The text goes up as JSON over the same authenticated request the
	 * answers do, and the server is the only thing that decides what may be
	 * stored (ContentReports::cleanComment).
	 */
	Player.prototype.reportControl = function (question) {
		var self = this;
		var reasons = this.config.reportReasons || [];

		// No reason list means this control was switched off server-side (a
		// site can filter every reason away). Drawing the form anyway would
		// put an empty <select> above a button that always fails.
		if (!reasons.length || !this.reviewAttemptId) {
			return document.createDocumentFragment();
		}

		var box = el('details', 'tg-quiz__report');
		var ids = 'tg-report-' + this.config.quizPostId + '-' + question.id;

		box.appendChild(el('summary', 'tg-quiz__report-summary', this.text.report));

		var status = el('p', 'tg-quiz__report-status');
		status.setAttribute('role', 'status');
		box.appendChild(status);

		var form = el('div', 'tg-quiz__report-form');

		var reasonLabel = el('label', 'tg-quiz__report-label', this.text.reportReason);
		reasonLabel.setAttribute('for', ids + '-reason');

		var reason = el('select', 'tg-quiz__report-reason');
		reason.id = ids + '-reason';

		for (var i = 0; i < reasons.length; i++) {
			var option = el('option', null, reasons[i].label);
			option.value = reasons[i].value;
			reason.appendChild(option);
		}

		var commentLabel = el('label', 'tg-quiz__report-label', this.text.reportComment);
		commentLabel.setAttribute('for', ids + '-comment');

		var comment = el('textarea', 'tg-quiz__report-comment');
		comment.id = ids + '-comment';
		comment.rows = 4;
		comment.placeholder = this.text.reportHint;

		// A hint to the browser, not a rule. ContentReports::MAX_COMMENT is
		// the real limit and the server applies it whatever arrives here -
		// this only stops the box growing without end while somebody types.
		comment.maxLength = 2000;

		var send = el('button', 'tg-quiz__button tg-quiz__button--report', this.text.reportSend);
		send.type = 'button';

		send.addEventListener('click', function () {
			var typed = comment.value.replace(/^\s+|\s+$/g, '');

			// Checked here as well as on the server, and this half is purely
			// about the round trip: a student who tapped Send with an empty
			// box gets told immediately instead of after a request.
			if (typed === '') {
				status.className = 'tg-quiz__report-status tg-quiz__report-status--failed';
				status.textContent = self.text.reportEmpty;
				comment.focus();

				return;
			}

			send.disabled = true;
			status.className = 'tg-quiz__report-status';
			status.textContent = self.text.reportSending;

			self.request('POST', '/reports', {
				context: 'question',
				subject_id: question.id,
				attempt_id: self.reviewAttemptId,
				reason: reason.value,
				comment: typed
			}).then(function () {
				// The form is REMOVED, not just disabled. The report is
				// filed, and a second one for the same question would be
				// refused anyway - leaving a live Send button there would be
				// inviting a student to press something that now only
				// returns an error.
				box.removeChild(form);
				status.className = 'tg-quiz__report-status tg-quiz__report-status--ok';
				status.textContent = self.text.reportSent;
			}).catch(function (error) {
				send.disabled = false;
				status.className = 'tg-quiz__report-status tg-quiz__report-status--failed';

				// The server's own sentence where it sent one - "you have
				// already reported this", "too many reports today" - because
				// both tell a student something a generic failure cannot.
				status.textContent = error.message || self.text.reportFailed;
			});
		});

		form.appendChild(reasonLabel);
		form.appendChild(reason);
		form.appendChild(commentLabel);
		form.appendChild(comment);
		form.appendChild(send);
		box.appendChild(form);

		return box;
	};

	Player.prototype.explanation = function (body) {
		var why = el('div', 'tg-quiz__explanation');

		why.appendChild(el('h4', null, this.text.explanation));
		why.appendChild(html(el('div', null), body));

		return why;
	};

	/**
	 * Each gap marked on its own, even though the question as a whole is right
	 * or wrong.
	 *
	 * A student told only "wrong" on a four-gap sentence has learned nothing.
	 * The point of a review is finding out WHICH word was wrong, and what would
	 * have been accepted instead.
	 */
	/**
	 * Two lists side by side: what the student gave, and the answer.
	 */
	Player.prototype.reviewList = function (givenLabel, given, correctLabel, correct) {
		var wrap = el('div', 'tg-quiz__sort-review');

		[[givenLabel, given], [correctLabel, correct]].forEach(function (pair) {
			var column = el('div', 'tg-quiz__sort-column');
			var list = el('ol', null);

			column.appendChild(el('p', 'tg-quiz__tag', pair[0]));

			(pair[1].length ? pair[1] : ['—']).forEach(function (text) {
				list.appendChild(html(el('li', null), text));
			});

			column.appendChild(list);
			wrap.appendChild(column);
		});

		return wrap;
	};

	Player.prototype.reviewGaps = function (cloze) {
		var list = el('ol', 'tg-quiz__gaps');

		for (var i = 0; i < cloze.gaps.length; i++) {
			var gap = cloze.gaps[i];
			var row = el('li', 'tg-quiz__gap-review tg-quiz__gap-review--' + (gap.correct ? 'correct' : 'wrong'));

			row.appendChild(el('span', 'tg-quiz__tag', this.text.yourAnswer));
			row.appendChild(el(
				'span',
				'tg-quiz__gap-given',
				gap.given === '' ? this.text.blank : gap.given
			));

			// Only when they got it wrong. Printing the accepted words beside a
			// correct answer is noise, and on a paper a student may re-sit it
			// is the answer key for no reason.
			if (!gap.correct) {
				row.appendChild(el('span', 'tg-quiz__tag', this.text.theAnswer));
				row.appendChild(el('span', 'tg-quiz__gap-accepted', gap.accepted.join(' / ')));
			}

			list.appendChild(row);
		}

		return list;
	};

	/**
	 * The free-answer half of a review: what was typed, and what would have
	 * been accepted - shown only when they got it wrong, same rule
	 * reviewGaps() already applies for the same reason: printing the
	 * accepted spellings beside a correct answer is noise, and on a paper a
	 * student may re-sit it is the answer key for no reason.
	 */
	Player.prototype.reviewFreeAnswer = function (freeAnswer) {
		var wrap = el('div', 'tg-quiz__free-answer-review');
		var row = el('div', 'tg-quiz__free-answer-row tg-quiz__free-answer-row--' + (freeAnswer.correct ? 'correct' : 'wrong'));

		row.appendChild(el('span', 'tg-quiz__tag', this.text.yourAnswer));
		row.appendChild(el(
			'span',
			'tg-quiz__free-answer-given',
			freeAnswer.given === '' ? this.text.blank : freeAnswer.given
		));

		if (!freeAnswer.correct) {
			row.appendChild(el('span', 'tg-quiz__tag', this.text.theAnswer));
			row.appendChild(el('span', 'tg-quiz__free-answer-accepted', freeAnswer.accepted.join(' / ')));
		}

		wrap.appendChild(row);

		return wrap;
	};

	// -----------------------------------------------------------------

	function boot() {
		var nodes = document.querySelectorAll('[data-tg-quiz]');

		for (var i = 0; i < nodes.length; i++) {
			var node = nodes[i];

			if (node.getAttribute('data-tg-booted')) {
				continue;
			}

			node.setAttribute('data-tg-booted', '1');

			try {
				new Player(node).intro();
			} catch (error) {
				node.textContent = '';
				node.appendChild(el('div', 'tg-quiz__notice', 'Quiz could not be loaded.'));
			}
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
}());
