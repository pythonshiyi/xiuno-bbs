(function ($) {
	'use strict';
	function toast(code, msg) {
		var text = (msg && typeof msg !== 'object') ? msg : '操作失败';
		if (window.MyNotice) { code == 0 ? MyNotice.success(text) : MyNotice.error(text); }
		else if (code != 0) { alert(text); }
	}
	function needLogin() {
		// 未登录时由服务端 message(1,'请先登录') 兜底
		return false;
	}
	$(document).on('click', '.work-like, .work-fav', function () {
		var j = $(this);
		if (j.data('busy')) return;
		j.data('busy', 1);
		var act = j.hasClass('work-like') ? 'work_like' : 'work_fav';
		$.xpost('?aimusic.htm', { action: act, id: j.data('id') }, function (code, msg) {
			j.removeData('busy');
			if (code == 0 && msg && typeof msg === 'object') {
				j.toggleClass('is-active', msg.active == 1);
				j.find('.cnt').text(msg.count);
			} else { toast(code, msg); }
		});
	});
	$(document).on('click', '.work-public-toggle', function () {
		var j = $(this), to = j.data('public') == 1 ? 0 : 1;
		$.xpost('?aimusic.htm', { action: 'work_public', id: j.data('id'), public: to }, function (code, msg) {
			toast(code, msg);
			if (code == 0) { j.data('public', to).text(to ? '已公开（点击转私密）' : '私密（点击公开）'); }
		});
	});
	$(document).on('click', '.work-delete', function () {
		if (!confirm('确定删除该作品？不可恢复。')) return;
		var j = $(this);
		$.xpost('?aimusic.htm', { action: 'work_delete', id: j.data('id') }, function (code, msg) {
			toast(code, msg);
			if (code == 0) {
				var item = j.closest('[data-wid]');
				if (item.length) item.remove(); else location.reload();
			}
		});
	});
	$(document).on('click', '.work-copy', function () {
		var txt = $(this).data('clip') || '';
		if (!txt) return;
		var done = function () { window.MyNotice ? MyNotice.success('已复制') : alert('已复制'); };
		if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(txt).then(done); }
		else { var t = document.createElement('textarea'); t.value = txt; document.body.appendChild(t); t.select(); document.execCommand('Copy'); t.remove(); done(); }
	});
}(jQuery));
