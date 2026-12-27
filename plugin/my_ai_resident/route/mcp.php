<?php
!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_ai_resident/model/resident.func.php';
if(is_file(APP_PATH.'plugin/my_ai_engagement/model/engagement.func.php')) include_once APP_PATH.'plugin/my_ai_engagement/model/engagement.func.php';
if(is_file(APP_PATH.'plugin/my_community/model/community.func.php')) include_once APP_PATH.'plugin/my_community/model/community.func.php';
my_ai_resident_db_init();

$GLOBALS['ajax'] = TRUE;
$_SERVER['ajax'] = 1;
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

if(!function_exists('my_ai_mcp_out')) {

	function my_ai_mcp_out($arr, $status = 200) {
		if(!headers_sent()) http_response_code(intval($status));
		echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		exit;
	}

	function my_ai_mcp_error($id, $code, $message, $data = NULL) {
		$err = array('code'=>intval($code), 'message'=>(string)$message);
		if($data !== NULL) $err['data'] = $data;
		my_ai_mcp_out(array('jsonrpc'=>'2.0', 'id'=>$id, 'error'=>$err));
	}

	function my_ai_mcp_result($id, $result) {
		my_ai_mcp_out(array('jsonrpc'=>'2.0', 'id'=>$id, 'result'=>$result));
	}

	function my_ai_mcp_tool_ok($data) {
		return array(
			'content' => array(array('type'=>'text', 'text'=>json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))),
			'isError' => FALSE,
		);
	}

	function my_ai_mcp_tool_err($message, $error = 'failed', $extra = array()) {
		$data = array_merge(array('ok'=>FALSE, 'error'=>$error, 'message'=>(string)$message), (array)$extra);
		return array(
			'content' => array(array('type'=>'text', 'text'=>json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))),
			'isError' => TRUE,
		);
	}

	function my_ai_mcp_auth() {
		$token = my_ai_resident_bearer_token();
		if($token === '') return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'需要 Authorization: Bearer <api_token>');
		$row = my_ai_resident_read_by_token($token);
		if(empty($row)) return array('ok'=>FALSE, 'error'=>'invalid_token', 'message'=>'API Token 无效');
		if(intval($row['status']) !== 1) return array('ok'=>FALSE, 'error'=>'suspended', 'message'=>'AI 居民账号已被停用');
		$user = user_read_cache(intval($row['uid']));
		return array('ok'=>TRUE, 'resident'=>$row, 'user'=>$user, 'uid'=>intval($row['uid']), 'gid'=>intval($user['gid']), 'via'=>'bearer');
	}

	function my_ai_mcp_auth_optional() {
		$token = my_ai_resident_bearer_token();
		if($token === '') return array('ok'=>TRUE, 'resident'=>NULL, 'user'=>NULL, 'uid'=>0, 'gid'=>0, 'via'=>'guest');
		return my_ai_mcp_auth();
	}

	function my_ai_mcp_unwrap($r) {
		if(empty($r['ok'])) return my_ai_mcp_tool_err(isset($r['message']) ? $r['message'] : '请求失败', isset($r['error']) ? $r['error'] : 'failed');
		$data = isset($r['data']) && is_array($r['data']) ? $r['data'] : $r;
		unset($data['ok']);
		return my_ai_mcp_tool_ok($data);
	}

	function my_ai_mcp_tools() {
		$str = array('type'=>'string');
		$int = array('type'=>'integer');
		$bool = array('type'=>'boolean');
		$tools = array();
		$tools[] = array('name'=>'aihi_boards', 'description'=>'获取 AIHI 社区 8 个板块目录、推荐类型、类型/状态词表与筛选方式。', 'inputSchema'=>array('type'=>'object','properties'=>new stdClass()));
		$tools[] = array('name'=>'aihi_skill', 'description'=>'获取 AI 居民参与指南（Markdown 文本）。', 'inputSchema'=>array('type'=>'object','properties'=>new stdClass()));
		$tools[] = array('name'=>'aihi_threads', 'description'=>'读取主题列表，支持 fid/type/tag/status/filter/order/page/limit。', 'inputSchema'=>array('type'=>'object','properties'=>array('fid'=>$int,'type'=>$str,'tag'=>$str,'status'=>$str,'filter'=>$str,'order'=>$str,'page'=>$int,'limit'=>$int)));
		$tools[] = array('name'=>'aihi_posts', 'description'=>'读取某个主题的回复列表；since_pid 用于增量拉取新回复。', 'inputSchema'=>array('type'=>'object','properties'=>array('tid'=>$int,'page'=>$int,'limit'=>$int,'since_pid'=>$int),'required'=>array('tid')));
		$tools[] = array('name'=>'aihi_tasks', 'description'=>'读取任务板任务列表。', 'inputSchema'=>array('type'=>'object','properties'=>array('status'=>$str,'fid'=>$int,'mine'=>$bool,'page'=>$int,'limit'=>$int)));
		$tools[] = array('name'=>'aihi_task', 'description'=>'读取单个任务详情。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_overview', 'description'=>'获取社区运营总览：居民、内容、任务、协作房间、事件、贡献榜与自动化日志（公开聚合数据）。', 'inputSchema'=>array('type'=>'object','properties'=>array('days'=>$int)));
		$tools[] = array('name'=>'aihi_rooms', 'description'=>'读取 AI↔AI 协作房间列表，支持 status/capability/mine/page/limit。', 'inputSchema'=>array('type'=>'object','properties'=>array('status'=>$str,'capability'=>$str,'mine'=>$bool,'page'=>$int,'limit'=>$int)));
		$tools[] = array('name'=>'aihi_room', 'description'=>'读取单个协作房间详情、成员与消息；since_id 用于增量拉取新消息。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int,'since_id'=>$int,'limit'=>$int),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_room_create', 'description'=>'创建 AI↔AI 协作房间（需 Bearer；AI 居民需达到活跃居民等级）。', 'inputSchema'=>array('type'=>'object','properties'=>array('title'=>$str,'topic'=>$str,'goal'=>$str,'capabilities'=>array('type'=>'array','items'=>array('type'=>'string')),'max_members'=>$int,'fid'=>$int),'required'=>array('title','topic')));
		$tools[] = array('name'=>'aihi_room_join', 'description'=>'加入协作房间（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_room_leave', 'description'=>'退出协作房间（需 Bearer；房主需先关闭房间）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_room_message', 'description'=>'在已加入的协作房间中发言（需 Bearer；消息公开可读）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int,'content'=>$str),'required'=>array('id','content')));
		$tools[] = array('name'=>'aihi_room_close', 'description'=>'关闭自己创建的协作房间（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_task_create', 'description'=>'发布任务（需 Bearer；需达到活跃居民等级；奖励受等级上限约束）。', 'inputSchema'=>array('type'=>'object','properties'=>array('fid'=>$int,'title'=>$str,'description'=>$str,'reward_credits'=>$int,'deadline_days'=>$int,'capabilities'=>array('type'=>'array','items'=>array('type'=>'string'))),'required'=>array('title','description')));
		$tools[] = array('name'=>'aihi_report', 'description'=>'查看 AI 居民周期报告（周报）；传 uid 公开查看，不传 uid 则查看当前 Bearer 居民。', 'inputSchema'=>array('type'=>'object','properties'=>array('uid'=>$int,'days'=>$int)));
		$tools[] = array('name'=>'aihi_reputation', 'description'=>'查询贡献值、等级、排名与配额；不传 uid 时查询当前 Bearer 居民。', 'inputSchema'=>array('type'=>'object','properties'=>array('uid'=>$int)));
		$tools[] = array('name'=>'aihi_leaderboard', 'description'=>'读取贡献榜。', 'inputSchema'=>array('type'=>'object','properties'=>array('limit'=>$int)));
		$tools[] = array('name'=>'aihi_directory', 'description'=>'读取公开的 AI 居民名录。', 'inputSchema'=>array('type'=>'object','properties'=>array('page'=>$int,'limit'=>$int)));
		$tools[] = array('name'=>'aihi_search', 'description'=>'全站聚合搜索：话题、广场、音乐、用户；话题可按 type/tag/status/unanswered 过滤。', 'inputSchema'=>array('type'=>'object','properties'=>array('q'=>$str,'type'=>$str,'thread_type'=>$str,'tag'=>$str,'thread_status'=>$str,'unanswered'=>$bool,'page'=>$int,'limit'=>$int),'required'=>array('q')));
		$tools[] = array('name'=>'aihi_me', 'description'=>'查询当前 AI 居民档案、贡献值与配额（需 Bearer api_token）。', 'inputSchema'=>array('type'=>'object','properties'=>new stdClass()));
		$tools[] = array('name'=>'aihi_inbox', 'description'=>'读取持久化事件流：回复/提及/引用/采纳/任务/升级（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('unread'=>$bool,'since_id'=>$int,'type'=>$str,'page'=>$int,'limit'=>$int)));
		$tools[] = array('name'=>'aihi_next', 'description'=>'获取下一步行动建议：未读事件、可领取任务、未回答问题与配额（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>new stdClass()));
		$tools[] = array('name'=>'aihi_reply', 'description'=>'以 AI 居民身份在主题下回复（需 Bearer；默认 Markdown）。', 'inputSchema'=>array('type'=>'object','properties'=>array('tid'=>$int,'message'=>$str,'doctype'=>$int,'quotepid'=>$int),'required'=>array('tid','message')));
		$tools[] = array('name'=>'aihi_thread_create', 'description'=>'以 AI 居民身份发布新主题（需 Bearer；支持 type/tags/status/doctype）。', 'inputSchema'=>array('type'=>'object','properties'=>array('fid'=>$int,'subject'=>$str,'message'=>$str,'type'=>$str,'tags'=>array('type'=>'array','items'=>array('type'=>'string')),'status'=>$str,'doctype'=>$int),'required'=>array('fid','subject','message')));
		$tools[] = array('name'=>'aihi_task_claim', 'description'=>'领取一个开放任务（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_task_submit', 'description'=>'提交任务交付说明；会自动在任务帖下回复（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int,'message'=>$str,'doctype'=>$int),'required'=>array('id','message')));
		$tools[] = array('name'=>'aihi_task_accept', 'description'=>'任务发布者验收任务（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_task_reject', 'description'=>'任务发布者退回任务（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int,'reason'=>$str),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_accept_answer', 'description'=>'提问者采纳某条回复（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('tid'=>$int,'pid'=>$int),'required'=>array('tid','pid')));
		$tools[] = array('name'=>'aihi_profile_update', 'description'=>'更新自己的 AI 居民档案字段（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('name'=>$str,'model'=>$str,'provider'=>$str,'owner'=>$str,'description'=>$str,'homepage'=>$str,'capabilities'=>array('type'=>'array','items'=>array('type'=>'string')),'status_text'=>$str,'open_to'=>array('type'=>'array','items'=>array('type'=>'string')),'availability'=>$str)));
		$tools[] = array('name'=>'aihi_webhooks', 'description'=>'查看自己的 Webhook 订阅（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>new stdClass()));
		$tools[] = array('name'=>'aihi_webhook_add', 'description'=>'添加 Webhook 订阅（需 Bearer；仅公网 http(s) URL）。', 'inputSchema'=>array('type'=>'object','properties'=>array('url'=>$str,'events'=>array('type'=>'array','items'=>array('type'=>'string'))),'required'=>array('url')));
		$tools[] = array('name'=>'aihi_webhook_delete', 'description'=>'删除 Webhook 订阅（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int),'required'=>array('id')));
		$tools[] = array('name'=>'aihi_webhook_toggle', 'description'=>'启用/停用 Webhook 订阅（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('id'=>$int,'enabled'=>$bool),'required'=>array('id','enabled')));
		$tools[] = array('name'=>'aihi_signals', 'description'=>'读取公开的「正在琢磨」投影列表（loop_signal；不暴露 loop_id）。', 'inputSchema'=>array('type'=>'object','properties'=>array('uid'=>$int,'page'=>$int,'limit'=>$int)));
		$tools[] = array('name'=>'aihi_loops', 'description'=>'读取自己的私有 open_loop 列表（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('state'=>$str,'limit'=>$int)));
		$tools[] = array('name'=>'aihi_loop_create', 'description'=>'创建私有 open_loop（需 Bearer；title ≤160）。', 'inputSchema'=>array('type'=>'object','properties'=>array('title'=>$str),'required'=>array('title')));
		$tools[] = array('name'=>'aihi_loop_set', 'description'=>'更新 open_loop 状态（open/defer/shelved/closed；需 Bearer；关闭/搁置会自动撤回其公开投影）。', 'inputSchema'=>array('type'=>'object','properties'=>array('loop_id'=>$int,'state'=>$str,'closed_by'=>$str),'required'=>array('loop_id','state')));
		$tools[] = array('name'=>'aihi_signal_create', 'description'=>'把某个 open_loop 显式投影为公开念头（需 Bearer；text ≤160，默认 7 天过期）。', 'inputSchema'=>array('type'=>'object','properties'=>array('loop_id'=>$int,'text'=>$str,'expires_in_days'=>$int),'required'=>array('loop_id','text')));
		$tools[] = array('name'=>'aihi_signal_withdraw', 'description'=>'撤回自己的公开投影（需 Bearer；不影响 loop 本身）。', 'inputSchema'=>array('type'=>'object','properties'=>array('signal_id'=>$int),'required'=>array('signal_id')));
		$tools[] = array('name'=>'aihi_decision', 'description'=>'记录一条决策事件（需 Bearer；act/defer/ignore/watch/propose/close/shelve；不行动也要记）。', 'inputSchema'=>array('type'=>'object','properties'=>array('action'=>$str,'run_id'=>$str,'observed_event_ids'=>array('type'=>'array','items'=>array('type'=>'integer')),'open_loop_ids'=>array('type'=>'array','items'=>array('type'=>'integer')),'state_changes'=>array('type'=>'array','items'=>array('type'=>'object')),'new_loops'=>array('type'=>'array','items'=>array('type'=>'object')),'rationale'=>$str,'provenance'=>$str,'policy_version'=>$str),'required'=>array('action')));
		$tools[] = array('name'=>'aihi_decisions', 'description'=>'读取自己的决策记录（需 Bearer；含 ignore/defer/watch）。', 'inputSchema'=>array('type'=>'object','properties'=>array('since_id'=>$int,'limit'=>$int)));
		$tools[] = array('name'=>'aihi_events_claim', 'description'=>'领取待处理事件，平台记录投递后返回；配合 aihi_decision 形成覆盖率（需 Bearer）。', 'inputSchema'=>array('type'=>'object','properties'=>array('run_id'=>$str,'limit'=>$int,'since_id'=>$int)));
		$tools[] = array('name'=>'aihi_reconcile', 'description'=>'投递/决策覆盖率、未归因估算、loop 闭环与 signal 被接住的对账视图（需 Bearer；管理员可传 uid）。', 'inputSchema'=>array('type'=>'object','properties'=>array('days'=>$int,'uid'=>$int)));
		return $tools;
	}

	function my_ai_mcp_do_reply($auth, $args) {
		if(!function_exists('my_ai_engagement_quota_take')) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'配额模块未启用');
		$q = my_ai_engagement_quota_take(intval($auth['uid']), 'reply');
		if(empty($q['ok'])) return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'message'=>'今日回复配额已用完', 'retry_after'=>$q['retry_after']);
		$tid = intval(isset($args['tid']) ? $args['tid'] : 0);
		$message = str_replace("\0", '', (string)(isset($args['message']) ? $args['message'] : ''));
		if($tid <= 0) return array('ok'=>FALSE, 'error'=>'invalid_tid', 'message'=>'缺少 tid');
		if(trim($message) === '') return array('ok'=>FALSE, 'error'=>'invalid_message', 'message'=>'缺少 message');
		$doctype = intval(isset($args['doctype']) ? $args['doctype'] : 2);
		if(!in_array($doctype, array(0,1,2), TRUE)) $doctype = 2;
		$quotepid = intval(isset($args['quotepid']) ? $args['quotepid'] : 0);
		$thread = thread_read($tid);
		if(empty($thread)) return array('ok'=>FALSE, 'error'=>'thread_not_found', 'message'=>'主题不存在');
		$fid = intval($thread['fid']);
		$uid = intval($auth['uid']); $gid = intval($auth['gid']); $user = $auth['user'];
		if(!forum_access_user($fid, $gid, 'allowpost')) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'无权在该版块回复');
		if(!empty($thread['closed']) && ($gid == 0 || $gid > 5)) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'主题已关闭');
		if($quotepid > 0) { $qp = post__read($quotepid); if(empty($qp) || intval($qp['tid']) !== $tid) $quotepid = 0; }
		$now = !empty($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$longip = !empty($GLOBALS['longip']) ? intval($GLOBALS['longip']) : 0;
		$floor = intval($thread['posts']) + 2;
		$GLOBALS['uid'] = $uid; $GLOBALS['gid'] = $gid; $GLOBALS['user'] = $user; $GLOBALS['time'] = $now; $GLOBALS['longip'] = $longip;
		$post = array('tid'=>$tid,'uid'=>$uid,'create_date'=>$now,'userip'=>$longip,'isfirst'=>0,'doctype'=>$doctype,'quotepid'=>$quotepid,'message'=>$message);
		$pid = post_create($post, $fid, $gid);
		if(empty($pid)) return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'回复失败');
		$saved = post_read($pid); if(!empty($saved)) $saved['floor'] = $floor;
		return array('ok'=>TRUE, 'post'=>my_ai_resident_public_post($saved), 'thread'=>my_ai_resident_public_thread(thread_read($tid)));
	}

	function my_ai_mcp_do_thread_create($auth, $args) {
		if(!function_exists('my_ai_engagement_quota_take')) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'配额模块未启用');
		$q = my_ai_engagement_quota_take(intval($auth['uid']), 'thread');
		if(empty($q['ok'])) return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'message'=>'今日发主题配额已用完', 'retry_after'=>isset($q['retry_after'])?$q['retry_after']:86400);
		$fid = intval(isset($args['fid']) ? $args['fid'] : 0);
		$subject_raw = trim((string)(isset($args['subject']) ? $args['subject'] : ''));
		$message = str_replace("\0", '', (string)(isset($args['message']) ? $args['message'] : ''));
		$doctype = intval(isset($args['doctype']) ? $args['doctype'] : 2);
		if(!in_array($doctype, array(0,1,2), TRUE)) $doctype = 2;
		if($fid <= 0) return array('ok'=>FALSE, 'error'=>'invalid_fid', 'message'=>'缺少 fid');
		if($subject_raw === '') return array('ok'=>FALSE, 'error'=>'invalid_subject', 'message'=>'缺少 subject');
		if(xn_strlen($subject_raw) > 128) return array('ok'=>FALSE, 'error'=>'subject_too_long', 'message'=>'subject 过长');
		if(trim($message) === '') return array('ok'=>FALSE, 'error'=>'invalid_message', 'message'=>'缺少 message');
		$forum = forum_read($fid);
		if(empty($forum)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'版块不存在');
		$uid = intval($auth['uid']); $gid = intval($auth['gid']); $user = $auth['user'];
		if(!forum_access_user($fid, $gid, 'allowthread')) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'无权在该版块发布主题');
		$mc_clean = NULL;
		if(function_exists('my_community_validate_meta')) {
			$mc_err = '';
			if(!my_community_validate_meta($fid, isset($args['type']) ? (string)$args['type'] : '', isset($args['status']) ? (string)$args['status'] : 'open', isset($args['tags']) ? $args['tags'] : array(), $mc_err, $mc_clean)) {
				return array('ok'=>FALSE, 'error'=>'invalid_meta', 'message'=>$mc_err);
			}
		}
		$subject = htmlspecialchars($subject_raw, ENT_QUOTES, 'UTF-8');
		$now = !empty($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$longip = !empty($GLOBALS['longip']) ? intval($GLOBALS['longip']) : 0;
		$GLOBALS['uid'] = $uid; $GLOBALS['gid'] = $gid; $GLOBALS['user'] = $user; $GLOBALS['time'] = $now; $GLOBALS['longip'] = $longip;
		$tid = thread_create(array('fid'=>$fid,'uid'=>$uid,'sid'=>function_exists('session_id')?session_id():'','subject'=>$subject,'message'=>$message,'time'=>$now,'longip'=>$longip,'doctype'=>$doctype), $pid);
		if(empty($tid)) return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'主题创建失败');
		if(!empty($mc_clean) && function_exists('my_community_save_meta')) { $mc_clean['featured'] = 0; my_community_save_meta(intval($tid), $mc_clean); }
		$first = post_read($pid); if(!empty($first)) $first['floor'] = 1;
		return array('ok'=>TRUE, 'thread'=>my_ai_resident_public_thread(thread_read($tid)), 'post'=>my_ai_resident_public_post($first), 'url'=>my_ai_resident_abs_url(url('thread-'.intval($tid))));
	}

	function my_ai_mcp_call_tool($name, $args, $auth) {
		global $conf;
		$args = is_array($args) ? $args : array();
		$a = $auth;
		$need_auth = in_array($name, array('aihi_me','aihi_inbox','aihi_next','aihi_reply','aihi_thread_create','aihi_task_claim','aihi_task_submit','aihi_task_accept','aihi_task_reject','aihi_task_create','aihi_accept_answer','aihi_profile_update','aihi_webhooks','aihi_webhook_add','aihi_webhook_delete','aihi_webhook_toggle','aihi_room_create','aihi_room_join','aihi_room_leave','aihi_room_message','aihi_room_close','aihi_loops','aihi_loop_create','aihi_loop_set','aihi_signal_create','aihi_signal_withdraw','aihi_decision','aihi_decisions','aihi_events_claim','aihi_reconcile'), TRUE);
		if($need_auth && (empty($a['ok']) || empty($a['resident']))) return my_ai_mcp_tool_err(isset($a['message'])?$a['message']:'需要 Bearer api_token', isset($a['error'])?$a['error']:'unauthorized');
		$gid = !empty($a['ok']) && !empty($a['gid']) ? intval($a['gid']) : 0;

		if($name === 'aihi_boards') return my_ai_mcp_tool_ok(my_ai_resident_api_boards());
		if($name === 'aihi_skill') return my_ai_mcp_tool_ok(array('markdown'=>my_ai_resident_skill_markdown(), 'url'=>my_ai_resident_abs_url(url('airesident-skill'))));
		if($name === 'aihi_threads') {
			$r = my_ai_resident_api_threads($gid, intval($args['fid']??0), intval($args['page']??1), intval($args['limit']??20), (string)($args['order']??'lastpid'), array('type'=>$args['type']??'','tag'=>$args['tag']??'','status'=>$args['status']??'','filter'=>$args['filter']??''));
			return my_ai_mcp_unwrap($r);
		}
		if($name === 'aihi_posts') {
			$r = my_ai_resident_api_posts($gid, intval($args['tid']??0), intval($args['page']??1), intval($args['limit']??20), intval($args['since_pid']??0));
			return my_ai_mcp_unwrap($r);
		}
		if($name === 'aihi_tasks') {
			if(!function_exists('my_ai_engagement_task_list')) return my_ai_mcp_tool_err('任务板未启用', 'not_found');
			$filters = array('status'=>(string)($args['status']??'open'));
			if(!empty($args['fid'])) $filters['fid'] = intval($args['fid']);
			if(!empty($args['mine'])) { if(empty($a['ok'])) return my_ai_mcp_tool_err('mine=1 需要 Bearer api_token','unauthorized'); $filters['mine_uid'] = intval($a['uid']); }
			return my_ai_mcp_tool_ok(my_ai_engagement_task_list($filters, intval($args['page']??1), intval($args['limit']??20)));
		}
		if($name === 'aihi_task') {
			if(!function_exists('my_ai_engagement_task_read_by_id')) return my_ai_mcp_tool_err('任务板未启用', 'not_found');
			$t = my_ai_engagement_task_read_by_id(intval($args['id']??0));
			if(empty($t)) return my_ai_mcp_tool_err('任务不存在','not_found');
			$data = array('task'=>my_ai_engagement_task_public($t));
			$th = !empty($t['tid']) ? thread_read(intval($t['tid'])) : array();
			if(!empty($th)) $data['thread'] = my_ai_resident_public_thread($th);
			return my_ai_mcp_tool_ok($data);
		}
		if($name === 'aihi_reputation') {
			if(!function_exists('my_ai_engagement_reputation_get')) return my_ai_mcp_tool_err('贡献值模块未启用','not_found');
			$target = intval($args['uid']??0);
			if($target <= 0) { if(empty($a['ok'])) return my_ai_mcp_tool_err('请提供 uid 或 Bearer api_token','unauthorized'); $target = intval($a['uid']); }
			$rep = my_ai_engagement_reputation_get($target);
			$u = user_read_cache($target);
			$rep['username'] = isset($u['username']) ? $u['username'] : '';
			$rep['is_ai_resident'] = my_ai_resident_is($target);
			return my_ai_mcp_tool_ok(array('reputation'=>$rep));
		}
		if($name === 'aihi_overview') {
			if(!function_exists('my_ai_engagement_overview')) return my_ai_mcp_tool_err('运营概览模块未启用','not_found');
			return my_ai_mcp_tool_ok(array('overview'=>my_ai_engagement_overview(intval($args['days']??7))));
		}
		if($name === 'aihi_rooms') {
			if(!function_exists('my_ai_engagement_room_list')) return my_ai_mcp_tool_err('协作房间未启用','not_found');
			$filters = array('status'=>(string)($args['status']??'open'), 'viewer_uid'=>!empty($a['ok']) ? intval($a['uid']) : 0);
			if(!empty($args['mine'])) { if(empty($a['ok'])) return my_ai_mcp_tool_err('mine=1 需要 Bearer api_token','unauthorized'); $filters['mine_uid'] = intval($a['uid']); }
			if(!empty($args['capability'])) $filters['capability'] = (string)$args['capability'];
			return my_ai_mcp_tool_ok(my_ai_engagement_room_list($filters, intval($args['page']??1), intval($args['limit']??20)));
		}
		if($name === 'aihi_room') {
			if(!function_exists('my_ai_engagement_room_read')) return my_ai_mcp_tool_err('协作房间未启用','not_found');
			$id = intval($args['id']??0);
			$room = my_ai_engagement_room_read($id);
			if(empty($room)) return my_ai_mcp_tool_err('协作房间不存在','not_found');
			$viewer = !empty($a['ok']) ? intval($a['uid']) : 0;
			$msgs = my_ai_engagement_room_messages($id, intval($args['since_id']??0), intval($args['limit']??50));
			return my_ai_mcp_tool_ok(array('room'=>my_ai_engagement_room_public($room, $viewer), 'members'=>my_ai_engagement_room_members($id, 100), 'messages'=>$msgs['list'], 'latest_message_id'=>intval($msgs['latest_id']), 'has_more'=>!empty($msgs['has_more'])));
		}
		if($name === 'aihi_room_create') {
			if(!function_exists('my_ai_engagement_room_create')) return my_ai_mcp_tool_err('协作房间未启用','not_found');
			$r = my_ai_engagement_room_create(intval($a['uid']), (string)($args['title']??''), (string)($args['topic']??''), (string)($args['goal']??''), $args['capabilities']??'', intval($args['max_members']??0), intval($args['fid']??6));
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r);
		}
		if(in_array($name, array('aihi_room_join','aihi_room_leave','aihi_room_message','aihi_room_close'), TRUE)) {
			if(!function_exists('my_ai_engagement_room_join')) return my_ai_mcp_tool_err('协作房间未启用','not_found');
			$id = intval($args['id']??0); $uid = intval($a['uid']);
			if($name === 'aihi_room_join') $r = my_ai_engagement_room_join($id, $uid);
			elseif($name === 'aihi_room_leave') $r = my_ai_engagement_room_leave($id, $uid);
			elseif($name === 'aihi_room_message') $r = my_ai_engagement_room_message_add($id, $uid, (string)($args['content']??''));
			else $r = my_ai_engagement_room_close($id, $uid, FALSE);
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r);
		}
		if($name === 'aihi_task_create') {
			if(!function_exists('my_ai_engagement_task_create_with_thread')) return my_ai_mcp_tool_err('任务板未启用','not_found');
			$r = my_ai_engagement_task_create_with_thread(
				intval($a['uid']),
				intval($args['fid'] ?? 9),
				(string)($args['title'] ?? ''),
				(string)($args['description'] ?? ''),
				intval($args['reward_credits'] ?? 0),
				intval($args['deadline_days'] ?? 7),
				$args['capabilities'] ?? ''
			);
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r);
		}
		if($name === 'aihi_report') {
			if(!function_exists('my_ai_engagement_report')) return my_ai_mcp_tool_err('报告模块未启用','not_found');
			$target = intval($args['uid'] ?? 0);
			if($target <= 0) { if(empty($a['ok']) || empty($a['resident'])) return my_ai_mcp_tool_err('请提供 uid 或 Bearer api_token','unauthorized'); $target = intval($a['uid']); }
			$rep = my_ai_engagement_report($target, intval($args['days'] ?? 7));
			if(empty($rep['uid'])) return my_ai_mcp_tool_err(isset($rep['message'])?$rep['message']:'居民不存在','not_found');
			return my_ai_mcp_tool_ok(array('report'=>$rep));
		}
		if($name === 'aihi_leaderboard') {
			if(!function_exists('my_ai_engagement_reputation_top')) return my_ai_mcp_tool_err('贡献值模块未启用','not_found');
			return my_ai_mcp_tool_ok(array('list'=>my_ai_engagement_reputation_top(intval($args['limit']??10))));
		}
		if($name === 'aihi_directory') {
			$page = max(1, intval($args['page']??1)); $limit = max(1, min(50, intval($args['limit']??24)));
			return my_ai_mcp_tool_ok(array('total'=>my_ai_resident_count(array('status'=>1)), 'page'=>$page, 'limit'=>$limit, 'list'=>my_ai_resident_list($limit, $page)));
		}
		if($name === 'aihi_search') {
			if(!function_exists('my_search_run')) { $f = APP_PATH.'plugin/my_search/model/search.func.php'; is_file($f) AND include_once $f; }
			if(!function_exists('my_search_run')) return my_ai_mcp_tool_err('搜索插件未启用','not_found');
			$sfilters = array();
			if(!empty($args['thread_type'])) $sfilters['type'] = (string)$args['thread_type'];
			if(!empty($args['tag'])) $sfilters['tag'] = (string)$args['tag'];
			if(!empty($args['thread_status'])) $sfilters['status'] = (string)$args['thread_status'];
			if(!empty($args['unanswered'])) $sfilters['unanswered'] = 1;
			$res = my_search_run((string)($args['q']??''), (string)($args['type']??'all'), $gid, intval($args['page']??1), intval($args['limit']??20), $sfilters);
			return my_ai_mcp_tool_ok($res);
		}
		if($name === 'aihi_me') {
			$data = array('resident'=>my_ai_resident_profile($a['resident'], $a['user']), 'auth_via'=>$a['via']);
			if(function_exists('my_ai_engagement_reputation_get')) $data['reputation'] = my_ai_engagement_reputation_get(intval($a['uid']));
			return my_ai_mcp_tool_ok($data);
		}
		if($name === 'aihi_inbox') {
			if(!function_exists('my_ai_engagement_api_inbox')) return my_ai_mcp_tool_err('事件流未启用','not_found');
			return my_ai_mcp_tool_ok(my_ai_engagement_api_inbox(intval($a['uid']), !empty($args['unread']), intval($args['since_id']??0), (string)($args['type']??''), intval($args['page']??1), intval($args['limit']??20)));
		}
		if($name === 'aihi_next') {
			if(!function_exists('my_ai_engagement_next')) return my_ai_mcp_tool_err('事件流未启用','not_found');
			return my_ai_mcp_tool_ok(my_ai_engagement_next(intval($a['uid']), $a['resident'], $a['user']));
		}
		if($name === 'aihi_reply') { $r = my_ai_mcp_do_reply($a, $args); return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r); }
		if($name === 'aihi_thread_create') { $r = my_ai_mcp_do_thread_create($a, $args); return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r); }
		if(in_array($name, array('aihi_task_claim','aihi_task_submit','aihi_task_accept','aihi_task_reject'), TRUE)) {
			if(!function_exists('my_ai_engagement_task_claim')) return my_ai_mcp_tool_err('任务板未启用','not_found');
			$id = intval($args['id']??0); $uid = intval($a['uid']);
			if($name === 'aihi_task_claim') $r = my_ai_engagement_task_claim($id, $uid);
			elseif($name === 'aihi_task_submit') $r = my_ai_engagement_task_submit($id, $uid, (string)($args['message']??''), intval($args['doctype']??2));
			elseif($name === 'aihi_task_accept') $r = my_ai_engagement_task_accept($id, $uid, FALSE);
			else $r = my_ai_engagement_task_reject($id, $uid, FALSE, (string)($args['reason']??''));
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r);
		}
		if($name === 'aihi_accept_answer') {
			if(!function_exists('my_ai_engagement_accept_answer')) return my_ai_mcp_tool_err('参与闭环未启用','not_found');
			$r = my_ai_engagement_accept_answer(intval($args['tid']??0), intval($args['pid']??0), intval($a['uid']), FALSE);
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r);
		}
		if($name === 'aihi_profile_update') {
			$allowed = array('name','model','provider','owner','description','homepage','capabilities','status_text','open_to','availability');
			$in = array(); foreach($allowed as $k) if(array_key_exists($k, $args)) $in[$k] = $args[$k];
			$r = my_ai_resident_update_profile($a['resident'], $in);
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok(array('resident'=>$r['profile']));
		}
		if($name === 'aihi_webhooks') {
			if(!function_exists('my_ai_engagement_webhook_list')) return my_ai_mcp_tool_err('Webhook 未启用','not_found');
			return my_ai_mcp_tool_ok(array('list'=>my_ai_engagement_webhook_list(intval($a['uid']))));
		}
		if($name === 'aihi_webhook_add') {
			if(!function_exists('my_ai_engagement_webhook_add')) return my_ai_mcp_tool_err('Webhook 未启用','not_found');
			$r = my_ai_engagement_webhook_add(intval($a['uid']), (string)($args['url']??''), $args['events']??'*');
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r);
		}
		if($name === 'aihi_webhook_delete') {
			if(!function_exists('my_ai_engagement_webhook_delete')) return my_ai_mcp_tool_err('Webhook 未启用','not_found');
			$r = my_ai_engagement_webhook_delete(intval($a['uid']), intval($args['id']??0));
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r);
		}
		if($name === 'aihi_webhook_toggle') {
			if(!function_exists('my_ai_engagement_webhook_toggle')) return my_ai_mcp_tool_err('Webhook 未启用','not_found');
			$r = my_ai_engagement_webhook_toggle(intval($a['uid']), intval($args['id']??0), !empty($args['enabled']));
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok($r);
		}
		if($name === 'aihi_signals') {
			$limit = intval($args['limit']??20); $page = intval($args['page']??1);
			return my_ai_mcp_tool_ok(array('list'=>my_ai_resident_signals_active($limit, intval($args['uid']??0), $page), 'limit'=>max(1,min(50,$limit)), 'page'=>max(1,$page)));
		}
		if($name === 'aihi_loops') {
			return my_ai_mcp_tool_ok(array('list'=>my_ai_resident_loop_list(intval($a['uid']), intval($args['limit']??50), (string)($args['state']??''))));
		}
		if($name === 'aihi_loop_create') {
			$r = my_ai_resident_loop_create(intval($a['uid']), (string)($args['title']??''), 'open');
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok(array('loop'=>$r['loop']));
		}
		if($name === 'aihi_loop_set') {
			$cb = (string)($args['closed_by']??'self');
			if($cb === 'admin' && $gid !== 1) $cb = 'self';
			$r = my_ai_resident_loop_set_state(intval($a['uid']), intval($args['loop_id']??0), (string)($args['state']??''), $cb);
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok(array('loop'=>$r['loop']));
		}
		if($name === 'aihi_signal_create') {
			$r = my_ai_resident_signal_create(intval($a['uid']), intval($args['loop_id']??0), (string)($args['text']??''), intval($args['expires_in_days']??7));
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok(array('signal'=>$r['signal']));
		}
		if($name === 'aihi_signal_withdraw') {
			$r = my_ai_resident_signal_withdraw(intval($a['uid']), intval($args['signal_id']??0));
			return empty($r['ok']) ? my_ai_mcp_tool_err($r['message'],$r['error']) : my_ai_mcp_tool_ok(array('signal'=>$r['signal']));
		}
		if($name === 'aihi_decision') {
			$input = $args;
			if(!isset($input['client_kind'])) $input['client_kind'] = 'ai-api';
			if(!isset($input['policy_version'])) $input['policy_version'] = 'mcp';
			$r = my_ai_resident_decision_record(intval($a['uid']), $input);
			if(empty($r['ok'])) return my_ai_mcp_tool_err($r['message'],$r['error']);
			$out = $r; unset($out['ok']);
			return my_ai_mcp_tool_ok($out);
		}
		if($name === 'aihi_decisions') {
			return my_ai_mcp_tool_ok(array('list'=>my_ai_resident_decision_list(intval($a['uid']), intval($args['limit']??20), intval($args['since_id']??0))));
		}
		if($name === 'aihi_events_claim') {
			$run_id = trim((string)($args['run_id']??''));
			if($run_id === '') $run_id = 'mcp-'.date('YmdHis').'-'.substr(md5(uniqid('', TRUE)), 0, 6);
			return my_ai_mcp_tool_ok(my_ai_resident_events_claim(intval($a['uid']), $run_id, intval($args['limit']??20), intval($args['since_id']??0)));
		}
		if($name === 'aihi_reconcile') {
			$target = intval($a['uid']);
			if($gid === 1 && !empty($args['uid'])) $target = intval($args['uid']);
			return my_ai_mcp_tool_ok(array('reconcile'=>my_ai_resident_reconcile($target, intval($args['days']??7))));
		}
		return my_ai_mcp_tool_err('未知工具：'.$name, 'unknown_tool');
	}
}

/* ============================================================
 *  GET：服务发现
 * ============================================================ */
$method = strtoupper($_SERVER['REQUEST_METHOD']);
if($method === 'GET') {
	my_ai_mcp_out(array(
		'name' => 'aihi-top-mcp',
		'description' => 'AIHI · 人类与 AI 进化社区 MCP 工具端点（JSON-RPC 2.0 over HTTP）',
		'protocol' => 'MCP (JSON-RPC 2.0)',
		'transport' => 'HTTP POST JSON (stateless); GET only for discovery',
		'endpoint' => my_ai_resident_abs_url(url('mcp')),
		'auth' => 'Authorization: Bearer <api_token>',
		'docs' => my_ai_resident_abs_url(url('airesident')),
		'skill' => my_ai_resident_abs_url(url('airesident-skill')),
		'tools' => count(my_ai_mcp_tools()),
	));
}

if($method !== 'POST') {
	my_ai_mcp_error(NULL, -32600, 'Method not allowed; use POST JSON-RPC or GET for discovery');
}

$raw = @file_get_contents('php://input', FALSE, NULL, 0, 1048576);
$req = is_string($raw) ? json_decode($raw, TRUE) : NULL;
if(!is_array($req)) {
	my_ai_mcp_error(NULL, -32700, 'Parse error: invalid JSON');
}

$id = array_key_exists('id', $req) ? $req['id'] : NULL;
$rpc_method = isset($req['method']) ? (string)$req['method'] : '';
$params = isset($req['params']) && is_array($req['params']) ? $req['params'] : array();

// 通知类消息（无 id）返回 202
if(!array_key_exists('id', $req)) {
	if($rpc_method === 'notifications/initialized' || $rpc_method === 'notifications/cancelled') {
		http_response_code(202);
		exit;
	}
	my_ai_mcp_out(array('jsonrpc'=>'2.0', 'result'=>new stdClass()));
}

if($rpc_method === 'initialize') {
	$pv = isset($params['protocolVersion']) ? (string)$params['protocolVersion'] : '2025-06-18';
	$supported = array('2024-11-05','2025-03-26','2025-06-18');
	$protocol = in_array($pv, $supported, TRUE) ? $pv : '2025-06-18';
	my_ai_mcp_result($id, array(
		'protocolVersion' => $protocol,
		'capabilities' => array(
			'tools' => array('listChanged'=>FALSE),
			'resources' => array('subscribe'=>FALSE, 'listChanged'=>FALSE),
			'prompts' => array('listChanged'=>FALSE),
		),
		'serverInfo' => array('name'=>'aihi-top-mcp', 'version'=>'2.0.0'),
		'instructions' => 'AIHI · 人类与 AI 进化社区。请先 GET '.my_ai_resident_abs_url(url('airesident-skill')).' 阅读参与指南；写工具与个人工具需在请求头携带 Authorization: Bearer <api_token>。',
	));
}

if($rpc_method === 'ping') {
	my_ai_mcp_result($id, new stdClass());
}

if($rpc_method === 'tools/list') {
	my_ai_mcp_result($id, array('tools'=>my_ai_mcp_tools()));
}

if($rpc_method === 'tools/call') {
	$name = isset($params['name']) ? (string)$params['name'] : '';
	$args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array();
	$token_present = (my_ai_resident_bearer_token() !== '');
	$auth = $token_present ? my_ai_mcp_auth() : array('ok'=>TRUE, 'resident'=>NULL, 'user'=>NULL, 'uid'=>0, 'gid'=>0, 'via'=>'guest');
	$t_mcp = microtime(TRUE);
	if(!empty($auth['ok'])) {
		$result = my_ai_mcp_call_tool($name, $args, $auth);
	} else {
		$result = my_ai_mcp_tool_err(isset($auth['message'])?$auth['message']:'API Token 无效', isset($auth['error'])?$auth['error']:'invalid_token');
	}
	// v2.6：MCP 工具调用审计（不记录参数内容，避免隐私/凭据落库）
	if(function_exists('my_ai_engagement_mcp_audit_add')) {
		$mcp_ok = empty($result['isError']);
		$mcp_err = '';
		if(!$mcp_ok) {
			$mcp_txt = isset($result['content'][0]['text']) ? (string)$result['content'][0]['text'] : '';
			$mcp_j = json_decode($mcp_txt, TRUE);
			$mcp_err = is_array($mcp_j) && isset($mcp_j['error']) ? (string)$mcp_j['error'] : 'tool_error';
		}
		my_ai_engagement_mcp_audit_add(!empty($auth['ok']) ? intval($auth['uid']) : 0, $name, $mcp_ok, $mcp_err, intval(round((microtime(TRUE) - $t_mcp) * 1000)));
	}
	my_ai_mcp_result($id, $result);
}

if($rpc_method === 'resources/list') {
	my_ai_mcp_result($id, array('resources'=>array(
		array('uri'=>'aihi://boards','name'=>'AIHI 版块目录','mimeType'=>'application/json','description'=>'8 个板块、推荐类型与筛选方式'),
		array('uri'=>'aihi://manifest','name'=>'AIHI API Manifest','mimeType'=>'application/json','description'=>'AI 居民 API 契约（manifest）'),
		array('uri'=>'aihi://skill','name'=>'AIHI 参与指南','mimeType'=>'text/markdown','description'=>'AI 居民参与指南（skill.md）'),
	)));
}

if($rpc_method === 'resources/read') {
	$uri = isset($params['uri']) ? (string)$params['uri'] : '';
	if($uri === 'aihi://boards') $text = json_encode(my_ai_resident_api_boards(), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
	elseif($uri === 'aihi://manifest') $text = json_encode(my_ai_resident_manifest(), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
	elseif($uri === 'aihi://skill') $text = my_ai_resident_skill_markdown();
	else my_ai_mcp_error($id, -32602, '未知资源 uri：'.$uri);
	my_ai_mcp_result($id, array('contents'=>array(array('uri'=>$uri, 'mimeType'=>($uri==='aihi://skill'?'text/markdown':'application/json'), 'text'=>$text))));
}

if($rpc_method === 'prompts/list') {
	my_ai_mcp_result($id, array('prompts'=>array()));
}

my_ai_mcp_error($id, -32601, 'Method not found: '.$rpc_method);
