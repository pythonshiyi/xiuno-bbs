/* XnTinymce Markdown + 舒适发帖 v2.1
 * - 富文本(TinyMCE) / Markdown 双模式 + 实时预览
 * - 统一草稿（富文本 / Markdown / 快速回复），防误关丢失
 * - Markdown 工具栏、快捷键、粘贴 HTML→MD、图片粘贴/拖拽上传、滚动同步
 * - 移动端「编辑 / 预览」切换、编辑器暗色联动
 * - 依赖按需懒加载：marked / turndown(+gfm) / Prism
 */
(function () {
	'use strict';

	var BASE = 'plugin/xn_tinymce/js/';
	var libsLoading = false;
	var libsCallbacks = [];

	/* ============================ 基础工具 ============================ */

	function trim(s) { return String(s == null ? '' : s).replace(/^\s+|\s+$/g, ''); }

	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function debounce(fn, wait) {
		var t;
		return function () {
			var ctx = this, args = arguments;
			clearTimeout(t);
			t = setTimeout(function () { fn.apply(ctx, args); }, wait);
		};
	}

	function toast(type, msg) {
		if (window.MyNotice && typeof window.MyNotice[type] === 'function') return window.MyNotice[type](msg);
		if (type === 'error') { try { alert(msg); } catch (e) {} }
	}

	function loadLibs(cb) {
		var need = [];
		if (!window.marked) need.push(BASE + 'marked.min.js');
		if (!window.TurndownService) need.push(BASE + 'turndown.min.js');
		if (!window.turndownPluginGfm) need.push(BASE + 'turndown-plugin-gfm.min.js');
		if (!window.Prism) {
			need.push('plugin/xn_tinymce/prism/prism.js');
			window.$ && window.$.require_css && window.$.require_css('plugin/xn_tinymce/prism/prism.css');
		}
		if (!need.length) { cb && cb(); return; }

		libsCallbacks.push(cb);
		if (libsLoading) return;
		libsLoading = true;

		var done = function () {
			libsLoading = false;
			var cbs = libsCallbacks;
			libsCallbacks = [];
			for (var i = 0; i < cbs.length; i++) { try { cbs[i] && cbs[i](); } catch (e) {} }
		};

		if (window.$.require) {
			var args = need.slice();
			args.push(done);
			window.$.require.apply(window.$, args);
		} else {
			var remaining = need.length;
			for (var j = 0; j < need.length; j++) {
				(function (src) {
					var s = document.createElement('script');
					s.src = src;
					s.onload = s.onerror = function () { if (--remaining <= 0) done(); };
					document.head.appendChild(s);
				})(need[j]);
			}
		}
	}

	/* ============================ Markdown 渲染 ============================ */

	function renderMarkdown(md, $preview) {
		if (!$preview || !$preview.length) return;
		if (!window.marked) { $preview.text(md); return; }
		var html;
		try {
			html = window.marked.parse(md || '', { breaks: true, gfm: true });
		} catch (e) {
			html = escapeHtml(md).replace(/\n/g, '<br>');
		}
		html = html.replace(/<input[^>]*type=["']?checkbox["']?[^>]*>/gi, function (tag) {
			return /checked/i.test(tag) ? '<span class="md-taskbox">&#9745;</span>' : '<span class="md-taskbox">&#9744;</span>';
		});
		$preview.html(html);
		if (window.Prism && window.Prism.highlightAllUnder) {
			try { window.Prism.highlightAllUnder($preview[0]); } catch (e) {}
		}
	}

	function html2md(html) {
		if (!window.TurndownService) return '';
		try {
			var td = new window.TurndownService({
				headingStyle: 'atx', hr: '---', bulletListMarker: '-',
				codeBlockStyle: 'fenced', emDelimiter: '*'
			});
			if (window.turndownPluginGfm && window.turndownPluginGfm.gfm) td.use(window.turndownPluginGfm.gfm);
			return td.turndown(html || '');
		} catch (e) { return ''; }
	}

	/* ============================ 图片上传 ============================ */

	function uploadOne(file, cb) {
		if (!window.xn || !xn.upload_file) { toast('error', '上传组件未就绪'); cb(null); return; }
		xn.upload_file(file, xn.url('attach-create'), { is_image: 1 }, function (code, json) {
			if (code == 0 && json && json.url) { cb(json.url, json); }
			else { toast('error', '图片上传失败：' + ((json && json.message) || json || '未知错误')); cb(null); }
		});
	}

	function uploadImage(file, cb) { uploadOne(file, cb); }

	function handleImageFiles(files, ta, onChange) {
		if (!files || !files.length) return;
		var list = [];
		for (var i = 0; i < files.length; i++) { if (/^image\//.test(files[i].type)) list.push(files[i]); }
		if (!list.length) return;
		toast('info', '正在上传 ' + list.length + ' 张图片...');
		var n = 0, ok = 0;
		function next() {
			if (n >= list.length) {
				toast(ok ? 'success' : 'error', ok ? '已插入 ' + ok + ' 张图片' : '图片上传失败');
				return;
			}
			var f = list[n++];
			uploadOne(f, function (url) {
				if (url) {
					ok++;
					var alt = f.name ? f.name.replace(/\.[^.]+$/, '') : 'image';
					insertAtCursor(ta, '![' + alt + '](' + url + ')\n', onChange);
				}
				next();
			});
		}
		next();
	}

	/* ============================ 文本插入 ============================ */

	function insertAtCursor(ta, text, onChange) {
		var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
		ta.value = v.slice(0, s) + text + v.slice(e);
		var pos = s + text.length;
		try { ta.selectionStart = ta.selectionEnd = pos; } catch (err) {}
		onChange && onChange();
	}

	function wrapSelection(ta, before, after, placeholder, onChange) {
		var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
		var sel = v.slice(s, e) || placeholder || '';
		var text = before + sel + after;
		ta.value = v.slice(0, s) + text + v.slice(e);
		try { ta.selectionStart = s + before.length; ta.selectionEnd = s + before.length + sel.length; } catch (err) {}
		onChange && onChange();
	}

	function togglePrefix(ta, prefix, onChange) {
		var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
		var start = v.lastIndexOf('\n', s - 1) + 1;
		var end = v.indexOf('\n', e); if (end === -1) end = v.length;
		var lines = v.slice(start, end).split('\n');
		var allHave = lines.length > 0 && lines.every(function (l) { return l.indexOf(prefix) === 0; });
		var out = lines.map(function (l) {
			if (allHave) return l.slice(prefix.length);
			return prefix + l.replace(/^\s*/, '');
		}).join('\n');
		ta.value = v.slice(0, start) + out + v.slice(end);
		onChange && onChange();
	}

	function toggleOrdered(ta, onChange) {
		var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
		var start = v.lastIndexOf('\n', s - 1) + 1;
		var end = v.indexOf('\n', e); if (end === -1) end = v.length;
		var lines = v.slice(start, end).split('\n');
		var re = /^\s*\d+\.\s/;
		var allHave = lines.length > 0 && lines.every(function (l) { return re.test(l); });
		var out = lines.map(function (l, i) {
			if (allHave) return l.replace(re, '');
			return (i + 1) + '. ' + l.replace(/^\s*/, '');
		}).join('\n');
		ta.value = v.slice(0, start) + out + v.slice(end);
		onChange && onChange();
	}

	function insertBlock(ta, text, onChange) {
		var s = ta.selectionStart, v = ta.value;
		var pre = (s > 0 && v.charAt(s - 1) !== '\n') ? '\n' : '';
		insertAtCursor(ta, pre + text + '\n', onChange);
	}

	function applyMdAction(action, ta, onChange) {
		if (!ta) return;
		switch (action) {
			case 'h1': togglePrefix(ta, '# ', onChange); break;
			case 'h2': togglePrefix(ta, '## ', onChange); break;
			case 'h3': togglePrefix(ta, '### ', onChange); break;
			case 'bold': wrapSelection(ta, '**', '**', '加粗文字', onChange); break;
			case 'italic': wrapSelection(ta, '*', '*', '斜体文字', onChange); break;
			case 'strike': wrapSelection(ta, '~~', '~~', '删除线', onChange); break;
			case 'code': wrapSelection(ta, '`', '`', '代码', onChange); break;
			case 'quote': togglePrefix(ta, '> ', onChange); break;
			case 'ul': togglePrefix(ta, '- ', onChange); break;
			case 'ol': toggleOrdered(ta, onChange); break;
			case 'task': togglePrefix(ta, '- [ ] ', onChange); break;
			case 'codeblock': wrapSelection(ta, '\n```\n', '\n```\n', '代码', onChange); break;
			case 'link': wrapSelection(ta, '[', '](https://)', '链接文字', onChange); break;
			case 'table': insertBlock(ta, '| 列1 | 列2 |\n| --- | --- |\n| 内容 | 内容 |', onChange); break;
			case 'hr': insertBlock(ta, '---', onChange); break;
			case 'image':
				var input = document.createElement('input');
				input.type = 'file'; input.accept = 'image/*'; input.multiple = true; input.style.display = 'none';
				document.body.appendChild(input);
				input.addEventListener('change', function () { handleImageFiles(this.files, ta, onChange); input.parentNode && input.parentNode.removeChild(input); });
				input.click();
				break;
		}
	}

	function bindToolbar($root, getTa, onChange) {
		$root.on('click', '[data-md-action]', function (e) {
			e.preventDefault();
			applyMdAction(window.$(this).attr('data-md-action'), getTa(), onChange);
		});
	}

	/* ============================ 草稿 ============================ */

	var DRAFT_TTL = 7 * 86400000; // 草稿保留 7 天
	var DRAFT_MAX = 15;           // 最多保留 15 份草稿

	var Draft = {
		prefix: 'xn_edraft:',
		keyFor: function (action) { return this.prefix + action; },
		save: function (action, data) {
			try { localStorage.setItem(this.keyFor(action), JSON.stringify(data)); this.prune(); } catch (e) {}
		},
		load: function (action) {
			try {
				var s = localStorage.getItem(this.keyFor(action));
				var d = s ? JSON.parse(s) : null;
				if (d && d.time && (Date.now() - d.time) > DRAFT_TTL) { this.clear(action); return null; }
				return d;
			} catch (e) { return null; }
		},
		clear: function (action) { try { localStorage.removeItem(this.keyFor(action)); } catch (e) {} },
		prune: function () {
			try {
				var keys = [];
				for (var i = 0; i < localStorage.length; i++) {
					var k = localStorage.key(i);
					if (k && k.indexOf(this.prefix) === 0) {
						var t = 0;
						try { t = JSON.parse(localStorage.getItem(k)).time || 0; } catch (e) {}
						keys.push({ k: k, t: t });
					}
				}
				if (keys.length <= DRAFT_MAX) return;
				keys.sort(function (a, b) { return a.t - b.t; });
				for (var j = 0; j < keys.length - DRAFT_MAX; j++) localStorage.removeItem(keys[j].k);
			} catch (e) {}
		}
	};

	function draftBanner(text, onRestore, onDiscard) {
		var $b = window.$('<div class="md-draft-banner"><span class="md-draft-text"></span>' +
			'<button type="button" class="btn btn-sm btn-primary md-draft-restore">恢复</button>' +
			'<button type="button" class="btn btn-sm btn-outline-secondary md-draft-discard">忽略</button></div>');
		$b.find('.md-draft-text').text(text);
		$b.find('.md-draft-restore').on('click', function () { onRestore(); $b.remove(); });
		$b.find('.md-draft-discard').on('click', function () { onDiscard(); $b.remove(); });
		return $b;
	}

	function fmtTime(ts) {
		try {
			var d = new Date(ts);
			var p = function (n) { return (n < 10 ? '0' : '') + n; };
			return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
		} catch (e) { return ''; }
	}

	/* ============================ 主题联动 ============================ */

	function applyEditorTheme() {
		var dark = document.documentElement.getAttribute('data-theme') === 'dark';
		if (window.tinymce && window.tinymce.editors) {
			for (var i = 0; i < window.tinymce.editors.length; i++) {
				try {
					var b = window.tinymce.editors[i].getBody();
					if (b) b.classList.toggle('md-dark', dark);
				} catch (e) {}
			}
		}
	}
	if (window.MutationObserver) {
		new MutationObserver(applyEditorTheme).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
	}

	/* ============================ 帖子编辑器 ============================ */

	function initFullEditor() {
		var el = document.getElementById('md_editor');
		if (!el) return false;
		var $root = window.$(el);
		var $form = $root.closest('form');
		var action = $form.attr('action') || location.href;
		var $mdText = $root.find('#message_md');
		var $preview = $root.find('#md_preview');
		var $panes = $root.find('.md-panes');
		var $buttons = $root.find('[data-md-mode]');
		var initial = $root.attr('data-init') || 'rich';
		var currentMode = initial;
		var submitted = false;
		var initialRich = '';
		var initialMd = $mdText.val() || '';
		var mdDirty = false, richDirty = false;

		function tox() { return window.$('.tox-tinymce'); }

		function render() { renderMarkdown($mdText.val(), $preview); }
		var renderDebounced = debounce(render, 120);

		var lastSig = '';
		function saveDraft() {
			if (submitted) return;
			var rich = '';
			try { if (window.tinymce && window.tinymce.activeEditor) rich = window.tinymce.activeEditor.getContent(); } catch (e) {}
			var sig = currentMode + '|' + rich + '|' + $mdText.val();
			if (sig === lastSig) return;
			lastSig = sig;
			Draft.save(action, { mode: currentMode, rich: rich, md: $mdText.val(), time: Date.now() });
		}

		function applyMode(mode) {
			currentMode = mode;
			if (mode === 'md') {
				loadLibs(function () {
					if (window.tinymce && window.tinymce.activeEditor) {
						var html = window.tinymce.activeEditor.getContent();
						// 富文本有改动、或 Markdown 为空时，用富文本内容覆盖 Markdown，避免切换丢内容
						if (trim(html) && (trim($mdText.val()) === '' || richDirty)) {
							$mdText.val(html2md(html));
						}
					}
					richDirty = false;
					render();
					saveDraftDebounced();
				});
				tox().hide();
				$panes.show();
				$mdText.prop('disabled', false);
				setFormMode($form, 'md');
				try { $mdText.trigger('focus'); } catch (e) {}
			} else {
				// 切回富文本：Markdown 有改动、或富文本为空时同步过去，避免丢内容
				if (window.marked && window.tinymce && window.tinymce.activeEditor) {
					var mdv = $mdText.val();
					if (trim(mdv) && (trim(window.tinymce.activeEditor.getContent()) === '' || mdDirty)) {
						try {
							var h = window.marked.parse(mdv, { breaks: true, gfm: true });
							h = h.replace(/<input[^>]*type=["']?checkbox["']?[^>]*>/gi, function (tag) {
								return /checked/i.test(tag) ? '<span class="md-taskbox">&#9745;</span>' : '<span class="md-taskbox">&#9744;</span>';
							});
							window.tinymce.activeEditor.setContent(h);
						} catch (e) {}
					}
				}
				mdDirty = false;
				tox().show();
				$panes.hide();
				$mdText.prop('disabled', true);
				setFormMode($form, 'rich');
				saveDraftDebounced();
			}
			$buttons.removeClass('active').filter('[data-md-mode="' + mode + '"]').addClass('active');
		}

		function setFormMode($f, mode) {
			if (mode === 'md') { $f.find('#editor_mode').val('md'); $f.find('[name="doctype"]').val(2); }
			else { $f.find('#editor_mode').val('rich'); $f.find('[name="doctype"]').val(0); }
		}

		$buttons.on('click', function () { applyMode(window.$(this).attr('data-md-mode')); });

		// 工具栏
		bindToolbar($root, function () { return $mdText[0]; }, renderDebounced);

		// 输入 / 滚动 / 粘贴 / 拖拽
		$mdText.on('input', function () { mdDirty = true; renderDebounced(); saveDraftDebounced(); });
		$mdText.on('scroll', function () {
			var ta = this, pv = $preview[0];
			if (!pv) return;
			var r = (ta.scrollHeight - ta.clientHeight) > 0 ? ta.scrollTop / (ta.scrollHeight - ta.clientHeight) : 0;
			pv.scrollTop = r * (pv.scrollHeight - pv.clientHeight);
		});
		$mdText.on('paste', function (e) {
			var ev = e.originalEvent || e, cd = ev.clipboardData;
			if (!cd) return;
			if (cd.files && cd.files.length) { e.preventDefault(); handleImageFiles(cd.files, this, renderDebounced); return; }
			var html = cd.getData && cd.getData('text/html');
			if (html && window.TurndownService) {
				e.preventDefault();
				insertAtCursor(this, html2md(html), renderDebounced);
			}
		});
		$mdText.on('dragover', function (e) { e.preventDefault(); });
		$mdText.on('drop', function (e) {
			var ev = e.originalEvent || e, dt = ev.dataTransfer;
			if (dt && dt.files && dt.files.length) { e.preventDefault(); handleImageFiles(dt.files, this, renderDebounced); }
		});

		// 快捷键
		$mdText.on('keydown', function (e) {
			var mod = e.ctrlKey || e.metaKey;
			if (mod && !e.shiftKey) {
				if (e.key === 'b' || e.key === 'B') { e.preventDefault(); applyMdAction('bold', this, renderDebounced); }
				else if (e.key === 'i' || e.key === 'I') { e.preventDefault(); applyMdAction('italic', this, renderDebounced); }
				else if (e.key === 'k' || e.key === 'K') { e.preventDefault(); applyMdAction('link', this, renderDebounced); }
			} else if (e.key === 'Tab') {
				e.preventDefault();
				insertAtCursor(this, '  ', renderDebounced);
			} else if (e.key === 'Escape') {
				// 释放焦点，避免键盘用户被困在编辑器内
				this.blur();
			}
		});

		// 移动端 编辑/预览 切换
		$root.on('click', '[data-md-tab]', function () {
			var tab = window.$(this).attr('data-md-tab');
			$root.find('[data-md-tab]').removeClass('active');
			window.$(this).addClass('active');
			$panes.toggleClass('show-preview', tab === 'preview');
		});

		// 恢复草稿（等编辑器就绪后再判断，避免误报）
		var restored = false;
		function maybeRestoreDraft() {
			if (restored) return;
			restored = true;
			var draft = Draft.load(action);
			if (draft && ((draft.md && trim(draft.md)) || (draft.rich && trim(draft.rich)))) {
				var changed = (draft.mode === 'md') ? (trim(draft.md) !== trim(initialMd)) : (trim(draft.rich) !== trim(initialRich));
				if (changed) {
					var $banner = draftBanner('发现 ' + fmtTime(draft.time) + ' 的未发布草稿，是否恢复？',
						function () {
							if (draft.mode === 'md') { $mdText.val(draft.md || ''); applyMode('md'); }
							else { try { window.tinymce.activeEditor.setContent(draft.rich || ''); } catch (e) {} applyMode('rich'); }
						},
						function () { Draft.clear(action); });
					$root.prepend($banner);
				}
			}
		}
		setTimeout(maybeRestoreDraft, 1500);

		// 富文本变化时也保存草稿
		var richAttached = false;
		var richTimer = setInterval(function () {
			if (richAttached) return;
			if (window.tinymce && window.tinymce.activeEditor) {
				richAttached = true;
				clearInterval(richTimer);
				try {
					initialRich = window.tinymce.activeEditor.getContent();
					window.tinymce.activeEditor.on('input change undo redo', function () { richDirty = true; saveDraftDebounced(); });
					window.tinymce.activeEditor.on('init', applyEditorTheme);
				} catch (e) {}
				applyEditorTheme();
				maybeRestoreDraft();
			}
		}, 300);
		setTimeout(function () { clearInterval(richTimer); }, 15000);

		// 把模式条移动到编辑器上方
		var tries = 0;
		var timer = setInterval(function () {
			var $tox = tox();
			if ($tox.length) {
				$root.find('.md-modebar').insertBefore($tox);
				if (currentMode === 'md') $tox.hide();
				clearInterval(timer);
			} else if (++tries > 40) { clearInterval(timer); }
		}, 50);

		// 定时保存
		var saveTimer = setInterval(saveDraft, 5000);
		var saveDraftDebounced = debounce(saveDraft, 1200);

		// 提交成功后清理草稿
		if (window.$) {
			window.$(document).on('ajaxComplete.mdDraft', function (e, xhr, settings) {
				try {
					if (!settings || !settings.url) return;
					if (settings.url.indexOf(action) === -1 && action.indexOf(settings.url) === -1) return;
					var r = xhr && xhr.responseText ? JSON.parse(xhr.responseText) : null;
					if (r && String(r.code) === '0') { submitted = true; Draft.clear(action); }
				} catch (err) {}
			});
		}

		window.addEventListener('beforeunload', function (e) {
			if (submitted) return;
			var content = (currentMode === 'md') ? $mdText.val() : initialRich;
			if (currentMode === 'rich' && window.tinymce && window.tinymce.activeEditor) { try { content = window.tinymce.activeEditor.getContent(); } catch (err) {} }
			var base = (currentMode === 'md') ? initialMd : initialRich;
			if (trim(content) && trim(content) !== trim(base)) { e.preventDefault(); e.returnValue = ''; return ''; }
		});

		applyMode(initial);
		return true;
	}

	/* ============================ 快速回复 ============================ */

	function initQuickReply() {
		var el = document.getElementById('md_quickreply');
		if (!el) return false;
		var $root = window.$(el);
		var $form = $root.closest('form');
		var action = $form.attr('action') || location.href;
		var $text = $form.find('textarea[name="message"]');
		var $preview = $root.find('.md-preview');
		var $body = $root.find('.md-qr-body');
		var $toggle = $root.find('.md-toggle');
		var mode = 'txt';
		var submitted = false;
		var initialTxt = $text.val() || '';

		function render() { renderMarkdown($text.val(), $preview); }
		var renderDebounced = debounce(render, 120);

		var lastSig = '';
		function saveDraft() {
			if (submitted) return;
			var sig = mode + '|' + $text.val();
			if (sig === lastSig) return;
			lastSig = sig;
			Draft.save(action, { mode: mode, txt: $text.val(), time: Date.now() });
		}
		var saveDraftDebounced = debounce(saveDraft, 1200);

		$toggle.on('click', function () {
			if (mode === 'txt') {
				loadLibs(function () { render(); });
				mode = 'md';
				setQrMode($form, 'md');
				$body.show();
				$preview.show();
				$toggle.addClass('active').text('Markdown ✓');
			} else {
				mode = 'txt';
				setQrMode($form, 'txt');
				$body.hide();
				$preview.hide();
				$toggle.removeClass('active').text('Markdown');
			}
			saveDraft();
		});

		function setQrMode($f, m) {
			if (m === 'md') { $f.find('#editor_mode').val('md'); $f.find('[name="doctype"]').val(2); }
			else { $f.find('#editor_mode').val(''); $f.find('[name="doctype"]').val(1); }
		}

		bindToolbar($root, function () { return $text[0]; }, renderDebounced);

		$text.on('input', function () { if (mode === 'md') renderDebounced(); saveDraftDebounced(); });
		$text.on('paste', function (e) {
			if (mode !== 'md') return;
			var ev = e.originalEvent || e, cd = ev.clipboardData;
			if (!cd) return;
			if (cd.files && cd.files.length) { e.preventDefault(); handleImageFiles(cd.files, this, renderDebounced); return; }
			var html = cd.getData && cd.getData('text/html');
			if (html && window.TurndownService) { e.preventDefault(); insertAtCursor(this, html2md(html), renderDebounced); }
		});
		$text.on('dragover', function (e) { if (mode === 'md') e.preventDefault(); });
		$text.on('drop', function (e) {
			if (mode !== 'md') return;
			var ev = e.originalEvent || e, dt = ev.dataTransfer;
			if (dt && dt.files && dt.files.length) { e.preventDefault(); handleImageFiles(dt.files, this, renderDebounced); }
		});

		var saveTimer = setInterval(saveDraft, 5000);

		// 恢复草稿
		var draft = Draft.load(action);
		if (draft && draft.txt && trim(draft.txt) && trim(draft.txt) !== trim(initialTxt)) {
			var $banner = draftBanner('发现 ' + fmtTime(draft.time) + ' 的未发布回复草稿，是否恢复？',
				function () {
					$text.val(draft.txt || '');
					if (draft.mode === 'md') { mode = 'txt'; $toggle.trigger('click'); }
				},
				function () { Draft.clear(action); });
			$root.prepend($banner);
		}

		if (window.$) {
			window.$(document).on('ajaxComplete.mdDraftQr', function (e, xhr, settings) {
				try {
					if (!settings || !settings.url) return;
					if (settings.url.indexOf(action) === -1 && action.indexOf(settings.url) === -1) return;
					var r = xhr && xhr.responseText ? JSON.parse(xhr.responseText) : null;
					if (r && String(r.code) === '0') { submitted = true; Draft.clear(action); }
				} catch (err) {}
			});
		}

		return true;
	}

	/* ============================ 入口 ============================ */

	function setMode(mode) {
		var $root = window.$('#md_editor');
		if ($root.length) $root.find('[data-md-mode="' + mode + '"]').trigger('click');
	}

	window.XnMd = {
		setMode: setMode,
		loadLibs: loadLibs,
		render: renderMarkdown,
		toast: toast,
		uploadImage: uploadImage,
		syncEditorTheme: applyEditorTheme
	};

	function init() {
		initFullEditor();
		initQuickReply();
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
	else init();
})();
