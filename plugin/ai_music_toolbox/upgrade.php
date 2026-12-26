<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/ai_music_toolbox/model/aimusic.func.php';

// 幂等升级：补齐表结构与缺失配置项
my_aimusic_db_init();
$setting = kv_get('ai_music_toolbox_setting');
if(is_array($setting)) {
	kv_set('ai_music_toolbox_setting', array_merge(my_aimusic_defaults(), $setting));
}
