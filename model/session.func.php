<?php 

/*
	php 默认的 session 采用文件存储，并且使用 flock() 文件锁避免并发访问不出问题（实际上还是无法解决业务层的并发读后再写入）
	自定义的 session 采用数据表来存储，同样无法解决业务层并发请求问题。
	xiuno.js $.each_sync() 串行化并发请求，可以避免客户端并发访问导致的 session 写入问题。
*/

$sid = '';
$g_session = array();	
$g_session_invalid = FALSE; // 0: 有效， 1：无效

// PHP 8.5 起，回调式的 session_set_save_handler 已废弃；使用 SessionHandlerInterface 对象封装。
if(!class_exists('XiunoSessionHandler', FALSE)) {
	class XiunoSessionHandler implements SessionHandlerInterface {
		#[\ReturnTypeWillChange]
		public function open($save_path, $session_name) { return sess_open($save_path, $session_name); }
		#[\ReturnTypeWillChange]
		public function close() { return sess_close(); }
		#[\ReturnTypeWillChange]
		public function read($sid) { $r = sess_read($sid); return $r === FALSE ? '' : $r; }
		#[\ReturnTypeWillChange]
		public function write($sid, $data) { return sess_write($sid, $data); }
		#[\ReturnTypeWillChange]
		public function destroy($sid) { return sess_destroy($sid); }
		#[\ReturnTypeWillChange]
		public function gc($maxlifetime) { return sess_gc($maxlifetime); }
	}
}

// 可以指定独立的 session 服务器，在系统压力巨大的时候可以考虑优化
//$g_sess_db = $db;

// 如果是管理员, sid, 与 ip 绑定，一旦 IP 发生变化，则需要重新登录。管理员采用 token (绑定IP) 双重验证，避免 sid 被中间窃取。

function sess_open($save_path, $session_name) { 
	//echo "sess_open($save_path,$session_name) \r\n";
	return true;
}

// 关闭句柄，清理资源，这里 $sid 已经为空，
function sess_close() {
	return true;
}

// 并发安全的会话行插入：INSERT IGNORE，避免同一 sid 并发首次访问时报 Duplicate entry
function sess_row_insert_ignore($sid, $arr = array()) {
	global $db, $time, $longip;
	if(empty($db)) return FALSE;
	$now = isset($arr['last_date']) ? intval($arr['last_date']) : (isset($time) ? intval($time) : time());
	$uid = intval(isset($arr['uid']) ? $arr['uid'] : 0);
	$fid = intval(isset($arr['fid']) ? $arr['fid'] : 0);
	$url = (string)(isset($arr['url']) ? $arr['url'] : '');
	$data = (string)(isset($arr['data']) ? $arr['data'] : '');
	$ip = intval(isset($arr['ip']) ? $arr['ip'] : (isset($longip) ? $longip : 0));
	$ua = (string)(isset($arr['useragent']) ? $arr['useragent'] : _SERVER('HTTP_USER_AGENT'));
	$big = intval(isset($arr['bigdata']) ? $arr['bigdata'] : 0);
	$table = $db->tablepre.'session';
	$sql = "INSERT IGNORE INTO `{$table}` (`sid`,`uid`,`fid`,`url`,`ip`,`useragent`,`data`,`bigdata`,`last_date`) VALUES ('".addslashes($sid)."',$uid,$fid,'".addslashes($url)."',$ip,'".addslashes($ua)."','".addslashes($data)."',$big,$now)";
	return db_exec($sql);
}

// 并发安全的大数据会话插入：INSERT IGNORE，避免 session_data 主键冲突
function sess_data_insert_ignore($sid, $data = '', $last_date = 0) {
	global $db, $time;
	if(empty($db)) return FALSE;
	$last_date = intval($last_date) ? intval($last_date) : (isset($time) ? intval($time) : time());
	$table = $db->tablepre.'session_data';
	return db_exec("INSERT IGNORE INTO `{$table}` (`sid`,`last_date`,`data`) VALUES ('".addslashes($sid)."',$last_date,'".addslashes((string)$data)."')");
}

/* ============================================================
 * Redis 会话存储（v2.3）：优先 Redis，失败自动回退 MySQL 原实现
 * - 键： {cachepre}sess:{sid} -> JSON（TTL=online_hold_time）
 * - 索引：{cachepre}sess_online -> ZSET(score=活跃时间)，用于在线人数/在线列表
 * - 首次读取 Redis 未命中时，会尝试从 MySQL 旧 session 表迁移（兼容切换）
 * ============================================================ */

function sess_redis_active() {
	global $conf;
	if(isset($conf['session_driver']) && $conf['session_driver'] === 'mysql') return FALSE;
	if(empty($conf['cache']['enable']) || empty($conf['cache']['type']) || $conf['cache']['type'] !== 'redis') return FALSE;
	if(!extension_loaded('Redis') || !class_exists('Redis')) return FALSE;
	return sess_redis_link() !== NULL;
}

function sess_redis_link() {
	static $tried = FALSE, $link = NULL;
	if($tried) return $link;
	$tried = TRUE;
	global $conf;
	$rc = isset($conf['cache']['redis']) ? $conf['cache']['redis'] : array();
	$host = !empty($rc['host']) ? $rc['host'] : '127.0.0.1';
	$port = !empty($rc['port']) ? intval($rc['port']) : 6379;
	try {
		$r = new Redis();
		if(!$r->connect($host, $port, 1.5)) return $link = NULL;
		@$r->setOption(Redis::OPT_READ_TIMEOUT, 1.5);
		if(!empty($rc['db'])) @$r->select(intval($rc['db']));
		$link = $r;
	} catch(Throwable $e) {
		$link = NULL;
	}
	return $link;
}

function sess_redis_prefix() {
	global $conf;
	$rc = isset($conf['cache']['redis']) ? $conf['cache']['redis'] : array();
	return (!empty($rc['cachepre']) ? $rc['cachepre'] : 'bbs_');
}
function sess_redis_key($sid) { return sess_redis_prefix().'sess:'.$sid; }
function sess_redis_zkey() { return sess_redis_prefix().'sess_online'; }
function sess_redis_ttl() {
	global $conf;
	$ttl = isset($conf['online_hold_time']) ? intval($conf['online_hold_time']) : 3600;
	return max(300, $ttl);
}

function sess_redis_read_row($sid) {
	$r = sess_redis_link();
	if(!$r) return NULL;
	try {
		$raw = $r->get(sess_redis_key($sid));
	} catch(Throwable $e) { return NULL; }
	if(!is_string($raw) || $raw === '') return NULL;
	$arr = json_decode($raw, TRUE);
	if(!is_array($arr)) return NULL;
	$data = isset($arr['data']) ? (string)$arr['data'] : '';
	if(!empty($arr['b64'])) $data = base64_decode($data);
	return array(
		'sid'       => $sid,
		'uid'       => intval(isset($arr['uid']) ? $arr['uid'] : 0),
		'fid'       => intval(isset($arr['fid']) ? $arr['fid'] : 0),
		'url'       => (string)(isset($arr['url']) ? $arr['url'] : ''),
		'last_date' => intval(isset($arr['last_date']) ? $arr['last_date'] : 0),
		'data'      => $data,
		'ip'        => intval(isset($arr['ip']) ? $arr['ip'] : 0),
		'useragent' => (string)(isset($arr['useragent']) ? $arr['useragent'] : ''),
		'bigdata'   => 0,
	);
}

function sess_redis_write_row($sid, $arr, $ttl = 0) {
	$r = sess_redis_link();
	if(!$r) return FALSE;
	$ttl = intval($ttl) > 0 ? intval($ttl) : sess_redis_ttl();
	$row = array(
		'uid'       => intval(isset($arr['uid']) ? $arr['uid'] : 0),
		'fid'       => intval(isset($arr['fid']) ? $arr['fid'] : 0),
		'url'       => (string)(isset($arr['url']) ? $arr['url'] : ''),
		'last_date' => intval(isset($arr['last_date']) ? $arr['last_date'] : time()),
		'ip'        => intval(isset($arr['ip']) ? $arr['ip'] : 0),
		'useragent' => (string)(isset($arr['useragent']) ? $arr['useragent'] : ''),
		'data'      => base64_encode((string)(isset($arr['data']) ? $arr['data'] : '')),
		'b64'       => 1,
	);
	$payload = function_exists('xn_json_encode') ? xn_json_encode($row) : json_encode($row, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
	try {
		$ok = $r->setex(sess_redis_key($sid), $ttl, $payload);
		if($ok) $r->zadd(sess_redis_zkey(), time(), $sid);
		return (bool)$ok;
	} catch(Throwable $e) { return FALSE; }
}

function sess_redis_delete($sid) {
	$r = sess_redis_link();
	if(!$r) return FALSE;
	try {
		$r->del(sess_redis_key($sid));
		$r->zrem(sess_redis_zkey(), $sid);
		return TRUE;
	} catch(Throwable $e) { return FALSE; }
}

// 活跃会话列表（按活跃时间倒序），供 online_* 使用
function sess_redis_active_sessions($max = 1000) {
	$r = sess_redis_link();
	if(!$r) return array();
	$max = max(1, min(5000, intval($max)));
	$cutoff = time() - sess_redis_ttl();
	$zk = sess_redis_zkey();
	try {
		$r->zremrangebyscore($zk, '-inf', $cutoff);
		$members = $r->zrevrangebyscore($zk, '+inf', $cutoff, array('limit' => array(0, $max)));
	} catch(Throwable $e) { return array(); }
	if(empty($members) || !is_array($members)) return array();
	$stale = array();
	$out = array();
	foreach($members as $sid) {
		$row = sess_redis_read_row($sid);
		if(!$row) { $stale[] = $sid; continue; }
		$out[] = $row;
	}
	if($stale) { try { foreach($stale as $sid) $r->zrem($zk, $sid); } catch(Throwable $e) {} }
	return $out;
}

// 如果 cookie 中没有 bbs_sid, php 会自动生成 sid，作为参数
function sess_read($sid) {
	if(sess_redis_active()) return sess_read_redis($sid);
	return sess_read_mysql($sid);
}

function sess_read_redis($sid) {
	global $g_session;
	if(empty($sid)) {
		$sid = session_id();
		sess_new($sid);
		return '';
	}
	$row = sess_redis_read_row($sid);
	if($row) {
		$g_session = $row;
		// 活跃续期（读请求也保活）
		$r = sess_redis_link();
		if($r) {
			try {
				$r->expire(sess_redis_key($sid), sess_redis_ttl());
				$r->zadd(sess_redis_zkey(), time(), $sid);
			} catch(Throwable $e) {}
		}
		return $row['data'];
	}
	// 兼容切换：从 MySQL 旧会话表迁移一次
	global $db;
	if(!empty($db) && (!isset($GLOBALS['conf']['session_redis_migrate']) || !empty($GLOBALS['conf']['session_redis_migrate']))) {
		$arr = db_find_one('session', array('sid'=>$sid));
		if(!empty($arr)) {
			if(!empty($arr['bigdata'])) {
				$arr2 = db_find_one('session_data', array('sid'=>$sid));
				$arr['data'] = $arr2 && isset($arr2['data']) ? $arr2['data'] : '';
			}
			$arr['bigdata'] = 0;
			$arr['sid'] = $sid;
			sess_redis_write_row($sid, $arr, sess_redis_ttl());
			$g_session = $arr;
			return isset($arr['data']) ? (string)$arr['data'] : '';
		}
	}
	sess_new($sid);
	return '';
}

// 如果 cookie 中没有 bbs_sid, php 会自动生成 sid，作为参数
function sess_read_mysql($sid) { 
	global $g_session, $longip, $time;
	//echo "sess_read() sid: $sid <br>\r\n";
	if(empty($sid)) {
		// 查找刚才是不是已经插入一条了？  如果相隔时间特别短，并且 data 为空，则删除。
		// 测试是否支持 cookie，如果不支持 cookie，则不生成 sid
		$sid = session_id();
		sess_new($sid);
		return '';
	}
	$arr = db_find_one('session', array('sid'=>$sid));
	if(empty($arr)) {
		sess_new($sid);
		return '';
	}
	if($arr['bigdata'] == 1) {
		$arr2 = db_find_one('session_data', array('sid'=>$sid));
		$arr['data'] = $arr2 && isset($arr2['data']) ? $arr2['data'] : '';
	}
	$g_session = $arr;
	// 在 php 5.6.29 版本，需要返回 session_decode()
	//return $arr ? session_decode($arr['data']) : '';
	return $arr ? $arr['data'] : '';
}

function sess_new($sid) {
	global $time, $longip, $conf, $g_session, $g_session_invalid;
	
	$agent = _SERVER('HTTP_USER_AGENT');
	
	// 干掉同 ip 的 sid，仅仅在遭受攻击的时候
	//db_delete('session', array('ip'=>$longip));
	
	$cookie_test = _COOKIE('cookie_test');
	if($cookie_test) {
		$cookie_test_decode = xn_decrypt($cookie_test, $conf['auth_key']);
		$g_session_invalid = ($cookie_test_decode != md5($agent.$longip));
		setcookie('cookie_test', '', $time - 86400, '');
	} else {
		$cookie_test = xn_encrypt(md5($agent.$longip), $conf['auth_key']);
		setcookie('cookie_test', $cookie_test, $time + 86400, '');
		$g_session_invalid = FALSE;
		return;
	}
	
	// 可能会暴涨
	$url = _SERVER('REQUEST_URI_NO_PATH');
	
	$arr = array(
		'sid'=>$sid,
		'uid'=>0,
		'fid'=>0,
		'url'=>$url,
		'last_date'=>$time,
		'data'=> '',
		'ip'=> $longip,
		'useragent'=> $agent,
		'bigdata'=> 0,
	);
	$g_session = $arr;
	if(sess_redis_active()) {
		sess_redis_write_row($sid, $arr, sess_redis_ttl());
	} else {
		sess_row_insert_ignore($sid, $arr);
	}
}

// 重新启动 session，降低并发写入数据的问题，这回抛弃前面的 _SESSION 数据
function sess_restart() {
	global $sid;
	$data = sess_read($sid);
	session_decode($data); // 直接存入了 $_SESSION
}

// 将当前的 _SESSION 变量保存
function sess_save() {
	global $sid;
	sess_write($sid, TRUE);
}

// 模拟加锁，如果发现写入的时候数据已经发生改变，则读取后，合并数据，重新写入（合并总比删除安全一点）。
function sess_write($sid, $data) {
	global $g_session, $time, $longip, $g_session_invalid, $conf;
	
	//echo "sess_write($sid, $data)";
	//if($g_session_invalid) return TRUE;
	
	$uid = _SESSION('uid');
	$fid = _SESSION('fid');
	unset($_SESSION['uid']);
	unset($_SESSION['fid']);
	
	if($data) {
		//$arr = session_decode($data);
		//unset($_SESSION['uid']);
		//unset($_SESSION['fid']);
		$data = session_encode();
	}
	
	function_exists('chdir') AND chdir(APP_PATH);
	
	$url = _SERVER('REQUEST_URI_NO_PATH');
	$agent = _SERVER('HTTP_USER_AGENT');
	$arr = array(
		'uid'=>$uid,
		'fid'=>$fid,
		'url'=>$url,
		'last_date'=>$time,
		'data'=> $data,
		'ip'=> $longip,
		'useragent'=> $agent,
		'bigdata'=> 0,
	);
	
	// 开启 session 延迟更新，减轻压力，会导致不重要的数据(useragent,url)显示有些延迟，单位为秒。
	$session_delay_update_on = !empty($conf['session_delay_update']) && $time - $g_session['last_date'] < $conf['session_delay_update'];
	if($session_delay_update_on) {
		unset($arr['fid']);
		unset($arr['url']);
		unset($arr['last_date']);
	}
	
	$g_session = is_array($g_session) ? $g_session : array();

	// Redis 会话：整体写入 JSON（保留延迟更新语义：未变更的字段沿用旧值）
	if(sess_redis_active()) {
		$rec = array_merge($g_session, $arr);
		if($session_delay_update_on) {
			if(isset($g_session['last_date'])) $rec['last_date'] = intval($g_session['last_date']);
			if(isset($g_session['fid'])) $rec['fid'] = intval($g_session['fid']);
			if(isset($g_session['url'])) $rec['url'] = (string)$g_session['url'];
		}
		$rec['data'] = (string)$data;
		$rec['bigdata'] = 0;
		$rec['uid'] = intval($uid);
		$rec['fid'] = isset($rec['fid']) ? intval($rec['fid']) : 0;
		$rec['last_date'] = isset($rec['last_date']) ? intval($rec['last_date']) : intval($time);
		$rec['ip'] = intval($longip);
		$rec['useragent'] = (string)$agent;
		if(sess_redis_write_row($sid, $rec, sess_redis_ttl())) return TRUE;
		// Redis 写入失败时继续走下方 MySQL 回退
	}

	// 判断数据是否超长
	$len = strlen($data);
	$ensure_session_row = function($update, $cur = NULL) use ($sid, $arr, $g_session) {
		if(empty($update)) return;
		$r = db_update('session', array('sid'=>$sid), $update);
		if($r === 0) {
			// 行可能因首次请求（cookie_test 分支未插入）或并发 GC 缺失：补插后重试
			$full = array_merge($g_session, $cur === NULL ? $arr : $cur);
			$full['sid'] = $sid;
			sess_row_insert_ignore($sid, $full);
			db_update('session', array('sid'=>$sid), $update);
		}
	};
	if($len <= 255) {
		$update = array_diff_value($arr, $g_session);
		$ensure_session_row($update);
		if(!empty($g_session) && isset($g_session['bigdata']) && $g_session['bigdata'] == 1) {
			db_delete('session_data', array('sid'=>$sid));
		}
	} else {
		if(empty($g_session['bigdata'])) {
			// 确保大数据行存在（INSERT IGNORE，避免并发重复键）
			sess_data_insert_ignore($sid, '', $time);
		}
		$arr['data'] = '';
		$arr['bigdata'] = 1;
		$update = array_diff_value($arr, $g_session);
		$ensure_session_row($update, $arr);
		$arr2 = array('data'=>$data, 'last_date'=>$time);
		if($session_delay_update_on) unset($arr2['last_date']);
		$update2 = array_diff_value($arr2, $g_session);
		if($update2) {
			$r2 = db_update('session_data', array('sid'=>$sid), $update2);
			if($r2 === 0) {
				sess_data_insert_ignore($sid, $data, $time);
				db_update('session_data', array('sid'=>$sid), $update2);
			}
		}
	}
	return TRUE;
}

function sess_destroy($sid) { 
	//echo "sess_destroy($sid) \r\n";
	sess_redis_delete($sid);
	db_delete('session', array('sid'=>$sid));
	db_delete('session_data', array('sid'=>$sid));
	return TRUE; 
}

function sess_gc($maxlifetime) {
	global $time;
	// echo "sess_gc($maxlifetime) \r\n";
	$expiry = $time - intval($maxlifetime);
	if(sess_redis_active()) {
		$r = sess_redis_link();
		if($r) {
			try {
				$r->zremrangebyscore(sess_redis_zkey(), '-inf', $expiry);
			} catch(Throwable $e) {}
		}
	}
	// 清理 MySQL 旧会话表（保留旧索引与 GC 兼容；切换后仅做兜底清理）
	db_delete('session', array('last_date'=>array('<'=>$expiry)));
	db_delete('session_data', array('last_date'=>array('<'=>$expiry)));
	// 清理孤儿大数据会话行（主会话已被删除）
	global $db;
	if(!empty($db)) {
		@db_exec("DELETE sd FROM `{$db->tablepre}session_data` sd LEFT JOIN `{$db->tablepre}session` s ON s.sid=sd.sid WHERE s.sid IS NULL");
	}
	return TRUE; 
}

function sess_start() {
	global $conf, $sid, $g_session;
	ini_set('session.name', 'bbs_sid');
	
	ini_set('session.use_cookies', 'On');
	ini_set('session.use_only_cookies', 'On');
	ini_set('session.cookie_domain', '');
	ini_set('session.cookie_path', '');	// 为空则表示当前目录和子目录
	// HTTPS 下自动启用 Secure cookie，防止会话在明文连接泄露
	$is_https = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) != 'off')
		|| (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
		|| (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
	ini_set('session.cookie_secure', $is_https ? 'On' : 'Off');
	ini_set('session.cookie_lifetime', 8640000);
	ini_set('session.cookie_httponly', 'On'); // 打开后 js 获取不到 HTTP 设置的 cookie, 有效防止 XSS，这个对于安全很重要，除非有 BUG，否则不要关闭。
	// 严格模式：拒绝客户端自造的未初始化会话 ID，缓解会话固定
	ini_set('session.use_strict_mode', 'On');
	
	ini_set('session.gc_maxlifetime', $conf['online_hold_time']);	// 活动时间 $conf['online_hold_time']
	ini_set('session.gc_probability', 1); 	// 垃圾回收概率 = gc_probability/gc_divisor
	ini_set('session.gc_divisor', 500); 	// 垃圾回收时间 5 秒，在线人数 * 10 
	
	session_set_save_handler(new XiunoSessionHandler(), TRUE);
	
	// register_shutdown_function 会丢失当前目录，需要 chdir(APP_PATH)
	
	// 这个比须有，否则 ZEND 会提前释放 $db 资源
	register_shutdown_function('session_write_close');
	
	session_start();
	
	$sid = session_id();
	
	//$_SESSION['uid'] = $g_session['uid'];
	//$_SESSION['fid'] = $g_session['fid'];
	
	//echo "sess_start() sid: $sid <br>\r\n";
	//print_r(db_find('session'));
	return $sid;
}

function online_count() {
	if(sess_redis_active()) {
		$r = sess_redis_link();
		if($r) {
			try {
				$cutoff = time() - sess_redis_ttl();
				$r->zremrangebyscore(sess_redis_zkey(), '-inf', $cutoff);
				return intval($r->zcard(sess_redis_zkey()));
			} catch(Throwable $e) {}
		}
	}
	return db_count('session');
}

function online_find_cache() {
	if(sess_redis_active()) {
		$rows = sess_redis_active_sessions(1000);
		if($rows) return $rows;
		return array();
	}
	return db_find('session');
}

function online_list_cache() {
	$onlinelist = cache_get('online_list');
	if($onlinelist === NULL) {
		if(sess_redis_active()) {
			$rows = sess_redis_active_sessions(1000);
			$onlinelist = array();
			foreach($rows as $online) {
				if(intval($online['uid']) <= 0) continue;
				$onlinelist[] = $online;
			}
		} else {
			$onlinelist = db_find('session', array('uid'=>array('>'=>0)), array('last_date'=>-1), 1, 500);
		}
		foreach($onlinelist as &$online) {
			$user = user_read_cache($online['uid']);
			$online['username'] = isset($user['username']) ? $user['username'] : '';
			$online['gid'] = isset($user['gid']) ? $user['gid'] : 0;
			$online['ip_fmt'] = long2ip($online['ip']);
			$online['last_date_fmt'] = date('Y-n-j H:i', $online['last_date']);
		}
		unset($online);
		cache_set('online_list', $onlinelist, 300);
	}
	return $onlinelist;
}

?>