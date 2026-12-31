<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_ai_core/model/ai.func.php';

// 调用计量表（#30）
my_ai_core_db_init();

// 仅在尚未配置时写入默认值；已配置则合并补齐新字段（保留已有 key/url/model）
if(function_exists('kv_get')) {
	$cur = kv_get('my_ai_core_setting');
	$cur = is_array($cur) ? $cur : array();
	kv_set('my_ai_core_setting', array_merge(my_ai_core_defaults(), $cur));
}
