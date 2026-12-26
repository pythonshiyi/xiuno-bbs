/* Resonance · island: color scheme (light / dark / system) */
(function (A) {
	'use strict';

	var html = document.documentElement;

	function savedTheme() {
		var t = A.store.get('theme');
		return (t === 'light' || t === 'dark') ? t : null;
	}
	function currentTheme() { return html.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; }

	function setTheme(theme, persist) {
		html.classList.add('no-transition');
		html.setAttribute('data-theme', theme);
		html.classList.remove('theme-light', 'theme-dark');
		html.classList.add('theme-' + theme);
		if (persist !== false) {
			A.store.set('theme', theme);
			document.cookie = 'theme=' + theme + '; path=/; max-age=31536000; SameSite=Lax';
		}
		updateUI(theme);
		syncThemeColor(theme);
		setTimeout(function () { html.classList.remove('no-transition'); }, 50);
	}

	function syncThemeColor(theme) {
		var color = theme === 'dark' ? '#0b0d12' : '#f4f5f8';
		A.each(A.$$('meta[name="theme-color"]'), function (m) { m.setAttribute('content', color); });
	}

	function updateUI(theme) {
		var dark = theme === 'dark';
		A.each(A.$$('#theme-icon, #theme-fab-icon'), function (i) { i.className = dark ? 'icon-sun-o' : 'icon-moon-o'; });
		A.each(A.$$('#theme-toggle, #theme-fab'), function (b) { b.setAttribute('aria-pressed', dark ? 'true' : 'false'); });
		A.each(A.$$('[data-theme-set]'), function (b) {
			var on = b.getAttribute('data-theme-set') === theme;
			b.classList.toggle('is-active', on);
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
	}

	function toggle() { setTheme(currentTheme() === 'dark' ? 'light' : 'dark'); }

	A.island('theme', {
		mount: function (root) {
			updateUI(currentTheme());
			syncThemeColor(currentTheme());

			A.each(A.$$('#theme-toggle, #theme-fab', root), function (btn) {
				if (btn.getAttribute('data-rsn-bound')) return;
				btn.setAttribute('data-rsn-bound', '1');
				A.on(btn, 'click', toggle);
				A.on(btn, 'keydown', function (e) {
					if (e.key === ' ' || e.key === 'Spacebar') { e.preventDefault(); toggle(); }
				});
			});

			A.each(A.$$('[data-theme-set]', root), function (btn) {
				if (btn.getAttribute('data-rsn-bound')) return;
				btn.setAttribute('data-rsn-bound', '1');
				A.on(btn, 'click', function () { setTheme(btn.getAttribute('data-theme-set')); });
			});

			if (!A._themeWired) {
				A._themeWired = true;
				// follow the OS while the user has not made an explicit choice
				if (A.media) {
					var handler = function () { if (!savedTheme()) setTheme(A.systemTheme(), false); };
					if (A.media.addEventListener) A.media.addEventListener('change', handler);
					else if (A.media.addListener) A.media.addListener(handler);
				}
				// keep multiple tabs in sync
				A.on(window, 'storage', function (e) {
					if (e.key !== 'theme' || (e.newValue !== 'light' && e.newValue !== 'dark')) return;
					if (e.newValue === currentTheme()) return;
					setTheme(e.newValue, false);
				});
			}

			// optional runtime logo override
			if (A.config.logoUrl) {
				var img = A.$('.navbar-brand img', root);
				if (img) img.setAttribute('src', A.config.logoUrl);
			}
		}
	});
})(window.Resonance);
