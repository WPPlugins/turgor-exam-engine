/**
 * Draws the [turgee_quiz_results] chart from data PHP already computed and
 * handed over via wp_localize_script (window.turgeeQuizResults) - this file
 * never fetches or aggregates anything itself, the same "PHP decides,
 * JS draws" split quiz-player.js follows for the same reason: the
 * decision half is what a test suite can actually verify.
 */
(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		var canvas = document.querySelector('[data-tg-quiz-results]');
		var data = window.turgeeQuizResults;

		if (!canvas || !data || typeof window.Chart === 'undefined') {
			return;
		}

		if (!data.counts || data.counts.length === 0) {
			var empty = document.createElement('p');
			empty.className = 'tg-quiz-results__empty';
			empty.textContent = data.strings.empty;
			canvas.replaceWith(empty);
			return;
		}

		new window.Chart(canvas, {
			type: 'bar',
			data: {
				labels: data.labels,
				datasets: [
					{
						label: data.strings.title,
						data: data.counts,
						backgroundColor: '#2271b1'
					}
				]
			},
			options: {
				responsive: true,
				plugins: { legend: { display: false } },
				scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
			}
		});
	});
})();
