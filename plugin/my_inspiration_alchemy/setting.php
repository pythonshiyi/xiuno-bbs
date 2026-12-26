<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_inspiration_alchemy/model/alchemy.func.php';

if($method == 'POST') {
	$setting = my_alchemy_setting();

	$setting['credits_cost']  = max(0, min(100000, intval(param('credits_cost', 20))));
	$setting['daily_free']    = max(0, min(100, intval(param('daily_free', 1))));
	$setting['forum_fid']     = intval(param('forum_fid', 0));
	$setting['temperature']   = max(0, min(2, floatval(param('temperature', 1.15))));
	$setting['temperature_compose'] = max(0, min(2, floatval(param('temperature_compose', 1.05))));
	$setting['system_prompt'] = param('system_prompt', '', FALSE);
	$setting['avoid_recent']  = param('avoid_recent') ? 1 : 0;
	$setting['block_words']   = param('block_words', '', FALSE);

	$setting['w_fan']    = max(1, intval(param('w_fan', 320)));
	$setting['w_liang']  = max(1, intval(param('w_liang', 330)));
	$setting['w_shang']  = max(1, intval(param('w_shang', 220)));
	$setting['w_zhen']   = max(1, intval(param('w_zhen', 90)));
	$setting['w_xian']   = max(1, intval(param('w_xian', 35)));
	$setting['w_hidden'] = max(1, intval(param('w_hidden', 5)));

	$setting['enable_collection'] = param('enable_collection') ? 1 : 0;
	$setting['enable_hall']       = param('enable_hall') ? 1 : 0;
	$setting['broadcast_on']      = param('broadcast_on') ? 1 : 0;
	$setting['pity']              = max(0, min(1000, intval(param('pity', 30))));

	kv_set('my_inspiration_alchemy_setting', $setting);

	// 药引池（留空表示该项用内置默认）
	$pool_keys = array('themes', 'styles', 'moods', 'scenes', 'heavens', 'detoxes', 'name_adj');
	$pools = array();
	foreach($pool_keys as $k) {
		$raw = param('pool_'.$k, '', FALSE);
		$arr = array();
		foreach(preg_split('/[\r\n]+/', (string)$raw) as $line) {
			$line = trim($line);
			$line !== '' AND $arr[] = $line;
		}
		$arr AND $pools[$k] = $arr;
	}
	$pools ? kv_set('my_alchemy_pools', $pools) : kv_delete('my_alchemy_pools');

	// 丹方：每行 key|名称|风格|情绪|场景|加成|稀有(0/1)|主题(可选)|天时(可选)
	$rtxt = param('recipes_text', '', FALSE);
	$recipes = array();
	foreach(preg_split('/[\r\n]+/', (string)$rtxt) as $line) {
		$line = trim($line);
		if($line === '') continue;
		$p = array_map('trim', explode('|', $line));
		if(empty($p[0])) continue;
		$recipes[] = array(
			'key'    => $p[0],
			'name'   => isset($p[1]) && $p[1] !== '' ? $p[1] : $p[0],
			'style'  => isset($p[2]) ? $p[2] : '',
			'mood'   => isset($p[3]) ? $p[3] : '',
			'scene'  => isset($p[4]) ? $p[4] : '',
			'bonus'  => isset($p[5]) && $p[5] !== '' ? floatval($p[5]) : 1.0,
			'rare'   => !empty($p[6]) ? 1 : 0,
			'theme'  => isset($p[7]) ? $p[7] : '',
			'heaven' => isset($p[8]) ? $p[8] : '',
		);
	}
	$recipes ? kv_set('my_alchemy_recipes', $recipes) : kv_delete('my_alchemy_recipes');

	message(0, '设置已保存');
}

$setting = my_alchemy_setting();
$global = my_alchemy_global_stats();
$forumlist = forum_list_cache();

$pools = my_alchemy_pools();
$recipes = my_alchemy_recipe_list();
$recipes_text = '';
foreach($recipes as $r) {
	$recipes_text .= $r['key'].'|'.(isset($r['name']) ? $r['name'] : '').'|'.(isset($r['style']) ? $r['style'] : '').'|'.(isset($r['mood']) ? $r['mood'] : '').'|'.(isset($r['scene']) ? $r['scene'] : '').'|'.(isset($r['bonus']) ? $r['bonus'] : 1).'|'.(!empty($r['rare']) ? 1 : 0).'|'.(isset($r['theme']) ? $r['theme'] : '').'|'.(isset($r['heaven']) ? $r['heaven'] : '')."\n";
}

include _include(APP_PATH.'plugin/my_inspiration_alchemy/view/htm/setting.htm');
