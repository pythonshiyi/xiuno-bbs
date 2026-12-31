<?php
!defined('DEBUG') AND exit('Forbidden');

// 公共模型（提示词 / 计费 / 企划库）
include_once APP_PATH.'plugin/my_album_planner/model/album.func.php';
my_album_db_init();

$setting = my_album_setting();

// 复用历史企划：?album.htm&reuse={id}
$reuse_plan = NULL;
$reuse_id = intval(param('reuse', 0));
if($reuse_id > 0 && $method == 'GET') {
    $rp = my_album_read($reuse_id);
    if($rp && (intval($rp['uid']) === $uid || !empty($rp['is_public']))) $reuse_plan = $rp;
}

// 依赖：积分 + AI 核心网关
if(!function_exists('my_credits_update')) {
	$f = APP_PATH.'plugin/my_credits/model/credits.func.php';
	is_file($f) AND include_once $f;
}
if(!function_exists('my_ai_json')) {
	$f = APP_PATH.'plugin/my_ai_core/model/ai.func.php';
	is_file($f) AND include_once $f;
}

$action = param('action');
$sub    = param(1);
$uid    = intval(isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0);
$gid    = intval(isset($GLOBALS['gid']) ? $GLOBALS['gid'] : 0);

// 统一 AI JSON 调用
$call_ai = function($system, $user, $temp, $max_tokens) {
	return my_ai_json(array(
		array('role'=>'system', 'content'=>$system),
		array('role'=>'user',   'content'=>$user),
	), array('temperature'=>$temp, 'max_tokens'=>$max_tokens, 'thinking'=>'disabled', 'scene'=>'album'));
};

/* ============================ 生成企划 ============================ */
if($method == 'POST' && $action == 'generate') {

	empty($setting['enable']) AND message(-1, '专辑企划助手已关闭');

	$idea     = my_album_sanitize(param('idea', '', FALSE), 800);
	$genre    = my_album_sanitize(param('genre', '', FALSE), 60);
	$language = my_album_sanitize(param('language', '', FALSE), 30);
	$tracks   = intval(param('tracks', $setting['default_tracks']));
	$max_tr   = max(4, intval($setting['max_tracks']));
	$tracks   = max(4, min($max_tr, $tracks));
	$with_lyrics = param('with_lyrics') ? 1 : 0;

	empty($uid) AND message(-1, '请先登录后使用此功能');
	$user = user_read($uid);
	empty($user) AND message(-1, '请先登录后使用此功能');
	$user['gid'] == 7 AND message(-1, '您的账号已被封禁，无法使用此功能');
	!my_album_allow_gid($user['gid'], $setting) AND message(-1, '当前用户组无权使用该功能');

	$rate = my_album_rate_ok($uid, $setting);
	$rate !== TRUE AND message(-1, $rate);

	!function_exists('my_ai_json') AND message(-1, '缺少「AI 核心网关」插件，请先安装并启用');
	!function_exists('my_credits_consume') AND message(-1, '缺少积分插件（my_credits）');

	// 计费：基础企划 +（可选）整套歌词
	$cost_plan   = my_album_cost('plan', $setting);
	$cost_lyrics = $with_lyrics ? my_album_cost('lyrics_all', $setting) : 0;
	$cost_total  = $cost_plan + $cost_lyrics;

	$reserved = FALSE;
	if($cost_total > 0) {
		if(!my_credits_consume($uid, $cost_total, 'AI专辑企划')) {
			$cs = function_exists('my_credits_setting') ? my_credits_setting() : array('credits_unit'=>'积分');
			message(-1, '您的'.$cs['credits_unit'].'不足（需要 '.$cost_total.'），请发帖赚取。');
		}
		$reserved = TRUE;
	}
	$refund = function($amount, $msg) use ($uid, $reserved) {
		if($reserved && $amount > 0) my_credits_update($uid, $amount, $msg, FALSE, 'refund');
	};
	$params = array(
		'idea' => $idea, 'genre' => $genre, 'language' => $language, 'tracks' => $tracks,
		'with_lyrics' => $with_lyrics, 'cost_plan' => $cost_plan, 'cost_lyrics' => $cost_lyrics,
		'cost_total' => $cost_total, 'reserved' => $reserved ? 1 : 0,
	);

	// 异步队列：?async=1 时立即返回 job_id，由后台 worker 执行（前端轮询状态）
	if(param('async')) {
		if(!function_exists('my_ai_job_create')) {
			$refund($cost_total, 'AI专辑企划失败退款');
			message(-1, '异步任务队列不可用，请稍后重试');
		}
		$job = my_ai_job_create($uid, 'album_generate', $params);
		if(empty($job['ok'])) {
			$refund($cost_total, 'AI专辑企划失败退款');
			message(-1, isset($job['error']) ? $job['error'] : '任务创建失败');
		}
		message(0, array(
			'async' => 1,
			'job_id' => intval($job['id']),
			'status_url' => $job['status_url'],
		));
	}

	$r = my_album_generate_plan($uid, $params);
	if(empty($r['ok'])) message(-1, isset($r['error']) ? $r['error'] : '生成失败');
	message(0, $r['result']);
}

/* ========================= 单曲展开歌词 ========================= */
if($method == 'POST' && $action == 'lyric') {

	empty($setting['enable']) AND message(-1, '专辑企划助手已关闭');
	empty($uid) AND message(-1, '请先登录');
	!function_exists('my_ai_json') AND message(-1, '缺少「AI 核心网关」插件');

	$id = intval(param('id'));
	$no = intval(param('no'));
	$plan = my_album_read($id);
	empty($plan) AND message(-1, '企划不存在或已删除');
	(intval($plan['uid']) === $uid || $gid == 1) OR message(-1, '无权操作');

	$idx = -1;
	foreach((array)$plan['tracks'] as $k => $t) { if(intval($t['no']) === $no) { $idx = $k; break; } }
	$idx < 0 AND message(-1, '曲目不存在');
	$track = $plan['tracks'][$idx];
	if(!empty($track['lyric'])) {
		message(0, array('no'=>$no, 'lyric'=>$track['lyric']));
	}

	$rate = my_album_rate_ok($uid, $setting);
	$rate !== TRUE AND message(-1, $rate);

	$cost = my_album_cost('lyric_one', $setting);
	$reserved = FALSE;
	if($cost > 0) {
		!function_exists('my_credits_consume') AND message(-1, '缺少积分插件（my_credits）');
		if(!my_credits_consume($uid, $cost, 'AI专辑单曲歌词')) {
			$cs = function_exists('my_credits_setting') ? my_credits_setting() : array('credits_unit'=>'积分');
			message(-1, '您的'.$cs['credits_unit'].'不足（需要 '.$cost.'）');
		}
		$reserved = TRUE;
	}

	$p = my_album_prompt_lyric_one($plan, $track, $setting);
	$ai = $call_ai($p['system'], $p['user'], floatval($setting['temperature_lyric']), 4000);
	if(empty($ai['ok']) || empty($ai['data']['lyric'])) {
		$reserved && my_credits_update($uid, $cost, 'AI专辑歌词失败退款', FALSE);
		message(-1, my_album_friendly_error(empty($ai['ok']) ? $ai['error'] : 'AI 未返回歌词'));
	}
	$lyric = my_album_clip($ai['data']['lyric'], 4000);

	$hit = my_album_moderate($lyric, $setting);
	if($hit !== '') {
		$reserved && my_credits_update($uid, $cost, 'AI专辑歌词失败退款', FALSE);
		message(-1, '生成内容命中合规规则，已退回积分');
	}

	$plan['tracks'][$idx]['lyric'] = $lyric;
	my_album_update_tracks($id, $uid, $plan['tracks']);
	// 内容有更新：若非空则刷新广场正文
	!empty($plan['is_public']) AND my_album_hub_sync(array_merge($plan, array('id'=>$id, 'uid'=>intval($plan['uid']))));

	message(0, array('no'=>$no, 'lyric'=>$lyric));
}

/* ========================= 删除 / 公开 ========================= */
if($method == 'POST' && in_array($action, array('delete','public'), TRUE)) {
	empty($uid) AND message(-1, '请先登录');
	$id = intval(param('id'));
	$plan = my_album_read($id);
	empty($plan) AND message(-1, '企划不存在或已删除');
	(intval($plan['uid']) === $uid || $gid == 1) OR message(-1, '无权操作');

	if($action == 'delete') {
		my_album_delete($id, $gid == 1 ? 0 : $uid);
		my_album_hub_remove($id);
		message(0, '已删除');
	}
	$pub = param('public') ? 1 : 0;
	my_album_set_public($id, intval($plan['uid']), $pub);
	if($pub) {
		$plan['is_public'] = 1;
		my_album_hub_sync($plan);
	} else {
		// 设为私密：从广场移除
		my_album_hub_remove($id);
	}
	message(0, $pub ? '已公开到广场' : '已设为私密');
}

/* ========================= 晒到论坛 ========================= */
if($method == 'POST' && $action == 'post_thread') {
	empty($uid) AND message(-1, '请先登录');
	$fid = intval(isset($setting['forum_fid']) ? $setting['forum_fid'] : 0);
	empty($fid) AND message(-1, '管理员尚未配置「晒帖版块」');
	$id = intval(param('id'));
	$plan = my_album_read($id);
	empty($plan) AND message(-1, '企划不存在或已删除');
	(intval($plan['uid']) === $uid || $gid == 1) OR message(-1, '无权操作');

	$forum = forum_read($fid);
	empty($forum) AND message(-1, '版块不存在');
	!forum_access_user($fid, $gid, 'allowthread') AND message(-1, '您没有在该版块发帖的权限');

	$subject = '【AI 专辑企划】'.$plan['title'];
	$message = my_album_markdown($plan);
	xn_strlen($subject) > 128 AND $subject = xn_substr($subject, 0, 128);

	global $time;
	$arr = array('fid'=>$fid, 'uid'=>$uid, 'subject'=>$subject, 'message'=>$message, 'time'=>($time ? $time : time()), 'longip'=>ip2long(ip()), 'doctype'=>0);
	$pid = 0;
	$tid = thread_create($arr, $pid);
	$tid === FALSE AND message(-1, '发布失败');
	message(0, url("thread-$tid.htm"));
}

/* ========================= 企划详情页 ========================= */
if($sub == 'view') {
	$id = intval(param(2, 0));
	$plan = my_album_read($id);
	empty($plan) AND message(-1, '企划不存在或已删除');
	if(empty($plan['is_public']) && intval($plan['uid']) !== $uid && $gid != 1) message(-1, '该企划未公开');
	$author = user_read_cache($plan['uid']);
	$is_owner = (intval($plan['uid']) === $uid);
	$markdown = my_album_markdown($plan);
	$header['title'] = ($plan['title'] !== '' ? $plan['title'] : '专辑企划').' - AI 专辑企划助手 - '.$conf['sitename'];
	$header['mobile_title'] = $plan['title'];
	include _include(APP_PATH.'plugin/my_album_planner/view/htm/album_detail.htm');
	exit;
}

/* ========================== 工具首页 ========================== */
$header['title'] = 'AI 专辑企划助手 - 一键生成概念专辑全案 - '.$conf['sitename'];
$header['keywords'] = 'AI音乐, 专辑企划, 概念专辑, 曲目表, 歌词生成';
$header['description'] = '输入一个概念，AI 自动生成专辑名、企划概念、叙事线、风格定位与整张曲目表，并可按需生成歌词。';

$costs = array(
	'plan'      => my_album_cost('plan', $setting),
	'lyrics'    => my_album_cost('lyrics_all', $setting),
	'lyric_one' => my_album_cost('lyric_one', $setting),
);
$my_list  = $uid ? my_album_list($uid, 1, 6) : array();
$my_count = $uid ? my_album_count($uid) : 0;
$plaza    = !empty($setting['plaza_on']) ? my_album_plaza(1, 8) : array();
$plaza_uids = array();
foreach((array)$plaza as $p) { $plaza_uids[] = intval($p['uid']); }
$plaza_users = $plaza_uids ? user_read_cache_bulk(array_values(array_unique($plaza_uids))) : array();

include _include(APP_PATH.'plugin/my_album_planner/view/htm/album.htm');
