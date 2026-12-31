<?php exit; ?>
<?php
if(!empty($thread_list_from_default) && function_exists('my_ai_ledger_filtered_threads')) {
	$ledger_fids = !empty($fids) ? $fids : (function_exists('arrlist_values') && !empty($forumlist_show) ? arrlist_values($forumlist_show, 'fid') : array());
	$ledger_hide = !empty($ledger_fids);
	if(isset($_GET['type']) && trim((string)$_GET['type']) === 'promo') $ledger_hide = FALSE;
	if(isset($_GET['status']) && trim((string)$_GET['status']) === 'archived') $ledger_hide = FALSE;
	if($ledger_hide) {
		$ledger_res = my_ai_ledger_filtered_threads($ledger_fids, $page, $pagesize, $order);
		$threadlist = $ledger_res['list'];
		$thread_list_from_default = 0;
		$pagination = pagination(url("$route-{page}"), $ledger_res['total'], $page, $pagesize);
	}
}
