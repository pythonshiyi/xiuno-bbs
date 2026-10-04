<?php

/*
	AI巡逻卫士 - 安装脚本
*/

!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_ai_patrol/model/patrol.func.php';

// 仅在尚未配置时写入默认值
if(function_exists('kv_get') && empty(kv_get('my_ai_patrol_conf'))) {
	kv_set('my_ai_patrol_conf', patrol_defaults());
}
