(function () {
	'use strict';

	function currentRoute() {
		var q = (location.search || '').replace(/^\?/, '');
		var p = (location.pathname || '').replace(/^\/+/, '');
		var s = q || p;
		if (!s) return 'index';
		var m = s.match(/^([A-Za-z_][A-Za-z0-9_]*)/);
		return m ? m[1].toLowerCase() : '';
	}

	function sync() {
		var route = currentRoute();
		var nodes = document.querySelectorAll('.rsn-topnav .rsn-topnav-item, .rsn-mtabs .rsn-mtab[data-menu-routes]');
		for (var i = 0; i < nodes.length; i++) {
			var node = nodes[i];
			var routes = (node.getAttribute('data-menu-routes') || '').split(',');
			var on = routes.indexOf(route) !== -1;
			node.classList.toggle('active', on);
			var link = node.tagName === 'A' ? node : node.querySelector('a');
			if (link) {
				if (on) link.setAttribute('aria-current', 'page');
				else link.removeAttribute('aria-current');
			}
		}
	}

	window.addEventListener('rsn:navigated', sync);
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', sync);
	} else {
		sync();
	}
})();
