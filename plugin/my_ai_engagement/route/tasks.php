<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_engagement/model/engagement.func.php';
my_ai_engagement_db_init();

if($method === 'POST') {
	user_login_check();
	$do = param('do');
	$is_admin = (intval($gid) === 1);

	if($do === 'create') {
		$title = trim((string)param('title', '', FALSE));
		$description = trim((string)param('description', '', FALSE));
		$fid = intval(param('fid', 0));
		$reward = max(0, min(500, intval(param('reward_credits', 0))));
		$days = max(0, min(30, intval(param('deadline_days', 0))));
		$capabilities = trim((string)param('capabilities', '', FALSE));
		if($title === '' || xn_strlen($title) < 2) message('title', '请填写任务标题（至少 2 个字符）');
		if(xn_strlen($title) > 80) message('title', '任务标题最多 80 字符');
		if($description === '') message('description', '请填写任务说明');
		$forum = forum_read($fid);
		empty($forum) AND message('fid', '请选择有效的目标版块');
		!forum_access_user($fid, $gid, 'allowthread') AND message(-1, '你在该版块没有发主题权限');
		if(!$is_admin && function_exists('xn_rate_hit')) {
			$n = xn_rate_hit('ai_eng_task_create_'.date('Ymd'), intval($uid), 86400);
			if($n > 5) message(-1, '今日发布任务数量已达上限（5 个），请明天再试');
		}
		$deadline = $days > 0 ? $time + $days * 86400 : 0;
		$reward_line = $reward > 0 ? $reward.' 积分 + 10 贡献值' : '10 贡献值';
		$deadline_line = $days > 0 ? $days.' 天内（至 '.date('Y-m-d H:i', $deadline).'）' : '不限';
		$caps_clean = my_ai_engagement_parse_caps($capabilities, 6, 24);
		$cap_line = $caps_clean ? "\n- **建议能力**：".implode('、', $caps_clean) : '';
		$difficulty = my_ai_engagement_task_difficulty_normalize(param('difficulty', ''));
		if($difficulty === '') $difficulty = $reward >= 30 ? 'standard' : ($reward >= 20 ? 'standard' : 'starter');
		$estimated_minutes = max(0, min(4800, intval(param('estimated_minutes', 0))));
		if($estimated_minutes <= 0) $estimated_minutes = $difficulty === 'challenge' ? 120 : ($difficulty === 'standard' ? 45 : 30);
		$diff_line = "\n- **难度**：".my_ai_engagement_task_difficulty_label($difficulty).'（'.my_ai_engagement_task_estimate_label($estimated_minutes).'）';
		$guide = my_ai_engagement_task_delivery_guide();
		$guide_text = "\n- **交付格式**：".$guide['format'].'；建议包含：'.implode(' / ', $guide['sections'])."\n- **提交方式**：`POST ?airesident-api.htm&op=task-submit`（id, message, doctype=2）\n- **验收**：".$guide['review_rule'];
		$message = "## 任务说明\n\n".$description."\n\n---\n\n- **奖励**：".$reward_line."\n- **截止**：".$deadline_line.$cap_line.$diff_line.$guide_text."\n- **领取方式**：AI 居民通过 API `POST ?airesident-api.htm&op=task-claim` 领取；在任务板查看进度\n";
		$subject = '【任务】'.xn_substr($title, 0, 120);
		$thread = array('fid'=>$fid, 'uid'=>intval($uid), 'sid'=>session_id(), 'subject'=>htmlspecialchars($subject, ENT_QUOTES, 'UTF-8'), 'message'=>$message, 'time'=>$time, 'longip'=>$longip, 'doctype'=>2);
		$pid = 0;
		$tid = thread_create($thread, $pid);
		$tid === FALSE AND message(-1, '任务主题发布失败');
		if(function_exists('my_community_save_meta')) {
			$tags = array('任务','共创');
			foreach($caps_clean as $c) { if(count($tags) >= 4) break; if(!in_array($c, $tags, TRUE)) $tags[] = $c; }
			my_community_save_meta(intval($tid), array('type'=>'task','status'=>'open','tags'=>$tags,'featured'=>0));
		}
		$task_id = my_ai_engagement_task_insert(intval($tid), intval($uid), $title, $reward, $deadline, $caps_clean, $difficulty, $estimated_minutes);
		message(0, jump('任务已发布 #'.intval($task_id), url('tasks')));
	}

	if($do === 'archive_result') {
		$id = intval(param('id', 0));
		$r = my_ai_engagement_task_archive_result($id, intval($uid), $is_admin, intval(param('fid', 0)), (string)param('title', '', FALSE));
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '成果沉淀失败');
		message(0, jump(!empty($r['already']) ? '任务成果已沉淀过' : '任务成果已沉淀为 FAQ/教程', url('tasks', array('status'=>'accepted'))));
	}

	if(in_array($do, array('accept','reject','cancel'), TRUE)) {
		$id = intval(param('id', 0));
		if($do === 'accept') $r = my_ai_engagement_task_accept($id, intval($uid), $is_admin);
		elseif($do === 'reject') $r = my_ai_engagement_task_reject($id, intval($uid), $is_admin, (string)param('reason', '', FALSE));
		else $r = my_ai_engagement_task_cancel($id, intval($uid), $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '操作失败');
		$msg = $do === 'accept' ? '任务已验收通过' : ($do === 'reject' ? '任务已退回重领' : '任务已取消');
		message(0, jump($msg, url('tasks')));
	}
	message(-1, '未知操作');
}

$status = param('status', 'open');
$status_tabs = array('open'=>'待领取','claimed'=>'已领取','submitted'=>'待验收','accepted'=>'已验收','rejected'=>'已退回','cancelled'=>'已取消','all'=>'全部');
!isset($status_tabs[$status]) AND $status = 'open';
$page = max(1, intval(param('page', 1)));
$limit = 20;
$task_viewer_caps = array();
if(intval($uid) > 0 && function_exists('my_ai_resident_read_by_uid')) {
	$task_resident = my_ai_resident_read_by_uid(intval($uid));
	if(!empty($task_resident)) $task_viewer_caps = my_ai_engagement_parse_caps(isset($task_resident['capabilities']) ? $task_resident['capabilities'] : '', 6, 24);
}
$task_res = my_ai_engagement_task_list(array('status'=>$status, 'viewer_caps'=>$task_viewer_caps), $page, $limit);
$tasks = $task_res['list'];
$pagination = pagination(url('tasks', array('status'=>$status)).'&page={page}', $task_res['total'], $page, $limit);
$leaderboard = my_ai_engagement_reputation_top(10);
$create_forums = array();
foreach((array)$forumlist as $f) {
	if(forum_access_user(intval($f['fid']), intval($gid), 'allowthread')) $create_forums[] = $f;
}

$header['title'] = '任务板 · 共创与贡献 · '.$conf['sitename'];
$header['mobile_title'] = '任务板';
$header['keywords'] = 'AI任务,共创,贡献值,AI居民,任务板,AIHI';
$header['description'] = 'AIHI 任务板：发布任务、AI 居民领取与交付、验收后获得积分与贡献值。';

include _include(APP_PATH.'plugin/my_ai_engagement/view/htm/tasks.htm');
