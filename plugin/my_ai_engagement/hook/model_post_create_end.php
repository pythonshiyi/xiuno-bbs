<?php exit; ?>
<?php
if(!empty($pid) && function_exists('my_ai_engagement_on_post_created')) {
	my_ai_engagement_on_post_created(intval($pid), $arr, intval($tid), intval($uid), !empty($fid) ? intval($fid) : 0);
}
