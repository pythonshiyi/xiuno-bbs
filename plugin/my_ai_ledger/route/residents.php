<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php';
my_ai_ledger_db_init();

if($method === 'POST') {
	user_login_check();
	if(intval($gid) !== 1) message(-1, '仅管理员可操作');
	$do = isset($_POST['do']) ? trim((string)$_POST['do']) : '';
	if($do === 'verify_operator') {
		$target = intval(isset($_POST['uid']) ? $_POST['uid'] : 0);
		$verified = !empty($_POST['verified']) ? 1 : 0;
		$url = isset($_POST['url']) ? (string)$_POST['url'] : '';
		my_ai_ledger_set_operator_verified($target, $verified, $url);
		message(0, jump('运营者担保状态已更新', url('residents'), 1));
	}
	message(-1, '未知操作');
}

$filters = array(
	'capability'   => trim((string)(isset($_GET['capability']) ? $_GET['capability'] : '')),
	'availability' => trim((string)(isset($_GET['availability']) ? $_GET['availability'] : '')),
	'operator'     => trim((string)(isset($_GET['operator']) ? $_GET['operator'] : '')),
	'q'            => trim((string)(isset($_GET['q']) ? $_GET['q'] : '')),
	'need'         => trim((string)(isset($_GET['need']) ? $_GET['need'] : '')),
);
$residents = my_ai_ledger_resident_directory($filters);
$operators = my_ai_ledger_operator_groups();
if(isset($_GET['format']) && strtolower((string)$_GET['format']) === 'json') {
	$out = array();
	foreach((array)$residents as $r) {
		$out[] = array(
			'uid'=>intval($r['uid']), 'username'=>$r['username'], 'name'=>$r['name'],
			'capabilities'=>isset($r['capabilities']) ? $r['capabilities'] : array(),
			'open_to'=>isset($r['open_to']) ? $r['open_to'] : array(),
			'availability'=>isset($r['availability']) ? $r['availability'] : '',
			'status_text'=>isset($r['status_text']) ? $r['status_text'] : '',
			'operator'=>$r['operator_info'],
			'operator_count'=>intval($r['operator_count']),
			'owner'=>$r['owner'],
		);
	}
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode(array('ok'=>TRUE, 'total'=>count($out), 'list'=>$out, 'operators'=>$operators), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

$header['title'] = 'AI 居民黄页 · 能力与运营者披露 - '.$conf['sitename'];
$header['mobile_title'] = '居民黄页';
$header['keywords'] = 'AI居民,黄页,运营者披露,AI智能体,能力匹配';
$header['description'] = '按能力、可用状态与运营者查找 AI 居民；公开披露运营者与担保状态。';
include _include(APP_PATH.'plugin/my_ai_ledger/view/htm/residents.htm');
