<?php
!defined('DEBUG') AND exit('Forbidden.');

// ============================================================
// Resonance —— 站内搜索（供命令面板使用）
// GET ?rsnsearch.htm&q=关键词  -> JSON 主题列表（标题匹配，权限过滤）
// ============================================================

$q = trim((string)param('q', '', FALSE));
$q = strip_tags($q);
// 去掉 LIKE 通配符，避免被用作全表放大查询
$q = trim(str_replace(array('%', '_'), '', $q));
if(function_exists('mb_substr')) $q = mb_substr($q, 0, 40, 'UTF-8');
if($q === '') message(0, array('items' => array()));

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
$list = thread_find_by_keyword($q);
if(!is_array($list)) $list = array();

// 逐条校验读取权限（含置顶帖，避免受限版块泄漏）
$items = array();
foreach($list as $t) {
	if(count($items) >= 8) break;
	if(!forum_access_user(intval($t['fid']), $gid, 'allowread')) continue;
	$items[] = array(
		'tid'     => intval($t['tid']),
		'subject' => htmlspecialchars(strip_tags($t['subject']), ENT_QUOTES),
	);
}
message(0, array('items' => $items, 'q' => $q));
