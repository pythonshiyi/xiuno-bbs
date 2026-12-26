(function ($) {
	'use strict';

	function cfg() {
		return window.my_interaction_config || null;
	}

	function needLogin() {
		var c = cfg();
		if (!c) return true;
		if (!c.logged_in) {
			if (window.MyNotice) {
				MyNotice.warning('请先登录后再操作');
			}
			setTimeout(function () { location.href = c.login_url; }, 400);
			return true;
		}
		return false;
	}

	function toast(code, msg) {
		var text = (msg && typeof msg !== 'object') ? msg : '操作失败，请稍后重试';
		if (window.MyNotice) {
			code === 0 ? MyNotice.success(text) : MyNotice.error(text);
		}
	}

	$(document).on('click', '.xi-like', function () {
		var j = $(this);
		if (needLogin() || j.data('busy')) return;
		var c = cfg();
		j.data('busy', 1);
		$.xpost(c.like_url, { type: j.data('type'), id: j.data('id') }, function (code, msg) {
			j.removeData('busy');
			if (code === 0 && msg && typeof msg === 'object') {
				j.toggleClass('is-active', msg.active == 1);
				j.find('.xi-count').text(msg.count);
				if (window.MyNotice) {
					MyNotice.success(msg.active == 1 ? '点赞成功' : '已取消点赞');
				}
			} else {
				toast(code, msg);
			}
		});
	});

	$(document).on('click', '.xi-fav', function () {
		var j = $(this);
		if (needLogin() || j.data('busy')) return;
		var c = cfg();
		j.data('busy', 1);
		$.xpost(c.fav_url, { id: j.data('id') }, function (code, msg) {
			j.removeData('busy');
			if (code === 0 && msg && typeof msg === 'object') {
				j.toggleClass('is-active', msg.active == 1);
				j.find('.xi-count').text(msg.count);
				if (window.MyNotice) {
					MyNotice.success(msg.active == 1 ? '收藏成功' : '已取消收藏');
				}
			} else {
				toast(code, msg);
			}
		});
	});

	$(document).on('click', '.xi-follow', function () {
		var j = $(this);
		if (needLogin() || j.data('busy')) return;
		var c = cfg();
		j.data('busy', 1);
		$.xpost(c.follow_url, { uid: j.data('uid') }, function (code, msg) {
			j.removeData('busy');
			if (code === 0 && msg && typeof msg === 'object') {
				j.toggleClass('is-active', msg.active == 1);
				j.find('.xi-text').text(msg.text);
				if (window.MyNotice) {
					MyNotice.success(msg.active == 1 ? '关注成功' : '已取消关注');
				}
			} else {
				toast(code, msg);
			}
		});
	});

}(jQuery));
