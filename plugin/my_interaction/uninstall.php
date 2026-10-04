<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_interaction/model/interaction.func.php';

global $db;
if(!empty($db)) {
	$tp = $db->tablepre;
	db_exec("DROP TABLE IF EXISTS `{$tp}my_interaction_like`");
	db_exec("DROP TABLE IF EXISTS `{$tp}my_interaction_favorite`");
	db_exec("DROP TABLE IF EXISTS `{$tp}my_interaction_follow`");
}

function_exists('kv_set') AND kv_set('my_interaction_setting', NULL);
