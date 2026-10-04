/* Resonance v7 · island: AI summary / tags / related (thread pages) */
(function (A) {
	'use strict';

	function tid() {
		var m = (location.search || '').match(/thread-(\d+)/);
		return m ? m[1] : '';
	}

	function api(body) {
		return fetch('?aisummary.htm', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
				'X-Requested-With': 'XMLHttpRequest'
			},
			body: body + '&_token=' + encodeURIComponent(window.csrf_token || '')
		}).then(function (r) { return r.json(); });
	}

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
		});
	}

	function chips(tags) {
		if (!tags || !tags.length) return '';
		var h = '<div class="rsn-ai-tags">';
		tags.forEach(function (t) { h += '<span class="rsn-ai-tag">' + t + '</span>'; });
		return h + '</div>';
	}

	function points(list) {
		if (!list || !list.length) return '';
		var h = '<ul class="rsn-ai-points">';
		list.forEach(function (p) { h += '<li>' + p + '</li>'; });
		return h + '</ul>';
	}

	function related(list) {
		if (!list || !list.length) return '';
		var h = '<div class="rsn-ai-related"><span class="rsn-ai-related-title"><i class="icon-comments-o" aria-hidden="true"></i> 相关讨论</span><ul>';
		list.forEach(function (r) {
			if (!/^\d+$/.test(String(r.tid))) return;
			h += '<li><a href="?thread-' + r.tid + '.htm">' + r.subject + '</a></li>';
		});
		return h + '</ul></div>';
	}

	function render(body, d) {
		body.innerHTML = '<p class="rsn-ai-sum">' + d.summary + '</p>'
			+ points(d.keypoints)
			+ chips(d.tags)
			+ related(d.related);
	}

	A.island('ai-summary', {
		mount: function (root) {
			if (!A.config.aiSummary) return;
			var id = tid();
			if (!id) return;
			var card = A.$('.card-thread');
			if (!card || A.$('.rsn-ai')) return;
			var seq = (A._aiSeq = (A._aiSeq || 0) + 1);
			function stale() { return seq !== A._aiSeq || !box.isConnected; }

			var box = A.el('section', 'rsn-ai');
			box.setAttribute('aria-label', 'AI 摘要');
			box.innerHTML =
				'<div class="rsn-ai-head">'
				+ '<span class="rsn-ai-title"><i class="icon-magic" aria-hidden="true"></i> AI 摘要</span>'
				+ '<span class="rsn-ai-tools">'
				+ '<button type="button" class="rsn-ai-btn" data-ai-generate>生成摘要</button>'
				+ '<button type="button" class="rsn-ai-collapse" data-ai-collapse aria-label="收起 / 展开摘要" aria-pressed="false"><i class="icon-angle-up" aria-hidden="true"></i></button>'
				+ '</span>'
				+ '</div>'
				+ '<div class="rsn-ai-body"><span class="rsn-ai-hint">滚动到此处后加载摘要…</span></div>';

			var anchor = card.querySelector('.rsn-read-tools');
			if (anchor && anchor.nextSibling) card.insertBefore(box, anchor.nextSibling);
			else card.insertBefore(box, card.firstChild);

			var body = box.querySelector('.rsn-ai-body');
			var btn = box.querySelector('[data-ai-generate]');
			var colBtn = box.querySelector('[data-ai-collapse]');

			// 折叠状态持久化
			var collapsed = false;
			try { collapsed = A.store.get('rsn_ai_collapsed') === '1'; } catch (e) {}
			function setCollapsed(on) {
				box.classList.toggle('is-collapsed', on);
				colBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
				var i = colBtn.querySelector('i');
				if (i) i.className = on ? 'icon-angle-down' : 'icon-angle-up';
				A.store.set('rsn_ai_collapsed', on ? '1' : '0');
			}
			setCollapsed(collapsed);
			A.on(colBtn, 'click', function () { setCollapsed(!box.classList.contains('is-collapsed')); });

			function showIdle() {
				if (A.config.uid > 0) {
					body.innerHTML = '<span class="rsn-ai-hint">点击「生成摘要」，AI 将提炼要点与标签。</span>';
					btn.style.display = '';
				} else {
					body.innerHTML = '<span class="rsn-ai-hint">登录后可生成 AI 摘要。</span>';
					btn.style.display = 'none';
				}
			}

			function generate() {
				btn.style.display = 'none';
				body.innerHTML = '<span class="rsn-ai-hint"><i class="icon-refresh" aria-hidden="true"></i> AI 正在阅读并总结…</span>';
				api('tid=' + encodeURIComponent(id)).then(function (res) {
					if (stale()) return;
					if (res && String(res.code) === '0' && res.message && res.message.summary) {
						render(body, res.message);
						box.classList.add('is-ready');
					} else {
						body.innerHTML = '<span class="rsn-ai-hint is-error">' + esc((res && res.message) || '生成失败，请稍后再试') + '</span>';
						btn.style.display = '';
					}
				}).catch(function () {
					if (stale()) return;
					body.innerHTML = '<span class="rsn-ai-hint is-error">网络错误，请稍后再试</span>';
					btn.style.display = '';
				});
			}
			A.on(btn, 'click', generate);

			// 进入视野后才查缓存（有则展示）/ 按需生成，避免无谓请求
			var inited = false;
			function init() {
				if (inited) return;
				inited = true;
				api('mode=peek&tid=' + encodeURIComponent(id)).then(function (res) {
					if (stale()) return;
					if (res && String(res.code) === '0' && res.message && res.message.summary) {
						render(body, res.message);
						box.classList.add('is-ready');
						return;
					}
					if (A.config.aiAuto && A.config.uid > 0) generate();
					else showIdle();
				}).catch(showIdle);
			}

			if ('IntersectionObserver' in window) {
				var io = new IntersectionObserver(function (entries) {
					A.each(entries, function (en) {
						if (en.isIntersecting) { io.disconnect(); init(); }
					});
				}, { rootMargin: '200px' });
				io.observe(box);
			} else {
				init();
			}
		}
	});
})(window.Resonance);
