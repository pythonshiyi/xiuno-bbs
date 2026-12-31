<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_ai_hub/model/hub.func.php';
my_ai_hub_db_init();

$setting = my_ai_hub_setting();
empty($setting['enable']) AND message(-1, '内容广场未开启');

$action = param('action');
$sub    = param(1);
$uid    = intval(isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0);
$gid    = intval(isset($GLOBALS['gid']) ? $GLOBALS['gid'] : 0);

/* ============================ 派生树 API：?plaza.htm&op=plaza-tree&id= ============================ */
if($method === 'GET' && param('op') === 'plaza-tree') {
	$tree_id = intval(param('id', 0));
	$tree = my_ai_hub_tree($tree_id);
	header('Content-Type: application/json; charset=utf-8');
	if(empty($tree)) { http_response_code(404); echo json_encode(array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'内容不存在'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
	echo json_encode(array('ok'=>TRUE, 'tree'=>$tree), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

/* ============================ 派生（fork） ============================ */
if($method == 'POST' && $action == 'fork') {
	empty($uid) AND message(-1, '请先登录');
	$parent_id = intval(param('id'));
	$r = my_ai_hub_fork($parent_id, intval($uid), array(
		'title'   => param('title', '', FALSE),
		'summary' => param('summary', '', FALSE),
		'body_md' => param('body_md', '', FALSE),
		'change_note' => param('change_note', '', FALSE),
	));
	if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '派生失败');
	$ledger_fork_url = $r['url'];
	if(isset($r['item']['type']) && $r['item']['type'] === 'prompts' && function_exists('my_ai_prompt_read')) $ledger_fork_url = url('prompts-'.intval($r['item']['id']));
	message(0, array('id'=>intval($r['item']['id']), 'url'=>$ledger_fork_url, 'parent_id'=>intval($r['parent_id'])));
}

/* ============================ 互动：点赞 / 收藏 ============================ */
if($method == 'POST' && in_array($action, array('like','fav'), TRUE)) {
	empty($uid) AND message(-1, '请先登录');
	$hubid = intval(param('id'));
	$item = my_ai_hub_read($hubid);
	empty($item) AND message(-1, '内容不存在');
	$r = my_ai_hub_action_toggle($hubid, $uid, $action);
	if(!empty($r['changed']) && !empty($r['active']) && intval($item['uid']) !== $uid) {
		$label = $action == 'like' ? '点赞' : '收藏';
		my_ai_hub_notify(intval($item['uid']), '有人'.$label.'了你的《'.my_ai_hub_clip($item['title'], 30).'》', $uid);
		$cr = $action == 'like' ? intval($setting['credits_like']) : intval($setting['credits_fav']);
		$cr > 0 AND my_ai_hub_credit_award(intval($item['uid']), $cr, '广场'.$label.'奖励');
	}
	message(0, array('active'=>!empty($r['active']) ? 1 : 0, 'count'=>intval($r['count'])));
}

/* ============================== 互动：评论 ============================== */
if($method == 'POST' && $action == 'comment') {
	empty($setting['comments_on']) AND message(-1, '评论已关闭');
	if(!empty($setting['comments_need_login']) && empty($uid)) message(-1, '请先登录后评论');
	$hubid = intval(param('id'));
	$item = my_ai_hub_read($hubid);
	empty($item) AND message(-1, '内容不存在');
	$r = my_ai_hub_comment_add($hubid, $uid, param('content', '', FALSE));
	empty($r['ok']) AND message(-1, $r['error']);
	$u = $uid ? user_read_cache($uid) : array();
	message(0, array(
		'id'       => intval($r['id']),
		'content'  => htmlspecialchars($r['content'], ENT_QUOTES),
		'username' => isset($u['username']) ? $u['username'] : '访客',
		'avatar'   => isset($u['avatar_url']) ? $u['avatar_url'] : $conf['view_url'].'img/avatar.png',
		'date'     => humandate(intval($r['create_date'])),
	));
}

if($method == 'POST' && $action == 'comment_delete') {
	empty($uid) AND message(-1, '请先登录');
	my_ai_hub_comment_delete(intval(param('id')), $uid, $gid) OR message(-1, '无权删除');
	message(0, '已删除');
}

/* ============================== 管理：移除条目 ============================== */
if($method == 'POST' && $action == 'delete') {
	$gid == 1 OR message(-1, '无权操作');
	$hubid = intval(param('id'));
	$item = my_ai_hub_read($hubid);
	empty($item) AND message(-1, '内容不存在');
	my_ai_hub_remove($hubid);
	message(0, '已从广场移除');
}

/* ============================== 发布到论坛 ============================== */
if($method == 'POST' && $action == 'post_thread') {
	empty($uid) AND message(-1, '请先登录');
	$hubid = intval(param('id'));
	$item = my_ai_hub_read($hubid);
	empty($item) AND message(-1, '内容不存在');
	(intval($item['uid']) === $uid || $gid == 1) OR message(-1, '无权操作');
	$fid = intval(isset($setting['forum_fid']) ? $setting['forum_fid'] : 0);
	empty($fid) AND message(-1, '管理员尚未配置「发布到论坛」目标版块');
	$r = my_ai_hub_post_thread($item, $fid, $uid);
	empty($r['ok']) AND message(-1, $r['error']);
	message(0, url('thread-'.$r['tid']));
}

/* ============================== 详情页 ============================== */
if($sub == 'view') {
	$id = intval(param(2, 0));
	$item = my_ai_hub_read($id);
	empty($item) AND message(-1, '内容不存在或已移除');
	if(empty($item['is_public']) && intval($item['uid']) !== $uid && $gid != 1) message(-1, '该内容未公开');

	// 只统计登录用户/非作者之外？—— 简单：每次访问自增
	my_ai_hub_view_inc($id);
	$item['views'] = intval($item['views']) + 1;

	$author = $item['uid'] ? user_read_cache($item['uid']) : array();
	$acts = my_ai_hub_action_bulk(array($id), $uid);
	$like_count = isset($acts['like'][$id]) ? $acts['like'][$id] : 0;
	$fav_count  = isset($acts['fav'][$id]) ? $acts['fav'][$id] : 0;
	$liked = !empty($acts['mine'][$id]['like']);
	$faved = !empty($acts['mine'][$id]['fav']);
	$comment_count = my_ai_hub_comment_count($id);
	$comments = my_ai_hub_comment_list($id, 1, 50);
	$cuids = array();
	foreach((array)$comments as $c) { $cuids[] = intval($c['uid']); }
	$cusers = $cuids ? user_read_cache_bulk(array_values(array_unique($cuids))) : array();
	$body_html = my_ai_hub_render_body($item);
	$type_meta = my_ai_hub_type_meta($item['type']);
	$is_owner = (intval($item['uid']) === $uid);
	$lineage = my_ai_hub_lineage($id);
	$children = my_ai_hub_children($id);
	$tree_url = url('plaza').'&op=plaza-tree&id='.intval($id);

	$header['title'] = $item['title'].' - '.$type_meta['name'].' - '.$conf['sitename'];
	$header['mobile_title'] = $item['title'];
	$header['description'] = my_ai_hub_clip($item['summary'], 120);
	include _include(APP_PATH.'plugin/my_ai_hub/view/htm/plaza_detail.htm');
	exit;
}

/* ============================== 广场列表 ============================== */
$types = my_ai_hub_types();
$type = param(1, '');
if($type !== '' && !isset($types[$type])) $type = '';
$sort = param('sort', 'new');
in_array($sort, array('new','hot','featured'), TRUE) OR $sort = 'new';
$page = max(1, intval(param('page', 1)));
$pagesize = intval($setting['per_page']);

$cond = array('is_public'=>1);
$type !== '' AND $cond['type'] = $type;

if($sort == 'hot') {
	$list = my_ai_hub_hot($cond, $page, $pagesize);
	$total = my_ai_hub_count($cond);
} else {
	$c2 = $cond;
	if($sort == 'featured') $c2['is_featured'] = 1;
	$total = my_ai_hub_count($c2);
	$list = my_ai_hub_list($cond, $page, $pagesize, $sort);
}

$ids = array();
foreach((array)$list as $r) { $ids[] = intval($r['id']); }
$acts = my_ai_hub_action_bulk($ids, $uid);
$ccnt = my_ai_hub_comment_count_bulk($ids);
$uids = array();
foreach((array)$list as $r) { $uids[] = intval($r['uid']); }
$users = $uids ? user_read_cache_bulk(array_values(array_unique($uids))) : array();

$base_url = url('plaza'.($type !== '' ? '-'.$type : '')).($sort != 'new' ? '&sort='.$sort : '').'&page={page}';
$pagination = pagination($base_url, $total, $page, $pagesize);

// 榜单（右侧栏）
$hot_top  = my_ai_hub_hot(array(), 1, 5);
$cperiod = param('cperiod', 'all');
in_array($cperiod, array('week','month','all'), TRUE) OR $cperiod = 'all';
$cdays = $cperiod == 'week' ? 7 : ($cperiod == 'month' ? 30 : 0);
$creators = my_ai_hub_top_creators(6, $cdays);
$pinned = my_ai_hub_pinned_list();

$header['title'] = 'AI 内容广场 - '.$conf['sitename'];
$header['keywords'] = 'AI内容, 专辑企划, 歌词, 提示词, 灵感炼丹, 作品广场';
$header['description'] = '社区公开的 AI 创作产出：专辑企划、词曲、歌词、提示词与灵感 · 浏览 / 点赞 / 收藏 / 评论。';

include _include(APP_PATH.'plugin/my_ai_hub/view/htm/plaza.htm');
