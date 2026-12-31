/* Resonance · island: thread tools (只看楼主 / 楼层排序 / 提及 / 引用定位) */
(function (A) {
	'use strict';

	function tid() { return (location.search.match(/thread-(\d+)/) || [])[1] || ''; }
	function storeKey() { return 'rsn_tt_' + tid(); }
	function getState() { try { return JSON.parse(A.store.get(storeKey()) || '{}') || {}; } catch (e) { return {}; } }
	function setState(st) { A.store.set(storeKey(), JSON.stringify(st)); }
	function list() { return A.$('.postlist'); }
	function replies() { return Array.prototype.slice.call(A.$$('.postlist > li.post:not(.newpost)')); }

	function markOP(root) {
		A.each(A.$$('.postlist > li.post', root || document), function (li) {
			li.classList.toggle('post-op', !!li.querySelector('.rsn-op-badge'));
		});
	}

	function applyOnlyOp(on) {
		var l = list(); if (!l) return;
		l.classList.toggle('rsn-only-op', on);
		A.each(A.$$('[data-rsn-only-op]'), function (b) {
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
			b.classList.toggle('is-active', on);
		});
	}

	function applyOrder(desc) {
		var l = list(); if (!l) return;
		var wasDesc = l.classList.contains('rsn-order-desc');
		l.classList.toggle('rsn-order-desc', desc);
		// 仅在方向变化时反序；否则反复切换会导致无法回到正序
		if (desc !== wasDesc) {
			var items = replies();
			items.reverse();
			var anchor = A.$('.postlist > li.newpost');
			A.each(items, function (li) { if (anchor) l.insertBefore(li, anchor); else l.appendChild(li); });
		}
		A.each(A.$$('[data-rsn-order]'), function (b) {
			b.setAttribute('aria-pressed', desc ? 'true' : 'false');
			b.classList.toggle('is-active', desc);
			var lab = b.querySelector('[data-order-label]');
			if (lab) lab.textContent = desc ? '正序' : '倒序';
		});
	}

	function insertMention(name) {
		var ta = A.$('#message');
		var form = A.$('#quick_reply_form');
		if (!ta) { if (tid()) location.href = '?post-create-' + tid() + '.htm'; return; }
		var txt = '@' + name + ' ';
		var s = ta.selectionStart || ta.value.length, e = ta.selectionEnd || s, v = ta.value;
		ta.value = v.slice(0, s) + txt + v.slice(e);
		try { ta.setSelectionRange(s + txt.length, s + txt.length); } catch (err) {}
		ta.focus();
		try { ta.dispatchEvent(new Event('input', { bubbles: true })); } catch (err) {}
		if (form) { try { form.scrollIntoView({ behavior: A.reduceMotion() ? 'auto' : 'smooth', block: 'center' }); } catch (err) {} }
	}

	A.island('thread-tools', {
		mount: function (root) {
			var l = list(); if (!l) return;
			markOP(root);

			if (!l.getAttribute('data-tt-init')) {
				l.setAttribute('data-tt-init', '1');
				var st = getState();
				if (st.onlyOp) applyOnlyOp(true);
				if (st.desc) applyOrder(true);
			}

			if (A._ttWired) return;
			A._ttWired = true;

			A.on(document, 'click', function (e) {
				var t = e.target;
				if (!t || !t.closest) return;
				var only = t.closest('[data-rsn-only-op]');
				var order = t.closest('[data-rsn-order]');
				var mention = t.closest('.post_mention');
				var quote = t.closest('.post_reply');

				if (only) {
					e.preventDefault();
					var on = !list().classList.contains('rsn-only-op');
					applyOnlyOp(on); var st1 = getState(); st1.onlyOp = on; setState(st1);
					return;
				}
				if (order) {
					e.preventDefault();
					var desc = !list().classList.contains('rsn-order-desc');
					applyOrder(desc); var st2 = getState(); st2.desc = desc; setState(st2);
					return;
				}
				if (mention) {
					e.preventDefault();
					insertMention(mention.getAttribute('data-username') || '');
					return;
				}
				if (quote) {
					// 引用：滚动到快捷回复并聚焦（核心已切换 quotepid）
					setTimeout(function () {
						var ta = A.$('#message');
						if (ta) {
							try { ta.scrollIntoView({ behavior: A.reduceMotion() ? 'auto' : 'smooth', block: 'center' }); } catch (err) {}
							ta.focus();
						}
					}, 60);
				}
			});
		}
	});
})(window.Resonance);
