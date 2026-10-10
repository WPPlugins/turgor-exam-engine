/**
 * The import runner: one batch per request, until it finishes.
 *
 * WHY THE BROWSER DRIVES IT
 *
 * 27,035 questions do not fit in one PHP request, and the host least able to
 * afford a timeout is the one most likely to hit it. So the server does a
 * batch and says where it got to, and this asks again. A run that dies is a
 * run that stopped somewhere known, and pressing Resume carries on from there
 * rather than starting over - every importer is idempotent, so a repeated
 * batch costs time and changes nothing.
 *
 * NO POLLING AND NO TIMER. Each request is sent when the previous one answers,
 * which means a slow host simply migrates slowly instead of queueing up
 * requests behind a batch that has not finished.
 */
(function () {
	'use strict';

	var config = window.turgeeImport;
	var runner = document.querySelector('[data-tg-runner]');

	if (!config || !runner) {
		return;
	}

	var start = runner.querySelector('[data-tg-start]');
	var panel = runner.querySelector('[data-tg-progress]');
	var bar = runner.querySelector('[data-tg-bar]');
	var stage = runner.querySelector('[data-tg-stage]');
	var log = runner.querySelector('[data-tg-log]');
	var done = runner.querySelector('[data-tg-done]');

	/** Where to pick up from. Updated only by a reply the server sent. */
	var state = config.start;

	var strings = config.strings || {};

	function say(text, tone) {
		var item = document.createElement('li');

		if (tone) {
			item.className = 'is-' + tone;
		}

		// textContent, not innerHTML: these lines carry course titles and
		// database error messages, neither of which is ours to trust.
		item.textContent = text;
		log.appendChild(item);

		item.scrollIntoView({ block: 'nearest' });
	}

	function setProgress(percent) {
		bar.style.width = Math.max(0, Math.min(100, percent)) + '%';
	}

	function begin() {
		start.disabled = true;
		start.textContent = strings.starting || 'Starting…';
		panel.hidden = false;

		step();
	}

	function step() {
		var body = new URLSearchParams();

		body.append('action', config.action);
		body.append('nonce', config.nonce);
		body.append('stage', state.stage);
		body.append('offset', state.offset);

		fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		}).then(function (response) {
			return response.json();
		}).then(function (payload) {
			if (!payload || !payload.success) {
				fail((payload && payload.data && payload.data.message) || strings.failed);
				return;
			}

			advance(payload.data);
		}).catch(function () {
			// A dropped connection is not a failed import: the batch may well
			// have completed on the server. Resuming re-runs it, which is
			// safe, rather than assuming either outcome.
			fail(strings.network || 'The connection dropped.');
		});
	}

	function advance(result) {
		stage.textContent = result.label;
		setProgress(result.progress);

		if (result.message) {
			say(result.message);
		}

		(result.errors || []).forEach(function (error) {
			say(error, 'warn');
		});

		if (result.done) {
			finish();
			return;
		}

		if (!result.next) {
			// The server refused to go on - a stage threw. Everything after it
			// depends on it, so stopping is the honest thing.
			fail(strings.failed);
			return;
		}

		state = result.next;
		step();
	}

	function finish() {
		setProgress(100);
		stage.textContent = strings.done || 'Import finished.';
		start.hidden = true;
		done.hidden = false;
		done.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
	}

	function fail(message) {
		say(message, 'error');

		start.disabled = false;
		start.hidden = false;
		start.textContent = strings.resume || 'Resume import';
	}

	start.addEventListener('click', begin);
}());
