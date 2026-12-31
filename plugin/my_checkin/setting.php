<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_checkin/model/checkin.func.php';

$action = param(3);
empty($action) AND $action = 'setting';

if($action == 'setting') {

	if($method == 'GET') {
		$setting = my_checkin_setting();
		$stats = my_checkin_stats();
		include _include(APP_PATH.'plugin/my_checkin/view/htm/setting.htm');
		exit;
	}

	// 保存设置（带边界校验）
	$credits_base = max(0, min(100000, intval(param('credits_base', 0))));
	$credits_step = max(0, min(100000, intval(param('credits_step', 0))));
	$credits_max  = max(0, min(100000, intval(param('credits_max', 0))));
	if($credits_max > 0 && $credits_max < $credits_base) {
		message(-1, '单日上限不能小于基础奖励（填 0 表示不设上限）');
	}

	$setting = array(
		'enable'         => param('enable') ? 1 : 0,
		'credits_base'   => $credits_base,
		'credits_step'   => $credits_step,
		'credits_max'    => $credits_max,
		'streak_days'    => max(0, min(3650, intval(param('streak_days', 0)))),
		'streak_credits' => max(0, min(100000, intval(param('streak_credits', 0)))),
		'streak_tiers'   => '',
	);
	$raw_tiers = (string)param('streak_tiers', '', FALSE);
	$tmp = array('streak_tiers' => $raw_tiers);
	$tiers = function_exists('my_checkin_parse_tiers') ? my_checkin_parse_tiers($tmp) : array();
	$parts = array();
	foreach($tiers as $d=>$c) { $parts[] = intval($d).':'.intval($c); }
	$setting['streak_tiers'] = implode(',', $parts);

	kv_set('my_checkin_setting', $setting);
	message(0, '设置保存成功');
}
