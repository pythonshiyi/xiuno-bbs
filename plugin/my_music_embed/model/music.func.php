<?php

!defined('DEBUG') AND exit('Access Denied.');

// ============================================================
// my_music_embed · 音乐解析 / 播放 / 分享
//   解析 网易云音乐 / 腾讯QQ音乐 / 汽水音乐 的分享链接为可播放卡片。
//   仅内嵌各平台【官方】外链播放器；不抓音频、不抓歌词、不绕 VIP。
// ============================================================

// 防重复声明：本文件经 hook/model_inc_file.php 全局加载，路由/模板也可能 include_once。
if(!function_exists('my_music_defaults')) {

/* ============================== 配置 ============================== */

function my_music_defaults() {
	return array(
		'enable'                    => 1,
		'per_page'                  => 24,
		'require_login_to_publish'  => 1,
		'embed_enabled'             => 1,   // 是否使用平台官方 iframe 播放器
		'auto_embed_posts'          => 1,   // 帖子正文中的音乐链接自动转播放器
		'fetch_meta'                => 1,   // 服务端抓取标题/封面等元数据
		'meta_cache_days'           => 7,
		'rate_per_hour'             => 20,  // 每用户/IP 每小时发布+解析上限
		'forum_fid'                 => 0,   // 「晒到论坛」目标版块，0=关闭
		'hub_sync'                  => 0,   // 同步到 my_ai_hub 内容广场
		'hub_type'                  => 'music',
		'block_words'               => '',
	);
}

function my_music_setting() {
	$s = function_exists('kv_get') ? kv_get('my_music_embed_setting') : array();
	if(!is_array($s)) $s = array();
	$s = array_merge(my_music_defaults(), $s);
	$s['enable']                   = intval($s['enable']) ? 1 : 0;
	$s['per_page']                 = max(4, min(60, intval($s['per_page'])));
	$s['require_login_to_publish'] = intval($s['require_login_to_publish']) ? 1 : 0;
	$s['embed_enabled']            = intval($s['embed_enabled']) ? 1 : 0;
	$s['auto_embed_posts']         = intval($s['auto_embed_posts']) ? 1 : 0;
	$s['fetch_meta']               = intval($s['fetch_meta']) ? 1 : 0;
	$s['meta_cache_days']          = max(0, min(90, intval($s['meta_cache_days'])));
	$s['rate_per_hour']            = max(0, intval($s['rate_per_hour']));
	$s['forum_fid']                = max(0, intval($s['forum_fid']));
	$s['hub_sync']                 = intval($s['hub_sync']) ? 1 : 0;
	$s['hub_type']                 = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$s['hub_type']));
	$s['hub_type'] === '' AND $s['hub_type'] = 'music';
	return $s;
}

/* ============================== 平台 ============================== */

function my_music_platforms() {
	return array(
		'netease' => array('name'=>'网易云音乐', 'short'=>'网易云', 'icon'=>'icon-cloud',   'color'=>'#c20c0c', 'embed'=>1,
			'tip'=>'打开歌曲页 → 分享 → 复制链接'),
		'tencent' => array('name'=>'腾讯QQ音乐', 'short'=>'QQ音乐',  'icon'=>'icon-music',   'color'=>'#31c27c', 'embed'=>1,
			'tip'=>'打开歌曲页 → 分享 → 复制链接'),
		'qishui'  => array('name'=>'汽水音乐',   'short'=>'汽水',    'icon'=>'icon-bolt',    'color'=>'#fe2c55', 'embed'=>0,
			'tip'=>'汽水暂不支持网页内嵌播放，将展示为跳转卡片'),
		'other'   => array('name'=>'外部音乐',   'short'=>'外链',    'icon'=>'icon-link',    'color'=>'#64748b', 'embed'=>0,
			'tip'=>'仅展示跳转卡片'),
	);
}

function my_music_platform_meta($p) {
	$t = my_music_platforms();
	$p = (string)$p;
	return isset($t[$p]) ? $t[$p] : $t['other'];
}

function my_music_allowed_hosts() {
	return array(
		// 网易云
		'music.163.com', 'y.music.163.com', 'music.126.net', '163cn.tv', '163.com',
		// 腾讯 / QQ 音乐
		'y.qq.com', 'i.y.qq.com', 'c.y.qq.com', 'c6.y.qq.com', 'u.y.qq.com', 'i2.y.qq.com', 'url.cn',
		// 汽水 / 抖音
		'qishui.com', 'www.qishui.com', 'm.qishui.com', 'music.douyin.com', 'www.douyin.com', 'v.douyin.com',
		'v.kuaishou.com', 'www.kuaishou.com',
	);
}

function my_music_host_of($url) {
	$h = @parse_url($url, PHP_URL_HOST);
	return strtolower(is_string($h) ? $h : '');
}

function my_music_url_allowed($url) {
	if(!preg_match('#^https?://#i', (string)$url)) return FALSE;
	$h = my_music_host_of($url);
	if($h === '') return FALSE;
	foreach(my_music_allowed_hosts() as $allowed) {
		if($h === $allowed || substr($h, -strlen('.'.$allowed)) === '.'.$allowed) return TRUE;
	}
	return FALSE;
}

function my_music_host_platform($host) {
	$host = strtolower((string)$host);
	if(preg_match('#(^|\.)(music\.163\.com|y\.music\.163\.com|163\.com|126\.net|163cn\.tv)$#', $host)) return 'netease';
	if(preg_match('#(^|\.)(y\.qq\.com|i\.y\.qq\.com|c\.y\.qq\.com|c6\.y\.qq\.com|u\.y\.qq\.com|i2\.y\.qq\.com|qq\.com|url\.cn)$#', $host)) return 'tencent';
	if(preg_match('#(^|\.)(qishui\.com|douyin\.com|kuaishou\.com)$#', $host)) return 'qishui';
	return '';
}

/* ============================ 链接解析 ============================ */

// 解析分享链接，返回标准化结构；无法识别时返回 FALSE。
// 返回: array('ok'=>1,'platform','native_id','key','page_url','embed_url','embed','platform_name',...)
function my_music_parse_url($url, $resolve_short = TRUE) {
	$url = trim((string)$url);
	if($url === '' || strlen($url) > 2048) return FALSE;
	if(preg_match('#^[a-z]+://#i', $url) && !preg_match('#^https?://#i', $url)) return FALSE;
	if(!preg_match('#^https?://#i', $url)) $url = 'https://'.$url;

	$parts = @parse_url($url);
	if(empty($parts['host'])) return FALSE;
	$scheme = strtolower(isset($parts['scheme']) ? $parts['scheme'] : '');
	if($scheme !== 'http' && $scheme !== 'https') return FALSE;

	$host = strtolower($parts['host']);
	// 短链归一
	if($resolve_short && preg_match('#(^|\.)(163cn\.tv|c6\.y\.qq\.com|url\.cn|v\.douyin\.com|v\.kuaishou\.com)$#', $host)) {
		$resolved = my_music_resolve_short($url);
		if($resolved !== '') {
			$url = $resolved;
			$parts = @parse_url($url);
			$host = strtolower(isset($parts['host']) ? $parts['host'] : '');
		}
	}

	$platform = my_music_host_platform($host);
	if($platform === '') $platform = 'other';

	$path = isset($parts['path']) ? $parts['path'] : '';
	$query = array();
	if(isset($parts['query'])) parse_str($parts['query'], $query);
	if(isset($parts['fragment']) && strpos($parts['fragment'], '?') !== FALSE) {
		parse_str(substr($parts['fragment'], strpos($parts['fragment'], '?') + 1), $fq);
		$query = $query + $fq;
	}

	$native = '';
	$mid = '';
	$sid = '';

	if($platform === 'netease') {
		if(!empty($query['id']) && preg_match('#^\d+$#', $query['id'])) $native = $query['id'];
		elseif(preg_match('#/song/(\d+)#', $path, $m)) $native = $m[1];
		elseif(preg_match('#/(\d{3,})#', $path, $m)) $native = $m[1];
		if($native === '') return FALSE;
		$page_url  = 'https://music.163.com/song?id='.$native;
		$embed_url = my_music_build_netease_embed($native);

	} elseif($platform === 'tencent') {
		if(!empty($query['songmid']) && preg_match('#^[A-Za-z0-9]+$#', $query['songmid'])) $mid = $query['songmid'];
		elseif(!empty($query['songid']) && preg_match('#^\d+$#', $query['songid'])) $sid = $query['songid'];
		elseif(preg_match('#/songDetail/([A-Za-z0-9]+)#', $path, $m)) $mid = $m[1];
		elseif(preg_match('#/song/([A-Za-z0-9]+)\.html#', $path, $m)) $mid = $m[1];
		elseif(preg_match('#/(\d{5,})#', $path, $m)) $sid = $m[1];
		if($mid === '' && $sid === '') return FALSE;
		$native = $sid !== '' ? $sid : $mid;
		if($sid !== '') {
			$page_url  = 'https://y.qq.com/n/ryqq/songDetail/'.$sid;
			$embed_url = 'https://i.y.qq.com/n2/m/outchain/player/index.html?songid='.$sid.'&songtype=0';
		} else {
			$page_url  = 'https://y.qq.com/n/ryqq/songDetail/'.$mid;
			$embed_url = 'https://i.y.qq.com/n2/m/outchain/player/index.html?songmid='.$mid.'&songtype=0';
		}

	} elseif($platform === 'qishui') {
		foreach(array('id','item_id','music_id','track_id','song_id','share_id') as $k) {
			if(!empty($query[$k]) && preg_match('#^[A-Za-z0-9_-]+$#', $query[$k])) { $native = $query[$k]; break; }
		}
		if($native === '' && preg_match('#/(?:share|song|music|track|detail)/([A-Za-z0-9_-]+)#', $path, $m)) $native = $m[1];
		$page_url  = $url; // 汽水无统一 web 详情规范，保留原链
		$embed_url = '';

	} else {
		return array(
			'ok'            => 1,
			'platform'      => 'other',
			'native_id'     => '',
			'key'           => md5($url),
			'page_url'      => $url,
			'embed_url'     => '',
			'embed'         => 0,
			'platform_name' => my_music_platform_meta('other')['name'],
		);
	}

	return array(
		'ok'            => 1,
		'platform'      => $platform,
		'native_id'     => (string)$native,
		'key'           => md5($platform.'|'.$native),
		'page_url'      => $page_url,
		'embed_url'     => $embed_url,
		'embed'         => $embed_url !== '' ? 1 : 0,
		'platform_name' => my_music_platform_meta($platform)['name'],
	);
}

// 允许外链播放器：仅由平台 + 数字/字母 ID 拼接，绝不直接使用用户原始 URL
function my_music_build_netease_embed($id) {
	$id = preg_replace('#\D#', '', (string)$id);
	if($id === '') return '';
	return 'https://music.163.com/outchain/player?type=2&id='.$id.'&auto=0&height=66';
}

// 短链解析：最多 3 跳，逐跳校验域名在允许列表内（防 SSRF）
function my_music_resolve_short($url, $max = 3) {
	$short = array('163cn.tv','c6.y.qq.com','url.cn','v.douyin.com','v.kuaishou.com');
	for($i = 0; $i < $max; $i++) {
		$h = my_music_host_of($url);
		if(!in_array($h, $short, TRUE)) break;
		$loc = my_music_http_location($url);
		if($loc === '') break;
		if(strpos($loc, '//') === 0) $loc = (strpos($url, 'https:') === 0 ? 'https:' : 'http:').$loc;
		if(!my_music_url_allowed($loc)) break; // 跳到允许列表外 → 放弃
		$url = $loc;
	}
	return $url;
}

// 仅取 302 Location，不跟随、不下载正文
function my_music_http_location($url, $timeout = 6) {
	if(!function_exists('curl_init') || !my_music_url_allowed($url)) return '';
	$ch = curl_init();
	curl_setopt_array($ch, array(
		CURLOPT_URL            => $url,
		CURLOPT_RETURNTRANSFER => TRUE,
		CURLOPT_FOLLOWLOCATION => FALSE,
		CURLOPT_NOBODY         => TRUE,
		CURLOPT_CONNECTTIMEOUT => 4,
		CURLOPT_TIMEOUT        => $timeout,
		CURLOPT_SSL_VERIFYPEER => TRUE,
		CURLOPT_SSL_VERIFYHOST => 2,
		CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; Xiuno-MusicBot/1.0)',
	));
	curl_exec($ch);
	$loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
	if(version_compare(PHP_VERSION, '8.0', '<')) curl_close($ch);
	return $loc;
}

// 抓取页面（不跟随跳转，仅前 300KB），仅允许音乐平台域名
function my_music_http_get($url, $timeout = 8) {
	if(!function_exists('curl_init') || !my_music_url_allowed($url)) return '';
	$ch = curl_init();
	curl_setopt_array($ch, array(
		CURLOPT_URL            => $url,
		CURLOPT_RETURNTRANSFER => TRUE,
		CURLOPT_FOLLOWLOCATION => FALSE,
		CURLOPT_CONNECTTIMEOUT => 5,
		CURLOPT_TIMEOUT        => $timeout,
		CURLOPT_SSL_VERIFYPEER => TRUE,
		CURLOPT_SSL_VERIFYHOST => 2,
		CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; Xiuno-MusicBot/1.0)',
		CURLOPT_HTTPHEADER     => array('Accept: text/html,application/xhtml+xml'),
	));
	$body = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	if(version_compare(PHP_VERSION, '8.0', '<')) curl_close($ch);
	if($code >= 300 && $code < 400) return '';
	return is_string($body) ? substr($body, 0, 300000) : '';
}

/* ============================ 元数据 ============================ */

function my_music_clip($s, $len) {
	$s = trim(strip_tags(html_entity_decode((string)$s, ENT_QUOTES, 'UTF-8')));
	$s = preg_replace('#\s+#u', ' ', $s);
	if(function_exists('mb_substr')) return mb_substr($s, 0, $len, 'UTF-8');
	return substr($s, 0, $len);
}

function my_music_meta_attr($tag, $name) {
	if(preg_match('#\b'.$name.'\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $tag, $m)) {
		if(isset($m[2]) && $m[2] !== '') return $m[2];
		if(isset($m[3]) && $m[3] !== '') return $m[3];
		if(isset($m[4])) return $m[4];
	}
	return '';
}

function my_music_parse_og($html) {
	$out = array('title'=>'', 'description'=>'', 'image'=>'', 'site'=>'');
	if(!is_string($html) || $html === '') return $out;
	if(preg_match_all('#<meta\b[^>]*>#is', $html, $ms)) {
		foreach($ms[0] as $tag) {
			$name = strtolower(my_music_meta_attr($tag, 'property'));
			if($name === '') $name = strtolower(my_music_meta_attr($tag, 'name'));
			if($name === '') continue;
			$content = my_music_meta_attr($tag, 'content');
			if($content === '') continue;
			if($name === 'og:title' && $out['title'] === '') $out['title'] = $content;
			elseif(($name === 'og:description' || $name === 'description') && $out['description'] === '') $out['description'] = $content;
			elseif(($name === 'og:image' || $name === 'og:image:url' || $name === 'twitter:image') && $out['image'] === '') $out['image'] = $content;
			elseif($name === 'og:site_name' && $out['site'] === '') $out['site'] = $content;
		}
	}
	if($out['title'] === '' && preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) $out['title'] = $m[1];
	foreach($out as $k => $v) {
		$out[$k] = my_music_clip($v, $k === 'description' ? 200 : 160);
	}
	// 封面统一 https，避免 https 站点混合内容被拦
	if($out['image'] !== '') {
		if(strpos($out['image'], '//') === 0) $out['image'] = 'https:'.$out['image'];
		elseif(stripos($out['image'], 'http://') === 0) $out['image'] = 'https://'.substr($out['image'], 7);
	}
	return $out;
}

// 从描述/标题猜歌手（网易/QQ 的 OG 文本里通常带「由 xxx 演唱」）
function my_music_guess_artist($platform, $title, $desc) {
	if($platform === 'netease') {
		if(preg_match('#由\s*(.+?)\s*演唱#u', $desc, $m)) return my_music_clip($m[1], 80);
		if(strpos($title, ' - ') !== FALSE) {
			$parts = explode(' - ', $title);
			if(count($parts) >= 2) return my_music_clip($parts[1], 80);
		}
	}
	return '';
}

function my_music_fetch_meta($parsed) {
	$setting = my_music_setting();
	if(empty($setting['fetch_meta']) || !is_array($parsed)) return array();
	$platform = isset($parsed['platform']) ? $parsed['platform'] : '';
	if($platform !== 'netease' && $platform !== 'tencent') return array();

	$id = isset($parsed['native_id']) ? preg_replace('#[^A-Za-z0-9]#', '', (string)$parsed['native_id']) : '';
	if($id === '') return array();

	$is_numeric = preg_match('#^\d+$#', $id);
	if($platform === 'netease') {
		$cache_seed = 'https://music.163.com/song?id='.$id;
	} else {
		$cache_seed = 'qq:'.($is_numeric ? 'songid' : 'songmid').':'.$id;
	}
	$key = 'mm_meta_'.substr(md5($cache_seed), 0, 16);
	$ttl = intval($setting['meta_cache_days']) * 86400;
	$cached = function_exists('kv_get') ? kv_get($key) : NULL;
	if(is_array($cached) && !empty($cached['ts']) && (time() - intval($cached['ts'])) < $ttl) {
		return $cached;
	}

	$meta = array('title'=>'', 'artist'=>'', 'cover'=>'', 'summary'=>'', 'site'=>'', 'ts'=>time(), 'url'=>$cache_seed);

	if($platform === 'netease') {
		$html = my_music_http_get('https://music.163.com/song?id='.$id, 8);
		if($html !== '') {
			$og = my_music_parse_og($html);
			$meta['title']   = $og['title'];
			$meta['artist']  = my_music_guess_artist('netease', $og['title'], $og['description']);
			$meta['cover']   = $og['image'];
			$meta['summary'] = $og['description'];
			$meta['site']    = $og['site'];
		}
	} else {
		// 腾讯音乐公开单曲接口（y.qq.com 页面为 SPA，无 OG）
		$api = 'https://c.y.qq.com/v8/fcg-bin/fcg_play_single_song.fcg?'
			.($is_numeric ? 'songid='.$id : 'songmid='.$id).'&platform=yqq&format=json';
		$json = my_music_http_get($api, 8);
		$arr = function_exists('xn_json_decode') ? xn_json_decode($json) : json_decode($json, TRUE);
		$d = (is_array($arr) && isset($arr['data'][0])) ? $arr['data'][0] : NULL;
		if(is_array($d)) {
			$meta['title'] = isset($d['title']) ? $d['title'] : (isset($d['name']) ? $d['name'] : '');
			$singers = array();
			if(!empty($d['singer']) && is_array($d['singer'])) {
				foreach($d['singer'] as $s) { if(!empty($s['name'])) $singers[] = $s['name']; }
			}
			$meta['artist'] = implode(' / ', $singers);
			$albummid = isset($d['album']['mid']) ? $d['album']['mid'] : '';
			if($albummid !== '') $meta['cover'] = 'https://y.gtimg.cn/music/photo_new/T002R300x300M000'.$albummid.'.jpg';
			$meta['site'] = 'QQ音乐';
		}
	}

	$meta['title']   = my_music_clip($meta['title'], 160);
	$meta['artist']  = my_music_clip($meta['artist'], 100);
	$meta['summary'] = my_music_clip($meta['summary'], 200);

	if($ttl > 0 && ($meta['title'] !== '' || $meta['cover'] !== '')) {
		function_exists('kv_set') AND kv_set($key, $meta, $ttl);
	}
	return $meta;
}

/* ============================== 数据表 ============================== */

!defined('MY_MUSIC_SCHEMA') AND define('MY_MUSIC_SCHEMA', 2);

function my_music_db_init() {
	static $done = FALSE;
	if($done) return;
	$done = TRUE;
	global $db;
	if(empty($db)) return;
	$schema = intval(function_exists('kv_get') ? kv_get('my_music_embed_schema') : 0);
	if($schema >= MY_MUSIC_SCHEMA) return;
	$tp = $db->tablepre;
	db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_music_item` (
		`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
		`uid` int(11) unsigned NOT NULL DEFAULT '0',
		`platform` varchar(16) NOT NULL DEFAULT '',
		`pkey` varchar(64) NOT NULL DEFAULT '',
		`page_url` varchar(255) NOT NULL DEFAULT '',
		`embed_url` varchar(255) NOT NULL DEFAULT '',
		`title` varchar(200) NOT NULL DEFAULT '',
		`artist` varchar(120) NOT NULL DEFAULT '',
		`cover` varchar(255) NOT NULL DEFAULT '',
		`summary` varchar(500) NOT NULL DEFAULT '',
		`is_public` tinyint(1) unsigned NOT NULL DEFAULT '1',
		`views` int(11) unsigned NOT NULL DEFAULT '0',
		`create_date` int(11) unsigned NOT NULL DEFAULT '0',
		`update_date` int(11) unsigned NOT NULL DEFAULT '0',
		PRIMARY KEY (`id`),
		KEY `uid_date` (`uid`,`create_date`),
		KEY `public_date` (`is_public`,`create_date`),
		KEY `platform_date` (`platform`,`create_date`),
		KEY `pkey` (`pkey`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");
	db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_music_action` (
		`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
		`itemid` int(11) unsigned NOT NULL DEFAULT '0',
		`uid` int(11) unsigned NOT NULL DEFAULT '0',
		`action` varchar(8) NOT NULL DEFAULT 'like',
		`create_date` int(11) unsigned NOT NULL DEFAULT '0',
		PRIMARY KEY (`id`),
		UNIQUE KEY `item_uid_action` (`itemid`,`uid`,`action`),
		KEY `item_action` (`itemid`,`action`),
		KEY `uid_date` (`uid`,`create_date`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");
	function_exists('kv_set') AND kv_set('my_music_embed_schema', MY_MUSIC_SCHEMA);
}

function my_music_item_safe($row) {
	if(!is_array($row)) return $row;
	return $row;
}

function my_music_read($id) {
	my_music_db_init();
	$row = db_find_one('my_music_item', array('id'=>intval($id)));
	return $row ? my_music_item_safe($row) : $row;
}

function my_music_read_by_key($uid, $pkey) {
	my_music_db_init();
	$row = db_find_one('my_music_item', array('uid'=>intval($uid), 'pkey'=>(string)$pkey));
	return $row ? my_music_item_safe($row) : $row;
}

function my_music_publish($uid, $parsed, $meta, $is_public = 1) {
	my_music_db_init();
	global $time;
	$uid = intval($uid);
	if($uid <= 0 || empty($parsed['ok'])) return array('ok'=>FALSE, 'error'=>'参数错误');
	$now = $time ? intval($time) : time();

	$title   = my_music_clip(isset($meta['title']) ? $meta['title'] : '', 180);
	$artist  = my_music_clip(isset($meta['artist']) ? $meta['artist'] : '', 110);
	$summary = my_music_clip(isset($meta['summary']) ? $meta['summary'] : '', 480);
	$cover   = my_music_clip(isset($meta['cover']) ? $meta['cover'] : '', 255);
	if(!preg_match('#^https?://#i', $cover)) $cover = '';
	$title === '' AND $title = '未命名音乐';

	$arr = array(
		'uid'         => $uid,
		'platform'    => (string)$parsed['platform'],
		'pkey'        => (string)$parsed['key'],
		'page_url'    => my_music_clip($parsed['page_url'], 255),
		'embed_url'   => my_music_clip($parsed['embed_url'], 255),
		'title'       => $title,
		'artist'      => $artist,
		'cover'       => $cover,
		'summary'     => $summary,
		'is_public'   => $is_public ? 1 : 0,
		'update_date' => $now,
	);

	$exist = my_music_read_by_key($uid, $parsed['key']);
	if($exist) {
		db_update('my_music_item', array('id'=>intval($exist['id'])), $arr);
		return array('ok'=>TRUE, 'id'=>intval($exist['id']), 'updated'=>TRUE);
	}
	$arr['views'] = 0;
	$arr['create_date'] = $now;
	$id = db_insert('my_music_item', $arr);
	if(!$id) return array('ok'=>FALSE, 'error'=>'保存失败');
	return array('ok'=>TRUE, 'id'=>intval($id), 'updated'=>FALSE);
}

function my_music_delete($id, $uid, $gid) {
	my_music_db_init();
	$id = intval($id);
	$row = my_music_read($id);
	if(empty($row)) return TRUE;
	if(intval($row['uid']) !== intval($uid) && intval($gid) !== 1) return FALSE;
	return db_delete('my_music_item', array('id'=>$id));
}

function my_music_set_public($id, $v) {
	my_music_db_init();
	return db_update('my_music_item', array('id'=>intval($id)), array('is_public'=>intval($v) ? 1 : 0));
}

function my_music_count($cond = array()) {
	my_music_db_init();
	return db_count('my_music_item', $cond);
}

function my_music_list($cond = array(), $page = 1, $pagesize = 20, $order = 'new') {
	my_music_db_init();
	$page = max(1, intval($page));
	$pagesize = max(1, intval($pagesize));
	$orderby = ($order === 'hot') ? array('views'=>-1, 'id'=>-1) : array('id'=>-1);
	$list = db_find('my_music_item', $cond, $orderby, $page, $pagesize);
	return $list ? $list : array();
}

// 关键词搜索（标题或歌手），返回列表 / 总数
function my_music_search($q, $platform = '', $page = 1, $pagesize = 20, $order = 'new', $public_only = TRUE) {
	my_music_db_init();
	global $db;
	if(empty($db)) return array();
	$tp = $db->tablepre;
	$where = $public_only ? 'is_public=1' : '1=1';
	if($platform !== '') $where .= " AND platform='".addslashes($platform)."'";
	$q = trim((string)$q);
	if($q !== '') {
		$like = addslashes($q);
		$where .= " AND (title LIKE '%$like%' OR artist LIKE '%$like%')";
	}
	$orderby = ($order === 'hot') ? 'views DESC, id DESC' : 'id DESC';
	$page = max(1, intval($page));
	$pagesize = max(1, intval($pagesize));
	$offset = ($page - 1) * $pagesize;
	$rows = db_sql_find("SELECT * FROM `{$tp}my_music_item` WHERE $where ORDER BY $orderby LIMIT $offset,$pagesize");
	return $rows ? $rows : array();
}

function my_music_search_count($q, $platform = '', $public_only = TRUE) {
	my_music_db_init();
	global $db;
	if(empty($db)) return 0;
	$tp = $db->tablepre;
	$where = $public_only ? 'is_public=1' : '1=1';
	if($platform !== '') $where .= " AND platform='".addslashes($platform)."'";
	$q = trim((string)$q);
	if($q !== '') {
		$like = addslashes($q);
		$where .= " AND (title LIKE '%$like%' OR artist LIKE '%$like%')";
	}
	$row = db_sql_find_one("SELECT COUNT(*) c FROM `{$tp}my_music_item` WHERE $where");
	return $row ? intval($row['c']) : 0;
}

// 同平台的相关音乐
function my_music_related($item, $limit = 6) {
	my_music_db_init();
	if(empty($item)) return array();
	$limit = max(1, min(12, intval($limit)));
	$list = db_find('my_music_item', array('is_public'=>1, 'platform'=>(string)$item['platform']), array('id'=>-1), 1, $limit + 1);
	$out = array();
	foreach((array)$list as $r) {
		if(intval($r['id']) === intval($item['id'])) continue;
		$out[] = $r;
		if(count($out) >= $limit) break;
	}
	return $out;
}

/* ============================== 互动 ============================== */

function my_music_action_toggle($itemid, $uid, $action = 'like') {
	my_music_db_init();
	global $db, $time;
	$itemid = intval($itemid); $uid = intval($uid);
	$action = in_array($action, array('like','fav'), TRUE) ? $action : 'like';
	$res = array('active'=>FALSE, 'changed'=>FALSE, 'count'=>0);
	if($itemid <= 0 || $uid <= 0 || empty($db)) return $res;
	$tp = $db->tablepre;
	$table = "{$tp}my_music_action";
	$act = addslashes($action);
	$del = db_exec("DELETE FROM `$table` WHERE itemid=$itemid AND uid=$uid AND action='$act'");
	if($del > 0) {
		$res['active'] = FALSE; $res['changed'] = TRUE;
	} else {
		$now = $time ? intval($time) : time();
		$ins = db_exec("INSERT IGNORE INTO `$table` (itemid,uid,action,create_date) VALUES ($itemid,$uid,'$act',$now)");
		$res['active'] = TRUE; $res['changed'] = ($ins > 0);
	}
	$res['count'] = intval(db_count('my_music_action', array('itemid'=>$itemid, 'action'=>$action)));
	return $res;
}

// 为一批音乐补齐作者与互动数据（批量，避免 N+1），返回 array('acts','authors')
function my_music_enrich($list, $uid) {
	$ids = array();
	$uids = array();
	foreach((array)$list as $it) {
		$ids[] = intval($it['id']);
		if(!empty($it['uid'])) $uids[] = intval($it['uid']);
	}
	$acts = my_music_action_bulk($ids, $uid);
	$authors = (function_exists('user_read_cache_bulk') && $uids) ? user_read_cache_bulk(array_values(array_unique($uids))) : array();
	return array('acts'=>$acts, 'authors'=>$authors);
}

function my_music_action_bulk($ids, $uid = 0) {
	my_music_db_init();
	$out = array('like'=>array(), 'fav'=>array(), 'mine'=>array());
	$ids = array_values(array_filter(array_map('intval', (array)$ids)));
	if(!$ids) return $out;
	global $db;
	if(empty($db)) return $out;
	$tp = $db->tablepre;
	$in = implode(',', $ids);
	$rows = db_sql_find("SELECT itemid,action,COUNT(*) c FROM `{$tp}my_music_action` WHERE itemid IN ($in) GROUP BY itemid,action");
	foreach((array)$rows as $r) { $out[$r['action']][intval($r['itemid'])] = intval($r['c']); }
	$uid = intval($uid);
	if($uid > 0) {
		$rows2 = db_sql_find("SELECT itemid,action FROM `{$tp}my_music_action` WHERE itemid IN ($in) AND uid=$uid");
		foreach((array)$rows2 as $r) { $out['mine'][intval($r['itemid'])][$r['action']] = 1; }
	}
	return $out;
}

function my_music_view_inc($id) {
	my_music_db_init();
	$id = intval($id);
	db_update('my_music_item', array('id'=>$id), array('views+'=>1));
}

/* ============================ 发布到论坛 ============================ */

function my_music_post_thread($item, $fid, $uid) {
	if(empty($item) || !is_array($item)) return array('ok'=>FALSE, 'error'=>'内容不存在');
	if(!function_exists('thread_create') || !function_exists('forum_read')) return array('ok'=>FALSE, 'error'=>'缺少论坛发帖能力');
	$fid = intval($fid);
	$forum = forum_read($fid);
	if(empty($forum)) return array('ok'=>FALSE, 'error'=>'目标版块不存在');
	if(!function_exists('forum_access_user') || !forum_access_user($fid, $GLOBALS['gid'], 'allowthread')) {
		return array('ok'=>FALSE, 'error'=>'您没有在该版块发帖的权限');
	}
	$pm = my_music_platform_meta($item['platform']);
	$subject = '【原创音乐】'.(string)$item['title'].($item['artist'] !== '' ? ' - '.$item['artist'] : '');
	$subject = function_exists('xn_substr') ? xn_substr($subject, 0, 128) : substr($subject, 0, 128);

	$md = '';
	if($item['cover'] !== '') $md .= '!['.$item['title'].']('.$item['cover'].')'."\n\n";
	$md .= '**'.$pm['name'].'** · '.$item['title'].($item['artist'] !== '' ? ' — '.$item['artist'] : '')."\n\n";
	if($item['summary'] !== '') $md .= '> '.$item['summary']."\n\n";
	$md .= '[▶ 去收听 / 查看]('.$item['page_url'].')'."\n";

	global $time;
	$arr = array(
		'fid'     => $fid,
		'uid'     => intval($uid),
		'subject' => $subject,
		'message' => $md,
		'time'    => $time ? intval($time) : time(),
		'longip'  => function_exists('ip') ? ip2long(ip()) : 0,
		'doctype' => 2,
	);
	$pid = 0;
	$tid = thread_create($arr, $pid);
	if($tid === FALSE) return array('ok'=>FALSE, 'error'=>'发布失败');
	return array('ok'=>TRUE, 'tid'=>intval($tid));
}

/* ============================ 内容广场同步 ============================ */

function my_music_hub_available() {
	return function_exists('my_ai_hub_publish') && function_exists('my_ai_hub_types');
}

// 确保 hub 类型注册表包含本插件的音乐类型（幂等，仅在需要时写）
function my_music_ensure_hub_type($type) {
	if(!my_music_hub_available()) return;
	$types = my_ai_hub_types();
	if(isset($types[$type])) return;
	$setting = kv_get('my_ai_hub_setting');
	if(!is_array($setting)) $setting = array();
	$reg = array();
	if(!empty($setting['type_registry'])) {
		$j = xn_json_decode($setting['type_registry']);
		if(is_array($j)) $reg = $j;
	}
	$reg[$type] = array('name'=>'原创音乐', 'icon'=>'icon-headphones', 'color'=>'#4f46e5');
	$setting['type_registry'] = xn_json_encode($reg);
	kv_set('my_ai_hub_setting', $setting);
}

function my_music_hub_sync($item) {
	$setting = my_music_setting();
	if(empty($setting['hub_sync']) || !my_music_hub_available()) return;
	$type = $setting['hub_type'];
	my_music_ensure_hub_type($type);
	my_ai_hub_publish(array(
		'type'       => $type,
		'ref_id'     => intval($item['id']),
		'uid'        => intval($item['uid']),
		'title'      => $item['title'],
		'summary'    => $item['summary'],
		'cover'      => $item['cover'],
		'tags'       => array(my_music_platform_meta($item['platform'])['short']),
		'body_md'    => '**'.$item['title'].'**'.($item['artist'] !== '' ? ' — '.$item['artist'] : '')."\n\n".'[▶ 收听原曲]('.$item['page_url'].')',
		'source_url' => url('music-view-'.intval($item['id'])),
		'payload'    => array('platform'=>$item['platform'], 'embed_url'=>$item['embed_url'], 'page_url'=>$item['page_url']),
		'is_public'  => intval($item['is_public']) ? 1 : 0,
	));
}

/* ============================ 限频 / 审核 ============================ */

function my_music_rate_ok($uid) {
	$setting = my_music_setting();
	$limit = intval($setting['rate_per_hour']);
	if($limit <= 0) return TRUE;
	if(!function_exists('xn_rate_hit')) return TRUE;
	$key = 'music_'.($uid > 0 ? $uid : md5(ip()));
	$n = xn_rate_hit('music_pub', $key, 3600);
	return intval($n) <= $limit;
}

// 论坛音乐卡富信息接口的限频（比发布宽松，按 IP）
function my_music_meta_rate_ok($limit = 1200) {
	if(!function_exists('xn_rate_hit')) return TRUE;
	$n = xn_rate_hit('music_meta', md5(function_exists('ip') ? ip() : '0'), 3600);
	return intval($n) <= $limit;
}

function my_music_moderate($text) {
	$setting = my_music_setting();
	$text = (string)$text;
	if($text === '') return TRUE;
	$block = trim((string)$setting['block_words']);
	if($block === '') return TRUE;
	foreach(preg_split('#[\r\n,，|]+#', $block) as $w) {
		$w = trim($w);
		if($w !== '' && mb_stripos($text, $w) !== FALSE) return FALSE;
	}
	return TRUE;
}

} // function_exists('my_music_defaults')
