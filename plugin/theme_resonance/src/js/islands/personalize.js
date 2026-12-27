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
