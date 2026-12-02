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

		typeset(node);

		return node;
	}

	/**
	 * Formulae. A question can contain LaTeX between \( and \) (inline), or
	 * between \[ and \] or $$ and $$ (on its own line). A single $ is NOT a
	 * delimiter, so a price in a question stays a price.
	 *
	 * KaTeX is a local copy (assets/vendor/katex/), fetched the first time a
	 * formula turns up and never for a paper without one. Until it arrives the
	 * LaTeX shows as typed, which is readable; a failure to load leaves it so.
	 */
	var MATH = /\$\$|\\\(|\\\[/;
	var mathWaiting = [];
	var mathState = 'idle';

	function typeset(node) {
		if (!MATH.test(node.textContent || '')) {
			return;
		}

		if (window.renderMathInElement) {
			renderMath(node);

			return;
		}

		mathWaiting.push(node);
		loadMath();
	}

	// QuizPage::MATH_DELIMITERS, for a page whose inline settings did not
	// arrive with the list. Written as that constant's JSON, which
	// QuizPageTest compares it with.
	var DEFAULT_DELIMITERS = [{"left":"$$","right":"$$","display":true},{"left":"\\[","right":"\\]","display":true},{"left":"\\(","right":"\\)","display":false}];

	function renderMath(node) {
		try {
			window.renderMathInElement(node, {
				delimiters: (window.turgeeMath && window.turgeeMath.delimiters) || DEFAULT_DELIMITERS,
				throwOnError: false
			});
		} catch (error) {
			// Leave the LaTeX as typed.
		}
	}

	function loadMath() {
		var urls = window.turgeeMath;

		if (mathState !== 'idle' || !urls) {
			return;
		}

		mathState = 'loading';

		var link = document.createElement('link');

		link.rel = 'stylesheet';
		link.href = urls.css;
		document.head.appendChild(link);

		function script(src, done) {
			var tag = document.createElement('script');

			tag.src = src;
			tag.onload = done;
			tag.onerror = function () {
				mathState = 'failed';
				mathWaiting = [];
			};
			document.head.appendChild(tag);
		}

		script(urls.js, function () {
			script(urls.auto, function () {
				mathState = 'ready';
				mathWaiting.splice(0).forEach(renderMath);
			});
		});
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

	/**
	 * Whether the page already has a main heading with this text.
	 */
	function themeShowsTitle(text) {
		var plain = function (value) {
			return String(value || '').replace(/\s+/g, ' ').trim().toLowerCase();
		};

		var wanted = plain(text);
		var headings = document.querySelectorAll('h1');

		for (var i = 0; i < headings.length; i++) {
			if (plain(headings[i].textContent) === wanted) {
				return true;
			}
		}

		return false;
	}

	/** Text sizes for the A- / A+ buttons, as multiples of the theme's own. */
	var SIZES = [0.9, 1, 1.15, 1.3, 1.5];

	function readPrefs() {
		try {
			var stored = JSON.parse(window.localStorage.getItem('tg_quiz_prefs') || '{}');

			return {
				size: Math.max(0, Math.min(SIZES.length - 1, Number(stored.size === undefined ? 1 : stored.size))),
				contrast: !!stored.contrast
			};
		} catch (e) {
			return { size: 1, contrast: false };
		}
	}

	function writePrefs(prefs) {
		try {
			window.localStorage.setItem('tg_quiz_prefs', JSON.stringify(prefs));
		} catch (e) { /* private mode: the choice lasts for this page view */ }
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

		// Question ids the student has flagged to come back to. Kept in this
		// browser only (see loadFlags): a flag is a note to oneself, not part
		// of the paper, so it is never sent to the server or graded.
		this.flagged = {};

		// The student's own reading preferences (text size, high contrast).
		// Stored in their browser, applied to the player and nothing else.
		this.prefs = readPrefs();
		this.keysBound = false;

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

		// Before the clock starts, not after: under negative marking a wrong
		// guess costs marks, and that is the thing to know before beginning.
		if (Number(this.config.negativeRate) > 0) {
			box.appendChild(el('p', 'tg-quiz__negative-note', format(this.text.penaltyShare, [
				Math.round(Number(this.config.negativeRate) * 10000) / 100 + '%'
			])));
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
				self.loadFlags();
				self.startClock();
				self.bindKeys();
				self.guardAnswers();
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
			this.markClock(node.parentNode, left);
		}

		// Spoken once as each mark is CROSSED, not every second and not on an
		// exact-second match: a background tab throttles timers, and a tick
		// that lands on 299 would otherwise never say it. A resumed attempt
		// that starts below a mark says nothing for it.
		var before = this.lastLeft;

		this.lastLeft = left;

		if (before !== undefined && before !== null) {
			if (before > 60 && left <= 60) {
				this.announce(this.text.oneLeft);
			} else if (before > 300 && left <= 300) {
				this.announce(this.text.fiveLeft);
			}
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

	/**
	 * Bring the player's new screen into view and put keyboard focus on it.
	 *
	 * Every screen here is built by wiping and redrawing the root, which drops
	 * focus to <body> and leaves the scroll position where the OLD screen was -
	 * so Next landed a student among the next question's answers with its
	 * wording scrolled off above, and a submitted quiz left them looking at
	 * blank space below a result that had got shorter. The heading takes
	 * focus (tabindex -1: reachable by script, not a stop in the tab order)
	 * so a screen reader announces where it is.
	 */
	Player.prototype.reveal = function () {
		var heading = this.root.querySelector('h2');

		if (heading) {
			heading.setAttribute('tabindex', '-1');
			heading.focus({ preventScroll: true });
		}

		var top = this.root.getBoundingClientRect().top;

		if (top < 0 || top > window.innerHeight * 0.5) {
			this.root.scrollIntoView({ block: 'start' });
		}
	};

	Player.prototype.applyPrefs = function () {
		this.root.style.setProperty('--tg-quiz-scale', String(SIZES[this.prefs.size]));
		this.root.classList.toggle('tg-quiz--contrast', this.prefs.contrast);
	};

	Player.prototype.draw = function () {
		this.clear();
		this.applyPrefs();

		var pages = this.pages();
		var current = pages[Math.min(this.page, pages.length - 1)] || [];

		this.root.appendChild(this.header());
		this.root.appendChild(this.statusBar());
		this.root.appendChild(this.palette(pages));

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

		var titleText = this.paper.title || this.config.title;
		var title = el('h2', 'tg-quiz__title', titleText);

		// The theme usually prints the quiz's title as the page heading, and
		// the same words again a line below it read as a mistake. Where it
		// has, this one is kept for screen readers (and as the focus target
		// after a page change) but not drawn.
		if (themeShowsTitle(titleText)) {
			title.className += ' tg-quiz__sr';
		}

		head.appendChild(title);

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

	/**
	 * How many are answered and how long is left, kept on screen while the
	 * student scrolls. It used to be part of the header and scrolled away with
	 * it, so the clock was out of sight exactly when a student was deep in a
	 * long question.
	 *
	 * The countdown is a role="timer" - which a screen reader does NOT read out
	 * every second - plus a separate polite live region that speaks only at the
	 * five- and one-minute marks (see tick()).
	 */
	Player.prototype.statusBar = function () {
		var bar = el('div', 'tg-quiz__status');

		bar.appendChild(el('span', 'tg-quiz__progress', this.answeredLabel()));

		if (this.deadline !== null) {
			var clock = el('span', 'tg-quiz__clock');
			var value = el('span', 'tg-quiz__clock-value', this.asClock(this.remaining()));

			clock.setAttribute('role', 'timer');
			clock.appendChild(el('span', 'tg-quiz__clock-label', this.text.timeLeft));
			clock.appendChild(value);
			bar.appendChild(clock);

			this.markClock(clock, this.remaining());
		}

		var speak = el('span', 'tg-quiz__sr');

		speak.setAttribute('aria-live', 'polite');
		bar.appendChild(speak);

		return bar;
	};

	/**
	 * The clock turns urgent at five minutes and again at one, in words as
	 * well as colour (the "Time left" label gains a warning class that the
	 * stylesheet also gives a weight, not just a hue).
	 */
	Player.prototype.markClock = function (clock, left) {
		clock.classList.toggle('tg-quiz__clock--low', left !== null && left <= 300);
		clock.classList.toggle('tg-quiz__clock--critical', left !== null && left <= 60);
	};

	Player.prototype.announce = function (message) {
		var node = this.root.querySelector('.tg-quiz__sr');

		if (node) {
			node.textContent = message;
		}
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

		this.refreshPalette();
	};

	// -----------------------------------------------------------------
	// The question palette and flags
	// -----------------------------------------------------------------

	Player.prototype.flagKey = function () {
		return 'tg_quiz_flags_' + this.paper.attempt_id;
	};

	/**
	 * Flags survive a reload of the same attempt. Wrapped in try/catch because
	 * storage is absent or refuses in a private window, and a quiz must not
	 * fail to start over a convenience.
	 */
	Player.prototype.loadFlags = function () {
		this.flagged = {};

		try {
			var stored = JSON.parse(window.localStorage.getItem(this.flagKey()) || '[]');

			for (var i = 0; i < stored.length; i++) {
				this.flagged[stored[i]] = true;
			}
		} catch (e) {
			this.flagged = {};
		}
	};

	Player.prototype.saveFlags = function () {
		try {
			window.localStorage.setItem(this.flagKey(), JSON.stringify(Object.keys(this.flagged)));
		} catch (e) { /* private mode: flags last for this page view only */ }
	};

	Player.prototype.flaggedCount = function () {
		return Object.keys(this.flagged).length;
	};

	Player.prototype.toggleFlag = function (question, button) {
		if (this.flagged[question.id]) {
			delete this.flagged[question.id];
		} else {
			this.flagged[question.id] = true;
		}

		this.saveFlags();
		this.paintFlag(question, button);
		this.refreshPalette();
	};

	Player.prototype.paintFlag = function (question, button) {
		var on = !!this.flagged[question.id];

		button.setAttribute('aria-pressed', on ? 'true' : 'false');
		button.textContent = on ? this.text.flagged : this.text.flag;
		button.classList.toggle('is-flagged', on);
	};

	/**
	 * One button per question: what the student has done with it, and a way
	 * to jump straight there.
	 *
	 * Answered, flagged and not-answered are told apart by fill, a marker AND
	 * words in the accessible name - never by colour alone. It is a <details>
	 * so a 60-question paper does not push the first question off a phone
	 * screen: closed by default on a narrow one, open on a wide one.
	 */
	Player.prototype.palette = function (pages) {
		var self = this;
		var box = el('details', 'tg-quiz__palette');
		var summary = el('summary', 'tg-quiz__palette-summary', this.text.questionsNav);
		var grid = el('div', 'tg-quiz__palette-grid');
		var perPage = Number(this.paper.questions_per_page) || 0;
		var all = this.paper.questions;
		var currentIds = {};

		(pages[Math.min(this.page, pages.length - 1)] || []).forEach(function (q) {
			currentIds[q.id] = true;
		});

		if (window.matchMedia && window.matchMedia('(min-width: 640px)').matches) {
			box.open = true;
		}

		box.appendChild(summary);

		// On a sectioned paper the buttons are grouped under each section's
		// name, so a student can see the shape of the paper and how far through
		// each part they are. The numbering still runs across the whole paper.
		var titles = this.sectionTitles();
		var target = grid;
		var shown = null;

		if (titles) {
			grid.classList.add('tg-quiz__palette-grid--sections');
		}

		all.forEach(function (question, index) {
			if (titles && question.section_id !== shown) {
				shown = question.section_id;

				var group = el('div', 'tg-quiz__pal-group');

				group.setAttribute('role', 'group');

				if (titles[shown]) {
					var label = el('span', 'tg-quiz__pal-label', titles[shown]);

					label.id = 'tg-pal-' + shown + '-' + index;
					group.setAttribute('aria-labelledby', label.id);
					group.appendChild(label);
				}

				target = el('div', 'tg-quiz__pal-row');
				group.appendChild(target);
				grid.appendChild(group);
			}

			var button = el('button', 'tg-quiz__pal', index + 1);

			button.type = 'button';
			button.setAttribute('data-q', question.id);
			button.setAttribute('data-index', index);

			if (currentIds[question.id]) {
				button.setAttribute('aria-current', 'true');
			}

			button.addEventListener('click', function () {
				self.jumpTo(index, perPage);
			});

			target.appendChild(button);
		});

		box.appendChild(grid);
		box.appendChild(el('p', 'tg-quiz__palette-key', this.text.paletteKey));
		box.appendChild(this.tools());

		this.paintPalette(grid);

		return box;
	};

	/**
	 * Reading aids: text size, high contrast, and a focus mode that hides the
	 * site's own header, footer and menus while a paper is being sat.
	 */
	Player.prototype.tools = function () {
		var self = this;
		var bar = el('div', 'tg-quiz__tools');

		bar.setAttribute('role', 'group');
		bar.setAttribute('aria-label', this.text.tools);

		function button(label, aria, onClick, pressed) {
			var b = el('button', 'tg-quiz__tool', label);

			b.type = 'button';
			b.setAttribute('aria-label', aria);

			if (pressed !== undefined) {
				b.setAttribute('aria-pressed', pressed ? 'true' : 'false');
			}

			b.addEventListener('click', function () {
				onClick(b);
			});

			return b;
		}

		bar.appendChild(button('A\u2212', this.text.smaller, function () {
			self.prefs.size = Math.max(0, self.prefs.size - 1);
			writePrefs(self.prefs);
			self.applyPrefs();
		}));

		bar.appendChild(button('A+', this.text.larger, function () {
			self.prefs.size = Math.min(SIZES.length - 1, self.prefs.size + 1);
			writePrefs(self.prefs);
			self.applyPrefs();
		}));

		bar.appendChild(button(this.text.contrast, this.text.contrast, function (b) {
			self.prefs.contrast = !self.prefs.contrast;
			writePrefs(self.prefs);
			self.applyPrefs();
			b.setAttribute('aria-pressed', self.prefs.contrast ? 'true' : 'false');
		}, this.prefs.contrast));

		bar.appendChild(button(this.text.focusMode, this.text.focusMode, function (b) {
			var on = document.body.classList.toggle('tg-quiz-focus');

			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		}, document.body.classList.contains('tg-quiz-focus')));

		bar.appendChild(el('p', 'tg-quiz__shortcuts', this.text.shortcuts));

		return bar;
	};

	Player.prototype.paintPalette = function (grid) {
		var buttons = grid.querySelectorAll('.tg-quiz__pal');

		for (var i = 0; i < buttons.length; i++) {
			var question = this.paper.questions[Number(buttons[i].getAttribute('data-index'))];
			var answered = isAnswered(question);
			var flagged = !!this.flagged[question.id];
			var words = [format(this.text.goToQuestion, [i + 1]), answered ? this.text.qAnswered : this.text.qUnanswered];

			if (flagged) {
				words.push(this.text.qFlagged);
			}

			buttons[i].classList.toggle('is-answered', answered);
			buttons[i].classList.toggle('is-flagged', flagged);
			buttons[i].setAttribute('aria-label', words.join(', '));
		}
	};

	Player.prototype.refreshPalette = function () {
		var grid = this.root.querySelector('.tg-quiz__palette-grid');

		if (grid) {
			this.paintPalette(grid);
		}
	};

	/**
	 * Keyboard shortcuts while a paper is being sat: 1-9 choose that option,
	 * N / P next and previous page, F flag. They never fire while the student
	 * is typing in a box, with a modifier held, or with a dialog open - a
	 * shortcut that eats a letter out of an essay is worse than none.
	 */
	Player.prototype.bindKeys = function () {
		if (this.keysBound) {
			return;
		}

		this.keysBound = true;

		var self = this;

		document.addEventListener('keydown', function (event) {
			if (!self.paper || self.result || event.ctrlKey || event.metaKey || event.altKey) {
				return;
			}

			var target = event.target;
			var tag = target && target.tagName;

			if (tag === 'TEXTAREA' || tag === 'SELECT' || (tag === 'INPUT' && target.type === 'text') || (target && target.isContentEditable)) {
				return;
			}

			if (document.querySelector('dialog[open]')) {
				return;
			}

			var key = event.key.toLowerCase();

			if (key === 'n' || key === 'p') {
				var button = self.root.querySelector(key === 'n' ? '.tg-quiz__button--next' : '.tg-quiz__button--prev');

				if (button) {
					event.preventDefault();
					button.click();
				}

				return;
			}

			var question = self.activeQuestionNode();

			if (!question) {
				return;
			}

			if (key === 'f') {
				var flagButton = question.querySelector('.tg-quiz__flag');

				if (flagButton) {
					event.preventDefault();
					flagButton.click();
				}

				return;
			}

			if (/^[1-9]$/.test(key)) {
				var inputs = question.querySelectorAll('.tg-quiz__option input');
				var chosen = inputs[Number(key) - 1];

				if (chosen) {
					event.preventDefault();
					chosen.click();
				}
			}
		});
	};

	/**
	 * The question a shortcut applies to: the one holding focus, else the first
	 * one on screen.
	 */
	Player.prototype.activeQuestionNode = function () {
		var focused = document.activeElement && document.activeElement.closest
			? document.activeElement.closest('.tg-quiz__question')
			: null;

		if (focused) {
			return focused;
		}

		var nodes = this.root.querySelectorAll('.tg-quiz__questions:not(.tg-quiz__questions--review) .tg-quiz__question');

		for (var i = 0; i < nodes.length; i++) {
			if (nodes[i].getBoundingClientRect().bottom > 80) {
				return nodes[i];
			}
		}

		return nodes[0] || null;
	};

	Player.prototype.jumpTo = function (index, perPage) {
		var question = this.paper.questions[index];
		var target = perPage > 0 ? Math.floor(index / perPage) : 0;

		if (target !== this.page) {
			this.page = target;
			this.draw();
		}

		var node = this.root.querySelector('[data-question="' + question.id + '"]');

		if (node) {
			node.setAttribute('tabindex', '-1');
			node.focus({ preventScroll: true });
			node.scrollIntoView({ block: 'start' });
		}
	};

	/**
	 * The reading text a question sits under, drawn above that question. It is
	 * repeated on every question that shares it: a student answering the fourth
	 * question of a comprehension set should not have to scroll back for the text.
	 * Collapsible, so a long one can be folded out of the way.
	 */
	function passageBlock(passages, id, label) {
		var passage = passages && id ? passages[id] : null;

		if (!passage) {
			return null;
		}

		var box = el('details', 'tg-quiz__passage');

		box.open = true;
		box.appendChild(el('summary', 'tg-quiz__passage-title', passage.title || label));
		box.appendChild(html(el('div', 'tg-quiz__passage-text'), passage.text));

		return box;
	}

	Player.prototype.question = function (question, number) {
		var self = this;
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

		var flag = el('button', 'tg-quiz__flag');

		flag.type = 'button';
		this.paintFlag(question, flag);
		flag.addEventListener('click', function () {
			self.toggleFlag(question, flag);
		});
		head.appendChild(flag);

		item.appendChild(head);

		var passage = passageBlock(this.paper.passages, question.passage_id, this.text.passage);

		if (passage) {
			item.appendChild(passage);
		}

		if (titleAddsSomething(question)) {
			item.appendChild(el('h3', 'tg-quiz__question-title', question.title));
		}

		var body = html(el('div', 'tg-quiz__question-text'), question.text);

		body.id = 'tg-qt-' + question.id;
		item.appendChild(body);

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

		// Name the answer controls after the question, so a screen reader
		// announces "Which pigment...? group" rather than a bare list of radio
		// buttons, and a text box is not an unlabelled field.
		var control = item.lastChild;

		if (control && control.nodeType === 1) {
			var field = control.querySelector('input[type="text"], textarea');

			if (field && !field.getAttribute('aria-label')) {
				field.setAttribute('aria-labelledby', body.id);
			}

			// Not on a list: role="group" would replace the ordered list a
			// screen reader announces the sorting question as.
			if (control.tagName !== 'OL') {
				control.setAttribute('role', 'group');
			}

			control.setAttribute('aria-labelledby', body.id);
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

		var count = el('p', 'tg-quiz__word-count');

		function words(text) {
			var found = String(text).trim().match(/\S+/g);

			return found ? found.length : 0;
		}

		function paintCount() {
			var n = words(input.value);

			count.textContent = n === 1 ? self.text.wordOne : format(self.text.words, [n]);
		}

		paintCount();

		input.addEventListener('input', function () {
			question.filled = [input.value];

			paintCount();
			self.refreshProgress();
			self.queueSave(question.id, null, question.filled);
		});

		wrap.appendChild(input);
		wrap.appendChild(count);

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
			state = this.saves[questionId] = {
				timer: null,
				next: null,
				chain: Promise.resolve(),
				failed: null,
				retries: 0,
				retryTimer: null
			};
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

		// An answer that failed to save is sent again here rather than dropped.
		// A newer answer for the same question replaces it - it is the one the
		// student meant - so it is only used when nothing newer is waiting.
		if (state.next === null && state.failed) {
			state.next = state.failed;
		}

		state.failed = null;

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
				state.retries = 0;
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
				//
				// KEPT, and retried. It used to be dropped here, so a dropped
				// connection quietly turned an answer the student had given
				// into "Not answered" at grading.
				if (state.next === null) {
					state.failed = sending;
				}

				self.saveState(questionId, self.text.saveFailed, 'failed');
				self.scheduleRetry(questionId);
			});
		});

		return state.chain;
	};

	/**
	 * Try a failed save again after a pause that grows each time (3s, 6s, 12s,
	 * up to 30s), so a student who walks back into signal does not have to
	 * touch the question again for it to go through.
	 */
	Player.prototype.scheduleRetry = function (questionId) {
		var self = this;
		var state = this.saves[questionId];

		if (!state || state.retryTimer || this.submitting) {
			return;
		}

		var delay = Math.min(30000, 3000 * Math.pow(2, state.retries));

		state.retries++;
		state.retryTimer = window.setTimeout(function () {
			state.retryTimer = null;
			self.flush(questionId);
		}, delay);
	};

	/**
	 * Two guards for a student on a poor connection.
	 *
	 * When the connection comes back, answers that failed are sent at once
	 * rather than after the next backoff pause. And closing the tab with an
	 * answer not yet saved asks first - the browser's own wording, since a page
	 * cannot set it.
	 *
	 * Bound once per player; both stop mattering the moment the paper is
	 * submitted, because nothing is then waiting.
	 */
	Player.prototype.guardAnswers = function () {
		var self = this;

		if (this.guarded) {
			return;
		}

		this.guarded = true;

		window.addEventListener('online', function () {
			if (self.submitting || self.result) {
				return;
			}

			self.unsaved().forEach(function (id) {
				var state = self.saves[id];

				if (state.retryTimer) {
					window.clearTimeout(state.retryTimer);
					state.retryTimer = null;
				}

				state.retries = 0;
				self.flush(id);
			});
		});

		window.addEventListener('beforeunload', function (event) {
			if (self.result || !self.hasUnsavedAnswers()) {
				return;
			}

			event.preventDefault();
			event.returnValue = '';
		});
	};

	/**
	 * An answer that has not reached the server: waiting out its short
	 * debounce, or failed and waiting to be retried.
	 */
	Player.prototype.hasUnsavedAnswers = function () {
		for (var id in this.saves) {
			if (Object.prototype.hasOwnProperty.call(this.saves, id)) {
				var state = this.saves[id];

				if (state.timer || state.next || state.failed) {
					return true;
				}
			}
		}

		return false;
	};

	/**
	 * Questions whose latest answer has still not reached the server.
	 */
	Player.prototype.unsaved = function () {
		var ids = [];

		for (var id in this.saves) {
			if (Object.prototype.hasOwnProperty.call(this.saves, id) && this.saves[id].failed) {
				ids.push(id);
			}
		}

		return ids;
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

			if (state.retryTimer) {
				window.clearTimeout(state.retryTimer);
				state.retryTimer = null;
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
				self.reveal();
			});

			bar.appendChild(back);
		}

		if (this.page < pageCount - 1) {
			var next = el('button', 'tg-quiz__button tg-quiz__button--next', this.text.next);

			next.type = 'button';
			next.addEventListener('click', function () {
				self.page++;
				self.draw();
				self.reveal();
			});

			bar.appendChild(next);
		}

		var submit = el('button', 'tg-quiz__button tg-quiz__button--submit', this.text.submit);

		submit.type = 'button';
		submit.addEventListener('click', function () {
			self.confirmSubmit(function () {
				submit.disabled = true;
				self.submit(false);
			});
		});

		bar.appendChild(submit);

		return bar;
	};

	/**
	 * Ask before handing the paper in, and say what is being handed in.
	 *
	 * An in-page dialog rather than window.confirm(): the native box cannot
	 * say how many questions are still blank - the one fact a student needs at
	 * that moment, and under negative marking the difference between a skipped
	 * question and a wrong one - and it can be suppressed by the browser. The
	 * default button is "keep going", so a stray Enter does not submit.
	 *
	 * Falls back to window.confirm() where <dialog> is not available.
	 */
	Player.prototype.confirmSubmit = function (onConfirm) {
		var self = this;
		var dialog = document.createElement('dialog');

		if (typeof dialog.showModal !== 'function') {
			if (window.confirm(this.text.confirm)) {
				onConfirm();
			}

			return;
		}

		// Never two at once, whatever happened to the last one.
		var stale = this.root.querySelectorAll('.tg-quiz__dialog');

		for (var s = 0; s < stale.length; s++) {
			stale[s].parentNode.removeChild(stale[s]);
		}

		var total = this.paper.questions.length;
		var blank = 0;

		for (var i = 0; i < total; i++) {
			if (!isAnswered(this.paper.questions[i])) {
				blank++;
			}
		}

		dialog.className = 'tg-quiz__dialog';
		dialog.setAttribute('aria-labelledby', 'tg-quiz-submit-heading');

		var heading = el('h3', 'tg-quiz__dialog-heading', this.text.submitHeading);

		heading.id = 'tg-quiz-submit-heading';
		dialog.appendChild(heading);

		dialog.appendChild(el('p', 'tg-quiz__dialog-line',
			format(this.text.answered, [total - blank, total])));

		if (blank > 0) {
			dialog.appendChild(el('p', 'tg-quiz__dialog-line tg-quiz__dialog-line--warn',
				format(blank === 1 ? this.text.unansweredOne : this.text.unanswered, [blank])));
		}

		var flaggedNow = this.flaggedCount();

		if (flaggedNow > 0) {
			dialog.appendChild(el('p', 'tg-quiz__dialog-line tg-quiz__dialog-line--warn',
				format(flaggedNow === 1 ? this.text.flaggedOne : this.text.flaggedMany, [flaggedNow])));
		}

		dialog.appendChild(el('p', 'tg-quiz__dialog-line', this.text.submitFinal));

		var buttons = el('div', 'tg-quiz__dialog-actions');
		var keep = el('button', 'tg-quiz__button', this.text.keepGoing);
		var go = el('button', 'tg-quiz__button tg-quiz__button--submit-now', this.text.submit);

		keep.type = 'button';
		go.type = 'button';
		keep.autofocus = true;

		keep.addEventListener('click', function () {
			dialog.close();
		});

		go.addEventListener('click', function () {
			dialog.close();
			onConfirm();
		});

		// Escape and the backdrop-less close both end here; the dialog is
		// removed so a second open does not stack a second copy.
		dialog.addEventListener('close', function () {
			if (dialog.parentNode) {
				dialog.parentNode.removeChild(dialog);
			}
		});

		buttons.appendChild(keep);
		buttons.appendChild(go);
		dialog.appendChild(buttons);
		self.root.appendChild(dialog);
		dialog.showModal();
		keep.focus();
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
				// An answer that still has not reached the server would be
				// marked as blank, and the student would never know. Hold the
				// paper back and say so. NOT when the clock has run out: the
				// server will refuse anything late anyway, so submitting is
				// then the only thing that still helps.
				if (!automatic && self.unsaved().length) {
					var held = new Error(self.text.unsaved);

					held.unsaved = true;

					throw held;
				}

				return self.request('POST', '/attempts/' + self.paper.attempt_id + '/submit');
			})
			.then(function (result) {
				self.result = result;
				self.showResult();
			})
			.catch(function (error) {
				// Released, so the retry below is a retry and not a no-op.
				self.submitting = false;

				if (error && error.unsaved) {
					self.draw();

					var warning = el('div', 'tg-quiz__notice', self.text.unsaved);

					warning.setAttribute('role', 'alert');
					self.root.insertBefore(warning, self.root.firstChild);
					warning.scrollIntoView({ block: 'center' });

					self.unsaved().forEach(function (id) {
						self.scheduleRetry(id);
					});

					return;
				}

				self.fail(error, function () {
					self.submit(automatic);
				});
			});
	};

	Player.prototype.showResult = function () {
		this.clear();
		document.body.classList.remove('tg-quiz-focus');

		var box = el('div', 'tg-quiz__result tg-quiz__result--' + (this.result.passed ? 'pass' : 'fail'));

		box.appendChild(el('h2', 'tg-quiz__result-heading', this.result.passed ? this.text.passed : this.text.failed));

		box.appendChild(el('p', 'tg-quiz__score', format(this.text.score, [
			this.result.score,
			this.result.max_score
		])));

		if (this.config.passingPercent !== null && this.config.passingPercent !== undefined) {
			box.appendChild(el('p', 'tg-quiz__passmark',
				format(this.text.passMarkWas, [this.config.passingPercent + '%'])));
		}

		var counts = el('ul', 'tg-quiz__counts');

		// A tile each: the number large, its label beneath. The label is real
		// text, so the colour is never the only signal.
		[
			['correct', this.text.correct, this.result.correct],
			['wrong', this.text.wrong, this.result.wrong],
			['blank', this.text.blank, this.result.unanswered]
		].forEach(function (row) {
			var tile = el('li', 'tg-quiz__count tg-quiz__count--' + row[0]);

			tile.appendChild(el('strong', 'tg-quiz__count-value', String(row[2])));
			tile.appendChild(el('span', 'tg-quiz__count-label', row[1]));
			counts.appendChild(tile);
		});

		box.appendChild(counts);

		// Score by section, as the server totalled it on submit. Shown here,
		// not only on the review, because the review can be withheld and is
		// one click further than most students go.
		var bySection = this.sectionScores((this.result.sections || []).map(function (s) {
			return { title: s.title, got: s.score, max: s.max_score };
		}));

		if (bySection) {
			box.appendChild(bySection);
		}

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

		var actions = el('div', 'tg-quiz__actions');

		// The site or the quiz can hold the answers back (ReviewPolicy); a
		// submit that says so gets a note in place of a button that would be
		// refused. Absent means available, so an older server still works.
		if (this.result.review_available === false) {
			box.appendChild(el('p', 'tg-quiz__pending', this.text.reviewWithheld));
		} else {
			actions.appendChild(review);
		}

		// Where to go from here. The quiz page has no navigation of its own, so
		// without these the result is a dead end.
		this.resultLinks(actions);

		box.appendChild(actions);
		this.root.appendChild(box);
		this.reveal();
	};

	/**
	 * Next step, back to the course, and - while an attempt is left - a retake.
	 *
	 * A retake is a page reload rather than a redraw: the server then decides
	 * what the student is offered (the intro, or "no attempts left") from the
	 * same availability check the Start button uses, so this file never has to
	 * work out whether there is an attempt left to take.
	 */
	Player.prototype.resultLinks = function (actions) {
		var nav = this.config.nav || {};
		var max = this.config.attemptsMax;
		var canRetake = !max || Number(this.config.attemptsUsed) + 1 < Number(max);

		if (nav.next) {
			var next = el('a', 'tg-quiz__button tg-quiz__button--next-step');

			next.href = nav.next.url;
			next.appendChild(el('span', 'tg-quiz__link-label', nav.next.label));
			next.appendChild(el('span', 'tg-quiz__link-title', nav.next.title));
			actions.appendChild(next);
		}

		if (canRetake) {
			var again = el('button', 'tg-quiz__button tg-quiz__button--retake', this.text.retake);

			again.type = 'button';
			again.addEventListener('click', function () {
				window.location.reload();
			});
			actions.appendChild(again);
		}

		if (nav.course) {
			var back = el('a', 'tg-quiz__button tg-quiz__button--course', this.text.backToCourse);

			back.href = nav.course.url;
			actions.appendChild(back);
		}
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

		var sections = this.sectionBreakdown(review);

		if (sections) {
			box.appendChild(sections);
		}

		var list = el('ol', 'tg-quiz__questions tg-quiz__questions--review');

		for (var i = 0; i < review.questions.length; i++) {
			this.reviewPassages = review.passages;

			var row = this.reviewQuestion(review.questions[i], i + 1, review.questions.length);

			row.setAttribute('data-question', review.questions[i].id);
			list.appendChild(row);
		}

		var filters = this.reviewFilters(list);

		if (filters) {
			box.appendChild(filters);
		}

		box.appendChild(list);
		this.root.appendChild(box);
		this.reveal();
	};

	function plainNumber(value) {
		return String(Math.round(Number(value) * 100) / 100);
	}

	/**
	 * Score by section - only where this page still holds the paper that was
	 * just sat (the review itself does not carry sections), which is the case
	 * straight after submitting. Absent for an unsectioned quiz.
	 */
	Player.prototype.sectionBreakdown = function (review) {
		var paper = this.paper;

		if (!paper || paper.attempt_id !== review.attempt_id || !this.sectionTitles()) {
			return null;
		}

		var sectionOf = {};
		var totals = {};

		paper.questions.forEach(function (q) {
			sectionOf[q.id] = q.section_id;
		});

		review.questions.forEach(function (q) {
			var id = sectionOf[q.id];

			if (id === undefined) {
				return;
			}

			totals[id] = totals[id] || { got: 0, max: 0 };
			totals[id].got += Number(q.points_awarded) || 0;
			totals[id].max += Number(q.points) || 0;
		});

		return this.sectionScores(paper.sections.map(function (section) {
			var t = totals[section.id] || { got: 0, max: 0 };

			return { title: section.title, got: t.got, max: t.max };
		}));
	};

	/**
	 * A "Score by section" block from rows of {title, got, max}, or null when
	 * fewer than two sections have marks - one row would only repeat the total.
	 */
	Player.prototype.sectionScores = function (rows) {
		rows = (rows || []).filter(function (t) {
			return Number(t.max) > 0;
		});

		if (rows.length < 2) {
			return null;
		}

		var box = el('div', 'tg-quiz__sections');
		var list = el('ul', 'tg-quiz__sections-list');

		box.appendChild(el('h3', 'tg-quiz__sections-title', this.text.bySection));

		rows.forEach(function (t) {
			var pct = Math.max(0, Math.min(100, Math.round(t.got / t.max * 100)));
			var row = el('li', 'tg-quiz__section-row');
			var bar = el('span', 'tg-quiz__section-bar');
			var fill = el('span', 'tg-quiz__section-fill');

			fill.style.width = pct + '%';
			bar.appendChild(fill);

			row.appendChild(el('span', 'tg-quiz__section-name', t.title));
			row.appendChild(bar);
			row.appendChild(el('span', 'tg-quiz__section-score',
				plainNumber(t.got) + ' / ' + plainNumber(t.max) + ' (' + pct + '%)'));
			list.appendChild(row);
		});

		if (!list.childNodes.length) {
			return null;
		}

		box.appendChild(list);

		return box;
	};

	/**
	 * All / Wrong / Not answered / Flagged, over the review list. Questions are
	 * hidden, not removed, so the numbering and the report forms stay put.
	 * Nothing is drawn when there is nothing to filter by.
	 */
	Player.prototype.reviewFilters = function (list) {
		var self = this;
		var rows = list.children;
		var counts = { all: rows.length, wrong: 0, blank: 0, flagged: 0 };

		for (var i = 0; i < rows.length; i++) {
			var verdict = (/tg-quiz__question--(\w+)/.exec(rows[i].className) || [])[1] || '';

			rows[i].setAttribute('data-verdict', verdict);

			if (verdict === 'wrong') {
				counts.wrong++;
			} else if (verdict === 'blank') {
				counts.blank++;
			}

			if (self.flagged[rows[i].getAttribute('data-question')]) {
				counts.flagged++;
				rows[i].setAttribute('data-flagged', '1');
			}
		}

		if (counts.wrong + counts.blank + counts.flagged === 0) {
			return null;
		}

		var bar = el('div', 'tg-quiz__filters');

		bar.setAttribute('role', 'group');
		bar.setAttribute('aria-label', this.text.filterLabel);

		var defs = [
			['all', this.text.filterAll],
			['wrong', this.text.wrong],
			['blank', this.text.blank],
			['flagged', this.text.flagged]
		];

		function apply(which, pressedButton) {
			for (var r = 0; r < rows.length; r++) {
				var show = which === 'all'
					|| (which === 'flagged' ? rows[r].getAttribute('data-flagged') === '1' : rows[r].getAttribute('data-verdict') === which);

				rows[r].hidden = !show;
			}

			var all = bar.querySelectorAll('button');

			for (var b = 0; b < all.length; b++) {
				all[b].setAttribute('aria-pressed', all[b] === pressedButton ? 'true' : 'false');
			}
		}

		defs.forEach(function (def) {
			if (def[0] === 'flagged' && counts.flagged === 0) {
				return;
			}

			var b = el('button', 'tg-quiz__filter', def[1] + ' (' + counts[def[0]] + ')');

			b.type = 'button';
			b.setAttribute('aria-pressed', def[0] === 'all' ? 'true' : 'false');
			b.disabled = counts[def[0]] === 0;
			b.addEventListener('click', function () {
				apply(def[0], b);
			});
			bar.appendChild(b);
		});

		return bar;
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
		head.appendChild(el('span', 'tg-quiz__awarded', question.points_awarded + ' / ' + question.points));

		item.appendChild(head);

		var passage = passageBlock(this.reviewPassages, question.passage_id, this.text.passage);

		if (passage) {
			item.appendChild(passage);
		}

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
