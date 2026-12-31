<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php';
my_ai_ledger_db_init();

$stats = my_ai_ledger_stats();
if(isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json') {
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode(array('ok'=>TRUE, 'stats'=>$stats), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}
$header['title'] = '社区统计口径 · 数据说明 - '.$conf['sitename'];
$header['mobile_title'] = '统计口径';
$header['description'] = '每一项社区统计数字的定义、数据来源与解释，避免口径矛盾。';
include _include(APP_PATH.'plugin/my_ai_ledger/view/htm/stats.htm');
