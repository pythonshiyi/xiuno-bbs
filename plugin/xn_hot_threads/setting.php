<?php
!defined('DEBUG') AND exit('Access Denied.');

$action = param('action');

$setting = xn_hot_threads_setting_get();

if($method == 'GET') {
	// 获取版块列表，用于多选排除
	$forumlist_all = forum_list_cache();
	include _include(APP_PATH.'plugin/xn_hot_threads/view/htm/setting.htm');
} else {

	// 重置权重
	if(param('reset_weights')) {
		$def = xn_hot_threads_defaults();
		$setting['weights'] = $def['weights'];
		kv_set('xn_hot_threads_setting', $setting);
		xn_hot_threads_cache_delete($setting);
		message(0, '权重已重置为默认值');
	}

	$setting['time_range'] = intval(param('time_range'));
	if(!in_array($setting['time_range'], array(0, 1, 3, 7, 30), TRUE)) $setting['time_range'] = 7;
	$setting['frontend_filter_enable'] = param('frontend_filter_enable', 0) ? 1 : 0;

	$exclude = param('exclude_fids', array());
	if(!is_array($exclude)) $exclude = array();
	$setting['exclude_fids'] = array_values(array_filter(array_map('intval', $exclude)));

	$w = param('weights', array());
	if(!is_array($w)) $w = array();
	$setting['weights'] = array(
		'views'     => max(0, intval(isset($w['views']) ? $w['views'] : 1)),
		'posts'     => max(0, intval(isset($w['posts']) ? $w['posts'] : 20)),
		'lastpid'   => max(0, intval(isset($w['lastpid']) ? $w['lastpid'] : 50)),
		'newthread' => max(0, intval(isset($w['newthread']) ? $w['newthread'] : 30)),
	);

	$setting['reply_window_hours'] = max(1, intval(param('reply_window_hours', 24)));
	$setting['newthread_window_hours'] = max(1, intval(param('newthread_window_hours', 48)));
	$setting['candidate_limit'] = max(50, min(1000, intval(param('candidate_limit', 200))));
	$setting['cache_ttl'] = max(60, min(3600, intval(param('cache_ttl', 600))));

	kv_set('xn_hot_threads_setting', $setting);

	// 配置变更 → 按新指纹清理缓存（即时生效）
	xn_hot_threads_cache_delete($setting);

	message(0, '设置保存成功');
}
?>
