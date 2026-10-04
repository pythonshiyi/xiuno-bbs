/* Resonance · island: reading progress bar (thread pages) */
(function (A) {
	'use strict';

	A.island('progress', {
		mount: function (root) {
			if (!A.config.readingProgress) return;
			var existing = A.$('#rsn-progress');
			var isReading = A.$('.card-thread') || A.$('.card-postlist');
			if (!isReading) { if (existing) existing.style.display = 'none'; return; }
			if (existing) { existing.style.display = ''; update(); return; } // handler persists

			var bar = A.el('div', '', '<span></span>');
			bar.id = 'rsn-progress';
			bar.setAttribute('aria-hidden', 'true');
			document.body.appendChild(bar);
			var fill = bar.querySelector('span');
			var ticking = false;

			function update() {
				var doc = document.documentElement;
				var max = doc.scrollHeight - doc.clientHeight;
				var y = window.scrollY || doc.scrollTop || 0;
				var p = max > 0 ? y / max : 0;
				p = p < 0 ? 0 : (p > 1 ? 1 : p);
				fill.style.transform = 'scaleX(' + p + ')';
				bar.classList.toggle('is-active', p > 0.005 && p < 0.995);
			}
			A.on(window, 'scroll', function () {
				if (ticking) return;
				ticking = true;
				requestAnimationFrame(function () { update(); ticking = false; });
			}, { passive: true });
			A.on(window, 'resize', update);
			update();
		}
	});
})(window.Resonance);
