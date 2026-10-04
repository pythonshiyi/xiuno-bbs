<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_ai_core/model/ai.func.php';

// 仅在尚未配置时写入默认值（保留已有 key/url/model）
if(function_exists('kv_get') && empty(kv_get('my_ai_core_setting'))) {
	kv_set('my_ai_core_setting', my_ai_core_defaults());
}
