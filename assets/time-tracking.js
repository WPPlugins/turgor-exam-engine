/**
 * Lesson/topic time tracking - a heartbeat, not a stopwatch.
 *
 * Ticks once a second, but only ADDS to the running total for a tick where
 * the tab was actually visible and focused - a tab left open in the
 * background accrues nothing. Flushes to the server on its own interval,
 * and again (via sendBeacon, which survives the page unloading) whenever
 * the tab is hidden or the page is about to close, so switching tabs or
 * closing the browser does not lose whatever has accumulated since the
 * last flush.
 */
(function () {
	if (typeof turgeeTimeTracking === 'undefined') {
		return;
	}

	var accumulated = 0;
	var lastTick = Date.now();
	var intervalMs = (turgeeTimeTracking.intervalSecs || 20) * 1000;

	function tick() {
		var now = Date.now();

		if (document.visibilityState === 'visible' && document.hasFocus()) {
			accumulated += Math.round((now - lastTick) / 1000);
		}

		lastTick = now;
	}

	function flush(useBeacon) {
		tick();

		if (accumulated <= 0) {
			return;
		}

		var seconds = accumulated;
		accumulated = 0;

		var body = new URLSearchParams();
		body.set('action', turgeeTimeTracking.action);
		body.set('nonce', turgeeTimeTracking.nonce);
		body.set('step_id', turgeeTimeTracking.stepId);
		body.set('seconds', String(seconds));

		if (useBeacon && navigator.sendBeacon) {
			navigator.sendBeacon(turgeeTimeTracking.ajaxUrl, body);
			return;
		}

		fetch(turgeeTimeTracking.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		}).catch(function () {
			// A dropped ping costs a few seconds of undercounted time, never
			// a broken page - nothing here surfaces to the reader either way.
		});
	}

	setInterval(tick, 1000);
	setInterval(function () {
		flush(false);
	}, intervalMs);

	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') {
			flush(true);
		}
	});

	window.addEventListener('pagehide', function () {
		flush(true);
	});
})();
