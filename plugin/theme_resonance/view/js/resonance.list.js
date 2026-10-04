/* ---- islands/motion.js ---- */
/* Resonance v6 · island: scroll reveal micro-interactions */
(function (A) {
	'use strict';

	A.island('motion', {
		mount: function (root) {
			if (!A.config.v6 || !A.config.motion || A.reduceMotion()) return;

			var els = Array.prototype.filter.call(A.$$('.card-threadlist .thread', root), function (el) {
				return !el.getAttribute('data-rsn-reveal');
			});
			if (!els.length) return;

			if (!('IntersectionObserver' in window)) {
				A.each(els, function (el) { el.setAttribute('data-rsn-reveal', '1'); });
				return;
			}

			if (A._motionIO) A._motionIO.disconnect();
			var io = A._motionIO = new IntersectionObserver(function (entries) {
				A.each(entries, function (en) {
					if (!en.isIntersecting) return;
					en.target.classList.add('is-revealed');
					io.unobserve(en.target);
				});
			}, { rootMargin: '0px 0px -6% 0px', threshold: 0.01 });

			A.each(els, function (el, i) {
				el.setAttribute('data-rsn-reveal', '1');
				el.classList.add('will-reveal');
				el.style.transitionDelay = ((i % 12) * 28) + 'ms';
				io.observe(el);
			});
		}
	});
})(window.Resonance);

/* ---- islands/view-modes.js ---- */
/* Resonance · island: thread list view modes (list / cards / compact)
   视图以「后台设置 defaultView」为权威；前台可临时切换，但不写本地记忆，
   下次进入仍以后台默认为准（风格统一）。 */
(function (A) {
	'use strict';

	var VIEWS = ['list', 'cards', 'compact'];
	var current = null;

	function defaultView() {
		var d = A.config.defaultView;
		return VIEWS.indexOf(d) !== -1 ? d : 'list';
	}
	function activeView() { return current || defaultView(); }

	function apply(card, view) {
		if (!card) return;
		card.setAttribute('data-view', view);
		var ctrl = card.querySelector('.thread-view');
		if (!ctrl) return;
		A.each(ctrl.querySelectorAll('.thread-view-btn'), function (b) {
			var on = b.getAttribute('data-view') === view;
			b.classList.toggle('is-active', on);
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
	}

	function setView(view) {
		if (VIEWS.indexOf(view) === -1) return;
		current = view;
		A.each(A.$$('.card-threadlist'), function (card) {
			if (card.querySelector('.threadlist')) apply(card, view);
		});
	}

	function control(view) {
		var defs = [
			{ v: 'list', icon: 'icon-list-ul', label: '列表' },
			{ v: 'cards', icon: 'icon-th-large', label: '卡片' },
			{ v: 'compact', icon: 'icon-list', label: '紧凑' }
		];
		var wrap = A.el('div', 'thread-view');
		wrap.setAttribute('role', 'group');
		wrap.setAttribute('aria-label', '主题显示模式');
		A.each(defs, function (d) {
			var b = A.el('button', 'thread-view-btn' + (d.v === view ? ' is-active' : ''),
				'<i class="' + d.icon + '" aria-hidden="true"></i><span>' + d.label + '</span>');
			b.type = 'button';
			b.setAttribute('data-view', d.v);
			b.setAttribute('aria-pressed', d.v === view ? 'true' : 'false');
			b.title = d.label + '模式';
			A.on(b, 'click', function () {
				var card = wrap.closest('.card-threadlist');
				if (card) card.classList.add('is-switching');
				setTimeout(function () {
					current = d.v;
					A.each(A.$$('.card-threadlist'), function (c) { if (c.querySelector('.threadlist')) apply(c, d.v); });
					if (card) card.classList.remove('is-switching');
				}, A.reduceMotion() ? 0 : 130);
			});
			wrap.appendChild(b);
		});
		return wrap;
	}

	A.island('view-modes', {
		mount: function (root) {
			if (!A.config.viewModes) return;
			try { A.store.remove('aurora_thread_view'); } catch (e) {} // 清理旧的本地视图记忆
			var lists = A.$$('.card-threadlist', root);
			if (!lists.length) return;
			var view = activeView();
			A.each(lists, function (card) {
				if (!card.querySelector('.threadlist')) return;
				var header = card.querySelector('.card-header');
				if (header && !header.querySelector('.thread-view')) {
					var ctrl = control(view);
					var dropdown = header.querySelector('.card-header-dropdown');
					if (dropdown) header.insertBefore(ctrl, dropdown);
					else header.appendChild(ctrl);
				}
				apply(card, view);
			});
		}
	});

	// 供命令面板等调用：仅切换当前会话视图，不写本地记忆
	A.viewSet = setView;
})(window.Resonance);

/* ---- bootstrap ---- */
(function () {
	var A = window.Resonance;
	if (!A) return;
	function go() { A.mountAll(document); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
})();
