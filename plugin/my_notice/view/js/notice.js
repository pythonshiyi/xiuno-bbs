(function () {
	// 防止重复初始化
	if (window.MyNotice) return;

	// ============================================================
	// 0. 配置
	// ============================================================
	var config = window.my_notice_config || {};
	var DURATION = parseInt(config.duration) || 5000;
	var POLL = parseInt(config.poll_interval) || 30000;
	var ENABLE_CREDITS = String(config.enable_credits) !== '0';
	var LOGGED_IN = config.uid ? parseInt(config.uid) > 0 : false;

	var TYPE_META = {
		success: { ic: '✔' }, error: { ic: '✘' }, info: { ic: 'ℹ' },
		warning: { ic: '⚠' }, system: { ic: '⚙' }
	};

	// ============================================================
	// 1. UI 初始化
	// ============================================================
	var container = document.createElement('div');
	container.id = 'my-notice-container';
	if (config.position === 'center') container.classList.add('position-center');
	else if (config.position === 'bottom') container.classList.add('position-bottom');
	document.body.appendChild(container);

	var panel = document.createElement('div');
	panel.id = 'my-notice-panel';
	panel.innerHTML =
		'<div class="my-notice-panel-header">' +
			'<div class="my-notice-panel-title"><i class="icon-bell"></i> 通知中心 <span class="my-notice-panel-count" id="my-notice-panel-count"></span></div>' +
			'<div class="my-notice-panel-tools">' +
				'<button type="button" class="my-notice-tool" id="my-notice-readall" title="全部已读">全部已读</button>' +
				'<div class="my-notice-panel-close" id="my-notice-panel-close" role="button" aria-label="关闭">×</div>' +
			'</div>' +
		'</div>' +
		'<div class="my-notice-panel-body" id="my-notice-list"></div>' +
		'<div class="my-notice-panel-foot">' +
			'<button type="button" class="my-notice-more" id="my-notice-more" style="display:none;">加载更多</button>' +
			'<a class="my-notice-alllink" href="?notice.htm">查看全部通知</a>' +
		'</div>';
	document.body.appendChild(panel);

	var overlay = document.createElement('div');
	overlay.id = 'my-notice-overlay';
	document.body.appendChild(overlay);

	function esc(t) {
		if (t === null || t === undefined) return '';
		return String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
	}

	// ============================================================
	// 2. Toast 队列
	// ============================================================
	var toastQueue = [];
	var maxVisible = 3;
	var recentMessages = {};
	try { recentMessages = JSON.parse(sessionStorage.getItem('my_notice_dedup')) || {}; } catch (e) { recentMessages = {}; }

	function processQueue() {
		var showing = container.querySelectorAll('.my-notice-toast.show');
		if (showing.length >= maxVisible || toastQueue.length === 0) return;
		var item = toastQueue.shift();
		var now = Date.now();
		if (!item.force) {
			var key = item.message + '_' + item.type;
			for (var k in recentMessages) { if (now - recentMessages[k] > 3000) delete recentMessages[k]; }
			if (recentMessages[key] && now - recentMessages[key] < 3000) { processQueue(); return; }
			recentMessages[key] = now;
			try { sessionStorage.setItem('my_notice_dedup', JSON.stringify(recentMessages)); } catch (e) {}
		}
		createToast(item);
	}

	function createToast(item) {
		var toast = document.createElement('div');
		toast.className = 'my-notice-toast type-' + item.type;
		if (item.url) {
			toast.classList.add('clickable');
			toast.addEventListener('click', function () { window.location.href = item.url; });
		}
		var icon = (TYPE_META[item.type] || TYPE_META.info).ic;
		var body = item.html ? item.message : esc(item.message);
		var html = '<span class="my-notice-icon">' + icon + '</span><div class="my-notice-content-wrapper"><div class="my-notice-message">' + body + '</div>';
		if (item.actions && item.actions.length) {
			html += '<div class="my-notice-actions">';
			item.actions.forEach(function (a, i) {
				html += '<button class="my-notice-btn my-notice-btn-' + (a.style || 'default') + '" data-i="' + i + '">' + esc(a.text) + '</button>';
			});
			html += '</div>';
		}
		html += '</div>';
		toast.innerHTML = html;

		if (item.actions && item.actions.length) {
			toast.querySelectorAll('.my-notice-btn').forEach(function (btn) {
				btn.addEventListener('click', function (e) {
					e.stopPropagation();
					var a = item.actions[parseInt(btn.getAttribute('data-i'))];
					if (a.click) a.click(); else if (a.url) window.location.href = a.url;
				});
			});
		}

		container.appendChild(toast);
		void toast.offsetWidth;
		requestAnimationFrame(function () { toast.classList.add('show'); });
		var dur = parseInt(item.duration) || DURATION;
		setTimeout(function () {
			toast.classList.remove('show');
			setTimeout(function () { if (toast.parentNode) container.removeChild(toast); processQueue(); }, 400);
		}, dur);
	}

	// ============================================================
	// 3. 通知面板（服务端站内信）
	// ============================================================
	var state = { page: 1, totalPage: 1, loading: false, loaded: false };

	function ajax(url, method, cb) {
		var xhr = new XMLHttpRequest();
		xhr.open(method || 'GET', url, true);
		xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
		xhr.onreadystatechange = function () {
			if (xhr.readyState !== 4) return;
			var res = null;
			try { res = JSON.parse(xhr.responseText); } catch (e) { res = null; }
			cb(res);
		};
		var body = null;
		if ((method || 'GET').toUpperCase() === 'POST' && typeof csrf_token !== 'undefined' && csrf_token) {
			body = '_token=' + encodeURIComponent(csrf_token);
			xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
		}
		xhr.send(body);
	}

	function renderList(data) {
		var list = document.getElementById('my-notice-list');
		if (!list) return;
		if (state.page === 1) list.innerHTML = '';
		if (!data.list.length) {
			if (state.page === 1) list.innerHTML = '<div class="my-notice-empty"><span class="big">🔕</span><div>暂无通知</div></div>';
		} else {
			data.list.forEach(function (n) {
				var item = document.createElement('div');
				item.className = 'my-notice-item type-' + n.type_key + (n.is_read ? ' is-read' : '');
				item.setAttribute('data-nid', n.nid);
				item.innerHTML =
					'<div class="my-notice-item-icon">' + (TYPE_META[n.type_key] ? TYPE_META[n.type_key].ic : 'ℹ') + '</div>' +
					'<div class="my-notice-item-content">' +
						'<div class="my-notice-item-text">' + n.content + '</div>' +
						'<div class="my-notice-item-meta"><span class="my-notice-item-time">' + esc(n.time_str) + '</span>' +
						'<span class="my-notice-item-tag">' + esc(n.type_name) + '</span></div>' +
					'</div>' +
					'<button type="button" class="my-notice-item-del" title="删除">×</button>';
				list.appendChild(item);
			});
		}
		state.totalPage = data.total_page || 1;
		document.getElementById('my-notice-more').style.display = state.page < state.totalPage ? 'block' : 'none';
		updatePanelCount(data.unread);
	}

	function updatePanelCount(unread) {
		var el = document.getElementById('my-notice-panel-count');
		if (el) el.textContent = unread > 0 ? '(' + unread + ')' : '';
	}

	function loadPage(page) {
		if (state.loading) return;
		state.loading = true;
		if (page === 1) {
			document.getElementById('my-notice-list').innerHTML =
				'<div class="my-notice-loading"><div class="sk-line"></div><div class="sk-line w80"></div><div class="sk-line"></div><div class="sk-line w60"></div></div>';
		}
		ajax('?notice-listdata-' + page + '.htm', 'GET', function (res) {
			state.loading = false;
			if (!res || res.code != 0) {
				document.getElementById('my-notice-list').innerHTML = '<div class="my-notice-empty">' + esc((res && res.message) || '加载失败') + '</div>';
				return;
			}
			state.page = page;
			state.loaded = true;
			renderList(res.message);
		});
	}

	function openPanel() {
		overlay.style.display = 'block';
		void overlay.offsetWidth;
		panel.classList.add('open');
		overlay.classList.add('show');
		if (!state.loaded) loadPage(1);
	}
	function closePanel() {
		panel.classList.remove('open');
		overlay.classList.remove('show');
		setTimeout(function () { overlay.style.display = 'none'; }, 300);
	}
	function togglePanel() { panel.classList.contains('open') ? closePanel() : openPanel(); }

	// 事件绑定
	document.getElementById('my-notice-panel-close').addEventListener('click', closePanel);
	overlay.addEventListener('click', closePanel);
	document.getElementById('my-notice-more').addEventListener('click', function () {
		if (state.page < state.totalPage) loadPage(state.page + 1);
	});
	var readAllBtn = document.getElementById('my-notice-readall');
	readAllBtn.addEventListener('click', function () {
		ajax('?notice-read.htm', 'POST', function (res) {
			if (res && res.code == 0) {
				document.querySelectorAll('#my-notice-list .my-notice-item').forEach(function (el) { el.classList.add('is-read'); });
				updateBadge(0, true);
				updatePanelCount(0);
				if (window.MyNotice) window.MyNotice.success('已全部标记为已读');
			}
		});
	});

	// 列表项：点击已读 / 删除
	var listEl = document.getElementById('my-notice-list');
	listEl.addEventListener('click', function (e) {
		var del = e.target.closest ? e.target.closest('.my-notice-item-del') : null;
		if (del) {
			e.stopPropagation();
			var box = del.closest('.my-notice-item');
			var nid = box.getAttribute('data-nid');
			ajax('?notice-delete-' + nid + '.htm', 'POST', function (res) {
				if (res && res.code == 0) {
					box.style.transition = 'opacity .25s'; box.style.opacity = '0';
					setTimeout(function () { box.remove(); if (!listEl.querySelector('.my-notice-item')) listEl.innerHTML = '<div class="my-notice-empty"><span class="big">🔕</span><div>暂无通知</div></div>'; }, 260);
				} else if (res) { window.MyNotice.error(res.message); }
			});
			return;
		}
		var item = e.target.closest ? e.target.closest('.my-notice-item') : null;
		if (item && !item.classList.contains('is-read')) {
			var id = item.getAttribute('data-nid');
			item.classList.add('is-read');
			var cur = parseInt((document.getElementById('my-notice-panel-count') || {}).textContent.replace(/\D/g, ''), 10) || 0;
			ajax('?notice-read-' + id + '.htm', 'POST', function () {});
			updateBadge(Math.max(0, cur - 1), true);
			updatePanelCount(Math.max(0, cur - 1));
		}
	});

	// ============================================================
	// 4. 公开 API
	// ============================================================
	window.MyNotice = {
		show: function (msgOrOpts, type, duration, force, url) {
			var opts;
			if (msgOrOpts && typeof msgOrOpts === 'object') {
				opts = msgOrOpts;
			} else {
				opts = { message: msgOrOpts, type: type, duration: duration, force: force, url: url };
			}
			opts.type = opts.type || 'success';
			opts.duration = opts.duration || DURATION;
			opts.force = !!opts.force;
			toastQueue.push(opts);
			processQueue();
		},
		success: function (m, d, f, u) { this.show(m, 'success', d, f, u); },
		error: function (m, d, f, u) { this.show(m, 'error', d, f, u); },
		info: function (m, d, f, u) { this.show(m, 'info', d, f, u); },
		warning: function (m, d, f, u) { this.show(m, 'warning', d, f, u); },
		system: function (m, d, f, u) { this.show(m, 'system', d, f, u); },
		togglePanel: togglePanel,
		openPanel: openPanel,
		closePanel: closePanel,
		refresh: function () { state.loaded = false; if (panel.classList.contains('open')) loadPage(1); }
	};

	// ============================================================
	// 5. 事件总线
	// ============================================================
	if (typeof $ !== 'undefined') {
		$(document).on('notice:create', function (e, data) { if (data) window.MyNotice.show(data); });
	}

	// ============================================================
	// 6. 接管 $.alert（保持向后兼容）
	// ============================================================
	if (typeof $ !== 'undefined' && $.alert) {
		$.alert = function (message, callback) {
			var t = 'info';
			if (typeof message === 'string') {
				if (message.indexOf('失败') !== -1 || message.indexOf('错误') !== -1 || /error/i.test(message)) t = 'error';
				else if (message.indexOf('成功') !== -1 || /success/i.test(message)) t = 'success';
			}
			window.MyNotice.show(message, t, null, true);
			var ret = {
				then: function (cb) { if (cb) setTimeout(cb, 1000); return this; },
				catch: function () { return this; },
				delay: function () { return this; },
				location: function (url) { if (url) setTimeout(function () { window.location = url; }, 1200); return this; }
			};
			if (typeof callback === 'function') setTimeout(callback, 1000);
			return ret;
		};
	}

	// ============================================================
	// 7. Flash Message（base64+JSON 承载，兼容旧明文）
	// ============================================================
	function clearFlashCookie() {
		document.cookie = 'my_notice_flash=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/;';
	}
	function checkFlashMessage() {
		var m = document.cookie.match(/(?:^|;\s*)my_notice_flash=([^;]*)/);
		if (!m) return;
		var val = decodeURIComponent(m[1] || '');
		var msg = '', type = 'success';
		// 新格式：base64(JSON)
		try {
			var dec = decodeURIComponent(escape(atob(val)));
			var obj = JSON.parse(dec);
			if (obj && obj.m) { msg = obj.m; type = obj.t || type; }
		} catch (e) {
			// 旧格式明文
			msg = val;
			if (/-\d+/.test(msg) || msg.indexOf('失败') !== -1 || msg.indexOf('错误') !== -1) type = 'error';
		}
		if (!msg) { clearFlashCookie(); return; }
		if (!ENABLE_CREDITS && (msg.indexOf('积分') !== -1 || msg.indexOf('奖励') !== -1 || msg.indexOf('扣除') !== -1)) {
			clearFlashCookie(); return;
		}
		window.MyNotice.show(msg, type, null, true);
		clearFlashCookie();
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', checkFlashMessage);
	else checkFlashMessage();

	// ============================================================
	// 8. 未读徽章 + 全站公告轮询
	// ============================================================
	var badgeReady = false;
	function updateBadge(count, silent) {
		document.querySelectorAll('.my-notice-badge').forEach(function (badge) {
			if (count > 0) {
				badge.textContent = count;
				badge.style.display = 'inline-block';
			} else {
				badge.style.display = 'none';
			}
		});
	}
	function pollUnread() {
		if (document.hidden || !LOGGED_IN) return;

		ajax('?notice-unread.htm', 'GET', function (res) {
			if (res && res.code == 0) updateBadge(parseInt(res.message.data) || 0);
		});

		ajax('?notice-broadcast_list.htm', 'GET', function (res) {
			if (!res || res.code != 0 || !Array.isArray(res.message)) return;
			var seen = [];
			try { seen = JSON.parse(localStorage.getItem('my_notice_seen_broadcasts')) || []; } catch (e) {}
			res.message.forEach(function (b) {
				if (seen.indexOf(b.bid) === -1) {
					window.MyNotice.show({ message: b.message, type: b.type || 'info', duration: 10000, force: true, html: true });
					seen.push(b.bid);
				}
			});
			try { localStorage.setItem('my_notice_seen_broadcasts', JSON.stringify(seen.slice(-200))); } catch (e) {}
		});
	}
	if (LOGGED_IN) {
		setTimeout(pollUnread, 2500);
		setInterval(pollUnread, POLL);
	}

	// 页面从隐藏恢复时刷新一次
	document.addEventListener('visibilitychange', function () {
		if (!document.hidden && LOGGED_IN) pollUnread();
	});
})();
