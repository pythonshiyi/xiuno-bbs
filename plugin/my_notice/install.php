<?php
!defined('DEBUG') AND exit('Forbidden');

$tablepre = $db->tablepre;

// 站内通知表
$sql = "CREATE TABLE IF NOT EXISTS `{$tablepre}my_notice` (
  `nid` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `from_uid` int(11) unsigned NOT NULL DEFAULT '0',
  `type` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `content` text NOT NULL,
  `is_read` tinyint(1) unsigned NOT NULL DEFAULT '0',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`nid`),
  KEY `uid_is_read` (`uid`, `is_read`),
  KEY `create_date` (`create_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
db_exec($sql);

// 全站公告表
$sql = "CREATE TABLE IF NOT EXISTS `{$tablepre}my_notice_broadcast` (
  `bid` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `message` text NOT NULL,
  `type` varchar(16) NOT NULL DEFAULT 'info',
  `start_time` int(11) unsigned NOT NULL DEFAULT '0',
  `end_time` int(11) unsigned NOT NULL DEFAULT '0',
  `priority` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `source` varchar(32) NOT NULL DEFAULT 'admin',
  `create_date` int(11) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`bid`),
  KEY `active_time` (`start_time`, `end_time`),
  KEY `source` (`source`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
db_exec($sql);

// 迁移：为已有表补充 source 列
$cols = db_sql_find("SHOW COLUMNS FROM `{$tablepre}my_notice_broadcast` LIKE 'source'");
if(empty($cols)) {
	db_exec("ALTER TABLE `{$tablepre}my_notice_broadcast` ADD COLUMN `source` varchar(32) NOT NULL DEFAULT 'admin' AFTER `priority`");
	db_exec("ALTER TABLE `{$tablepre}my_notice_broadcast` ADD INDEX `source` (`source`)");
}

// 写入配置文件
file_replace_var(APP_PATH."plugin/my_notice/conf.json", array('installed'=>1, 'enable'=>1), TRUE);

// 默认设置
if(!kv_get('my_notice_setting')) {
	kv_set('my_notice_setting', array(
		'duration'       => 5000,
		'position'       => 'top',
		'enable_credits' => 1,
		'poll_interval'  => 30000,
	));
}

// 自动清理缓存，确保钩子生效
rmdir_recusive($conf['tmp_path'], TRUE);

?>
