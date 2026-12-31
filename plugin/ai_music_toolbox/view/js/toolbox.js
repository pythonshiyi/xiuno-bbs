/* AI 音乐工具箱 —— 工作台交互 v2 */
(function ($) {
	'use strict';

	var TB = window.TOOLBOX || {};
	var USERNAME = TB.username || '匿名用户';

	/* ---------------- 工具函数 ---------------- */
	function textMeta(text) {
		if (!text) return '待生成';
		var lines = text.split('\n').filter(function (l) { return $.trim(l).length; }).length;
		var chars = text.replace(/\s/g, '').length;
		return chars + ' 字 · ' + lines + ' 行';
	}
	function resultState(name, state) {
		var $empty = $('#' + name + '_empty'), $sk = $('#' + name + '_skeleton'), $res = $('#' + name + '_result');
		$empty.hide(); $sk.hide(); $res.hide();
		if (state === 'loading') $sk.show();
		else if (state === 'result') $res.show();
		else $empty.show();
	}
	function setLoading(btn, on) {
		var $b = $(btn);
		if (!$b.data('orig')) $b.data('orig', $b.html());
		$b.prop('disabled', !!on).html(on ? '<i class="icon-spinner icon-spin"></i> AI 正在创作中...' : $b.data('orig'));
	}
	function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }

	// 流式生成（SSE）：返回 Promise，逐块回调 onDelta，最终 resolve 结构化 payload
	function sseGenerate(type, postdata, onDelta) {
		var token = (typeof csrf_token !== 'undefined') ? csrf_token : '';
		var body = $.param($.extend({ action: 'generate', type: type, stream: 1, _token: token }, postdata));
		return fetch('?aimusic.htm', {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
			body: body
		}).then(function (res) {
			if (!res.ok || !res.body) throw new Error('HTTP ' + res.status);
			var reader = res.body.getReader(), dec = new TextDecoder(), buf = '', final = null;
			return new Promise(function (resolve, reject) {
				(function pump() {
					reader.read().then(function (step) {
						if (step.done) { resolve(final); return; }
						buf += dec.decode(step.value, { stream: true });
						var idx;
						while ((idx = buf.indexOf('\n\n')) >= 0) {
							var chunk = buf.slice(0, idx); buf = buf.slice(idx + 2);
							var data = '';
							chunk.split('\n').forEach(function (l) { if (l.indexOf('data:') === 0) data += l.slice(5).trim(); });
							if (!data) continue;
							var ev; try { ev = JSON.parse(data); } catch (e) { continue; }
							if (ev.error) { reject(new Error(ev.error)); return; }
							if (ev.d) onDelta && onDelta(ev.d);
							if (ev.done) final = ev;
						}
						pump();
					}, function (err) { reject(err); });
				})();
			});
		});
	}

	/* ---------------- 结果渲染 ---------------- */
	function renderBreakdown(container, breakdown) {
		var $c = $(container);
		if (!breakdown) { $c.empty(); return; }
		var html = '<div class="tb-breakdown">';
		$.each(breakdown, function (k, v) {
			if (!v) return;
			html += '<div class="tb-bd-item"><span class="k">' + esc(k) + '</span><span class="v">' + esc(v) + '</span></div>';
		});
		html += '</div>';
		$c.html(html);
	}
	function renderExtras(container, d) {
		var $c = $(container);
		if (!$c.length || !d) return;
		var html = '';
		if (d.exclude) html += '<div class="tb-bd-item"><span class="k">Exclude</span><span class="v">' + esc(d.exclude) + '</span></div>';
		if (d.bpm) html += '<div class="tb-bd-item"><span class="k">BPM</span><span class="v">' + esc(d.bpm) + '</span></div>';
		if (d.song_key) html += '<div class="tb-bd-item"><span class="k">Key</span><span class="v">' + esc(d.song_key) + '</span></div>';
		if (d.variants && d.variants.length) {
			html += '<div class="tb-bd-item"><span class="k">备选标签</span><span class="v">';
			d.variants.forEach(function (v) {
				html += '<div><span class="amt-variant">' + esc(v) + '</span><a href="javascript:void(0)" class="amt-copy-variant"><i class="icon-copy"></i></a></div>';
			});
			html += '</span></div>';
		}
		if (html) $c.append('<div class="tb-breakdown">' + html + '</div>');
	}
	function renderWorkLink(sel, d) {
		var $c = $(sel);
		if (!$c.length) return;
		if (d && d.work_id) {
			var u = d.view_url || ('?aimusic-work-' + d.work_id + '.htm');
			$c.html('<div class="tb-saved"><i class="icon-ok" style="color:var(--tb-success)"></i> 已存入我的创作 · <a href="' + u + '">查看 / 分享</a> · <a href="?my-works.htm">我的创作</a></div>');
		} else { $c.empty(); }
	}
	$(document).on('click', '.amt-copy-variant', function () {
		var t = $(this).closest('div').find('.amt-variant').text();
		if (t && navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(t);
		if (window.MyNotice) MyNotice.success('已复制备选标签');
	});

	/* 复用历史作品：自动切到对应标签并填入原提示词 */
	if (TB.reuse && TB.reuse.type) {
		var reuseMap = { lyrics: '#lyrics_form', prompts: '#prompts_form', polish: '#polish_form', song: '#song_form' };
		var reuseSel = reuseMap[TB.reuse.type];
		if (reuseSel) {
			var $ri = $(reuseSel).find('[name=prompt]');
			if ($ri.length && TB.reuse.input) $ri.val(TB.reuse.input);
			var $rt = $('.tb-switch a[href="#' + TB.reuse.type + '_tab"]');
			if ($rt.length && window.bootstrap && window.bootstrap.Tab) {
				window.bootstrap.Tab.getOrCreateInstance($rt[0]).show();
			}
		}
	}

	/* ---------------- Hash 定位 ---------------- */
	$(function () {
		var hash = window.location.hash;
		if (hash) {
			var $t = $('.tb-switch a[href="' + hash + '"]');
			if ($t.length) window.bootstrap.Tab.getOrCreateInstance($t[0]).show();
		}
	});

	/* ---------------- 快捷提示词 ---------------- */
	$(document).on('click', '.btn-use-prompt', function () {
		var content = $(this).data('content');
		var $input = $('.tab-pane.active').find('[name="prompt"]');
		if (!$input.length) { $.alert('请先选择一个功能标签页'); return; }
		var v = $input.val();
		$input.val(v ? (v + '\n' + content) : content).focus().trigger('input');
		$input.addClass('border-primary');
		setTimeout(function () { $input.removeClass('border-primary'); }, 500);
		if ($(window).width() < 768) $('html,body').animate({ scrollTop: $input.offset().top - 120 }, 400);
	});

	/* ---------------- 复制 ---------------- */
	$(document).on('click', '.btn-copy', function () {
		var $btn = $(this), $t = $($btn.data('target')), content = $t.val();
		if (!content) { $.alert('没有内容可复制'); return; }
		$t.select(); document.execCommand('copy');
		if (window.getSelection) window.getSelection().removeAllRanges();
		var orig = $btn.html();
		$btn.html('<i class="icon-ok"></i> 已复制');
		setTimeout(function () { $btn.html(orig); }, 1400);
	});

	/* ---------------- 发布 ---------------- */
	$(document).on('click', '.btn-post', function () {
		var $btn = $(this), target = $btn.data('target'), defTitle = $btn.data('title'), fid = $btn.data('fid');
		var content = $(target).val();
		if (!content) { $.alert('没有内容可发布'); return; }
		if (fid && fid > 0) $('#post_thread_form select[name="fid"]').val(fid);

		var title = '';
		content.split('\n').some(function (line) {
			line = $.trim(line);
			if (line) { title = line.replace(/[#*`]/g, '').replace(/^(Title|标题|歌名|Subject)[:：]\s*/i, '').trim(); return true; }
			return false;
		});
		if (title.length > 40) title = title.substring(0, 40) + '...';
		var subject = defTitle + (title ? (' - ' + title) : '');

		var safe = esc(content).replace(/\n/g, '<br>');
		var footer = '<br><br><hr><div class="alert alert-light border shadow-sm mt-4" style="border-left:4px solid #007bff !important;">' +
			'<h6 class="alert-heading font-weight-bold"><i class="icon-copyright"></i> 版权声明</h6>' +
			'<p class="mb-1 small">本作品由作者 <span class="text-primary font-weight-bold">' + esc(USERNAME) + '</span> 使用本站 AI 工具生成发布。</p>' +
			'<p class="mb-0 small text-muted">用户消耗积分生成的作品，其完整版权归属于生成者本人。</p></div>';

		$('#post_thread_form input[name="message"]').val(safe + footer);
		$('#post_thread_form input[name="subject"]').val(subject);
		xn.modal('#postModal','show');
	});
	$(document).on('click', '#btn_submit_post', function () {
		var fid = $('#post_thread_form select[name="fid"]').val();
		var subject = $('#post_thread_form input[name="subject"]').val();
		var message = $('#post_thread_form input[name="message"]').val();
		if (!subject) { $.alert('请输入标题'); return; }
		var $b = $(this); $b.button('loading');
		$.xpost('?aimusic.htm', { action: 'post_thread', fid: fid, subject: subject, message: message }, function (code, msg) {
			if (code == 0) { xn.modal('#postModal','hide'); $.alert('发布成功，即将跳转...'); setTimeout(function () { window.location = msg; }, 900); }
			else { $.alert(msg); $b.button('reset'); }
		});
	});

	/* ---------------- 生成：歌词 ---------------- */
	$('#lyrics_form').on('submit', function () {
		var prompt = $(this).find('[name="prompt"]').val();
		if (!prompt) return false;
		var inline = ($('#inline_tags_lyrics').is(':checked') ? 1 : 0);
		var $res = $('#lyrics_result');
		setLoading('#btn_lyrics', 1); resultState('lyrics', 'loading');
		if (TB.streamOn) {
			var acc = '';
			sseGenerate('lyrics', { prompt: prompt, inline_tags: inline }, function (d) {
				acc += d; $res.val(acc); $('#lyrics_meta').text(textMeta(acc)); resultState('lyrics', 'result');
			}).then(function (final) {
				setLoading('#btn_lyrics', 0);
				if (!final) { resultState('lyrics', 'empty'); $.alert('生成失败，请重试'); return; }
				if (final.content) $res.val(final.content);
				$('#lyrics_meta').text(textMeta(final.content || acc));
				renderWorkLink('#lyrics_worklink', final);
				resultState('lyrics', 'result');
			}).catch(function (e) {
				setLoading('#btn_lyrics', 0); resultState('lyrics', 'empty'); $.alert(e.message || '生成失败');
			});
			return false;
		}
		$.xpost('?aimusic.htm', { action: 'generate', type: 'lyrics', prompt: prompt, inline_tags: inline }, function (code, msg) {
			setLoading('#btn_lyrics', 0);
			if (code != 0) { resultState('lyrics', 'empty'); $.alert(msg); return; }
			var d = (msg && typeof msg === 'object') ? msg : { content: msg };
			$res.val(d.content || d.lyric || '');
			$('#lyrics_meta').text(textMeta(d.content || d.lyric || ''));
			renderWorkLink('#lyrics_worklink', d);
			resultState('lyrics', 'result');
		});
		return false;
	});

	/* ---------------- 生成：提示词 ---------------- */
	$('#prompts_form').on('submit', function () {
		var prompt = $(this).find('[name="prompt"]').val();
		if (!prompt) return false;
		setLoading('#btn_prompts', 1); resultState('prompts', 'loading'); $('#prompts_breakdown').empty();
		$.xpost('?aimusic.htm', { action: 'generate', type: 'prompts', prompt: prompt }, function (code, msg) {
			setLoading('#btn_prompts', 0);
			if (code != 0) { resultState('prompts', 'empty'); $.alert(msg); return; }
			var d = (msg && typeof msg === 'object') ? msg : null;
			if (!d) { try { d = JSON.parse(msg); } catch (e) { d = null; } }
			if (d && d.tags) {
				$('#prompts_result').val(d.tags);
				renderBreakdown('#prompts_breakdown', d.breakdown);
				renderExtras('#prompts_breakdown', d);
				$('#prompts_meta').text(d.tags.split(',').length + ' 个标签');
			} else {
				var txt = (d && d.content) ? d.content : msg;
				$('#prompts_result').val(txt);
				$('#prompts_meta').text(textMeta(txt));
			}
			renderWorkLink('#prompts_worklink', d);
			resultState('prompts', 'result');
		});
		return false;
	});

	/* ---------------- 生成：润色 ---------------- */
	$('#polish_form').on('submit', function () {
		var $f = $(this), prompt = $f.find('[name="prompt"]').val();
		if (!prompt) return false;
		var post = {
			prompt: prompt,
			polish_level: $f.find('[name="polish_level"]').val(),
			polish_keep: $f.find('[name="polish_keep"]').val(),
			polish_style: $f.find('[name="polish_style"]').val()
		};
		var $res = $('#polish_result');
		setLoading('#btn_polish', 1); resultState('polish', 'loading');
		if (TB.streamOn) {
			var acc = '';
			sseGenerate('polish', post, function (d) {
				acc += d; $res.val(acc); $('#polish_meta').text(textMeta(acc)); resultState('polish', 'result');
			}).then(function (final) {
				setLoading('#btn_polish', 0);
				if (!final) { resultState('polish', 'empty'); $.alert('生成失败，请重试'); return; }
				if (final.content) $res.val(final.content);
				$('#polish_meta').text(textMeta(final.content || acc));
				renderWorkLink('#polish_worklink', final);
				resultState('polish', 'result');
			}).catch(function (e) {
				setLoading('#btn_polish', 0); resultState('polish', 'empty'); $.alert(e.message || '生成失败');
			});
			return false;
		}
		$.xpost('?aimusic.htm', $.extend({ action: 'generate', type: 'polish' }, post), function (code, msg) {
			setLoading('#btn_polish', 0);
			if (code != 0) { resultState('polish', 'empty'); $.alert(msg); return; }
			var d = (msg && typeof msg === 'object') ? msg : { content: msg };
			$res.val(d.content || '');
			$('#polish_meta').text(textMeta(d.content || ''));
			renderWorkLink('#polish_worklink', d);
			resultState('polish', 'result');
		});
		return false;
	});

	/* ---------------- 生成：一键词曲 ---------------- */
	$('#song_form').on('submit', function () {
		var prompt = $(this).find('[name="prompt"]').val();
		if (!prompt) return false;
		setLoading('#btn_song', 1);
		$('#song_empty, .song-result-block').hide(); $('#song_skeleton').show();
		$.xpost('?aimusic.htm', { action: 'generate', type: 'song', prompt: prompt, inline_tags: ($('#inline_tags_song').is(':checked') ? 1 : 0) }, function (code, msg) {
			setLoading('#btn_song', 0); $('#song_skeleton').hide();
			if (code != 0) { $('#song_empty').show(); $.alert(msg); return; }
			var d = (msg && typeof msg === 'object') ? msg : null;
			if (!d) { try { d = JSON.parse(msg); } catch (e) { d = null; } }
			if (!d) { $('#song_empty').show(); $.alert('返回数据解析失败，请重试'); return; }
			$('#song_name').val(d.name || d.title || '');
			$('#song_tags').val(d.tags || '');
			renderBreakdown('#song_breakdown', d.breakdown);
			renderExtras('#song_breakdown', d);
			if (d.vibe) $('#song_vibe_box').html('<div class="tb-block"><div class="tb-block-title"><i class="icon-quote-left"></i> 听感气质</div><div class="tb-quote">' + esc(d.vibe) + '</div></div>');
			else $('#song_vibe_box').empty();
			$('#song_lyric').val(d.lyric || '');
			$('#song_meta').text(textMeta(d.lyric || ''));
			renderWorkLink('#song_worklink', d);
			$('.song-result-block').show();
		});
		return false;
	});

	/* ---------------- 草稿自动保存 ---------------- */
	(function () {
		var forms = { lyrics: '#lyrics_form', prompts: '#prompts_form', polish: '#polish_form', song: '#song_form' };
		$.each(forms, function (name, sel) {
			var $f = $(sel); if (!$f.length) return;
			var $p = $f.find('[name=prompt]'), key = 'amt_draft_' + name;
			try { var v = localStorage.getItem(key); if (v && !$p.val()) $p.val(v); } catch (e) {}
			$f.on('input change', '[name=prompt]', function () { try { localStorage.setItem(key, $(this).val()); } catch (e) {} });
		});
	})();

}(jQuery));
