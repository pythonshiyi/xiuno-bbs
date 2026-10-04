<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 邮箱验证增强 —— 统一配置与逻辑
 * 供 hook / setting 复用，确保后台设置即时生效。
 */

if(!function_exists('my_email_verify_defaults')) {

	function my_email_verify_defaults() {
		return array(
			'enable'              => 1,
			'whitelist_enable'    => 1,
			'whitelist_domains'   => 'qq.com|163.com|126.com|gmail.com|vip.qq.com|foxmail.com',
			'limit_ip_hour'       => 5,
			'limit_email_hour'    => 3,
			'min_seconds'         => 3,      // 提交/发送最小间隔（秒）
			'code_expire_minutes' => 30,     // 验证码有效期（分钟），0 表示不校验时效
			'email_subject'       => '【{sitename}】您的灵力验证码已送达',
			'email_template'      => '',      // 空则用内置炼丹主题模板
		);
	}

	// 读取并规范化设置
	function my_email_verify_setting() {
		$setting = kv_get('my_email_verify_setting');
		if(!is_array($setting)) $setting = array();
		$def = my_email_verify_defaults();
		$setting = array_merge($def, $setting);

		$setting['enable'] = intval($setting['enable']) ? 1 : 0;
		$setting['whitelist_enable'] = intval($setting['whitelist_enable']) ? 1 : 0;
		$setting['limit_ip_hour'] = max(0, intval($setting['limit_ip_hour']));
		$setting['limit_email_hour'] = max(0, intval($setting['limit_email_hour']));
		$setting['min_seconds'] = max(0, intval($setting['min_seconds']));
		$setting['code_expire_minutes'] = max(0, min(1440, intval($setting['code_expire_minutes'])));
		if(trim((string)$setting['email_subject']) === '') $setting['email_subject'] = $def['email_subject'];
		return $setting;
	}

	/* ------------------------- 验证码时效 ------------------------- */

	// 记录验证码生成时间戳（在 send_code 成功后调用）
	function my_email_verify_code_stamp($type) {
		if($type !== 'user_create' && $type !== 'user_resetpw') return;
		$_SESSION[$type.'_code_time'] = time();
	}

	// 判断验证码是否已过期；无时间戳（旧会话/未启用）时返回 FALSE，交由核心校验
	function my_email_verify_code_expired($type, $setting) {
		$max = intval($setting['code_expire_minutes']);
		if($max <= 0) return FALSE;
		$ts = _SESSION($type.'_code_time');
		if(empty($ts)) return FALSE;
		return (time() - $ts) > $max * 60;
	}

	// 解析白名单域名为数组
	function my_email_verify_domains($setting) {
		$raw = (string)$setting['whitelist_domains'];
		$arr = preg_split('/[\s|,，、]+/u', $raw);
		$out = array();
		foreach((array)$arr as $d) {
			$d = strtolower(trim($d));
			if($d !== '') $out[] = $d;
		}
		return array_values(array_unique($out));
	}

	// 校验邮箱域名是否在白名单内；返回 TRUE=允许，FALSE=拒绝
	function my_email_verify_domain_allowed($email, $setting) {
		if(empty($setting['whitelist_enable'])) return TRUE;
		$domains = my_email_verify_domains($setting);
		if(empty($domains)) return TRUE; // 未配置则放行
		$parts = explode('@', (string)$email);
		$domain = strtolower(trim(array_pop($parts)));
		return in_array($domain, $domains, TRUE);
	}

	// 邮件主题占位符替换
	function my_email_verify_render_subject($setting, $vars = array()) {
		$subject = (string)$setting['email_subject'];
		return my_email_verify_placeholders($subject, $vars);
	}

	// 邮件正文：优先使用自定义模板，否则用内置炼丹主题
	function my_email_verify_render_body($setting, $vars = array()) {
		$tpl = trim((string)$setting['email_template']);
		if($tpl === '') $tpl = my_email_verify_default_template();
		return my_email_verify_placeholders($tpl, $vars);
	}

	function my_email_verify_placeholders($tpl, $vars) {
		$defaults = array(
			'code'     => '',
			'sitename' => isset($GLOBALS['conf']['sitename']) ? $GLOBALS['conf']['sitename'] : '',
			'year'     => date('Y'),
			'minutes'  => 30,
		);
		$vars = array_merge($defaults, (array)$vars);
		foreach($vars as $k => $v) {
			$tpl = str_replace('{'.$k.'}', $v, $tpl);
		}
		return $tpl;
	}

	// 内置炼丹主题模板
	function my_email_verify_default_template() {
		return '<div style="background-color:#f5f5f5;padding:20px;font-family:sans-serif;">
	<div style="max-width:600px;margin:0 auto;background-color:#fff;border-radius:8px;overflow:hidden;box-shadow:0 4px 15px rgba(0,0,0,0.1);">
		<div style="background:linear-gradient(135deg,#00f3ff 0%,#bc13fe 100%);padding:30px;text-align:center;color:#fff;">
			<h2 style="margin:0;font-size:24px;text-transform:uppercase;letter-spacing:2px;">灵感炼丹炉 · 身份验证</h2>
			<p style="margin:10px 0 0;font-size:14px;opacity:.8;">Inspiration Alchemy Authentication</p>
		</div>
		<div style="padding:30px;">
			<p style="font-size:16px;color:#333;"><b>尊敬的道友 / Dear User：</b></p>
			<p style="font-size:14px;color:#666;line-height:1.8;">检测到您正在尝试开启炼丹炉（注册账号）。为了确保是真人操作而非傀儡（机器人），我们需要验证您的灵力频率（邮箱）。</p>
			<div style="background-color:#f8f9fa;border-left:4px solid #bc13fe;padding:20px;margin:25px 0;text-align:center;">
				<p style="margin:0;font-size:12px;color:#999;text-transform:uppercase;letter-spacing:1px;">Verification Code</p>
				<p style="margin:10px 0 0;font-size:36px;font-weight:bold;color:#333;letter-spacing:8px;font-family:monospace;">{code}</p>
			</div>
			<p style="font-size:13px;color:#999;border-top:1px solid #eee;padding-top:20px;">
				* 此密钥将在 {minutes} 分钟后失效。<br>
				* 若非您本人操作，请忽略此信符。<br>
				* This code will expire in {minutes} minutes.
			</p>
		</div>
		<div style="background-color:#f0f2f5;padding:15px;text-align:center;font-size:12px;color:#999;">
			&copy; {year} {sitename} 炼丹房 | System Generated
		</div>
	</div>
</div>';
	}

	/* ------------------- 频次限制（数据库原子计数） ------------------- */

	// 惰性建表，兼容已安装站点；只需每个请求首次调用时检测一次
	function my_email_verify_rate_ensure_table($db) {
		static $done = FALSE;
		if($done) return TRUE;
		$done = TRUE;
		$table = $db->tablepre.'email_verify_rate';
		$like = addslashes(str_replace('_', '\\_', $table));
		$exists = db_sql_find_one("SHOW TABLES LIKE '$like'");
		if(empty($exists)) {
			db_exec("CREATE TABLE IF NOT EXISTS `$table` (
				`k` char(64) NOT NULL,
				`num` int(10) unsigned NOT NULL DEFAULT 0,
				`expiry` int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY (`k`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		}
		return TRUE;
	}

	// 原子占用一次配额（INSERT ... ON DUPLICATE KEY UPDATE），返回占用后的计数。
	// 失败时返回 0（放行），避免因数据库异常阻断正常发信。
	function my_email_verify_rate_hit($type, $identifier, $window = 3600) {
		$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
		if(!$db) return 0;
		my_email_verify_rate_ensure_table($db);
		$table = $db->tablepre.'email_verify_rate';
		$k = addslashes(md5($type.'|'.$identifier));
		$now = time();
		$window = max(60, intval($window));
		$expiry = $now + $window;
		$sql = "INSERT INTO `$table` (`k`,`num`,`expiry`) VALUES ('$k',1,$expiry)
			ON DUPLICATE KEY UPDATE `num`=IF(`expiry`<$now,1,`num`+1), `expiry`=IF(`expiry`<$now,$expiry,`expiry`)";
		if(db_exec($sql) === FALSE) return 0;
		$row = db_sql_find_one("SELECT `num` FROM `$table` WHERE `k`='$k'");
		return $row ? intval($row['num']) : 0;
	}

	// 检查并原子占用发送配额；返回 array('ok'=>bool,'reason'=>string)
	// 使用数据库原子自增，避免 cache_get -> +1 -> cache_set 的竞态漏计。
	function my_email_verify_rate_check($ip, $email, $setting) {
		if(intval($setting['limit_ip_hour']) > 0) {
			$n = my_email_verify_rate_hit('ip', $ip);
			if($n > intval($setting['limit_ip_hour'])) {
				return array('ok' => FALSE, 'reason' => 'ip', 'count' => $n);
			}
		}
		if(intval($setting['limit_email_hour']) > 0) {
			$n = my_email_verify_rate_hit('email', strtolower(trim($email)));
			if($n > intval($setting['limit_email_hour'])) {
				return array('ok' => FALSE, 'reason' => 'email', 'count' => $n);
			}
		}
		return array('ok' => TRUE, 'reason' => '');
	}

	// 兼容保留：配额已在 rate_check 内原子占用，此处为空实现（供旧编译缓存调用不报错）。
	function my_email_verify_rate_commit($ip, $email, $setting) {
	}
}
