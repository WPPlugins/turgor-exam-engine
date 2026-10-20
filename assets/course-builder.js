/**
 * Course builder: sections, lessons, topics and quizzes in one list.
 *
 * A FLAT LIST THAT BEHAVES LIKE A TREE
 *
 * Every row carries a depth. A section sits at 0, a lesson in it at 1, that
 * lesson's topics at 2, and a quiz under a topic at 3. Nesting is not real DOM
 * nesting, which means a drag is one element move rather than a reparent, and
 * the form posts exactly what the eye reads top to bottom.
 *
 * The price is that "drag the lesson" has to mean "drag the lesson and
 * everything under it". That is what blockOf() is for, and it is the only
 * genuinely fiddly idea in this file.
 *
 * AN ENHANCEMENT, NOT THE MECHANISM
 *
 * Every row already carries hidden inputs written by PHP. If this script never
 * loads, the metabox still posts the tree it is showing and the course saves
 * unchanged - a broken enhancement leaves the course alone rather than
 * flattening it. Dragging, indenting and adding a topic do need the script;
 * adding a single lesson does not, because the picker posts its own value.
 *
 * WHAT IS DELIBERATELY NOT DRAG-ONLY
 *
 * Every row has move up and move down buttons. LearnDash reorders by drag
 * alone, which is no keyboard path at all and close to unusable on a touch
 * screen for a thirty-step course. Drag is the fast way; it is not the only
 * way.
 *
 * NO BUILD STEP AND NO JQUERY UI.
 */
(function () {
	'use strict';

	var tree = document.querySelector('[data-tg-tree]');

	if (!tree) {
		return;
	}

	var L10N = window.turgeeBuilderL10n || {};
	var FIELD = 'turgee_tree';
	var ORDER = 'turgee_tree_order';

	/**
	 * What each row may sit DIRECTLY inside; 'root' is the course itself.
	 * Mirrors CourseTree::PARENTS - the save applies the same table, so what
	 * the screen shows is what gets stored. 'group' is a Topic (a heading
	 * that groups lessons) and 'topic' is a Sub-lesson (a page in a lesson).
	 */
	var PARENTS = {
		section: ['root'],
		group: ['root', 'section'],
		lesson: ['root', 'section', 'group'],
		topic: ['lesson'],
		quiz: ['root', 'section', 'group', 'lesson', 'topic']
	};

	function mayHold(parentType, type) {
		return (PARENTS[type] || []).indexOf(parentType) !== -1;
	}

	var pick = document.querySelector('[data-tg-builder-pick]');
	var addLesson = document.querySelector('[data-tg-builder-add]');
	var addHint = document.querySelector('[data-tg-builder-hint]');
	var addSection = document.querySelector('[data-tg-add-section]');
	var addGroup = document.querySelector('[data-tg-add-group]');
	var addCourseQuiz = document.querySelector('[data-tg-add-course-quiz]');
	var expandAll = document.querySelector('[data-tg-expand-all]');
	var filter = document.querySelector('[data-tg-filter]');
	var tally = document.querySelector('[data-tg-tally]');
	var empty = document.querySelector('.tg-builder__empty');

	var dragging = null;
	var draggingBlock = [];
	var dragStartX = 0;
	var snapshot = null;

	var newKeys = 0;

	function rows() {
		return Array.prototype.slice.call(tree.querySelectorAll('[data-tg-row]'));
	}

	function typeOf(row) {
		return row.getAttribute('data-type') || 'lesson';
	}

	function depthOf(row) {
		return parseInt(row.getAttribute('data-depth'), 10) || 0;
	}

	function setDepth(row, depth) {
		row.setAttribute('data-depth', depth);
		row.style.setProperty('--tg-depth', depth);

		var input = row.querySelector('[data-tg-depth]');

		if (input) {
			input.value = depth;
		}
	}

	function titleOf(row) {
		var link = row.querySelector('.tg-row__title');

		if (link) {
			return link.textContent || '';
		}

		var field = row.querySelector('.tg-row__section-title');

		return field ? field.value : '';
	}

	/**
	 * A row and everything indented under it.
	 *
	 * The rule is positional and not by type on purpose: whatever is nested
	 * below a row belongs to it, whether that is a topic under a lesson or a
	 * quiz under that topic, and the block moves as one thing.
	 */
	function blockOf(row) {
		var depth = depthOf(row);
		var block = [row];
		var next = row.nextElementSibling;

		// WALKS SIBLINGS RATHER THAN INDEXING A FRESH rows() LIST.
		//
		// This is called several times per dragover, and dragover fires on
		// every pointer move. The querySelectorAll it used to do made a drag
		// cost a full scan of the tree per frame, on top of measuring every
		// row - the list stopped following the pointer and only caught up on
		// drop.
		//
		// A detached row - one just removed - simply has no siblings, so the
		// old special case for that is gone too.
		while (next) {
			if (!next.hasAttribute('data-tg-row')) {
				next = next.nextElementSibling;
				continue;
			}

			if (depthOf(next) <= depth) {
				break;
			}

			block.push(next);
			next = next.nextElementSibling;
		}

		return block;
	}

	function blockEnd(row) {
		var block = blockOf(row);

		return block[block.length - 1];
	}

	/**
	 * Puts every row at the deepest level it may legally sit, top to bottom.
	 *
	 * Depths are relative: a row at depth d sits inside the nearest row above
	 * it at depth d - 1. Each row keeps the depth it asks for when the row it
	 * would land inside may hold it (PARENTS); otherwise it moves out one
	 * level at a time until it can. Clamping rather than refusing means a
	 * drag that lands a lesson somewhere odd still produces a tree, and the
	 * editor sees where it went.
	 *
	 * Returns false when a row cannot sit anywhere - a sub-lesson with no
	 * lesson above it - which is the one case clamping cannot repair.
	 */
	function normalise() {
		var stack = [];
		var ok = true;

		rows().forEach(function (row) {
			var type = typeOf(row);
			var placed = -1;

			for (var depth = Math.min(depthOf(row), stack.length); depth >= 0; depth--) {
				if (mayHold(depth === 0 ? 'root' : typeOf(stack[depth - 1]), type)) {
					placed = depth;
					break;
				}
			}

			if (placed < 0) {
				ok = false;
				return;
			}

			setDepth(row, placed);
			stack = stack.slice(0, placed);
			stack.push(row);
		});

		return ok;
	}

	/** The row this one sits directly inside, or null for the course itself. */
	function parentOf(row) {
		var all = rows();
		var depth = depthOf(row);

		for (var index = all.indexOf(row) - 1; index >= 0; index--) {
			if (depthOf(all[index]) < depth) {
				return all[index];
			}
		}

		return null;
	}

	/** This row or the nearest row it sits inside that is of one of these types. */
	function ancestorOf(row, types) {
		while (row && types.indexOf(typeOf(row)) === -1) {
			row = parentOf(row);
		}

		return row || null;
	}

	/* ------------------------------------------------- what the header says */

	/**
	 * Recounts everything and rewrites the summary line.
	 *
	 * Counted from the DOM after every change rather than tracked as the
	 * changes happen. A running total is a second source of truth that drifts
	 * the first time an edit path forgets to update it, and the list is forty
	 * rows long - counting it is free.
	 */
	function retally() {
		var counts = { section: 0, group: 0, lesson: 0, topic: 0, quiz: 0 };

		rows().forEach(function (row) {
			counts[typeOf(row)]++;
		});

		if (!tally) {
			return;
		}

		var parts = [];

		['section', 'group', 'lesson', 'topic', 'quiz'].forEach(function (type) {
			if (counts[type] > 0) {
				parts.push(counts[type] + ' ' + plural(type, counts[type]));
			}
		});

		tally.textContent = parts.length ? parts.join(' · ') : (L10N.empty || 'Empty');
	}

	function plural(type, count) {
		if (count === 1) {
			return (L10N[type] || type).toLowerCase();
		}

		return L10N[type + 's'] || (type + 's');
	}

	/**
	 * Keeps each lesson's "N steps inside" and its toggle honest.
	 */
	function recount() {
		rows().forEach(function (row) {
			if (typeOf(row) !== 'lesson') {
				return;
			}

			var inside = blockOf(row).length - 1;

			row.setAttribute('data-children', inside);

			var label = row.querySelector('[data-tg-count]');

			if (inside === 0) {
				if (label) {
					label.parentNode.removeChild(label);
				}

				// A lesson with nothing left under it cannot stay collapsed:
				// there would be no way to tell it apart from an expanded one
				// and no way to open it, because the toggle is hidden.
				row.classList.remove('is-collapsed');

				return;
			}

			if (!label) {
				label = document.createElement('span');
				label.className = 'tg-row__count';
				label.setAttribute('data-tg-count', '');

				var main = row.querySelector('.tg-row__main');

				if (main) {
					main.appendChild(label);
				}
			}

			label.textContent = inside === 1
				? (L10N.stepInside || '1 step inside')
				: (L10N.stepsInside || '%d steps inside').replace('%d', inside);
		});
	}

	/* ------------------------------------------------------------ collapse */

	function applyCollapse() {
		var hideUntil = null;

		rows().forEach(function (row) {
			if (hideUntil !== null && depthOf(row) > hideUntil) {
				row.classList.add('is-hidden');
				return;
			}

			hideUntil = null;
			row.classList.remove('is-hidden');

			if (row.classList.contains('is-collapsed')) {
				hideUntil = depthOf(row);
			}
		});
	}

	function setCollapsed(row, collapsed) {
		row.classList.toggle('is-collapsed', collapsed);

		var toggle = row.querySelector('[data-tg-toggle]');

		if (toggle) {
			toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
		}
	}

	/** Lessons that have something to collapse. */
	function collapsible() {
		return rows().filter(function (row) {
			return typeOf(row) === 'lesson'
				&& parseInt(row.getAttribute('data-children'), 10) > 0;
		});
	}

	/**
	 * Makes the button say what it will do next.
	 *
	 * Read off the screen rather than from a remembered mode. A button whose
	 * label and action disagree - because somebody collapsed one lesson by
	 * hand - is worse than no button, and it starts out disagreeing if the
	 * label is written once in the markup: everything begins expanded, so the
	 * first thing it can do is collapse.
	 */
	function syncExpandLabel() {
		if (!expandAll) {
			return;
		}

		var lessons = collapsible();

		expandAll.hidden = lessons.length === 0;

		var anyOpen = lessons.some(function (row) {
			return !row.classList.contains('is-collapsed');
		});

		expandAll.textContent = anyOpen
			? (L10N.collapseAll || 'Collapse all')
			: (L10N.expandAll || 'Expand all');
	}

	if (expandAll) {
		expandAll.addEventListener('click', function () {
			var anyOpen = collapsible().some(function (row) {
				return !row.classList.contains('is-collapsed');
			});

			rows().forEach(function (row) {
				if (typeOf(row) === 'lesson') {
					setCollapsed(row, anyOpen);
				}
			});

			applyCollapse();
			syncExpandLabel();
		});
	}

	/* -------------------------------------------------------------- filter */

	/**
	 * Hides rows that do not match, and keeps the branch a match sits in.
	 *
	 * A match on a topic is useless without the lesson above it - you would
	 * see a topic and not know whose it is - so a row survives if it matches
	 * or if anything under it matches.
	 */
	function applyFilter() {
		var term = filter ? filter.value.trim().toLowerCase() : '';
		var all = rows();

		if (term === '') {
			all.forEach(function (row) {
				row.classList.remove('is-filtered');
			});

			applyCollapse();

			return;
		}

		var keep = [];

		all.forEach(function (row, index) {
			if (titleOf(row).toLowerCase().indexOf(term) !== -1) {
				keep[index] = true;

				// Everything above it that contains it.
				var depth = depthOf(row);

				for (var i = index - 1; i >= 0 && depth > 0; i--) {
					if (depthOf(all[i]) < depth) {
						keep[i] = true;
						depth = depthOf(all[i]);
					}
				}
			}
		});

		all.forEach(function (row, index) {
			// A filtered row is HIDDEN, never removed: its inputs still post,
			// so typing in the search box cannot change what saves.
			row.classList.toggle('is-filtered', !keep[index]);
			row.classList.remove('is-hidden');
		});
	}

	if (filter) {
		filter.addEventListener('input', applyFilter);

		// Enter in a search field submits the form, which on this screen means
		// publishing the course because somebody was looking for a lesson.
		filter.addEventListener('keydown', function (event) {
			if (event.key === 'Enter') {
				event.preventDefault();
			}
		});
	}


	/* ------------------------------------------------------ connector lines */

	/**
	 * Draws the tree lines down the left of every row.
	 *
	 * For each level from 1 up to the row's own depth, a column says whether
	 * the line at that level carries on past this row (a following row at that
	 * same level before anything shallower), and for the row's own level
	 * whether it is a tee (more siblings below) or an elbow (the last one).
	 * Counted from the visible rows after every change, like the tally.
	 */
	function drawGuides() {
		var all = rows().filter(function (row) {
			return !row.classList.contains('is-hidden');
		});

		all.forEach(function (row, index) {
			var depth = depthOf(row);
			var kinds = [];

			for (var level = 1; level <= depth; level++) {
				var continues = false;

				for (var next = index + 1; next < all.length; next++) {
					var nextDepth = depthOf(all[next]);

					if (nextDepth < level) {
						break;
					}

					if (nextDepth === level) {
						continues = true;
						break;
					}
				}

				kinds.push(level < depth ? (continues ? 'pass' : 'none') : (continues ? 'tee' : 'elbow'));
			}

			var signature = kinds.join(',');
			var box = null;

			for (var child = row.firstElementChild; child; child = child.nextElementSibling) {
				if (child.classList && child.classList.contains('tg-row__guides')) {
					box = child;
					break;
				}
			}

			if (!box) {
				box = document.createElement('span');
				box.className = 'tg-row__guides';
				box.setAttribute('aria-hidden', 'true');
				row.insertBefore(box, row.firstChild);
			}

			if (box.getAttribute('data-sig') === signature) {
				return;
			}

			box.setAttribute('data-sig', signature);
			box.textContent = '';

			kinds.forEach(function (kind) {
				var cell = document.createElement('span');
				cell.className = 'tg-g tg-g--' + kind;
				box.appendChild(cell);
			});
		});
	}

	/* ------------------------------------------------------------- refresh */

	function refresh() {
		if (!normalise() && snapshot) {
			// Only reachable from a drag, and only when the drop orphaned
			// something. Putting the rows back is the honest response: the
			// alternative is deleting a step the editor did not ask to lose.
			restore(snapshot);
			normalise();
		}

		recount();
		retally();
		syncExpandLabel();
		applyCollapse();
		applyFilter();
		syncLibrary();
		drawGuides();

		if (empty) {
			empty.hidden = tree.querySelector('[data-tg-row]') !== null;
		}
	}

	function takeSnapshot() {
		return rows().map(function (row) {
			return { row: row, depth: depthOf(row) };
		});
	}

	function restore(snap) {
		snap.forEach(function (item) {
			tree.appendChild(item.row);
			setDepth(item.row, item.depth);
		});
	}

	/* ---------------------------------------------------------------- drag */

	function makeDraggable(row) {
		row.setAttribute('draggable', 'true');

		// A draggable ancestor swallows text selection inside a field, so a
		// section heading could be clicked but not selected or edited. The row
		// stops being draggable while its title field is in use.
		var title = row.querySelector('.tg-row__section-title');

		if (title) {
			title.addEventListener('focus', function () {
				row.setAttribute('draggable', 'false');
			});

			title.addEventListener('blur', function () {
				row.setAttribute('draggable', 'true');
			});
		}

		row.addEventListener('dragstart', function (event) {
			if (event.target && event.target.tagName === 'INPUT') {
				event.preventDefault();
				return;
			}

			dragging = row;
			draggingBlock = blockOf(row);
			dragStartX = event.clientX;
			snapshot = takeSnapshot();

			draggingBlock.forEach(function (member) {
				member.classList.add('is-dragging');
			});

			// Firefox will not start a drag at all without data set.
			if (event.dataTransfer) {
				event.dataTransfer.effectAllowed = 'move';
				event.dataTransfer.setData('text/plain', row.getAttribute('data-id') || '');
			}
		});

		row.addEventListener('dragend', function () {
			draggingBlock.forEach(function (member) {
				member.classList.remove('is-dragging');
			});

			dragging = null;
			draggingBlock = [];

			refresh();

			snapshot = null;
		});
	}

	/**
	 * Reorders the list live, as the pointer moves.
	 *
	 * MEASURES ONE ROW, NOT ALL OF THEM.
	 *
	 * The first version asked every row in the tree for its bounding box on
	 * every dragover, and dragover fires on every pointer move. Forty forced
	 * layouts per frame, then a DOM write whether or not anything had changed:
	 * the rows stopped following the pointer and appeared to jump into place
	 * only on drop.
	 *
	 * The row under the pointer is the only one that needs measuring, and the
	 * event already says which one that is.
	 */
	tree.addEventListener('dragover', function (event) {
		if (!dragging) {
			return;
		}

		// Unconditional, and before any of the early exits below: without it
		// the browser refuses the drop entirely.
		event.preventDefault();

		if (ghost && !ghost.parentNode) {
			dragStartX = event.clientX;
			tree.appendChild(ghost);
		}

		reposition(event);
		relevel(event);
		drawGuides();
	});

	/** Moves the dragged block above or below the row under the pointer. */
	function reposition(event) {
		var over = event.target && event.target.closest
			? event.target.closest('[data-tg-row]')
			: null;

		if (!over || draggingBlock.indexOf(over) !== -1) {
			return;
		}

		var box = over.getBoundingClientRect();

		// Against the row's MIDPOINT rather than its top edge - with the top
		// edge the row jumps a place early and the list feels like it is
		// fighting you.
		var anchor = event.clientY < box.top + box.height / 2
			? over
			: blockEnd(over).nextElementSibling;

		// The lower half of a row that can HOLD what is being dragged - a
		// section or topic heading for a lesson, a lesson for a quiz - drops
		// it in as that row's first item, right under it, not after
		// everything the row already holds.
		if (anchor !== over && mayHold(typeOf(over), typeOf(dragging))) {
			anchor = over.nextElementSibling;
		}

		// An anchor INSIDE the block being dragged means "leave it where it
		// is" - it happens whenever the pointer is just below the row above
		// the block. Inserting against it would splice the block into itself
		// and shuffle its own members out of order.
		if (anchor && draggingBlock.indexOf(anchor) !== -1) {
			return;
		}

		var tail = draggingBlock[draggingBlock.length - 1];

		// ALREADY THERE. Without this check every pointer move rewrites the
		// DOM to the arrangement it already had.
		if (tail.nextElementSibling === anchor) {
			return;
		}

		// The whole block moves, in order, so a lesson keeps its sub-lessons
		// and they keep their quizzes.
		draggingBlock.forEach(function (member) {
			if (anchor) {
				tree.insertBefore(member, anchor);
			} else {
				tree.appendChild(member);
			}
		});
	}

	/**
	 * Decides what the dragged block now sits INSIDE.
	 *
	 * Reordering alone never changed the hierarchy: a lesson dragged under a
	 * section kept the depth it had and stayed outside it. Now the block goes
	 * into the deepest row above it that may hold it (PARENTS) - a lesson
	 * dropped under a section or topic joins it, a quiz dropped under a
	 * lesson joins that lesson. Moving the pointer left while dragging steps
	 * out one level per indent, and right steps back in, the way WordPress's
	 * menu editor works.
	 */
	function relevel(event) {
		var first = draggingBlock[0];
		var prev = first.previousElementSibling;

		while (prev && !prev.hasAttribute('data-tg-row')) {
			prev = prev.previousElementSibling;
		}

		// The rows the block could sit inside: prev and everything prev sits
		// in, outermost first, so chain[d - 1] is the parent at depth d.
		var chain = [];

		for (var row = prev, depth = Infinity; row; row = row.previousElementSibling) {
			if (row.hasAttribute('data-tg-row') && depthOf(row) < depth) {
				chain.unshift(row);
				depth = depthOf(row);

				if (depth === 0) {
					break;
				}
			}
		}

		var type = typeOf(dragging);
		var allowed = [];
		var keepsNext = [];

		var next = draggingBlock[draggingBlock.length - 1].nextElementSibling;

		while (next && !next.hasAttribute('data-tg-row')) {
			next = next.nextElementSibling;
		}

		for (var d = 0; d <= chain.length; d++) {
			if (!mayHold(d === 0 ? 'root' : typeOf(chain[d - 1]), type)) {
				continue;
			}

			allowed.push(d);

			// A level that leaves the row below where it was: at or above
			// its depth, or one up when the block can take it in. Shallower
			// than that would pull the rest of a lesson out of the lesson
			// just because a quiz landed in the middle of it.
			if (!next || d >= depthOf(next) || (d === depthOf(next) - 1 && mayHold(type, typeOf(next)))) {
				keepsNext.push(d);
			}
		}

		if (keepsNext.length) {
			allowed = keepsNext;
		}

		if (allowed.length === 0) {
			return;
		}

		var steps = Math.round((event.clientX - dragStartX) / indentWidth());
		var wanted = allowed[allowed.length - 1] + steps;
		var chosen = allowed[allowed.length - 1];

		allowed.forEach(function (option) {
			if (Math.abs(option - wanted) < Math.abs(chosen - wanted)) {
				chosen = option;
			}
		});

		var by = chosen - depthOf(dragging);

		if (by !== 0) {
			draggingBlock.forEach(function (member) {
				setDepth(member, Math.max(0, depthOf(member) + by));
			});
		}
	}

	var indentPx = 0;

	/** One level of indent in pixels, read once from the stylesheet. */
	function indentWidth() {
		if (indentPx) {
			return indentPx;
		}

		var value = getComputedStyle(tree).getPropertyValue('--tg-indent').trim();
		var number = parseFloat(value);

		if (/em$/.test(value)) {
			number *= parseFloat(getComputedStyle(tree).fontSize) || 16;
		}

		indentPx = number > 0 ? number : 28;

		return indentPx;
	}

	tree.addEventListener('drop', function (event) {
		event.preventDefault();

		if (ghost && ghost.parentNode && !ghostDropped) {
			keepGhost();
		}
	});

	/* ------------------------------------------------------- free samples */

	// Visual only - the select still posts whatever it holds even while
	// hidden, but nothing reads it unless the checkbox beside it is on, so a
	// mode chosen and then unticked is not lost, only unused.
	tree.addEventListener('change', function (event) {
		var target = event.target;

		if (!target || !target.matches || !target.matches('[data-tg-sample-toggle]')) {
			return;
		}

		var row = target.closest('[data-tg-row]');
		var select = row ? row.querySelector('[data-tg-sample-mode]') : null;

		if (select) {
			select.hidden = !target.checked;
		}
	});

	/* ------------------------------------------------------------- buttons */

	tree.addEventListener('click', function (event) {
		var target = event.target;

		if (!target || !target.closest) {
			return;
		}

		var row = target.closest('[data-tg-row]');

		if (!row) {
			return;
		}

		if (target.closest('[data-tg-toggle]')) {
			setCollapsed(row, !row.classList.contains('is-collapsed'));
			applyCollapse();
			return;
		}

		if (target.closest('[data-tg-remove]')) {
			removeRow(row);
			return;
		}

		if (target.closest('[data-tg-indent]')) {
			shift(row, 1);
			refresh();
			return;
		}

		if (target.closest('[data-tg-outdent]')) {
			shift(row, -1);
			refresh();
			return;
		}

		if (target.closest('[data-tg-up]')) {
			move(row, -1);
			return;
		}

		if (target.closest('[data-tg-down]')) {
			move(row, 1);
			return;
		}

		var adder = target.closest('[data-tg-add-child]');

		if (adder) {
			// The + buttons on a row are now a shortcut into the library:
			// select this row, switch to that tab, and put the cursor in the
			// search box. One way to add things rather than two that can
			// disagree about where they land.
			// A topic is a heading, not a post: there is nothing to pick.
			if (adder.getAttribute('data-tg-add-child') === 'group') {
				addHeading('group', row);
				return;
			}

			select(row);
			openLibrary(adder.getAttribute('data-tg-add-child'));

			return;
		}

		// Anything else on the row selects it. Not links or fields - a click
		// on a title is a click on a link, and one inside a section heading is
		// somebody about to type.
		if (!target.closest('a') && !target.closest('input')) {
			select(row === selected ? null : row);
		}
	});

	/**
	 * Move a block one place up or down, past whatever is beside it.
	 *
	 * "Past whatever is beside it" and not "one row" - a lesson moving up over
	 * another lesson has to clear that lesson's topics too, or it lands in the
	 * middle of them.
	 */
	function move(row, direction) {
		var all = rows();
		var block = blockOf(row);
		var depth = depthOf(row);
		var start = all.indexOf(block[0]);
		var finish = all.indexOf(block[block.length - 1]);

		// A move can put a row somewhere it cannot legally be - the first
		// topic of a lesson moving up would land above that lesson, with
		// nothing to hang from. refresh() puts the tree back when that
		// happens, which reads as the row declining to move.
		snapshot = takeSnapshot();

		if (direction < 0) {
			if (start === 0) {
				snapshot = null;
				return;
			}

			// The nearest row above that is not nested inside something deeper
			// than us: that is the top of the block we are stepping over.
			var target = start - 1;

			while (target > 0 && depthOf(all[target]) > depth) {
				target--;
			}

			block.forEach(function (member) {
				tree.insertBefore(member, all[target]);
			});
		} else {
			if (finish === all.length - 1) {
				snapshot = null;
				return;
			}

			// Past the WHOLE of whatever comes next, not past one row - a
			// lesson stepping over another lesson has to clear its topics too,
			// or it lands in the middle of them.
			var after = blockEnd(all[finish + 1]);

			block.forEach(function (member) {
				after.parentNode.insertBefore(member, after.nextSibling);
				after = member;
			});
		}

		refresh();

		snapshot = null;

		row.scrollIntoView({ block: 'nearest' });
	}

	function removeRow(row) {
		var block = blockOf(row);

		// Back into the picker, so removing a lesson by accident is undone by
		// adding it again rather than by reloading and losing the reordering.
		// Lessons only: a topic or quiz may sit in several lessons, so it was
		// never taken out of its picker to begin with.
		if (pick && typeOf(row) === 'lesson') {
			var option = document.createElement('option');

			option.value = row.getAttribute('data-id') || '';
			option.textContent = titleOf(row);
			pick.appendChild(option);
		}

		block.forEach(function (member) {
			member.parentNode.removeChild(member);
		});

		refresh();
	}

	/**
	 * Indent or outdent a row, carrying whatever is under it.
	 *
	 * The undo restores the depths RECORDED before the move, not the depths
	 * arrived at minus the step. Those are not the same thing, and the
	 * difference was a real bug: outdenting a lesson already at the margin
	 * clamped to 0, looked like "no change", and the arithmetic undo then
	 * added one back - so outdent pushed the lesson INTO the section above.
	 */
	function shift(row, by) {
		var block = blockOf(row);
		var before = block.map(depthOf);

		block.forEach(function (member) {
			setDepth(member, Math.max(0, depthOf(member) + by));
		});

		normalise();

		if (depthOf(row) === before[0]) {
			block.forEach(function (member, index) {
				setDepth(member, before[index]);
			});

			normalise();
		}
	}

	/** A quiz in the course, a section or a topic - not inside a lesson. */
	function isCourseQuiz(row) {
		return !!row && typeOf(row) === 'quiz' && !ancestorOf(parentOf(row), ['lesson']);
	}

	/* -------------------------------------------------- into the library */

	/**
	 * The + buttons on a row are a shortcut into the sidebar.
	 *
	 * They used to open a picker that slid in under the row. That worked, and
	 * it was a SECOND way to add a step alongside the library - two controls
	 * with their own rules about where a thing lands, which is one more than
	 * the number that can be right.
	 */
	function openLibrary(type) {
		if (!side) {
			return;
		}

		var tab = side.querySelector('[data-tg-tab="' + type + '"]');

		if (tab) {
			tab.click();
		}

		if (sideSearch) {
			sideSearch.focus();
			sideSearch.select();
		}

		// A metabox somebody collapsed, or one below the fold, is a panel that
		// silently did nothing when the button was pressed.
		var box = side.closest('.postbox');

		if (box) {
			box.classList.remove('closed');
		}

		side.scrollIntoView({ block: 'nearest' });
	}


	/**
	 * Whether this lesson's branch already holds that step.
	 *
	 * Asked of the LESSON and not of the row clicked, because the unique key
	 * is on the lesson: a quiz under a topic and the same quiz under that
	 * topic's lesson collide.
	 */
	function alreadyInLesson(row, type, id) {
		var all = rows();
		var index = all.indexOf(row);
		var found = false;

		while (index >= 0 && typeOf(all[index]) !== 'lesson') {
			index--;
		}

		if (index < 0) {
			return false;
		}

		blockOf(all[index]).forEach(function (member) {
			if (typeOf(member) === type && member.getAttribute('data-id') === String(id)) {
				found = true;
			}
		});

		return found;
	}

	/* ----------------------------------------------------------------- add */

	if (addLesson && pick) {
		addLesson.addEventListener('click', function () {
			if (!pick.value) {
				// Nothing chosen in the list: open the Lessons tab of Add
				// content, aimed at the end of the course, with the cursor in
				// "Title of a new lesson" - pick one there or create one.
				select(null);
				openLibrary('lesson');

				if (sideNew) {
					sideNew.focus();
				}

				return;
			}

			if (addHint) {
				addHint.textContent = '';
			}

			var chosen = pick.options[pick.selectedIndex];

			var row = buildRow({
				type: 'lesson',
				id: pick.value,
				title: chosen.textContent,
				depth: 0,
				href: 'post.php?post=' + encodeURIComponent(pick.value) + '&action=edit'
			});

			tree.appendChild(row);
			makeDraggable(row);

			// Taken out of the picker so it cannot be added twice, and the
			// select reset so it does not also post this ID on save.
			chosen.parentNode.removeChild(chosen);
			pick.value = '';

			refresh();
			row.scrollIntoView({ block: 'nearest' });
		});
	}

	/**
	 * Adds a section or topic heading and puts the cursor in its title.
	 *
	 * A topic goes inside the section it was asked for from (its + Topic
	 * button, or the selected row's section), otherwise at the end of the
	 * course. A section always goes at the end: sections do not nest.
	 */
	function addHeading(type, from) {
		var section = type === 'group' ? ancestorOf(from, ['section']) : null;
		var row = buildRow({ type: type, id: 0, title: '', depth: section ? depthOf(section) + 1 : 0 });
		var after = section ? blockEnd(section) : null;

		if (after) {
			after.parentNode.insertBefore(row, after.nextSibling);
		} else {
			tree.appendChild(row);
		}

		makeDraggable(row);
		refresh();
		select(row);

		var input = row.querySelector('.tg-row__section-title');

		if (input) {
			input.focus();
		}
	}

	if (addSection) {
		addSection.addEventListener('click', function () {
			addHeading('section', null);
		});
	}

	if (addGroup) {
		addGroup.addEventListener('click', function () {
			addHeading('group', selected);
		});
	}

	/* ------------------------------------------------------------- library */

	/**
	 * The sidebar: browse the site's content and add it where you say.
	 *
	 * THE PROBLEM IT SOLVES, WHICH IS NOT "BROWSING"
	 *
	 * A lesson can go at the end of the course and that needs no target. A
	 * topic cannot: it hangs off a lesson, and something has to say which.
	 * LearnDash answers that by making you drag the topic to the right place,
	 * which is the answer that does not exist for a keyboard and is miserable
	 * on a touch screen.
	 *
	 * Here the tree has a selected row, the panel says in words what it will
	 * add to, and the Add button refuses with a reason when there is nowhere
	 * for the thing to go.
	 */

	var side = document.querySelector('[data-tg-side]');
	var sideAdd = side && side.querySelector('[data-tg-side-add]');
	var sideHint = side && side.querySelector('[data-tg-side-hint]');
	var sideSearch = side && side.querySelector('[data-tg-side-search]');
	var sideTarget = side && side.querySelector('[data-tg-target]');
	var sideNew = side && side.querySelector('[data-tg-side-new]');
	var sideCreate = side && side.querySelector('[data-tg-side-create]');

	var sideType = 'lesson';
	var selected = null;

	function sideList(type) {
		return side ? side.querySelector('[data-tg-side-list="' + type + '"]') : null;
	}

	function sideItems(type) {
		var list = sideList(type);

		return list ? Array.prototype.slice.call(list.querySelectorAll('[data-tg-item]')) : [];
	}

	function ticked() {
		return sideItems(sideType).filter(function (item) {
			var box = item.querySelector('[data-tg-side-check]');

			return box && box.checked && !box.disabled;
		});
	}

	/** The lesson a row belongs to: itself, or the nearest lesson above it. */
	function owningLesson(row) {
		if (!row) {
			return null;
		}

		return ancestorOf(row, ['lesson']);
	}

	/**
	 * Where the next add would land, and whether it can land at all.
	 *
	 * Returns { after, depth, host, beside }: the row to insert after (null
	 * for the end of the course), the depth, the row it goes INSIDE (null for
	 * the course itself) and, when it goes next to the selected row rather
	 * than into it, that row. Null when there is nowhere - a sub-lesson with
	 * no lesson selected - so the caller can say why rather than adding the
	 * row somewhere and letting normalise() quietly drop it.
	 *
	 * The rules are PARENTS: a lesson goes into a section or topic, a
	 * sub-lesson into a lesson, a quiz into any of them or the course.
	 */
	function landing(type) {
		if (type === 'topic') {
			var owner = owningLesson(selected);

			return owner ? inside(owner) : null;
		}

		if (!selected) {
			return { after: null, depth: 0, host: null, beside: null };
		}

		// A section or topic heading selected: the new row goes inside it.
		if (mayHold(typeOf(selected), type)) {
			return inside(selected);
		}

		if (type === 'lesson') {
			// Next to the lesson the selection belongs to (lessons do not
			// nest), in whatever section or topic that lesson is in.
			return besideOf(owningLesson(selected) || selected);
		}

		// A quiz: next to a selected course, section or topic quiz; otherwise
		// inside the sub-lesson or lesson the selection belongs to.
		if (isCourseQuiz(selected)) {
			return besideOf(selected);
		}

		var container = ancestorOf(selected, ['topic', 'lesson']);

		return container ? inside(container) : besideOf(selected);
	}

	function inside(row) {
		return { after: blockEnd(row), depth: depthOf(row) + 1, host: row, beside: null };
	}

	function besideOf(row) {
		return { after: blockEnd(row), depth: depthOf(row), host: parentOf(row), beside: row };
	}

	function describeTarget() {
		if (!sideTarget) {
			return;
		}

		var where = landing(sideType);

		if (!where) {
			sideTarget.textContent = '—';
		} else if (where.beside) {
			sideTarget.textContent = (L10N.afterItem || 'after %s').replace('%s', titleOf(where.beside) || '—');
		} else if (where.host) {
			sideTarget.textContent = (L10N.inside || 'inside %s').replace('%s', titleOf(where.host) || '—');
		} else {
			sideTarget.textContent = L10N.endOfCourse || 'the end of the course';
		}
	}

	/**
	 * Keeps the panel honest about the tree it is pointing at.
	 *
	 * Recomputed on every change rather than patched as things are added: the
	 * tree can also change by drag, by remove, and by the no-JavaScript
	 * picker, and a panel that only updates on its own actions goes stale the
	 * first time somebody uses another one.
	 */
	function syncLibrary() {
		if (!side) {
			return;
		}

		// The selected row may have been removed - by its own Remove button,
		// or with the lesson it hung off. Everything the Add button does is
		// computed from it, so a stale reference points the panel at a node
		// that is not in the document any more.
		if (selected && rows().indexOf(selected) === -1) {
			selected = null;
		}

		var inCourse = {};

		rows().forEach(function (row) {
			if (typeOf(row) === 'lesson') {
				inCourse[row.getAttribute('data-id')] = true;
			}
		});

		sideItems('lesson').forEach(function (item) {
			var already = inCourse[item.getAttribute('data-id')] === true;
			var box = item.querySelector('[data-tg-side-check]');
			var flag = item.querySelector('[data-tg-side-in]');

			if (box) {
				box.disabled = already;

				if (already) {
					box.checked = false;
				}
			}

			if (flag) {
				flag.hidden = !already;
			}
		});

		describeTarget();
		syncAddButton();
	}

	function syncAddButton() {
		if (!sideAdd) {
			return;
		}

		var picked = ticked().length;
		var where = landing(sideType);

		sideAdd.disabled = picked === 0 || where === null;

		if (!sideHint) {
			return;
		}

		if (where === null) {
			sideHint.textContent = L10N.needLesson || 'Select a lesson in the course first.';
		} else if (picked === 0) {
			sideHint.textContent = L10N.nonePicked || 'Tick something to add.';

			// Say how to reach the other place a quiz can go.
			if (sideType === 'quiz' && where.host && ['lesson', 'topic'].indexOf(typeOf(where.host)) !== -1) {
				sideHint.textContent += ' ' + (L10N.courseQuizHint || 'To add a quiz to the course itself, click the selected row again to clear it.');
			}
		} else {
			sideHint.textContent = '';
		}
	}

	/* ------------------------------------------------------- tabs & search */

	if (side) {
		side.addEventListener('click', function (event) {
			var tab = event.target.closest('[data-tg-tab]');

			if (tab) {
				sideType = tab.getAttribute('data-tg-tab');

				Array.prototype.forEach.call(
					side.querySelectorAll('[data-tg-tab]'),
					function (button) {
						button.setAttribute(
							'aria-selected',
							button === tab ? 'true' : 'false'
						);
					}
				);

				['lesson', 'topic', 'quiz'].forEach(function (type) {
					var list = sideList(type);

					if (list) {
						list.hidden = type !== sideType;
					}
				});

				filterLibrary();
				describeTarget();
				syncAddButton();

				if (sideNew) {
					sideNew.placeholder = {
						lesson: L10N.newLesson || 'Title of a new lesson',
						topic: L10N.newTopic || 'Title of a new topic',
						quiz: L10N.newQuiz || 'Title of a new quiz'
					}[sideType];
				}

				return;
			}

			if (event.target.closest('[data-tg-side-add]')) {
				addFromLibrary();
			}

			if (event.target.closest('[data-tg-side-create]')) {
				createAndAdd();
			}
		});

		// CHANGE, NOT CLICK. A click on the label text toggles the box without
		// the click ever landing on the box, so a click handler leaves the Add
		// button disabled while a row sits there visibly ticked.
		side.addEventListener('change', function (event) {
			if (event.target.closest('[data-tg-side-check]')) {
				syncAddButton();
			}
		});
	}

	function filterLibrary() {
		var term = sideSearch ? sideSearch.value.trim().toLowerCase() : '';

		sideItems(sideType).forEach(function (item) {
			var title = item.getAttribute('data-title') || '';

			item.hidden = term !== '' && title.indexOf(term) === -1;
		});
	}

	if (sideSearch) {
		sideSearch.addEventListener('input', filterLibrary);

		// Enter in a search field submits the form, which on this screen means
		// updating the course because somebody was looking for a quiz.
		sideSearch.addEventListener('keydown', function (event) {
			if (event.key === 'Enter') {
				event.preventDefault();
			}
		});
	}

	// "Add quiz to course" under the tree: clear the selection so the quiz
	// lands in the course itself, then open the quiz list.
	if (addCourseQuiz) {
		addCourseQuiz.addEventListener('click', function () {
			select(null);
			openLibrary('quiz');
		});
	}

	/* ------------------------------------------------------------- the add */

	/**
	 * Creates a lesson, topic or quiz by title (Admin\QuickCreate), puts it
	 * in its list ticked, and adds it exactly as if it had been picked - so
	 * it lands where the panel says "Adding to".
	 */
	function createAndAdd() {
		var title = sideNew ? sideNew.value.trim() : '';

		if (!title) {
			if (sideHint) {
				sideHint.textContent = L10N.typeTitle || 'Type a title first.';
			}

			if (sideNew) {
				sideNew.focus();
			}

			return;
		}

		var type = sideType;
		var body = new FormData();
		body.append('action', 'turgee_builder_create');
		body.append('nonce', L10N.createNonce || '');
		body.append('type', type);
		body.append('title', title);

		if (sideCreate) {
			sideCreate.disabled = true;
		}

		if (sideHint) {
			sideHint.textContent = L10N.creating || 'Creating…';
		}

		fetch(L10N.ajaxUrl || window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (!json || !json.success) {
					throw new Error((json && json.data && json.data.message) || '');
				}

				var item = libraryItem(type, json.data);
				var list = sideList(type);
				var empty = list && list.querySelector('.tg-side__empty');

				if (empty) {
					empty.parentNode.removeChild(empty);
				}

				if (list) {
					list.insertBefore(item, list.firstChild);
				}

				// Only the new one is added, whatever else was ticked.
				sideItems(type).forEach(function (other) {
					var box = other.querySelector('[data-tg-side-check]');

					if (box && other !== item) {
						box.checked = false;
					}
				});

				addFromLibrary();

				if (sideNew) {
					sideNew.value = '';
				}

				if (sideHint) {
					sideHint.textContent = L10N.created || 'Created and added.';
				}

				if (addHint && type === 'lesson') {
					addHint.textContent = '';
				}
			})
			.catch(function (error) {
				if (sideHint) {
					sideHint.textContent = error.message || L10N.createFailed || 'Could not create it.';
				}
			})
			.then(function () {
				if (sideCreate) {
					sideCreate.disabled = false;
				}
			});
	}

	/** A side-panel list row for a post just created, ticked. */
	function libraryItem(type, data) {
		var item = document.createElement('li');
		item.className = 'tg-side__item';
		item.setAttribute('data-tg-item', '');
		item.setAttribute('draggable', 'true');
		item.setAttribute('data-id', data.id);
		item.setAttribute('data-title', String(data.title).toLowerCase());

		var label = document.createElement('label');
		label.className = 'tg-side__pick';

		var box = document.createElement('input');
		box.type = 'checkbox';
		box.setAttribute('data-tg-side-check', '');
		box.checked = true;
		label.appendChild(box);

		var name = document.createElement('span');
		name.className = 'tg-side__name';
		name.textContent = data.title;
		label.appendChild(name);
		item.appendChild(label);

		var inCourse = document.createElement('span');
		inCourse.className = 'tg-side__in';
		inCourse.setAttribute('data-tg-side-in', '');
		inCourse.hidden = true;
		item.appendChild(inCourse);

		return item;
	}

	if (sideNew) {
		// Enter creates rather than submitting (and updating) the course.
		sideNew.addEventListener('keydown', function (event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				createAndAdd();
			}
		});
	}

	function addFromLibrary() {
		var where = landing(sideType);
		var picked = ticked();

		if (!where || picked.length === 0) {
			return;
		}

		// A quiz not inside a lesson or sub-lesson is one of the course's own
		// quizzes, wherever its section or topic is.
		var lesson = sideType === 'lesson' ? null : ancestorOf(where.host, ['lesson']);
		var courseLevel = sideType === 'quiz' && !lesson;
		var skipped = [];
		var after = where.after;
		var last = null;

		picked.forEach(function (item) {
			var id = item.getAttribute('data-id');
			var title = item.querySelector('.tg-side__name').textContent;

			// turgee_lesson_structure is UNIQUE on (lesson_id, item_type,
			// item_id), so the same quiz twice in one lesson is not a
			// duplicate row - it is a failed save. Named in the hint rather
			// than dropped in silence.
			if (lesson && alreadyInLesson(lesson, sideType, id)) {
				skipped.push(title);
				return;
			}

			// UNIQUE (course_id, item_type, item_id) for the course's own
			// quizzes, same as for lessons.
			if (courseLevel && rows().some(function (other) {
				return isCourseQuiz(other) && other.getAttribute('data-id') === String(id);
			})) {
				skipped.push(title);
				return;
			}

			var row = buildRow({
				type: sideType,
				id: id,
				title: title,
				depth: where.depth,
				href: 'post.php?post=' + encodeURIComponent(id) + '&action=edit'
			});

			if (after) {
				after.parentNode.insertBefore(row, after.nextSibling);
			} else {
				tree.appendChild(row);
			}

			makeDraggable(row);

			after = row;
			last = row;

			var box = item.querySelector('[data-tg-side-check]');

			if (box) {
				box.checked = false;
			}
		});

		refresh();

		if (sideHint) {
			sideHint.textContent = skipped.length
				? (courseLevel
					? (L10N.alreadyInCourse || 'Already in the course, skipped: %s')
					: (L10N.alreadyIn || 'Already in that lesson, skipped: %s')
				).replace('%s', skipped.join(', '))
				: '';
		}

		if (last) {
			last.scrollIntoView({ block: 'nearest' });
		}
	}

	/* ------------------------------------------------------- tree selection */

	function select(row) {
		if (selected) {
			selected.classList.remove('is-selected');
		}

		selected = row;

		if (selected) {
			selected.classList.add('is-selected');
		}

		describeTarget();
		syncAddButton();
	}

	/**
	 * Builds a row that matches the ones PHP rendered.
	 *
	 * DOM calls and textContent throughout, never innerHTML: a title is
	 * author-written and goes in as TEXT. The one place this file touches
	 * content somebody else wrote is the one place an innerHTML would be a
	 * scripting hole in wp-admin.
	 */
	function buildRow(spec) {
		var key = 'n' + (newKeys++);
		var row = document.createElement('li');

		row.className = 'tg-row tg-row--' + spec.type;
		row.setAttribute('data-tg-row', '');
		row.setAttribute('data-type', spec.type);
		row.setAttribute('data-id', spec.id);
		row.setAttribute('data-key', key);
		row.setAttribute('data-depth', spec.depth);
		row.setAttribute('data-children', '0');
		row.style.setProperty('--tg-depth', spec.depth);

		var grip = document.createElement('span');
		grip.className = 'tg-row__grip';
		grip.setAttribute('aria-hidden', 'true');
		row.appendChild(grip);

		if (spec.type === 'lesson') {
			var toggle = document.createElement('button');
			toggle.type = 'button';
			toggle.className = 'tg-row__toggle';
			toggle.setAttribute('data-tg-toggle', '');
			toggle.setAttribute('aria-expanded', 'true');
			toggle.appendChild(hiddenLabel(L10N.collapse || 'Collapse this lesson'));
			row.appendChild(toggle);
		}

		var badge = document.createElement('span');
		badge.className = 'tg-row__badge';
		badge.title = L10N[spec.type] || spec.type;
		badge.appendChild(glyph((L10N.letters || {})[spec.type] || '?'));
		badge.appendChild(hiddenLabel(L10N[spec.type] || spec.type));
		row.appendChild(badge);

		var main = document.createElement('span');
		main.className = 'tg-row__main';

		if (spec.type === 'section' || spec.type === 'group') {
			var title = document.createElement('input');
			title.type = 'text';
			title.className = 'tg-row__section-title';
			title.name = FIELD + '[' + key + '][title]';
			title.value = spec.title;
			title.placeholder = spec.type === 'group'
				? (L10N.groupTip || 'Topic title')
				: (L10N.sectionTip || 'Section title');
			main.appendChild(title);
		} else {
			var link = document.createElement('a');
			link.className = 'tg-row__title';
			link.href = spec.href;
			link.target = '_blank';
			link.rel = 'noopener';
			link.textContent = spec.title;
			main.appendChild(link);

			// A new tab, like the title: leaving this screen loses unsaved
			// rearranging.
			var edit = document.createElement('a');
			edit.className = 'tg-row__edit';
			edit.href = spec.href;
			edit.target = '_blank';
			edit.rel = 'noopener';
			edit.textContent = L10N.edit || 'Edit';
			edit.setAttribute('aria-label', L10N.editNewTab || 'Edit (opens in a new tab)');
			main.appendChild(edit);
		}

		row.appendChild(main);
		row.appendChild(buildActions(spec.type));

		appendHidden(row, ORDER + '[]', key);
		appendHidden(row, FIELD + '[' + key + '][type]', spec.type);
		appendHidden(row, FIELD + '[' + key + '][id]', spec.id);

		var depth = appendHidden(row, FIELD + '[' + key + '][depth]', spec.depth);
		depth.setAttribute('data-tg-depth', '');

		return row;
	}

	function buildActions(type) {
		var actions = document.createElement('span');
		actions.className = 'tg-row__actions';

		actions.appendChild(icon('data-tg-up', L10N.up || 'Move up', '↑'));
		actions.appendChild(icon('data-tg-down', L10N.down || 'Move down', '↓'));

		if (type === 'lesson' || type === 'quiz' || type === 'group') {
			actions.appendChild(icon('data-tg-outdent', L10N.outdent || 'Outdent', '←'));
			actions.appendChild(icon('data-tg-indent', L10N.indent || 'Indent', '→'));
		}

		if (type === 'lesson') {
			actions.appendChild(adder('topic', L10N.addTopic || 'Sub-lesson'));
			actions.appendChild(adder('quiz', L10N.addQuiz || 'Quiz'));
		}

		if (type === 'section') {
			actions.appendChild(adder('group', L10N.addGroup || 'Topic'));
		}

		if (type === 'section' || type === 'group') {
			actions.appendChild(adder('lesson', L10N.addLesson || 'Lesson'));
		}

		if (type === 'topic' || type === 'section' || type === 'group') {
			actions.appendChild(adder('quiz', L10N.addQuiz || 'Quiz'));
		}

		var remove = icon('data-tg-remove', L10N.remove || 'Remove', '×');
		remove.className += ' tg-row__act--danger';
		actions.appendChild(remove);

		return actions;
	}

	function icon(attribute, label, mark) {
		var element = document.createElement('button');

		element.type = 'button';
		element.className = 'tg-row__act';
		element.title = label;
		element.setAttribute(attribute, '');
		element.appendChild(hiddenLabel(label));
		element.appendChild(glyph(mark));

		return element;
	}

	function adder(type, label) {
		var element = document.createElement('button');

		element.type = 'button';
		element.className = 'tg-row__act tg-row__act--add';
		element.setAttribute('data-tg-add-child', type);
		element.appendChild(glyph('+'));
		element.appendChild(document.createTextNode(' ' + label));

		return element;
	}

	/** A mark that says nothing useful to a screen reader. */
	function glyph(mark) {
		var span = document.createElement('span');

		span.setAttribute('aria-hidden', 'true');
		span.textContent = mark;

		return span;
	}

	/** The name of a control whose face is an arrow. */
	function hiddenLabel(text) {
		var span = document.createElement('span');

		span.className = 'screen-reader-text';
		span.textContent = text;

		return span;
	}

	function appendHidden(row, name, value) {
		var input = document.createElement('input');

		input.type = 'hidden';
		input.name = name;
		input.value = value;

		row.appendChild(input);

		return input;
	}

	/* ------------------------------------------ drag from the library to the tree */

	/**
	 * An item dragged in from the Add content panel becomes a row the moment
	 * the pointer enters the tree, and from then on it is moved by exactly the
	 * code that moves a row already there: up and down by the pointer, left
	 * and right to change level, and only into places its type may go. Dropping
	 * it keeps it; letting go anywhere else removes it again.
	 */
	var ghost = null;
	var ghostDropped = false;
	var ghostMessage = '';

	function endGhost() {
		if (ghost && !ghostDropped && ghost.parentNode) {
			ghost.parentNode.removeChild(ghost);
		}

		ghost = null;
		ghostDropped = false;
		dragging = null;
		draggingBlock = [];
		snapshot = null;

		tree.classList.remove('is-receiving');
		refresh();

		// After the refresh, which rewrites the hint under the panel.
		if (sideHint && ghostMessage) {
			sideHint.textContent = ghostMessage;
		}

		ghostMessage = '';
	}

	/** The row the ghost ended up inside, checked against what may hold it. */
	function keepGhost() {
		var type = typeOf(ghost);
		var id = ghost.getAttribute('data-id');
		var parent = parentOf(ghost);
		var problem = '';

		if (!mayHold(parent ? typeOf(parent) : 'root', type)) {
			problem = type === 'topic'
				? (L10N.dropNeedsLesson || 'A sub-lesson goes inside a lesson. Drop it on or under a lesson.')
				: (L10N.dropNotHere || 'It cannot go there.');
		} else if (type === 'quiz') {
			var lesson = ancestorOf(parent, ['lesson']);

			if (lesson && alreadyInLesson(lesson, 'quiz', id)) {
				problem = (L10N.alreadyIn || 'Already in that lesson, skipped: %s').replace('%s', titleOf(ghost));
			} else if (!lesson && rows().some(function (other) {
				return other !== ghost && isCourseQuiz(other) && other.getAttribute('data-id') === String(id);
			})) {
				problem = (L10N.alreadyInCourse || 'Already in the course, skipped: %s').replace('%s', titleOf(ghost));
			}
		}

		if (problem) {
			ghost.parentNode.removeChild(ghost);

			ghostMessage = problem;
			ghostDropped = true;

			return;
		}

		ghostDropped = true;
		ghost.classList.remove('is-dragging', 'is-ghost');
		makeDraggable(ghost);

		if (sideHint) {
			sideHint.textContent = '';
		}

		select(ghost);
	}

	if (side) {
		side.addEventListener('dragstart', function (event) {
			var item = event.target.closest ? event.target.closest('[data-tg-item]') : null;

			if (!item) {
				return;
			}

			var box = item.querySelector('[data-tg-side-check]');

			if (box && box.disabled) {
				event.preventDefault();
				return;
			}

			var list = item.closest('[data-tg-side-list]');
			var type = list ? list.getAttribute('data-tg-side-list') : sideType;
			var id = item.getAttribute('data-id');
			var name = item.querySelector('.tg-side__name');

			ghost = buildRow({
				type: type,
				id: id,
				title: name ? name.textContent : '',
				depth: 0,
				href: 'post.php?post=' + encodeURIComponent(id) + '&action=edit'
			});
			ghost.classList.add('is-dragging', 'is-ghost');
			ghostDropped = false;

			dragging = ghost;
			draggingBlock = [ghost];
			dragStartX = 0;
			snapshot = null;

			tree.classList.add('is-receiving');

			if (event.dataTransfer) {
				event.dataTransfer.effectAllowed = 'copyMove';
				event.dataTransfer.setData('text/plain', String(id));
			}
		});

		side.addEventListener('dragend', function () {
			if (ghost) {
				endGhost();
			}
		});
	}

	tree.addEventListener('dragenter', function (event) {
		if (ghost && !ghost.parentNode) {
			// The pointer is where "no level change" is measured from.
			dragStartX = event.clientX;
			tree.appendChild(ghost);
		}
	});

	rows().forEach(makeDraggable);
	refresh();
}());
