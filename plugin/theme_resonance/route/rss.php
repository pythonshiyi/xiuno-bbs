<?php
!defined('DEBUG') AND exit('Forbidden.');

// Resonance —— RSS 2.0 最新主题订阅
$setting = theme_resonance_setting();
if(empty($setting['enable_rss'])) message(-1, 'RSS 已关闭');

$base = rtrim(http_url_path(), '/');
$fids = array();
if(!empty($forumlist_show) && is_array($forumlist_show)) {
	foreach($forumlist_show as $k => $f) { $fids[] = isset($f['fid']) ? intval($f['fid']) : intval($k); }
}
$threads = $fids ? thread_find_by_fids($fids, 1, 30, 'lastpid') : array();

header('Content-Type: application/rss+xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<rss version="2.0">' . "\n<channel>\n";
echo '<title>' . htmlspecialchars(strip_tags($conf['sitename']), ENT_QUOTES, 'UTF-8') . "</title>\n";
echo '<link>' . htmlspecialchars($base . '/', ENT_QUOTES, 'UTF-8') . "</link>\n";
echo '<description>' . htmlspecialchars(strip_tags($conf['sitebrief']), ENT_QUOTES, 'UTF-8') . "</description>\n";
echo '<language>' . htmlspecialchars($conf['lang'] == 'zh-cn' ? 'zh-cn' : $conf['lang'], ENT_QUOTES, 'UTF-8') . "</language>\n";
if(is_array($threads)) {
	foreach($threads as $t) {
		$link = $base . '/' . ltrim(url("thread-$t[tid]"), '/');
		$ts = !empty($t['last_date']) ? intval($t['last_date']) : intval($t['create_date']);
		echo "<item>\n";
		echo '<title>' . htmlspecialchars(strip_tags($t['subject']), ENT_QUOTES, 'UTF-8') . "</title>\n";
		echo '<link>' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "</link>\n";
		echo '<guid isPermaLink="true">' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "</guid>\n";
		echo '<pubDate>' . date('r', $ts) . "</pubDate>\n";
		echo '<description>' . htmlspecialchars(strip_tags($t['subject']), ENT_QUOTES, 'UTF-8') . "</description>\n";
		echo "</item>\n";
	}
}
// AI 内容广场：公开条目纳入 RSS
if(function_exists('my_ai_hub_list')) {
	$hub_items = my_ai_hub_list(array('is_public'=>1), 1, 30, 'new');
	foreach((array)$hub_items as $h) {
		$link = $base . '/' . ltrim(url('plaza-view-'.intval($h['id'])), '/');
		$ts = intval($h['update_date']);
		$tm = function_exists('my_ai_hub_type_meta') ? my_ai_hub_type_meta($h['type']) : array('name'=>'内容');
		echo "<item>\n";
		echo '<title>' . htmlspecialchars('【'.$tm['name'].'】'.strip_tags($h['title']), ENT_QUOTES, 'UTF-8') . "</title>\n";
		echo '<link>' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "</link>\n";
		echo '<guid isPermaLink="true">' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "</guid>\n";
		echo '<pubDate>' . date('r', $ts) . "</pubDate>\n";
		echo '<description>' . htmlspecialchars(strip_tags($h['summary']), ENT_QUOTES, 'UTF-8') . "</description>\n";
		echo "</item>\n";
	}
}
// 原创音乐：公开条目纳入 RSS
if(function_exists('my_music_list')) {
	$mm_items = my_music_list(array('is_public'=>1), 1, 30, 'new');
	foreach((array)$mm_items as $m) {
		$link = $base . '/' . ltrim(url('music-view-'.intval($m['id'])), '/');
		$ts = !empty($m['update_date']) ? intval($m['update_date']) : intval($m['create_date']);
		$mt = trim($m['title'].(!empty($m['artist']) ? ' - '.$m['artist'] : ''));
		echo "<item>\n";
		echo '<title>' . htmlspecialchars('【音乐】'.$mt, ENT_QUOTES, 'UTF-8') . "</title>\n";
		echo '<link>' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "</link>\n";
		echo '<guid isPermaLink="true">' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "</guid>\n";
		echo '<pubDate>' . date('r', $ts) . "</pubDate>\n";
		echo '<description>' . htmlspecialchars(strip_tags($m['summary'] !== '' ? $m['summary'] : $mt), ENT_QUOTES, 'UTF-8') . "</description>\n";
		echo "</item>\n";
	}
}
echo "</channel>\n</rss>\n";
exit;
