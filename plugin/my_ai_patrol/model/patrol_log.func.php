<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * AI巡逻卫士 —— 日志库
 * 日志文件使用 .php 扩展名并带 <?php exit; 头，防止被直接下载泄露（IP / UA / 内容）。
 */

function patrol_log_dir() {
	return APP_PATH.'log/';
}

function patrol_log_file($date) {
	return patrol_log_dir().'patrol_'.$date.'.php';
}

// 写一条巡逻日志
function patrol_log_create($action, $reason, $extra = array()) {
	global $longip, $time;
	$now = !empty($time) ? $time : time();
	$uid = isset($GLOBALS['uid']) ? intval($GLOBALS['uid']) : 0;

	$log_data = array(
		'time'   => date('Y-m-d H:i:s', $now),
		'ip'     => !empty($longip) ? long2ip($longip) : (function_exists('ip') ? ip() : ''),
		'uid'    => $uid,
		'action' => $action,
		'reason' => $reason,
		'ua'     => isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '',
		'url'    => isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '',
	);
	if(!empty($extra)) {
		$log_data = array_merge($log_data, $extra);
	}

	$log_line = json_encode($log_data, JSON_UNESCAPED_UNICODE);
	if($log_line === FALSE) return FALSE;

	$file = patrol_log_file(date('Ymd', $now));
	$dir = dirname($file);
	!is_dir($dir) AND @mkdir($dir, 0755, TRUE);

	// 首次创建写入防护头，避免 .php 日志被 Web 直接读取
	if(!is_file($file)) {
		@file_put_contents($file, "<?php exit;?>\n", LOCK_EX);
	}
	return @file_put_contents($file, $log_line."\n", FILE_APPEND | LOCK_EX);
}

// 读取某天的日志（倒序），兼容旧的 .log 明文文件
function patrol_log_read($date) {
	$date = preg_replace('/\D/', '', (string)$date);
	if(empty($date)) return array();

	$files = array(
		patrol_log_file($date),
		patrol_log_dir().'patrol_'.$date.'.log',
	);

	$logs = array();
	foreach($files as $file) {
		if(!is_file($file)) continue;
		$lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if(!$lines) continue;
		foreach($lines as $line) {
			$line = trim($line);
			if($line === '' || strpos($line, '<?php') === 0) continue;
			$data = json_decode($line, TRUE);
			if(!is_array($data) && function_exists('xn_json_decode')) {
				$data = xn_json_decode($line);
			}
			if(!is_array($data)) {
				$data = array('time'=>'Unknown', 'action'=>'PARSE_ERROR', 'reason'=>'Log line corrupted', 'raw'=>htmlspecialchars($line));
			}
			$logs[] = $data;
		}
	}
	return array_reverse($logs);
}

// 列出有日志的日期（降序，最多 $limit 个）
function patrol_log_dates($limit = 60) {
	$dates = array();
	foreach(glob(patrol_log_dir().'patrol_*.*') as $file) {
		if(preg_match('/patrol_(\d{8})\.(php|log)$/', basename($file), $m)) {
			$dates[$m[1]] = TRUE;
		}
	}
	$dates = array_keys($dates);
	rsort($dates);
	return array_slice($dates, 0, intval($limit));
}
