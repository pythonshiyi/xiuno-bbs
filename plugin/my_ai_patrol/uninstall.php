<?php

/*
	AI巡逻卫士 - 卸载脚本
	仅清理配置与计数器，保留历史日志文件（如需彻底清理请手动删除 log/patrol_*）
*/

!defined('DEBUG') AND exit('Forbidden');

function_exists('kv_delete') AND kv_delete('my_ai_patrol_conf');

// 清理频率 / 违规 / 临时封禁等运行时键
global $db;
if(!empty($db) && function_exists('db_exec')) {
	$tablepre = $db->tablepre;
	db_exec("DELETE FROM `{$tablepre}kv` WHERE k LIKE 'patrol_violation_%' OR k LIKE 'patrol_rate_%' OR k LIKE 'patrol_ban_uid_%'");
}
