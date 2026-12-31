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
