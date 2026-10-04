<?php
/*
 * 净化器对比工具：同一段 HTML 分别经旧引擎(HTML_White) 与 HTMLPurifier 处理，打印差异。
 * 用途：在开启 conf['htmlpurifier_on']=1 之前评估渲染差异。
 * 用法：php tools/purify_compare.php [file.html]   （缺省使用内置样例）
 */

define('APP_PATH', '/www/wwwroot/aihi.top/');
define('XIUNOPHP_PATH', APP_PATH . 'xiunophp/');
define('DEBUG', 0);

$conf = include APP_PATH . 'conf/conf.php';
if(substr((string)$conf['tmp_path'], 0, 2) === './') $conf['tmp_path'] = APP_PATH . substr($conf['tmp_path'], 2);
$GLOBALS['conf'] = $conf;

include APP_PATH . 'vendor/autoload.php';
include APP_PATH . 'model/misc.func.php';

$samples = isset($argv[1]) && is_file($argv[1])
	? array(file_get_contents($argv[1]))
	: array(
		'<p>hello <b>world</b></p>',
		'<img src="https://x/y.png" onerror="alert(1)">',
		'<a href="https://ok.com" target="_blank">ok</a>',
		'<video controls src="https://x/a.mp4"><source src="https://x/a.mp4" type="video/mp4"></video>',
		'<iframe src="https://www.youtube.com/embed/abc"></iframe>',
		'<iframe src="https://evil.com/x"></iframe>',
		'<double>d</double> <mark>m</mark> <s>s</s> <sup>x</sup> <sub>y</sub>',
		'<div style="text-align:center;color:#f00;display:flex;border-radius:8px">x</div>',
		'<table><tr><td colspan="2">a</td></tr></table>',
		'<svg/onload=alert(1)>',
		'<img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==">',
	);

foreach($samples as $i => $html) {
	$GLOBALS['conf']['htmlpurifier_on'] = 0;
	$old = xn_html_safe($html, array());
	$GLOBALS['conf']['htmlpurifier_on'] = 1;
	$new = xn_html_safe($html, array());
	$flag = ($old === $new) ? '  ' : '* ';
	printf("%s[%d] IN : %s\n   OLD: %s\n   NEW: %s\n\n", $flag, $i, $html, $old, $new);
}
