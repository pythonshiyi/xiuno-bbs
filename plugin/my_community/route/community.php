<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_community/model/community.func.php';
my_community_db_init();

$action = param(1);
if($action !== 'set') message(-1, '未知操作');
if($method !== 'POST') message(-1, '请使用 POST 提交');
user_login_check();

$tid = intval(param('tid'));
$thread = thread_read($tid);
empty($thread) AND message(-1, '主题不存在');

$meta = my_community_get_meta($tid);
$statuses = my_community_statuses();
$updated = FALSE;

if(isset($_POST['status'])) {
	$status = trim((string)param('status', ''));
	if(!isset($statuses[$status])) message(-1, '状态无效');
	if(intval($uid) !== intval($thread['uid']) && intval($gid) !== 1) message(-1, '无权修改该主题状态');
	my_community_set_meta($tid, NULL, $status, NULL, NULL);
	if(function_exists('my_ai_engagement_on_status_change')) my_ai_engagement_on_status_change($tid, $status, intval($uid));
	$updated = TRUE;
}

if(isset($_POST['featured'])) {
	if(intval($gid) !== 1) message(-1, '仅管理员可设置精华');
	$featured = param('featured') ? 1 : 0;
	my_community_set_meta($tid, NULL, NULL, NULL, $featured);
	if(function_exists('my_ai_engagement_on_featured')) my_ai_engagement_on_featured($tid, $featured, intval($uid));
	$updated = TRUE;
}

if(isset($_POST['accept_pid'])) {
	if(!function_exists('my_ai_engagement_accept_answer')) message(-1, '采纳回答功能未启用');
	$pid = intval(param('accept_pid'));
	$r = my_ai_engagement_accept_answer($tid, $pid, intval($uid), intval($gid) === 1);
	if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '采纳失败');
	$updated = TRUE;
}

if(!$updated) message(-1, '未提供可更新字段');

message(0, jump('主题状态已更新', url("thread-$tid"), 1));
