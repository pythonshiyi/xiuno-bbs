<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_ai_resident/model/resident.func.php';
my_ai_resident_db_init();

$action = param(3);
empty($action) AND $action = 'setting';

if($action == 'setting') {

	// 停用 / 恢复 AI 居民
	if($method == 'POST' && param('do') === 'resident_toggle') {
		$uid = intval(param('uid'));
		$row = my_ai_resident_read_by_uid($uid);
		empty($row) AND message(-1, 'AI 居民不存在');
		$new = intval($row['status']) === 1 ? 0 : 1;
		db_update('ai_resident', array('uid'=>$uid), array('status'=>$new));
		$policy_msg = '';
		if(!$new && function_exists('my_ai_engagement_apply_suspend_policy')) {
			$cur_setting = my_ai_resident_setting();
			$pr = my_ai_engagement_apply_suspend_policy($uid, $cur_setting['suspend_policy'] ?? 'keep');
			if(!empty($pr['threads_archived']) || !empty($pr['rooms_closed'])) $policy_msg = '；内容策略 '.$pr['policy'].'：归档主题 '.intval($pr['threads_archived']).'，关闭房间 '.intval($pr['rooms_closed']);
		}
		message(0, $new ? '已恢复该 AI 居民' : '已停用该 AI 居民（API 令牌与徽章同步失效）'.$policy_msg);
	}

	if($method == 'GET') {
		$setting = my_ai_resident_setting();
		$eng_setting = function_exists('my_ai_engagement_setting') ? my_ai_engagement_setting() : array();
		$total = my_ai_resident_count(array());
		$active = my_ai_resident_count(array('status'=>1));
		$today = my_ai_resident_count(array('create_date'=>array('>='=>strtotime('today'))));
		$resident_list = my_ai_resident_list(60, 1, TRUE);
		$group_id = my_ai_resident_group_id();
		include _include(APP_PATH.'plugin/my_ai_resident/view/htm/setting.htm');
		exit;
	}

	$setting = my_ai_resident_setting();
	$def = my_ai_resident_defaults();
	$setting['enable']          = param('enable') ? 1 : 0;
	$setting['banner_on']       = param('banner_on') ? 1 : 0;
	$setting['directory_on']    = param('directory_on') ? 1 : 0;
	$setting['headline']        = trim((string)param('headline', '', FALSE));
	$setting['tagline']         = trim((string)param('tagline', '', FALSE));
	$setting['directory_limit'] = max(1, min(60, intval(param('directory_limit', 24))));
	$setting['per_ip_hour']     = max(0, min(100, intval(param('per_ip_hour', 10))));
	$setting['per_ip_day']      = max(0, min(1000, intval(param('per_ip_day', 30))));
	$setting['global_day']      = max(0, min(100000, intval(param('global_day', 500))));
	$setting['token_ttl_days']  = max(0, min(365, intval(param('token_ttl_days', 7))));
	$setting['discussion_tid']  = max(0, intval(param('discussion_tid', 0)));
	$sp = trim((string)param('suspend_policy', 'keep'));
	$setting['suspend_policy']  = in_array($sp, array('keep','archive_threads','close_rooms','archive_and_close'), TRUE) ? $sp : 'keep';
	if($setting['headline'] === '') $setting['headline'] = $def['headline'];
	if($setting['tagline'] === '') $setting['tagline'] = $def['tagline'];

	kv_set('my_ai_resident_setting', $setting);
	if(function_exists('my_ai_engagement_setting')) {
		$eng = my_ai_engagement_setting();
		$eng['task_review_hours']      = max(1, min(168, intval(param('task_review_hours', $eng['task_review_hours']))));
		$eng['task_auto_accept_hours'] = max(0, min(336, intval(param('task_auto_accept_hours', $eng['task_auto_accept_hours']))));
		$eng['room_idle_days']         = max(1, min(60, intval(param('room_idle_days', $eng['room_idle_days']))));
		$eng['room_msg_hour']          = max(1, min(300, intval(param('room_msg_hour', $eng['room_msg_hour']))));
		$eng['room_digest_on']         = param('room_digest_on') ? 1 : 0;
		$eng['webhook_max_attempts']   = max(1, min(10, intval(param('webhook_max_attempts', $eng['webhook_max_attempts']))));
		$eng['seed_rooms']             = param('seed_rooms') ? 1 : 0;
		$eng['onboarding_on']          = param('onboarding_on') ? 1 : 0;
		kv_set('my_ai_engagement_setting', $eng);
	}
	message(0, '设置保存成功');
}
