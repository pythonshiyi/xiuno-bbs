<?php
!defined('DEBUG') AND exit('Access Denied.');

$setting = xn_hot_threads_setting_get();

// 时间范围：仅当后台允许前台筛选时才采纳 URL 参数，否则强制使用默认值（防绕过）
if(!empty($setting['frontend_filter_enable'])) {
	$time_range = intval(param('time_range', $setting['time_range']));
	if(!in_array($time_range, array(0, 1, 3, 7, 30), TRUE)) $time_range = $setting['time_range'];
} else {
	$time_range = intval($setting['time_range']);
}

$page = max(1, intval(param(1, 1)));
$pagesize = intval($conf['pagesize']);
$active = 'hot';

$hash = xn_hot_threads_config_hash($setting);
$cache_key = "xn_hot_threads_list_{$hash}_{$time_range}_{$page}";
$count_key = "xn_hot_threads_count_{$hash}_{$time_range}";

$threadlist = cache_get($cache_key);
$threads = cache_get($count_key);

if($threadlist === NULL || $threads === NULL) {

	// 1. 查询条件：可见版块 - 排除版块；排除置顶
	$fids = arrlist_values($forumlist_show, 'fid');
	if(!empty($setting['exclude_fids'])) {
		$fids = array_diff($fids, $setting['exclude_fids']);
	}
	if(empty($fids)) $fids = array(0);

	$cond = array('fid' => $fids, 'top' => 0);
	if($time_range > 0) {
		$cond['create_date'] = array('>' => (time() - $time_range * 86400));
	}

	// 2. 总数（分页）
	$threads = thread_count($cond);

	// 3. 候选池（多维取并集）→ 计算分数 → 排序
	$candidates = xn_hot_threads_candidates($cond, intval($setting['candidate_limit']));
	$w = $setting['weights'];
	// 权重全 0 守卫：退化为按 last_date 排序
	$all_zero = (intval($w['views']) === 0 && intval($w['posts']) === 0 && intval($w['lastpid']) === 0 && intval($w['newthread']) === 0);

	$reply_window = intval($setting['reply_window_hours']) * 3600;
	$newthread_window = intval($setting['newthread_window_hours']) * 3600;

	foreach($candidates as &$t) {
		$t['hot_score'] = $all_zero ? intval($t['last_date']) : xn_hot_threads_score($t, $w, $reply_window, $newthread_window);
	}
	unset($t);

	if($candidates) {
		$scores = array_column($candidates, 'hot_score');
		array_multisort($scores, SORT_DESC, SORT_NUMERIC, $candidates);
	}

	// 4. 内存分页
	$start = ($page - 1) * $pagesize;
	$threadlist = array_slice($candidates, $start, $pagesize);

	// 5. 格式化 + 排名
	if($threadlist) {
		$rank = $start + 1;
		foreach($threadlist as &$thread) {
			thread_format($thread);
			$thread['hot_rank'] = $rank++;
		}
		unset($thread);
	}

	cache_set($count_key, $threads, intval($setting['cache_ttl']));
	cache_set($cache_key, $threadlist, intval($setting['cache_ttl']));
}

// 分页
$url_args = !empty($setting['frontend_filter_enable']) ? array('time_range' => $time_range) : array();
$pagination = pagination(url("hot-{page}", $url_args), $threads, $page, $pagesize);

// 榜单说明信息（供前台展示）
$hot_range_label = array(0 => '历史全部', 1 => '最近 1 天', 3 => '最近 3 天', 7 => '最近 7 天', 30 => '最近 30 天');
$hot_info = array(
	'range'  => isset($hot_range_label[$time_range]) ? $hot_range_label[$time_range] : '最近 '.$time_range.' 天',
	'w'      => $setting['weights'],
	'reply'  => intval($setting['reply_window_hours']),
	'newt'   => intval($setting['newthread_window_hours']),
);

// SEO
$header['title'] = '热门 - ' . $conf['sitename'];
$header['keywords'] = '热门帖子,热门讨论,' . $conf['sitename'];
$header['description'] = '本站热门讨论内容聚合，查看最新最热的社区话题 - ' . $conf['sitename'];

$_SESSION['fid'] = 0;

include _include(APP_PATH.'plugin/xn_hot_threads/view/htm/hot_index.htm');
?>
