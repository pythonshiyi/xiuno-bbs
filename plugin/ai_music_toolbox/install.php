<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/ai_music_toolbox/model/aimusic.func.php';

// 建表（作品库 / 互动 / 用量）
my_aimusic_db_init();

// 初始化默认设置（不覆盖已有）
if(function_exists('kv_get') && !is_array(kv_get('ai_music_toolbox_setting'))) {
	kv_set('ai_music_toolbox_setting', my_aimusic_defaults());
}
