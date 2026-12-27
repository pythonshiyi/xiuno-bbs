/* Resonance · island: focus reading mode + table of contents (thread pages) */
(function (A) {
	'use strict';

	function slug(i) { return 'rsn-h-' + i; }

	var tocIO = null;
	var escWired = false;

	function curTid() { return (location.search.match(/thread-(\d+)/) || [])[1] || ''; }
	function escapeHtml(s) { return String(s).replace(/[&<>"]/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]; }); }

	function placeToc(toc) {
		if (!toc) return;
		var slot = A.$('#rsn-toc-slot');
		var wide = window.matchMedia && window.matchMedia('(min-width: 992px)').matches;
		if (wide && slot) {
			if (toc.parentNode !== slot) slot.appendChild(toc);
		} else if (toc.parentNode !== document.body) {
			document.body.appendChild(toc);
		}
	}

	// 窄屏：目录作为抽屉；宽屏：目录常驻
	function tocOpen(on) {
		document.documentElement.classList.toggle('rsn-toc-open', on);
		A.each(A.$$('[data-toc-toggle]'), function (b) { b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
	}
	function closeToc() { if (document.documentElement.classList.contains('rsn-toc-open')) tocOpen(false); }

	function scrollToHeading(el) {
		var header = A.$('header.navbar, .navbar');
		var offset = (header ? header.offsetHeight : 0) + 72;
		var y = el.getBoundingClientRect().top + (window.scrollY || 0) - offset;
		window.scrollTo({ top: y, behavior: A.reduceMotion() ? 'auto' : 'smooth' });
	}

	function buildTOC(msg) {
		var heads = msg.querySelectorAll('h1, h2, h3, h4');
		var list = [];
		A.each(heads, function (h) {
			var t = (h.textContent || '').trim();
			if (!t || t.length > 80) return;
			if (!h.id) h.id = slug(list.length);
			list.push({ id: h.id, text: t, level: parseInt(h.tagName.substring(1), 10) || 2, el: h });
		});
		if (list.length < 3) return null;

		var toc = A.el('nav', 'rsn-toc');
		toc.setAttribute('aria-label', '文章目录');
		toc.innerHTML = '<div class="rsn-toc-head"><i class="icon-list-ul" aria-hidden="true"></i> 目录'
			+ '<button type="button" class="rsn-toc-close" aria-label="关闭目录"><i class="icon-times" aria-hidden="true"></i></button></div>';
		var ul = A.el('ul', 'rsn-toc-list');
		var links = {};
		A.each(list, function (item) {
			var li = A.el('li', 'rsn-toc-item lvl-' + item.level);
			var a = A.el('a', 'rsn-toc-link', escapeHtml(item.text));
			a.href = '#' + item.id;
			links[item.id] = a;
			A.on(a, 'click', function (e) {
				e.preventDefault();
				scrollToHeading(item.el);
				closeToc();
			});
			li.appendChild(a);
			ul.appendChild(li);
		});
		toc.appendChild(ul);
		A.on(toc.querySelector('.rsn-toc-close'), 'click', closeToc);

		if ('IntersectionObserver' in window) {
			if (tocIO) { tocIO.disconnect(); tocIO = null; }
			tocIO = new IntersectionObserver(function (entries) {
				A.each(entries, function (en) {
					if (!en.isIntersecting) return;
					A.each(toc.querySelectorAll('.rsn-toc-link'), function (x) { x.classList.remove('is-active'); });
					var link = links[en.target.id];
					if (link) link.classList.add('is-active');
				});
			}, { rootMargin: '-15% 0px -75% 0px', threshold: 0 });
			A.each(list, function (item) { tocIO.observe(item.el); });
		}
		toc.setAttribute('data-tid', curTid());
		placeToc(toc);
		return toc;
	}

	function setReading(on) {
		document.documentElement.classList.toggle('rsn-reading', on);
		A.each(A.$$('[data-reading-toggle] .rsn-read-label'), function (l) { l.textContent = on ? '退出阅读' : '专注阅读'; });
		A.each(A.$$('[data-reading-toggle] i'), function (i) { i.className = on ? 'icon-compress' : 'icon-book'; });
		var btn = A.$('[data-reading-toggle]');
		if (btn) btn.setAttribute('aria-pressed', on ? 'true' : 'false');
	}

	function ensureTools(card) {
		var tools = A.$('.rsn-read-tools');
		if (tools) return tools;
		tools = A.el('div', 'rsn-read-tools');
		var btn = A.el('button', 'rsn-read-btn',
			'<i class="icon-book" aria-hidden="true"></i><span class="rsn-read-label">专注阅读</span>');
		btn.type = 'button';
		btn.setAttribute('data-reading-toggle', '1');
		btn.setAttribute('aria-pressed', 'false');
		btn.title = '隐藏侧栏与其他干扰，专注正文';
		A.on(btn, 'click', function () { setReading(!document.documentElement.classList.contains('rsn-reading')); });
		tools.appendChild(btn);
		var host = A.$('#rsn-thread-tools');
		if (host) host.appendChild(tools);
		else card.insertBefore(tools, card.firstChild);
		return tools;
	}

	function ensureTocToggle(tools) {
		if (!tools || A.$('[data-toc-toggle]')) return;
		var t = A.el('button', 'rsn-read-btn rsn-toc-toggle',
			'<i class="icon-list-ul" aria-hidden="true"></i><span>目录</span>');
		t.type = 'button';
		t.setAttribute('data-toc-toggle', '1');
		t.setAttribute('aria-pressed', 'false');
		t.title = '展开 / 收起目录';
		A.on(t, 'click', function () { tocOpen(!document.documentElement.classList.contains('rsn-toc-open')); });
		tools.insertBefore(t, tools.firstChild);

		if (!A.$('.rsn-toc-backdrop')) {
			var bd = A.el('div', 'rsn-toc-backdrop');
			bd.setAttribute('aria-hidden', 'true');
			A.on(bd, 'click', closeToc);
			document.body.appendChild(bd);
		}
		if (!escWired) {
			escWired = true;
			A.on(document, 'keydown', function (e) { if (e.key === 'Escape') closeToc(); });
		}
	}

	A.island('reading', {
		mount: function (root) {
			if (!A.config.readingMode) return;
			var card = A.$('.card-thread');
			var staleToc = A.$('.rsn-toc');
			if (!card) {
				if (staleToc) staleToc.remove();
				if (tocIO) { tocIO.disconnect(); tocIO = null; }
				if (document.documentElement.classList.contains('rsn-reading')) setReading(false);
				closeToc();
				return;
			}
			var sameThread = staleToc && staleToc.getAttribute('data-tid') === curTid();
			if (staleToc && !sameThread) staleToc.remove();
			if (sameThread) placeToc(staleToc);
			if (!A._tocResizeWired) {
				A._tocResizeWired = true;
				A.on(window, 'resize', function () { placeToc(A.$('.rsn-toc')); });
			}

			var tools = ensureTools(card);
			var msg = card.querySelector('.message');
			if (msg && !A.$('.rsn-toc')) {
				if (buildTOC(msg)) ensureTocToggle(tools);
			} else if (A.$('.rsn-toc')) {
				ensureTocToggle(tools);
			}
		}
	});
})(window.Resonance);
