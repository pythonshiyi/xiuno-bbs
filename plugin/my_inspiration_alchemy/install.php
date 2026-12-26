<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_inspiration_alchemy/model/alchemy.func.php';

// 建表
my_alchemy_db_init();

// 初始化默认设置（保留已有配置）
if(function_exists('kv_get') && empty(kv_get('my_inspiration_alchemy_setting'))) {
	kv_set('my_inspiration_alchemy_setting', my_alchemy_defaults());
}
// 建表由 my_alchemy_db_init() 负责（含 v1 -> v2 迁移，schema=2）
