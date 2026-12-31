<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_ai_hub/model/hub.func.php';

$action = param(3);
empty($action) AND $action = 'setting';

if($action == 'setting') {

	if($method == 'GET') {
		$setting = my_ai_hub_setting();
		include _include(APP_PATH.'plugin/my_ai_hub/view/htm/setting.htm');
		exit;
	}

	$setting = my_ai_hub_setting();
	$setting['enable']               = param('enable') ? 1 : 0;
	$setting['per_page']             = max(4, min(60, intval(param('per_page', 16))));
	$setting['comments_on']          = param('comments_on') ? 1 : 0;
	$setting['comments_need_login']  = param('comments_need_login') ? 1 : 0;
	$setting['moderate_output']      = param('moderate_output') ? 1 : 0;
	$setting['block_words']          = trim((string)param('block_words', '', FALSE));
	$setting['hot_views']            = max(0, intval(param('hot_views', 1)));
	$setting['hot_likes']            = max(0, intval(param('hot_likes', 8)));
	$setting['hot_favs']             = max(0, intval(param('hot_favs', 10)));
	$setting['hot_comments']         = max(0, intval(param('hot_comments', 12)));
	$setting['hot_window_days']      = max(1, intval(param('hot_window_days', 30)));
	$setting['credits_like']         = max(0, intval(param('credits_like', 1)));
	$setting['credits_fav']          = max(0, intval(param('credits_fav', 2)));
	$setting['credits_comment']      = max(0, intval(param('credits_comment', 0)));
	$setting['credits_daily_cap']    = max(0, intval(param('credits_daily_cap', 50)));
	$setting['feature_reward']       = max(0, intval(param('feature_reward', 20)));
	$setting['type_registry']        = trim((string)param('type_registry', '', FALSE));
	$setting['forum_fid']            = max(0, intval(param('forum_fid', 0)));

	kv_set('my_ai_hub_setting', $setting);
	message(0, '设置保存成功');

} elseif($action == 'items') {

	// 条目管理：精选开关 / 移除
	if($method == 'POST') {
		$do = param('do');
		$id = intval(param('id'));
		if($do == 'feature') { my_ai_hub_set_featured($id, param('v') ? 1 : 0); message(0, '已更新精选'); }
		if($do == 'pin')     { my_ai_hub_set_pinned($id, param('v') ? 1 : 0); message(0, '已更新置顶'); }
		if($do == 'remove')  { my_ai_hub_remove($id); message(0, '已移除'); }
		message(-1, '未知操作');
	}

	$setting = my_ai_hub_setting();
	$types = my_ai_hub_types();
	$filter_type = param('type', '');
	if($filter_type !== '' && !isset($types[$filter_type])) $filter_type = '';
	$cond = array();
	$filter_type !== '' AND $cond['type'] = $filter_type;
	$page = max(1, intval(param('page', 1)));
	$pagesize = 30;
	$total = my_ai_hub_count($cond);
	$list = my_ai_hub_admin_list($cond, $page, $pagesize);
	$pagination = pagination(url('plugin-setting-my_ai_hub-items').($filter_type !== '' ? '&type='.$filter_type : '').'&page={page}', $total, $page, $pagesize);
	include _include(APP_PATH.'plugin/my_ai_hub/view/htm/admin_items.htm');
	exit;
}
