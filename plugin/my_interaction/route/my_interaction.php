<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 个人中心 · 互动列表（由 route/my.php 的 my_action_before.php 钩子引入）
 *   ?my-likes.htm       我点赞的主题 / 回复
 *   ?my-favorites.htm   我收藏的主题
 *   ?my-following.htm   我关注的人
 *   ?my-followers.htm   我的粉丝
 */

include_once APP_PATH.'plugin/my_interaction/model/interaction.func.php';

$setting = my_interaction_setting();
if(empty($setting['enable'])) {
	message(-1, '互动功能已关闭');
}

$page = max(1, intval(param(2, 1)));
$pagesize = $setting['per_page'];

if($action == 'likes') {

	$total = my_interaction_like_find_count($uid);
	$rows = my_interaction_like_find($uid, '', $page, $pagesize);

	$items = array();
	foreach((array)$rows as $r) {
		if($r['target_type'] === 'post') {
			$post = post_read(intval($r['target_id']));
			if(empty($post)) continue;
			$tid = intval($post['tid']);
			$thread = thread_read($tid);
			if(empty($thread)) continue;
			$items[] = array(
				'type'    => 'post',
				'url'     => url("thread-$tid"),
				'subject' => $thread['subject'],
				'brief'   => post_brief($post['message_fmt'], 80),
				'time'    => intval($r['create_date']),
			);
		} else {
			$thread = thread_read(intval($r['target_id']));
			if(empty($thread)) continue;
			$items[] = array(
				'type'    => 'thread',
				'url'     => url("thread-".$thread['tid']),
				'subject' => $thread['subject'],
				'brief'   => '',
				'time'    => intval($r['create_date']),
			);
		}
	}

	$pagination = pagination(url("my-likes-{page}"), $total, $page, $pagesize);
	$header['title'] = '我的点赞 - '.$conf['sitename'];
	include _include(APP_PATH.'plugin/my_interaction/view/htm/my_likes.htm');

} elseif($action == 'favorites') {

	$total = my_interaction_favorite_find_count($uid);
	$rows = my_interaction_favorite_find($uid, $page, $pagesize);

	$items = array();
	foreach((array)$rows as $r) {
		$thread = thread_read(intval($r['tid']));
		if(empty($thread)) continue;
		$items[] = array(
			'url'     => url("thread-".$thread['tid']),
			'subject' => $thread['subject'],
			'brief'   => '',
			'time'    => intval($r['create_date']),
			'views'   => intval($thread['views']),
			'posts'   => intval($thread['posts']),
		);
	}

	$pagination = pagination(url("my-favorites-{page}"), $total, $page, $pagesize);
	$header['title'] = '我的收藏 - '.$conf['sitename'];
	include _include(APP_PATH.'plugin/my_interaction/view/htm/my_favorites.htm');

} elseif($action == 'following' || $action == 'followers') {

	$mode = $action;
	$total = $mode == 'following' ? my_interaction_following_count($uid) : my_interaction_follower_count($uid);
	$uids = $mode == 'following'
		? my_interaction_find_following($uid, $page, $pagesize)
		: my_interaction_find_followers($uid, $page, $pagesize);

	$list_users = array();
	foreach($uids as $u) {
		$u2 = user_read_cache($u);
		$u2 AND $list_users[] = $u2;
	}

	$pagination = pagination(url("my-$mode-{page}"), $total, $page, $pagesize);
	$header['title'] = ($mode == 'following' ? '我的关注' : '我的粉丝').' - '.$conf['sitename'];
	include _include(APP_PATH.'plugin/my_interaction/view/htm/my_follow_list.htm');
}
