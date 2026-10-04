<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_interaction/model/interaction.func.php';

$action = param(3);
empty($action) AND $action = 'setting';

if($action == 'setting') {

	if($method == 'GET') {
		$setting = my_interaction_setting();
		include _include(APP_PATH.'plugin/my_interaction/view/htm/setting.htm');
		exit;
	}

	$setting = my_interaction_setting();
	foreach(array('enable', 'enable_like', 'enable_favorite', 'enable_follow', 'like_thread_on', 'like_post_on', 'allow_self', 'notify_like', 'notify_favorite', 'notify_follow') as $k) {
		$setting[$k] = param($k) ? 1 : 0;
	}
	foreach(array('credits_like', 'credits_favorite', 'credits_follow', 'credit_daily_cap', 'per_page') as $k) {
		$setting[$k] = max(0, intval(param($k, 0)));
	}
	$setting['per_page'] <= 0 AND $setting['per_page'] = 20;

	kv_set('my_interaction_setting', $setting);
	message(0, '设置保存成功');
}
