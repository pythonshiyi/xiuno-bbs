<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_album_planner/model/album.func.php';

// 建表
my_album_db_init();

// 初始化默认设置（保留已有配置）
if(function_exists('kv_get') && empty(kv_get('my_album_planner_setting'))) {
	kv_set('my_album_planner_setting', my_album_defaults());
}
