<?php
!defined('DEBUG') AND exit('Forbidden');

$tablepre = $db->tablepre;

// 签到状态（每人一行）
db_exec("CREATE TABLE IF NOT EXISTS `{$tablepre}my_checkin` (
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  `days` int(11) unsigned NOT NULL DEFAULT '0',
  `total_days` int(11) unsigned NOT NULL DEFAULT '0',
  `max_days` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`uid`),
  KEY `create_date` (`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

// 逐日流水（日历 / 统计）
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

// 初始化默认设置
if(function_exists('kv_get') && empty(kv_get('my_checkin_setting'))) {
	kv_set('my_checkin_setting', array(
		'enable'         => 1,
		'credits_base'   => 10,
		'credits_step'   => 2,
		'credits_max'    => 50,
		'streak_days'    => 7,
		'streak_credits' => 20,
	));
}
kv_set('my_checkin_schema', 2);
