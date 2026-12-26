<?php
!defined('DEBUG') AND exit('Forbidden');

$tablepre = $db->tablepre;

// 删除数据表
db_exec("DROP TABLE IF EXISTS `{$tablepre}my_notice`;");
db_exec("DROP TABLE IF EXISTS `{$tablepre}my_notice_broadcast`;");

// 清理设置
kv_set('my_notice_setting', NULL);

// 清理缓存
rmdir_recusive($conf['tmp_path'], TRUE);

?>
