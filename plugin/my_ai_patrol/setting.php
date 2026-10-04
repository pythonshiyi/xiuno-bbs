<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_ai_patrol/model/patrol.func.php';

$action = param('action');

if($action == 'log' || $action == 'report') {

	$dates = patrol_log_dates();
	$date_input = param('date', !empty($dates) ? $dates[0] : date('Ymd'));
	$date_clean = preg_replace('/\D/', '', $date_input);
	strlen($date_clean) != 8 AND $date_clean = date('Ymd');
	$date = substr($date_clean, 0, 4).'-'.substr($date_clean, 4, 2).'-'.substr($date_clean, 6, 2);

	$logs = patrol_log_read($date_clean);

	if($action == 'log') {
		include _include(APP_PATH.'plugin/my_ai_patrol/view/htm/log_list.htm');
		exit;
	}

	// 安全日报统计
	$total_interventions = 0;
	$user_bans = 0;
	$ip_bans = 0;
	$users = array();
	$ips = array();
	$keywords = array();

	foreach($logs as $log) {
		$act = isset($log['action']) ? $log['action'] : '';
		if(strpos($act, '_BLOCK') !== FALSE || $act == 'DRY_RUN') {
			$total_interventions++;
			!empty($log['uid']) && $users[$log['uid']] = (isset($users[$log['uid']]) ? $users[$log['uid']] : 0) + 1;
			!empty($log['ip'])  && $ips[$log['ip']]   = (isset($ips[$log['ip']])   ? $ips[$log['ip']]   : 0) + 1;
			!empty($log['keyword']) && $keywords[$log['keyword']] = (isset($keywords[$log['keyword']]) ? $keywords[$log['keyword']] : 0) + 1;
		}
		$act == 'USER_BAN' AND $user_bans++;
		$act == 'IP_BAN' AND $ip_bans++;
	}

	arsort($users);
	arsort($ips);
	arsort($keywords);
	$top_users = array_slice($users, 0, 5, TRUE);
	$top_ips = array_slice($ips, 0, 5, TRUE);
	$top_keywords = array_slice($keywords, 0, 5, TRUE);

	include _include(APP_PATH.'plugin/my_ai_patrol/view/htm/report.htm');
	exit;
}

// 默认：设置页
$setting = patrol_setting();

if($method == 'GET') {
	include _include(APP_PATH.'plugin/my_ai_patrol/view/htm/setting.htm');
	exit;
}

// 保存配置（全部校验 + 边界限制）
$setting['sandbox_on']            = param('sandbox_on') ? 1 : 0;
$setting['sandbox_hours']         = max(0, min(8760, intval(param('sandbox_hours', 24))));
$setting['sandbox_min_posts']     = max(0, min(100000, intval(param('sandbox_min_posts', 5))));
$setting['sandbox_exempt_gids']   = preg_replace('/[^0-9,]/', '', param('sandbox_exempt_gids', '1,2,4,5', FALSE));
$setting['post_limit_per_hour']   = max(0, min(1000, intval(param('post_limit_per_hour', 10))));
$setting['post_limit_window']     = max(60, min(86400, intval(param('post_limit_window', 3600))));
$setting['link_ban_on']           = param('link_ban_on') ? 1 : 0;

$setting['keyword_filter_on']     = param('keyword_filter_on') ? 1 : 0;
$setting['keywords']              = mb_substr(trim(param('keywords', '', FALSE)), 0, 5000);
$setting['keyword_whitelist']     = mb_substr(trim(param('keyword_whitelist', '', FALSE)), 0, 5000);
$ka = param('keyword_action');
$setting['keyword_action']        = in_array($ka, array('block', 'replace', 'log'), TRUE) ? $ka : 'block';
$setting['dry_run']               = param('dry_run') ? 1 : 0;

$setting['auto_ban_on']           = param('auto_ban_on') ? 1 : 0;
$setting['ban_threshold']         = max(1, min(1000, intval(param('ban_threshold', 10))));
$setting['violation_window_hours']= max(0, min(8760, intval(param('violation_window_hours', 24))));
$setting['ban_duration']          = max(0, min(3650, intval(param('ban_duration', 1))));

$setting['whitelist_uids']        = preg_replace('/[^0-9,]/', '', param('whitelist_uids', '', FALSE));
$setting['log_retention_days']    = max(1, min(3650, intval(param('log_retention_days', 30))));
$setting['notify_user']           = param('notify_user') ? 1 : 0;

kv_set('my_ai_patrol_conf', $setting);
message(0, '配置修改成功');
