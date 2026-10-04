/* Resonance · island: instant navigation (pjax + View Transitions + prefetch)
   --------------------------------------------------------------------------
   Intercepts same-origin route links, fetches the target, swaps <main id="body">,
   syncs chrome (title / nav active), manages history + scroll, and re-hydrates
   islands via Resonance.remount(). Any anomaly falls back to a full page load. */
(function (A) {
	'use strict';

	// Only the core content routes are ever handled client-side. Everything else
	// (post / my / user / plugins / admin / media …) always uses a full load, so
	// editor- and form-heavy pages keep their inline scripts intact.
	var ALLOW = /^\?(?:index(?:-\d+)?|forum-\d+(?:-\d+)?|thread-\d+(?:-\d+)?)\.htm(?:&.*)?$/i;

	var cache = {};        // url -> { html, ts }
	var TTL = 5 * 60 * 1000;
	var inFlight = null;
	var prefetchTimer = null;
	var working = false;

	function eligible(u, href) {
		if (u.origin !== location.origin) return false;
		if (u.pathname.indexOf('/admin/') !== -1) return false;
		var home = (href === '.' || href === './' || (u.pathname === '/' && (u.search === '' || u.search === '?')));
		if (home) return true;
		return ALLOW.test(u.search);
	}

	function linkFromEvent(e) {
		if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return null;
		var a = e.target.closest ? e.target.closest('a[href]') : null;
		if (!a) return null;
		if (a.target || a.hasAttribute('download') || a.hasAttribute('data-no-pjax')) return null;
		var href = a.getAttribute('href');
		if (!href || href.charAt(0) === '#' || /^(?:mailto:|tel:|javascript:)/i.test(href)) return null;
		var u;
		try { u = new URL(href, location.href); } catch (err) { return null; }
		if (!eligible(u, href)) return null;
		// ignore links that point to the very same page (allow hash jumps)
		if (u.pathname === location.pathname && u.search === location.search && !u.hash) return null;
		return { a: a, url: u.href, sameDocHash: (u.pathname === location.pathname && u.search === location.search && u.hash) };
	}

	function loadingBar(on) {
		var bar = A.$('#rsn-nav-loading');
		if (on) {
			if (!bar) {
				bar = A.el('div', 'rsn-nav-loading');
				bar.id = 'rsn-nav-loading';
				bar.innerHTML = '<span></span>';
				document.body.appendChild(bar);
			}
			bar.classList.add('is-loading');
		} else if (bar) {
			bar.classList.remove('is-loading');
		}
	}

	function applySwap(newBody, doc, url, scroll) {
		var run = function () {
			var cur = document.getElementById('body');
			if (!cur) { location.href = url; return; }
			cur.replaceWith(document.importNode(newBody, true));
			document.title = doc.title || document.title;
			syncChrome(doc, url);
			loadingBar(false);
			document.documentElement.classList.remove('rsn-navigating');
			window.scrollTo(0, scroll != null ? scroll : 0);
			// a11y: move focus to main and announce the new page
			var main = document.getElementById('body');
			if (main) {
				main.setAttribute('tabindex', '-1');
				try { main.focus({ preventScroll: true }); } catch (e) { try { main.focus(); } catch (e2) {} }
				main.removeAttribute('tabindex');
			}
			var live = document.getElementById('rsn-live');
			if (live) live.textContent = '已加载：' + (document.title || '');
			if (A.remount) A.remount(document);
			try { window.dispatchEvent(new CustomEvent('rsn:navigated', { detail: { url: url } })); } catch (e) {}
		};
		if (document.startViewTransition && !A.reduceMotion()) {
			try { document.startViewTransition(run); } catch (e) { run(); }
		} else {
			run();
		}
	}

	function primaryActiveId(doc, url) {
		var u;
		try { u = new URL(url, location.href); } catch (e) { return null; }
		var m = u.search.match(/^\?forum-(\d+)/i);
		if (m) return 'fid-' + m[1];
		if (/^\?index/i.test(u.search) || (u.pathname === '/' && (u.search === '' || u.search === '?'))) return 'fid-0';
		// thread pages: fid isn't in the URL, read it from the new breadcrumb
		var link = doc.querySelector('.breadcrumb a[href*="forum-"]');
		if (link) {
			var mm = (link.getAttribute('href') || '').match(/forum-(\d+)/i);
			if (mm) return 'fid-' + mm[1];
		}
		return null;
	}

	function syncChrome(doc, url) {
		// primary nav active state (derived from URL, not from server HTML)
		A.each(document.querySelectorAll('.navbar-nav .nav-item'), function (n) { n.classList.remove('active'); });
		var id = primaryActiveId(doc, url);
		if (id) {
			var el = document.querySelector('.navbar-nav .nav-item[data-active="' + id + '"]');
			if (el) el.classList.add('active');
		}

		// secondary nav (replace node so active/fade re-init on remount)
		var newSec = doc.querySelector('.secondary-navbar');
		var oldSec = document.querySelector('.secondary-navbar');
		if (newSec && oldSec) oldSec.replaceWith(document.importNode(newSec, true));
		else if (newSec && !oldSec) {
			var hdr = document.querySelector('header.navbar, .navbar');
			if (hdr && hdr.parentNode) hdr.parentNode.insertBefore(document.importNode(newSec, true), hdr.nextSibling);
		} else if (!newSec && oldSec) oldSec.remove();

		// mobile bottom nav active state
		var newM = doc.querySelectorAll('.mobile-bottom-nav .nav-item');
		A.each(document.querySelectorAll('.mobile-bottom-nav .nav-item'), function (old) {
			var href = old.getAttribute('href'), on = false;
			A.each(newM, function (nn) { if (nn.getAttribute('href') === href && nn.classList.contains('active')) on = true; });
			old.classList.toggle('active', on);
		});
	}

	function fetchHtml(url, opts) {
		var c = cache[url];
		if (c && (Date.now() - c.ts) < TTL) return Promise.resolve(c.html);
		return fetch(url, {
			credentials: 'same-origin',
			headers: { 'X-Resonance-Nav': '1' },
			signal: opts && opts.signal
		}).then(function (r) {
			if (!r.ok) throw new Error('status ' + r.status);
			return r.text();
		}).then(function (html) {
			cache[url] = { html: html, ts: Date.now() };
			return html;
		});
	}

	function go(url, opts) {
		opts = opts || {};
		working = true;
		loadingBar(true);
		document.documentElement.classList.add('rsn-navigating');
		if (inFlight && inFlight.abort) inFlight.abort();
		var ac = ('AbortController' in window) ? new AbortController() : null;
		inFlight = ac;

		fetchHtml(url, ac ? { signal: ac.signal } : null).then(function (html) {
			var doc = new DOMParser().parseFromString(html, 'text/html');
			var nb = doc.getElementById('body');
			if (!nb) throw new Error('no body');
			inFlight = null;
			working = false;
			applySwap(nb, doc, url, opts.scroll);
		}).catch(function (err) {
			if (err && err.name === 'AbortError') return;
			inFlight = null;
			working = false;
			loadingBar(false);
			document.documentElement.classList.remove('rsn-navigating');
			location.href = url; // hard fallback
		});
	}

	function prefetch(url) {
		var c = cache[url];
		if (c && (Date.now() - c.ts) < TTL) return;
		// don't prefetch while offline-ish or if too many cached
		if (Object.keys(cache).length > 24) cache = {};
		fetchHtml(url).catch(function () {});
	}

	A.island('instant-nav', {
		mount: function () {
			if (!A.config.instantNav) return;
			if (A._navWired) return;
			A._navWired = true;

			// visually-hidden live region for screen-reader announcements
			if (!A.$('#rsn-live')) {
				var live = A.el('div', 'rsn-sr-only');
				live.id = 'rsn-live';
				live.setAttribute('aria-live', 'polite');
				live.setAttribute('aria-atomic', 'true');
				document.body.appendChild(live);
			}

			A.on(document, 'click', function (e) {
				var hit = linkFromEvent(e);
				if (!hit) return;
				if (hit.sameDocHash) return; // allow native hash scroll
				e.preventDefault();
				// remember current scroll on the entry we're leaving
				try { history.replaceState({ pjax: true, url: location.href, scroll: window.scrollY || 0 }, '', location.href); } catch (err) {}
				history.pushState({ pjax: true, url: hit.url, scroll: 0 }, '', hit.url);
				go(hit.url, { scroll: 0 });
			});

			A.on(window, 'popstate', function (e) {
				var st = e.state || {};
				var url = st.url || location.href;
				go(url, { scroll: (typeof st.scroll === 'number') ? st.scroll : 0 });
			});

			// hover / touch prefetch
			A.on(document, 'mouseover', function (e) {
				var a = e.target.closest ? e.target.closest('a[href]') : null;
				if (!a || a.target || a.hasAttribute('data-no-pjax')) return;
				var href = a.getAttribute('href');
				if (!href || href.charAt(0) === '#' || /^(?:mailto:|tel:|javascript:)/i.test(href)) return;
				var u; try { u = new URL(href, location.href); } catch (err) { return; }
				if (!eligible(u, href)) return;
				if (prefetchTimer) clearTimeout(prefetchTimer);
				prefetchTimer = setTimeout(function () { prefetch(u.href); }, 80);
			}, { passive: true });

			// expose for the command palette / other islands
			A.nav = {
				go: go,
				prefetch: prefetch,
				isWorking: function () { return working; },
				can: function (url) {
					var u; try { u = new URL(url, location.href); } catch (e) { return false; }
					return eligible(u, url);
				}
			};
		}
	});
})(window.Resonance);
