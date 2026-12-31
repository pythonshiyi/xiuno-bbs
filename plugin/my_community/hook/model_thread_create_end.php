<?php exit; ?>
<?php
if(!empty($tid) && function_exists('my_community_ensure_meta')) {
	my_community_ensure_meta(intval($tid), !empty($fid) ? intval($fid) : 0);
}
