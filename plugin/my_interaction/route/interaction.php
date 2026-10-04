<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 社区互动路由
 *   POST ?interaction-like.htm        点赞/取消（type=thread|post, id=目标ID）
 *   POST ?interaction-favorite.htm    收藏/取消（id=主题ID）
 *   POST ?interaction-follow.htm      关注/取关（uid=目标用户）
 *   GET  ?interaction-following-{uid}.htm   TA 关注的人
 *   GET  ?interaction-followers-{uid}.htm   TA 的粉丝
 */

include_once APP_PATH.'plugin/my_interaction/model/interaction.func.php';

$action = param(1);
$setting = my_interaction_setting();
empty($setting['enable']) AND message(-1, '互动功能已关闭');

if($action == 'like') {

	if($method != 'POST') message(-1, '非法请求');
	empty($uid) AND message(1, '请先登录');

	$type = my_interaction_type(param('type'));
	$id = intval(param('id'));
	if($id <= 0) message(-1, '参数错误');

	if($type === 'post') {
		$post = post_read($id);
		empty($post) AND message(-1, '回复不存在');
		$target_uid = intval($post['uid']);
	} else {
		$thread = thread_read($id);
		empty($thread) AND message(-1, '主题不存在');
		$target_uid = intval($thread['uid']);
	}
	if($target_uid === intval($uid) && empty($setting['allow_self'])) message(-1, '不能给自己点赞');

	$r = my_interaction_like_toggle($uid, $type, $id, $target_uid);
	message(0, array(
		'active' => $r['active'] ? 1 : 0,
		'count'  => intval($r['count']),
		'self'   => $target_uid === intval($uid) ? 1 : 0,
	));

} elseif($action == 'favorite') {

	if($method != 'POST') message(-1, '非法请求');
	empty($uid) AND message(1, '请先登录');

	$tid = intval(param('id'));
	$thread = thread_read($tid);
	empty($thread) AND message(-1, '主题不存在');

	$r = my_interaction_favorite_toggle($uid, $tid, intval($thread['uid']));
	message(0, array(
		'active' => $r['active'] ? 1 : 0,
		'count'  => intval($r['count']),
	));

} elseif($action == 'follow') {

	if($method != 'POST') message(-1, '非法请求');
	empty($uid) AND message(1, '请先登录');

	$target_uid = intval(param('uid'));
	if($target_uid <= 0) message(-1, '参数错误');
	if($target_uid === intval($uid)) message(-1, '不能关注自己');
	if(empty($setting['allow_self'])) {} // 自身已在上面拦截
	$target = user_read($target_uid);
	empty($target) AND message(-1, '用户不存在');

	$r = my_interaction_follow_toggle($uid, $target_uid);
	message(0, array(
		'active' => $r['active'] ? 1 : 0,
		'text'   => $r['active'] ? '已关注' : '关注',
	));

} elseif($action == 'following' || $action == 'followers') {

	$pu = intval(param(2));
	if($pu <= 0) message(-1, '用户不存在');
	$_user = user_read($pu);
	empty($_user) AND message(-1, '用户不存在');

	$mode = $action; // following | followers
	$page = max(1, intval(param(3, 1)));
	$pagesize = $setting['per_page'];
	$total = $mode == 'following' ? my_interaction_following_count($pu) : my_interaction_follower_count($pu);

	$uids = $mode == 'following'
		? my_interaction_find_following($pu, $page, $pagesize)
		: my_interaction_find_followers($pu, $page, $pagesize);

	$list_users = array();
	foreach($uids as $u) {
		$u2 = user_read_cache($u);
		$u2 AND $list_users[] = $u2;
	}

	$pagination = pagination(url("interaction-$mode-$pu-{page}"), $total, $page, $pagesize);
	$page_title = $mode == 'following' ? '关注' : '粉丝';
	$header['title'] = htmlspecialchars($_user['username'], ENT_QUOTES).' 的'.$page_title.' - '.$conf['sitename'];
	$header['mobile_title'] = $page_title;

	include _include(APP_PATH.'plugin/my_interaction/view/htm/follow_list.htm');
}
