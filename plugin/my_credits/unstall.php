<?php
!defined('DEBUG') AND exit('Forbidden');

// 卸载：删除积分流水、幂等记录、每日计数表与相关配置
// 注意：此操作会永久删除所有积分流水，请谨慎卸载。
$tablepre = $db->tablepre;
db_exec("DROP TABLE IF EXISTS `{$tablepre}user_credits_log`;");
db_exec("DROP TABLE IF EXISTS `{$tablepre}user_credits_ref`;");
db_exec("DROP TABLE IF EXISTS `{$tablepre}user_credits_daily`;");

function_exists('kv_delete') AND kv_delete('my_credits_setting');
function_exists('kv_delete') AND kv_delete('my_credits_schema');
