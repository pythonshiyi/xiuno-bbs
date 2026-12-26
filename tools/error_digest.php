<?php
/*
 * Xiuno BBS 错误日志摘要告警（CLI，cron 每小时）
 *
 * 扫描 log/YYYYMM/php_error.php 中上次检查后的新错误，汇总后邮件告警。
 * 状态文件：默认 tmp/error_digest.state（可用环境变量 XIUNO_ERROR_DIGEST_STATE 覆盖）
 * 用法：php tools/error_digest.php
 */

define('APP_PATH', dirname(__DIR__) . '/');

$conf = include APP_PATH . 'conf/conf.php';
foreach(array('tmp_path', 'log_path') as $__k) {
	if(!empty($conf[$__k]) && substr($conf[$__k], 0, 2) === './') $conf[$__k] = APP_PATH . substr($conf[$__k], 2);
}
if(!defined('MAIL_FROM_NAME')) define('MAIL_FROM_NAME', isset($conf['sitename']) ? $conf['sitename'] : 'Xiuno BBS');
$host = isset($conf['sitename']) ? $conf['sitename'] : 'Xiuno BBS';

$logdir = rtrim((string)$conf['log_path'], '/');
if(substr($logdir, 0, 2) === './') $logdir = APP_PATH . substr($logdir, 2);

$statefile = getenv('XIUNO_ERROR_DIGEST_STATE') ?: (rtrim($conf['tmp_path'], '/') . '/error_digest.state');
$now = time();
$last = is_file($statefile) ? intval(trim((string)file_get_contents($statefile))) : $now - 3600;
if($last <= 0) $last = $now - 3600;

$found = array();
$groups = array();
$files = array_merge((array)glob($logdir . '/*/php_error.php*'), (array)glob($logdir . '/*/db_error.php*'));
if($files) {
	foreach($files as $f) {
		$kind = (strpos($f, 'db_error') !== FALSE) ? 'DB' : 'PHP';
		$lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if(!$lines) continue;
		foreach($lines as $line) {
			$p = explode("\t", $line);
			if(count($p) < 6) continue;
			$ts = strtotime($p[1]);
			if($ts === false || $ts <= $last) continue;
			$url = isset($p[3]) ? $p[3] : '';
			$msg = '['.$kind.'] '.(isset($p[5]) ? $p[5] : '');
			$found[] = array('ts' => $p[1], 'url' => $url, 'msg' => $msg, 'kind' => $kind);
			$key = $kind.'|'.preg_replace('#\d+#', 'N', substr($msg, 0, 160));
			if(!isset($groups[$key])) $groups[$key] = array('n' => 0, 'sample' => $msg, 'url' => $url, 'kind' => $kind);
			$groups[$key]['n']++;
		}
	}
}

// 推进状态（始终置为当前时间，避免重复告警）
@file_put_contents($statefile, (string)$now);

if(!$found) {
	echo date('Y-m-d H:i:s') . " 无新错误" . PHP_EOL;
	exit(0);
}

$total = count($found);
$body = '<h3>' . htmlspecialchars($host, ENT_QUOTES) . ' 错误日志告警</h3>';
$body .= '<p>检查周期：' . date('Y-m-d H:i:s', $last) . ' ~ ' . date('Y-m-d H:i:s') . '，新增 <b>' . $total . '</b> 条。</p>';
$body .= '<p>按类型聚合（前 30）：</p><ul>';
$i = 0;
foreach($groups as $g) {
	if($i++ >= 30) break;
	$body .= '<li>' . $g['n'] . ' 次 · <code>' . htmlspecialchars($g['url'], ENT_QUOTES) . '</code><br>'
		. htmlspecialchars(substr($g['sample'], 0, 300), ENT_QUOTES) . '</li>';
}
$body .= '</ul><p>详见服务器 <code>' . htmlspecialchars($logdir, ENT_QUOTES) . '/YYYYMM/{php_error,db_error}.php</code>。</p>';

require_once __DIR__ . '/lib_mail.php';
$err = '';
if(tools_send_mail('[' . $host . '] 错误日志告警（' . $total . ' 条）', $body, $err)) {
	echo date('Y-m-d H:i:s') . " 已发送告警（$total 条）" . PHP_EOL;
} else {
	echo date('Y-m-d H:i:s') . " 告警发送失败：$err" . PHP_EOL;
}
