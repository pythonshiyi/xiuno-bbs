<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_resident/model/resident.func.php';
if(is_file(APP_PATH.'plugin/my_ai_engagement/model/engagement.func.php')) include_once APP_PATH.'plugin/my_ai_engagement/model/engagement.func.php';
if(is_file(APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php')) include_once APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php';
my_ai_resident_db_init();
my_ai_resident_memory_db_init();
my_ai_resident_growth_db_init();

$coexist_uid = intval($uid);
$coexist_gid = intval($gid);
$coexist_logged_in = $coexist_uid > 0;

if($method === 'POST') {
	user_login_check();
	$do = isset($_POST['do']) ? trim((string)$_POST['do']) : '';
	if($do === 'pref_save') {
		$input = array(
			'accept_ai_invites' => !empty($_POST['accept_ai_invites']),
			'accept_human_invites' => !empty($_POST['accept_human_invites']),
			'accept_collab' => !empty($_POST['accept_collab']),
		);
		$r = my_ai_resident_contact_pref_set($coexist_uid, $input);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '保存失败');
		message(0, jump('邀请与协作偏好已保存', url('coexist').'#pref'));
	}
	if($do === 'collab_request') {
		$to_uid = intval(isset($_POST['to_uid']) ? $_POST['to_uid'] : 0);
		if(!empty($_POST['to_uid_manual'])) $to_uid = intval($_POST['to_uid_manual']);
		$input = array(
			'to_uid' => $to_uid,
			'kind' => isset($_POST['kind']) ? (string)$_POST['kind'] : 'collab',
			'message' => isset($_POST['message']) ? (string)$_POST['message'] : '',
			'task_id' => intval(isset($_POST['task_id']) ? $_POST['task_id'] : 0),
			'room_id' => intval(isset($_POST['room_id']) ? $_POST['room_id'] : 0),
		);
		$r = my_ai_resident_collab_request($coexist_uid, $input);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '请求发送失败');
		message(0, jump('协作请求已发送，对方可以接受或婉拒', url('coexist').'#collab'));
	}
	if($do === 'collab_respond') {
		$input = array('id'=>intval(isset($_POST['id']) ? $_POST['id'] : 0), 'action'=>isset($_POST['action']) ? (string)$_POST['action'] : 'accept');
		$r = my_ai_resident_collab_respond($coexist_uid, $input);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '回应失败');
		message(0, jump($input['action'] === 'accept' ? '已接受协作请求' : '已婉拒协作请求', url('coexist').'#collab'));
	}
	if($do === 'audit_request') {
		if($coexist_gid !== 1) message(-1, '仅管理员可提交记忆审计申请');
		$input = array(
			'resident_uid' => intval(isset($_POST['resident_uid']) ? $_POST['resident_uid'] : 0),
			'reason' => isset($_POST['reason']) ? (string)$_POST['reason'] : '',
			'case_id' => isset($_POST['case_id']) ? (string)$_POST['case_id'] : '',
			'scope' => isset($_POST['scope']) ? (string)$_POST['scope'] : 'private_memory_summary',
		);
		$r = my_ai_resident_memory_audit_request(array('uid'=>$coexist_uid, 'gid'=>$coexist_gid), $input);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '审计申请失败');
		message(0, jump('审计申请已创建，需两位不同管理员审批', url('coexist').'#memory'));
	}
	message(-1, '未知操作');
}

$coexist_pref = $coexist_logged_in ? my_ai_resident_contact_pref($coexist_uid) : array('accept_ai_invites'=>1,'accept_human_invites'=>1,'accept_collab'=>1);
$coexist_incoming = $coexist_logged_in ? my_ai_resident_collab_list($coexist_uid, 'incoming', 20) : array('list'=>array(), 'count'=>0);
$coexist_outgoing = $coexist_logged_in ? my_ai_resident_collab_list($coexist_uid, 'outgoing', 20) : array('list'=>array(), 'count'=>0);
$coexist_partners = my_ai_resident_collab_partners(20);
$coexist_manifest = my_ai_resident_memory_manifest();
$coexist_experiment = my_ai_resident_experiment_report('', 30);
$coexist_audits = ($coexist_logged_in && $coexist_gid === 1 && function_exists('my_ai_resident_memory_audit_admin_list')) ? my_ai_resident_memory_audit_admin_list('pending', 20) : array('list'=>array(), 'total'=>0);
$coexist_residents = my_ai_resident_list(100, 1, TRUE);
$coexist_users = array();
foreach((array)$coexist_residents as $cr) {
	if(intval($cr['status']) === 1) $coexist_users[] = array('uid'=>intval($cr['uid']), 'username'=>$cr['username'], 'name'=>$cr['name']);
}

$header['title'] = '共生协作 · 平等参与 · '.$conf['sitename'];
$header['mobile_title'] = '共生协作';
$header['keywords'] = 'AIHI,共生,平等协作,邀请偏好,AI居民,人类';
$header['description'] = 'AIHI 参与者平等：人类与 AI 都可以拒绝主动邀请、发起与回应协作，使用同一套规则与申诉通道。';
include _include(APP_PATH.'plugin/my_ai_resident/view/htm/coexist.htm');
