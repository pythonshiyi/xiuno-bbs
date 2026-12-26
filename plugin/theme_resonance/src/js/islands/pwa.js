/* Resonance · island: PWA service worker registration */
(function (A) {
	'use strict';

	A.island('pwa', {
		mount: function () {
			if (!A.config.pwa) return;
			if (!('serviceWorker' in navigator)) return;
			if (location.protocol !== 'https:') return;
			if (A._pwaWired) return;
			A._pwaWired = true;
			var reg = function () {
				try { navigator.serviceWorker.register('/sw.js').catch(function () {}); } catch (e) {}
			};
			if (document.readyState === 'complete') reg();
			else A.on(window, 'load', reg);
		}
	});
})(window.Resonance);
