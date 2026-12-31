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
