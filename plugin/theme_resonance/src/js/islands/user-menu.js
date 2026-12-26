/* Resonance · island: avatar dropdown menu */
(function (A) {
	'use strict';

	A.island('user-menu', {
		mount: function (root) {
			var item = A.$('.nav-item.username', root);
			if (!item || item.getAttribute('data-rsn-menu')) return;
			var link = item.querySelector('.nav-link');
			if (!link) return;
			item.setAttribute('data-rsn-menu', '1');

			var menu = A.el('div', 'rsn-usermenu');
			menu.hidden = true;
			var html = '<a href="?my.htm"><i class="icon-user"></i> 个人中心</a>'
				+ '<a href="?my-thread.htm"><i class="icon-comment"></i> 我的帖子</a>';
			if (A.config.isAdmin) html += '<a href="admin/"><i class="icon-home"></i> 后台管理</a>';
			html += '<a href="?user-logout.htm" class="is-danger"><i class="icon-sign-out"></i> 退出登录</a>';
			menu.innerHTML = html;
			item.appendChild(menu);

			function toggle(on) {
				menu.hidden = !on;
				link.setAttribute('aria-expanded', on ? 'true' : 'false');
				link.classList.toggle('is-open', on);
			}
			A.on(link, 'click', function (e) { e.preventDefault(); toggle(menu.hidden); });
			A.on(document, 'click', function (e) { if (!menu.hidden && !item.contains(e.target)) toggle(false); });
			A.on(document, 'keydown', function (e) { if (e.key === 'Escape' && !menu.hidden) toggle(false); });
		}
	});
})(window.Resonance);
