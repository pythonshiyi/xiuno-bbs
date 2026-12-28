/* ---- islands/ai-summary.js ---- */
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

	function render(body, d) {
		body.innerHTML = '<p class="rsn-ai-sum">' + d.summary + '</p>'
			+ points(d.keypoints)
			+ chips(d.tags);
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
				+ '<span class="rsn-ai-title"><span class="rsn-node-glyph" aria-hidden="true"></span><span>AI 摘要</span><span class="rsn-ai-code"><span class="rsn-status-dot" aria-hidden="true"></span>AI·SUMMARY</span></span>'
				+ '<span class="rsn-ai-tools">'
				+ '<button type="button" class="rsn-ai-btn" data-ai-generate>生成摘要</button>'
				+ '<button type="button" class="rsn-ai-collapse" data-ai-collapse aria-label="收起 / 展开摘要" aria-pressed="false"><i class="icon-angle-up" aria-hidden="true"></i></button>'
				+ '</span>'
				+ '</div>'
				+ '<div class="rsn-ai-body"><span class="rsn-ai-hint">滚动到此处后加载摘要…</span></div>';

			var slot = card.querySelector('.rsn-ai-slot');
			if (slot) {
				slot.appendChild(box);
			} else {
				var anchor = card.querySelector('.rsn-read-tools');
				if (anchor && anchor.nextSibling) card.insertBefore(box, anchor.nextSibling);
				else card.insertBefore(box, card.firstChild);
			}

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

/* ---- islands/lightbox.js ---- */
/* Resonance · island: image lightbox (gallery, zoom, keyboard, swipe) */
(function (A) {
	'use strict';

	var SEL = '.message img';
	var overlay, stage, imgEl, caption, counter, download, strip;
	var list = [], idx = 0, lastFocus = null, touchX = null, touchY = null, swipedAt = 0;

	function valid(im) {
		return !/avatar/i.test(im.className || '') && !im.classList.contains('emoticon');
	}
	function srcOf(im) { return im.currentSrc || im.getAttribute('src') || ''; }

	function build() {
		if (overlay) return;
		overlay = A.el('div', 'rsn-lb');
		overlay.id = 'rsn-lightbox';
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		overlay.setAttribute('aria-label', '图片查看器');
		overlay.hidden = true;
		overlay.innerHTML =
			'<div class="rsn-lb-bar">' +
				'<span class="rsn-lb-count" aria-hidden="true"></span>' +
				'<span class="rsn-lb-caption"></span>' +
				'<span class="rsn-lb-tools">' +
					'<button type="button" class="rsn-lb-btn" data-act="zoom" aria-label="放大 / 还原"><i class="icon-search-plus" aria-hidden="true"></i></button>' +
					'<a class="rsn-lb-btn" data-act="download" download aria-label="下载原图"><i class="icon-download" aria-hidden="true"></i></a>' +
					'<button type="button" class="rsn-lb-btn" data-act="close" aria-label="关闭"><i class="icon-times" aria-hidden="true"></i></button>' +
				'</span>' +
			'</div>' +
			'<button type="button" class="rsn-lb-nav is-prev" data-act="prev" aria-label="上一张"><i class="icon-angle-left" aria-hidden="true"></i></button>' +
			'<div class="rsn-lb-stage"><img alt=""></div>' +
			'<button type="button" class="rsn-lb-nav is-next" data-act="next" aria-label="下一张"><i class="icon-angle-right" aria-hidden="true"></i></button>' +
			'<div class="rsn-lb-strip" hidden></div>';
		document.body.appendChild(overlay);

		stage = overlay.querySelector('.rsn-lb-stage');
		imgEl = overlay.querySelector('.rsn-lb-stage img');
		caption = overlay.querySelector('.rsn-lb-caption');
		counter = overlay.querySelector('.rsn-lb-count');
		download = overlay.querySelector('[data-act="download"]');
		strip = overlay.querySelector('.rsn-lb-strip');

		A.on(overlay, 'click', function (e) {
			var act = e.target.closest ? e.target.closest('[data-act]') : null;
			if (act) {
				var a = act.getAttribute('data-act');
				if (a === 'close') close();
				else if (a === 'prev') step(-1);
				else if (a === 'next') step(1);
				else if (a === 'zoom') imgEl.classList.toggle('is-zoomed');
				return;
			}
			if (e.target === overlay || e.target === stage) close();
		});
		A.on(imgEl, 'click', function (e) {
			e.stopPropagation();
			if (Date.now() - swipedAt < 350) return;
			imgEl.classList.toggle('is-zoomed');
		});
		A.on(document, 'keydown', function (e) {
			if (!overlay || overlay.hidden) return;
			if (e.key === 'Escape') close();
			else if (e.key === 'ArrowLeft') { e.preventDefault(); step(-1); }
			else if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
			else if (e.key === '+' || e.key === '=') imgEl.classList.add('is-zoomed');
			else if (e.key === '-') imgEl.classList.remove('is-zoomed');
			else if (e.key === 'Tab') { e.preventDefault(); focusTrap(e.shiftKey); }
		});
		A.on(stage, 'touchstart', function (e) {
			if (e.touches.length !== 1) return;
			touchX = e.touches[0].clientX; touchY = e.touches[0].clientY;
		}, { passive: true });
		A.on(stage, 'touchend', function (e) {
			if (touchX === null) return;
			var t = e.changedTouches[0], dx = t.clientX - touchX, dy = t.clientY - touchY;
			if (Math.abs(dx) > 48 && Math.abs(dx) > Math.abs(dy)) { step(dx < 0 ? 1 : -1); swipedAt = Date.now(); }
			touchX = null;
		}, { passive: true });
	}

	function focusTrap(back) {
		var f = Array.prototype.filter.call(overlay.querySelectorAll('button, a[href]'), function (el) {
			return !el.hidden && !el.disabled && el.offsetParent !== null;
		});
		if (!f.length) return;
		var i = f.indexOf(document.activeElement);
		if (i === -1) { (back ? f[f.length - 1] : f[0]).focus(); return; }
		f[(i + (back ? -1 : 1) + f.length) % f.length].focus();
	}

	function render() {
		var item = list[idx];
		if (!item) return;
		imgEl.classList.remove('is-zoomed');
		imgEl.setAttribute('src', item.src);
		imgEl.setAttribute('alt', item.alt);
		caption.textContent = item.alt;
		counter.textContent = (idx + 1) + ' / ' + list.length;
		download.setAttribute('href', item.src);
		var single = list.length < 2;
		overlay.querySelector('.is-prev').hidden = single;
		overlay.querySelector('.is-next').hidden = single;

		// thumbnail filmstrip
		if (strip) {
			if (single) {
				strip.hidden = true;
				strip.innerHTML = '';
			} else {
				strip.hidden = false;
				strip.innerHTML = '';
				list.forEach(function (it, i) {
					var t = A.el('img', i === idx ? 'is-active' : '');
					t.src = it.src;
					t.alt = '';
					t.loading = 'lazy';
					A.on(t, 'click', function (e) { e.stopPropagation(); idx = i; render(); });
					strip.appendChild(t);
				});
				// preload neighbours for instant paging
				[list[(idx + 1) % list.length], list[(idx - 1 + list.length) % list.length]].forEach(function (it) {
					if (it && it.src) { var pre = new Image(); pre.src = it.src; }
				});
			}
		}
	}

	function open(gallery, index, sourceEl) {
		build();
		list = gallery; idx = index; lastFocus = document.activeElement;
		overlay.hidden = false;
		document.documentElement.classList.add('rsn-lb-open');
		render();
		var c = overlay.querySelector('[data-act="close"]');
		if (c) c.focus();

		// fly-in from the clicked thumbnail (FLIP-lite)
		if (sourceEl && !A.reduceMotion()) {
			var r = sourceEl.getBoundingClientRect();
			var dx = (r.left + r.width / 2) - window.innerWidth / 2;
			var dy = (r.top + r.height / 2) - window.innerHeight / 2;
			imgEl.style.transition = 'none';
			imgEl.style.transform = 'translate(' + dx + 'px,' + dy + 'px) scale(.4)';
			imgEl.style.opacity = '0';
			requestAnimationFrame(function () {
				imgEl.style.transition = 'transform .38s cubic-bezier(.2,.7,.2,1), opacity .3s ease';
				imgEl.style.transform = '';
				imgEl.style.opacity = '1';
			});
		}
	}
	function close() {
		if (!overlay) return;
		overlay.hidden = true;
		document.documentElement.classList.remove('rsn-lb-open');
		imgEl.removeAttribute('src');
		// 清除可能残留的飞入动画内联样式
		imgEl.style.transform = '';
		imgEl.style.transition = '';
		imgEl.style.opacity = '';
		if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (e) {} }
	}
	function step(d) { if (list.length < 2) return; idx = (idx + d + list.length) % list.length; render(); }

	A.island('lightbox', {
		mount: function (root) {
			if (!A.config.lightbox) return;
			var nodes = Array.prototype.filter.call(A.$$(SEL, root), valid);
			if (!nodes.length) return;
			build();
			A.each(nodes, function (node) {
				if (node.getAttribute('data-rsn-lb')) return;
				node.setAttribute('data-rsn-lb', '1');
				node.style.cursor = 'zoom-in';
				A.on(node, 'click', function (e) {
					e.preventDefault();
					var host = node.closest('.message') || document;
					var gallery = Array.prototype.filter.call(host.querySelectorAll(SEL), valid).map(function (im) {
						return { src: srcOf(im), alt: im.getAttribute('alt') || '' };
					}).filter(function (g) { return g.src; });
					var target = srcOf(node), at = 0;
					gallery.forEach(function (g, i) { if (g.src === target) at = i; });
					open(gallery, at, node);
				});
			});
		}
	});
})(window.Resonance);

/* ---- islands/link-preview.js ---- */
/* Resonance · island: link preview cards (server-side Open Graph, cached) */
(function (A) {
	'use strict';

	var MAX = 3;
	var seen = {};
	var cache = {};
	var io = null;

	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
		});
	}

	function bareUrl(a) {
		var text = (a.textContent || '').trim();
		var href = a.getAttribute('href') || '';
		if (!/^https?:\/\//i.test(href)) return false;
		if (a.querySelector('img')) return false;
		if (/\.(?:jpg|jpeg|png|gif|webp|svg|mp3|mp4|mov|zip|rar|pdf)(?:$|[?#])/i.test(href)) return false;
		// 音乐平台链接交给 my_music_embed 插件渲染为播放器，避免被降级为普通预览卡
		var host = '';
		try { host = new URL(href, location.href).hostname.toLowerCase(); } catch (e) { host = ''; }
		if (/(^|\.)(music\.163\.com|y\.music\.163\.com|163\.com|126\.net|163cn\.tv|y\.qq\.com|i\.y\.qq\.com|c\.y\.qq\.com|c6\.y\.qq\.com|qq\.com|url\.cn|qishui\.com|douyin\.com|kuaishou\.com)$/.test(host)) return false;
		return /^https?:\/\//i.test(text); // pasted as a raw URL
	}

	function makeCard(d) {
		var card = A.el('a', 'rsn-lp');
		card.href = d.url;
		card.target = '_blank';
		card.rel = 'noopener noreferrer nofollow';
		var html = '';
		if (d.image) {
			html += '<span class="rsn-lp-media"><img loading="lazy" decoding="async" alt="" src="' + escapeHtml(d.image) + '"></span>';
		}
		html += '<span class="rsn-lp-body">';
		html += '<span class="rsn-lp-site">' + escapeHtml(d.site || d.host || '') + '</span>';
		if (d.title) html += '<span class="rsn-lp-title">' + escapeHtml(d.title) + '</span>';
		if (d.description) html += '<span class="rsn-lp-desc">' + escapeHtml(d.description) + '</span>';
		html += '</span>';
		card.innerHTML = html;
		return card;
	}

	function load(a) {
		var url = a.getAttribute('href');
		if (seen[url]) return;
		if (Object.keys(seen).length >= MAX) return;
		seen[url] = 1;

		if (cache[url]) {
			var cd = cache[url];
			if (a.parentNode) a.parentNode.replaceChild(makeCard(cd), a);
			return;
		}

		fetch('?linkpreview.htm&url=' + encodeURIComponent(url), {
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest' }
		}).then(function (r) {
			if (!r.ok) throw 0;
			return r.json();
		}).then(function (res) {
			if (!res || String(res.code) !== '0' || !res.message) return;
			var d = res.message;
			if (!d || (!d.title && !d.image)) return;
			cache[url] = d;
			var card = makeCard(d);
			if (a.parentNode) a.parentNode.replaceChild(card, a);
		}).catch(function () {});
	}

	function observe(links) {
		if ('IntersectionObserver' in window) {
			if (io) { io.disconnect(); io = null; }
			io = new IntersectionObserver(function (entries) {
				A.each(entries, function (en) {
					if (!en.isIntersecting) return;
					io.unobserve(en.target);
					load(en.target);
				});
			}, { rootMargin: '200px' });
			A.each(links, function (a) { io.observe(a); });
		} else {
			A.each(links.slice(0, MAX), function (a) { load(a); });
		}
	}

	A.island('link-preview', {
		mount: function (root) {
			if (!A.config.linkPreview) return;
			seen = {};
			var links = [];
			A.each(A.$$('.message a[href]', root), function (a) {
				if (links.length >= MAX) return;
				if (a.closest && a.closest('pre, code')) return;
				if (a.getAttribute('data-rsn-lp')) return;
				if (!bareUrl(a)) return;
				a.setAttribute('data-rsn-lp', '1');
				links.push(a);
			});
			if (links.length) observe(links);
		}
	});
})(window.Resonance);

/* ---- islands/player.js ---- */
/* Resonance · island: themed audio player (play/pause, exclusive playback) */
(function (A) {
	'use strict';

	function esc(s) {
		return String(s).replace(/[&<>"]/g, function (c) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c];
		});
	}

	function others(cur) {
		A.each(document.querySelectorAll('.rsn-player audio, .message audio'), function (a) {
			if (a !== cur && !a.paused) a.pause();
		});
	}

	A.island('player', {
		mount: function (root) {
			A.each(A.$$('.message audio', root), function (el) {
				if (el.getAttribute('data-rsn-player')) return;
				el.setAttribute('data-rsn-player', '1');
				if (!el.getAttribute('preload')) el.setAttribute('preload', 'metadata');

				var title = el.getAttribute('data-title') || el.getAttribute('title') || '';
				if (!title) {
					var s = el.getAttribute('src') || '';
					if (s) title = s.split('/').pop().replace(/\.[a-z0-9]+$/i, '');
				}

				var wrap = A.el('div', 'rsn-player');
				wrap.innerHTML =
					'<button type="button" class="rsn-player-toggle" aria-label="播放">'
					+ '<i class="icon-play" aria-hidden="true"></i>'
					+ '<span class="rsn-player-bars" aria-hidden="true"><i></i><i></i><i></i><i></i></span>'
					+ '</button>'
					+ '<span class="rsn-player-body"><span class="rsn-player-title">' + esc(title || '音频') + '</span></span>';
				el.parentNode.insertBefore(wrap, el);
				wrap.querySelector('.rsn-player-body').appendChild(el);

				var toggle = wrap.querySelector('.rsn-player-toggle');
				var icon = toggle.querySelector('.icon-play, .icon-pause');

				A.on(toggle, 'click', function () {
					if (el.paused) { others(el); var p = el.play(); if (p && p.catch) p.catch(function () {}); }
					else el.pause();
				});
				A.on(el, 'play', function () { others(el); wrap.classList.add('is-playing'); if (icon) icon.className = 'icon-pause'; });
				A.on(el, 'pause', function () { wrap.classList.remove('is-playing'); if (icon) icon.className = 'icon-play'; });
				A.on(el, 'ended', function () { wrap.classList.remove('is-playing'); if (icon) icon.className = 'icon-play'; });
			});
		}
	});
})(window.Resonance);

/* ---- islands/progress.js ---- */
/* Resonance · island: reading progress bar (thread pages) */
(function (A) {
	'use strict';

	A.island('progress', {
		mount: function (root) {
			if (!A.config.readingProgress) return;
			var existing = A.$('#rsn-progress');
			var isReading = A.$('.card-thread') || A.$('.card-postlist');
			if (!isReading) { if (existing) existing.style.display = 'none'; return; }
			if (existing) { existing.style.display = ''; update(); return; } // handler persists

			var bar = A.el('div', '', '<span></span>');
			bar.id = 'rsn-progress';
			bar.setAttribute('aria-hidden', 'true');
			document.body.appendChild(bar);
			var fill = bar.querySelector('span');
			var ticking = false;

			function update() {
				var doc = document.documentElement;
				var max = doc.scrollHeight - doc.clientHeight;
				var y = window.scrollY || doc.scrollTop || 0;
				var p = max > 0 ? y / max : 0;
				p = p < 0 ? 0 : (p > 1 ? 1 : p);
				fill.style.transform = 'scaleX(' + p + ')';
				bar.classList.toggle('is-active', p > 0.005 && p < 0.995);
			}
			A.on(window, 'scroll', function () {
				if (ticking) return;
				ticking = true;
				requestAnimationFrame(function () { update(); ticking = false; });
			}, { passive: true });
			A.on(window, 'resize', update);
			update();
		}
	});
})(window.Resonance);

/* ---- islands/quick-reply.js ---- */
/* Resonance · island: quick reply — 新楼层重新挂载主题岛 + 高亮 + 楼层锚点 */
(function (A) {
	'use strict';

	var mo = null;

	function enhance(li) {
		if (!li || li.nodeType !== 1 || !li.classList || !li.classList.contains('post')) return;
		// 让图片懒加载 / 灯箱 / 代码复制 / 外链等作用于新回复
		A.remount(li);
		// 有新回复后，丢弃即时导航对该页的缓存，避免返回时看到旧楼层
		if (A.nav && A.nav.invalidate) A.nav.invalidate(location.href);
		if (window.MyNotice && window.MyNotice.success) window.MyNotice.success('回复成功');
		li.classList.add('rsn-post-new');
		setTimeout(function () { li.classList.remove('rsn-post-new'); }, 2200);
		try { li.scrollIntoView({ behavior: A.reduceMotion() ? 'auto' : 'smooth', block: 'center' }); } catch (e) {}
	}

	function anchorIds(root) {
		A.each(A.$$('.postlist li[data-pid]', root || document), function (li) {
			var pid = li.getAttribute('data-pid');
			if (pid && !li.id) li.id = 'pid-' + pid;
		});
	}

	A.island('quick-reply', {
		mount: function (root) {
			var list = A.$('.postlist');
			if (!list) return;
			anchorIds(root || document);
			if (list.getAttribute('data-rsn-qr')) return;
			list.setAttribute('data-rsn-qr', '1');
			if (window.MutationObserver) {
				if (mo) mo.disconnect();
				mo = new MutationObserver(function (muts) {
					A.each(muts, function (m) {
						A.each(m.addedNodes, function (n) {
							if (n && n.nodeType === 1 && n.classList && n.classList.contains('post')) enhance(n);
						});
					});
				});
				mo.observe(list, { childList: true });
			}
		}
	});
})(window.Resonance);

/* ---- islands/reading.js ---- */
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

/* ---- islands/share.js ---- */
/* Resonance · island: share button + toast */
(function (A) {
	'use strict';

	function toast(msg) {
		var el = document.getElementById('rsn-toast');
		if (!el) { el = A.el('div', 'rsn-toast'); el.id = 'rsn-toast'; document.body.appendChild(el); }
		el.textContent = msg;
		el.classList.add('show');
		clearTimeout(el._rsnT);
		el._rsnT = setTimeout(function () { el.classList.remove('show'); }, 2200);
	}

	function copyText(text) {
		if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			try {
				var ta = document.createElement('textarea');
				ta.value = text;
				ta.setAttribute('readonly', '');
				ta.style.cssText = 'position:fixed;top:-1000px;left:-1000px;opacity:0';
				document.body.appendChild(ta);
				ta.select();
				ta.setSelectionRange(0, text.length);
				var ok = document.execCommand('copy');
				document.body.removeChild(ta);
				ok ? resolve() : reject(new Error('copy_failed'));
			} catch (e) { reject(e); }
		});
	}

	function isMobile() {
		return /android|iphone|ipad|ipod|mobile|harmonyos/i.test(navigator.userAgent || '');
	}

	A.island('share', {
		mount: function (root) {
			A.each(A.$$('[data-rsn-share]', root), function (btn) {
				if (btn.getAttribute('data-rsn-bound')) return;
				btn.setAttribute('data-rsn-bound', '1');
				A.on(btn, 'click', function (e) {
					e.preventDefault();
					var url = location.href.split('#')[0];
					var title = (document.title || '').split('-')[0].trim();
					var payload = title ? (title + '\n' + url) : url;

					// 移动端优先系统分享
					if (isMobile() && navigator.share) {
						navigator.share({ title: title, text: title, url: url }).catch(function (err) {
							if (err && err.name === 'AbortError') return; // 用户取消
							copyText(payload).then(function () { toast('链接已复制，去粘贴分享吧'); }, function () { toast('请手动复制链接'); window.prompt('复制链接', url); });
						});
						return;
					}
					// 桌面端：复制链接 + 提示
					copyText(payload).then(function () {
						toast('链接已复制，去粘贴分享吧');
					}, function () {
						toast('复制失败，请手动复制');
						window.prompt('复制链接', url);
					});
				});
			});
		}
	});
})(window.Resonance);

/* ---- islands/thread-tools.js ---- */
/* Resonance · island: thread tools (只看楼主 / 楼层排序 / 提及 / 引用定位) */
(function (A) {
	'use strict';

	function tid() { return (location.search.match(/thread-(\d+)/) || [])[1] || ''; }
	function storeKey() { return 'rsn_tt_' + tid(); }
	function getState() { try { return JSON.parse(A.store.get(storeKey()) || '{}') || {}; } catch (e) { return {}; } }
	function setState(st) { A.store.set(storeKey(), JSON.stringify(st)); }
	function list() { return A.$('.postlist'); }
	function replies() { return Array.prototype.slice.call(A.$$('.postlist > li.post:not(.newpost)')); }

	function markOP(root) {
		A.each(A.$$('.postlist > li.post', root || document), function (li) {
			li.classList.toggle('post-op', !!li.querySelector('.rsn-op-badge'));
		});
	}

	function applyOnlyOp(on) {
		var l = list(); if (!l) return;
		l.classList.toggle('rsn-only-op', on);
		A.each(A.$$('[data-rsn-only-op]'), function (b) {
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
			b.classList.toggle('is-active', on);
		});
	}

	function applyOrder(desc) {
		var l = list(); if (!l) return;
		var wasDesc = l.classList.contains('rsn-order-desc');
		l.classList.toggle('rsn-order-desc', desc);
		// 仅在方向变化时反序；否则反复切换会导致无法回到正序
		if (desc !== wasDesc) {
			var items = replies();
			items.reverse();
			var anchor = A.$('.postlist > li.newpost');
			A.each(items, function (li) { if (anchor) l.insertBefore(li, anchor); else l.appendChild(li); });
		}
		A.each(A.$$('[data-rsn-order]'), function (b) {
			b.setAttribute('aria-pressed', desc ? 'true' : 'false');
			b.classList.toggle('is-active', desc);
			var lab = b.querySelector('[data-order-label]');
			if (lab) lab.textContent = desc ? '正序' : '倒序';
		});
	}

	function insertMention(name) {
		var ta = A.$('#message');
		var form = A.$('#quick_reply_form');
		if (!ta) { if (tid()) location.href = '?post-create-' + tid() + '.htm'; return; }
		var txt = '@' + name + ' ';
		var s = ta.selectionStart || ta.value.length, e = ta.selectionEnd || s, v = ta.value;
		ta.value = v.slice(0, s) + txt + v.slice(e);
		try { ta.setSelectionRange(s + txt.length, s + txt.length); } catch (err) {}
		ta.focus();
		try { ta.dispatchEvent(new Event('input', { bubbles: true })); } catch (err) {}
		if (form) { try { form.scrollIntoView({ behavior: A.reduceMotion() ? 'auto' : 'smooth', block: 'center' }); } catch (err) {} }
	}

	A.island('thread-tools', {
		mount: function (root) {
			var l = list(); if (!l) return;
			markOP(root);

			if (!l.getAttribute('data-tt-init')) {
				l.setAttribute('data-tt-init', '1');
				var st = getState();
				if (st.onlyOp) applyOnlyOp(true);
				if (st.desc) applyOrder(true);
			}

			if (A._ttWired) return;
			A._ttWired = true;

			A.on(document, 'click', function (e) {
				var t = e.target;
				if (!t || !t.closest) return;
				var only = t.closest('[data-rsn-only-op]');
				var order = t.closest('[data-rsn-order]');
				var mention = t.closest('.post_mention');
				var quote = t.closest('.post_reply');

				if (only) {
					e.preventDefault();
					var on = !list().classList.contains('rsn-only-op');
					applyOnlyOp(on); var st1 = getState(); st1.onlyOp = on; setState(st1);
					return;
				}
				if (order) {
					e.preventDefault();
					var desc = !list().classList.contains('rsn-order-desc');
					applyOrder(desc); var st2 = getState(); st2.desc = desc; setState(st2);
					return;
				}
				if (mention) {
					e.preventDefault();
					insertMention(mention.getAttribute('data-username') || '');
					return;
				}
				if (quote) {
					// 引用：滚动到快捷回复并聚焦（核心已切换 quotepid）
					setTimeout(function () {
						var ta = A.$('#message');
						if (ta) {
							try { ta.scrollIntoView({ behavior: A.reduceMotion() ? 'auto' : 'smooth', block: 'center' }); } catch (err) {}
							ta.focus();
						}
					}, 60);
				}
			});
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
