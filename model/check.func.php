<?php

// hook model_check_start.php

function is_word($s) {
	// hook model_is_word_start.php
	$r = preg_match('#^\\w{1,32}$#', $s, $m);
	return $r;
}

function is_mobile($mobile, &$err) {
	// hook model_is_mobile_start.php
	if(!preg_match('#^\d{11}$#', $mobile)) {
		$err = lang('mobile_format_mismatch');
		return FALSE;
	}
	// hook model_is_mobile_end.php
	return TRUE;
}

function is_email($email, &$err) {
	// hook model_is_email_start.php
	$len = mb_strlen($email, 'UTF-8');
	if($len > 32) {
		$err = lang('email_too_long', array('length'=>$len));
		return FALSE;
	} elseif(!preg_match('/^[\w\-\.]+@[\w\-\.]+(\.\w+)+$/i', $email)) {
		$err = lang('email_format_mismatch');
		return FALSE;
	}
	// hook model_is_email_end.php
	return TRUE;
}

function is_username($username, &$err = '') {
	// hook model_is_username_start.php
	$len = mb_strlen($username, 'UTF-8');
	if($len > 16) {
		$err = lang('username_too_long', array('length'=>$len));
		return FALSE;
	} elseif(strpos($username, ' ') !== FALSE || strpos($username, '　') !== FALSE) {
		$err = lang('username_cant_include_cn_space');
		return FALSE;
	} elseif(!preg_match('#^[\w\x{4E00}-\x{9FA5}\x{1100}-\x{11FF}\x{3130}-\x{318F}\x{AC00}-\x{D7AF}]+$#u', $username)) {
		// 4E00-9FA5(中文)  1100-11FF(朝鲜文) 3130-318F(朝鲜文兼容字母) AC00-D7AF(朝鲜文音节)
		// 4E00-9FA5(chinese)  1100-11FF(korea) 3130-318F(korea compatiable word) AC00-D7AF(korea)
		$err = lang('username_format_mismatch');
		return FALSE;
	}
	// hook model_is_username_end.php
	return TRUE;
}

function is_password($password, &$err = '') {
	$len = strlen($password);
	// hook model_is_password_start.php
	if($len == 0) {
		$err = lang('password_is_empty');
		return FALSE;
	} elseif($len != 32) {
		$err = lang('password_length_incorrect');
		return FALSE;
	} elseif($password == 'd41d8cd98f00b204e9800998ecf8427e') {
		$err = lang('password_is_empty');
		return FALSE;
	}
	// hook model_is_password_start.php
	return TRUE;
}

/*
	密码存储升级（兼容旧数据）：
	- 前端仍发送 md5(明文)。
	- 新格式：password_hash(md5(明文), PASSWORD_DEFAULT)（以 $ 开头，长度 >= 40）。
	- 旧格式：md5(md5(明文).salt)（32 位十六进制），登录成功时自动重哈希升级。
*/
function xn_password_pepper($client_md5) {
	global $conf;
	$key = isset($conf['auth_key']) ? (string)$conf['auth_key'] : 'aihi-password-key';
	return hash_hmac('sha256', (string)$client_md5, $key.'|admin-password-v2');
}

function xn_password_argon_options() {
	return array('memory_cost'=>65536, 'time_cost'=>3, 'threads'=>1);
}

function xn_password_hash($client_md5) {
	if(defined('PASSWORD_ARGON2ID')) {
		return password_hash(xn_password_pepper($client_md5), PASSWORD_ARGON2ID, xn_password_argon_options());
	}
	return password_hash((string)$client_md5, PASSWORD_BCRYPT, array('cost'=>12));
}

// 判断存储的密码是否为旧格式（32 位十六进制 md5）
function xn_password_is_legacy($stored) {
	return is_string($stored) && strlen($stored) == 32 && ctype_xdigit($stored);
}

// 校验密码：$client_md5 为前端提交的 md5(明文)，$user 为用户行（含 password/salt）
function xn_password_verify($client_md5, $user) {
	$stored = isset($user['password']) ? $user['password'] : '';
	$salt = isset($user['salt']) ? $user['salt'] : '';
	if($stored === '') return FALSE;
	if(xn_password_is_legacy($stored)) {
		return hash_equals($stored, md5($client_md5.$salt));
	}
	if(strpos($stored, '$argon2') === 0) {
		return password_verify(xn_password_pepper($client_md5), $stored);
	}
	// 旧 bcrypt：直接对 md5(明文) 校验；登录成功后会升级为 argon2id + pepper
	return password_verify((string)$client_md5, $stored);
}

// 登录成功后升级旧哈希：md5 -> argon2id，bcrypt -> argon2id+pepper，或参数变化
function xn_password_maybe_rehash($uid, $client_md5, $user) {
	if(empty($user['password'])) return FALSE;
	$stored = (string)$user['password'];
	$new = '';
	if(xn_password_is_legacy($stored)) {
		$new = xn_password_hash($client_md5);
	} elseif(strpos($stored, '$argon2') !== 0) {
		$new = xn_password_hash($client_md5);
	} elseif(defined('PASSWORD_ARGON2ID') && password_needs_rehash($stored, PASSWORD_ARGON2ID, xn_password_argon_options())) {
		$new = xn_password_hash($client_md5);
	}
	if($new === '' || $new === $stored) return FALSE;
	user_update($uid, array('password' => $new, 'salt' => ''));
	return TRUE;
}

/* ============================================================
 * 登录防爆破（IP + 账号双维度，渐进锁定）
 * ============================================================ */

function login_guard_db_init() {
	static $done = FALSE;
	if($done) return;
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(empty($db)) return;
	$table = $db->tablepre.'login_guard';
	db_exec("CREATE TABLE IF NOT EXISTS `$table` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`scope` varchar(24) NOT NULL DEFAULT '',
		`identifier` varchar(64) NOT NULL DEFAULT '',
		`fails` int(10) unsigned NOT NULL DEFAULT 0,
		`first_at` int(10) unsigned NOT NULL DEFAULT 0,
		`last_at` int(10) unsigned NOT NULL DEFAULT 0,
		`locked_until` int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`id`),
		UNIQUE KEY `scope_identifier` (`scope`,`identifier`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	$done = TRUE;
}

function login_guard_id($value) {
	return substr(hash('sha256', (string)$value), 0, 64);
}

function login_guard_scope_ids($scope, $ids) {
	$out = array();
	foreach((array)$ids as $v) {
		$v = trim((string)$v);
		if($v === '') continue;
		$out[] = login_guard_id(strtolower($scope.'|'.$v));
	}
	return array_values(array_unique($out));
}

function login_guard_check($scope, $ids) {
	login_guard_db_init();
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(empty($db)) return array('locked'=>FALSE, 'retry_after'=>0, 'fails'=>0);
	$table = $db->tablepre.'login_guard';
	$now = time();
	$max_lock = 0; $max_fails = 0;
	foreach(login_guard_scope_ids($scope, $ids) as $id) {
		$row = db_sql_find_one("SELECT `fails`,`locked_until` FROM `$table` WHERE `scope`='".addslashes($scope)."' AND `identifier`='".addslashes($id)."'");
		if(empty($row)) continue;
		$max_fails = max($max_fails, intval($row['fails']));
		$max_lock = max($max_lock, intval($row['locked_until']));
	}
	$retry = $max_lock > $now ? ($max_lock - $now) : 0;
	return array('locked'=>$retry > 0, 'retry_after'=>$retry, 'fails'=>$max_fails, 'locked_until'=>$max_lock);
}

function login_guard_fail($scope, $ids) {
	login_guard_db_init();
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(empty($db)) return array('locked'=>FALSE, 'retry_after'=>0, 'fails'=>0);
	$table = $db->tablepre.'login_guard';
	$now = time();
	$worst = array('locked'=>FALSE, 'retry_after'=>0, 'fails'=>0, 'locked_until'=>0);
	foreach(login_guard_scope_ids($scope, $ids) as $id) {
		$row = db_sql_find_one("SELECT * FROM `$table` WHERE `scope`='".addslashes($scope)."' AND `identifier`='".addslashes($id)."'");
		$fails = $row ? intval($row['fails']) + 1 : 1;
		$first = $row && intval($row['first_at']) > 0 ? intval($row['first_at']) : $now;
		$locked_until = $row ? intval($row['locked_until']) : 0;
		$lock = 0;
		if($scope === 'admin_reauth' || $scope === 'login_ip') {
			if($fails >= 20) $lock = 86400;
			elseif($fails >= 10) $lock = 3600;
			elseif($fails >= 5) $lock = 300;
		} else {
			if($fails >= 10) $lock = 86400;
			elseif($fails >= 7) $lock = 3600;
			elseif($fails >= 5) $lock = 900;
			elseif($fails >= 3) $lock = 60;
		}
		if($lock > 0) $locked_until = max($locked_until, $now + $lock);
		if($row) {
			db_exec("UPDATE `$table` SET `fails`=$fails, `last_at`=$now, `locked_until`=$locked_until WHERE `id`=".intval($row['id']));
		} else {
			db_exec("INSERT INTO `$table` (`scope`,`identifier`,`fails`,`first_at`,`last_at`,`locked_until`) VALUES ('".addslashes($scope)."','".addslashes($id)."',$fails,$first,$now,$locked_until)");
		}
		if($locked_until > $worst['locked_until']) $worst['locked_until'] = $locked_until;
		if($fails > $worst['fails']) $worst['fails'] = $fails;
	}
	if($worst['locked_until'] > $now) {
		$worst['locked'] = TRUE;
		$worst['retry_after'] = $worst['locked_until'] - $now;
	}
	return $worst;
}

function login_guard_success($scope, $ids) {
	login_guard_db_init();
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(empty($db)) return;
	$table = $db->tablepre.'login_guard';
	foreach(login_guard_scope_ids($scope, $ids) as $id) {
		db_exec("DELETE FROM `$table` WHERE `scope`='".addslashes($scope)."' AND `identifier`='".addslashes($id)."'");
	}
}

function login_guard_message($status) {
	$mins = max(1, intval(ceil(intval($status['retry_after']) / 60)));
	return '尝试次数过多，请 '.$mins.' 分钟后再试';
}

/* ============================================================
 * 管理员两步验证（TOTP + 备份码）
 * ============================================================ */

function admin_2fa_db_init() {
	static $done = FALSE;
	if($done) return;
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(empty($db)) return;
	$table = $db->tablepre.'admin_2fa';
	db_exec("CREATE TABLE IF NOT EXISTS `$table` (
		`uid` int(10) unsigned NOT NULL DEFAULT 0,
		`secret_enc` varchar(255) NOT NULL DEFAULT '',
		`enabled` tinyint(3) unsigned NOT NULL DEFAULT 0,
		`backup_codes` text,
		`last_step` bigint(20) unsigned NOT NULL DEFAULT 0,
		`created_at` int(10) unsigned NOT NULL DEFAULT 0,
		`updated_at` int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`uid`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	$done = TRUE;
}

function admin_2fa_b32_encode($data) {
	$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
	$bits = '';
	$len = strlen($data);
	for($i = 0; $i < $len; $i++) $bits .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
	$out = '';
	for($i = 0; $i < strlen($bits); $i += 5) {
		$chunk = substr($bits, $i, 5);
		$chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
		$out .= $alphabet[bindec($chunk)];
	}
	return $out;
}

function admin_2fa_b32_decode($str) {
	$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
	$str = strtoupper(preg_replace('/[^A-Z2-7]/i', '', (string)$str));
	$bits = '';
	for($i = 0; $i < strlen($str); $i++) {
		$pos = strpos($alphabet, $str[$i]);
		if($pos === FALSE) continue;
		$bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
	}
	$out = '';
	for($i = 0; $i + 8 <= strlen($bits); $i += 8) $out .= chr(bindec(substr($bits, $i, 8)));
	return $out;
}

function admin_2fa_secret_key() {
	global $conf;
	$key = isset($conf['auth_key']) ? (string)$conf['auth_key'] : 'aihi-2fa';
	return hash('sha256', $key.'|admin-2fa-v1', TRUE);
}

function admin_2fa_secret_store($secret) {
	$iv = function_exists('random_bytes') ? random_bytes(12) : openssl_random_pseudo_bytes(12);
	$tag = '';
	$ct = openssl_encrypt((string)$secret, 'aes-256-gcm', admin_2fa_secret_key(), OPENSSL_RAW_DATA, $iv, $tag, 'aihi-2fa-v1');
	return $ct === FALSE ? '' : 'v1:'.base64_encode($iv.$tag.$ct);
}

function admin_2fa_secret_load($enc) {
	if(strpos((string)$enc, 'v1:') !== 0) return '';
	$raw = base64_decode(substr($enc, 3), TRUE);
	if($raw === FALSE || strlen($raw) < 28) return '';
	$iv = substr($raw, 0, 12); $tag = substr($raw, 12, 16); $ct = substr($raw, 28);
	$plain = openssl_decrypt($ct, 'aes-256-gcm', admin_2fa_secret_key(), OPENSSL_RAW_DATA, $iv, $tag, 'aihi-2fa-v1');
	return $plain === FALSE ? '' : $plain;
}

function admin_2fa_row($uid) {
	admin_2fa_db_init();
	$uid = intval($uid);
	return $uid > 0 ? db_find_one('admin_2fa', array('uid'=>$uid)) : array();
}

function admin_2fa_enabled($uid) {
	$row = admin_2fa_row($uid);
	return !empty($row) && intval($row['enabled']) === 1 && trim((string)$row['secret_enc']) !== '';
}

function admin_2fa_status($uid) {
	$row = admin_2fa_row($uid);
	$codes = !empty($row['backup_codes']) ? array_filter(explode(',', (string)$row['backup_codes']), 'strlen') : array();
	return array('uid'=>intval($uid), 'exists'=>!empty($row), 'enabled'=>admin_2fa_enabled($uid), 'backup_remaining'=>count($codes), 'updated_at'=>!empty($row) ? intval($row['updated_at']) : 0);
}

function admin_2fa_generate_secret($uid) {
	admin_2fa_db_init();
	$uid = intval($uid);
	if($uid <= 0) return array('ok'=>FALSE, 'error'=>'invalid_uid', 'message'=>'无效管理员 uid');
	$row = admin_2fa_row($uid);
	if(!empty($row) && intval($row['enabled']) === 1) return array('ok'=>FALSE, 'error'=>'already_enabled', 'message'=>'该管理员已开启 2FA；如需重置请先 disable');
	$secret = admin_2fa_b32_encode(function_exists('random_bytes') ? random_bytes(20) : openssl_random_pseudo_bytes(20));
	$enc = admin_2fa_secret_store($secret);
	if($enc === '') return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'2FA 密钥加密失败');
	$now = time();
	if(!empty($row)) {
		db_update('admin_2fa', array('uid'=>$uid), array('secret_enc'=>$enc, 'enabled'=>0, 'backup_codes'=>'', 'last_step'=>0, 'updated_at'=>$now));
	} else {
		db_insert('admin_2fa', array('uid'=>$uid, 'secret_enc'=>$enc, 'enabled'=>0, 'backup_codes'=>'', 'last_step'=>0, 'created_at'=>$now, 'updated_at'=>$now));
	}
	$issuer = 'AIHI.TOP';
	$label = rawurlencode($issuer).':'.rawurlencode('admin-'.$uid);
	$uri = 'otpauth://totp/'.$label.'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits=6&period=30';
	return array('ok'=>TRUE, 'uid'=>$uid, 'secret'=>$secret, 'otpauth_uri'=>$uri);
}

function admin_2fa_code_at($secret, $step) {
	$key = admin_2fa_b32_decode($secret);
	if($key === '') return '';
	$counter = pack('N*', 0).pack('N*', intval($step));
	$hash = hash_hmac('sha1', $counter, $key, TRUE);
	$offset = ord($hash[strlen($hash) - 1]) & 0x0F;
	$code = ((ord($hash[$offset]) & 0x7F) << 24) | ((ord($hash[$offset + 1]) & 0xFF) << 16) | ((ord($hash[$offset + 2]) & 0xFF) << 8) | (ord($hash[$offset + 3]) & 0xFF);
	return str_pad((string)($code % 1000000), 6, '0', STR_PAD_LEFT);
}

function admin_2fa_verify_totp($uid, $code, $consume = TRUE, $window = 1) {
	$row = admin_2fa_row($uid);
	if(empty($row) || trim((string)$row['secret_enc']) === '') return FALSE;
	$secret = admin_2fa_secret_load($row['secret_enc']);
	if($secret === '') return FALSE;
	$code = preg_replace('/\D/', '', (string)$code);
	if(strlen($code) !== 6) return FALSE;
	$step = intval(floor(time() / 30));
	$last = intval($row['last_step']);
	$matched = 0;
	for($i = -$window; $i <= $window; $i++) {
		$s = $step + $i;
		if($s <= 0) continue;
		if($consume && $last > 0 && $s <= $last) continue;
		if(hash_equals(admin_2fa_code_at($secret, $s), $code)) { $matched = $s; break; }
	}
	if($matched <= 0) return FALSE;
	if($consume) db_update('admin_2fa', array('uid'=>intval($uid)), array('last_step'=>$matched, 'updated_at'=>time()));
	return TRUE;
}

function admin_2fa_backup_codes_generate($count = 10) {
	$codes = array();
	for($i = 0; $i < $count; $i++) {
		$raw = strtoupper(bin2hex(function_exists('random_bytes') ? random_bytes(4) : openssl_random_pseudo_bytes(4)));
		$codes[] = substr($raw, 0, 4).'-'.substr($raw, 4, 4);
	}
	return $codes;
}

function admin_2fa_backup_hash($code) {
	global $conf;
	$key = isset($conf['auth_key']) ? (string)$conf['auth_key'] : 'aihi-2fa';
	return hash_hmac('sha256', strtoupper(trim((string)$code)), $key.'|backup');
}

function admin_2fa_enable($uid, $code = '', $force = FALSE) {
	admin_2fa_db_init();
	$uid = intval($uid);
	$row = admin_2fa_row($uid);
	if(empty($row)) return array('ok'=>FALSE, 'error'=>'not_setup', 'message'=>'请先生成 2FA 密钥');
	if(!$force && !admin_2fa_verify_totp($uid, $code, FALSE)) return array('ok'=>FALSE, 'error'=>'invalid_code', 'message'=>'动态验证码不正确');
	$codes = admin_2fa_backup_codes_generate(10);
	$hashes = array();
	foreach($codes as $c) $hashes[] = admin_2fa_backup_hash($c);
	$now = time();
	db_update('admin_2fa', array('uid'=>$uid), array('enabled'=>1, 'backup_codes'=>implode(',', $hashes), 'last_step'=>0, 'updated_at'=>$now));
	return array('ok'=>TRUE, 'uid'=>$uid, 'backup_codes'=>$codes, 'note'=>'备份码只显示一次，请离线保存');
}

function admin_2fa_verify($uid, $code) {
	$uid = intval($uid);
	$row = admin_2fa_row($uid);
	if(empty($row) || intval($row['enabled']) !== 1) return FALSE;
	$code = trim((string)$code);
	if(preg_match('/^[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4}$/', $code)) {
		$hash = admin_2fa_backup_hash($code);
		$hashes = array_filter(explode(',', (string)$row['backup_codes']), 'strlen');
		$idx = -1;
		foreach($hashes as $i => $h) if(hash_equals($h, $hash)) { $idx = $i; break; }
		if($idx < 0) return FALSE;
		unset($hashes[$idx]);
		db_update('admin_2fa', array('uid'=>$uid), array('backup_codes'=>implode(',', $hashes), 'updated_at'=>time()));
		return TRUE;
	}
	return admin_2fa_verify_totp($uid, $code, TRUE);
}

function admin_2fa_disable($uid) {
	admin_2fa_db_init();
	$uid = intval($uid);
	if($uid <= 0) return FALSE;
	db_exec("DELETE FROM `".$_SERVER['db']->tablepre."admin_2fa` WHERE `uid`=$uid");
	return TRUE;
}

// hook model_check_end.php

?>