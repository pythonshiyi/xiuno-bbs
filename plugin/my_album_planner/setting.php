<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_album_planner/model/album.func.php';

$action = param(3);
empty($action) AND $action = 'setting';

if($action == 'setting') {

	if($method == 'GET') {
		$setting = my_album_setting();
		include _include(APP_PATH.'plugin/my_album_planner/view/htm/setting.htm');
		exit;
	}

	$setting = my_album_setting();
	$setting['enable']              = param('enable') ? 1 : 0;
	$setting['cost_plan']           = max(0, intval(param('cost_plan', 15)));
	$setting['cost_lyrics']         = max(0, intval(param('cost_lyrics', 12)));
	$setting['cost_lyric_one']      = max(0, intval(param('cost_lyric_one', 5)));
	$setting['temperature_plan']    = min(2, max(0, floatval(param('temperature_plan', '0.95', FALSE))));
	$setting['temperature_lyric']   = min(2, max(0, floatval(param('temperature_lyric', '1.1', FALSE))));
	$setting['max_tokens']          = max(1000, min(393216, intval(param('max_tokens', 7000))));
	$setting['rate_limit_per_min']  = max(0, intval(param('rate_limit_per_min', 3)));
	$setting['rate_limit_per_day']  = max(0, intval(param('rate_limit_per_day', 30)));
	$setting['allow_gids']          = trim((string)param('allow_gids', '', FALSE));
	$setting['default_tracks']      = max(4, intval(param('default_tracks', 10)));
	$setting['max_tracks']          = max(4, min(20, intval(param('max_tracks', 12))));
	$setting['lyrics_default']      = param('lyrics_default') ? 1 : 0;
	$setting['moderate_output']     = param('moderate_output') ? 1 : 0;
	$setting['block_words']         = trim((string)param('block_words', '', FALSE));
	$setting['plaza_on']            = param('plaza_on') ? 1 : 0;
	$setting['plaza_public_default']= param('plaza_public_default') ? 1 : 0;
	$setting['forum_fid']           = max(0, intval(param('forum_fid', 0)));
	$setting['prompt_extra']        = trim((string)param('prompt_extra', '', FALSE));

	$setting['default_tracks'] > $setting['max_tracks'] AND $setting['default_tracks'] = $setting['max_tracks'];

	kv_set('my_album_planner_setting', $setting);
	message(0, '设置保存成功');
}
