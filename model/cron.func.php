<?php

// hook model_cron_start.php

// 缓存热点预热：主动刷新首页/版块列表用到的热数据进行，避免高并发下的冷启动抖动。
// 由 5 分钟 Cron 调用；仅在缓存缺失或临近过期时才重建（cache_set 会覆盖）。
function cron_prewarm_cache() {
	// hook model_cron_prewarm_start.php
	global $conf;

	// 版块列表（首页/版块页高频）
	if(function_exists('forum_list_cache_delete') && function_exists('forum_find')) {
		$forumlist = forum_find();
		cache_set('forumlist', $forumlist, 60);
	}

	// 用户组列表
	if(function_exists('group_find')) {
		cache_set('grouplist', group_find(), 3600);
	}

	// 置顶帖列表
	if(function_exists('thread_top_find') && function_exists('thread_safe_info')) {
		$toplist = thread_top_find();
		if(!empty($toplist)) {
			foreach($toplist as &$thread) $thread = thread_safe_info($thread);
			unset($thread);
		}
		cache_set('thread_top_list', $toplist, 300);
	}

	// hook model_cron_prewarm_end.php
}

// 清理过期的 KV / MySQL 缓存行（访客未再次访问的过期键不会自动消失）
function cron_cleanup_expired_meta() {
	global $db, $conf, $time;
	if(empty($db)) return 0;
	$now = intval($time ? $time : time());
	$tp = $db->tablepre;
	$n = 0;
	$r = @db_exec("DELETE FROM `{$tp}kv` WHERE `expiry`>0 AND `expiry`<{$now}");
	if($r) $n += intval($r);
	if(!empty($conf['cache']['type']) && in_array($conf['cache']['type'], array('mysql', 'pdo_mysql'), TRUE)) {
		$r = @db_exec("DELETE FROM `{$tp}cache` WHERE `expiry`>0 AND `expiry`<{$now}");
		if($r) $n += intval($r);
	}
	return $n;
}

// 计划任务
function cron_run($force = 0) {
	// hook model_cron_run_start.php
	global $conf, $time, $forumlist, $runtime;
	$cron_1_last_date = runtime_get('cron_1_last_date');
	$cron_2_last_date = runtime_get('cron_2_last_date');
	
	$t = $time - $cron_1_last_date;
	
	// 每隔 5 分钟执行一次的计划任务
	if($t > 300 || $force) {
		$lock = cache_get('cron_lock_1');
		if($lock === NULL) {
			cache_set('cron_lock_1', 1, 10); // 设置 10 秒超时
			
			sess_gc($conf['online_hold_time']);
			
			$runtime['onlines'] = max(1, online_count());
			
			runtime_set('cron_1_last_date', $time);
			
			// 延迟累计的主题浏览量落库（通用延迟计数桶）
			if(function_exists('thread_views_flush')) {
				thread_views_flush();
				cache_delete('qc_thread_views');
				cache_delete('thread_views_pending'); // 兼容旧键
			}
			
			// 热点缓存预热
			cron_prewarm_cache();
			
			// hook model_cron_5_minutes_end.php
			
			cache_delete('cron_lock_1');
		}
	}
	
	// 每日 0 点执行一次的计划任务
	$t = $time - $cron_2_last_date;
	if($t > 86400 || $force) {
		
		$lock = cache_get('cron_lock_2'); // 高并发下, mysql 机制实现的锁锁不住，但是没关系
		if($lock === NULL) {
			cache_set('cron_lock_2', 1, 10); // 设置 10 秒超时
			
			// 每日按实际数据校准全站计数，修复可能的历史漂移
			if(function_exists('runtime_recount')) runtime_recount();
			
			// 每日统计清 0
			runtime_set('todayposts', 0);
			runtime_set('todaythreads', 0);
			runtime_set('todayusers', 0);
			
			foreach($forumlist as $fid=>$forum) {
				forum__update($fid, array('todayposts'=>0, 'todaythreads'=>0));
			}
			forum_list_cache_delete();
			
			// 清理临时附件
			attach_gc();
			
			// 清理过期的队列数据
			queue_gc();
			// 清理过期的 KV / MySQL 缓存行
			if(function_exists('cron_cleanup_expired_meta')) cron_cleanup_expired_meta();
			
			// 清理过期后台审计日志（保留 90 天）；仅当函数已加载时执行
			if(function_exists('admin_operate_log_gc')) {
				admin_operate_log_gc(90);
			}
			
			list($y, $n, $d) = explode(' ', date('Y n j', $time)); 	// 0 点
			$today = mktime(0, 0, 0, $n, $d, $y);			// -8 hours
			runtime_set('cron_2_last_date', $today, TRUE);		// 加到1天后
			
			// 往前推8个小时，尽量保证在前一天
			// 如果是升级过来和采集的数据，这里会很卡。
			// table_day_cron($time - 8 * 3600);
			
			// hook model_cron_daily_end.php
			
			cache_delete('cron_lock_2');
		}
		
	}
	// hook model_cron_run_end.php
}



// hook model_cron_end.php

?>