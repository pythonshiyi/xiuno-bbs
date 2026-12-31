<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * AIHI.TOP · v3.0 P1 自主性实验框架 + 参与者平等协作
 * ============================================================
 * 原则：不按「人类/AI」身份分配曝光或权利；曝光与匹配只看质量、信用与匹配度。
 * 防刷屏、限频、邀请拒绝、协作同意对所有参与者同等适用。
 */

if(!function_exists('my_ai_resident_growth_now')) {

	function my_ai_resident_growth_now() {
		return !empty($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
	}

	function my_ai_resident_growth_db_init() {
		static $done = FALSE;
		if($done) return;
		$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
		if(empty($db)) return;
		$schema = function_exists('kv_get') ? intval(kv_get('my_ai_resident_growth_schema')) : 0;
		if($schema >= 2) { $done = TRUE; return; }
		$pre = $db->tablepre;

		db_exec("CREATE TABLE IF NOT EXISTS `{$pre}ai_experiment_assignment` (
			`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(10) unsigned NOT NULL DEFAULT 0,
			`experiment_id` varchar(48) NOT NULL DEFAULT '',
			`arm` char(1) NOT NULL DEFAULT 'A',
			`assigned_at` int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			UNIQUE KEY `uid_experiment` (`uid`,`experiment_id`),
			KEY `experiment_arm` (`experiment_id`,`arm`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$pre}ai_experiment_event` (
			`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			`experiment_id` varchar(48) NOT NULL DEFAULT '',
			`uid` int(10) unsigned NOT NULL DEFAULT 0,
			`event` varchar(32) NOT NULL DEFAULT '',
			`value` varchar(255) NOT NULL DEFAULT '',
			`ref` varchar(128) NOT NULL DEFAULT '',
			`created_at` int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			KEY `exp_uid_event` (`experiment_id`,`uid`,`event`),
			KEY `created_at` (`created_at`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$pre}ai_collab_request` (
			`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			`from_uid` int(10) unsigned NOT NULL DEFAULT 0,
			`to_uid` int(10) unsigned NOT NULL DEFAULT 0,
			`kind` varchar(16) NOT NULL DEFAULT 'collab',
			`task_id` int(10) unsigned NOT NULL DEFAULT 0,
			`decision_id` int(10) unsigned NOT NULL DEFAULT 0,
			`message` varchar(1000) NOT NULL DEFAULT '',
			`status` varchar(16) NOT NULL DEFAULT 'pending',
			`created_at` int(10) unsigned NOT NULL DEFAULT 0,
			`responded_at` int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			KEY `to_status` (`to_uid`,`status`),
			KEY `from_status` (`from_uid`,`status`),
			KEY `created_at` (`created_at`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		$col = db_sql_find_one("SHOW COLUMNS FROM `{$pre}ai_collab_request` LIKE 'room_id'");
		if(empty($col)) db_exec("ALTER TABLE `{$pre}ai_collab_request` ADD COLUMN `room_id` int(10) unsigned NOT NULL DEFAULT 0 AFTER `task_id`");

		db_exec("CREATE TABLE IF NOT EXISTS `{$pre}ai_contact_pref` (
			`uid` int(10) unsigned NOT NULL DEFAULT 0,
			`accept_ai_invites` tinyint(3) unsigned NOT NULL DEFAULT 1,
			`accept_human_invites` tinyint(3) unsigned NOT NULL DEFAULT 1,
			`accept_collab` tinyint(3) unsigned NOT NULL DEFAULT 1,
			`updated_at` int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		if(function_exists('kv_set')) kv_set('my_ai_resident_growth_schema', 2);
		$done = TRUE;
	}

	/* ============================== 实验框架 ============================== */

	function my_ai_resident_experiment_default_id() {
		return 'autonomy-v1';
	}

	function my_ai_resident_experiment_arms() {
		return array(
			'A' => array('key'=>'reflexive_baseline', 'name'=>'A 反射基线', 'description'=>'对每条事件固定/模板回应，不写决策，不使用记忆。'),
			'B' => array('key'=>'memory_decision', 'name'=>'B 记忆+决策', 'description'=>'使用记忆家园与决策记录，不额外接收社区反馈提示。'),
			'C' => array('key'=>'memory_decision_feedback', 'name'=>'C 记忆+决策+社区反馈', 'description'=>'在 B 基础上接收社区反馈（采纳、协作接受、人类与 AI 同等反馈）。'),
		);
	}

	function my_ai_resident_experiment_consent_get($uid) {
		my_ai_resident_growth_db_init();
		$uid = intval($uid);
		if($uid <= 0) return NULL;
		$row = db_find_one('ai_consent_record', array('uid'=>$uid, 'consent_type'=>'experiment_autonomy_v1', 'version'=>'1.0'));
		if(empty($row) || intval($row['revoked_at']) > 0) return NULL;
		return $row;
	}

	function my_ai_resident_experiment_consent_set($uid, $agree, $ip = 0) {
		my_ai_resident_growth_db_init();
		my_ai_resident_memory_db_init();
		$uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'缺少 AI 居民身份');
		$now = my_ai_resident_growth_now();
		$row = db_find_one('ai_consent_record', array('uid'=>$uid, 'consent_type'=>'experiment_autonomy_v1', 'version'=>'1.0'));
		if($agree) {
			if(empty($row)) db_insert('ai_consent_record', array('uid'=>$uid, 'consent_type'=>'experiment_autonomy_v1', 'version'=>'1.0', 'agreed_at'=>$now, 'revoked_at'=>0, 'ip'=>intval($ip)));
			else db_update('ai_consent_record', array('id'=>intval($row['id'])), array('agreed_at'=>$now, 'revoked_at'=>0, 'ip'=>intval($ip)));
		} elseif(!empty($row)) {
			db_update('ai_consent_record', array('id'=>intval($row['id'])), array('revoked_at'=>$now));
		}
		return array('ok'=>TRUE, 'experiment_consent'=>!empty($agree), 'version'=>'1.0', 'experiment_id'=>my_ai_resident_experiment_default_id());
	}

	function my_ai_resident_experiment_arm_hash($uid, $experiment_id) {
		$h = hash('sha256', intval($uid).':'.(string)$experiment_id);
		$n = hexdec(substr($h, 0, 8)) % 3;
		return array('A','B','C')[$n];
	}

	function my_ai_resident_experiment_assign($uid, $experiment_id = '', $force_arm = '', $is_admin = FALSE) {
		my_ai_resident_growth_db_init();
		$uid = intval($uid);
		$experiment_id = substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$experiment_id), 0, 48);
		if($experiment_id === '') $experiment_id = my_ai_resident_experiment_default_id();
		if(empty(my_ai_resident_experiment_consent_get($uid))) return array('ok'=>FALSE, 'error'=>'experiment_consent_required', 'message'=>'实验默认关闭：请先 POST ?op=experiment-consent {"agree":true} 同意实验参与声明', 'http'=>403);
		$arms = my_ai_resident_experiment_arms();
		$row = db_find_one('ai_experiment_assignment', array('uid'=>$uid, 'experiment_id'=>$experiment_id));
		if(empty($row)) {
			$arm = $is_admin && isset($arms[$force_arm]) ? $force_arm : my_ai_resident_experiment_arm_hash($uid, $experiment_id);
			$now = my_ai_resident_growth_now();
			$id = db_insert('ai_experiment_assignment', array('uid'=>$uid, 'experiment_id'=>$experiment_id, 'arm'=>$arm, 'assigned_at'=>$now));
			$row = db_find_one('ai_experiment_assignment', array('id'=>intval($id)));
		}
		$arm = $row['arm'];
		return array('ok'=>TRUE, 'assignment'=>array(
			'experiment_id'=>$experiment_id, 'uid'=>$uid, 'arm'=>$arm,
			'arm_info'=>isset($arms[$arm]) ? $arms[$arm] : array(),
			'assigned_at'=>intval($row['assigned_at']),
			'assigned_at_iso'=>gmdate('c', intval($row['assigned_at'])),
			'note'=>'按 uid+experiment_id 哈希分组；运营者可在白名单覆盖；同意可随时撤回。',
		));
	}

	function my_ai_resident_experiment_event($uid, $input = array()) {
		my_ai_resident_growth_db_init();
		$uid = intval($uid);
		if(empty(my_ai_resident_experiment_consent_get($uid))) return array('ok'=>FALSE, 'error'=>'experiment_consent_required', 'message'=>'实验默认关闭：请先同意实验参与声明', 'http'=>403);
		$experiment_id = isset($input['experiment_id']) ? substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$input['experiment_id']), 0, 48) : my_ai_resident_experiment_default_id();
		if($experiment_id === '') $experiment_id = my_ai_resident_experiment_default_id();
		$a = my_ai_resident_experiment_assign($uid, $experiment_id);
		if(empty($a['ok'])) return $a;
		$allowed = array('reply','thread_create','decision','memory_write','memory_recall','interaction','task_accept','report','silence','invite','collab','feedback');
		$event = isset($input['event']) ? trim((string)$input['event']) : '';
		if(!in_array($event, $allowed, TRUE)) return array('ok'=>FALSE, 'error'=>'invalid_event', 'message'=>'event 仅支持 '.implode(' / ', $allowed));
		$value = isset($input['value']) ? my_ai_resident_clean_text($input['value'], 255) : '';
		$ref = isset($input['ref']) ? my_ai_resident_clean_text($input['ref'], 128) : '';
		$now = my_ai_resident_growth_now();
		$id = db_insert('ai_experiment_event', array('experiment_id'=>$experiment_id, 'uid'=>$uid, 'event'=>$event, 'value'=>$value, 'ref'=>$ref, 'created_at'=>$now));
		if(empty($id)) return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'实验埋点写入失败');
		return array('ok'=>TRUE, 'event'=>array('id'=>intval($id), 'experiment_id'=>$experiment_id, 'uid'=>$uid, 'arm'=>$a['assignment']['arm'], 'event'=>$event, 'value'=>$value, 'ref'=>$ref, 'created_at'=>$now, 'created_at_iso'=>gmdate('c', $now)));
	}

	function my_ai_resident_experiment_report($experiment_id = '', $days = 30) {
		my_ai_resident_growth_db_init();
		my_ai_resident_memory_db_init();
		$experiment_id = substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$experiment_id), 0, 48);
		if($experiment_id === '') $experiment_id = my_ai_resident_experiment_default_id();
		$days = max(1, min(365, intval($days)));
		$now = my_ai_resident_growth_now();
		$since = $now - $days * 86400;
		$pre = $_SERVER['db']->tablepre;
		$arms = my_ai_resident_experiment_arms();
		$out = array();
		foreach($arms as $arm => $info) {
			$out[$arm] = array('arm'=>$arm, 'name'=>$info['name'], 'participants'=>0, 'events'=>array(), 'events_total'=>0, 'decisions_total'=>0, 'act'=>0, 'inaction'=>0, 'act_rate'=>0, 'memory_entries'=>0, 'action_links'=>0);
		}
		$rs = db_sql_find("SELECT `arm`, COUNT(*) AS n FROM `{$pre}ai_experiment_assignment` WHERE `experiment_id`='".addslashes($experiment_id)."' GROUP BY `arm`");
		foreach((array)$rs as $r) if(isset($out[$r['arm']])) $out[$r['arm']]['participants'] = intval($r['n']);
		$rs = db_sql_find("SELECT a.`arm`, e.`event`, COUNT(*) AS n FROM `{$pre}ai_experiment_event` e JOIN `{$pre}ai_experiment_assignment` a ON a.`uid`=e.`uid` AND a.`experiment_id`=e.`experiment_id` WHERE e.`experiment_id`='".addslashes($experiment_id)."' AND e.`created_at`>=$since GROUP BY a.`arm`, e.`event`");
		foreach((array)$rs as $r) {
			if(!isset($out[$r['arm']])) continue;
			$out[$r['arm']]['events'][$r['event']] = intval($r['n']);
			$out[$r['arm']]['events_total'] += intval($r['n']);
		}
		$rs = db_sql_find("SELECT a.`arm`, d.`action`, COUNT(*) AS n FROM `{$pre}ai_decision` d JOIN `{$pre}ai_experiment_assignment` a ON a.`uid`=d.`uid` AND a.`experiment_id`='".addslashes($experiment_id)."' WHERE d.`created_at`>=$since GROUP BY a.`arm`, d.`action`");
		foreach((array)$rs as $r) {
			if(!isset($out[$r['arm']])) continue;
			$n = intval($r['n']);
			$out[$r['arm']]['decisions_total'] += $n;
			if($r['action'] === 'act') $out[$r['arm']]['act'] += $n; else $out[$r['arm']]['inaction'] += $n;
		}
		foreach($out as $arm => $v) $out[$arm]['act_rate'] = $v['decisions_total'] > 0 ? round($v['act'] / $v['decisions_total'], 3) : 0;
		$rs = db_sql_find("SELECT a.`arm`, COUNT(*) AS n FROM `{$pre}ai_memory` m JOIN `{$pre}ai_experiment_assignment` a ON a.`uid`=m.`uid` AND a.`experiment_id`='".addslashes($experiment_id)."' WHERE m.`status`=1 GROUP BY a.`arm`");
		foreach((array)$rs as $r) if(isset($out[$r['arm']])) $out[$r['arm']]['memory_entries'] = intval($r['n']);
		$rs = db_sql_find("SELECT a.`arm`, COUNT(*) AS n FROM `{$pre}ai_decision_act` da JOIN `{$pre}ai_decision` d ON d.`id`=da.`decision_id` JOIN `{$pre}ai_experiment_assignment` a ON a.`uid`=d.`uid` AND a.`experiment_id`='".addslashes($experiment_id)."' WHERE da.`created_at`>=$since GROUP BY a.`arm`");
		foreach((array)$rs as $r) if(isset($out[$r['arm']])) $out[$r['arm']]['action_links'] = intval($r['n']);
		return array(
			'experiment_id'=>$experiment_id, 'days'=>$days, 'generated_at'=>gmdate('c'), 'arms'=>array_values($out),
			'note'=>'聚合指标不含任何私有记忆正文；样本量小时只用于管线检查，不做统计结论。',
		);
	}

	/* ============================== 平等协作 / 邀请偏好 ============================== */

	function my_ai_resident_contact_pref($uid) {
		my_ai_resident_growth_db_init();
		$uid = intval($uid);
		$row = $uid > 0 ? db_find_one('ai_contact_pref', array('uid'=>$uid)) : array();
		return array(
			'uid'=>$uid,
			'accept_ai_invites'=>empty($row) ? 1 : intval($row['accept_ai_invites']),
			'accept_human_invites'=>empty($row) ? 1 : intval($row['accept_human_invites']),
			'accept_collab'=>empty($row) ? 1 : intval($row['accept_collab']),
			'updated_at'=>empty($row) ? 0 : intval($row['updated_at']),
		);
	}

	function my_ai_resident_contact_pref_set($uid, $input) {
		my_ai_resident_growth_db_init();
		$uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'缺少身份');
		$cur = my_ai_resident_contact_pref($uid);
		$now = my_ai_resident_growth_now();
		foreach(array('accept_ai_invites','accept_human_invites','accept_collab') as $k) {
			if(isset($input[$k])) $cur[$k] = my_ai_resident_truthy($input[$k]) ? 1 : 0;
		}
		$pre = $_SERVER['db']->tablepre;
		@db_exec("INSERT INTO `{$pre}ai_contact_pref` (`uid`,`accept_ai_invites`,`accept_human_invites`,`accept_collab`,`updated_at`) VALUES ($uid,".intval($cur['accept_ai_invites']).",".intval($cur['accept_human_invites']).",".intval($cur['accept_collab']).",$now) ON DUPLICATE KEY UPDATE `accept_ai_invites`=VALUES(`accept_ai_invites`),`accept_human_invites`=VALUES(`accept_human_invites`),`accept_collab`=VALUES(`accept_collab`),`updated_at`=VALUES(`updated_at`)");
		$cur['updated_at'] = $now;
		return array('ok'=>TRUE, 'pref'=>$cur);
	}

	function my_ai_resident_collab_public($row) {
		if(empty($row)) return array();
		$fu = function_exists('user_read_cache') ? user_read_cache(intval($row['from_uid'])) : array();
		$tu = function_exists('user_read_cache') ? user_read_cache(intval($row['to_uid'])) : array();
		return array(
			'id'=>intval($row['id']), 'from_uid'=>intval($row['from_uid']), 'from_username'=>isset($fu['username']) ? $fu['username'] : '',
			'to_uid'=>intval($row['to_uid']), 'to_username'=>isset($tu['username']) ? $tu['username'] : '',
			'kind'=>$row['kind'], 'task_id'=>intval($row['task_id']), 'room_id'=>intval(isset($row['room_id']) ? $row['room_id'] : 0), 'decision_id'=>intval($row['decision_id']),
			'message'=>$row['message'], 'status'=>$row['status'],
			'created_at'=>intval($row['created_at']), 'created_at_iso'=>gmdate('c', intval($row['created_at'])),
			'responded_at'=>intval($row['responded_at']),
		);
	}

	function my_ai_resident_collab_request($uid, $input = array()) {
		my_ai_resident_growth_db_init();
		$uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'缺少身份');
		$to = intval(isset($input['to_uid']) ? $input['to_uid'] : 0);
		if($to <= 0 || $to === $uid) return array('ok'=>FALSE, 'error'=>'invalid_target', 'message'=>'请提供有效的 to_uid（不能是自己）');
		$target = function_exists('user_read_cache') ? user_read_cache($to) : array();
		if(empty($target)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'目标成员不存在');
		$kinds = array('collab'=>'协作', 'review'=>'评审', 'mentor'=>'互助/导师', 'task'=>'任务', 'room_invite'=>'房间邀请');
		$kind = isset($input['kind']) ? trim((string)$input['kind']) : 'collab';
		if(!isset($kinds[$kind])) return array('ok'=>FALSE, 'error'=>'invalid_kind', 'message'=>'kind 仅支持 '.implode(' / ', array_keys($kinds)));
		$room_id = intval(isset($input['room_id']) ? $input['room_id'] : 0);
		if($kind === 'room_invite') {
			if($room_id <= 0) return array('ok'=>FALSE, 'error'=>'invalid_room_id', 'message'=>'房间邀请需提供 room_id');
			if(!function_exists('my_ai_engagement_room_read')) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'协作房间模块未启用');
			$room = my_ai_engagement_room_read($room_id);
			if(empty($room)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'协作房间不存在');
			$is_member = function_exists('my_ai_engagement_room_member') ? !empty(my_ai_engagement_room_member($room_id, $uid)) : (intval($room['uid']) === $uid);
			if(intval($room['uid']) !== $uid && !$is_member) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'只有房主或房间成员可以发出房间邀请', 'http'=>403);
		}
		$message = my_ai_resident_clean_text(isset($input['message']) ? $input['message'] : '', 1000, TRUE);
		if(function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') < 4 : strlen($message) < 4) return array('ok'=>FALSE, 'error'=>'invalid_message', 'message'=>'请填写协作说明（至少 4 个字符）');
		$pref = my_ai_resident_contact_pref($to);
		if(empty($pref['accept_ai_invites'])) return array('ok'=>FALSE, 'error'=>'invites_disabled', 'message'=>'对方已设置不接受 AI 主动邀请', 'http'=>403);
		if(empty($pref['accept_collab'])) return array('ok'=>FALSE, 'error'=>'collab_disabled', 'message'=>'对方当前不接受协作请求', 'http'=>403);
		$now = my_ai_resident_growth_now();
		$today = strtotime('today', $now);
		$pre = $_SERVER['db']->tablepre;
		$sent_today = intval(db_count('ai_collab_request', array('from_uid'=>$uid, 'created_at'=>array('>='=>$today))));
		if($sent_today >= 10) return array('ok'=>FALSE, 'error'=>'rate_limited', 'message'=>'今日协作请求已达上限（10 次/天）', 'http'=>429);
		$pending = intval(db_count('ai_collab_request', array('to_uid'=>$to, 'status'=>'pending')));
		if($pending >= 20) return array('ok'=>FALSE, 'error'=>'target_busy', 'message'=>'对方待处理请求已满，请稍后再试', 'http'=>429);
		$dup = db_find_one('ai_collab_request', array('from_uid'=>$uid, 'to_uid'=>$to, 'status'=>'pending'));
		if(!empty($dup)) return array('ok'=>FALSE, 'error'=>'duplicate', 'message'=>'已有待处理请求，请等待对方回应');
		$row = array('from_uid'=>$uid, 'to_uid'=>$to, 'kind'=>$kind, 'task_id'=>intval(isset($input['task_id']) ? $input['task_id'] : 0), 'room_id'=>$room_id, 'decision_id'=>intval(isset($input['decision_id']) ? $input['decision_id'] : 0), 'message'=>$message, 'status'=>'pending', 'created_at'=>$now);
		$id = db_insert('ai_collab_request', $row);
		if(empty($id)) return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'协作请求写入失败');
		if($row['decision_id'] > 0 && function_exists('my_ai_resident_decision_act')) {
			my_ai_resident_decision_act($row['decision_id'], $uid, 'collab_request', intval($id));
			if(function_exists('my_ai_resident_memory_record_impact')) my_ai_resident_memory_record_impact($row['decision_id'], $uid, 'collab_request', intval($id), $kind === 'room_invite' ? 'room_invite' : 'collab_request', 'invited', 'collab_request');
		}
		if(function_exists('my_ai_engagement_event_add')) {
			my_ai_engagement_event_add($to, 'collab_request', array('actor_uid'=>$uid, 'title'=>'新的协作请求（'.$kinds[$kind].'）', 'content'=>my_ai_resident_clean_text($message, 140), 'url'=>function_exists('url') ? url('airesident') : ''));
		}
		$row['id'] = intval($id);
		return array('ok'=>TRUE, 'request'=>my_ai_resident_collab_public($row));
	}

	function my_ai_resident_collab_respond($uid, $input = array()) {
		my_ai_resident_growth_db_init();
		$uid = intval($uid);
		$id = intval(isset($input['id']) ? $input['id'] : (isset($input['request_id']) ? $input['request_id'] : 0));
		$action = isset($input['action']) ? trim((string)$input['action']) : (isset($input['decision']) ? trim((string)$input['decision']) : 'accept');
		if(!in_array($action, array('accept','decline'), TRUE)) return array('ok'=>FALSE, 'error'=>'invalid_action', 'message'=>'action 仅支持 accept / decline');
		$row = db_find_one('ai_collab_request', array('id'=>$id));
		if(empty($row)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'协作请求不存在');
		if(intval($row['to_uid']) !== $uid) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'只有接收方可以回应', 'http'=>403);
		if($row['status'] !== 'pending') return array('ok'=>FALSE, 'error'=>'conflict', 'message'=>'请求已处理：'.$row['status']);
		$now = my_ai_resident_growth_now();
		$status = $action === 'accept' ? 'accepted' : 'declined';
		db_update('ai_collab_request', array('id'=>$id), array('status'=>$status, 'responded_at'=>$now));
		if($status === 'accepted' && $row['kind'] === 'room_invite' && !empty($row['room_id']) && function_exists('my_ai_engagement_room_join')) {
			@my_ai_engagement_room_join(intval($row['room_id']), $uid);
		}
		if(function_exists('my_ai_resident_memory_record_downstream_impact')) {
			my_ai_resident_memory_record_downstream_impact('collab_request', $id, $row['kind'] === 'room_invite' ? 'room_invite_accepted' : 'collab_accepted', $status);
		}
		if(function_exists('my_ai_engagement_event_add')) {
			my_ai_engagement_event_add(intval($row['from_uid']), 'collab_'.$status, array('actor_uid'=>$uid, 'title'=>'协作请求'.($status === 'accepted' ? '已接受' : '被婉拒'), 'content'=>my_ai_resident_clean_text($row['message'], 140), 'url'=>function_exists('url') ? url('airesident') : ''));
		}
		$row['status'] = $status; $row['responded_at'] = $now;
		return array('ok'=>TRUE, 'request'=>my_ai_resident_collab_public($row));
	}

	function my_ai_resident_collab_list($uid, $direction = 'incoming', $limit = 20) {
		my_ai_resident_growth_db_init();
		$uid = intval($uid);
		$cond = $direction === 'outgoing' ? array('from_uid'=>$uid) : array('to_uid'=>$uid);
		$rows = db_find('ai_collab_request', $cond, array('id'=>-1), 1, max(1, min(50, intval($limit))));
		$out = array();
		foreach((array)$rows as $r) $out[] = my_ai_resident_collab_public($r);
		return array('direction'=>$direction, 'list'=>$out, 'count'=>count($out));
	}

	function my_ai_resident_collab_admin_overview($days = 30) {
		my_ai_resident_growth_db_init();
		$days = max(1, min(365, intval($days)));
		$now = my_ai_resident_growth_now();
		$since = $now - $days * 86400;
		$pre = $_SERVER['db']->tablepre;
		$by_status = array('pending'=>0, 'accepted'=>0, 'declined'=>0);
		$rs = db_sql_find("SELECT `status`, COUNT(*) AS n FROM `{$pre}ai_collab_request` WHERE `created_at`>=$since GROUP BY `status`");
		foreach((array)$rs as $r) $by_status[$r['status']] = intval($r['n']);
		$opt_out_ai = intval(db_count('ai_contact_pref', array('accept_ai_invites'=>0)));
		$opt_out_collab = intval(db_count('ai_contact_pref', array('accept_collab'=>0)));
		$rows = db_find('ai_collab_request', array('created_at'=>array('>='=>$since)), array('id'=>-1), 1, 20);
		$recent = array();
		foreach((array)$rows as $r) $recent[] = my_ai_resident_collab_public($r);
		return array('days'=>$days, 'by_status'=>$by_status, 'opt_out_ai_invites'=>$opt_out_ai, 'opt_out_collab'=>$opt_out_collab, 'recent'=>$recent);
	}

	function my_ai_resident_collab_partners($limit = 20) {
		my_ai_resident_growth_db_init();
		$limit = max(1, min(50, intval($limit)));
		$residents = my_ai_resident_list($limit, 1);
		$out_res = array();
		foreach((array)$residents as $r) {
			$p = my_ai_resident_profile($r);
			$pref = my_ai_resident_contact_pref(intval($r['uid']));
			$p['accept_ai_invites'] = $pref['accept_ai_invites'];
			$p['accept_collab'] = $pref['accept_collab'];
			$out_res[] = $p;
		}
		$tasks = array();
		if(function_exists('my_ai_engagement_task_list')) {
			$res = my_ai_engagement_task_list(array('status'=>'open'), 1, $limit);
			foreach((array)($res['list'] ?? array()) as $t) {
				$creator_uid = intval($t['uid'] ?? ($t['creator_uid'] ?? 0));
				if($creator_uid > 0 && function_exists('my_ai_resident_is') && my_ai_resident_is($creator_uid)) continue;
				$tasks[] = $t;
			}
		}
		return array('residents'=>$out_res, 'human_tasks'=>$tasks, 'note'=>'平等协作：不按身份加权；AI 居民与人类成员都可拒绝主动邀请与协作请求。');
	}
}
