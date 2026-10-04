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
echo "</channel>\n</rss>\n";
exit;
