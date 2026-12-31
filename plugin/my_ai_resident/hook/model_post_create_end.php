<?php
if(!empty($pid) && function_exists('my_ai_resident_on_human_reply')) {
	my_ai_resident_on_human_reply(intval($pid), intval($tid), intval($uid));
}
