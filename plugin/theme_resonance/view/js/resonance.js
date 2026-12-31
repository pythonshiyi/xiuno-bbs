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

/* ---- lib/highlight.js ---- */
/* Resonance · lib: minimal, dependency-free syntax highlighter
   --------------------------------------------------------------------------
   Tokenises source text into escaped HTML spans. Supports a small, curated set
   of languages. Designed to be unit-testable (CommonJS export) and tiny. */
(function (root) {
	'use strict';

	var KW = {
		js: 'var let const function return if else for while do switch case break continue new class extends super this typeof instanceof in of null undefined true false async await try catch finally throw import export from default yield static get set delete void',
		ts: 'var let const function return if else for while do switch case break continue new interface type enum implements public private protected readonly declare namespace extends super this typeof instanceof in of null undefined true false async await try catch finally throw import export from default yield static get set delete void',
		php: 'function return if else elseif for foreach while do switch case break continue class extends implements public private protected static new echo print namespace use as try catch finally throw global array true false null match fn isset unset empty list',
		python: 'def return if elif else for while break continue class import from as try except finally raise with lambda None True False and or not in is pass global nonlocal yield async await self',
		sql: 'select from where insert into update delete join left right inner outer on group by order having limit offset values create table alter drop add column and or not null as distinct set union all exists between like in is',
		bash: 'if then else elif fi for do done while case esac function return echo export local cd source alias unset set read',
		go: 'func package import return if else for range switch case break continue type struct interface map chan go defer select var const nil true false',
		java: 'public private protected class interface extends implements static final void int long double float boolean char String if else for while switch case break continue new return import package try catch finally throw throws this super null true false',
		json: 'true false null',
		css: ''
	};

	var CMT = {
		js: ['//', '/*'], ts: ['//', '/*'], php: ['//', '/*', '#'], css: ['/*'],
		go: ['//', '/*'], java: ['//', '/*'], c: ['//', '/*'], cpp: ['//', '/*'],
		python: ['#'], bash: ['#'], yaml: ['#'], sql: ['--', '/*'], html: ['<!--'], xml: ['<!--'], json: []
	};

	var NEVER = '((?!x)x)';

	function esc(s) {
		return s.replace(/[&<>]/g, function (c) { return c === '&' ? '&amp;' : (c === '<' ? '&lt;' : '&gt;'); });
	}

	function commentRe(lang) {
		var c = CMT[lang] || [];
		var parts = [];
		c.forEach(function (x) {
			if (x === '//') parts.push('\\/\\/[^\\n]*');
			else if (x === '/*') parts.push('\\/\\*[\\s\\S]*?\\*\\/');
			else if (x === '#') parts.push('#[^\\n]*');
			else if (x === '--') parts.push('--[^\\n]*');
			else if (x === '<!--') parts.push('<!--[\\s\\S]*?-->');
		});
		return parts.length ? '(' + parts.join('|') + ')' : NEVER;
	}

	// Lookbehind-free keyword pattern (broad engine support).
	function makeKeywordRe(lang) {
		var list = (KW[lang] || '').trim();
		if (!list) return NEVER;
		var words = list.split(/\s+/).map(function (w) { return w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); });
		return '(' + '\\b(?:' + words.join('|') + ')\\b' + ')';
	}

	function build(lang) {
		var quote = (lang === 'js' || lang === 'ts') ? '`(?:\\\\.|[^`\\\\])*`' : NEVER;
		var varRe = (lang === 'php' || lang === 'bash') ? '(\\$\\w+|\\$\\{[^}]+\\})'
			: (lang === 'python' ? '(@\\w+)' : NEVER);
		// groups: 1 comment · 2 string · 3 number · 4 variable · 5 keyword · 6 function
		return new RegExp([
			commentRe(lang),
			"('(?:\\\\.|[^'\\\\])*'|\"(?:\\\\.|[^\"\\\\])*\"|" + quote + ')',
			'(\\b\\d+(?:\\.\\d+)?\\b)',
			varRe,
			makeKeywordRe(lang),
			'(\\b[A-Za-z_]\\w*(?=\\s*\\())'
		].join('|'), (lang === 'sql') ? 'gi' : 'g');
	}

	function highlight(code, lang) {
		lang = (lang || '').toLowerCase();
		if (lang === 'javascript' || lang === 'node') lang = 'js';
		if (lang === 'typescript') lang = 'ts';
		if (lang === 'py') lang = 'python';
		if (lang === 'sh' || lang === 'shell' || lang === 'zsh') lang = 'bash';
		if (lang === 'yml') lang = 'yaml';
		if (lang === 'htm') lang = 'html';
		if (!KW[lang]) return null;

		if (code.length > 60000) return null; // guard against jank
		var re = build(lang);
		var out = '', last = 0, m, guard = 0;
		while ((m = re.exec(code)) !== null) {
			if (guard++ > 20000) break;
			if (m.index > last) out += esc(code.slice(last, m.index));
			var cls = m[1] ? 'tok-comment' : m[2] ? 'tok-string' : m[3] ? 'tok-number'
				: m[4] ? 'tok-var' : m[5] ? 'tok-keyword' : 'tok-func';
			out += '<span class="' + cls + '">' + esc(m[0]) + '</span>';
			last = m.index + m[0].length;
			if (m[0] === '') re.lastIndex++;
		}
		if (last < code.length) out += esc(code.slice(last));
		return out;
	}

	if (typeof module !== 'undefined' && module.exports) module.exports = { highlight: highlight };
	if (root && root.Resonance) root.Resonance.highlight = highlight;
})(typeof window !== 'undefined' ? window : null);

/* ---- islands/command.js ---- */
/* Resonance · island: command palette (Ctrl / Cmd + K) */
(function (A) {
	'use strict';

	var overlay, input, listEl, items = [], filtered = [], active = 0;
	var remoteItems = [], remoteQ = '', searchTimer = null;

	function collect() {
		items = [];
		var seen = {};

		function add(label, url, icon, group, action) {
			var key = group + '|' + label;
			if (seen[key]) return;
			seen[key] = 1;
			items.push({ label: label, url: url, icon: icon || 'icon-angle-right', group: group, action: action });
		}

		// navigation: 左栏（版块 / 工具 / 我的）+ 移动端版块胶囊 + 二级导航
		A.each(A.$$('.rsn-rail .rsn-rail-link[href], .rsn-mtabs a[href], .secondary-navbar a[href]'), function (a) {
			var label = (a.textContent || '').trim().replace(/\s+/g, ' ');
			if (!label || label.length > 40) return;
			add(label, a.getAttribute('href'), 'icon-link', '导航', null);
		});

		// forums from the secondary nav are covered above; also index thread titles
		A.each(A.$$('.thread .subject a[href]'), function (a) {
			var label = (a.textContent || '').trim();
			if (!label) return;
			add(label, a.getAttribute('href'), 'icon-comment', '帖子', null);
		});

		// actions
		add('切换深色 / 浅色主题', null, 'icon-moon-o', '操作', function () { document.documentElement.classList.add('no-transition'); var d = document.documentElement.getAttribute('data-theme') === 'dark'; document.documentElement.setAttribute('data-theme', d ? 'light' : 'dark'); A.store.set('theme', d ? 'light' : 'dark'); setTimeout(function () { document.documentElement.classList.remove('no-transition'); }, 50); });
		add('外观设置', null, 'icon-sliders', '操作', function () { var f = A.$('#rsn-personalize'); if (f) f.click(); });
		add('回到顶部', null, 'icon-arrow-up', '操作', function () { window.scrollTo({ top: 0, behavior: A.reduceMotion() ? 'auto' : 'smooth' }); });
		if (A.$$('.card-threadlist').length) {
			add('切换为列表视图', null, 'icon-list-ul', '操作', function () { A.viewSet && A.viewSet('list'); });
			add('切换为卡片视图', null, 'icon-th-large', '操作', function () { A.viewSet && A.viewSet('cards'); });
			add('切换为紧凑视图', null, 'icon-list', '操作', function () { A.viewSet && A.viewSet('compact'); });
		}
		if (A.config.isAdmin) add('后台管理', 'admin/', 'icon-home', '操作', null);
	}

	function score(q, label) {
		if (!q) return 1;
		q = q.toLowerCase(); label = label.toLowerCase();
		var i = 0, s = 0, streak = 0;
		for (var j = 0; j < label.length && i < q.length; j++) {
			if (label[j] === q[i]) { i++; streak++; s += streak; }
			else streak = 0;
		}
		return i === q.length ? s : 0;
	}

	function remoteToItems(list) {
		return (list || []).map(function (r) {
			return {
				label: r.label || r.subject || '',
				url: r.url || (r.tid ? '?thread-' + r.tid + '.htm' : 'javascript:void(0);'),
				icon: r.icon || 'icon-comment',
				group: r.group || '搜索',
				action: null
			};
		});
	}

	function searchRemote(q) {
		if (searchTimer) clearTimeout(searchTimer);
		if (!q || q.length < 2) { remoteItems = []; remoteQ = ''; return; }
		searchTimer = setTimeout(function () {
			fetch('?rsnsearch.htm&q=' + encodeURIComponent(q), {
				credentials: 'same-origin',
				headers: { 'X-Requested-With': 'XMLHttpRequest' }
			}).then(function (r) { return r.json(); }).then(function (res) {
				if (input.value !== q) return;
				var msg = (res && String(res.code) === '0' && res.message) ? res.message : null;
				remoteItems = msg ? remoteToItems(msg.items) : [];
				remoteItems.push({
					label: '查看「' + q + '」的全部搜索结果',
					url: (msg && msg.search_url) ? msg.search_url : ('?search.htm&q=' + encodeURIComponent(q)),
					icon: 'icon-search',
					group: '搜索',
					action: null
				});
				remoteQ = q;
				render(q, true);
			}).catch(function () {});
		}, 160);
	}

	function render(q, skipRemote) {
		var local = items.map(function (it) { return { it: it, s: score(q, it.label) }; })
			.filter(function (x) { return x.s > 0; })
			.sort(function (a, b) { return b.s - a.s; })
			.map(function (x) { return x.it; });
		var remote = (q && q.length >= 2 && remoteQ === q) ? remoteItems : [];
		filtered = local.concat(remote).slice(0, 40);
		active = 0;
		if (input) input.setAttribute('aria-activedescendant', filtered.length ? 'rsn-cmd-opt-0' : '');
		listEl.innerHTML = '';
		if (!filtered.length) { listEl.innerHTML = '<div class="rsn-cmd-empty"><i class="icon-search" aria-hidden="true"></i>没有匹配结果</div>'; if (!skipRemote) searchRemote(q); return; }
		filtered.forEach(function (it, i) {
			var row = A.el('a', 'rsn-cmd-item' + (i === 0 ? ' is-active' : ''));
			row.setAttribute('role', 'option');
			row.id = 'rsn-cmd-opt-' + i;
			row.setAttribute('aria-selected', i === 0 ? 'true' : 'false');
			row.href = it.url || 'javascript:void(0);';
			row.innerHTML = '<i class="' + it.icon + '" aria-hidden="true"></i>'
				+ '<span class="rsn-cmd-label">' + escapeHtml(it.label) + '</span>'
				+ '<span class="rsn-cmd-group">' + it.group + '</span>';
			if (it.action) A.on(row, 'click', function (e) { e.preventDefault(); close(); it.action(); });
			else A.on(row, 'click', function () { close(); });
			listEl.appendChild(row);
		});
		if (!skipRemote) searchRemote(q);
	}

	function escapeHtml(s) { return String(s).replace(/[&<>"]/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]; }); }

	function move(d) {
		var rows = listEl.querySelectorAll('.rsn-cmd-item');
		if (!rows.length) return;
		active = (active + d + rows.length) % rows.length;
		A.each(rows, function (r, i) { r.classList.toggle('is-active', i === active); r.setAttribute('aria-selected', i === active ? 'true' : 'false'); });
		if (input) input.setAttribute('aria-activedescendant', 'rsn-cmd-opt-' + active);
		var cur = rows[active];
		if (cur && cur.scrollIntoView) cur.scrollIntoView({ block: 'nearest' });
	}
	function run() {
		var it = filtered[active];
		if (!it) return;
		close();
		if (it.action) it.action();
		else if (it.url) {
			if (A.nav && A.nav.can && A.nav.can(it.url)) A.nav.go(it.url);
			else location.href = it.url;
		}
	}

	function build() {
		overlay = A.el('div', 'rsn-cmd');
		overlay.id = 'rsn-cmd';
		overlay.hidden = true;
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		overlay.setAttribute('aria-label', '命令面板');
		overlay.innerHTML =
			'<div class="rsn-cmd-box">' +
				'<div class="rsn-cmd-search">' +
					'<i class="icon-search" aria-hidden="true"></i>' +
					'<input type="text" class="rsn-cmd-input" placeholder="搜索页面、版块、帖子或操作…" aria-label="搜索" autocomplete="off" role="combobox" aria-expanded="true" aria-controls="rsn-cmd-list" aria-autocomplete="list">' +
					'<kbd class="rsn-cmd-kbd">ESC</kbd>' +
				'</div>' +
				'<div class="rsn-cmd-list" role="listbox"></div>' +
				'<div class="rsn-cmd-foot"><span><kbd>↑</kbd><kbd>↓</kbd> 选择</span><span><kbd>↵</kbd> 打开</span><kbd>Ctrl</kbd><kbd>K</kbd></div>' +
			'</div>';
		document.body.appendChild(overlay);
		input = overlay.querySelector('.rsn-cmd-input');
		listEl = overlay.querySelector('.rsn-cmd-list');
		listEl.id = 'rsn-cmd-list';

		A.on(input, 'input', function () { render(input.value); });
		A.on(input, 'keydown', function (e) {
			if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
			else if (e.key === 'Enter') { e.preventDefault(); run(); }
			else if (e.key === 'Escape') { e.preventDefault(); close(); }
		});
		A.on(overlay, 'keydown', function (e) {
			if (e.key !== 'Tab') return;
			e.preventDefault();
			var f = Array.prototype.filter.call(overlay.querySelectorAll('input, a[href], button'), function (el) {
				return !el.hidden && !el.disabled && el.offsetParent !== null;
			});
			if (!f.length) return;
			var i = f.indexOf(document.activeElement);
			f[(i + (e.shiftKey ? -1 : 1) + f.length) % f.length].focus();
		});
		A.on(overlay, 'click', function (e) { if (e.target === overlay) close(); });

		A.on(document, 'keydown', function (e) {
			var meta = e.metaKey || e.ctrlKey;
			if (meta && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); open(); return; }
			// "/" opens the palette unless the user is typing
			if (!meta && !e.altKey && e.key === '/') {
				var t = e.target;
				var tag = (t && t.tagName ? t.tagName : '').toLowerCase();
				if (tag === 'input' || tag === 'textarea' || tag === 'select' || (t && t.isContentEditable)) return;
				e.preventDefault();
				open();
			}
		});
	}

	function open() {
		if (!overlay) build();
		if (!overlay.hidden) return;
		collect();
		remoteItems = []; remoteQ = '';
		overlay.hidden = false;
		document.documentElement.classList.add('rsn-cmd-open');
		input.value = '';
		render('');
		input.focus();
	}
	function close() {
		if (!overlay) return;
		overlay.hidden = true;
		document.documentElement.classList.remove('rsn-cmd-open');
	}

	A.island('command', {
		mount: function () {
			if (!A.config.command) return;
			if (!overlay) build();
			if (!A._cmdOpenWired) {
				A._cmdOpenWired = true;
				A.on(document, 'click', function (e) {
					var t = e.target.closest ? e.target.closest('[data-rsn-cmd-open]') : null;
					if (t) { e.preventDefault(); open(); }
				});
			}
		}
	});
})(window.Resonance);

/* ---- islands/content.js ---- */
/* Resonance · island: rich content (lazy images, code blocks, video facade, galleries) */
(function (A) {
	'use strict';

	// ---------- images: lazy + alt + LCP hint ----------
	function initImages(root) {
		var images = A.$$('.message img, .postlist img, .thread img, .card img', root);
		if (!images.length) return;
		var title = (document.title || '').split('-')[0].trim();
		var h1 = A.$('h1');
		if (h1 && h1.innerText.trim()) title = h1.innerText.trim();

		A.each(images, function (img, i) {
			if (img.getAttribute('data-rsn-img')) return;
			img.setAttribute('data-rsn-img', '1');
			var inContent = img.closest && img.closest('.message');
			var firstBody = inContent && !img.previousElementSibling;
			if (!img.getAttribute('loading')) img.setAttribute('loading', firstBody ? 'eager' : 'lazy');
			if (!img.getAttribute('decoding')) img.setAttribute('decoding', 'async');
			if (firstBody && !img.getAttribute('fetchpriority')) img.setAttribute('fetchpriority', 'high');
			if (!img.getAttribute('alt')) img.setAttribute('alt', title + ' - 图片 ' + (i + 1));

			// blur-up placeholder until the image decodes
			if (img.complete && img.naturalWidth) {
				img.classList.add('rsn-img-loaded');
			} else {
				img.classList.add('rsn-img-loading');
				var done = function () { img.classList.remove('rsn-img-loading'); img.classList.add('rsn-img-loaded'); };
				img.addEventListener('load', done);
				img.addEventListener('error', function () { img.classList.remove('rsn-img-loading'); });
			}
		});
	}

	// ---------- code blocks: syntax highlight + language label + collapse ----------
	function initCode(root) {
		A.each(A.$$('.message pre', root), function (pre) {
			if (pre.getAttribute('data-rsn-code')) return;
			pre.setAttribute('data-rsn-code', '1');

			var code = pre.querySelector('code');
			var cls = ((code && code.getAttribute('class')) || '') + ' ' + (pre.getAttribute('class') || '');
			var m = cls.match(/(?:language|lang|brush:)-?([a-z0-9+#]+)/i);
			var lang = m ? m[1].toLowerCase() : '';
			var text = code ? code.textContent : pre.textContent;
			var lines = text.replace(/\n$/, '').split('\n');

			// syntax highlight (wrap in <code> when absent so controls live outside)
			if (lang && A.config.highlight && A.highlight) {
				var html = A.highlight(text, lang);
				if (html) {
					if (!code) {
						code = A.el('code');
						pre.textContent = '';
						pre.appendChild(code);
					}
					code.innerHTML = html;
					code.classList.add('rsn-highlight');
				}
			}

			if (lang) {
				var label = A.el('span', 'rsn-code-lang', lang);
				pre.appendChild(label);
			}
			if (lines.length > 24) {
				pre.classList.add('is-collapsible', 'is-collapsed');
				var more = A.el('button', 'rsn-code-more', '<i class="icon-angle-down" aria-hidden="true"></i> 展开全部 ' + lines.length + ' 行');
				more.type = 'button';
				A.on(more, 'click', function () {
					var collapsed = pre.classList.toggle('is-collapsed');
					more.innerHTML = collapsed
						? '<i class="icon-angle-down" aria-hidden="true"></i> 展开全部 ' + lines.length + ' 行'
						: '<i class="icon-angle-up" aria-hidden="true"></i> 收起';
				});
				pre.appendChild(more);
			}
		});
	}

	// ---------- code copy ----------
	function initCopy(root) {
		if (!A.config.codeCopy || !navigator.clipboard) return;
		A.each(A.$$('.message pre', root), function (pre) {
			if (pre.getAttribute('data-rsn-copy')) return;
			pre.setAttribute('data-rsn-copy', '1');
			var btn = A.el('button', 'rsn-copy', '<i class="icon-clone" aria-hidden="true"></i><span>复制</span>');
			btn.type = 'button';
			btn.setAttribute('aria-label', '复制代码');
			A.on(btn, 'click', function () {
				var code = pre.querySelector('code');
				var text = (code ? code.innerText : pre.innerText) || '';
				navigator.clipboard.writeText(text).then(function () {
					btn.classList.add('is-done');
					var label = btn.querySelector('span');
					if (label) label.textContent = '已复制';
					setTimeout(function () { btn.classList.remove('is-done'); label && (label.textContent = '复制'); }, 1600);
				}).catch(function () {});
			});
			pre.appendChild(btn);
		});
	}

	// ---------- native video: controls + lazy ----------
	function initNativeVideo(root) {
		A.each(A.$$('.message video', root), function (v) {
			if (v.getAttribute('data-rsn-vid')) return;
			v.setAttribute('data-rsn-vid', '1');
			v.setAttribute('controls', 'controls');
			v.setAttribute('playsinline', '');
			if (!v.getAttribute('preload')) v.setAttribute('preload', 'metadata');
			A.on(v, 'play', function () {
				A.each(document.querySelectorAll('.message video, .rsn-player audio'), function (m) {
					if (m !== v && !m.paused) m.pause();
				});
			});
		});
	}

	// ---------- video facade: privacy-friendly click-to-load ----------
	function initVideo(root) {
		if (!A.config.videoFacade) return;
		var providers = /(youtube\.com|youtu\.be|player\.bilibili\.com|bilibili\.com\/player|v\.qq\.com|player\.vimeo\.com)/i;
		A.each(A.$$('.message iframe', root), function (frame) {
			if (frame.getAttribute('data-rsn-video')) return;
			var src = frame.getAttribute('src') || '';
			if (!providers.test(src)) return;
			frame.setAttribute('data-rsn-video', '1');
			var facade = A.el('div', 'rsn-video');
			facade.innerHTML = '<button type="button" class="rsn-video-play" aria-label="播放视频"><i class="icon-play" aria-hidden="true"></i></button>'
				+ '<span class="rsn-video-hint">点击加载外部视频</span>';
			A.on(facade, 'click', function () {
				frame.removeAttribute('loading');
				frame.setAttribute('allowfullscreen', 'true');
				facade.parentNode.replaceChild(frame, facade);
			});
			frame.parentNode.replaceChild(facade, frame);
			frame.setAttribute('loading', 'lazy');
		});
	}

	// ---------- image gallery: wrap consecutive images in a grid ----------
	function initGallery(root) {
		A.each(A.$$('.message', root), function (msg) {
			if (msg.getAttribute('data-rsn-gallery') || msg.querySelector('.rsn-media-grid')) return;
			// collect direct children that are images (skip tiny/emoji)
			var imgs = [];
			A.each(msg.children, function (child) {
				if (child.tagName === 'IMG' && !child.classList.contains('emoticon')) imgs.push(child);
			});
			if (imgs.length < 2) return;
			msg.setAttribute('data-rsn-gallery', '1');
			var grid = A.el('div', 'rsn-media-grid');
			grid.setAttribute('data-count', imgs.length);
			msg.insertBefore(grid, imgs[0]);
			A.each(imgs, function (img) { grid.appendChild(img); });
		});
	}

	// ---------- external links: safe target + icon ----------
	function initLinks(root) {
		A.each(A.$$('.message a[href]', root), function (a) {
			if (a.getAttribute('data-rsn-link')) return;
			a.setAttribute('data-rsn-link', '1');
			var href = a.getAttribute('href');
			if (!/^https?:\/\//i.test(href)) return;
			var sameHost = false;
			try { sameHost = new URL(href, location.href).host === location.host; } catch (e) { sameHost = false; }
			if (sameHost) return;
			a.setAttribute('target', '_blank');
			a.setAttribute('rel', 'noopener noreferrer nofollow');
			a.classList.add('is-external');
		});
	}

	A.island('content', {
		mount: function (root) {
			initImages(root);
			initCode(root);
			initCopy(root);
			initNativeVideo(root);
			initVideo(root);
			initGallery(root);
			initLinks(root);
		}
	});
})(window.Resonance);

/* ---- islands/covers.js ---- */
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

/* ---- islands/instant-nav.js ---- */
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

	// --- per-page script sync -------------------------------------------------
	// pjax swaps only <main id="body">, but Xiuno emits page-specific scripts in
	// the footer region (theme page bundles, the thread editor, hooks such as
	// thread_js.htm) and some inline scripts inside the body itself. None of them
	// execute on a swap. We therefore:
	//   1) load any external <script src> the target page needs (deduped by path),
	//   2) replay inline scripts that come after the resonance bundle marker
	//      (footer region), so page/editor hooks run again on every navigation,
	//   3) replay inline scripts embedded in the freshly swapped body.
	// External common bundles (jquery / bbs.js / …) are already present, so the
	// path-based dedupe keeps them from running twice.
	function isJsType(s) {
		var t = (s.getAttribute('type') || '').toLowerCase();
		return t === '' || t === 'text/javascript' || t === 'application/javascript' || t === 'module';
	}

	function loadedExternalScripts() {
		var map = {};
		A.each(document.querySelectorAll('script[src]'), function (s) {
			try { map[new URL(s.getAttribute('src'), location.href).pathname] = 1; } catch (e) {}
		});
		return map;
	}

	function loadExternalScript(s, loaded) {
		var src = s.getAttribute('src') || '';
		var key;
		try { key = new URL(src, location.href).pathname; } catch (e) { return; }
		if (loaded[key]) return;
		loaded[key] = 1;
		var el = document.createElement('script');
		var t = s.getAttribute('type');
		if (t) el.type = t;
		el.src = src;
		document.head.appendChild(el);
	}

	function replayInline(s, ref, cleanup) {
		var text = s.textContent || s.text || '';
		if (!text || !text.replace(/\s/g, '')) return;
		var el = document.createElement('script');
		el.textContent = text;
		var t = s.getAttribute('type');
		if (t) el.type = t;
		if (ref && ref.parentNode) {
			ref.parentNode.replaceChild(el, ref);
		} else {
			(document.body || document.head).appendChild(el);
			// footer-region scripts are replayed on every navigation; drop the node
			// again so the DOM does not accumulate copies over a long session.
			if (cleanup && el.parentNode) el.parentNode.removeChild(el);
		}
	}

	// Keep document head in step with the fetched page (title is set separately).
	function syncMeta(doc) {
		function copy(sel) {
			var src = doc.querySelector(sel);
			var dst = document.head.querySelector(sel);
			if (!src) { if (dst) dst.parentNode.removeChild(dst); return; }
			if (!dst) {
				dst = document.createElement(src.tagName.toLowerCase());
				document.head.appendChild(dst);
			}
			var attrs = ['name', 'property', 'content', 'rel', 'href', 'http-equiv', 'charset'];
			A.each(attrs, function (a) {
				var v = src.getAttribute(a);
				if (v === null || v === undefined) dst.removeAttribute(a);
				else dst.setAttribute(a, v);
			});
		}
		copy('link[rel="canonical"]');
		copy('meta[name="description"]');
		A.each(['og:title', 'og:description', 'og:url', 'og:type'], function (p) {
			copy('meta[property="' + p + '"]');
		});
		A.each(['twitter:card', 'twitter:title', 'twitter:description'], function (n) {
			copy('meta[name="' + n + '"]');
		});
	}

	function syncPageStyles(doc) {
		var loaded = {};
		A.each(document.querySelectorAll('link[rel~="stylesheet"][href]'), function (l) {
			try { loaded[new URL(l.getAttribute('href'), location.href).pathname] = 1; } catch (e) {}
		});
		A.each(doc.querySelectorAll('link[rel~="stylesheet"][href]'), function (l) {
			var href = l.getAttribute('href') || '';
			var key;
			try { key = new URL(href, location.href).pathname; } catch (e) { return; }
			if (loaded[key]) return;
			loaded[key] = 1;
			var el = document.createElement('link');
			el.rel = 'stylesheet';
			el.href = href;
			var media = l.getAttribute('media');
			if (media) el.media = media;
			document.head.appendChild(el);
		});
	}

	function syncPageAssets(doc, bodyRoot) {
		var loaded = loadedExternalScripts();

		// 1) external scripts (page bundles, editor, plugin hooks …)
		A.each(doc.querySelectorAll('script[src]'), function (s) { loadExternalScript(s, loaded); });

		// 1b) page-specific stylesheets
		syncPageStyles(doc);

		// 2) inline scripts emitted after the resonance bundle (footer region)
		var marker = null;
		A.each(doc.querySelectorAll('script[src]'), function (s) {
			var p;
			try { p = new URL(s.getAttribute('src'), location.href).pathname; } catch (e) { return; }
			if (p.indexOf('/plugin/theme_resonance/view/js/resonance') !== -1) marker = s;
		});
		if (marker) {
			var after = false;
			A.each(doc.querySelectorAll('script'), function (s) {
				if (s === marker) { after = true; return; }
				if (!after || s.getAttribute('src') || !isJsType(s)) return;
				replayInline(s, null, true);
			});
		}

		// 3) inline scripts embedded in the swapped body
		if (bodyRoot) {
			A.each(bodyRoot.querySelectorAll('script'), function (s) {
				if (s.getAttribute('src') || !isJsType(s)) return;
				replayInline(s, s);
			});
		}
	}

	function applySwap(newBody, doc, url, scroll) {
		var run = function () {
			var cur = document.getElementById('body');
			if (!cur) { location.href = url; return; }
			cur.replaceWith(document.importNode(newBody, true));
			syncPageAssets(doc, document.getElementById('body'));
			document.title = doc.title || document.title;
			syncMeta(doc);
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

		// mobile forum tabs (outside #body, so swap the node to refresh active state)
		var newTabs = doc.querySelector('.rsn-mtabs');
		var oldTabs = document.querySelector('.rsn-mtabs');
		if (newTabs && oldTabs) oldTabs.replaceWith(document.importNode(newTabs, true));

		// left rail active state (outside #body — sync by href with the freshly fetched doc)
		var newRail = doc.querySelectorAll('.rsn-rail .rsn-rail-link');
		A.each(document.querySelectorAll('.rsn-rail .rsn-rail-link'), function (old) {
			var href = old.getAttribute('href'), on = false;
			A.each(newRail, function (nr) {
				if (nr.getAttribute('href') === href && nr.classList.contains('active')) on = true;
			});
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
				invalidate: function (url) {
					var abs;
					try { abs = new URL(url, location.href).href; } catch (e) { return; }
					delete cache[abs];
				},
				isWorking: function () { return working; },
				can: function (url) {
					var u; try { u = new URL(url, location.href); } catch (e) { return false; }
					return eligible(u, url);
				}
			};
		}
	});
})(window.Resonance);

/* ---- islands/nav.js ---- */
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

/* ---- islands/personalize.js ---- */
/* Resonance · island: personalization panel (palette, density, font scale, width) */
(function (A) {
	'use strict';

	var KEY = 'aurora_prefs';
	var html = document.documentElement;
	var DEFAULTS = { palette: 'default', density: 'comfortable', font: 'm', width: 'normal' };
	var panelEl = null, fabEl = null, docWired = false;

	var PALETTES = [
		{ v: 'default', label: '靛青' },
		{ v: 'cinnabar', label: '朱砂' },
		{ v: 'forest', label: '松墨' },
		{ v: 'sunset', label: '赭石' },
		{ v: 'ocean', label: '黛蓝' },
		{ v: 'rose', label: '胭脂' }
	];
	var DENSITY = [{ v: 'comfortable', label: '舒适' }, { v: 'compact', label: '紧凑' }];
	var FONT = [{ v: 's', label: '小' }, { v: 'm', label: '中' }, { v: 'l', label: '大' }, { v: 'xl', label: '特大' }];
	var WIDTH = [{ v: 'normal', label: '标准' }, { v: 'wide', label: '宽屏' }, { v: 'full', label: '全宽' }];

	function read() {
		var raw = A.store.get(KEY), obj = {};
		try { obj = JSON.parse(raw) || {}; } catch (e) { obj = {}; }
		return {
			palette: obj.palette || DEFAULTS.palette,
			density: obj.density || DEFAULTS.density,
			font: obj.font || DEFAULTS.font,
			width: obj.width || DEFAULTS.width
		};
	}
	function write(prefs) { A.store.set(KEY, JSON.stringify(prefs)); }

	function apply(prefs) {
		html.setAttribute('data-palette', prefs.palette);
		html.setAttribute('data-density', prefs.density);
		html.setAttribute('data-font', prefs.font);
		html.setAttribute('data-width', prefs.width);
	}

	function seg(field, options, current, onChange) {
		var wrap = A.el('div', 'rsn-seg');
		A.each(options, function (o) {
			var b = A.el('button', 'rsn-seg-btn' + (o.v === current ? ' is-active' : ''), o.label);
			b.type = 'button';
			b.setAttribute('data-val', o.v);
			b.setAttribute('aria-pressed', o.v === current ? 'true' : 'false');
			A.on(b, 'click', function () {
				A.each(wrap.querySelectorAll('.rsn-seg-btn'), function (x) {
					x.classList.toggle('is-active', x === b);
					x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
				});
				onChange(o.v);
			});
			wrap.appendChild(b);
		});
		return wrap;
	}

	function field(label, control) {
		var f = A.el('div', 'rsn-field');
		f.appendChild(A.el('span', 'rsn-field-label', label));
		f.appendChild(control);
		return f;
	}

	function build() {
		var prefs = read();
		var fab = A.el('button', 'rsn-fab', '<i class="icon-sliders" aria-hidden="true"></i>');
		fabEl = fab;
		fab.type = 'button';
		fab.id = 'rsn-personalize';
		fab.title = '外观设置';
		fab.setAttribute('aria-label', '外观设置');
		fab.setAttribute('aria-expanded', 'false');

		var panel = A.el('aside', 'rsn-panel');
		panelEl = panel;
		panel.id = 'rsn-panel';
		panel.hidden = true;
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', '外观设置');
		panel.innerHTML =
			'<div class="rsn-panel-head">' +
				'<strong><i class="icon-sliders" aria-hidden="true"></i> 外观</strong>' +
				'<button type="button" class="rsn-panel-close" aria-label="关闭"><i class="icon-times" aria-hidden="true"></i></button>' +
			'</div>';

		var body = A.el('div', 'rsn-panel-body');
		var themeWrap = A.el('div', 'rsn-seg');
		var curTheme = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
		['light', 'dark'].forEach(function (t) {
			var b = A.el('button', 'rsn-seg-btn' + (t === curTheme ? ' is-active' : ''), t === 'dark' ? '深色' : '浅色');
			b.type = 'button';
			b.setAttribute('data-theme-set', t);
			b.setAttribute('aria-pressed', t === curTheme ? 'true' : 'false');
			A.on(b, 'click', function () {
				document.documentElement.classList.add('no-transition');
				document.documentElement.setAttribute('data-theme', t);
				document.documentElement.classList.remove('theme-light', 'theme-dark');
				document.documentElement.classList.add('theme-' + t);
				A.store.set('theme', t);
				document.cookie = 'theme=' + t + '; path=/; max-age=31536000; SameSite=Lax';
				A.each(themeWrap.querySelectorAll('.rsn-seg-btn'), function (x) {
					x.classList.toggle('is-active', x === b);
					x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
				});
				A.each(A.$$('#theme-icon, #theme-fab-icon'), function (i) { i.className = t === 'dark' ? 'icon-sun-o' : 'icon-moon-o'; });
				setTimeout(function () { document.documentElement.classList.remove('no-transition'); }, 50);
			});
			themeWrap.appendChild(b);
		});
		body.appendChild(field('主题', themeWrap));
		body.appendChild(field('配色', seg('palette', PALETTES, prefs.palette, function (v) { prefs.palette = v; apply(prefs); write(prefs); })));
		body.appendChild(field('密度', seg('density', DENSITY, prefs.density, function (v) { prefs.density = v; apply(prefs); write(prefs); })));
		body.appendChild(field('字号', seg('font', FONT, prefs.font, function (v) { prefs.font = v; apply(prefs); write(prefs); })));
		body.appendChild(field('版心', seg('width', WIDTH, prefs.width, function (v) { prefs.width = v; apply(prefs); write(prefs); })));
		var reset = A.el('button', 'rsn-panel-reset', '恢复默认');
		reset.type = 'button';
		A.on(reset, 'click', function () {
			prefs = { palette: 'default', density: 'comfortable', font: 'm', width: 'normal' };
			write(prefs); apply(prefs);
			// refresh active states
			document.body.classList.remove('rsn-panel-open');
			panel.parentNode.removeChild(panel); fab.parentNode.removeChild(fab);
			build();
		});
		body.appendChild(reset);
		panel.appendChild(body);

		document.body.appendChild(fab);
		document.body.appendChild(panel);

		// 外观设置入口：固定在左栏 / 抽屉头部，替代浮动 FAB（避免与右栏/底栏/回到顶部堆叠）
		var oldRailBtn = A.$('.rsn-rail-appearance');
		if (oldRailBtn && oldRailBtn.parentNode) oldRailBtn.parentNode.removeChild(oldRailBtn);
		var railHead = A.$('.rsn-rail-head');
		if (railHead) {
			var railBtn = A.el('button', 'rsn-rail-appearance rsn-rail-head-btn');
			railBtn.type = 'button';
			railBtn.setAttribute('aria-controls', 'rsn-panel');
			railBtn.setAttribute('aria-expanded', 'false');
			railBtn.setAttribute('aria-label', '主题与外观');
			railBtn.title = '主题与外观';
			railBtn.innerHTML = '<i class="icon-sliders" aria-hidden="true"></i>';
			var railClose = A.$('.rsn-rail-close', railHead);
			railHead.insertBefore(railBtn, railClose || null);

			A.on(railBtn, 'click', function (e) {
				// 阻止冒泡，否则文档级「点击外部关闭」会立刻把面板关掉
				e.preventDefault();
				e.stopPropagation();
				var rail = A.$('.rsn-rail');
				if (rail) rail.classList.remove('is-open');
				document.body.classList.remove('rsn-rail-open');
				var bd = A.$('.rsn-rail-backdrop');
				if (bd) { bd.classList.remove('is-show'); bd.hidden = true; }
				var tg = A.$('#rsn-rail-toggle');
				if (tg) tg.setAttribute('aria-expanded', 'false');
				toggle(true);
			});
		}

		function toggle(open) {
			panel.hidden = !open;
			fab.setAttribute('aria-expanded', open ? 'true' : 'false');
			fab.classList.toggle('is-open', open);
			document.body.classList.toggle('rsn-panel-open', open);
			var rb = A.$('.rsn-rail-appearance');
			if (rb) rb.setAttribute('aria-expanded', open ? 'true' : 'false');
		}
		A.on(fab, 'click', function () { toggle(panel.hidden); });
		A.on(panel.querySelector('.rsn-panel-close'), 'click', function () { toggle(false); });
		// 文档级监听只绑定一次，避免“恢复默认”重建面板时叠加泄漏
		if (!docWired) {
			docWired = true;
			var closePanel = function () {
				if (!panelEl || panelEl.hidden) return;
				panelEl.hidden = true;
				fabEl.setAttribute('aria-expanded', 'false');
				fabEl.classList.remove('is-open');
				document.body.classList.remove('rsn-panel-open');
				var rb2 = A.$('.rsn-rail-appearance');
				if (rb2) rb2.setAttribute('aria-expanded', 'false');
			};
			A.on(document, 'keydown', function (e) { if (e.key === 'Escape') closePanel(); });
			A.on(document, 'click', function (e) {
				if (!panelEl || panelEl.hidden) return;
				if (!panelEl.contains(e.target) && !fabEl.contains(e.target)) closePanel();
			});
		}

		return panel;
	}

	A.island('personalize', {
		mount: function (root) {
			if (!A.config.personalize) return;
			var prefs = read();
			apply(prefs);
			// 外观面板已包含主题切换，移动端隐藏独立的主题浮动按钮，避免入口重复
			var tf = A.$('.theme-fab');
			if (tf) tf.style.display = 'none';
			if (!A.$('#rsn-personalize')) build();
		}
	});
})(window.Resonance);

/* ---- islands/pwa.js ---- */
/* Resonance · island: PWA service worker registration */
(function (A) {
	'use strict';

	A.island('pwa', {
		mount: function () {
			if (!A.config.pwa) return;
			if (!('serviceWorker' in navigator)) return;
			if (location.protocol !== 'https:') return;
			if (A._pwaWired) return;
			A._pwaWired = true;
			var reg = function () {
				try { navigator.serviceWorker.register('/sw.js').catch(function () {}); } catch (e) {}
			};
			if (document.readyState === 'complete') reg();
			else A.on(window, 'load', reg);
		}
	});
})(window.Resonance);

/* ---- islands/theme.js ---- */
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

/* ---- islands/user-menu.js ---- */
/* Resonance · island: avatar dropdown menu */
(function (A) {
	'use strict';

	A.island('user-menu', {
		mount: function (root) {
			var item = A.$('.nav-item.username', root);
			if (!item || item.getAttribute('data-rsn-menu')) return;
			var link = item.querySelector('.nav-link');
			if (!link) return;
			item.setAttribute('data-rsn-menu', '1');

			var menu = A.el('div', 'rsn-usermenu');
			menu.hidden = true;
			var html = '<a href="?my.htm"><i class="icon-user"></i> 个人中心</a>'
				+ '<a href="?my-thread.htm"><i class="icon-comment"></i> 我的帖子</a>';
			if (A.config.isAdmin) html += '<a href="admin/"><i class="icon-home"></i> 后台管理</a>';
			html += '<a href="?user-logout.htm" class="is-danger"><i class="icon-sign-out"></i> 退出登录</a>';
			menu.innerHTML = html;
			item.appendChild(menu);

			function toggle(on) {
				menu.hidden = !on;
				link.setAttribute('aria-expanded', on ? 'true' : 'false');
				link.classList.toggle('is-open', on);
			}
			A.on(link, 'click', function (e) { e.preventDefault(); toggle(menu.hidden); });
			A.on(document, 'click', function (e) { if (!menu.hidden && !item.contains(e.target)) toggle(false); });
			A.on(document, 'keydown', function (e) { if (e.key === 'Escape' && !menu.hidden) toggle(false); });
		}
	});
})(window.Resonance);

/* ---- bootstrap ---- */
(function () {
	var A = window.Resonance;
	if (!A) return;
	function go() { A.mountAll(document); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
})();
