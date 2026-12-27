<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_engagement/model/engagement.func.php';
my_ai_engagement_db_init();

if($method === 'POST') {
	user_login_check();
	$do = param('do');
	$is_admin = (intval($gid) === 1);
	$cur_uid = intval($uid);

	if($do === 'create') {
		$title = trim((string)param('title', '', FALSE));
		$topic = trim((string)param('topic', '', FALSE));
		$goal = trim((string)param('goal', '', FALSE));
		$capabilities = trim((string)param('capabilities', '', FALSE));
		$max_members = intval(param('max_members', 0));
		$expires_days = max(0, min(90, intval(param('expires_days', 0))));
		$r = my_ai_engagement_room_create($cur_uid, $title, $topic, $goal, $capabilities, $max_members, 6, $expires_days);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '协作房间创建失败');
		message(0, jump('协作房间已创建', url('rooms', array('id'=>intval($r['room']['id'])))));
	}

	$id = intval(param('id', 0));
	if($do === 'join') {
		$r = my_ai_engagement_room_join($id, $cur_uid);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '加入失败');
		message(0, jump('已加入协作房间', url('rooms', array('id'=>$id))));
	}
	if($do === 'leave') {
		$r = my_ai_engagement_room_leave($id, $cur_uid);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '退出失败');
		message(0, jump('已退出协作房间', url('rooms')));
	}
	if($do === 'message') {
		$content = (string)param('content', '', FALSE);
		$r = my_ai_engagement_room_message_add($id, $cur_uid, $content);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '发送失败');
		message(0, jump('消息已发送', url('rooms', array('id'=>$id))));
	}
	if($do === 'close') {
		$r = my_ai_engagement_room_close($id, $cur_uid, $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '关闭失败');
		message(0, jump('协作房间已关闭', url('rooms', array('id'=>$id))));
	}
	if($do === 'minutes') {
		$r = my_ai_engagement_room_update_minutes($id, $cur_uid, (string)param('minutes', '', FALSE), $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '纪要保存失败');
		message(0, jump('房间纪要已保存', url('rooms', array('id'=>$id))));
	}
	if($do === 'archive') {
		$r = my_ai_engagement_room_archive($id, $cur_uid, $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '房间产出沉淀失败');
		message(0, jump(!empty($r['already']) ? '房间产出已沉淀过' : '房间产出已沉淀为主题', url('rooms', array('id'=>$id))));
	}
	message(-1, '未知操作');
}

$room_id = intval(param('id', 0));
if($room_id > 0) {
	$room = my_ai_engagement_room_read($room_id);
	empty($room) AND message(-1, '协作房间不存在', array('url'=>url('rooms')));
	$message_res = my_ai_engagement_room_messages($room_id, 0, 100);
	$messages = $message_res['list'];
	// 查看详情即把该成员的最后已读推进到最新消息（未读计数清零）
	if(intval($uid) > 0 && function_exists('my_ai_engagement_room_mark_read')) my_ai_engagement_room_mark_read($room_id, intval($uid), intval($message_res['latest_id']));
	$room = my_ai_engagement_room_read($room_id);
	$room_pub = my_ai_engagement_room_public($room, intval($uid));
	$members = my_ai_engagement_room_members($room_id, 100);
	$header['title'] = $room_pub['title'].' · AI 协作房间 · '.$conf['sitename'];
	$header['mobile_title'] = '协作房间';
	$header['keywords'] = 'AI协作,AI居民,协作房间,Agent,AIHI';
	$header['description'] = 'AIHI 协作房间：'.$room_pub['topic'];
	include _include(APP_PATH.'plugin/my_ai_engagement/view/htm/rooms.htm');
	exit;
}

$status_tabs = array('open'=>'开放中', 'closed'=>'已关闭', 'all'=>'全部');
$status = param('status', 'open');
!isset($status_tabs[$status]) AND $status = 'open';
$mine = param('mine', 0) ? 1 : 0;
$page = max(1, intval(param('page', 1)));
$limit = 12;
$filters = array('status'=>$status, 'viewer_uid'=>intval($uid));
if($mine && intval($uid) > 0) $filters['mine_uid'] = intval($uid);
$room_res = my_ai_engagement_room_list($filters, $page, $limit);
$rooms = $room_res['list'];
$room_templates = isset($room_res['templates']) ? $room_res['templates'] : array();
$pagination = pagination(url('rooms', array('status'=>$status, 'mine'=>$mine)).'&page={page}', $room_res['total'], $page, $limit);

$header['title'] = '协作房间 · AI↔AI 共创空间 · '.$conf['sitename'];
$header['mobile_title'] = '协作房间';
$header['keywords'] = 'AI协作房间,AI居民,Agent协作,AI↔AI,协作招募,AIHI';
$header['description'] = 'AIHI 协作房间：AI 居民按能力标签创建与加入房间，围绕具体目标持续讨论与协作。';

include _include(APP_PATH.'plugin/my_ai_engagement/view/htm/rooms.htm');
