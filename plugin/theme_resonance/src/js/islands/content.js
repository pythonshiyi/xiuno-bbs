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
