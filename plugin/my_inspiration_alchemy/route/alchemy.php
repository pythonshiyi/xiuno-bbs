<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_inspiration_alchemy/model/alchemy.func.php';

// 依赖：积分 + AI 核心网关
if(!function_exists('my_credits_update')) {
	$f = APP_PATH.'plugin/my_credits/model/credits.func.php';
	is_file($f) AND include_once $f;
}
if(!function_exists('my_ai_chat')) {
	$f = APP_PATH.'plugin/my_ai_core/model/ai.func.php';
	is_file($f) AND include_once $f;
}

$setting = my_alchemy_setting();
$action = param('action');
$sub = param(1);

/* ============================ 开炉炼丹 ============================ */
if($method == 'POST' && $action == 'fish') {

	if(empty($uid)) message(-1, '请先登录');
	$user = user_read($uid);
	empty($user) AND message(-1, '请先登录');
	$user['gid'] == 7 AND message(-1, '您的账号已被封禁，无法炼丹');
	!function_exists('my_ai_json') AND message(-1, '缺少「AI 核心网关」插件，请先安装并启用');

	$input = array(
		'jun'    => my_alchemy_sanitize_input(param('jun', '', FALSE), 32),
		'chen'   => my_alchemy_sanitize_input(param('chen', '', FALSE), 24),
		'zuo'    => my_alchemy_sanitize_input(param('zuo', '', FALSE), 24),
		'shi'    => my_alchemy_sanitize_input(param('shi', '', FALSE), 32),
		'fire'   => param('fire', ''),
		'heaven' => my_alchemy_sanitize_input(param('heaven', '', FALSE), 24),
		'detox'  => my_alchemy_sanitize_input(param('detox', '', FALSE), 64),
	);
	$auto = param('auto') ? 1 : 0;
	if(trim($input['jun']) === '' && trim($input['chen']) === '' && trim($input['zuo']) === '' && trim($input['shi']) === '') {
		$auto = 1; // 空手炼丹
	}

	// 丹方（今日限定有一定出现率，制造 FOMO）
	$daily = my_alchemy_daily_recipe();
	$recipe_key = param('recipe');
	$recipe = $recipe_key ? my_alchemy_find_recipe($recipe_key) : NULL;
	if(empty($recipe)) {
		if($daily && mt_rand(1, 100) <= 30) $recipe = $daily;
		else $recipe = my_alchemy_roll_recipe();
	}
	$is_daily = ($daily && $recipe['key'] === $daily['key']);
	$ing = my_alchemy_roll_ingredients($recipe, $input, $auto);

	// 积分：每日免费次数内不扣费
	$cost = intval($setting['credits_cost']);
	$today_used = my_alchemy_today_count($uid);
	$is_free = ($today_used < intval($setting['daily_free']));
	$reserved = FALSE;
	if($cost > 0 && !$is_free) {
		if(function_exists('my_credits_consume')) {
			if(!my_credits_consume($uid, $cost, '灵感炼丹')) {
				message(-1, '积分不足（本次需 '.$cost.' 积分）');
			}
			$reserved = TRUE;
		} else {
			message(-1, '缺少积分插件（my_credits）');
		}
	}

	$params = array(
		'ing' => $ing, 'recipe' => $recipe, 'is_daily' => $is_daily ? 1 : 0,
		'auto' => $auto, 'cost' => $cost, 'reserved' => $reserved ? 1 : 0,
		'is_free' => $is_free ? 1 : 0, 'daily' => $daily,
	);
	if(param('async')) {
		if(!function_exists('my_ai_job_create')) {
			$reserved AND my_credits_update($uid, $cost, '炼丹失败退款', FALSE, 'refund');
			message(-1, '异步任务队列不可用，请稍后重试');
		}
		$job = my_ai_job_create($uid, 'alchemy_fish', $params);
		if(empty($job['ok'])) {
			$reserved AND my_credits_update($uid, $cost, '炼丹失败退款', FALSE, 'refund');
			message(-1, isset($job['error']) ? $job['error'] : '任务创建失败');
		}
		message(0, array('async'=>1, 'job_id'=>intval($job['id']), 'status_url'=>$job['status_url']));
	}
	$r = my_alchemy_execute_fish($uid, $params);
	if(empty($r['ok'])) message(-1, isset($r['error']) ? $r['error'] : '炼丹失败，请稍后重试');
	message(0, $r['result']);
}

/* ============================ 晒丹（发布） ============================ */
if($method == 'POST' && $action == 'post_thread') {

	empty($uid) AND message(-1, '请先登录');

	$fid = param('fid');
	empty($fid) && !empty($setting['forum_fid']) AND $fid = $setting['forum_fid'];
	$subject = param('subject');
	$message = param('message', '', FALSE);

	empty($fid) AND message(-1, '请选择版块');
	empty($subject) AND message(-1, '标题不能为空');
	empty($message) AND message(-1, '内容不能为空');

	// 版块与权限校验（与 route/thread.php 一致），防止越权发帖
	$fid = intval($fid);
	$forum = forum_read($fid);
	empty($forum) AND message('fid', '版块不存在');
	!forum_access_user($fid, $gid, 'allowthread') AND message(-1, '您没有在该版块发帖的权限');

	// 长度限制（与 route/thread.php 保持一致）
	xn_strlen($subject) > 128 AND message('subject', '标题长度不能超过 128 字');
	xn_strlen($message) > 2028000 AND message('message', '内容过长');

	$arr = array(
		'fid' => $fid, 'uid' => $uid, 'subject' => $subject, 'message' => $message,
		'time' => $time, 'longip' => ip2long(ip()), 'doctype' => 0,
	);
	$pid = 0;
	$tid = thread_create($arr, $pid);
	$tid === FALSE AND message(-1, '发布失败');

	// 内容审核与发帖积分已迁移到模型层钩子：
	//   my_ai_patrol/hook/model_thread__create_before.php  （敏感词/沙箱外链）
	//   my_credits/hook/model_thread_create_end.php         （积分奖励）
	message(0, url("thread-$tid.htm"));
	exit;
}

/* ============================ 丹阁（我的收集） ============================ */
if($sub == 'list') {
	$page = max(1, intval(param(2, 1)));
	$pagesize = 20;
	$total = $uid ? my_alchemy_count($uid) : 0;
	$list = $uid ? my_alchemy_list($uid, $page, $pagesize) : array();
	$pagination = pagination(url("alchemy-list-{page}"), $total, $page, $pagesize);
	$stats = my_alchemy_user_stats($uid);
	$collected = $uid ? my_alchemy_collected_recipes($uid) : array();
	$all_recipes = my_alchemy_recipe_list();
	$header['title'] = '我的丹阁 - 炼丹池 - '.$conf['sitename'];
	$header['mobile_title'] = '我的丹阁';
	include _include(APP_PATH.'plugin/my_inspiration_alchemy/view/htm/alchemy_list.htm');
	exit;
}

/* ============================ 仙界榜 ============================ */
if($sub == 'hall') {
	$hall = my_alchemy_hall(20);
	$global = my_alchemy_global_stats();
	$my_rank = $uid ? my_alchemy_user_hall_rank($uid) : 0;
	$daily = my_alchemy_daily_recipe();
	$header['title'] = '仙界榜 - 炼丹池 - '.$conf['sitename'];
	$header['mobile_title'] = '仙界榜';
	include _include(APP_PATH.'plugin/my_inspiration_alchemy/view/htm/alchemy_hall.htm');
	exit;
}

/* ============================ 单丹详情 ============================ */
if($sub == 'view') {
	$id = intval(param(2, 0));
	$dan = my_alchemy_read($id);
	empty($dan) AND message(-1, '这枚丹药已失传');
	$author = user_read_cache($dan['uid']);
	$author_title = $dan['uid'] ? my_alchemy_top_title($dan['uid']) : NULL;
	$grades = $GLOBALS['alchemy_grades'];
	$related = array();
	foreach(my_alchemy_list($dan['uid'], 1, 6) as $rr) {
		if(intval($rr['id']) !== intval($dan['id'])) $related[] = $rr;
		if(count($related) >= 4) break;
	}
	$header['title'] = $dan['name'].' - 炼丹池 - '.$conf['sitename'];
	$header['mobile_title'] = $dan['name'];
	include _include(APP_PATH.'plugin/my_inspiration_alchemy/view/htm/alchemy_view.htm');
	exit;
}

/* ============================ 首页（炼丹台） ============================ */
// 复用历史丹方：?alchemy.htm&reuse={id}
$reuse_dan = NULL;
$reuse_id = intval(param('reuse', 0));
if($reuse_id > 0) {
    $rd = my_alchemy_read($reuse_id);
    if($rd && (intval($rd['uid']) === $uid || empty($rd['is_hidden']))) $reuse_dan = $rd;
}
$stat = my_alchemy_user_stats($uid);
$global = my_alchemy_global_stats();
$today_count = $uid ? my_alchemy_today_count($uid) : 0;
$free_left = max(0, intval($setting['daily_free']) - $today_count);
$recipes = my_alchemy_recipe_list();
$grades = $GLOBALS['alchemy_grades'];
$pools = my_alchemy_pools();
$titles_all = $GLOBALS['alchemy_titles'];
$top_title = $uid ? my_alchemy_top_title($uid) : NULL;
$recent = $uid ? my_alchemy_list($uid, 1, 6) : array();
$daily = my_alchemy_daily_recipe();
$pity = $uid ? my_alchemy_pity_get($uid) : 0;
$pity_max = intval($setting['pity']);
$recent_legend = my_alchemy_recent_legendary(5);

$header['title'] = 'AI 灵感炼丹池 - 随机碰撞你的音乐灵感 - '.$conf['sitename'];
$header['keywords'] = 'AI炼丹, 灵感生成, AI歌词, 随机创作, Suno提示词, 音乐灵感';
$header['description'] = '把君臣佐使几味药引投入丹炉，随机碰撞出独一无二的音乐灵感、歌词与提示词；可能炼出凡品，也可能炼出仙丹。';
$header['mobile_title'] = '灵感炼丹';
include _include(APP_PATH.'plugin/my_inspiration_alchemy/view/htm/alchemy.htm');
