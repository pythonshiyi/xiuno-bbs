/* ============================================================================
   Resonance (棱镜) · core runtime
   ----------------------------------------------------------------------------
   A tiny, dependency-free island runtime. Islands register themselves and are
   mounted once on DOMContentLoaded. `Resonance.remount(root)` re-hydrates a subtree,
   which is what makes progressive-enhancement navigation (pjax) possible later.
   ========================================================================== */
window.Resonance = (function () {
	'use strict';

	var CONFIG = window.RESONANCE_CONFIG || window.RESONANCE || {};
	var islands = [];
	var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

	// localStorage is unavailable in some private modes -> safe wrapper
	var store = {
		get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
		set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} },
		remove: function (k) { try { localStorage.removeItem(k); } catch (e) {} }
	};

	function $(sel, root) { return (root || document).querySelector(sel); }
	function $$(sel, root) { return (root || document).querySelectorAll(sel); }
	function each(list, fn) { Array.prototype.forEach.call(list, fn); }
	function on(el, ev, fn, opt) { if (el && el.addEventListener) el.addEventListener(ev, fn, opt || false); }
	function el(tag, cls, html) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (html != null) e.innerHTML = html;
		return e;
	}
	function reduceMotion() { return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); }
	function systemTheme() { return (media && media.matches) ? 'dark' : 'light'; }

	function island(name, def) { islands.push({ name: name, def: def }); }

	function mountOne(i, root) {
		try {
			if (i.def && i.def.mount) i.def.mount(root);
		} catch (e) {
			if (window.console && console.warn) console.warn('[Resonance:' + i.name + ']', e);
		}
	}

	function mountAll(root) {
		root = root || document;
		islands.forEach(function (i) { mountOne(i, root); });
		document.documentElement.setAttribute('data-rsn', 'ready');
	}

	function remount(root) { mountAll(root || document); }

	function ready(fn) {
		if (document.readyState === 'loading') on(document, 'DOMContentLoaded', fn);
		else fn();
	}

	return {
		config: CONFIG,
		store: store,
		media: media,
		$: $, $$: $$, each: each, on: on, el: el,
		reduceMotion: reduceMotion,
		systemTheme: systemTheme,
		island: island,
		mountAll: mountAll,
		remount: remount,
		ready: ready
	};
})();

// Live preview bridge: the admin customizer (same origin) can push CSS variable
// overrides into a front-end iframe via postMessage.
(function () {
	if (!window.addEventListener) return;
	window.addEventListener('message', function (e) {
		if (e.origin !== location.origin) return;
		var d = e.data;
		if (!d || d.type !== 'rsn-preview') return;
		var root = document.documentElement;
		if (d.reset) {
			(d.keys || []).forEach(function (k) { root.style.removeProperty(k); });
			return;
		}
		if (d.theme === 'light' || d.theme === 'dark') root.setAttribute('data-theme', d.theme);
		if (d.vars) {
			for (var k in d.vars) {
				if (/^--[a-z0-9-]+$/i.test(k)) root.style.setProperty(k, String(d.vars[k]));
			}
		}
	});
})();

// NOTE: the initial mount is intentionally NOT triggered here. The bundle is
// loaded with `defer`, so `readyState` is already "interactive" when this runs,
// and calling mountAll() now would run before the islands further down the file
// have registered. The build appends a bootstrap at the very end instead.
