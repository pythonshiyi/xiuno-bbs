<?php
!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_checkin/model/checkin.func.php';

$action = param(1);

// hook my_checkin_start.php

if($action === '' || $action == 'do') {

	// 仅允许 POST，避免被 GET / 链接预取触发
	if($method != 'POST') message(-1, '非法请求');

	if(empty($uid)) message(-1, '请先登录');

	$user = user_read($uid);
	empty($user) AND message(-1, '请先登录');
	$user['gid'] == 7 AND message(-1, '您的账号已被封禁，无法签到');

	$setting = my_checkin_setting();
	empty($setting['enable']) AND message(-1, '签到功能已关闭');

	// 依赖积分插件
	if(!function_exists('my_credits_update')) {
		$my_credits_model_file = APP_PATH.'plugin/my_credits/model/credits.func.php';
		is_file($my_credits_model_file) AND include_once $my_credits_model_file;
	}
	!function_exists('my_credits_update') AND message(-1, '请先安装全功能积分插件');

	$today_start = strtotime(date('Y-m-d', $time));
	$checkin = my_checkin_read($uid);
	my_checkin_is_today($checkin, $today_start) AND message(-1, '您今天已经签到过了');

	// 连续天数
	$days = 1;
	if($checkin) {
		$yesterday_start = strtotime('-1 day', $today_start);
		if(intval($checkin['create_date']) >= $yesterday_start) {
			$days = intval($checkin['days']) + 1;
		}
	}

	$credits = my_checkin_calc_credits($days, $setting);
	$tier_bonus = function_exists('my_checkin_tier_bonus') ? my_checkin_tier_bonus($days, $setting) : 0;

	// 原子签到（并发下只有一次成功）
	$r = my_checkin_try_safe($uid, $time, $days, $today_start);
	$r === TRUE OR message(-1, '您今天已经签到过了');

	// 写流水 + 发放积分
	my_checkin_log_add($uid, $time, $days, $credits);
	$awarded = my_credits_update($uid, $credits, "每日签到(连续{$days}天)", FALSE, 'checkin', 'checkin_reward:'.intval($uid).':'.date('Ymd', $today_start));
	if($awarded === FALSE) {
		// 极端情况：签到已记录但积分发放失败，记录到巡逻日志便于排查
		if(function_exists('patrol_log_create')) {
			patrol_log_create('ERROR', 'Checkin credits failed', array('uid'=>$uid, 'credits'=>$credits));
		}
	}

	// 回读最新状态
	$checkin = my_checkin_read($uid);
	$total_days = $checkin ? intval($checkin['total_days']) : $days;
	$max_days = $checkin ? intval($checkin['max_days']) : $days;

	// hook my_checkin_success.php

	$msg = "签到成功！已连续签到 {$days} 天，获得 {$credits} 积分";
	if($tier_bonus > 0) $msg .= "（含连续 {$days} 天阶梯奖励 +{$tier_bonus}）";
	message(0, array(
		'msg'            => $msg,
		'days'           => $days,
		'credits'        => intval($credits),
		'tier_bonus'     => intval($tier_bonus),
		'total_days'     => $total_days,
		'max_days'       => $max_days,
		'credits_balance'=> function_exists('my_credits_balance') ? intval(my_credits_balance($uid)) : NULL,
	));

} elseif($action == 'rank') {

	// 签到排行榜
	$rank_type = my_checkin_rank_type(param('type', 'streak'));
	$ranklist = my_checkin_rank($rank_type, 20);
	$my_rank = $uid ? my_checkin_user_rank($uid, $rank_type) : 0;

	$rank_titles = array('streak' => '连续签到榜', 'total' => '累计签到榜', 'max' => '历史最长连续榜');

	$header['title'] = $rank_titles[$rank_type].' - '.$conf['sitename'];
	$header['keywords'] = '签到排行榜, 连续签到, 累计签到';
	$header['description'] = '每日签到排行榜：连续签到、累计签到、历史最长连续。';
	$header['mobile_title'] = '签到排行榜';

	include _include(APP_PATH.'plugin/my_checkin/view/htm/rank.htm');
	exit;
}
