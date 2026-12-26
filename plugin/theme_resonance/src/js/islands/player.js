/* Resonance · island: themed audio player (play/pause, exclusive playback) */
(function (A) {
	'use strict';

	function esc(s) {
		return String(s).replace(/[&<>"]/g, function (c) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c];
		});
	}

	function others(cur) {
		A.each(document.querySelectorAll('.rsn-player audio, .message audio'), function (a) {
			if (a !== cur && !a.paused) a.pause();
		});
	}

	A.island('player', {
		mount: function (root) {
			A.each(A.$$('.message audio', root), function (el) {
				if (el.getAttribute('data-rsn-player')) return;
				el.setAttribute('data-rsn-player', '1');
				if (!el.getAttribute('preload')) el.setAttribute('preload', 'metadata');

				var title = el.getAttribute('data-title') || el.getAttribute('title') || '';
				if (!title) {
					var s = el.getAttribute('src') || '';
					if (s) title = s.split('/').pop().replace(/\.[a-z0-9]+$/i, '');
				}

				var wrap = A.el('div', 'rsn-player');
				wrap.innerHTML =
					'<button type="button" class="rsn-player-toggle" aria-label="播放">'
					+ '<i class="icon-play" aria-hidden="true"></i>'
					+ '<span class="rsn-player-bars" aria-hidden="true"><i></i><i></i><i></i><i></i></span>'
					+ '</button>'
					+ '<span class="rsn-player-body"><span class="rsn-player-title">' + esc(title || '音频') + '</span></span>';
				el.parentNode.insertBefore(wrap, el);
				wrap.querySelector('.rsn-player-body').appendChild(el);

				var toggle = wrap.querySelector('.rsn-player-toggle');
				var icon = toggle.querySelector('.icon-play, .icon-pause');

				A.on(toggle, 'click', function () {
					if (el.paused) { others(el); var p = el.play(); if (p && p.catch) p.catch(function () {}); }
					else el.pause();
				});
				A.on(el, 'play', function () { others(el); wrap.classList.add('is-playing'); if (icon) icon.className = 'icon-pause'; });
				A.on(el, 'pause', function () { wrap.classList.remove('is-playing'); if (icon) icon.className = 'icon-play'; });
				A.on(el, 'ended', function () { wrap.classList.remove('is-playing'); if (icon) icon.className = 'icon-play'; });
			});
		}
	});
})(window.Resonance);
