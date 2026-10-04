if(in_array($action, array('likes', 'favorites', 'following', 'followers'), TRUE)) {
	include _include(APP_PATH.'plugin/my_interaction/route/my_interaction.php');
	exit;
}
