<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1, 'cache');

// hook admin_other_start.php

if($action == 'cache') {
	
	// hook admin_other_cache_get_post.php
	
	if($method == 'GET') {
		
		// hook admin_other_cache_get_post.php
		
		// 系统状态 / 容量信息（核心优化：运维可观测）
		$sysinfo = array();
		$sysinfo['php'] = PHP_VERSION;
		$oc = (function_exists('opcache_get_status') && ini_get('opcache.enable')) ? @opcache_get_status(FALSE) : NULL;
		$sysinfo['opcache'] = $oc ? '开启' : '关闭';
		$sysinfo['opcache_hit'] = '—';
		$sysinfo['opcache_mem'] = '—';
		if(is_array($oc)) {
			$st = isset($oc['opcache_statistics']) ? $oc['opcache_statistics'] : array();
			$hits = isset($st['hits']) ? intval($st['hits']) : 0;
			$misses = isset($st['misses']) ? intval($st['misses']) : 0;
			$sysinfo['opcache_hit'] = ($hits + $misses) > 0 ? round($hits * 100 / ($hits + $misses), 1).'%' : '0%';
			if(!empty($oc['memory_usage']['used_memory'])) {
				$sysinfo['opcache_mem'] = function_exists('humansize') ? humansize(intval($oc['memory_usage']['used_memory'])) : intval($oc['memory_usage']['used_memory']);
			}
		}
		$sysinfo['cache'] = !empty($conf['cache']['type']) ? $conf['cache']['type'] : '关闭';
		$sysinfo['db'] = isset($conf['db']['type']) ? $conf['db']['type'] : '';
		$sysinfo['disk_free'] = function_exists('humansize') && function_exists('disk_free_space') ? humansize(intval(@disk_free_space(APP_PATH))) : '—';
		$sysinfo['session'] = 0; $sysinfo['kv_total'] = 0; $sysinfo['kv_expired'] = 0;
		$sysinfo['queue'] = 0; $sysinfo['cache_expired'] = 0; $sysinfo['db_size'] = '—';
		global $db;
		if(!empty($db)) {
			$tp = $db->tablepre;
			$cnt = function($sql) { $r = db_sql_find_one($sql); return ($r && isset($r['c'])) ? intval($r['c']) : 0; };
			$now = intval(isset($time) ? $time : time());
			$sysinfo['session'] = $cnt("SELECT COUNT(*) c FROM `{$tp}session`");
			$sysinfo['kv_total'] = $cnt("SELECT COUNT(*) c FROM `{$tp}kv`");
			$sysinfo['kv_expired'] = $cnt("SELECT COUNT(*) c FROM `{$tp}kv` WHERE `expiry`>0 AND `expiry`<{$now}");
			$sysinfo['queue'] = $cnt("SELECT COUNT(*) c FROM `{$tp}queue`");
			if(!empty($conf['cache']['type']) && in_array($conf['cache']['type'], array('mysql', 'pdo_mysql'), TRUE)) {
				$sysinfo['cache_expired'] = $cnt("SELECT COUNT(*) c FROM `{$tp}cache` WHERE `expiry`>0 AND `expiry`<{$now}");
			}
			$sz = db_sql_find_one("SELECT ROUND(SUM(data_length+index_length)/1048576,2) AS mb FROM information_schema.tables WHERE table_schema=DATABASE()");
			if($sz && isset($sz['mb'])) $sysinfo['db_size'] = $sz['mb'].' MB';
			$sysinfo['ai_pending'] = 0; $sysinfo['ai_running'] = 0;
			$jobtbl = $tp.'my_ai_job';
			if(db_sql_find_one("SHOW TABLES LIKE '".addslashes($jobtbl)."'")) {
				$jr = db_sql_find_one("SELECT SUM(CASE WHEN status=0 THEN 1 ELSE 0 END) p, SUM(CASE WHEN status=1 THEN 1 ELSE 0 END) r FROM `{$jobtbl}`");
				if($jr) { $sysinfo['ai_pending'] = intval(isset($jr['p']) ? $jr['p'] : 0); $sysinfo['ai_running'] = intval(isset($jr['r']) ? $jr['r'] : 0); }
			}
		}
		$sysinfo['redis_mem'] = '—';
		if(!empty($conf['cache']['type']) && $conf['cache']['type'] === 'redis' && class_exists('Redis')) {
			try {
				$rr = new Redis();
				$rconf = $conf['cache']['redis'];
				if($rr->connect($rconf['host'], intval($rconf['port']), 1.5)) {
					$mi = $rr->info('memory');
					if(is_array($mi) && isset($mi['used_memory_human'])) $sysinfo['redis_mem'] = $mi['used_memory_human'];
					$rr->close();
				}
			} catch(Throwable $e) {}
		}
		
		// hook admin_other_cache_get_end.php
		
		$input = array();
		$input['clear_tmp'] = form_checkbox('clear_tmp', 1);
		$input['clear_cache'] = form_checkbox('clear_cache', 1);
		$input['clean_kv'] = form_checkbox('clean_kv', 1);
		$input['sess_gc'] = form_checkbox('sess_gc', 1);
		$input['flush_views'] = form_checkbox('flush_views', 1);
		$input['clean_queue'] = form_checkbox('clean_queue', 1);
		include _include(ADMIN_PATH.'view/htm/other_cache.htm');
		
	} else {
		
		$clear_tmp = param('clear_tmp');
		$clear_cache = param('clear_cache');
		$clean_kv = param('clean_kv');
		$sess_gc_do = param('sess_gc');
		$flush_views = param('flush_views');
		$clean_queue = param('clean_queue');
		$msgs = array();
		
		if($clear_cache) { cache_truncate(); $runtime = NULL; $msgs[] = '已清空对象缓存'; }
		if($clear_tmp) { rmdir_recusive($conf['tmp_path'], 1); $msgs[] = '已清空编译缓存'; }
		if($clean_kv) {
			$n = function_exists('cron_cleanup_expired_meta') ? cron_cleanup_expired_meta() : 0;
			$msgs[] = '已清理过期 KV/缓存 '.intval($n).' 条';
		}
		if($sess_gc_do && function_exists('sess_gc')) {
			sess_gc(intval($conf['online_hold_time']));
			$msgs[] = '已清理过期会话';
		}
		if($flush_views && function_exists('thread_views_flush')) {
			thread_views_flush();
			cache_delete('qc_thread_views');
			cache_delete('thread_views_pending');
			$msgs[] = '已落库延迟浏览量';
		}
		if($clean_queue && function_exists('queue_gc')) {
			$n = queue_gc();
			$msgs[] = '已清理过期队列 '.intval($n).' 条';
		}
		if(!$msgs) $msgs[] = lang('admin_clear_successfully');
	
		// hook admin_other_cache_post_end.php
		
		message(0, implode('；', $msgs));
	}
	
} elseif($action == 'operate') {
	
	// 清理过期审计日志（写操作）
	if($method == 'POST') {
		$gc_days = max(1, min(3650, intval(param('gc_days', 90))));
		$n = admin_operate_log_gc($gc_days);
		message(0, '已清理 '.$n.' 个过期审计日志文件（保留最近 '.$gc_days.' 天）。');
	}
	
	// 操作审计查看（只读，支持按路由/关键字过滤 + 分页）
	$dates = admin_operate_log_dates();
	$date_input = param('date', !empty($dates) ? $dates[0] : date('Ymd'));
	$date_clean = preg_replace('/\D/', '', $date_input);
	strlen($date_clean) != 8 AND $date_clean = date('Ymd');
	$date_display = substr($date_clean, 0, 4).'-'.substr($date_clean, 4, 2).'-'.substr($date_clean, 6, 2);
	$filter_route = trim((string)param('froute', '', FALSE));
	$filter_kw = trim((string)param('fkw', '', FALSE));
	
	$logs = admin_operate_log_read($date_clean);
	$logs = admin_operate_log_filter($logs, $filter_route, $filter_kw);
	
	// 统计聚合（基于筛选后的结果）
	$stats = admin_operate_log_stats($logs);
	
	$total = count($logs);
	$pagesize = 50;
	$page = max(1, intval(param('page', 1)));
	$pagination = pagination(url('other-operate-{page}', array(
		'date'=>$date_clean, 'froute'=>$filter_route, 'fkw'=>$filter_kw
	)), $total, $page, $pagesize);
	$logs = array_slice($logs, ($page - 1) * $pagesize, $pagesize);
	
	// 多日趋势（可选视图）
	$trend = admin_operate_log_trend(14);
	
	include _include(ADMIN_PATH.'view/htm/other_operate.htm');
}

// hook admin_other_end.php

?>