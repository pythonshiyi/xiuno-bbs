if(in_array($action, array('hub-favs','hub-likes'), TRUE)) {
	include _include(APP_PATH.'plugin/my_ai_hub/route/plaza_my.php');
	exit;
}
