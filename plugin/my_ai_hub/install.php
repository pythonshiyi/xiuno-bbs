<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_ai_hub/model/hub.func.php';

// 建表
my_ai_hub_db_init();

// 合并补齐默认配置（保留已有）
if(function_exists('kv_get')) {
	$cur = kv_get('my_ai_hub_setting');
	$cur = is_array($cur) ? $cur : array();
	kv_set('my_ai_hub_setting', array_merge(my_ai_hub_defaults(), $cur));
}
