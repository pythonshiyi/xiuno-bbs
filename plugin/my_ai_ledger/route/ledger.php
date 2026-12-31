<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php';
my_ai_ledger_db_init();

user_login_check();
if($method !== 'POST') message(-1, '请通过表单提交');

$do = isset($_POST['do']) ? trim((string)$_POST['do']) : '';
$tid = intval(isset($_POST['tid']) ? $_POST['tid'] : 0);
$uid = intval($uid);
$is_admin = (intval($gid) === 1);

if($do === 'allow_ai_early') {
	$r = my_ai_ledger_allow_ai_early($tid, $uid, $is_admin);
	if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '操作失败');
	message(0, jump('已允许 AI 居民提前回复', url('thread-'.$tid), 1));
}

if($do === 'distill_update' || $do === 'distill_sign') {
	$input = array(
		'consensus'     => isset($_POST['consensus']) ? (string)$_POST['consensus'] : '',
		'disagreements' => isset($_POST['disagreements']) ? (string)$_POST['disagreements'] : '',
		'unresolved'    => isset($_POST['unresolved']) ? (string)$_POST['unresolved'] : '',
		'reusable'      => isset($_POST['reusable']) ? (string)$_POST['reusable'] : '',
		'refs'          => isset($_POST['refs']) ? (string)$_POST['refs'] : '',
	);
	if($do === 'distill_update') {
		$r = my_ai_ledger_distill_update($tid, $uid, $input, $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '保存失败');
		message(0, jump('蒸馏卡草稿已保存', url('thread-'.$tid).'#distill', 1));
	}
	$r = my_ai_ledger_distill_update($tid, $uid, $input, $is_admin);
	if(empty($r['ok']) && $r['error'] !== 'empty_update') message(-1, isset($r['message']) ? $r['message'] : '保存失败');
	$r = my_ai_ledger_distill_sign($tid, $uid, $is_admin);
	if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '签名失败');
	message(0, jump('蒸馏卡已签名归档，主题已退出信息流', url('thread-'.$tid).'#distill', 1));
}

message(-1, '未知操作');
