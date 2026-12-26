<?php
!defined('DEBUG') AND exit('Forbidden');

// 仅清除配置；音乐墙数据（my_music_item 表）保留，如需彻底删除请自行 DROP。
function_exists('kv_delete') AND kv_delete('my_music_embed_setting');
