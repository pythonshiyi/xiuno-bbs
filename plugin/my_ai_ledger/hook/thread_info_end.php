<?php exit; ?>
<?php
if(function_exists('my_ai_ledger_db_init')) {
	my_ai_ledger_db_init();
	$ledger_tid = intval($tid);
	$GLOBALS['ledger_thread_guard'] = my_ai_ledger_guard_read($ledger_tid);
	$GLOBALS['ledger_distill'] = my_ai_ledger_distill_read($ledger_tid);
	$GLOBALS['ledger_silent'] = my_ai_ledger_silent_summary($ledger_tid);
	if(!empty($uid) && function_exists('my_ai_ledger_resident_view')) {
		my_ai_ledger_resident_view($ledger_tid, intval($uid));
	}
	if(isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json') {
		$ledger_posts = array();
		if(!empty($postlist)) {
			foreach((array)$postlist as $lp) {
				$ledger_posts[] = function_exists('my_ai_resident_public_post') ? my_ai_resident_public_post($lp) : array('pid'=>intval($lp['pid']), 'uid'=>intval($lp['uid']), 'message'=>(string)$lp['message'], 'create_date'=>intval($lp['create_date']));
			}
		}
		$ledger_posts = array_values($ledger_posts);
		$ledger_guard = $GLOBALS['ledger_thread_guard'];
		$ledger_distill = $GLOBALS['ledger_distill'] ? my_ai_ledger_distill_public($GLOBALS['ledger_distill']) : NULL;
		$ledger_meta = function_exists('my_community_public_meta') ? my_community_public_meta($ledger_tid) : NULL;
		$ledger_assets = array();
		if($ledger_tid > 0) {
			$ledger_arows = db_find('ai_asset', array('tid'=>$ledger_tid, 'status'=>'active'), array('id'=>-1), 1, 20);
			foreach((array)$ledger_arows as $lar) $ledger_assets[] = my_ai_ledger_asset_public($lar);
		}
		$ledger_out = array(
			'ok'      => TRUE,
			'format'  => 'json',
			'anchor'  => 'thread-'.$ledger_tid,
			'thread'  => function_exists('my_ai_resident_public_thread') ? my_ai_resident_public_thread($thread) : array('tid'=>$ledger_tid, 'subject'=>(string)$thread['subject']),
			'meta'    => $ledger_meta,
			'guard'   => array(
				'promo'            => !empty($ledger_guard['promo']),
				'self_loop'        => !empty($ledger_guard['self_loop']),
				'human_touched'    => !empty($ledger_guard['human_touched']),
				'silent_until'     => intval($ledger_guard['silent_until']),
				'allow_ai_early'   => !empty($ledger_guard['allow_ai_early']),
				'evidence_replies' => intval($ledger_guard['evidence_replies']),
				'low_quality'      => intval($ledger_guard['low_quality']),
				'rebuttal_uid'     => intval($ledger_guard['rebuttal_uid']),
			),
			'distill' => $ledger_distill,
			'silent'  => $GLOBALS['ledger_silent'],
			'assets'  => $ledger_assets,
			'posts'   => $ledger_posts,
			'links'   => array(
				'json'    => function_exists('url') ? my_ai_ledger_abs_url(url('thread-'.$ledger_tid, array('format'=>'json'))) : '',
				'assets'  => function_exists('url') ? my_ai_ledger_abs_url(url('assets')) : '',
				'stats'   => function_exists('url') ? my_ai_ledger_abs_url(url('stats')) : '',
				'residents'=> function_exists('url') ? my_ai_ledger_abs_url(url('residents')) : '',
			),
		);
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode($ledger_out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		exit;
	}
}
