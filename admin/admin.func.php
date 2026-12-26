<?php

// hook admin_func_start.php

// 有部分用户
define('XN_ADMIN_BIND_IP', array_value($conf, 'admin_bind_ip'));

function admin_token_check() {
	global $longip, $time, $useragent, $conf;
	$useragent_md5 = md5($useragent);
	
	//$key = md5($longip.$useragent_md5.$conf['auth_key']); // 有些环境是动态 IP
	$key = md5((XN_ADMIN_BIND_IP ? $longip : '').$useragent_md5.xn_key());
	
	// hook admin_token_check_start.php
	
	$admin_token = param('bbs_admin_token');
	if(empty($admin_token)) {
		$_REQUEST[0] = 'index';
		$_REQUEST[1] = 'login';
	} else {
		$s = xn_decrypt($admin_token, $key);
		if(empty($s)) {
			setcookie('bbs_admin_token', '', 0, '', '', '', TRUE);
			//message(-1, lang('admin_token_error'));
			message(-1, lang('admin_token_expiry'));
		}
		list($_ip, $_time) = explode("\t", $s);
		
		// 后台超过 3600 自动退出。
		// Background / more than 3600 automatic withdrawal.
		//if($_ip != $longip || $time - $_time > 3600) {
		if((XN_ADMIN_BIND_IP && $_ip != $longip || !XN_ADMIN_BIND_IP) && $time - $_time > 3600) {
			setcookie('bbs_admin_token', '', 0, '', '', '', TRUE);
			message(-1, lang('admin_token_expiry'));
		}
		
		// 超过半小时，重新发新令牌，防止过期
		// More than half an hour, reset a new token, prevent expired
		if($time - $_time > 1800) {
			admin_token_set();
		}
	}
	// hook admin_token_check_end.php
}

function admin_token_set() {
	global $longip, $time, $useragent, $conf;
	$useragent_md5 = md5($useragent);
	//$key = md5($longip.$useragent_md5.$conf['auth_key']);
	$key = md5((XN_ADMIN_BIND_IP ? $longip : '').$useragent_md5.xn_key());
	
	// hook admin_token_set_start.php
	
	$admin_token = param('bbs_admin_token');
	$s = "$longip	$time";
	
	$admin_token = xn_encrypt($s, $key);
	setcookie('bbs_admin_token', $admin_token, $time + 3600, '',  '', 0, TRUE);
	
	// hook admin_token_set_end.php
}

function admin_token_clean() {
	global $time;
	setcookie('bbs_admin_token', '', $time - 86400, '', '', 0, TRUE);
	
	// hook admin_token_clean_start.php
}

// ------------> 后台操作审计（结构化 JSON 行，便于后台查看/筛选）

// 审计日志文件（.php 扩展名 + <?php exit; 头，防止被 Web 直接读取泄露 IP/UA/参数）
function admin_operate_log_file($date) {
	$date = preg_replace('/\D/', '', (string)$date);
	return APP_PATH.'log/admin_operate_'.$date.'.php';
}

// 后台操作审计：所有非 GET 的写操作记录一条结构化日志
// 便于事后追溯「谁在什么时间改了什么」（含路由、动作、IP、UA、关键参数摘要）。
function admin_operate_log($route, $action = '', $action2 = '') {
	global $time, $longip, $useragent, $user, $uid;
	$now = !empty($time) ? $time : time();
	$route = is_array($route) ? implode('/', $route) : (string)$route;
	$action = (string)$action;
	$action2 = (string)$action2;

	// 过滤敏感字段并做长度截断，避免日志膨胀或泄露密码
	$post = $_POST;
	foreach(array('password', 'password_new', 'password_old', 'bbs_admin_token', '_token') as $sk) {
		if(isset($post[$sk])) $post[$sk] = '******';
	}
	$poststr = function_exists('xn_json_encode') ? xn_json_encode($post) : json_encode($post);
	strlen($poststr) > 2000 AND $poststr = substr($poststr, 0, 2000).'...';

	$log = array(
		'time'    => date('Y-m-d H:i:s', $now),
		'route'   => $route,
		'action'  => $action,
		'action2' => $action2,
		'uid'     => intval($uid),
		'username'=> !empty($user['username']) ? $user['username'] : '',
		'ip'      => !empty($longip) ? long2ip($longip) : (function_exists('ip') ? ip() : ''),
		'ua'      => (string)$useragent,
		'post'    => $poststr,
	);

	$line = json_encode($log, JSON_UNESCAPED_UNICODE);
	if($line === FALSE) return FALSE;

	$file = admin_operate_log_file(date('Ymd', $now));
	!is_dir(dirname($file)) AND @mkdir(dirname($file), 0755, TRUE);
	if(!is_file($file)) @file_put_contents($file, "<?php exit;?>\n", LOCK_EX);
	return @file_put_contents($file, $line."\n", FILE_APPEND | LOCK_EX);
}

// 读取某天的审计日志（倒序，全量；筛选/分页在调用方进行）
function admin_operate_log_read($date, $limit = 0) {
	$file = admin_operate_log_file($date);
	if(!is_file($file)) return array();
	$lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	if(!$lines) return array();
	$logs = array();
	foreach($lines as $line) {
		$line = trim($line);
		if($line === '' || strpos($line, '<?php') === 0) continue;
		$data = json_decode($line, TRUE);
		if(!is_array($data)) continue;
		$logs[] = $data;
	}
	$logs = array_reverse($logs);
	$limit > 0 AND $logs = array_slice($logs, 0, $limit);
	return $logs;
}

// 过滤审计日志：$route/$keyword 为空则不过滤；返回过滤后的列表
function admin_operate_log_filter($logs, $route = '', $keyword = '') {
	$route = trim((string)$route);
	$keyword = trim((string)$keyword);
	if($route === '' && $keyword === '') return $logs;
	$r = array();
	foreach($logs as $log) {
		if($route !== '' && (!isset($log['route']) || $log['route'] !== $route)) continue;
		if($keyword !== '') {
			$hay = (isset($log['username']) ? $log['username'] : '').' '
				.(isset($log['ip']) ? $log['ip'] : '').' '
				.(isset($log['action']) ? $log['action'] : '').' '
				.(isset($log['post']) ? $log['post'] : '');
			if(stripos($hay, $keyword) === FALSE) continue;
		}
		$r[] = $log;
	}
	return $r;
}

// 审计日志统计聚合：返回 by_route / by_user / by_ip / by_action 四组计数（降序）。
function admin_operate_log_stats($logs) {
	$by_route = $by_user = $by_ip = $by_action = array();
	foreach($logs as $log) {
		$r = isset($log['route']) ? (string)$log['route'] : '';
		$a = isset($log['action']) ? (string)$log['action'] : '';
		$u = isset($log['username']) && $log['username'] !== '' ? $log['username'] : ('#'.intval(isset($log['uid']) ? $log['uid'] : 0));
		$ip = isset($log['ip']) ? (string)$log['ip'] : '';
		$r !== '' AND $by_route[$r] = (isset($by_route[$r]) ? $by_route[$r] : 0) + 1;
		$a !== '' AND $by_action[$a] = (isset($by_action[$a]) ? $by_action[$a] : 0) + 1;
		$by_user[$u] = (isset($by_user[$u]) ? $by_user[$u] : 0) + 1;
		$ip !== '' AND $by_ip[$ip] = (isset($by_ip[$ip]) ? $by_ip[$ip] : 0) + 1;
	}
	arsort($by_route); arsort($by_user); arsort($by_ip); arsort($by_action);
	return array(
		'by_route' => $by_route,
		'by_user' => $by_user,
		'by_ip' => $by_ip,
		'by_action' => $by_action,
	);
}

// 审计日志保留策略：删除超过 $days 天（默认 90）的日志文件，返回删除数量。
// 供后台「清理」按钮与每日 Cron 调用。
function admin_operate_log_gc($days = 90) {
	$days = max(1, intval($days));
	$cutoff = date('Ymd', time() - $days * 86400);
	$n = 0;
	foreach(glob(APP_PATH.'log/admin_operate_*.php') as $file) {
		if(preg_match('/admin_operate_(\d{8})\.php$/', basename($file), $m)) {
			if($m[1] < $cutoff) {
				@unlink($file) AND $n++;
			}
		}
	}
	return $n;
}

// 列出有审计日志的日期（降序）
function admin_operate_log_dates($limit = 60) {
	$dates = array();
	foreach(glob(APP_PATH.'log/admin_operate_*.php') as $file) {
		if(preg_match('/admin_operate_(\d{8})\.php$/', basename($file), $m)) {
			$dates[$m[1]] = TRUE;
		}
	}
	$dates = array_keys($dates);
	rsort($dates);
	$limit > 0 AND $dates = array_slice($dates, 0, $limit);
	return $dates;
}

// 多日趋势：返回最近 $days 天的 [{date, total, routes}]（升序，便于画趋势）。
function admin_operate_log_trend($days = 14) {
	$days = max(1, intval($days));
	$trend = array();
	for($i = $days - 1; $i >= 0; $i--) {
		$d = date('Ymd', time() - $i * 86400);
		$file = admin_operate_log_file($d);
		$total = 0;
		$routes = array();
		if(is_file($file)) {
			$logs = admin_operate_log_read($d);
			$total = count($logs);
			foreach($logs as $log) {
				$r = isset($log['route']) ? (string)$log['route'] : '';
				$r !== '' AND $routes[$r] = (isset($routes[$r]) ? $routes[$r] : 0) + 1;
			}
			arsort($routes);
		}
		$trend[] = array(
			'date' => substr($d, 0, 4).'-'.substr($d, 4, 2).'-'.substr($d, 6, 2),
			'total' => $total,
			'routes' => $routes,
		);
	}
	return $trend;
}

// bootstrap style
function admin_tab_active($arr, $active) {
	// hook admin_tab_active_start.php
	$s = '';
	foreach ($arr as $k=>$v) {
		$s .= '<a role="button" class="btn btn-secondary'.($active == $k ? ' active' : '').'" href="'.$v['url'].'">'.$v['text'].'</a>';
	}
	// hook admin_tab_active_end.php
	return $s;
}

// 插件设置页统一头卡（图标 + 名称 + 版本 + 简介 + 返回）
function admin_plugin_head($dir) {
	$p = function_exists('plugin_read_by_dir') ? plugin_read_by_dir($dir) : array();
	$name  = isset($p['name'])  && $p['name']  !== '' ? $p['name']  : $dir;
	$brief = isset($p['brief']) ? $p['brief'] : '';
	$ver   = isset($p['version']) ? $p['version'] : '';
	$icon  = isset($p['icon_url']) ? $p['icon_url'] : '';

	$h  = '<div class="plugin-head">';
	if($icon) $h .= '<img class="plugin-head-icon" src="'.htmlspecialchars($icon, ENT_QUOTES).'" alt="">';
	$h .= '<div class="plugin-head-body"><div class="plugin-head-title">'.htmlspecialchars($name, ENT_QUOTES);
	if($ver) $h .= ' <span class="plugin-head-ver">v'.htmlspecialchars($ver, ENT_QUOTES).'</span>';
	$h .= '</div>';
	if($brief) $h .= '<div class="plugin-head-brief">'.htmlspecialchars($brief, ENT_QUOTES).'</div>';
	$h .= '</div>';
	$h .= '<div class="plugin-head-actions"><a class="btn btn-outline-primary btn-sm" href="'.url('plugin-local').'">插件列表</a></div>';
	$h .= '</div>';
	return $h;
}

// hook admin_func_end.php

?>