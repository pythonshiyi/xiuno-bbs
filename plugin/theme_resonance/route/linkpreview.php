<?php
!defined('DEBUG') AND exit('Forbidden.');

// ============================================================
// Resonance (棱镜) —— 链接预览（服务端抓取 OG 元信息）
// GET ?linkpreview.htm&url=https://example.com/article
//   - 仅允许 http(s) 且通过 SSRF 校验（禁止内网/保留地址）
//   - 结果 KV 缓存 7 天；按 IP 简单限频
// ============================================================

if(!function_exists('theme_resonance_setting')) {
	include_once APP_PATH.'plugin/theme_resonance/model/theme.func.php';
}
$setting = theme_resonance_setting();
if(empty($setting['enable_link_preview'])) message(-1, '链接预览未开启');

if(!function_exists('tp_meta_props')) {
	function tp_meta_props($tag) {
		$props = array();
		if(preg_match_all('#\b(property|name|content)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#is', $tag, $mm, PREG_SET_ORDER)) {
			foreach($mm as $a) {
				$val = '';
				if(isset($a[3]) && $a[3] !== '') $val = $a[3];
				elseif(isset($a[4]) && $a[4] !== '') $val = $a[4];
				elseif(isset($a[5])) $val = $a[5];
				$props[strtolower($a[1])] = $val;
			}
		}
		return $props;
	}
}
if(!function_exists('tp_meta')) {
	function tp_meta($html, $keys) {
		if(preg_match_all('#<meta\b[^>]*>#is', $html, $ms)) {
			foreach($ms[0] as $tag) {
				$p = tp_meta_props($tag);
				$name = isset($p['property']) ? strtolower($p['property']) : (isset($p['name']) ? strtolower($p['name']) : '');
				if(in_array($name, $keys, TRUE) && isset($p['content']) && $p['content'] !== '') return $p['content'];
			}
		}
		return '';
	}
}
if(!function_exists('tp_clean')) {
	function tp_clean($s, $len) {
		$s = trim(strip_tags(html_entity_decode((string)$s, ENT_QUOTES, 'UTF-8')));
		$s = preg_replace('#\s+#u', ' ', $s);
		if(function_exists('mb_substr')) $s = mb_substr($s, 0, $len, 'UTF-8');
		else $s = substr($s, 0, $len);
		return $s;
	}
}

// 禁止跟随跳转的抓取，防止用 302 绕过 SSRF 校验
if(!function_exists('tp_fetch')) {
	function tp_fetch($url, $timeout = 8) {
		$ctx = stream_context_create(array(
			'http' => array(
				'method'          => 'GET',
				'timeout'         => $timeout,
				'follow_location' => 0,
				'max_redirects'   => 0,
				'ignore_errors'   => true,
				'header'          => "User-Agent: Mozilla/5.0 (compatible; ResonanceBot/1.0)\r\nAccept: text/html,application/xhtml+xml\r\n",
			),
			'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
		));
		$s = @file_get_contents($url, false, $ctx, 0, 320000);
		$headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : array();
		if(isset($headers[0]) && preg_match('#HTTP/\S+\s+(3\d\d)#', $headers[0])) return '';
		return is_string($s) ? $s : '';
	}
}
if(!function_exists('tp_resolve_url')) {
	function tp_resolve_url($base, $rel) {
		$b = parse_url($base);
		if(empty($b['scheme']) || empty($b['host'])) return '';
		$scheme = $b['scheme']; $host = $b['host'];
		$port = isset($b['port']) ? ':'.intval($b['port']) : '';
		if(substr($rel, 0, 2) === '//') return $scheme.':'.$rel;
		if(substr($rel, 0, 1) === '/') return $scheme.'://'.$host.$port.$rel;
		$path = isset($b['path']) ? $b['path'] : '/';
		$dir = substr($path, 0, strrpos($path, '/') + 1);
		$parts = array();
		foreach(explode('/', $dir.$rel) as $seg) {
			if($seg === '' || $seg === '.') continue;
			if($seg === '..') { array_pop($parts); continue; }
			$parts[] = $seg;
		}
		return $scheme.'://'.$host.$port.'/'.implode('/', $parts);
	}
}

$url = trim((string)param('url', '', FALSE));
if($url === '' || strlen($url) > 2048 || !preg_match('#^https?://#i', $url)) {
	message(-1, '无效的链接');
}
if(!function_exists('xn_http_url_check') || !xn_http_url_check($url)) {
	message(-1, '该链接不被允许解析');
}

// ---- 简单限频：每 IP 每分钟最多 30 次 ----
$ip = function_exists('ip') ? ip() : (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0');
$rlkey = 'theme_resonance_lp_rl_' . md5($ip);
$rl = function_exists('kv_get') ? kv_get($rlkey) : NULL;
$now = time();
if(!is_array($rl) || !isset($rl['t']) || ($now - intval($rl['t'])) > 60) $rl = array('t' => $now, 'n' => 0);
$rl['n'] = intval($rl['n']) + 1;
if(function_exists('kv_set')) kv_set($rlkey, $rl, 120);
if($rl['n'] > 30) message(-1, '请求过于频繁，请稍后再试');

// ---- 缓存命中 ----
$ckey = 'theme_resonance_lp_' . md5($url);
$cached = function_exists('kv_get') ? kv_get($ckey) : NULL;
if(is_array($cached) && !empty($cached['ts']) && ($now - intval($cached['ts'])) < 604800 && isset($cached['data'])) {
	message(0, $cached['data']);
}

// ---- 抓取（8s 超时，不跟随跳转，仅解析前 300KB）----
$html = tp_fetch($url, 8);
if(!is_string($html) || $html === '') message(-1, '无法获取链接内容');
$html = substr($html, 0, 300000);

// ---- 解析 OG / Twitter / 常规元信息 ----
$title = tp_meta($html, array('og:title', 'twitter:title'));
if($title === '' && preg_match('#<title[^>]*>(.*?)</title>#is', $html, $tm)) $title = $tm[1];
$desc = tp_meta($html, array('og:description', 'twitter:description', 'description'));
$image = tp_meta($html, array('og:image', 'og:image:url', 'twitter:image'));
$site = tp_meta($html, array('og:site_name'));

$parts = parse_url($url);
$host = isset($parts['host']) ? $parts['host'] : '';
if($site === '') $site = $host;

// 补全相对图片地址（正确解析 ../）
if($image !== '' && !preg_match('#^https?://#i', $image)) {
	$resolved = tp_resolve_url($url, $image);
	$image = $resolved !== '' ? $resolved : '';
}

$data = array(
	'url'         => $url,
	'host'        => $host,
	'title'       => tp_clean($title, 140),
	'description' => tp_clean($desc, 220),
	'image'       => preg_match('#^https?://#i', $image) ? $image : '',
	'site'        => tp_clean($site, 60),
);

if($data['title'] === '' && $data['description'] === '' && $data['image'] === '') {
	message(-1, '未找到可预览的信息');
}

if(function_exists('kv_set')) kv_set($ckey, array('ts' => $now, 'data' => $data), 604800);
message(0, $data);
