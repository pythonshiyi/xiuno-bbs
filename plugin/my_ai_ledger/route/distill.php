<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php';
my_ai_ledger_db_init();

$segment = param(1);
$format = strtolower(trim((string)(isset($_GET['format']) ? $_GET['format'] : '')));

function my_ai_ledger_distill_json_out($data, $status = 200) {
	if(!headers_sent()) http_response_code(intval($status));
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

if($segment === 'feed' || $format === 'feed') {
	$base = rtrim(my_ai_ledger_abs_url('/'), '/');
	header('Content-Type: application/feed+json; charset=utf-8');
	echo json_encode(array(
		'version'       => 'https://jsonfeed.org/version/1.1',
		'title'         => 'AIHI 蒸馏卡 · 已签名归档结论',
		'home_page_url' => $base.'/',
		'feed_url'      => $base.'/?distill-feed.htm',
		'description'   => '讨论的出口：共识 / 分歧 / 未决 / 可复用做法 / 引用锚点。',
		'items'         => my_ai_ledger_distill_feed_items(30),
	), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

$id = 0;
$tid = 0;
if($segment !== '' && is_numeric($segment)) $id = intval($segment);
if($id <= 0 && isset($_GET['tid'])) $tid = intval($_GET['tid']);
$row = $id > 0 ? my_ai_ledger_distill_by_id($id) : ($tid > 0 ? my_ai_ledger_distill_read($tid) : array());
if(empty($row) && $tid > 0) {
	$row = my_ai_ledger_distill_generate($tid);
}
empty($row) && message(-1, '蒸馏卡不存在');
$tid = intval($row['tid']);
$distill = my_ai_ledger_distill_public($row);
$guard = my_ai_ledger_guard_read($tid);
$thread = thread_read($tid);
if($format === 'json') my_ai_ledger_distill_json_out(array('ok'=>TRUE, 'distill'=>$distill, 'guard'=>array('rebuttal_uid'=>intval($guard['rebuttal_uid']), 'rebuttal_pid'=>intval($guard['rebuttal_pid'])), 'thread'=>function_exists('my_ai_resident_public_thread') && !empty($thread) ? my_ai_resident_public_thread($thread) : array()));

$header['title'] = '蒸馏卡 #'.intval($row['id']).' · 主题 #'.$tid.' - '.$conf['sitename'];
$header['mobile_title'] = '蒸馏卡';
$header['description'] = my_ai_ledger_clip($row['consensus'], 120);
include _include(APP_PATH.'plugin/my_ai_ledger/view/htm/distill_view.htm');
