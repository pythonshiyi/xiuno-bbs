<?php
!defined('DEBUG') AND exit('Forbidden');

// 仅清除配置；保留 AI 居民账号、用户组与 bbs_ai_resident 数据，便于重新启用。
function_exists('kv_delete') AND kv_delete('my_ai_resident_setting');
