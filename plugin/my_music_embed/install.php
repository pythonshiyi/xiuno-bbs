<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_music_embed/model/music.func.php';

// 建表（惰性函数亦可，这里显式执行一次）
my_music_db_init();

// 合并补齐默认配置（保留已有）
if(function_exists('kv_get')) {
	$cur = kv_get('my_music_embed_setting');
	$cur = is_array($cur) ? $cur : array();
	kv_set('my_music_embed_setting', array_merge(my_music_defaults(), $cur));
}

// 若已安装内容广场，注册音乐内容类型
$mme_setting = my_music_setting();
function_exists('my_music_ensure_hub_type') AND my_music_ensure_hub_type($mme_setting['hub_type']);
