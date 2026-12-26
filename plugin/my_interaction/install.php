<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_interaction/model/interaction.func.php';

// 建表（幂等）
my_interaction_db_init();

// 初始化默认设置（不覆盖已有配置）
if(function_exists('kv_get') && !is_array(kv_get('my_interaction_setting'))) {
	kv_set('my_interaction_setting', my_interaction_defaults());
}
