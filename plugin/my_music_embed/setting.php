<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_music_embed/model/music.func.php';

$action = param(3);
empty($action) AND $action = 'setting';

if($action == 'items') {

	// 条目管理：公开切换 / 删除
	if($method == 'POST') {
		$do = param('do');
		$id = intval(param('id'));
		if($do == 'public') { my_music_set_public($id, param('v') ? 1 : 0); message(0, '已更新'); }
		if($do == 'remove') { my_music_delete($id, 0, 1); message(0, '已删除'); }
		message(-1, '未知操作');
	}

	$types = my_music_platforms();
	$filter_type = param('type', '');
	if($filter_type !== '' && !isset($types[$filter_type])) $filter_type = '';
	$q = trim((string)param('q', '', FALSE));
	$page = max(1, intval(param('page', 1)));
	$pagesize = 30;
	if($q !== '') {
		$total = my_music_search_count($q, $filter_type, FALSE);
		$list = my_music_search($q, $filter_type, $page, $pagesize, 'new', FALSE);
	} else {
		$cond = array();
		$filter_type !== '' AND $cond['platform'] = $filter_type;
		$total = my_music_count($cond);
		$list = my_music_list($cond, $page, $pagesize, 'new');
	}
	$authors = array();
	$auids = array();
	foreach((array)$list as $it) { if(!empty($it['uid'])) $auids[] = intval($it['uid']); }
	if(function_exists('user_read_cache_bulk') && $auids) $authors = user_read_cache_bulk(array_values(array_unique($auids)));

	$urlbase = url('plugin-setting-my_music_embed-items').($filter_type !== '' ? '&type='.$filter_type : '').($q !== '' ? '&q='.urlencode($q) : '');
	$pagination = pagination($urlbase.'&page={page}', $total, $page, $pagesize);
	include _include(APP_PATH.'plugin/my_music_embed/view/htm/admin_items.htm');
	exit;
}

if($method == 'GET') {
	$setting = my_music_setting();
	include _include(APP_PATH.'plugin/my_music_embed/view/htm/setting.htm');
	exit;
}

// POST：显式保存表单中的每一个字段（不依赖默认值回填，避免静默重置）
$setting = array(
	'enable'                   => param('enable') ? 1 : 0,
	'per_page'                 => max(4, min(60, intval(param('per_page', 24)))),
	'require_login_to_publish' => param('require_login_to_publish') ? 1 : 0,
	'rate_per_hour'            => max(0, intval(param('rate_per_hour', 20))),
	'embed_enabled'            => param('embed_enabled') ? 1 : 0,
	'auto_embed_posts'         => param('auto_embed_posts') ? 1 : 0,
	'fetch_meta'               => param('fetch_meta') ? 1 : 0,
	'meta_cache_days'          => max(0, min(90, intval(param('meta_cache_days', 7)))),
	'forum_fid'                => max(0, intval(param('forum_fid', 0))),
	'hub_sync'                 => param('hub_sync') ? 1 : 0,
	'hub_type'                 => preg_replace('/[^a-z0-9_]/', '', strtolower((string)param('hub_type', 'music'))),
	'block_words'              => trim((string)param('block_words', '', FALSE)),
);
$setting['hub_type'] === '' AND $setting['hub_type'] = 'music';

kv_set('my_music_embed_setting', $setting);
message(0, '设置保存成功');
