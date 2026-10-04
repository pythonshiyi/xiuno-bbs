<?php

/*
	mysql 模拟队列，顺序可能是乱的，不是严格意义上的队列
*/

/* --------------------------- 通用延迟计数落库 ---------------------------
 * 用于把「高频、可容忍延迟」的计数（如浏览量）先累加进缓存字典，
 * 达到阈值或由 Cron 触发时再合并写库，减少热路径上的 UPDATE。
 * 缓存键须 <= 28 字符（cache 表 k char(32)，cachepre 占 4）。
 */

// 累加一个延迟计数（$bucket 为分组名，$key 为计数对象，$delta 为增量）
function queue_counter_add($bucket, $key, $delta = 1) {
	$bucket = (string)$bucket;
	$key = (string)$key;
	$delta = intval($delta);
	if($bucket === '' || $key === '' || $delta == 0) return FALSE;
	$cachekey = 'qc_'.$bucket;
	$data = cache_get($cachekey);
	if(!is_array($data)) $data = array();
	$data[$key] = (isset($data[$key]) ? intval($data[$key]) : 0) + $delta;
	$total = 0;
	foreach($data as $v) $total += abs(intval($v));
	// 阈值触发即时落库，避免缓存膨胀
	if(count($data) >= 200 || $total >= 500) {
		queue_counter_flush($bucket, $data);
		cache_delete($cachekey);
	} else {
		cache_set($cachekey, $data, 3600);
	}
	return TRUE;
}

// 取出某分组的延迟计数（不删除）
function queue_counter_data($bucket) {
	$data = cache_get('qc_'.(string)$bucket);
	return is_array($data) ? $data : array();
}

// 将某分组的延迟计数落库。$flusher 为函数名 queue_counter_flush_<bucket>($key,$delta)。
function queue_counter_flush($bucket, $data = NULL) {
	if($data === NULL) $data = queue_counter_data($bucket);
	if(empty($data) || !is_array($data)) return 0;
	$flusher = 'queue_counter_flush_'.preg_replace('/[^a-z0-9_]/i', '', (string)$bucket);
	if(!function_exists($flusher)) return 0;
	$n = 0;
	foreach($data as $k=>$delta) {
		$delta = intval($delta);
		if($delta != 0 && $flusher($k, $delta)) $n++;
	}
	return $n;
}

// 提取整个队列
function queue_find($queueid, $page = 1, $pagesize = 100) {
	$arrlist = db_find('queue', array('queueid'=>$queueid), array(), $page, $pagesize);
	$ids = array();
	if($arrlist) {
		$ids = arrlist_values($arrlist, 'v');
	}
	return $ids;
}

// 添加到队列
function queue_push($queueid, $v, $expiry = 0) {
	global $time;
	// $expiry 为 0 表示永不过期（不再立即过期）
	$expiry = intval($expiry) > 0 ? ($time + intval($expiry)) : 0;
	$r = db_create('queue', array('queueid'=>$queueid, 'v'=>$v, 'expiry'=>$expiry));
	return $r;
}

// 弹出某个值
function queue_pop($queueid) {
	// 并发安全：取到后按 (queueid,v) 精确删除，删除成功才算弹出；失败则重试，避免重复取到同一条
	for($i = 0; $i < 5; $i++) {
		$r = db_find_one('queue', array('queueid'=>$queueid));
		if(empty($r)) return FALSE;
		$n = db_delete('queue', array('queueid'=>$queueid, 'v'=>$r['v']));
		if($n) return $r['v'];
	}
	return FALSE;
}

// 删除某个值
function queue_delete($queueid, $v) {
	$r = db_delete('queue', array('queueid'=>$queueid, 'v'=>$v));
	return $r;
}

// 销毁某个队列
function queue_destory($queueid) {
	$r = db_delete('queue', array('queueid'=>$queueid));
	return $r;
}
// queue_destory 的拼写修正别名（向后兼容旧调用）
function queue_destroy($queueid) {
	return queue_destory($queueid);
}

function queue_count($queueid) {
	$n = db_count('queue', array('queueid'=>$queueid));
	return $n;
}

function queue_gc() {
	global $time, $db;
	// 只清真正设置了过期时间且已过期的；expiry=0 表示永不过期，绝不能误删
	$table = $db->tablepre.'queue';
	$time = intval($time);
	$r = db_exec("DELETE FROM `$table` WHERE `expiry` > 0 AND `expiry` < $time");
	return $r;
}

?>