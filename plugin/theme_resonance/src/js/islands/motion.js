/* Resonance v6 · island: scroll reveal micro-interactions */
(function (A) {
	'use strict';

	A.island('motion', {
		mount: function (root) {
			if (!A.config.v6 || !A.config.motion) return;
			// 列表滚动渐显已收敛为「内容始终可见」：不再为长列表挂观察器 / 隐藏态，
			// 既避免低端机首屏空白或截图空白，也减少主线程与合成层开销。
			A.each(A.$$('.card-threadlist .thread', root), function (el) {
				el.setAttribute('data-rsn-reveal', '1');
			});
		}
	});
})(window.Resonance);
