<?php

!defined('DEBUG') AND exit('Access Denied.');

// 创建公告（type: info/success/warning/error/system；end_time=0 表示永久）
// $source：来源标记，'admin'=后台发布，其它为插件标识（如 'alchemy'=炼丹池播报）
function my_notice_broadcast_create($message, $type = 'info', $start_time = 0, $end_time = 0, $priority = 0, $source = 'admin') {
	$arr = array(
		'message'     => (string)$message,
		'type'        => (string)$type,
		'start_time'  => intval($start_time),
		'end_time'    => intval($end_time),
		'priority'    => intval($priority),
		'create_date' => time(),
		'source'      => (string)$source,
	);
	$r = db_insert('my_notice_broadcast', $arr);
	// 兼容尚未迁移 source 列的旧库
	if($r === FALSE || $r === NULL) {
		unset($arr['source']);
		$r = db_insert('my_notice_broadcast', $arr);
	}
	return $r;
}

// 来源标签（用于后台展示与筛选）
function my_notice_source_map() {
	return array(
		'admin'   => array('name' => '后台公告', 'color' => '#0a84ff'),
		'alchemy' => array('name' => '炼丹池播报', 'color' => '#8a2be2'),
		'system'  => array('name' => '系统', 'color' => '#5b6470'),
	);
}
function my_notice_source_meta($source) {
	$map = my_notice_source_map();
	$source = (string)$source;
	if($source === '') $source = 'admin';
	return isset($map[$source]) ? $map[$source] : array('name' => $source, 'color' => '#8a97a6');
}

// 获取当前有效公告（start<=now 且 (end=0 或 end>=now)）
function my_notice_broadcast_find_active() {
	global $db, $time;
	if(empty($db)) return array();
	$tablepre = $db->tablepre;
	$now = intval($time ? $time : time());
	$sql = "SELECT * FROM {$tablepre}my_notice_broadcast
		WHERE start_time <= $now AND (end_time = 0 OR end_time >= $now)
		ORDER BY priority DESC, bid DESC";
	return db_sql_find($sql);
}

// 全部公告（管理端列表，含历史与过期）；$source 为空则不过滤
function my_notice_broadcast_all($limit = 50, $source = '') {
	global $db;
	if(empty($db)) return array();
	$tablepre = $db->tablepre;
	$limit = max(1, intval($limit));
	$where = '';
	if($source !== '') {
		$source = addslashes((string)$source);
		$where = " WHERE source = '$source'";
	}
	$sql = "SELECT * FROM {$tablepre}my_notice_broadcast{$where} ORDER BY bid DESC LIMIT $limit";
	return db_sql_find($sql);
}

// 各来源计数
function my_notice_broadcast_source_counts() {
	global $db;
	if(empty($db)) return array();
	$tablepre = $db->tablepre;
	$rows = db_sql_find("SELECT source, COUNT(*) AS c FROM {$tablepre}my_notice_broadcast GROUP BY source");
	$out = array();
	foreach((array)$rows as $r) {
		$src = $r['source'] === '' ? 'admin' : $r['source'];
		$out[$src] = intval($r['c']);
	}
	return $out;
}

// 删除公告
function my_notice_broadcast_delete($bid) {
	return db_delete('my_notice_broadcast', array('bid' => intval($bid)));
}

// 公告状态文案
function my_notice_broadcast_status($b) {
	$now = time();
	if(intval($b['start_time']) > $now) return array('name' => '未开始', 'key' => 'pending');
	if(intval($b['end_time']) !== 0 && intval($b['end_time']) < $now) return array('name' => '已过期', 'key' => 'expired');
	return array('name' => '生效中', 'key' => 'active');
}
