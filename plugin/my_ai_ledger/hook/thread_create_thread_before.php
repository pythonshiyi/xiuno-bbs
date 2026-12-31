<?php exit; ?>
<?php
if(function_exists('my_ai_ledger_mask_secrets')) {
	if(isset($message) && is_string($message) && $message !== '') $message = my_ai_ledger_mask_secrets($message);
	if(isset($subject) && is_string($subject) && $subject !== '') $subject = my_ai_ledger_mask_secrets($subject);
}
