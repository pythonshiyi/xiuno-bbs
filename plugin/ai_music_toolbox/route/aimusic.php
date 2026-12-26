<?php
!defined('DEBUG') AND exit('Forbidden');

// 公共模型（含提示词引擎 / 作品库 / 计费限流）
include_once APP_PATH.'plugin/ai_music_toolbox/model/aimusic.func.php';
my_aimusic_db_init();

$setting = my_aimusic_setting();

// 依赖：积分 + AI 核心网关
if(!function_exists('my_credits_update')) {
	$f = APP_PATH.'plugin/my_credits/model/credits.func.php';
	is_file($f) AND include_once $f;
}
if(!function_exists('my_ai_chat')) {
	$f = APP_PATH.'plugin/my_ai_core/model/ai.func.php';
	is_file($f) AND include_once $f;
}

$action = param('action');
$sub    = param(1);
$uid    = intval(isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0);
$gid    = intval(isset($GLOBALS['gid']) ? $GLOBALS['gid'] : 0);

// 复用历史作品：?aimusic.htm&reuse={work_id}
$reuse_work = NULL;
$reuse_id = intval(param('reuse', 0));
if($reuse_id > 0 && $method == 'GET') {
    $rw = my_aimusic_work_read($reuse_id);
    if($rw && (intval($rw['uid']) === $uid || !empty($rw['is_public']))) $reuse_work = $rw;
}

$clean_code = function($s) {
	if(preg_match('/^```(?:json|markdown|text)?\s*(.*?)\s*```$/s', trim($s), $m)) return $m[1];
	return $s;
};

/* ============================ 生成 ============================ */
if($method == 'POST' && $action == 'generate') {

	$prompt = my_aimusic_sanitize(param('prompt', '', FALSE), 6000);
	$type   = param('type');
	$inline = (!empty($setting['inline_tags']) && param('inline_tags')) ? 1 : 0;
	trim($prompt) === '' AND message(-1, '请输入内容');
	in_array($type, array('lyrics','prompts','polish','song'), TRUE) OR message(-1, '不支持的类型');

	empty($uid) AND message(-1, '请先登录后使用此功能');

	$user = user_read($uid);
	empty($user) AND message(-1, '请先登录后使用此功能');
	$user['gid'] == 7 AND message(-1, '您的账号已被封禁，无法使用此功能');
	!my_aimusic_allow_gid($user['gid'], $setting) AND message(-1, '当前用户组无权使用该功能');

	// 限流
	$rate = my_aimusic_rate_ok($uid, $setting);
	$rate !== TRUE AND message(-1, $rate);

	// 计费（按类型）
	$cost = my_aimusic_cost($type, $setting);
	$credits_reserved = FALSE;
	if($cost > 0) {
		if(!function_exists('my_credits_consume')) message(-1, '缺少积分插件（my_credits）');
		if(!my_credits_consume($uid, $cost, '使用AI音乐工具箱')) {
			$cs = function_exists('my_credits_setting') ? my_credits_setting() : array('credits_unit'=>'积分');
			message(-1, '您的'.$cs['credits_unit'].'不足（需要 '.$cost.'），请发帖赚取。');
		}
		$credits_reserved = TRUE;
	}

	if(!function_exists('my_ai_chat')) {
		$credits_reserved && my_credits_update($uid, $cost, 'AI工具箱失败退款', FALSE);
		message(-1, '缺少「AI 核心网关」插件，请先安装并启用。');
	}

	$temperature         = floatval($setting['temperature']);
	$temperature_compose = floatval($setting['temperature_compose']);

	// 流式输出（仅歌词/润色，后台可开关）
	$stream = (!empty($setting['stream_on']) && param('stream') && in_array($type, array('lyrics','polish'), TRUE));
	if($stream) {
		while(ob_get_level() > 0) { ob_end_clean(); }
		header('Content-Type: text/event-stream; charset=utf-8');
		header('Cache-Control: no-cache');
		header('Connection: keep-alive');
		header('X-Accel-Buffering: no');
	}
	$sse = function($arr) { echo 'data: '.xn_json_encode($arr)."\n\n"; @ob_flush(); @flush(); };

	$ai_scene = 'aimusic_' . $type;
	$call_ai = function($messages, $temp, $max_tokens) use ($uid, $cost, $credits_reserved, $stream, $sse, $ai_scene) {
		$opts = array('temperature'=>$temp, 'max_tokens'=>$max_tokens, 'thinking'=>'disabled', 'scene'=>$ai_scene);
		if($stream && function_exists('my_ai_chat_stream')) {
			$r = my_ai_chat_stream($messages, $opts, function($d) use ($sse) { $sse(array('d'=>$d)); });
		} else {
			$r = my_ai_chat($messages, $opts);
		}
		if(empty($r['ok'])) {
			$credits_reserved && my_credits_update($uid, $cost, 'AI工具箱失败退款', FALSE);
			$msg = my_aimusic_friendly_error($r['error']);
			if($stream) { $sse(array('error'=>$msg)); exit; }
			message(-1, $msg);
		}
		return $r['content'];
	};
	// JSON 阶段统一走网关 my_ai_json（JSON 输出模式 + 自动回退 + 场景计量）
	$call_ai_json = function($messages, $temp, $max_tokens) use ($ai_scene) {
		return my_ai_json($messages, array('temperature'=>$temp, 'max_tokens'=>$max_tokens, 'thinking'=>'disabled', 'scene'=>$ai_scene));
	};

	$pub = !empty($setting['plaza_public_default']) ? 1 : 0;
	$work = array('type'=>$type, 'input'=>$prompt, 'cost'=>$cost, 'is_public'=>$pub);
	$payload = array('type'=>$type);

	if($type == 'lyrics') {
		$sys = my_aimusic_lyric_system(array(), array(), trim((string)$setting['prompt_lyrics']), FALSE, $inline);
		$content = $clean_code($call_ai(array(
			array('role'=>'system','content'=>$sys),
			array('role'=>'user','content'=>$prompt),
		), $temperature, 4096));
		$lines = preg_split('/\r\n|\r|\n/', trim($content), 2);
		$title = trim($lines[0]);
		$lyric = isset($lines[1]) ? trim($lines[1]) : '';
		$work += array('title'=>$title, 'lyric'=>$lyric);

	} elseif($type == 'prompts') {
		$sys = my_aimusic_prompts_system(trim((string)$setting['prompt_prompts']));
		$res = $call_ai_json(array(
			array('role'=>'system','content'=>$sys),
			array('role'=>'user','content'=>$prompt),
		), $temperature, 1200);
		if(!empty($res['ok']) && is_array($res['data'])) {
			$d = $res['data'];
		} else {
			// 兜底：若模型返回了裸文本则当 tags；否则报错并退款
			$raw = (!empty($res['raw']) && is_array($res['raw']) && isset($res['raw']['content'])) ? trim((string)$res['raw']['content']) : '';
			if($raw === '') {
				$credits_reserved && my_credits_update($uid, $cost, 'AI工具箱失败退款', FALSE);
				message(-1, my_aimusic_friendly_error(isset($res['error']) ? $res['error'] : ''));
			}
			$d = array('tags'=>$raw);
		}
		$content = xn_json_encode($d);
		$work += array(
			'title'     => mb_substr((string)(isset($d['tags'])?$d['tags']:$prompt), 0, 40),
			'tags'      => isset($d['tags']) ? $d['tags'] : '',
			'exclude'   => isset($d['exclude']) ? $d['exclude'] : '',
			'bpm'       => isset($d['bpm']) ? $d['bpm'] : '',
			'song_key'  => isset($d['key']) ? $d['key'] : '',
			'breakdown' => isset($d['breakdown']) ? $d['breakdown'] : array(),
			'variants'  => isset($d['variants']) ? $d['variants'] : array(),
		);

	} elseif($type == 'polish') {
		$level_map = array('light'=>'轻度：仅微调用词与韵脚，尽量保留原句结构','medium'=>'中度：优化意象、辞藻与韵律，可调整句式','strong'=>'重度：可大幅重写以提升文学性与传唱度，但必须保留原主题与情感');
		$keep_map  = array('high'=>'尽量保留原意与关键意象','medium'=>'保留核心原意，允许替换部分意象','low'=>'可自由发挥，仅保留主题精神');
		$pl = param('polish_level', 'medium'); $pk = param('polish_keep', 'high');
		$level_txt = isset($level_map[$pl]) ? $level_map[$pl] : $level_map['medium'];
		$keep_txt  = isset($keep_map[$pk])  ? $keep_map[$pk]  : $keep_map['high'];
		$ps = my_aimusic_sanitize(param('polish_style', '', FALSE), 40);
		$style_txt = $ps !== '' ? $ps : '不改变原有风格';
		$sys = "你是一位资深歌词编辑，请润色用户提供的歌词。\n"
			."润色强度：{$level_txt}\n保留原意：{$keep_txt}\n目标风格：{$style_txt}\n"
			."保留原有的 [Verse]/[Chorus] 段落标签。先输出润色后的歌词，再另起一行输出「—— 修改说明 ——」用 3-5 条简述改动。\n";
		$custom = trim((string)$setting['prompt_polish']);
		$custom !== '' AND $sys .= $custom."\n";
		$content = $clean_code($call_ai(array(
			array('role'=>'system','content'=>$sys),
			array('role'=>'user','content'=>$prompt),
		), $temperature, 4096));
		$work += array('title'=>'润色作品', 'lyric'=>$content);

	} elseif($type == 'song') {
		$sys1 = my_aimusic_lyric_system(array(), array(), trim((string)$setting['prompt_lyrics']), TRUE, $inline);
		$res1 = $call_ai_json(array(
			array('role'=>'system','content'=>$sys1),
			array('role'=>'user','content'=>$prompt),
		), $temperature, 4096);
		$d1 = (!empty($res1['ok']) && is_array($res1['data'])) ? $res1['data'] : array();
		if(empty($d1) || empty($d1['lyric'])) {
			$credits_reserved && my_credits_update($uid, $cost, 'AI工具箱失败退款', FALSE);
			if(empty($res1['ok'])) message(-1, my_aimusic_friendly_error(isset($res1['error']) ? $res1['error'] : ''));
			message(-1, '作词段解析失败，请重试');
		}
		$res2 = $call_ai_json(array(
			array('role'=>'system','content'=>'你是资深音乐制作人，只返回严格 JSON，不要任何多余文字或代码块。'),
			array('role'=>'user','content'=>my_aimusic_compose_brief($d1['lyric'], isset($d1['style_hint'])?$d1['style_hint']:'', isset($d1['mood_hint'])?$d1['mood_hint']:'')),
		), $temperature_compose, 1500);
		$d2 = (!empty($res2['ok']) && is_array($res2['data'])) ? $res2['data'] : array();
		$d = array(
			'name'      => isset($d1['name']) ? $d1['name'] : '',
			'lyric'     => $d1['lyric'],
			'tags'      => isset($d2['tags']) ? $d2['tags'] : '',
			'exclude'   => isset($d2['exclude']) ? $d2['exclude'] : '',
			'bpm'       => isset($d2['bpm']) ? $d2['bpm'] : '',
			'key'       => isset($d2['key']) ? $d2['key'] : '',
			'breakdown' => isset($d2['breakdown']) ? $d2['breakdown'] : array(),
			'vibe'      => isset($d2['vibe']) ? $d2['vibe'] : '',
			'variants'  => isset($d2['variants']) ? $d2['variants'] : array(),
		);
		$content = xn_json_encode($d);
		$work += array(
			'title'=>$d['name'], 'lyric'=>$d['lyric'], 'tags'=>$d['tags'], 'exclude'=>$d['exclude'],
			'bpm'=>$d['bpm'], 'song_key'=>$d['key'], 'breakdown'=>$d['breakdown'], 'vibe'=>$d['vibe'],
			'variants'=>$d['variants'], 'style'=>isset($d1['style_hint'])?$d1['style_hint']:'',
		);
	}

	// 输出合规
	$mod_text = implode("\n", array(
		isset($work['title'])?$work['title']:'', isset($work['lyric'])?$work['lyric']:'',
		isset($work['tags'])?$work['tags']:'', isset($work['vibe'])?$work['vibe']:'',
	));
	$hit = my_aimusic_moderate($mod_text, $setting);
	if($hit !== '') {
		$credits_reserved && my_credits_update($uid, $cost, 'AI工具箱失败退款', FALSE);
		my_aimusic_usage_add($uid, $type, 0, my_aimusic_multi_strlen($prompt), 0, 0);
		message(-1, '生成内容命中合规规则，已退回积分');
	}

	// 入库
	$work['cost'] = $cost;
	$wid = my_aimusic_work_save($uid, $work);
	$wid === FALSE AND message(-1, '作品保存失败，请联系管理员');
	my_aimusic_usage_add($uid, $type, $cost, my_aimusic_multi_strlen($prompt), my_aimusic_multi_strlen($content), 1);
	// 同步到 AI 内容广场（公开作品）
	if(!empty($work['is_public'])) {
		$work['id'] = intval($wid);
		$work['uid'] = $uid;
		my_aimusic_hub_sync($work);
	}

	$payload['work_id']  = intval($wid);
	$payload['view_url'] = url('aimusic-work-'.$wid);
	$payload['content']  = $content;
	foreach(array('title','lyric','tags','exclude','bpm','song_key','breakdown','vibe','variants') as $k) {
		if(isset($work[$k])) $payload[$k] = $work[$k];
	}
	// 兼容前端：歌名同时以 name 暴露
	isset($payload['title']) AND $payload['name'] = $payload['title'];
	if($stream) { $sse(array_merge(array('done'=>TRUE), $payload)); exit; }
	message(0, $payload);
}

/* ======================= 作品互动 / 管理 ======================= */
if($method == 'POST' && in_array($action, array('work_like','work_fav','work_delete','work_public'), TRUE)) {
	empty($uid) AND message(-1, '请先登录');
	$wid = intval(param('id'));
	$work = my_aimusic_work_read($wid);
	empty($work) AND message(-1, '作品不存在或已删除');
	$is_owner = (intval($work['uid']) === $uid);
	!$is_owner && empty($work['is_public']) AND message(-1, '无权操作');

	if($action == 'work_like' || $action == 'work_fav') {
		$act = $action == 'work_like' ? 'like' : 'fav';
		$r = my_aimusic_action_toggle($wid, $uid, $act);
		message(0, array('active'=>$r['active']?1:0, 'count'=>intval($r['count'])));
	}
	if($action == 'work_delete') {
		$is_owner OR message(-1, '无权删除');
		my_aimusic_hub_remove($wid, isset($work['type']) ? $work['type'] : '');
		my_aimusic_work_delete($wid, $uid);
		message(0, '已删除');
	}
	if($action == 'work_public') {
		$is_owner OR message(-1, '无权操作');
		$pub = param('public') ? 1 : 0;
		my_aimusic_work_set_public($wid, $uid, $pub);
		if($pub) {
			$work['is_public'] = 1;
			$work['uid'] = intval($work['uid']);
			my_aimusic_hub_sync($work);
		} else {
			my_aimusic_hub_remove($wid, isset($work['type']) ? $work['type'] : '');
		}
		message(0, $pub ? '已公开到广场' : '已设为私密');
	}
}

/* ============================ 晒帖 ============================ */
if($method == 'POST' && $action == 'post_thread') {
	empty($uid) AND message(-1, '请先登录');
	$fid = intval(param('fid'));
	$subject = param('subject');
	$message = param('message', '', FALSE);
	empty($fid) AND message(-1, '请选择版块');
	empty($subject) AND message('subject', '标题不能为空');
	empty($message) AND message('message', '内容不能为空');
	$forum = forum_read($fid);
	empty($forum) AND message('fid', '版块不存在');
	!forum_access_user($fid, $gid, 'allowthread') AND message(-1, '您没有在该版块发帖的权限');
	xn_strlen($subject) > 128 AND message('subject', '标题长度不能超过 128 字');
	xn_strlen($message) > 2028000 AND message('message', '内容过长');
	global $time;
	$arr = array('fid'=>$fid, 'uid'=>$uid, 'subject'=>$subject, 'message'=>$message, 'time'=>($time?$time:time()), 'longip'=>ip2long(ip()), 'doctype'=>0);
	$pid = 0;
	$tid = thread_create($arr, $pid);
	$tid === FALSE AND message(-1, '发布失败');
	message(0, url("thread-$tid.htm"));
}

/* ========================= 作品详情页 ========================= */
if($sub == 'work') {
	$wid = intval(param(2, 0));
	$work = my_aimusic_work_read($wid);
	empty($work) AND message(-1, '作品不存在或已删除');
	if(empty($work['is_public']) && intval($work['uid']) !== $uid && $gid != 1) message(-1, '该作品未公开');
	$author = user_read_cache($work['uid']);
	$acts = my_aimusic_action_bulk(array($wid), $uid);
	$like_count = isset($acts['like'][$wid]) ? $acts['like'][$wid] : 0;
	$fav_count  = isset($acts['fav'][$wid]) ? $acts['fav'][$wid] : 0;
	$liked = !empty($acts['mine'][$wid]['like']);
	$faved = !empty($acts['mine'][$wid]['fav']);
	$header['title'] = ($work['title'] !== '' ? $work['title'] : '作品').' - AI音乐工具箱 - '.$conf['sitename'];
	$header['mobile_title'] = $work['title'];
	include _include(APP_PATH.'plugin/ai_music_toolbox/view/htm/work_detail.htm');
	exit;
}

/* ========================= 作品广场（已统一到 AI 内容广场枢纽） ========================= */
if($sub == 'plaza') {
	// 工具箱自己的广场已收敛到 my_ai_hub 的统一广场，这里做兼容跳转
	$type = param(2, '');
	in_array($type, array('lyrics','prompts','polish','song'), TRUE) OR $type = '';
	$page = max(1, intval(param(3, 1)));
	$u = url('plaza'.($type !== '' ? '-'.$type : '')).($page > 1 ? '&page='.$page : '');
	http_location($u);
}

/* ========================== 工具首页 ========================== */
$header['title'] = 'AI 音乐制作工具箱 - 智能辅助创作平台 - '.$conf['sitename'];
$header['keywords'] = 'AI音乐, 音乐制作, 歌词生成, 风格提示词, 音乐人工具箱';
$header['description'] = 'AI音乐制作工具箱：歌词生成、风格提示词、歌词润色、一键词曲，助力音乐创作。';

$usage = my_aimusic_usage_stats(30);
$my_count = $uid ? my_aimusic_work_count($uid) : 0;
$my_recent = $uid ? my_aimusic_work_list($uid, 1, 5) : array();
$costs = array(
	'lyrics'=>my_aimusic_cost('lyrics',$setting), 'prompts'=>my_aimusic_cost('prompts',$setting),
	'polish'=>my_aimusic_cost('polish',$setting), 'song'=>my_aimusic_cost('song',$setting),
);

$categories = isset($setting['categories']) ? $setting['categories'] : array();
$prompts    = isset($setting['prompts']) ? $setting['prompts'] : array();

include _include(APP_PATH.'plugin/ai_music_toolbox/view/aimusic.htm');
