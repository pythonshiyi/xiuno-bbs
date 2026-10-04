<?php
!defined('DEBUG') AND exit('Forbidden');

$tablepre = $db->tablepre;
db_exec("DROP TABLE IF EXISTS `{$tablepre}my_checkin`;");
db_exec("DROP TABLE IF EXISTS `{$tablepre}my_checkin_log`;");
function_exists('kv_delete') AND kv_delete('my_checkin_setting');
function_exists('kv_delete') AND kv_delete('my_checkin_schema');
