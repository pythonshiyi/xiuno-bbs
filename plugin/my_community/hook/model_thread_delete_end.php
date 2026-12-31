<?php exit; ?>
<?php
if(!empty($tid) && function_exists('my_community_delete_meta')) {
	my_community_delete_meta(intval($tid));
}
