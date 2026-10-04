/* Resonance v6 · island: procedural media covers for card view */
(function (A) {
	'use strict';

	function esc(s) {
		return String(s).replace(/[&<>"]/g, function (c) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c];
		});
	}

	function addCover(li) {
		if (li.getAttribute('data-rsn-cover')) return;
		var tid = parseInt(li.getAttribute('data-tid') || '0', 10) || 0;
		var subj = li.querySelector('.subject');
		var m = subj ? (subj.textContent || '').match(/[\u4e00-\u9fa5A-Za-z0-9]/) : null;
		var mark = m ? m[0] : '♪';
		var hue = (tid * 47) % 360;

		var cover = A.el('div', 'thread-cover');
		cover.setAttribute('aria-hidden', 'true');
		cover.style.setProperty('--cover-hue', hue);
		cover.innerHTML = '<span class="thread-cover-wave" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></span>'
			+ '<i class="icon-music thread-cover-glyph" aria-hidden="true"></i>'
			+ '<span class="thread-cover-play"><i class="icon-play" aria-hidden="true"></i></span>';
		li.setAttribute('data-rsn-cover', '1');
		li.insertBefore(cover, li.firstChild);
	}

	A.island('covers', {
		mount: function (root) {
			if (!A.config.v6 || !A.config.covers) return;
			A.each(A.$$('.thread[data-tid]', root), function (li) {
				addCover(li);
				// profile / user pages: turn a plain threadlist into a cover grid
				var list = li.parentNode;
				if (list && list.classList && list.classList.contains('threadlist')
					&& !(list.closest && list.closest('.card-threadlist'))) {
					list.classList.add('rsn-user-cards');
				}
			});
		}
	});
})(window.Resonance);
