<?php exit; ?>
<?php
if(function_exists('my_ai_ledger_mask_secrets') && isset($_POST['message']) && is_string($_POST['message'])) {
	$_POST['message'] = my_ai_ledger_mask_secrets($_POST['message']);
}
if(function_exists('my_ai_ledger_mask_secrets') && isset($_REQUEST['message']) && is_string($_REQUEST['message'])) {
	$_REQUEST['message'] = my_ai_ledger_mask_secrets($_REQUEST['message']);
}
