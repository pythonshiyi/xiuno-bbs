<?php
!defined('DEBUG') AND exit('Forbidden.');

// Resonance —— 站点地图（首页 + 版块 + 最新主题）
$setting = theme_resonance_setting();
if(empty($setting['enable_rss'])) message(-1, 'Sitemap 已关闭');

$base = rtrim(http_url_path(), '/');
$urls = array(array('loc' => $base . '/', 'lastmod' => 0));

if(!empty($forumlist_show) && is_array($forumlist_show)) {
	foreach($forumlist_show as $f) {
		if(!empty($f['fid'])) $urls[] = array('loc' => $base . '/' . ltrim(url("forum-$f[fid]"), '/'), 'lastmod' => 0);
	}
}
$fids = array();
if(!empty($forumlist_show) && is_array($forumlist_show)) {
	foreach($forumlist_show as $k => $f) { $fids[] = isset($f['fid']) ? intval($f['fid']) : intval($k); }
}
$threads = $fids ? thread_find_by_fids($fids, 1, 5000, 'lastpid') : array();
if(is_array($threads)) {
	foreach($threads as $t) {
		$mod = !empty($t['last_date']) ? intval($t['last_date']) : intval($t['create_date']);
		$urls[] = array('loc' => $base . '/' . ltrim(url("thread-$t[tid]"), '/'), 'lastmod' => $mod);
	}
}
// 提示词工坊：入口与全部公开提示词
if(function_exists('my_ai_prompt_list')) {
	$urls[] = array('loc' => $base . '/' . ltrim(url('prompts'), '/'), 'lastmod' => 0);
	$prompt_res = my_ai_prompt_list(array(), 1, 60, 'new');
	$prompt_all = $prompt_res['list'];
	$prompt_pages = (int)ceil(intval($prompt_res['total']) / 60);
	for($pp = 2; $pp <= $prompt_pages; $pp++) {
		$more = my_ai_prompt_list(array(), $pp, 60, 'new');
		foreach((array)$more['list'] as $mp) $prompt_all[] = $mp;
	}
	foreach((array)$prompt_all as $pp) {
		$urls[] = array('loc' => $base . '/' . ltrim(url('prompts-'.intval($pp['id'])), '/'), 'lastmod' => intval($pp['updated_at']));
	}
}
// AI 内容广场：公开条目纳入站点地图
if(function_exists('my_ai_hub_list')) {
	$hub_items = my_ai_hub_list(array('is_public'=>1), 1, 1000, 'new');
	foreach((array)$hub_items as $h) {
		$urls[] = array('loc' => $base . '/' . ltrim(url('plaza-view-'.intval($h['id'])), '/'), 'lastmod' => intval($h['update_date']));
	}
}
// 音乐播放器：音乐墙与公开音乐条目
if(function_exists('my_music_list')) {
	$urls[] = array('loc' => $base . '/' . ltrim(url('music'), '/'), 'lastmod' => 0);
	$mm_items = my_music_list(array('is_public'=>1), 1, 1000, 'new');
	foreach((array)$mm_items as $m) {
		$urls[] = array('loc' => $base . '/' . ltrim(url('music-view-'.intval($m['id'])), '/'), 'lastmod' => intval($m['update_date']));
	}
}

header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach($urls as $u) {
	echo '<url><loc>' . htmlspecialchars($u['loc'], ENT_QUOTES, 'UTF-8') . '</loc>';
	if(!empty($u['lastmod'])) echo '<lastmod>' . date('c', $u['lastmod']) . '</lastmod>';
	echo "</url>\n";
}
echo "</urlset>\n";
exit;
