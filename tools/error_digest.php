<?php
/*
 * AIHI.TOP 错误日志摘要告警（CLI，cron 每小时）
 *
 * 扫描 log/YYYYMM/php_error.php 中上次检查后的新错误，汇总后邮件告警。
 * 状态文件：/www/backup/aihi/error_digest.state（保存上次处理时间戳）
 * 用法：php tools/error_digest.php
 */

define('APP_PATH', '/www/wwwroot/aihi.top/');
define('MAIL_FROM_NAME', 'AIHI.TOP');

$conf = include APP_PATH . 'conf/conf.php';
$host = isset($conf['sitename']) ? $conf['sitename'] : 'AIHI.TOP';

$logdir = rtrim((string)$conf['log_path'], '/');
if(substr($logdir, 0, 2) === './') $logdir = APP_PATH . substr($logdir, 2);

$statefile = '/www/backup/aihi/error_digest.state';
$now = time();
$last = is_file($statefile) ? intval(trim((string)file_get_contents($statefile))) : $now - 3600;
if($last <= 0) $last = $now - 3600;

$found = array();
$groups = array();
$files = glob($logdir . '/*/php_error.php');
if($files) {
	foreach($files as $f) {
		$lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if(!$lines) continue;
		foreach($lines as $line) {
			$p = explode("\t", $line);
			if(count($p) < 6) continue;
			$ts = strtotime($p[1]);
			if($ts === false || $ts <= $last) continue;
			$url = isset($p[3]) ? $p[3] : '';
			$msg = isset($p[5]) ? $p[5] : '';
			$found[] = array('ts' => $p[1], 'url' => $url, 'msg' => $msg);
			$key = preg_replace('#\d+#', 'N', substr($msg, 0, 160));
			if(!isset($groups[$key])) $groups[$key] = array('n' => 0, 'sample' => $msg, 'url' => $url);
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
$body .= '</ul><p>详见服务器 <code>' . htmlspecialchars($logdir, ENT_QUOTES) . '/YYYYMM/php_error.php</code>。</p>';

require_once __DIR__ . '/lib_mail.php';
$err = '';
if(tools_send_mail('[' . $host . '] 错误日志告警（' . $total . ' 条）', $body, $err)) {
	echo date('Y-m-d H:i:s') . " 已发送告警（$total 条）" . PHP_EOL;
} else {
	echo date('Y-m-d H:i:s') . " 告警发送失败：$err" . PHP_EOL;
}
