<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 每日签到 —— 核心模型
 * ------------------------------------------------------------
 * my_checkin       : 每人一行的签到状态（最近签到时间、当前连续、累计、历史最长）
 * my_checkin_log   : 逐日流水（用于日历 / 统计），(uid,date) 唯一，防重复
 * 并发安全：状态更新使用带条件的原子 UPDATE + INSERT IGNORE。
 */

if(!function_exists('my_checkin_defaults')) {

	// 默认设置（新增项自动补齐）
	function my_checkin_defaults() {
		return array(
			'enable'        => 1,   // 是否开启签到
			'credits_base'  => 10,  // 基础奖励
			'credits_step'  => 2,   // 每多连续一天增加
			'credits_max'   => 50,  // 单日上限
			'streak_bonus'  => 0,   // 连续满 N 天额外奖励开关（0=关闭）
			'streak_days'   => 7,   // 连续多少天触发额外奖励
			'streak_credits'=> 20,  // 额外奖励积分
			'streak_tiers'  => '3:10,7:30,15:80,30:200', // 连续签到阶梯（天数:额外积分，逗号或换行分隔）
		);
	}

	function my_checkin_setting() {
		$s = kv_get('my_checkin_setting');
		if(!is_array($s)) $s = array();
		return array_merge(my_checkin_defaults(), $s);
	}

	// 表结构自愈 / 升级（整体只执行一次，通过 kv 标记版本）
	function my_checkin_db_init() {
		static $done = FALSE;
		if($done) return;
		$done = TRUE;

		global $db;
		if(empty($db)) return;
		if(intval(kv_get('my_checkin_schema')) >= 2) return;

		$tablepre = $db->tablepre;

		// 逐日流水表
		db_exec("CREATE TABLE IF NOT EXISTS `{$tablepre}my_checkin_log` (
			`logid` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`date` int(11) unsigned NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			`days` int(11) unsigned NOT NULL DEFAULT '0',
			`credits` int(11) NOT NULL DEFAULT '0',
			PRIMARY KEY (`logid`),
			UNIQUE KEY `uid_date` (`uid`,`date`),
			KEY `date` (`date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		// 状态表补充字段
		$cols = db_sql_find("SHOW COLUMNS FROM `{$tablepre}my_checkin`");
		$names = array();
		foreach((array)$cols as $c) { isset($c['Field']) AND $names[$c['Field']] = TRUE; }
		isset($names['total_days']) OR db_exec("ALTER TABLE `{$tablepre}my_checkin` ADD COLUMN `total_days` int(11) unsigned NOT NULL DEFAULT '0'");
		isset($names['max_days']) OR db_exec("ALTER TABLE `{$tablepre}my_checkin` ADD COLUMN `max_days` int(11) unsigned NOT NULL DEFAULT '0'");

		// 老数据回填
		db_exec("UPDATE `{$tablepre}my_checkin` SET total_days = days WHERE total_days = 0");
		db_exec("UPDATE `{$tablepre}my_checkin` SET max_days = days WHERE max_days < days");

		kv_set('my_checkin_schema', 2);
	}

	// 读取用户签到状态
	function my_checkin_read($uid) {
		$uid = intval($uid);
		if($uid <= 0) return array();
		return db_find_one('my_checkin', array('uid'=>$uid));
	}

	// 判断某时间戳是否已签到（当天）
	function my_checkin_is_today($checkin, $today_start) {
		return !empty($checkin) && intval($checkin['create_date']) >= intval($today_start);
	}

	/*
	 * 原子签到：成功返回 TRUE，重复/失败返回 FALSE。
	 * - 已有记录且今天未签：条件 UPDATE（行锁串行化并发）
	 * - 无记录：INSERT IGNORE（唯一主键兜底）
	 */
	function my_checkin_try_safe($uid, $time, $days, $today_start) {
		my_checkin_db_init();
		global $db;
		$table = $db->tablepre.'my_checkin';
		$uid = intval($uid); $time = intval($time); $days = intval($days); $today_start = intval($today_start);
		if($uid <= 0) return FALSE;

		$n = db_exec("UPDATE `$table` SET create_date = $time, days = $days,
			total_days = total_days + 1, max_days = GREATEST(max_days, $days)
			WHERE uid = $uid AND create_date < $today_start");
		if($n > 0) return TRUE;

		$check = db_find_one('my_checkin', array('uid'=>$uid));
		if(empty($check)) {
			$m = db_exec("/* INSERT */ INSERT IGNORE INTO `$table` (uid, create_date, days, total_days, max_days) VALUES ($uid, $time, 1, 1, 1)");
			if($m > 0) return TRUE;
		}
		return FALSE;
	}

	// 写一条逐日流水（(uid,date) 唯一，重复自动忽略）
	function my_checkin_log_add($uid, $time, $days, $credits) {
		my_checkin_db_init();
		global $db;
		$date = intval(date('Ymd', intval($time)));
		$sql = "/* INSERT */ INSERT IGNORE INTO `{$db->tablepre}my_checkin_log`
			(uid, `date`, create_date, days, credits)
			VALUES (".intval($uid).", $date, ".intval($time).", ".intval($days).", ".intval($credits).")";
		return db_exec($sql);
	}

	// 某用户某月（$ym 形如 202610）已签到的“日”数组
	function my_checkin_log_month($uid, $ym) {
		my_checkin_db_init();
		global $db;
		$uid = intval($uid); $ym = intval($ym);
		if($uid <= 0 || $ym <= 0) return array();
		$from = $ym * 100;
		$to = ($ym + 1) * 100;
		$list = db_sql_find("SELECT `date` FROM `{$db->tablepre}my_checkin_log` WHERE uid = $uid AND `date` > $from AND `date` < $to ORDER BY `date` ASC");
		$days = array();
		foreach((array)$list as $row) { $days[] = intval(substr((string)$row['date'], 6, 2)); }
		return $days;
	}

	// 全局统计
	function my_checkin_stats() {
		my_checkin_db_init();
		global $db;
		$tablepre = $db->tablepre;
		$today = intval(date('Ymd'));
		$row = db_sql_find_one("SELECT COUNT(*) AS n FROM `{$tablepre}my_checkin_log` WHERE `date` = $today");
		$total = db_sql_find_one("SELECT COUNT(*) AS n FROM `{$tablepre}my_checkin_log`");
		$users = db_sql_find_one("SELECT COUNT(*) AS n FROM `{$tablepre}my_checkin`");
		return array(
			'today' => $row ? intval($row['n']) : 0,
			'total' => $total ? intval($total['n']) : 0,
			'users' => $users ? intval($users['n']) : 0,
		);
	}

	// 解析连续签到阶梯配置：返回 array(day => credits)，按天数升序
	function my_checkin_parse_tiers($setting = NULL) {
		$setting === NULL AND $setting = my_checkin_setting();
		$raw = isset($setting['streak_tiers']) ? (string)$setting['streak_tiers'] : '';
		$tiers = array();
		foreach(preg_split('/[\r\n,，;；]+/u', $raw) as $line) {
			$line = trim($line);
			if($line === '' || strpos($line, ':') === FALSE) continue;
			list($d, $c) = array_map('trim', explode(':', $line, 2));
			$d = intval($d); $c = intval($c);
			if($d <= 0 || $d > 3650 || $c <= 0) continue;
			$tiers[$d] = $c;
		}
		ksort($tiers, SORT_NUMERIC);
		return $tiers;
	}

	function my_checkin_tier_bonus($days, $setting = NULL) {
		$days = intval($days);
		if($days <= 0) return 0;
		$tiers = my_checkin_parse_tiers($setting);
		return isset($tiers[$days]) ? intval($tiers[$days]) : 0;
	}

	// 计算本次签到应得积分（含连续阶梯奖励）
	function my_checkin_calc_credits($days, $setting = NULL) {
		$setting === NULL AND $setting = my_checkin_setting();
		$base = intval($setting['credits_base']);
		$step = intval($setting['credits_step']);
		$max  = intval($setting['credits_max']);
		$credits = $base + (max(1, intval($days)) - 1) * $step;
		if($max > 0 && $credits > $max) $credits = $max;
		// 连续满 N 天额外奖励（旧配置兼容）
		$sd = intval($setting['streak_days']);
		if($sd > 0 && intval($days) > 0 && intval($days) % $sd === 0) {
			$credits += intval($setting['streak_credits']);
		}
		// 连续签到阶梯奖励（v2.2）
		$credits += my_checkin_tier_bonus($days, $setting);
		return $credits;
	}

	/* ------------------------- 排行榜 ------------------------- */

	// 排行榜类型白名单
	function my_checkin_rank_type($type) {
		return in_array($type, array('streak', 'total', 'max'), TRUE) ? $type : 'streak';
	}

	/**
	 * 获取排行榜
	 * $type: streak=连续签到榜（仅统计连续未中断的用户）/ total=累计签到榜 / max=历史最长连续榜
	 */
	function my_checkin_rank($type = 'streak', $limit = 20) {
		my_checkin_db_init();
		global $db;
		$tablepre = $db->tablepre;
		$type = my_checkin_rank_type($type);
		$limit = max(1, min(100, intval($limit)));

		$where = '';
		if($type == 'streak') {
			$order = 'days DESC, create_date DESC';
			// 连续中断（超过昨天未签）的不计入连续榜
			$where = 'WHERE create_date >= '.intval(strtotime('-1 day', strtotime(date('Y-m-d'))));
		} elseif($type == 'total') {
			$order = 'total_days DESC, days DESC, create_date DESC';
		} else {
			$order = 'max_days DESC, days DESC, create_date DESC';
		}

		$list = db_sql_find("SELECT uid, days, total_days, max_days, create_date FROM `{$tablepre}my_checkin` $where ORDER BY $order LIMIT $limit");
		$list = $list ? $list : array();

		$uids = array();
		foreach($list as $row) { $uids[] = intval($row['uid']); }
		$users = $uids ? user_find_by_uids(implode(',', $uids)) : array();
		foreach($list as &$row) {
			$row['user'] = isset($users[$row['uid']]) ? $users[$row['uid']] : array();
		}
		unset($row);
		return $list;
	}

	// 获取某用户在指定榜单中的名次（未参与或连续中断返回 0）
	function my_checkin_user_rank($uid, $type = 'streak') {
		my_checkin_db_init();
		global $db;
		$tablepre = $db->tablepre;
		$uid = intval($uid);
		if($uid <= 0) return 0;

		$row = db_sql_find_one("SELECT days, total_days, max_days, create_date FROM `{$tablepre}my_checkin` WHERE uid = $uid");
		if(empty($row)) return 0;

		$type = my_checkin_rank_type($type);
		$extra = '';
		if($type == 'streak') {
			$yesterday = intval(strtotime('-1 day', strtotime(date('Y-m-d'))));
			if(intval($row['create_date']) < $yesterday) return 0;
			$col = 'days';
			$val = intval($row['days']);
			$extra = " AND create_date >= $yesterday";
		} elseif($type == 'total') {
			$col = 'total_days';
			$val = intval($row['total_days']);
		} else {
			$col = 'max_days';
			$val = intval($row['max_days']);
		}

		$r = db_sql_find_one("SELECT COUNT(*) AS n FROM `{$tablepre}my_checkin` WHERE `$col` > $val $extra");
		return intval($r['n']) + 1;
	}
}
