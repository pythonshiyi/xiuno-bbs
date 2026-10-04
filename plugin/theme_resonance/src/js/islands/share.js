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
