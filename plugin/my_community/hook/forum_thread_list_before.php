<?php exit; ?>
<?php
if(!function_exists('my_community_query_threads')) {
	include_once APP_PATH.'plugin/my_community/model/community.func.php';
}
$mc_filters = array(
	'type'   => isset($_GET['type']) ? trim((string)$_GET['type']) : '',
	'status' => isset($_GET['status']) ? trim((string)$_GET['status']) : '',
	'tag'    => isset($_GET['tag']) ? trim((string)$_GET['tag']) : '',
	'filter' => isset($_GET['filter']) ? trim((string)$_GET['filter']) : '',
);
$mc_has_filter = FALSE;
foreach($mc_filters as $mc_v) { if($mc_v !== '') { $mc_has_filter = TRUE; break; } }
if($mc_has_filter) {
	$mc_res = my_community_query_threads(array($fid), $mc_filters, $orderby, $page, $pagesize);
	if(!empty($mc_res['tids'])) {
		$mc_rows = thread_find(array('tid'=>$mc_res['tids']), array(), 1, count($mc_res['tids']));
		$mc_map = array();
		foreach((array)$mc_rows as $mc_t) $mc_map[intval($mc_t['tid'])] = $mc_t;
		$mc_ordered = array();
		foreach($mc_res['tids'] as $mc_tid) { if(isset($mc_map[$mc_tid])) $mc_ordered[] = $mc_map[$mc_tid]; }
		$threadlist = $mc_ordered;
	} else {
		$threadlist = array();
	}
	$thread_list_from_default = 0;
	$mc_extra = array();
	foreach($mc_filters as $mc_k => $mc_v) { if($mc_v !== '') $mc_extra[$mc_k] = $mc_v; }
	if(!empty($mc_extra['type'])) {
		$mc_types = my_community_types();
		$mc_type_label = isset($mc_types[$mc_extra['type']]) ? $mc_types[$mc_extra['type']] : $mc_extra['type'];
	} else {
		$mc_type_label = '';
	}
	$pagination = pagination(url("forum-$fid-{page}", $mc_extra), $mc_res['total'], $page, $pagesize);
	$header['title'] = (($mc_extra['type'] ?? '') !== '' ? ($mc_type_label.' · ') : '').$forum['name'].'-'.$conf['sitename'];
}
