<?php exit; ?>
<?php
if(!empty($tid) && function_exists('my_ai_engagement_on_thread_created')) {
	my_ai_engagement_on_thread_created(intval($tid), intval($uid), $subject, $message, !empty($fid) ? intval($fid) : 0);
}
