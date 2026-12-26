/* my_music_embed · 前端：工作台解析发布 + 详情分享 + 帖子正文自动嵌入播放器 */
(function () {
	'use strict';

	var CFG = window.MY_MUSIC || {};
	var ENDPOINT = CFG.endpoint || '?music.htm';

	/* ---------------- 客户端链接识别（与后端解析规则保持一致） ---------------- */
	var PLATFORM = {
		netease: { name: '网易云音乐', short: '网易云', icon: 'icon-cloud', color: '#c20c0c' },
		tencent: { name: '腾讯QQ音乐', short: 'QQ音乐', icon: 'icon-music', color: '#31c27c' },
		qishui:  { name: '汽水音乐', short: '汽水', icon: 'icon-bolt', color: '#fe2c55' },
		other:   { name: '外部音乐', short: '外链', icon: 'icon-link', color: '#64748b' }
	};

	function hostOf(url) {
		try { return new URL(url, location.href).hostname.toLowerCase(); } catch (e) { return ''; }
	}
	function platformOf(host) {
		if(/(^|\.)(music\.163\.com|y\.music\.163\.com|163\.com|126\.net|163cn\.tv)$/.test(host)) return 'netease';
		if(/(^|\.)(y\.qq\.com|qq\.com|url\.cn)$/.test(host)) return 'tencent';
		if(/(^|\.)(qishui\.com|douyin\.com|kuaishou\.com)$/.test(host)) return 'qishui';
		return '';
	}

	function parseUrl(href) {
		var host = hostOf(href);
		var platform = platformOf(host);
		if(!platform) return null;
		var u;
		try { u = new URL(href, location.href); } catch (e) { return null; }
		var q = u.searchParams;
		var path = u.pathname;
		var info = null;

		if(platform === 'netease') {
			var id = q.get('id') || (path.match(/\/song\/(\d+)/) || [])[1];
			if(!id || !/^\d+$/.test(id)) return null;
			info = {
				platform: platform,
				embed: 'https://music.163.com/outchain/player?type=2&id=' + id + '&auto=0&height=66',
				page: 'https://music.163.com/song?id=' + id
			};
		} else if(platform === 'tencent') {
			var mid = q.get('songmid') || (path.match(/\/songDetail\/([A-Za-z0-9]+)/) || [])[1] || (path.match(/\/song\/([A-Za-z0-9]+)\.html/) || [])[1];
			var sid = q.get('songid') || (path.match(/\/(\d{5,})/) || [])[1];
			if(!mid && !sid) return null;
			if(sid) info = { platform: platform, embed: 'https://i.y.qq.com/n2/m/outchain/player/index.html?songid=' + sid + '&songtype=0', page: 'https://y.qq.com/n/ryqq/songDetail/' + sid };
			else info = { platform: platform, embed: 'https://i.y.qq.com/n2/m/outchain/player/index.html?songmid=' + mid + '&songtype=0', page: 'https://y.qq.com/n/ryqq/songDetail/' + mid };
		} else {
			info = { platform: platform, embed: '', page: href };
		}
		return info;
	}

	/* ---------------- 工具 ---------------- */
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]; }); }
	function notify(ok, msg) {
		if(window.MyNotice && typeof window.MyNotice[ok ? 'success' : 'error'] === 'function') return window.MyNotice[ok ? 'success' : 'error'](msg);
		if(!ok) alert(msg);
	}
	function post(data, cb) {
		if(window.jQuery && window.jQuery.xpost) {
			window.jQuery.xpost(ENDPOINT, data, function (code, message) {
				cb(code == 0, message, code);
			});
			return;
		}
		var xhr = new XMLHttpRequest();
		xhr.open('POST', ENDPOINT, true);
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
		xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
		xhr.onload = function () {
			var res = {};
			try { res = JSON.parse(xhr.responseText); } catch (e) {}
			cb(String(res.code) === '0', res.message, res.code);
		};
		var body = [];
		for(var k in data) { if(Object.prototype.hasOwnProperty.call(data, k)) body.push(encodeURIComponent(k) + '=' + encodeURIComponent(data[k])); }
		if(CFG.csrf) body.push('_token=' + encodeURIComponent(CFG.csrf));
		xhr.send(body.join('&'));
	}

	/* ---------------- 工作台 ---------------- */
	function initWorkbench() {
		var wb = document.getElementById('mm-workbench');
		if(!wb) return;
		var $url = document.getElementById('mm-url');
		var $parse = document.getElementById('mm-parse');
		var $hint = document.getElementById('mm-hint');
		var $pv = document.getElementById('mm-preview');
		var $cover = document.getElementById('mm-pv-cover');
		var $platform = document.getElementById('mm-pv-platform');
		var $title = document.getElementById('mm-pv-title');
		var $artist = document.getElementById('mm-pv-artist');
		var $summary = document.getElementById('mm-pv-summary');
		var $public = document.getElementById('mm-pv-public');
		var $publish = document.getElementById('mm-publish');
		var $reset = document.getElementById('mm-reset');
		var $player = document.getElementById('mm-pv-player');
		var imageHost = { 'mm-cover-ph': 1, 'avatar': 1 };

		function showHint(msg, isErr) {
			if($hint) { $hint.textContent = msg; $hint.style.color = isErr ? 'var(--c-danger,#e5484d)' : ''; }
		}

		function renderPreview(d) {
			$pv.hidden = false;
			if(d.cover) { $cover.src = d.cover; $cover.parentNode.style.display = ''; } else { $cover.removeAttribute('src'); $cover.parentNode.style.display = 'none'; }
			$platform.textContent = d.platform_name || '';
			$title.value = d.title || '';
			$artist.value = d.artist || '';
			$summary.textContent = d.summary || '';
			$player.innerHTML = '';
			if(d.embed && d.embed_url && CFG.embed !== false) {
				var f = document.createElement('iframe');
				f.src = d.embed_url;
				f.setAttribute('loading', 'lazy');
				f.setAttribute('allow', 'autoplay');
				f.setAttribute('frameborder', '0');
				f.style.cssText = 'width:100%;height:86px;border:0;border-radius:12px';
				$player.appendChild(f);
			}
			wb.dataset.pageUrl = d.page_url || '';
		}

		$parse && $parse.addEventListener('click', function () {
			var url = ($url.value || '').trim();
			if(!url) { showHint('请先粘贴分享链接', true); return; }
			$parse.disabled = true; showHint('解析中…');
			post({ action: 'parse', url: url }, function (ok, message) {
				$parse.disabled = false;
				if(!ok) { showHint(typeof message === 'string' ? message : '解析失败', true); return; }
				showHint('解析成功，可修改信息后发布');
				renderPreview(message);
			});
		});

		$reset && $reset.addEventListener('click', function () {
			$pv.hidden = true; $player.innerHTML = ''; $url.value = ''; $cover.parentNode.style.display = ''; showHint('支持网易云 / QQ音乐 / 汽水音乐的「分享 → 复制链接」。'); $url.focus();
		});

		$publish && $publish.addEventListener('click', function () {
			var url = ($url.value || '').trim();
			if(!url) { showHint('请先粘贴分享链接', true); return; }
			$publish.disabled = true;
			post({
				action: 'publish',
				url: url,
				title: $title.value || '',
				artist: $artist.value || '',
				is_public: $public && $public.checked ? 1 : 0
			}, function (ok, message) {
				$publish.disabled = false;
				if(!ok) { notify(false, typeof message === 'string' ? message : '发布失败'); return; }
				notify(true, message.updated ? '已更新' : '发布成功');
				if(message.url) location.href = message.url;
			});
		});
	}

	/* ---------------- 详情页 ---------------- */
	function copyText(text) {
		if(navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
		try {
			var ta = document.createElement('textarea');
			ta.value = text; ta.style.cssText = 'position:fixed;top:-1000px';
			document.body.appendChild(ta); ta.select();
			var ok = document.execCommand('copy');
			document.body.removeChild(ta);
			return ok ? Promise.resolve() : Promise.reject();
		} catch (e) { return Promise.reject(); }
	}

	function act(el, action) {
		if(!CFG.logged) { location.href = '?user-login.htm'; return; }
		var id = el.getAttribute('data-mm-' + action);
		if(!id) return;
		el.classList.add('is-busy');
		post({ action: action, id: id }, function (ok, message) {
			el.classList.remove('is-busy');
			if(!ok) { notify(false, typeof message === 'string' ? message : '操作失败'); return; }
			el.classList.toggle('is-active', message.active == 1);
			var cnt = el.querySelector('.cnt');
			if(cnt) cnt.textContent = message.count;
			if(message.active == 1 && el.classList.contains('mm-like')) {
				el.classList.add('is-pop');
				setTimeout(function () { el.classList.remove('is-pop'); }, 400);
			}
		});
	}

	function bindDelegates() {
		if(bindDelegates._done) return;
		bindDelegates._done = true;
		document.addEventListener('click', function (e) {
			var t = e.target;
			if(!t || !t.closest) return;

			var like = t.closest('[data-mm-like]');
			if(like) { e.preventDefault(); act(like, 'like'); return; }
			var fav = t.closest('[data-mm-fav]');
			if(fav) { e.preventDefault(); act(fav, 'fav'); return; }

			var share = t.closest('[data-mm-share]');
			if(share) {
				e.preventDefault();
				var url = share.getAttribute('data-url') || location.href;
				var title = share.getAttribute('data-title') || (document.title || '').split('-')[0].trim();
				if(navigator.share) { navigator.share({ title: title, text: title, url: url }).catch(function () {}); return; }
				copyText(title ? (title + '\n' + url) : url).then(function () { notify(true, '链接已复制'); }, function () { notify(false, '复制失败'); });
				return;
			}

			var del = t.closest('[data-mm-delete]');
			if(del) {
				e.preventDefault();
				if(!confirm('确定删除这条音乐吗？')) return;
				post({ action: 'delete', id: del.getAttribute('data-id') }, function (ok, message) {
					if(!ok) { notify(false, typeof message === 'string' ? message : '删除失败'); return; }
					notify(true, '已删除');
					setTimeout(function () { location.href = ENDPOINT; }, 400);
				});
				return;
			}

			var pt = t.closest('[data-mm-post-thread]');
			if(pt) {
				e.preventDefault();
				pt.disabled = true;
				post({ action: 'post_thread', id: pt.getAttribute('data-id') }, function (ok, message) {
					pt.disabled = false;
					if(!ok) { notify(false, typeof message === 'string' ? message : '发布失败'); return; }
					notify(true, '已发布到论坛');
					if(typeof message === 'string') setTimeout(function () { location.href = message; }, 500);
				});
			}
		});
	}

	/* ---------------- 编辑器：插入音乐卡 ---------------- */
	function insertAtTextarea(ta, text) {
		var s = (typeof ta.selectionStart === 'number') ? ta.selectionStart : ta.value.length;
		var e = (typeof ta.selectionEnd === 'number') ? ta.selectionEnd : ta.value.length;
		var v = ta.value || '';
		var pre = (s > 0 && v.charAt(s - 1) !== '\n') ? '\n' : '';
		var ins = pre + text + '\n';
		ta.value = v.slice(0, s) + ins + v.slice(e);
		try { ta.selectionStart = ta.selectionEnd = s + ins.length; } catch (err) {}
		try { ta.dispatchEvent(new Event('input', { bubbles: true })); } catch (err) {}
		ta.focus();
	}

	function insertToTinyMCE(html) {
		if(window.tinymce && window.tinymce.activeEditor && !window.tinymce.activeEditor.isHidden()) {
			try { window.tinymce.activeEditor.execCommand('mceInsertContent', false, html); return true; } catch (e) {}
		}
		return false;
	}

	function initEditor() {
		var bars = document.querySelectorAll('[data-mm-editor]');
		for(var i = 0; i < bars.length; i++) {
			(function (bar) {
				if(bar.getAttribute('data-mm-bound')) return;
				bar.setAttribute('data-mm-bound', '1');
				var input = bar.querySelector('.mm-editor-input');
				var btn = bar.querySelector('[data-mm-insert]');
				function insert() {
					var url = input ? (input.value || '').trim() : '';
					if(!url) { input && input.focus(); return; }
					var info = parseUrl(url);
					var done = insertToTinyMCE('<a href="' + esc(url) + '">' + esc(url) + '</a>') ? 'rich' : '';
					if(!done) {
						var mdTa = document.getElementById('message_md');
						var plain = document.getElementById('message');
						var target = (mdTa && mdTa.offsetParent !== null) ? mdTa : plain;
						if(target) { insertAtTextarea(target, url); done = '1'; }
					}
					if(!done) { notify(false, '未找到编辑器'); return; }
					input.value = '';
					notify(true, info ? '已插入音乐卡，发布后显示播放器' : '已插入链接（未识别为音乐平台）');
				}
				if(btn) btn.addEventListener('click', insert);
				if(input) input.addEventListener('keydown', function (e) { if(e.key === 'Enter') { e.preventDefault(); insert(); } });
			})(bars[i]);
		}
	}

	/* ---------------- 帖子正文自动嵌入（富信息音乐卡） ---------------- */
	var metaCache = {};

	function fetchMeta(url, cb) {
		if(metaCache[url] !== undefined) { cb(metaCache[url]); return; }
		var u = ENDPOINT + (ENDPOINT.indexOf('?') === -1 ? '?' : '&') + 'action=meta&url=' + encodeURIComponent(url);
		fetch(u, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if(res && String(res.code) === '0' && res.message) { metaCache[url] = res.message; cb(res.message); }
				else { metaCache[url] = null; cb(null); }
			})
			.catch(function () { cb(null); });
	}

	function richCard(info) {
		var pm = PLATFORM[info.platform] || PLATFORM.other;
		var card = document.createElement('div');
		card.className = 'mm-embed mm-embed--rich';
		card.style.setProperty('--c', pm.color);
		card.innerHTML =
			'<div class="mm-embed-top">' +
				'<div class="mm-embed-cover">' +
					'<span class="mm-embed-ph"><i class="icon-music" aria-hidden="true"></i></span>' +
					'<button type="button" class="mm-embed-play" aria-label="播放"><i class="icon-play" aria-hidden="true"></i></button>' +
				'</div>' +
				'<div class="mm-embed-info">' +
					'<span class="mm-embed-platform"><i class="' + pm.icon + '" aria-hidden="true"></i> ' + esc(pm.short) + '</span>' +
					'<span class="mm-embed-title">' + esc(pm.name) + '</span>' +
					'<span class="mm-embed-artist" style="display:none"></span>' +
				'</div>' +
				'<a class="mm-embed-open" href="' + esc(info.page) + '" target="_blank" rel="noopener noreferrer nofollow" aria-label="打开原曲"><i class="icon-external-link" aria-hidden="true"></i></a>' +
			'</div>' +
			'<div class="mm-embed-stage"></div>';
		return card;
	}

	function fillCard(card, meta) {
		if(!meta) return;
		var cover = card.querySelector('.mm-embed-cover');
		var title = card.querySelector('.mm-embed-title');
		var artist = card.querySelector('.mm-embed-artist');
		var plat = card.querySelector('.mm-embed-platform');
		if(meta.cover) {
			var img = document.createElement('img');
			img.loading = 'lazy'; img.alt = meta.title || ''; img.setAttribute('referrerpolicy', 'no-referrer');
			img.src = meta.cover;
			img.onerror = function () { this.remove(); };
			cover.insertBefore(img, cover.firstChild);
		}
		if(meta.title) title.textContent = meta.title;
		if(meta.artist) { artist.textContent = meta.artist; artist.style.display = ''; }
		if(meta.platform_name) {
			var pp = PLATFORM[meta.platform] || PLATFORM.other;
			plat.innerHTML = '<i class="' + pp.icon + '" aria-hidden="true"></i> ' + esc(meta.platform_name);
		}
		var open = card.querySelector('.mm-embed-open');
		if(open && meta.page_url) open.href = meta.page_url;
		if(meta.embed && CFG.embed !== false) card.setAttribute('data-embed', meta.embed_url || '');
	}

	function bindPlay(card, info) {
		var play = card.querySelector('.mm-embed-play');
		if(!play) return;
		play.addEventListener('click', function (e) {
			e.preventDefault();
			var stage = card.querySelector('.mm-embed-stage');
			var embed = card.getAttribute('data-embed') || info.embed;
			if(stage && !stage.firstChild && embed && CFG.embed !== false) {
				var src = embed;
				if(info.platform === 'netease' && src.indexOf('auto=0') !== -1) src = src.replace('auto=0', 'auto=1');
				var f = document.createElement('iframe');
				f.src = src;
				f.setAttribute('loading', 'lazy');
				f.setAttribute('allow', 'autoplay');
				f.setAttribute('frameborder', '0');
				f.setAttribute('scrolling', 'no');
				stage.appendChild(f);
				card.classList.add('is-playing');
				return;
			}
			if(info.page) window.open(info.page, '_blank', 'noopener');
		});
	}

	function processMessages(root) {
		var scope = root && root.querySelectorAll ? root : document;
		var links = scope.querySelectorAll('.message a[href]');
		for(var i = 0; i < links.length; i++) {
			var a = links[i];
			if(a.getAttribute('data-mm-done')) continue;
			if(a.closest && a.closest('pre, code, .mm-embed')) continue;
			var href = a.getAttribute('href');
			var info = parseUrl(href);
			if(!info) continue;
			info.url = href;
			a.setAttribute('data-mm-done', '1');
			var card = richCard(info);
			bindPlay(card, info);
			if(a.parentNode) a.parentNode.replaceChild(card, a);
			(function (card, info) {
				fetchMeta(info.url, function (meta) { if(card.isConnected) fillCard(card, meta); });
			})(card, info);
		}
	}

	function wireAutoEmbed() {
		// 立即处理（脚本位于页脚，正文已在 DOM 中），以抢在主题 link-preview 之前
		processMessages(document);
		ready(function () { processMessages(document); });
		window.addEventListener('rsn:navigated', function () { processMessages(document); });
		// 新回复（快捷回复插入楼层）
		if(window.MutationObserver) {
			var mo = new MutationObserver(function (muts) {
				for(var i = 0; i < muts.length; i++) {
					var nodes = muts[i].addedNodes;
					for(var j = 0; j < nodes.length; j++) {
						var n = nodes[j];
						if(n && n.nodeType === 1) processMessages(n);
					}
				}
			});
			ready(function () { if(document.body) mo.observe(document.body, { childList: true, subtree: true }); });
		}
	}

	function ready(fn) {
		if(document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
		else fn();
	}

	/* ---------------- 启动 ---------------- */
	ready(function () {
		initWorkbench();
		bindDelegates();
		initEditor();
		wireAutoEmbed();
	});
})();
