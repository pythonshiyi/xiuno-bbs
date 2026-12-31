<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// hook admin_index_start.php

if($action == 'login') {

	// hook admin_index_login_get_post.php
	
	if($method == 'GET') {

		// hook admin_index_login_get_start.php
		
		$header['title'] = lang('admin_login');
		
		include _include(ADMIN_PATH."view/htm/index_login.htm");

	} else if($method == 'POST') {

		// hook admin_index_login_post_start.php
		
		$password = param('password');
		$guard_ip = isset($longip) && $longip ? (string)$longip : (isset($ip) ? (string)$ip : '0');
		$guard_uid = 'uid:'.intval($user['uid']);
		$g1 = login_guard_check('admin_reauth', array($guard_uid));
		$g2 = login_guard_check('login_ip', array($guard_ip));
		if(!empty($g1['locked'])) message(-1, login_guard_message($g1));
		if(!empty($g2['locked'])) message(-1, login_guard_message($g2));

		if(!xn_password_verify($password, $user)) {
			login_guard_fail('admin_reauth', array($guard_uid));
			login_guard_fail('login_ip', array($guard_ip));
			xn_log('admin reauth password error. uid:'.intval($user['uid']).' ip:'.$guard_ip, 'admin_login_error');
			message('password', lang('password_incorrect'));
		}
		if(function_exists('admin_2fa_enabled') && admin_2fa_enabled($user['uid'])) {
			$totp = trim((string)param('totp', '', FALSE));
			if($totp === '' || !admin_2fa_verify($user['uid'], $totp)) {
				login_guard_fail('admin_reauth', array($guard_uid));
				login_guard_fail('login_ip', array($guard_ip));
				xn_log('admin reauth 2FA failed. uid:'.intval($user['uid']).' ip:'.$guard_ip, 'admin_login_error');
				message('totp', $totp === '' ? '请输入管理员动态验证码（2FA）' : '管理员动态验证码不正确或已使用');
			}
		}
		login_guard_success('admin_reauth', array($guard_uid));
		login_guard_success('login_ip', array($guard_ip));
		xn_password_maybe_rehash($user['uid'], $password, $user);

		admin_token_set();

		xn_log('login successed. uid:'.intval($user['uid']), 'admin_login');

		// hook admin_index_login_post_end.php
		
		message(0, jump(lang('login_successfully'), '.'));

	}

} elseif ($action == 'logout') {

	// hook admin_index_logout_start.php
	
	admin_token_clean();
	
	message(0, jump(lang('logout_successfully'), './'));

} elseif ($action == 'phpinfo') {
	
	unset($_SERVER['conf']);
	unset($_SERVER['db']);
	unset($_SERVER['cache']);
	phpinfo();
	exit;
	
} else {

	// hook admin_index_empty_start.php
	
	$header['title'] = lang('admin_page');
	
	$info = array();
	$info['disable_functions'] = ini_get('disable_functions');
	$info['allow_url_fopen'] = ini_get('allow_url_fopen') ? lang('yes') : lang('no');
	$info['safe_mode'] = ini_get('safe_mode') ? lang('yes') : lang('no');
	empty($info['disable_functions']) && $info['disable_functions'] = lang('none');
	$info['upload_max_filesize'] = ini_get('upload_max_filesize');
	$info['post_max_size'] = ini_get('post_max_size');
	$info['memory_limit'] = ini_get('memory_limit');
	$info['max_execution_time'] = ini_get('max_execution_time');
	$info['dbversion'] = $db->version();
	$info['SERVER_SOFTWARE'] = _SERVER('SERVER_SOFTWARE');
	$info['HTTP_X_FORWARDED_FOR'] = _SERVER('HTTP_X_FORWARDED_FOR');
	$info['REMOTE_ADDR'] = _SERVER('REMOTE_ADDR');
	
	
	$stat = array();
	$stat['threads'] = thread_count();
	$stat['posts'] = post_count();
	$stat['users'] = user_count();
	$stat['attachs'] = attach_count();
	$stat['disk_free_space'] = function_exists('disk_free_space') ? humansize(disk_free_space(APP_PATH)) : lang('unknown');
	
	$lastversion = get_last_version($stat);
	
	// hook admin_index_empty_end.php
	
	include _include(ADMIN_PATH.'view/htm/index.htm');

}

// hook admin_index_end.php

function get_last_version($stat) {
	// 原实现每天引入 custom.xiuno.com 的明文 HTTP 远程脚本（死域名，可被劫持 → 后台 XSS/RCE）。
	// 该检查已废弃，直接返回空，避免任何外部脚本注入。
	return '';
}

?>
