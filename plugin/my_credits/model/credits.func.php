<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 全功能积分系统 —— 核心模型
 * ------------------------------------------------------------
 * 设计要点：
 *  1. 所有余额变更都通过原子 SQL（credits = credits + N）完成，
 *     避免“读-改-写”在高并发下丢更新 / 出现负分。
 *  2. my_credits_update()   无条件增减（可正可负），保持向后兼容。
 *  3. my_credits_consume()  原子条件扣减（余额不足则失败），供消费类业务使用。
 *  4. 余额变更后同步失效请求级 / 分布式缓存，保证读到的余额准确。
 *  5. 每次变更写一条流水日志；日志表在缺失时自动补建。
 */

if(!function_exists('my_credits_defaults')) {

	// 全部默认配置（新增字段只需加在这里，老配置自动补齐）
	function my_credits_defaults() {
		return array(
			'credits_name'    => '积分',
			'credits_unit'    => '分',
			'credits_icon'    => 'icon-yen',
			'policy_register' => 10,
			'policy_login'    => 1,
			'policy_thread'   => 2,
			'policy_post'     => 1,
			'policy_digest'   => 5,
			'policy_top'      => 10,
			'notify'          => 1,   // 是否弹出积分变动提示
			'log_keep_days'   => 0,   // 流水保留天数，0 表示永久保留
		);
	}

	// 合并后的配置，保证所有键都存在
	function my_credits_setting() {
		$setting = function_exists('kv_get') ? kv_get('my_credits_setting') : array();
		if(!is_array($setting)) $setting = array();
		return array_merge(my_credits_defaults(), $setting);
	}

	// 日志表结构（供安装 / 自动补建共用）
	function my_credits_log_sql($tablepre) {
		return "CREATE TABLE IF NOT EXISTS `{$tablepre}user_credits_log` (
			`logid` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`credits` int(11) NOT NULL DEFAULT '0',
			`balance` int(11) NOT NULL DEFAULT '0',
			`message` varchar(255) NOT NULL DEFAULT '',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`logid`),
			KEY `uid` (`uid`),
			KEY `create_date` (`create_date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
	}

	// 确保日志表存在（每请求只检测一次，安装脚本未执行时也能自愈）
	function my_credits_db_init() {
		static $inited = FALSE;
		if($inited) return;
		$inited = TRUE;
		global $db;
		if(empty($db)) return;
		db_exec(my_credits_log_sql($db->tablepre));
	}

	// 让指定用户的缓存失效，并返回最新的用户数据
	function my_credits_refresh_user($uid) {
		global $conf, $g_static_users;
		$uid = intval($uid);
		if($uid <= 0) return array();
		if(isset($conf['cache']['type']) && !in_array($conf['cache']['type'], array('mysql', 'pdo_mysql'))) {
			cache_delete("user-$uid");
		}
		unset($g_static_users[$uid]);
		return user_read($uid);
	}

	// 读取用户当前余额（实时）
	function my_credits_balance($uid) {
		global $db;
		$uid = intval($uid);
		if($uid <= 0) return 0;
		$tablepre = $db->tablepre;
		$row = db_sql_find_one("SELECT credits FROM `{$tablepre}user` WHERE uid=$uid");
		return $row ? intval($row['credits']) : 0;
	}

	// 判定余额是否充足
	function my_credits_has($uid, $amount) {
		$amount = intval($amount);
		if($amount <= 0) return TRUE;
		return my_credits_balance($uid) >= $amount;
	}

	// 构造并推送积分变动提示
	function my_credits_notify($delta, $message = '') {
		$setting = my_credits_setting();
		$name = $setting['credits_name'];
		$unit = $setting['credits_unit'];
		$abs  = abs($delta);
		$tail = $message !== '' ? "（{$message}）" : '';
		if($delta > 0) {
			$text = "{$name} +{$abs} {$unit}{$tail}";
		} else {
			$text = "{$name} -{$abs} {$unit}{$tail}";
		}
		if(function_exists('my_notice_flash')) {
			my_notice_flash($text, $delta > 0 ? 'success' : 'error');
		} else {
			global $time;
			setcookie('my_notice_flash', $text, ($time ? $time : time()) + 60, '/');
		}
	}

	// 写入一条积分流水
	function my_credits_log_add($uid, $delta, $balance, $message) {
		my_credits_db_init();
		$message = (string)$message;
		function_exists('mb_substr') AND $message = mb_substr($message, 0, 200);
		return db_insert('user_credits_log', array(
			'uid'         => intval($uid),
			'credits'     => intval($delta),
			'balance'     => intval($balance),
			'message'     => $message,
			'create_date' => isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time(),
		));
	}

	/*
	 * 增减积分（无条件，可正可负）。
	 * 成功返回 TRUE，失败返回 FALSE（保持与旧版一致）。
	 * 需要读取余额请使用 my_credits_balance()。
	 */
	function my_credits_update($uid, $credits, $message = '', $enable_notify = TRUE) {
		global $db;
		$uid = intval($uid);
		$credits = intval($credits);
		if($uid <= 0 || $credits === 0 || empty($db)) return FALSE;

		my_credits_db_init();

		$tablepre = $db->tablepre;
		// 原子自增/自减，避免并发丢更新
		$r = db_exec("UPDATE `{$tablepre}user` SET credits = credits + ({$credits}) WHERE uid=$uid");
		if($r === FALSE) return FALSE;
		if($r === 0) {
			// 无匹配用户
			$exists = db_find_one('user', array('uid'=>$uid), array(), array('uid'));
			if(empty($exists)) return FALSE;
		}

		$user = my_credits_refresh_user($uid);
		$balance = isset($user['credits']) ? intval($user['credits']) : 0;

		my_credits_log_add($uid, $credits, $balance, $message);
		my_credits_maybe_prune();

		$setting = my_credits_setting();
		if($enable_notify && !empty($setting['notify']) && !empty($GLOBALS['uid']) && $uid == $GLOBALS['uid']) {
			my_credits_notify($credits, $message);
		}

		return TRUE;
	}

	/*
	 * 原子条件扣减：仅当余额充足时扣减，绝不产生负分。
	 * 成功返回 TRUE，余额不足/失败返回 FALSE。
	 * 消费类业务（AI 生成、兑换等）应优先使用本函数。
	 */
	function my_credits_consume($uid, $amount, $message = '', $enable_notify = TRUE) {
		global $db;
		$uid = intval($uid);
		$amount = abs(intval($amount));
		if($uid <= 0 || $amount <= 0 || empty($db)) return FALSE;

		my_credits_db_init();

		$tablepre = $db->tablepre;
		// WHERE 带余额条件，扣减与校验在同一条原子语句内完成
		$r = db_exec("UPDATE `{$tablepre}user` SET credits = credits - {$amount} WHERE uid=$uid AND credits >= {$amount}");
		if($r === FALSE || $r === 0) return FALSE; // 余额不足或用户不存在

		$user = my_credits_refresh_user($uid);
		$balance = isset($user['credits']) ? intval($user['credits']) : 0;

		my_credits_log_add($uid, -$amount, $balance, $message);
		my_credits_maybe_prune();

		$setting = my_credits_setting();
		if($enable_notify && !empty($setting['notify']) && !empty($GLOBALS['uid']) && $uid == $GLOBALS['uid']) {
			my_credits_notify(-$amount, $message);
		}

		return TRUE;
	}

	// 查找积分日志
	function my_credits_log_find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20) {
		empty($orderby) AND $orderby = array('logid' => -1);
		return db_find('user_credits_log', $cond, $orderby, $page, $pagesize);
	}

	// 统计积分日志（始终精确计数，避免 InnoDB 下 db_count 使用估算值导致分页错误）
	function my_credits_log_count($cond = array()) {
		global $db;
		$tablepre = $db->tablepre;
		$condadd = empty($cond) ? '' : db_cond_to_sqladd($cond);
		$row = db_sql_find_one("SELECT COUNT(*) AS num FROM `{$tablepre}user_credits_log` $condadd");
		return $row ? intval($row['num']) : 0;
	}

	// 清理 N 天前的流水（$days<=0 不执行）
	function my_credits_log_clean($days = 0) {
		global $time, $db;
		$days = intval($days);
		if($days <= 0 || empty($db)) return 0;
		$before = (($time ? $time : time())) - $days * 86400;
		$tablepre = $db->tablepre;
		return db_exec("DELETE FROM `{$tablepre}user_credits_log` WHERE create_date < {$before}");
	}

	// 按配置自动清理（每请求极低概率触发，避免频繁统计）
	function my_credits_maybe_prune() {
		static $done = FALSE;
		if($done) return;
		$done = TRUE;
		$setting = my_credits_setting();
		$days = intval($setting['log_keep_days']);
		if($days > 0 && mt_rand(1, 1000) === 1) {
			my_credits_log_clean($days);
		}
	}

	// 策略键 -> 中文标签，用于后台展示
	function my_credits_policy_label($key) {
		$map = array(
			'policy_register' => '注册奖励',
			'policy_login'    => '每日登录',
			'policy_thread'   => '发布主题',
			'policy_post'     => '回复帖子',
			'policy_digest'   => '主题加精',
			'policy_top'      => '主题置顶',
		);
		return isset($map[$key]) ? $map[$key] : $key;
	}
}
