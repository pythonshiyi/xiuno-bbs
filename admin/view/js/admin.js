/*!
 * Xiuno BBS 后台交互 (admin.js)
 * - 移动端侧边栏开合
 * - 危险操作使用 BS5 原生模态确认（渐进增强，原生 confirm 兜底）
 */
(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		var shell = document.getElementById('adminShell');
		var burger = document.getElementById('adminBurger');
		var backdrop = document.getElementById('adminBackdrop');

		if (shell && burger) {
			burger.addEventListener('click', function () { shell.classList.toggle('sidebar-open'); });
		}
		if (shell && backdrop) {
			backdrop.addEventListener('click', function () { shell.classList.remove('sidebar-open'); });
		}
		// 移动端点击菜单项后收起
		if (shell) {
			shell.querySelectorAll('.admin-menu-item, .admin-submenu a').forEach(function (a) {
				a.addEventListener('click', function () {
					if (window.matchMedia && window.matchMedia('(max-width: 991.98px)').matches) {
						shell.classList.remove('sidebar-open');
					}
				});
			});
		}
	});
})();
