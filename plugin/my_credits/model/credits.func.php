<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 全功能积分系统 —— 核心模型 v3.0
 * ------------------------------------------------------------
 * 设计要点：
 *  1. 所有余额变更走原子 SQL（credits = credits + N / GREATEST 防负），并发安全。
 *  2. 负向调整永不为负（超出余额自动封顶为 0），流水记录实际变动值。
 *  3. my_credits_update() 无条件增减（兼容旧签名）；my_credits_consume() 原子条件扣减。
 *  4. 流水支持分类 type（奖励/消费/退款/回收/管理员调整/签到）与幂等键 ref：
 *     相同 ref 的重复请求不会重复加/扣分（用于签到、登录、发帖奖励防重）。
 *  5. 支持每日奖励次数上限（发主题/回帖），MySQL 原子计数防刷。
 *  6. 余额在请求内缓存，变更时失效；流水保留清理、排行/统计等运营能力。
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
			'daily_thread_max'=> 0,   // 每日发主题奖励次数上限，0=不限
			'daily_post_max'  => 0,   // 每日回帖奖励次数上限，0=不限
			'notify'          => 1,   // 是否弹出积分变动提示
			'log_keep_days'   => 0,   // 流水保留天数，0 表示永久保留
			// —— 每日任务（v4）——
			'task_checkin_on'      => 1,
			'task_checkin_credits' => 5,
			'task_login_on'        => 1,
			'task_login_credits'   => 3,
			'task_thread_on'       => 1,
			'task_thread_credits'  => 5,
			'task_post_on'         => 1,
			'task_post_credits'    => 5,
			'task_post_target'     => 3,
			// —— 转赠（v4）——
			'transfer_on'          => 1,
			'transfer_min'         => 1,
			'transfer_fee_percent' => 0,
			'transfer_daily_max'   => 0,   // 每人每日转赠上限（含手续费），0=不限
			// —— 通胀预警阈值（近 N 天发放占比 %）——
			'inflation_warn_percent' => 70,
		);
	}

	// 合并后的配置，保证所有键都存在
	function my_credits_setting() {
		$setting = function_exists('kv_get') ? kv_get('my_credits_setting') : array();
		if(!is_array($setting)) $setting = array();
		return array_merge(my_credits_defaults(), $setting);
	}

	/* ============================================================
	 * 数据库结构与惰性迁移（schema v3）
	 * ============================================================ */

	function my_credits_log_sql($tablepre) {
		return "CREATE TABLE IF NOT EXISTS `{$tablepre}user_credits_log` (
			`logid` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`credits` int(11) NOT NULL DEFAULT '0',
			`balance_before` int(11) NOT NULL DEFAULT '0',
			`balance` int(11) NOT NULL DEFAULT '0',
			`type` varchar(16) NOT NULL DEFAULT '',
			`ref` varchar(64) NOT NULL DEFAULT '',
			`operator_uid` int(11) unsigned NOT NULL DEFAULT '0',
			`message` varchar(255) NOT NULL DEFAULT '',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`logid`),
			KEY `uid` (`uid`),
			KEY `uid_logid` (`uid`,`logid`),
			KEY `create_date` (`create_date`),
			KEY `type_create` (`type`,`create_date`),
			KEY `ref` (`ref`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
	}

	function my_credits_ref_sql($tablepre) {
		return "CREATE TABLE IF NOT EXISTS `{$tablepre}user_credits_ref` (
			`ref` varchar(64) NOT NULL,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`logid` int(11) unsigned NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`ref`),
			KEY `uid` (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
	}

	function my_credits_daily_sql($tablepre) {
		return "CREATE TABLE IF NOT EXISTS `{$tablepre}user_credits_daily` (
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`action` varchar(32) NOT NULL DEFAULT '',
			`day` int(11) unsigned NOT NULL DEFAULT '0',
			`count` int(11) unsigned NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			`update_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`uid`,`action`,`day`),
			KEY `day` (`day`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
	}

	function my_credits_task_sql($tablepre) {
		return "CREATE TABLE IF NOT EXISTS `{$tablepre}user_credits_task` (
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`day` int(11) unsigned NOT NULL DEFAULT '0',
			`task` varchar(32) NOT NULL DEFAULT '',
			`progress` int(11) unsigned NOT NULL DEFAULT '0',
			`claimed` tinyint(1) unsigned NOT NULL DEFAULT '0',
			`update_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`uid`,`day`,`task`),
			KEY `day` (`day`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
	}

	function my_credits_redeem_sql($tablepre) {
		return "CREATE TABLE IF NOT EXISTS `{$tablepre}user_credits_redeem` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`code` varchar(32) NOT NULL DEFAULT '',
			`credits` int(11) NOT NULL DEFAULT '0',
			`max_uses` int(11) unsigned NOT NULL DEFAULT '1',
			`used_count` int(11) unsigned NOT NULL DEFAULT '0',
			`expire_date` int(11) unsigned NOT NULL DEFAULT '0',
			`enabled` tinyint(1) unsigned NOT NULL DEFAULT '1',
			`note` varchar(100) NOT NULL DEFAULT '',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `code` (`code`),
			KEY `enabled` (`enabled`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
	}

	function my_credits_redeem_use_sql($tablepre) {
		return "CREATE TABLE IF NOT EXISTS `{$tablepre}user_credits_redeem_use` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`code` varchar(32) NOT NULL DEFAULT '',
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `code_uid` (`code`,`uid`),
			KEY `uid` (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
	}

	function my_credits_db_init($force = FALSE) {
		static $inited = FALSE;
		if($inited && !$force) return;
		$inited = TRUE;
		global $db;
		if(empty($db)) return;
		$ver = intval(function_exists('kv_get') ? kv_get('my_credits_schema') : 0);
		if($ver >= 4) return;
		$tp = $db->tablepre;
		if($ver >= 3) {
			db_exec(my_credits_task_sql($tp));
			db_exec(my_credits_redeem_sql($tp));
			db_exec(my_credits_redeem_use_sql($tp));
			kv_set('my_credits_schema', 4);
			return;
		}

		db_exec(my_credits_log_sql($tp));
		db_exec(my_credits_ref_sql($tp));
		db_exec(my_credits_daily_sql($tp));

		// v2 → v3：旧流水表补列
		$cols = array(
			'balance_before' => "`balance_before` int(11) NOT NULL DEFAULT '0'",
			'type'           => "`type` varchar(16) NOT NULL DEFAULT ''",
			'ref'            => "`ref` varchar(64) NOT NULL DEFAULT ''",
			'operator_uid'   => "`operator_uid` int(11) unsigned NOT NULL DEFAULT '0'",
		);
		foreach($cols as $col => $ddl) {
			$exists = db_sql_find_one("SHOW COLUMNS FROM `{$tp}user_credits_log` LIKE '{$col}'");
			if(empty($exists)) {
				@db_exec("ALTER TABLE `{$tp}user_credits_log` ADD COLUMN {$ddl}");
			}
		}

		// 补索引（旧表可能只有 uid / create_date）
		$idx_rows = db_sql_find("SHOW INDEX FROM `{$tp}user_credits_log`");
		$idx = array();
		foreach((array)$idx_rows as $r) { if(isset($r['Key_name'])) $idx[$r['Key_name']] = TRUE; }
		if(empty($idx['uid_logid'])) @db_exec("ALTER TABLE `{$tp}user_credits_log` ADD KEY `uid_logid` (`uid`,`logid`)");
		if(empty($idx['type_create'])) @db_exec("ALTER TABLE `{$tp}user_credits_log` ADD KEY `type_create` (`type`,`create_date`)");
		if(empty($idx['ref'])) @db_exec("ALTER TABLE `{$tp}user_credits_log` ADD KEY `ref` (`ref`)");

		// 回填历史流水：变动前余额 + 分类
		db_exec("UPDATE `{$tp}user_credits_log` SET `balance_before` = `balance` - `credits` WHERE `type` = ''");
		db_exec("UPDATE `{$tp}user_credits_log` SET `type` = 'admin' WHERE `type` = '' AND `message` LIKE '管理员%'");
		db_exec("UPDATE `{$tp}user_credits_log` SET `type` = 'refund' WHERE `type` = '' AND `credits` > 0 AND (`message` LIKE '%退款%' OR `message` LIKE '%退回%' OR `message` LIKE '%返还%')");
		db_exec("UPDATE `{$tp}user_credits_log` SET `type` = 'revoke' WHERE `type` = '' AND `credits` < 0 AND (`message` LIKE '%删除%' OR `message` LIKE '%取消%' OR `message` LIKE '%回收%' OR `message` LIKE '%扣回%' OR `message` LIKE '%驳回%')");
		db_exec("UPDATE `{$tp}user_credits_log` SET `type` = 'checkin' WHERE `type` = '' AND `message` LIKE '%签到%'");
		db_exec("UPDATE `{$tp}user_credits_log` SET `type` = 'reward' WHERE `type` = '' AND `credits` > 0");
		db_exec("UPDATE `{$tp}user_credits_log` SET `type` = 'consume' WHERE `type` = '' AND `credits` < 0");
		db_exec("UPDATE `{$tp}user_credits_log` SET `type` = 'other' WHERE `type` = ''");

		// v4：每日任务 / 兑换码
		db_exec(my_credits_task_sql($tp));
		db_exec(my_credits_redeem_sql($tp));
		db_exec(my_credits_redeem_use_sql($tp));
		kv_set('my_credits_schema', 4);
	}

	/* ============================================================
	 * 缓存 / 余额读取
	 * ============================================================ */

	function my_credits_wlink() {
		global $db;
		if(empty($db)) return NULL;
		if(empty($db->wlink) && method_exists($db, 'connect_master')) $db->connect_master();
		return !empty($db->wlink) ? $db->wlink : NULL;
	}

	function my_credits_balance_clear($uid = 0) {
		$uid = intval($uid);
		if($uid > 0) {
			unset($GLOBALS['_my_credits_bal'][$uid]);
		} else {
			$GLOBALS['_my_credits_bal'] = array();
		}
	}

	// 让指定用户的缓存失效，并返回最新的用户数据
	function my_credits_refresh_user($uid) {
		global $conf, $g_static_users;
		$uid = intval($uid);
		if($uid <= 0) return array();
		my_credits_balance_clear($uid);
		if(isset($conf['cache']['type']) && !in_array($conf['cache']['type'], array('mysql', 'pdo_mysql'))) {
			cache_delete("user-$uid");
		}
		unset($g_static_users[$uid]);
		$user = user_read($uid);
		if(is_array($user) && isset($user['credits'])) {
			$GLOBALS['_my_credits_bal'][$uid] = intval($user['credits']);
		}
		return $user;
	}

	// 读取用户当前余额（请求内缓存，$fresh 强制回源）
	function my_credits_balance($uid, $fresh = FALSE) {
		global $db;
		$uid = intval($uid);
		if($uid <= 0 || empty($db)) return 0;
		if(!$fresh && isset($GLOBALS['_my_credits_bal'][$uid])) return intval($GLOBALS['_my_credits_bal'][$uid]);
		$tablepre = $db->tablepre;
		$row = db_sql_find_one("SELECT credits FROM `{$tablepre}user` WHERE uid=$uid");
		$v = $row ? intval($row['credits']) : 0;
		$GLOBALS['_my_credits_bal'][$uid] = $v;
		return $v;
	}

	// 判定余额是否充足
	function my_credits_has($uid, $amount) {
		$amount = intval($amount);
		if($amount <= 0) return TRUE;
		return my_credits_balance($uid) >= $amount;
	}

	/* ============================================================
	 * 分类与流水类型
	 * ============================================================ */

	function my_credits_type_labels() {
		return array(
			'reward'  => '奖励',
			'consume' => '消费',
			'refund'  => '退款',
			'revoke'  => '回收',
			'admin'   => '管理员调整',
			'checkin' => '签到',
			'task'    => '每日任务',
			'transfer_in'  => '转赠收入',
			'transfer_out' => '转赠支出',
			'redeem'  => '兑换码',
			'other'   => '其他',
		);
	}

	function my_credits_type_label($type) {
		$map = my_credits_type_labels();
		return isset($map[$type]) ? $map[$type] : $map['other'];
	}

	function my_credits_type_badge_class($type) {
		if(in_array($type, array('reward', 'refund', 'checkin', 'task', 'redeem'), TRUE)) return 'bg-success';
		if(in_array($type, array('consume', 'revoke'), TRUE)) return 'bg-danger';
		if($type === 'transfer_in') return 'bg-info';
		if(in_array($type, array('transfer_out', 'admin'), TRUE)) return 'bg-warning text-dark';
		return 'bg-secondary';
	}

	function my_credits_infer_type($delta, $message) {
		$delta = intval($delta);
		$m = (string)$message;
		if(strpos($m, '管理员') !== FALSE) return 'admin';
		if($delta > 0 && (strpos($m, '退款') !== FALSE || strpos($m, '退回') !== FALSE || strpos($m, '返还') !== FALSE)) return 'refund';
		if($delta < 0 && (strpos($m, '删除') !== FALSE || strpos($m, '取消') !== FALSE || strpos($m, '回收') !== FALSE || strpos($m, '扣回') !== FALSE || strpos($m, '驳回') !== FALSE)) return 'revoke';
		if(strpos($m, '签到') !== FALSE) return 'checkin';
		if(strpos($m, '每日任务') !== FALSE) return 'task';
		if(strpos($m, '兑换码') !== FALSE) return 'redeem';
		if(strpos($m, '转赠给') !== FALSE) return 'transfer_out';
		if(strpos($m, '收到') !== FALSE && strpos($m, '转赠') !== FALSE) return 'transfer_in';
		if($delta > 0) return 'reward';
		if($delta < 0) return 'consume';
		return 'other';
	}

	function my_credits_normalize_type($type, $delta, $message) {
		$type = trim((string)$type);
		$map = my_credits_type_labels();
		if($type !== '' && isset($map[$type])) return $type;
		$type = my_credits_infer_type($delta, $message);
		return isset($map[$type]) ? $type : 'other';
	}

	/* ============================================================
	 * 幂等键（ref）与每日计数
	 * ============================================================ */

	function my_credits_sanitize_ref($ref) {
		$ref = preg_replace('/[^A-Za-z0-9_:.\-]/', '', (string)$ref);
		return substr((string)$ref, 0, 64);
	}

	// 占位成功返回 TRUE；已存在（重复请求）返回 FALSE
	function my_credits_ref_claim($uid, $ref) {
		$ref = my_credits_sanitize_ref($ref);
		if($ref === '') return TRUE;
		my_credits_db_init();
		global $db;
		$link = my_credits_wlink();
		if(!$link) return TRUE;
		$tp = $db->tablepre;
		$uid = intval($uid);
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$sql = "INSERT IGNORE INTO `{$tp}user_credits_ref` (`ref`,`uid`,`logid`,`create_date`) VALUES ('".addslashes($ref)."',$uid,0,$now)";
		try {
			$n = $link->exec($sql);
		} catch(Exception $e) {
			return TRUE;
		}
		return intval($n) === 1;
	}

	function my_credits_ref_release($ref) {
		$ref = my_credits_sanitize_ref($ref);
		if($ref === '') return;
		global $db;
		if(empty($db)) return;
		db_exec("DELETE FROM `{$db->tablepre}user_credits_ref` WHERE `ref`='".addslashes($ref)."' AND `logid`=0");
	}

	function my_credits_ref_finish($ref, $logid) {
		$ref = my_credits_sanitize_ref($ref);
		if($ref === '') return;
		global $db;
		if(empty($db)) return;
		db_exec("UPDATE `{$db->tablepre}user_credits_ref` SET `logid`=".intval($logid)." WHERE `ref`='".addslashes($ref)."'");
	}

	function my_credits_log_by_ref($ref) {
		$ref = my_credits_sanitize_ref($ref);
		if($ref === '') return NULL;
		my_credits_db_init();
		global $db;
		if(empty($db)) return NULL;
		return db_sql_find_one("SELECT * FROM `{$db->tablepre}user_credits_log` WHERE `ref`='".addslashes($ref)."' ORDER BY `logid` DESC LIMIT 1");
	}

	// 每日次数上限：成功占用一次返回 TRUE；已达上限返回 FALSE
	function my_credits_daily_take($uid, $action, $cap) {
		$uid = intval($uid);
		$action = preg_replace('/[^A-Za-z0-9_]/', '', (string)$action);
		$cap = intval($cap);
		if($uid <= 0 || $action === '') return FALSE;
		if($cap <= 0) return TRUE;
		my_credits_db_init();
		global $db;
		$link = my_credits_wlink();
		if(!$link) return TRUE;
		$tp = $db->tablepre;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$day = intval(date('Ymd', $now));
		try {
			$n = $link->exec("UPDATE `{$tp}user_credits_daily` SET `count`=`count`+1, `update_date`=$now WHERE `uid`=$uid AND `action`='$action' AND `day`=$day AND `count` < $cap");
			if(intval($n) === 1) return TRUE;
			$n = $link->exec("INSERT IGNORE INTO `{$tp}user_credits_daily` (`uid`,`action`,`day`,`count`,`create_date`,`update_date`) VALUES ($uid,'$action',$day,1,$now,$now)");
			return intval($n) === 1;
		} catch(Exception $e) {
			return TRUE;
		}
	}

	/* ============================================================
	 * 提示与流水写入
	 * ============================================================ */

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

	function my_credits_log_add($uid, $delta, $balance_before, $balance, $message, $type = '', $ref = '', $operator_uid = 0) {
		my_credits_db_init();
		$message = (string)$message;
		function_exists('mb_substr') AND $message = mb_substr($message, 0, 200);
		return db_insert('user_credits_log', array(
			'uid'            => intval($uid),
			'credits'        => intval($delta),
			'balance_before' => intval($balance_before),
			'balance'        => intval($balance),
			'type'           => my_credits_normalize_type($type, $delta, $message),
			'ref'            => my_credits_sanitize_ref($ref),
			'operator_uid'   => intval($operator_uid),
			'message'        => $message,
			'create_date'    => isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time(),
		));
	}

	/*
	 * 增减积分（无条件，可正可负；负向自动封顶到 0，不产生负余额）。
	 * 成功返回 TRUE，失败返回 FALSE。
	 * $type 可指定流水分类；$ref 为幂等键（重复请求直接返回 TRUE 不重复变更）。
	 */
	function my_credits_update($uid, $credits, $message = '', $enable_notify = TRUE, $type = '', $ref = '', $operator_uid = 0) {
		global $db;
		$uid = intval($uid);
		$credits = intval($credits);
		if($uid <= 0 || $credits === 0 || empty($db)) return FALSE;
		my_credits_db_init();

		$ref = my_credits_sanitize_ref($ref);
		if($ref !== '' && !my_credits_ref_claim($uid, $ref)) return TRUE;

		$tablepre = $db->tablepre;
		$row = db_sql_find_one("SELECT credits FROM `{$tablepre}user` WHERE uid=$uid");
		if(empty($row)) {
			$ref !== '' AND my_credits_ref_release($ref);
			return FALSE;
		}
		$before = intval($row['credits']);
		$actual = $credits;
		if($credits < 0) {
			$target = max(0, $before + $credits);
			$actual = $target - $before;
		}
		if($actual === 0) {
			// 余额已为 0：无需变更，不写流水
			$ref !== '' AND my_credits_ref_release($ref);
			return TRUE;
		}
		if($actual < 0) {
			$r = db_exec("UPDATE `{$tablepre}user` SET credits = GREATEST(credits + ({$actual}), 0) WHERE uid=$uid");
		} else {
			$r = db_exec("UPDATE `{$tablepre}user` SET credits = credits + ({$actual}) WHERE uid=$uid");
		}
		if($r === FALSE) {
			$ref !== '' AND my_credits_ref_release($ref);
			return FALSE;
		}

		$user = my_credits_refresh_user($uid);
		$after = isset($user['credits']) ? intval($user['credits']) : max(0, $before + $actual);
		$applied = $after - $before;
		if($applied === 0) $applied = $actual;

		$logid = my_credits_log_add($uid, $applied, $before, $after, $message, $type, $ref, $operator_uid);
		if($ref !== '' && !empty($logid)) my_credits_ref_finish($ref, $logid);

		my_credits_maybe_prune();

		$setting = my_credits_setting();
		if($enable_notify && !empty($setting['notify']) && !empty($GLOBALS['uid']) && $uid == $GLOBALS['uid']) {
			my_credits_notify($applied, $message);
		}
		return TRUE;
	}

	/*
	 * 原子条件扣减：仅当余额充足时扣减，绝不产生负分。
	 * 成功返回 TRUE，余额不足/失败返回 FALSE。
	 */
	function my_credits_consume($uid, $amount, $message = '', $enable_notify = TRUE, $type = '', $ref = '') {
		global $db;
		$uid = intval($uid);
		$amount = abs(intval($amount));
		if($uid <= 0 || $amount <= 0 || empty($db)) return FALSE;
		my_credits_db_init();

		$ref = my_credits_sanitize_ref($ref);
		if($ref !== '' && !my_credits_ref_claim($uid, $ref)) return TRUE;

		$tablepre = $db->tablepre;
		$before = my_credits_balance($uid, TRUE);
		$r = db_exec("UPDATE `{$tablepre}user` SET credits = credits - {$amount} WHERE uid=$uid AND credits >= {$amount}");
		if($r === FALSE || $r === 0) {
			$ref !== '' AND my_credits_ref_release($ref);
			return FALSE;
		}

		$user = my_credits_refresh_user($uid);
		$after = isset($user['credits']) ? intval($user['credits']) : max(0, $before - $amount);

		$logid = my_credits_log_add($uid, -$amount, $before, $after, $message, $type !== '' ? $type : 'consume', $ref, 0);
		if($ref !== '' && !empty($logid)) my_credits_ref_finish($ref, $logid);

		my_credits_maybe_prune();

		$setting = my_credits_setting();
		if($enable_notify && !empty($setting['notify']) && !empty($GLOBALS['uid']) && $uid == $GLOBALS['uid']) {
			my_credits_notify(-$amount, $message);
		}
		return TRUE;
	}

	// 退款便捷函数（正向，type=refund）
	function my_credits_refund($uid, $amount, $message = '', $enable_notify = FALSE, $ref = '') {
		$amount = abs(intval($amount));
		if($amount <= 0) return FALSE;
		return my_credits_update($uid, $amount, $message !== '' ? $message : '退款', $enable_notify, 'refund', $ref);
	}

	/* ============================================================
	 * 流水查询 / 清理 / 统计
	 * ============================================================ */

	function my_credits_log_find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20) {
		my_credits_db_init();
		empty($orderby) AND $orderby = array('logid' => -1);
		return db_find('user_credits_log', $cond, $orderby, $page, $pagesize);
	}

	function my_credits_log_count($cond = array()) {
		my_credits_db_init();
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
		my_credits_db_init();
		$before = (($time ? $time : time())) - $days * 86400;
		$tablepre = $db->tablepre;
		db_exec("DELETE FROM `{$tablepre}user_credits_ref` WHERE `logid`=0 AND `create_date` < {$before}");
		return db_exec("DELETE FROM `{$tablepre}user_credits_log` WHERE create_date < {$before}");
	}

	// 按配置自动清理（每请求极低概率触发，避免频繁统计）
	function my_credits_maybe_prune() {
		static $done = FALSE;
		if($done) return;
		$done = TRUE;
		$setting = my_credits_setting();
		$days = intval($setting['log_keep_days']);
		if(mt_rand(1, 1000) !== 1) return;
		if($days > 0) my_credits_log_clean($days);
		global $db;
		if(!empty($db)) {
			$cut = intval(date('Ymd', time() - 90 * 86400));
			@db_exec("DELETE FROM `{$db->tablepre}user_credits_daily` WHERE `day` < {$cut}");
			@db_exec("DELETE FROM `{$db->tablepre}user_credits_task` WHERE `day` < {$cut}");
			$before = time() - 7 * 86400;
			@db_exec("DELETE FROM `{$db->tablepre}user_credits_ref` WHERE `logid`=0 AND `create_date` < {$before}");
		}
	}

	/* ============================================================
	 * 运营统计 / 排行
	 * ============================================================ */

	function my_credits_global_stats() {
		my_credits_db_init();
		global $db;
		$empty = array('users'=>0,'total_balance'=>0,'total_logs'=>0,'total_income'=>0,'total_outcome'=>0,'today_logs'=>0,'today_income'=>0,'today_outcome'=>0);
		if(empty($db)) return $empty;
		$tp = $db->tablepre;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$today_start = strtotime(date('Y-m-d', $now));
		$u = db_sql_find_one("SELECT COUNT(*) users, SUM(credits) total FROM `{$tp}user`");
		$a = db_sql_find_one("SELECT COUNT(*) cnt, SUM(CASE WHEN credits>0 THEN credits ELSE 0 END) income, SUM(CASE WHEN credits<0 THEN -credits ELSE 0 END) outcome FROM `{$tp}user_credits_log`");
		$t = db_sql_find_one("SELECT COUNT(*) cnt, SUM(CASE WHEN credits>0 THEN credits ELSE 0 END) income, SUM(CASE WHEN credits<0 THEN -credits ELSE 0 END) outcome FROM `{$tp}user_credits_log` WHERE create_date >= {$today_start}");
		return array(
			'users'         => $u ? intval(isset($u['users']) ? $u['users'] : 0) : 0,
			'total_balance' => $u ? intval(isset($u['total']) ? $u['total'] : 0) : 0,
			'total_logs'    => $a ? intval(isset($a['cnt']) ? $a['cnt'] : 0) : 0,
			'total_income'  => $a ? intval(isset($a['income']) ? $a['income'] : 0) : 0,
			'total_outcome' => $a ? intval(isset($a['outcome']) ? $a['outcome'] : 0) : 0,
			'today_logs'    => $t ? intval(isset($t['cnt']) ? $t['cnt'] : 0) : 0,
			'today_income'  => $t ? intval(isset($t['income']) ? $t['income'] : 0) : 0,
			'today_outcome' => $t ? intval(isset($t['outcome']) ? $t['outcome'] : 0) : 0,
		);
	}

	function my_credits_top_balances($limit = 8) {
		my_credits_db_init();
		global $db;
		if(empty($db)) return array();
		$limit = max(1, min(50, intval($limit)));
		$tp = $db->tablepre;
		$rows = db_sql_find("SELECT uid, credits FROM `{$tp}user` ORDER BY credits DESC, uid ASC LIMIT $limit");
		$out = array();
		foreach((array)$rows as $r) {
			$uid = intval($r['uid']);
			$name = 'uid#'.$uid;
			if($uid > 0 && function_exists('user_read_cache')) {
				$u = user_read_cache($uid);
				if(!empty($u) && isset($u['username'])) $name = $u['username'];
			}
			$out[] = array('uid'=>$uid, 'username'=>$name, 'credits'=>intval($r['credits']));
		}
		return $out;
	}

	function my_credits_rank($uid) {
		$uid = intval($uid);
		if($uid <= 0) return 0;
		global $db;
		if(empty($db)) return 0;
		$my = my_credits_balance($uid);
		$tp = $db->tablepre;
		$row = db_sql_find_one("SELECT COUNT(*) AS num FROM `{$tp}user` WHERE credits > $my");
		return $row ? intval($row['num']) + 1 : 1;
	}

	// 策略键 -> 中文标签，用于后台展示
	function my_credits_policy_label($key) {
		$map = array(
			'policy_register'  => '注册奖励',
			'policy_login'     => '每日登录',
			'policy_thread'    => '发布主题',
			'policy_post'      => '回复帖子',
			'policy_digest'    => '主题加精',
			'policy_top'       => '主题置顶',
			'daily_thread_max' => '每日发主题奖励上限',
			'daily_post_max'   => '每日回帖奖励上限',
		);
		return isset($map[$key]) ? $map[$key] : $key;
	}
	/* ============================================================
	 * 每日任务（v4）
	 * ============================================================ */

	function my_credits_task_defs() {
		$s = my_credits_setting();
		$all = array(
			'checkin' => array('name'=>'每日签到', 'icon'=>'icon-calendar', 'target'=>1, 'credits'=>max(0, intval($s['task_checkin_credits'])), 'on'=>!empty($s['task_checkin_on'])),
			'login'   => array('name'=>'每日登录', 'icon'=>'icon-sign-in',  'target'=>1, 'credits'=>max(0, intval($s['task_login_credits'])),   'on'=>!empty($s['task_login_on'])),
			'thread'  => array('name'=>'发布主题', 'icon'=>'icon-pencil',   'target'=>1, 'credits'=>max(0, intval($s['task_thread_credits'])),  'on'=>!empty($s['task_thread_on'])),
			'post'    => array('name'=>'回复帖子', 'icon'=>'icon-comment',  'target'=>max(1, intval($s['task_post_target'])), 'credits'=>max(0, intval($s['task_post_credits'])), 'on'=>!empty($s['task_post_on'])),
		);
		$out = array();
		foreach($all as $k=>$v) {
			if(!empty($v['on']) && intval($v['credits']) > 0) $out[$k] = $v;
		}
		return $out;
	}

	function my_credits_task_progress($uid, $task, $delta = 1, $day = 0) {
		$uid = intval($uid);
		$task = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$task);
		$delta = max(1, intval($delta));
		if($uid <= 0 || $task === '') return FALSE;
		my_credits_db_init();
		global $db;
		$link = my_credits_wlink();
		if(!$link) return FALSE;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$day = intval($day) > 0 ? intval($day) : intval(date('Ymd', $now));
		$tp = $db->tablepre;
		$sql = "INSERT INTO `{$tp}user_credits_task` (`uid`,`day`,`task`,`progress`,`claimed`,`update_date`) VALUES ($uid,$day,'$task',$delta,0,$now) ON DUPLICATE KEY UPDATE `progress`=`progress`+$delta, `update_date`=$now";
		try { $link->exec($sql); return TRUE; } catch(Exception $e) { return FALSE; }
	}

	function my_credits_task_today($uid) {
		$uid = intval($uid);
		$defs = my_credits_task_defs();
		if($uid <= 0 || !$defs) return array();
		my_credits_db_init();
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$day = intval(date('Ymd', $now));
		$rows = db_find('user_credits_task', array('uid'=>$uid, 'day'=>$day));
		$map = array();
		foreach((array)$rows as $r) { $map[$r['task']] = $r; }
		$out = array();
		foreach($defs as $k=>$d) {
			$r = isset($map[$k]) ? $map[$k] : array();
			$progress = isset($r['progress']) ? intval($r['progress']) : 0;
			$claimed = !empty($r['claimed']) ? 1 : 0;
			$target = max(1, intval($d['target']));
			$out[$k] = array(
				'key' => $k, 'name' => $d['name'], 'icon' => $d['icon'], 'target' => $target,
				'credits' => intval($d['credits']), 'progress' => min($progress, $target),
				'raw_progress' => $progress, 'claimed' => $claimed,
				'can_claim' => (!$claimed && $progress >= $target) ? 1 : 0,
			);
		}
		return $out;
	}

	function my_credits_task_claim($uid, $task) {
		$uid = intval($uid);
		$task = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$task);
		$defs = my_credits_task_defs();
		if($uid <= 0 || !isset($defs[$task])) return array('ok'=>FALSE, 'error'=>'任务不存在或已关闭');
		$d = $defs[$task];
		$target = max(1, intval($d['target']));
		my_credits_db_init();
		global $db;
		$tp = $db->tablepre;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$day = intval(date('Ymd', $now));
		$n = db_exec("UPDATE `{$tp}user_credits_task` SET `claimed`=1, `update_date`=$now WHERE `uid`=$uid AND `day`=$day AND `task`='".addslashes($task)."' AND `claimed`=0 AND `progress` >= $target");
		if($n !== 1) return array('ok'=>FALSE, 'error'=>'任务尚未完成或奖励已领取');
		$credits = max(0, intval($d['credits']));
		$ok = my_credits_update($uid, $credits, '每日任务：'.$d['name'], TRUE, 'task', 'task:'.$uid.':'.$day.':'.$task);
		if(!$ok) {
			db_exec("UPDATE `{$tp}user_credits_task` SET `claimed`=0 WHERE `uid`=$uid AND `day`=$day AND `task`='".addslashes($task)."'");
			return array('ok'=>FALSE, 'error'=>'奖励发放失败，请稍后重试');
		}
		return array('ok'=>TRUE, 'credits'=>$credits, 'balance'=>my_credits_balance($uid, TRUE));
	}

	/* ============================================================
	 * 转赠 / 打赏（v4）
	 * ============================================================ */

	function my_credits_transfer($from_uid, $to_uid, $amount, $note = '') {
		$from_uid = intval($from_uid);
		$to_uid = intval($to_uid);
		$amount = intval($amount);
		$note = mb_substr(trim((string)$note), 0, 60);
		$setting = my_credits_setting();
		if(empty($setting['transfer_on'])) return array('ok'=>FALSE, 'error'=>'转赠功能已关闭');
		if($from_uid <= 0) return array('ok'=>FALSE, 'error'=>'请先登录');
		if($to_uid <= 0) return array('ok'=>FALSE, 'error'=>'收款用户不存在');
		if($from_uid === $to_uid) return array('ok'=>FALSE, 'error'=>'不能转赠给自己');
		$min = max(1, intval($setting['transfer_min']));
		if($amount < $min) return array('ok'=>FALSE, 'error'=>'最少转赠 '.$min.' 积分');
		$to = function_exists('user_read') ? user_read($to_uid) : array();
		if(empty($to)) return array('ok'=>FALSE, 'error'=>'收款用户不存在');
		if(intval(isset($to['gid']) ? $to['gid'] : 0) === 7) return array('ok'=>FALSE, 'error'=>'该用户已被封禁，无法接收');
		$from = function_exists('user_read') ? user_read($from_uid) : array();
		$to_name = isset($to['username']) ? $to['username'] : ('UID#'.$to_uid);
		$from_name = isset($from['username']) ? $from['username'] : ('UID#'.$from_uid);
		$fee_pct = max(0, min(100, floatval($setting['transfer_fee_percent'])));
		$fee = $fee_pct > 0 ? intval(floor($amount * $fee_pct / 100)) : 0;
		$total = $amount + $fee;
		if($total <= $amount) $total = $amount;
		$daily_max = intval($setting['transfer_daily_max']);
		if($daily_max > 0) {
			my_credits_db_init();
			global $db;
			$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
			$today_start = strtotime(date('Y-m-d', $now));
			$row = db_sql_find_one("SELECT SUM(-credits) AS used FROM `{$db->tablepre}user_credits_log` WHERE uid=$from_uid AND `type`='transfer_out' AND create_date >= $today_start");
			$used = $row ? intval($row['used']) : 0;
			if($used + $total > $daily_max) return array('ok'=>FALSE, 'error'=>'今日转赠额度不足（剩余 '.max(0, $daily_max - $used).'）');
		}
		$base = 'transfer:'.$from_uid.':'.$to_uid.':'.date('YmdHis').':'.mt_rand(10000, 99999);
		$msg_out = '转赠给 '.$to_name.($fee > 0 ? '（手续费 '.$fee.'）' : '').($note !== '' ? '：'.$note : '');
		if(!my_credits_consume($from_uid, $total, $msg_out, TRUE, 'transfer_out', $base.':out')) {
			return array('ok'=>FALSE, 'error'=>'积分不足（需 '.$total.'，含手续费 '.$fee.'）');
		}
		$msg_in = '收到 '.$from_name.' 的转赠'.($note !== '' ? '：'.$note : '');
		$ok = my_credits_update($to_uid, $amount, $msg_in, TRUE, 'transfer_in', $base.':in');
		if(!$ok) {
			my_credits_update($from_uid, $total, '转赠失败退款', FALSE, 'refund', $base.':refund');
			return array('ok'=>FALSE, 'error'=>'收款失败，已退回积分');
		}
		return array('ok'=>TRUE, 'credits'=>$amount, 'fee'=>$fee, 'balance'=>my_credits_balance($from_uid, TRUE));
	}

	/* ============================================================
	 * 兑换码（v4）
	 * ============================================================ */

	function my_credits_redeem_gen_code() {
		$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$code = '';
		for($i = 0; $i < 12; $i++) {
			try { $code .= $chars[random_int(0, strlen($chars) - 1)]; }
			catch(Exception $e) { $code .= $chars[mt_rand(0, strlen($chars) - 1)]; }
		}
		return $code;
	}

	function my_credits_redeem_create($credits, $max_uses = 1, $expire_days = 0, $note = '') {
		$credits = intval($credits);
		$max_uses = max(0, intval($max_uses));
		$expire_days = max(0, intval($expire_days));
		if($credits <= 0) return array('ok'=>FALSE, 'error'=>'积分数量必须大于 0');
		my_credits_db_init();
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$expire_date = $expire_days > 0 ? ($now + $expire_days * 86400) : 0;
		$note = mb_substr(trim((string)$note), 0, 100);
		for($i = 0; $i < 5; $i++) {
			$code = my_credits_redeem_gen_code();
			$exists = db_find_one('user_credits_redeem', array('code'=>$code));
			if(!empty($exists)) continue;
			$id = db_insert('user_credits_redeem', array(
				'code'=>$code, 'credits'=>$credits, 'max_uses'=>$max_uses, 'used_count'=>0,
				'expire_date'=>$expire_date, 'enabled'=>1, 'note'=>$note, 'create_date'=>$now,
			));
			if($id) return array('ok'=>TRUE, 'id'=>intval($id), 'code'=>$code);
		}
		return array('ok'=>FALSE, 'error'=>'生成失败，请重试');
	}

	function my_credits_redeem_list($page = 1, $pagesize = 30) {
		my_credits_db_init();
		return db_find('user_credits_redeem', array(), array('id'=>-1), max(1, intval($page)), max(1, intval($pagesize)));
	}

	function my_credits_redeem_count() {
		my_credits_db_init();
		return intval(db_count('user_credits_redeem', array()));
	}

	function my_credits_redeem_delete($id) {
		my_credits_db_init();
		$id = intval($id);
		if($id <= 0) return FALSE;
		$row = db_find_one('user_credits_redeem', array('id'=>$id));
		if(empty($row)) return FALSE;
		db_delete('user_credits_redeem_use', array('code'=>$row['code']));
		db_delete('user_credits_redeem', array('id'=>$id));
		return TRUE;
	}

	function my_credits_redeem_toggle($id, $enabled) {
		my_credits_db_init();
		return db_update('user_credits_redeem', array('id'=>intval($id)), array('enabled'=>intval($enabled) ? 1 : 0));
	}

	function my_credits_redeem($uid, $code) {
		$uid = intval($uid);
		$code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$code));
		$code = substr($code, 0, 32);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'请先登录');
		if($code === '') return array('ok'=>FALSE, 'error'=>'请输入兑换码');
		my_credits_db_init();
		global $db;
		$tp = $db->tablepre;
		$row = db_find_one('user_credits_redeem', array('code'=>$code));
		if(empty($row)) return array('ok'=>FALSE, 'error'=>'兑换码不存在');
		if(empty($row['enabled'])) return array('ok'=>FALSE, 'error'=>'兑换码已停用');
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		if(!empty($row['expire_date']) && intval($row['expire_date']) < $now) return array('ok'=>FALSE, 'error'=>'兑换码已过期');
		$max_uses = intval($row['max_uses']);
		if($max_uses > 0 && intval($row['used_count']) >= $max_uses) return array('ok'=>FALSE, 'error'=>'兑换码已被领完');
		$link = my_credits_wlink();
		if(!$link) return array('ok'=>FALSE, 'error'=>'系统繁忙，请稍后重试');
		try {
			$n = $link->exec("INSERT IGNORE INTO `{$tp}user_credits_redeem_use` (`code`,`uid`,`create_date`) VALUES ('".addslashes($code)."',$uid,$now)");
		} catch(Exception $e) { return array('ok'=>FALSE, 'error'=>'系统繁忙，请稍后重试'); }
		if(intval($n) !== 1) return array('ok'=>FALSE, 'error'=>'您已兑换过该兑换码');
		$id = intval($row['id']);
		$n = db_exec("UPDATE `{$tp}user_credits_redeem` SET `used_count`=`used_count`+1 WHERE `id`=$id AND `enabled`=1 AND (`max_uses`=0 OR `used_count` < `max_uses`) AND (`expire_date`=0 OR `expire_date` >= $now)");
		if($n !== 1) {
			db_delete('user_credits_redeem_use', array('code'=>$code, 'uid'=>$uid));
			return array('ok'=>FALSE, 'error'=>'兑换码已被领完或已失效');
		}
		$credits = intval($row['credits']);
		$ok = my_credits_update($uid, $credits, '兑换码：'.substr($code, 0, 4).'****', TRUE, 'redeem', 'redeem:'.$code.':'.$uid);
		if(!$ok) {
			db_exec("UPDATE `{$tp}user_credits_redeem` SET `used_count`=GREATEST(`used_count`-1,0) WHERE `id`=$id");
			db_delete('user_credits_redeem_use', array('code'=>$code, 'uid'=>$uid));
			return array('ok'=>FALSE, 'error'=>'兑换失败，请稍后重试');
		}
		return array('ok'=>TRUE, 'credits'=>$credits, 'balance'=>my_credits_balance($uid, TRUE));
	}

	/* ============================================================
	 * 通胀监控（近 N 天发放 / 消耗）
	 * ============================================================ */

	function my_credits_inflation_stats($days = 7) {
		my_credits_db_init();
		global $db;
		$days = max(1, min(90, intval($days)));
		$out = array('days'=>$days,'income'=>0,'outcome'=>0,'net'=>0,'ratio'=>0.0,'today_income'=>0,'today_outcome'=>0,'top_sources'=>array(),'warn'=>FALSE);
		if(empty($db)) return $out;
		$tp = $db->tablepre;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$since = $now - $days * 86400;
		$today_start = strtotime(date('Y-m-d', $now));
		$r = db_sql_find_one("SELECT SUM(CASE WHEN credits>0 THEN credits ELSE 0 END) income, SUM(CASE WHEN credits<0 THEN -credits ELSE 0 END) outcome FROM `{$tp}user_credits_log` WHERE create_date >= $since");
		$t = db_sql_find_one("SELECT SUM(CASE WHEN credits>0 THEN credits ELSE 0 END) income, SUM(CASE WHEN credits<0 THEN -credits ELSE 0 END) outcome FROM `{$tp}user_credits_log` WHERE create_date >= $today_start");
		$income = $r ? intval(isset($r['income']) ? $r['income'] : 0) : 0;
		$outcome = $r ? intval(isset($r['outcome']) ? $r['outcome'] : 0) : 0;
		$out['income'] = $income; $out['outcome'] = $outcome; $out['net'] = $income - $outcome;
		$out['ratio'] = ($income + $outcome) > 0 ? round($income * 100 / ($income + $outcome), 1) : 0.0;
		$out['today_income'] = $t ? intval(isset($t['income']) ? $t['income'] : 0) : 0;
		$out['today_outcome'] = $t ? intval(isset($t['outcome']) ? $t['outcome'] : 0) : 0;
		$rows = db_sql_find("SELECT `type`, SUM(credits) AS s FROM `{$tp}user_credits_log` WHERE create_date >= $since AND credits > 0 GROUP BY `type` ORDER BY s DESC LIMIT 3");
		foreach((array)$rows as $row) {
			$ty = isset($row['type']) && $row['type'] !== '' ? $row['type'] : 'other';
			$out['top_sources'][] = array('type'=>$ty, 'label'=>my_credits_type_label($ty), 'credits'=>intval($row['s']));
		}
		$setting = my_credits_setting();
		$warn = intval(isset($setting['inflation_warn_percent']) ? $setting['inflation_warn_percent'] : 70);
		$out['warn'] = ($income + $outcome) > 0 && $out['ratio'] >= $warn;
		return $out;
	}

}
