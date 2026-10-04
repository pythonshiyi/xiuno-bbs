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
$threads = $fids ? thread_find_by_fids($fids, 1, 200, 'lastpid') : array();
if(is_array($threads)) {
	foreach($threads as $t) {
		$mod = !empty($t['last_date']) ? intval($t['last_date']) : intval($t['create_date']);
		$urls[] = array('loc' => $base . '/' . ltrim(url("thread-$t[tid]"), '/'), 'lastmod' => $mod);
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
