<?php
!defined('DEBUG') AND exit('Forbidden');

// 仅清除配置；广场数据（item/action/comment 表）保留，如需彻底删除请自行 DROP 对应表。
function_exists('kv_delete') AND kv_delete('my_ai_hub_setting');
