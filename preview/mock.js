(function () {
	'use strict';
	var root = document.documentElement;
	var saved = null;
	try { saved = localStorage.getItem('resonance_theme'); } catch (e) {}
	if (saved === 'dark' || saved === 'light') root.setAttribute('data-theme', saved);

	document.addEventListener('click', function (e) {
		var t = e.target.closest ? e.target.closest('[data-theme-toggle]') : null;
		if (t) {
			var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
			root.setAttribute('data-theme', next);
			try { localStorage.setItem('resonance_theme', next); } catch (e2) {}
			return;
		}
		var seg = e.target.closest ? e.target.closest('.seg button') : null;
		if (seg) {
			var group = seg.closest('.seg');
			[].forEach.call(group.querySelectorAll('button'), function (b) { b.classList.toggle('active', b === seg); });
		}
		var chip = e.target.closest ? e.target.closest('.chip[data-toggle]') : null;
		if (chip) chip.classList.toggle('active');
		var pill = e.target.closest ? e.target.closest('.pill-btn') : null;
		if (pill) pill.classList.toggle('on');
	});
})();
