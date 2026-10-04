<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1, 'cache');

// hook admin_other_start.php

if($action == 'cache') {
	
	// hook admin_other_cache_get_post.php
	
	if($method == 'GET') {
		
		// hook admin_other_cache_get_end.php
		
		$input = array();
		$input['clear_tmp'] = form_checkbox('clear_tmp', 1);
		$input['clear_cache'] = form_checkbox('clear_cache', 1);
		include _include(ADMIN_PATH.'view/htm/other_cache.htm');
		
	} else {
		
		$clear_tmp = param('clear_tmp');
		$clear_cache = param('clear_cache');
		
		$clear_cache AND cache_truncate();
		$clear_cache AND $runtime = NULL; // 清空
		
		$clear_tmp AND rmdir_recusive($conf['tmp_path'], 1);
	
		// hook admin_other_cache_post_end.php
		
		message(0, lang('admin_clear_successfully'));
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