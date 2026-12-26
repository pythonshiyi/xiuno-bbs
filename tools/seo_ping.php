<?php
/*
 * SEO 主动提交：IndexNow（Bing/Yandex 等）、百度普通收录、Sitemap Ping
 *
 * 配置（任选其一）：
 *   1) 环境变量：SEO_INDEXNOW_KEY / SEO_BAIDU_TOKEN / SEO_SITE_URL
 *   2) conf/seo.conf.php 返回数组：array('indexnow_key'=>'xxx','baidu_token'=>'xxx','site_url'=>'https://example.com')
 * 用法：
 *   php tools/seo_ping.php            # 按配置提交 sitemap 内全部 URL
 *   php tools/seo_ping.php --indexnow # 仅 IndexNow
 *   php tools/seo_ping.php --baidu    # 仅百度
 *   php tools/seo_ping.php --sitemap  # 仅 Sitemap Ping
 */
if(PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
define('APP_PATH', dirname(__DIR__).'/');

$conf = @include APP_PATH.'conf/seo.conf.php';
if(!is_array($conf)) $conf = array();
$site = rtrim((string)(getenv('SEO_SITE_URL') ?: (isset($conf['site_url']) ? $conf['site_url'] : '')), '/');
if($site === '') { fwrite(STDERR, "未配置 SEO_SITE_URL / conf/seo.conf.php site_url\n"); exit(1); }
$key = trim((string)(getenv('SEO_INDEXNOW_KEY') ?: (isset($conf['indexnow_key']) ? $conf['indexnow_key'] : '')));
$token = trim((string)(getenv('SEO_BAIDU_TOKEN') ?: (isset($conf['baidu_token']) ? $conf['baidu_token'] : '')));

$args = isset($argv) ? array_slice($argv, 1) : array();
$only = '';
foreach($args as $a) {
	if(in_array($a, array('--indexnow','--baidu','--sitemap'), TRUE)) $only = ltrim($a, '-');
}
$sitemap_url = $site.'/?sitemap.htm';
$urls = array();

function seo_ping_http($url, $method = 'GET', $body = '', $headers = array(), $timeout = 15) {
	$ch = curl_init($url);
	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CUSTOMREQUEST => $method,
		CURLOPT_TIMEOUT => $timeout,
		CURLOPT_CONNECTTIMEOUT => 8,
		CURLOPT_SSL_VERIFYPEER => true,
		CURLOPT_SSL_VERIFYHOST => 2,
		CURLOPT_HTTPHEADER => $headers,
	));
	if($body !== '') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
	$res = curl_exec($ch);
	$code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
	$err = curl_error($ch);
	PHP_VERSION_ID < 80000 AND curl_close($ch);
	return array('code'=>$code, 'body'=>$res === false ? '' : $res, 'error'=>$err);
}

if($only === '' || $only === 'indexnow' || $only === 'baidu') {
	$ch = curl_init($sitemap_url);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>15, CURLOPT_CONNECTTIMEOUT=>8));
	$xml = curl_exec($ch);
	PHP_VERSION_ID < 80000 AND curl_close($ch);
	if(is_string($xml) && preg_match_all('#<loc>\s*([^<]+)\s*</loc>#i', $xml, $m)) {
		foreach($m[1] as $u) {
			$u = html_entity_decode(trim($u), ENT_QUOTES, 'UTF-8');
			if($u !== '') $urls[] = $u;
		}
	}
	if(!$urls) {
		echo "未读取到 sitemap URL（$sitemap_url），请检查站点可访问性。\n";
		exit(1);
	}
	echo 'sitemap URLs: '.count($urls)."\n";
}

if($only === '' || $only === 'indexnow') {
	if($key === '') {
		echo "IndexNow 跳过：未配置 SEO_INDEXNOW_KEY（conf/seo.conf.php 或环境变量）。\n";
	} else {
		$keyfile = APP_PATH.$key.'.txt';
		if(!is_file($keyfile)) @file_put_contents($keyfile, $key);
		$payload = json_encode(array('host'=>parse_url($site, PHP_URL_HOST), 'key'=>$key, 'keyLocation'=>$site.'/'.$key.'.txt', 'urlList'=>array_slice($urls, 0, 10000)), JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
		$endpoints = (isset($conf['indexnow_endpoints']) && is_array($conf['indexnow_endpoints'])) ? $conf['indexnow_endpoints'] : array('https://api.indexnow.org/indexnow', 'https://www.bing.com/indexnow');
		foreach($endpoints as $ep) {
			$r = seo_ping_http($ep, 'POST', $payload, array('Content-Type: application/json; charset=utf-8'));
			echo 'IndexNow '.$ep.' => HTTP '.$r['code'].($r['error'] !== '' ? ' '.$r['error'] : '')."\n";
		}
	}
}

if($only === '' || $only === 'baidu') {
	if($token === '') {
		echo "百度提交跳过：未配置 SEO_BAIDU_TOKEN。\n";
	} else {
		$body = implode("\n", array_slice($urls, 0, 2000));
		$endpoint = 'http://data.zz.baidu.com/urls?site='.rawurlencode($site).'&token='.rawurlencode($token);
		$r = seo_ping_http($endpoint, 'POST', $body, array('Content-Type: text/plain'));
		echo 'Baidu static submit => HTTP '.$r['code'].' '.substr((string)$r['body'], 0, 200)."\n";
	}
}

if($only === '' || $only === 'sitemap') {
	foreach(array('https://www.bing.com/ping?sitemap=', 'https://www.google.com/ping?sitemap=') as $base) {
		$r = seo_ping_http($base.rawurlencode($sitemap_url), 'GET');
		echo 'SitemapPing '.$base.' => HTTP '.$r['code'].($r['error'] !== '' ? ' '.$r['error'] : '')."\n";
	}
}
