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
