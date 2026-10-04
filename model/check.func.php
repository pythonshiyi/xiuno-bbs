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
function xn_password_hash($client_md5) {
	return password_hash((string)$client_md5, PASSWORD_DEFAULT);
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
		// 旧格式：md5(md5(明文).salt)
		return hash_equals($stored, md5($client_md5.$salt));
	}
	// 新格式：bcrypt/argon2（直接对 md5(明文) 校验）
	return password_verify($client_md5, $stored);
}

// 若用户仍为旧格式且校验通过，则升级为新格式（返回是否发生升级）
function xn_password_maybe_rehash($uid, $client_md5, $user) {
	if(empty($user['password']) || !xn_password_is_legacy($user['password'])) return FALSE;
	$new = xn_password_hash($client_md5);
	user_update($uid, array('password' => $new, 'salt' => ''));
	return TRUE;
}

// hook model_check_end.php

?>