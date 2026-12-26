<?php
!defined('DEBUG') AND exit('Forbidden.');

// ============================================================
// Resonance —— 站内搜索（供命令面板使用）
// GET ?rsnsearch.htm&q=关键词  -> JSON 主题列表（标题匹配，权限过滤）
// ============================================================

$q = trim((string)param('q', '', FALSE));
if(function_exists('my_search_clean_q')) {
	$q = my_search_clean_q($q);
} else {
	$q = strip_tags($q);
	$q = trim(str_replace(array('%', '_'), '', $q));
	if(function_exists('mb_substr')) $q = mb_substr($q, 0, 40, 'UTF-8');
}
if($q === '') message(0, array('items' => array(), 'q' => '', 'search_url' => url('search')));

if(!function_exists('thread_find_by_keyword')) message(-1, '搜索不可用');

// 简单限频：每 IP 每分钟最多 60 次
$ip = function_exists('ip') ? ip() : (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0');
$rlkey = 'theme_resonance_search_rl_' . md5($ip);
$rl = function_exists('kv_get') ? kv_get($rlkey) : NULL;
$now = time();
if(!is_array($rl) || !isset($rl['t']) || ($now - intval($rl['t'])) > 60) $rl = array('t' => $now, 'n' => 0);
$rl['n'] = intval($rl['n']) + 1;
if(function_exists('kv_set')) kv_set($rlkey, $rl, 120);
if($rl['n'] > 60) message(-1, '搜索过于频繁，请稍后再试');

$gid = intval(G('gid'));
$items = array();
if(function_exists('my_search_threads')) {
	foreach(my_search_threads($q, $gid, 8) as $t) {
		$items[] = array(
			'label'   => strip_tags($t['subject']),
			'url'     => $t['url'],
			'icon'    => 'icon-comment',
			'group'   => '话题',
			'tid'     => intval($t['tid']),
			'subject' => htmlspecialchars(strip_tags($t['subject']), ENT_QUOTES),
		);
		if(count($items) >= 8) break;
	}
	if(function_exists('my_search_plaza')) {
		foreach(my_search_plaza($q, 6) as $it) {
			$items[] = array('label' => strip_tags($it['title']), 'url' => $it['url'], 'icon' => $it['icon'] ?? 'icon-globe', 'group' => '广场');
			if(count($items) >= 14) break;
		}
	}
	if(function_exists('my_search_music')) {
		foreach(my_search_music($q, 6) as $it) {
			$label = $it['title'].($it['artist'] !== '' ? ' - '.$it['artist'] : '');
			$items[] = array('label' => $label, 'url' => $it['url'], 'icon' => $it['platform_icon'] ?? 'icon-headphones', 'group' => '音乐');
			if(count($items) >= 20) break;
		}
	}
	if(function_exists('my_search_users')) {
		foreach(my_search_users($q, 5) as $it) {
			$items[] = array('label' => $it['username'], 'url' => $it['url'], 'icon' => 'icon-user', 'group' => '用户');
			if(count($items) >= 25) break;
		}
	}
} else {
	$list = thread_find_by_keyword($q);
	if(!is_array($list)) $list = array();
	// 逐条校验读取权限（含置顶帖，避免受限版块泄漏）
	foreach($list as $t) {
		if(count($items) >= 8) break;
		if(!forum_access_user(intval($t['fid']), $gid, 'allowread')) continue;
		$items[] = array(
			'label'   => strip_tags($t['subject']),
			'url'     => url('thread-'.intval($t['tid'])),
			'icon'    => 'icon-comment',
			'group'   => '话题',
			'tid'     => intval($t['tid']),
			'subject' => htmlspecialchars(strip_tags($t['subject']), ENT_QUOTES),
		);
	}
}
message(0, array('items' => $items, 'q' => $q, 'search_url' => url('search', array('q' => $q))));
