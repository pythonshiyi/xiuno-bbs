<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 热门聚合 —— 核心逻辑
 * 热度分 = 浏览×w_views + 回复×w_posts + (窗口内最新回复 ? w_lastpid : 0) + (窗口内新帖 ? w_newthread : 0)
 */

if(!function_exists('xn_hot_threads_defaults')) {

	function xn_hot_threads_defaults() {
		return array(
			'time_range'             => 7,
			'exclude_fids'           => array(),
			'weights'                => array('views' => 1, 'posts' => 20, 'lastpid' => 50, 'newthread' => 30),
			'frontend_filter_enable' => 0,
			'reply_window_hours'     => 24,   // 最新回复加分窗口（小时）
			'newthread_window_hours' => 48,   // 新帖加分窗口（小时）
			'candidate_limit'        => 200,  // 每维度候选池大小
			'cache_ttl'              => 600,  // 缓存秒数
		);
	}

	// 读取并规范化设置（补齐缺省字段、类型转换）
	function xn_hot_threads_setting_get() {
		$setting = kv_get('xn_hot_threads_setting');
		if(!is_array($setting)) $setting = array();
		$def = xn_hot_threads_defaults();
		$setting = array_merge($def, $setting);

		// 类型规范化
		$setting['time_range'] = intval($setting['time_range']);
		if(!in_array($setting['time_range'], array(0, 1, 3, 7, 30), TRUE)) $setting['time_range'] = 7;
		$setting['frontend_filter_enable'] = intval($setting['frontend_filter_enable']) ? 1 : 0;
		$setting['reply_window_hours'] = max(1, intval($setting['reply_window_hours']));
		$setting['newthread_window_hours'] = max(1, intval($setting['newthread_window_hours']));
		$setting['candidate_limit'] = max(50, min(1000, intval($setting['candidate_limit'])));
		$setting['cache_ttl'] = max(60, min(3600, intval($setting['cache_ttl'])));

		if(!is_array($setting['exclude_fids'])) $setting['exclude_fids'] = array();
		$setting['exclude_fids'] = array_values(array_filter(array_map('intval', $setting['exclude_fids'])));

		if(!is_array($setting['weights'])) $setting['weights'] = $def['weights'];
		foreach($def['weights'] as $k => $v) {
			$setting['weights'][$k] = isset($setting['weights'][$k]) ? max(0, intval($setting['weights'][$k])) : $v;
		}
		return $setting;
	}

	// 配置指纹：用于缓存 key（配置变更即失效，避免脏缓存）
	function xn_hot_threads_config_hash($setting) {
		$rel = array(
			'exclude_fids'    => $setting['exclude_fids'],
			'weights'         => $setting['weights'],
			'reply_window'    => intval($setting['reply_window_hours']),
			'newthread_window'=> intval($setting['newthread_window_hours']),
			'candidate_limit' => intval($setting['candidate_limit']),
		);
		ksort($rel);
		return substr(md5(json_encode($rel)), 0, 10);
	}

	// 清缓存：按配置哈希与时间范围清理（含分页）
	function xn_hot_threads_cache_delete($setting = NULL) {
		if($setting === NULL) $setting = xn_hot_threads_setting_get();
		$hash = xn_hot_threads_config_hash($setting);
		$ranges = array(0, 1, 3, 7, 30);
		foreach($ranges as $r) {
			for($i = 1; $i <= 10; $i++) {
				cache_delete("xn_hot_threads_list_{$hash}_{$r}_{$i}");
			}
			cache_delete("xn_hot_threads_count_{$hash}_{$r}");
		}
	}

	// 候选池：从多个维度各取一批并集（避免漏掉高浏览低回复的热帖）
	function xn_hot_threads_candidates($cond, $limit) {
		$orders = array(
			array('posts' => -1),       // 回复最多
			array('views' => -1),       // 浏览最多
			array('last_date' => -1),   // 最近活跃
		);
		$pool = array();
		foreach($orders as $ob) {
			$rows = thread__find($cond, $ob, 1, $limit);
			if(empty($rows)) continue;
			foreach($rows as $t) {
				$tid = intval($t['tid']);
				if(!isset($pool[$tid])) $pool[$tid] = $t;
			}
		}
		return array_values($pool);
	}

	// 计算热度分
	function xn_hot_threads_score(&$thread, $weights, $reply_window, $newthread_window) {
		$now = time();
		$score = intval($thread['views']) * intval($weights['views'])
			+ intval($thread['posts']) * intval($weights['posts']);
		if(($now - intval($thread['last_date'])) <= $reply_window) {
			$score += intval($weights['lastpid']);
		}
		if(($now - intval($thread['create_date'])) <= $newthread_window) {
			$score += intval($weights['newthread']);
		}
		return $score;
	}
}
