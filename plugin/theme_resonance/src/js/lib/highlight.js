/* Resonance · lib: minimal, dependency-free syntax highlighter
   --------------------------------------------------------------------------
   Tokenises source text into escaped HTML spans. Supports a small, curated set
   of languages. Designed to be unit-testable (CommonJS export) and tiny. */
(function (root) {
	'use strict';

	var KW = {
		js: 'var let const function return if else for while do switch case break continue new class extends super this typeof instanceof in of null undefined true false async await try catch finally throw import export from default yield static get set delete void',
		ts: 'var let const function return if else for while do switch case break continue new interface type enum implements public private protected readonly declare namespace extends super this typeof instanceof in of null undefined true false async await try catch finally throw import export from default yield static get set delete void',
		php: 'function return if else elseif for foreach while do switch case break continue class extends implements public private protected static new echo print namespace use as try catch finally throw global array true false null match fn isset unset empty list',
		python: 'def return if elif else for while break continue class import from as try except finally raise with lambda None True False and or not in is pass global nonlocal yield async await self',
		sql: 'select from where insert into update delete join left right inner outer on group by order having limit offset values create table alter drop add column and or not null as distinct set union all exists between like in is',
		bash: 'if then else elif fi for do done while case esac function return echo export local cd source alias unset set read',
		go: 'func package import return if else for range switch case break continue type struct interface map chan go defer select var const nil true false',
		java: 'public private protected class interface extends implements static final void int long double float boolean char String if else for while switch case break continue new return import package try catch finally throw throws this super null true false',
		json: 'true false null',
		css: ''
	};

	var CMT = {
		js: ['//', '/*'], ts: ['//', '/*'], php: ['//', '/*', '#'], css: ['/*'],
		go: ['//', '/*'], java: ['//', '/*'], c: ['//', '/*'], cpp: ['//', '/*'],
		python: ['#'], bash: ['#'], yaml: ['#'], sql: ['--', '/*'], html: ['<!--'], xml: ['<!--'], json: []
	};

	var NEVER = '((?!x)x)';

	function esc(s) {
		return s.replace(/[&<>]/g, function (c) { return c === '&' ? '&amp;' : (c === '<' ? '&lt;' : '&gt;'); });
	}

	function commentRe(lang) {
		var c = CMT[lang] || [];
		var parts = [];
		c.forEach(function (x) {
			if (x === '//') parts.push('\\/\\/[^\\n]*');
			else if (x === '/*') parts.push('\\/\\*[\\s\\S]*?\\*\\/');
			else if (x === '#') parts.push('#[^\\n]*');
			else if (x === '--') parts.push('--[^\\n]*');
			else if (x === '<!--') parts.push('<!--[\\s\\S]*?-->');
		});
		return parts.length ? '(' + parts.join('|') + ')' : NEVER;
	}

	// Lookbehind-free keyword pattern (broad engine support).
	function makeKeywordRe(lang) {
		var list = (KW[lang] || '').trim();
		if (!list) return NEVER;
		var words = list.split(/\s+/).map(function (w) { return w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); });
		return '(' + '\\b(?:' + words.join('|') + ')\\b' + ')';
	}

	function build(lang) {
		var quote = (lang === 'js' || lang === 'ts') ? '`(?:\\\\.|[^`\\\\])*`' : NEVER;
		var varRe = (lang === 'php' || lang === 'bash') ? '(\\$\\w+|\\$\\{[^}]+\\})'
			: (lang === 'python' ? '(@\\w+)' : NEVER);
		// groups: 1 comment · 2 string · 3 number · 4 variable · 5 keyword · 6 function
		return new RegExp([
			commentRe(lang),
			"('(?:\\\\.|[^'\\\\])*'|\"(?:\\\\.|[^\"\\\\])*\"|" + quote + ')',
			'(\\b\\d+(?:\\.\\d+)?\\b)',
			varRe,
			makeKeywordRe(lang),
			'(\\b[A-Za-z_]\\w*(?=\\s*\\())'
		].join('|'), (lang === 'sql') ? 'gi' : 'g');
	}

	function highlight(code, lang) {
		lang = (lang || '').toLowerCase();
		if (lang === 'javascript' || lang === 'node') lang = 'js';
		if (lang === 'typescript') lang = 'ts';
		if (lang === 'py') lang = 'python';
		if (lang === 'sh' || lang === 'shell' || lang === 'zsh') lang = 'bash';
		if (lang === 'yml') lang = 'yaml';
		if (lang === 'htm') lang = 'html';
		if (!KW[lang]) return null;

		if (code.length > 60000) return null; // guard against jank
		var re = build(lang);
		var out = '', last = 0, m, guard = 0;
		while ((m = re.exec(code)) !== null) {
			if (guard++ > 20000) break;
			if (m.index > last) out += esc(code.slice(last, m.index));
			var cls = m[1] ? 'tok-comment' : m[2] ? 'tok-string' : m[3] ? 'tok-number'
				: m[4] ? 'tok-var' : m[5] ? 'tok-keyword' : 'tok-func';
			out += '<span class="' + cls + '">' + esc(m[0]) + '</span>';
			last = m.index + m[0].length;
			if (m[0] === '') re.lastIndex++;
		}
		if (last < code.length) out += esc(code.slice(last));
		return out;
	}

	if (typeof module !== 'undefined' && module.exports) module.exports = { highlight: highlight };
	if (root && root.Resonance) root.Resonance.highlight = highlight;
})(typeof window !== 'undefined' ? window : null);
