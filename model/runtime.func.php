<?php

// hook model_runtime_start.php

// 需要原子持久化的计数键（以数据库为准，避免 cache 读-改-写竞态）
function runtime_counter_keys() {
	return array('users', 'posts', 'threads', 'todayusers', 'todayposts', 'todaythreads', 'onlines');
}

// 运行时计数表（惰性创建，单请求内只检测一次）
$g_runtime_table = NULL;
function runtime_db_table() {
	global $g_runtime_table;
	if($g_runtime_table !== NULL) return $g_runtime_table ? $g_runtime_table : NULL;
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(empty($db)) return NULL;
	$table = $db->tablepre.'runtime';
	if(empty(db_sql_find_one("SHOW TABLES LIKE '".addslashes(str_replace('_', '\\_', $table))."'"))) {
		db_exec("CREATE TABLE IF NOT EXISTS `$table` (`k` char(32) NOT NULL, `v` int(11) NOT NULL DEFAULT 0, PRIMARY KEY (`k`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}
	$g_runtime_table = $table;
	return $table;
}

function runtime_db_load() {
	$table = runtime_db_table();
	if(!$table) return array();
	$arrlist = db_sql_find("SELECT `k`,`v` FROM `$table`");
	$r = array();
	if($arrlist) foreach($arrlist as $row) $r[$row['k']] = intval($row['v']);
	return $r;
}

function runtime_db_add($k, $delta) {
	$table = runtime_db_table();
	if(!$table) return FALSE;
	$k = addslashes(substr($k, 0, 32));
	$delta = intval($delta);
	db_exec("INSERT INTO `$table` (`k`,`v`) VALUES ('$k',$delta) ON DUPLICATE KEY UPDATE `v`=`v`+($delta)");
	$row = db_sql_find_one("SELECT `v` FROM `$table` WHERE `k`='$k'");
	return $row ? intval($row['v']) : FALSE;
}

function runtime_db_set($k, $v) {
	$table = runtime_db_table();
	if(!$table) return FALSE;
	$k = addslashes(substr($k, 0, 32));
	$v = intval($v);
	db_exec("INSERT INTO `$table` (`k`,`v`) VALUES ('$k',$v) ON DUPLICATE KEY UPDATE `v`=$v");
	$row = db_sql_find_one("SELECT `v` FROM `$table` WHERE `k`='$k'");
	return $row ? intval($row['v']) : FALSE;
}

function runtime_db_seed($k, $v) {
	$table = runtime_db_table();
	if(!$table) return FALSE;
	$k = addslashes(substr($k, 0, 32));
	$v = intval($v);
	db_exec("INSERT IGNORE INTO `$table` (`k`,`v`) VALUES ('$k',$v)");
	return TRUE;
}

// 精确计数。db_count() 在无条件下会用 information_schema.TABLE_ROWS（InnoDB 估算值，
// 可能偏差很大），全站统计必须用真实 COUNT(*)，否则会导致 runtime 计数漂移/负数。
function runtime_table_count($table, $cond = array()) {
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(empty($db)) return 0;
	$condadd = function_exists('db_cond_to_sqladd') ? db_cond_to_sqladd($cond) : '';
	$t = $db->tablepre.$table;
	$row = db_sql_find_one("SELECT COUNT(*) AS c FROM `$t` $condadd");
	return $row ? intval($row['c']) : 0;
}

function runtime_init() {
	// hook model_runtime_init_start.php
	global $conf;
	$runtime = cache_get('runtime'); // 实时运行的数据，初始化！
	if($runtime === NULL || !isset($runtime['users'])) {
		$runtime = array();
		$runtime['users'] = runtime_table_count('user');
		$runtime['threads'] = runtime_table_count('thread');
		$runtime['posts'] = runtime_table_count('post') - $runtime['threads']; // 减去首帖
		if($runtime['posts'] < 0) $runtime['posts'] = 0;
		$runtime['todayusers'] = 0;
		$runtime['todayposts'] = 0;
		$runtime['todaythreads'] = 0;
		$runtime['onlines'] = max(1, online_count());
		$runtime['cron_1_last_date'] = 0;
		$runtime['cron_2_last_date'] = 0;
		
		cache_set('runtime', $runtime);
		
	}
	// 计数类字段以运行时表为准（原子自增），cache 仅作快照
	$keys = runtime_counter_keys();
	$dbvals = runtime_db_load();
	if(empty($dbvals)) {
		foreach($keys as $k) {
			runtime_db_seed($k, isset($runtime[$k]) ? intval($runtime[$k]) : 0);
		}
		$dbvals = runtime_db_load();
	}
	if($dbvals) {
		foreach($dbvals as $k => $v) {
			if(in_array($k, $keys, TRUE)) $runtime[$k] = $v;
		}
	}
	// 防御：历史漂移导致计数为负时，按实际数据重算一次并回写
	foreach(array('users', 'posts', 'threads') as $k) {
		if(isset($runtime[$k]) && intval($runtime[$k]) < 0) {
			$fixed = runtime_recount();
			if(is_array($fixed)) foreach($fixed as $fk => $fv) $runtime[$fk] = $fv;
			break;
		}
	}
	// hook model_runtime_init_end.php
	return $runtime;
}

// 按数据库真实数据重算全站计数（修复历史漂移 / 定时校准）。
// 注意：posts / todayposts 为「回帖数」（总帖子数 - 主题数），与 runtime_init 的语义保持一致。
function runtime_recount() {
	global $time;
	$now = isset($time) ? $time : time();

	$threads = runtime_table_count('thread');
	$posts = runtime_table_count('post') - $threads;
	if($posts < 0) $posts = 0;
	$users = runtime_table_count('user');

	$today = mktime(0, 0, 0, intval(date('n', $now)), intval(date('j', $now)), intval(date('Y', $now)));
	$cond_today = array('create_date' => array('>=' => $today));
	$todaythreads = runtime_table_count('thread', $cond_today);
	$todayposts = runtime_table_count('post', $cond_today) - $todaythreads;
	if($todayposts < 0) $todayposts = 0;
	$todayusers = runtime_table_count('user', $cond_today);

	$vals = array(
		'threads'      => $threads,
		'posts'        => $posts,
		'users'        => $users,
		'todaythreads' => $todaythreads,
		'todayposts'   => $todayposts,
		'todayusers'   => $todayusers,
	);
	foreach($vals as $k => $v) runtime_db_set($k, $v);
	return $vals;
}

function runtime_get($k) {
	// hook model_runtime_get_start.php
	global $runtime;
	// hook model_runtime_get_end.php
	return array_value($runtime, $k, NULL);
}

function runtime_set($k, $v) {
	// hook model_runtime_set_start.php
	global $conf, $runtime;
	$op = substr($k, -1);
	if($op == '+' || $op == '-') {
		$k = substr($k, 0, -1);
		$delta = $op == '+' ? intval($v) : -intval($v);
		// 数据库原子自增，避免并发丢更新
		$new = runtime_db_add($k, $delta);
		if($new !== FALSE) {
			$runtime[$k] = $new;
			return TRUE;
		}
		// DB 不可用时退回内存运算
		!isset($runtime[$k]) AND $runtime[$k] = 0;
		$runtime[$k] = $runtime[$k] + $delta;
		return TRUE;
	}
	// 绝对值设置（如 cron 每日清零），计数键同步落库
	if(in_array($k, runtime_counter_keys(), TRUE)) {
		$new = runtime_db_set($k, $v);
		if($new !== FALSE) {
			$runtime[$k] = $new;
			return TRUE;
		}
	}
	$runtime[$k] = $v;
	return TRUE;
	// hook model_runtime_set_end.php
}

function runtime_delete($k) {
	// hook model_runtime_delete_start.php
	global $conf, $runtime;
	unset($runtime[$k]);
	runtime_save();
	return TRUE;
	// hook model_runtime_delete_end.php
}

function runtime_save() {
	// hook model_runtime_save_start.php
	global $runtime;
	
	function_exists('chdir') AND chdir(APP_PATH);
	
	$r = cache_set('runtime', $runtime);
	
	// hook model_runtime_save_end.php
}

function runtime_truncate() {
	// hook model_runtime_truncate_start.php
	global $conf;
	cache_delete('runtime');
	// hook model_runtime_truncate_end.php
}

register_shutdown_function('runtime_save');

// hook model_runtime_end.php

?>