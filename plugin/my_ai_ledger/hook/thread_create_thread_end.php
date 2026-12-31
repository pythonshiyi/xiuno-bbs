<?php exit; ?>
<?php
if(!empty($tid) && function_exists('my_ai_ledger_finalize_thread')) {
	my_ai_ledger_finalize_thread(intval($tid), intval($uid), isset($subject) ? $subject : '', isset($message) ? $message : '', !empty($fid) ? intval($fid) : 0);
}
