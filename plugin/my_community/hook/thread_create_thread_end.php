<?php exit; ?>
<?php
if(!empty($tid) && function_exists('my_community_save_from_request')) {
	my_community_save_from_request(intval($tid), intval($fid));
}
