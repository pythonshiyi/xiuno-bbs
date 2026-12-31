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
