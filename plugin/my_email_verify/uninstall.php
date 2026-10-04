<?php

/*
	插件卸载脚本
	保留 conf/conf.php 中的邮箱验证开关（避免破坏站点配置），
	清理本插件的 KV 设置与频次限制计数表。
*/

!defined('DEBUG') AND exit('Forbidden');

kv_set('my_email_verify_setting', NULL);

// 删除频次限制计数表
$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
if($db) {
	db_exec("DROP TABLE IF EXISTS `".$db->tablepre."email_verify_rate`");
}

?>
