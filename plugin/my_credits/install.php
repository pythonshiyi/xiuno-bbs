<?php
!defined('DEBUG') AND exit('Forbidden');

// 引入模型以复用表结构与默认配置
$model_file = APP_PATH.'plugin/my_credits/model/credits.func.php';
is_file($model_file) AND include_once $model_file;

$tablepre = $db->tablepre;
$sql = function_exists('my_credits_log_sql') ? my_credits_log_sql($tablepre) : "CREATE TABLE IF NOT EXISTS `{$tablepre}user_credits_log` (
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
db_exec($sql);

// 初始化默认设置（仅在尚未配置时）
if(function_exists('kv_get') && empty(kv_get('my_credits_setting')) && function_exists('my_credits_defaults')) {
    kv_set('my_credits_setting', my_credits_defaults());
}
