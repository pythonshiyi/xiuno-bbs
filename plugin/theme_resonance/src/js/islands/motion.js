/* Resonance v6 · island: scroll reveal micro-interactions */
(function (A) {
	'use strict';

	A.island('motion', {
		mount: function (root) {
			if (!A.config.v6 || !A.config.motion || A.reduceMotion()) return;

			var els = Array.prototype.filter.call(A.$$('.card-threadlist .thread', root), function (el) {
				return !el.getAttribute('data-rsn-reveal');
			});
			if (!els.length) return;

			if (!('IntersectionObserver' in window)) {
				A.each(els, function (el) { el.setAttribute('data-rsn-reveal', '1'); });
				return;
			}

			if (A._motionIO) A._motionIO.disconnect();
			var io = A._motionIO = new IntersectionObserver(function (entries) {
				A.each(entries, function (en) {
					if (!en.isIntersecting) return;
					en.target.classList.add('is-revealed');
					io.unobserve(en.target);
				});
			}, { rootMargin: '0px 0px -6% 0px', threshold: 0.01 });

			A.each(els, function (el, i) {
				el.setAttribute('data-rsn-reveal', '1');
				el.classList.add('will-reveal');
				el.style.transitionDelay = ((i % 12) * 28) + 'ms';
				io.observe(el);
			});
		}
	});
})(window.Resonance);
