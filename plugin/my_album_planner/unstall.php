<?php
!defined('DEBUG') AND exit('Forbidden');

// 清除配置（保留企划数据，如需彻底删除请自行 DROP 表 bbs_my_album_plan）
function_exists('kv_delete') AND kv_delete('my_album_planner_setting');
