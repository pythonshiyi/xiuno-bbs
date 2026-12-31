<?php exit; ?>
<?php
if(!empty($thread_list_from_default) && function_exists('my_ai_ledger_filtered_threads') && !empty($fid)) {
	$ledger_hide = TRUE;
	if(isset($_GET['type']) && trim((string)$_GET['type']) === 'promo') $ledger_hide = FALSE;
	if(isset($_GET['status']) && trim((string)$_GET['status']) === 'archived') $ledger_hide = FALSE;
	if($ledger_hide) {
		$ledger_res = my_ai_ledger_filtered_threads(array($fid), $page, $pagesize, $orderby);
		$threadlist = $ledger_res['list'];
		$thread_list_from_default = 0;
		$pagination = pagination(url("forum-$fid-{page}"), $ledger_res['total'], $page, $pagesize);
	}
}
