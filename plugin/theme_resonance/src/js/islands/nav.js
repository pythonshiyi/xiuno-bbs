/* Resonance · island: navigation chrome (header shadow, secondary nav, back-to-top, header height) */
(function (A) {
	'use strict';

	var headerObserver = null;

	function syncHeaderHeight() {
		var header = A.$('header.navbar, .navbar');
		if (!header) return;
		var h = Math.round(header.getBoundingClientRect().height);
		if (h > 0) document.documentElement.style.setProperty('--header-h', h + 'px');
	}

	function initHeader(root) {
		syncHeaderHeight();
		var header = A.$('header.navbar, .navbar', root);
		if (!header || header.getAttribute('data-rsn-header')) return;
		header.setAttribute('data-rsn-header', '1');
		var update = function () { header.classList.toggle('is-scrolled', (window.scrollY || 0) > 4); };
		A.on(window, 'scroll', update, { passive: true });
		update();
	}

	function initSecondary(root) {
		var bar = A.$('.secondary-navbar', root);
		if (!bar || bar.getAttribute('data-rsn-sec')) return;
		var nav = A.$('.nav', bar);
		if (!nav) return;
		bar.setAttribute('data-rsn-sec', '1');
		var update = function () {
			var max = nav.scrollWidth - nav.clientWidth;
			bar.classList.toggle('can-scroll-left', nav.scrollLeft > 1);
			bar.classList.toggle('can-scroll-right', nav.scrollLeft < max - 1);
		};
		A.on(nav, 'scroll', update, { passive: true });
		// 单一 window resize 监听，避免即时导航替换导航条后重复叠加
		if (!A._navResizeWired) {
			A._navResizeWired = true;
			A.on(window, 'resize', function () {
				var b = A.$('.secondary-navbar');
				if (!b) return;
				var n = A.$('.nav', b);
				if (!n) return;
				var max = n.scrollWidth - n.clientWidth;
				b.classList.toggle('can-scroll-left', n.scrollLeft > 1);
				b.classList.toggle('can-scroll-right', n.scrollLeft < max - 1);
			});
		}
		var active = A.$('.nav-item.active', nav);
		if (active && active.scrollIntoView) {
			try { active.scrollIntoView({ inline: 'center', block: 'nearest' }); } catch (e) { active.scrollIntoView(); }
		}
		update();
	}

	function initBackToTop() {
		var fab = A.$('#back-to-top');
		if (!fab || fab.getAttribute('data-rsn-bound')) return;
		fab.setAttribute('data-rsn-bound', '1');
		var update = function () { fab.classList.toggle('show', (window.scrollY || 0) > 300); };
		A.on(window, 'scroll', update, { passive: true });
		update();
		fab.addEventListener('click', function () {
			window.scrollTo({ top: 0, behavior: A.reduceMotion() ? 'auto' : 'smooth' });
		});
	}

	A.island('nav', {
		mount: function (root) {
			initHeader(root);
			initSecondary(root);
			initBackToTop();
			if (!A._escWired) {
				A._escWired = true;
				A.on(document, 'keydown', function (e) {
					if (e.key !== 'Escape') return;
					var p = document.getElementById('my-notice-panel');
					if (p && p.classList.contains('open') && window.MyNotice && typeof window.MyNotice.closePanel === 'function') {
						window.MyNotice.closePanel();
					}
				});
			}
			if (!A._hhWired) {
				A._hhWired = true;
				A.on(window, 'resize', syncHeaderHeight);
				if (window.MutationObserver && !headerObserver) {
					headerObserver = new MutationObserver(syncHeaderHeight);
					headerObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-font', 'data-theme'] });
				}
			}
		}
	});
})(window.Resonance);
