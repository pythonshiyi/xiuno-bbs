<?php

// hook model_thread_start.php

// ------------> 最原生的 CURD，无关联其他数据。

function thread__create($arr) {
	// hook model_thread__create_start.php
	$r = db_insert('thread', $arr);
	// hook model_thread__create_end.php
	return $r;
}

function thread__update($tid, $arr) {
	// hook model_thread__update_start.php
	$r = db_update('thread', array('tid'=>$tid), $arr);
	// hook model_thread__update_end.php
	return $r;
}

function thread__read($tid) {
	// hook model_thread__read_start.php
	$thread = db_find_one('thread', array('tid'=>$tid));
	// hook model_thread__read_end.php
	return $thread;
}

function thread__delete($tid) {
	// hook model_thread__delete_start.php
	$r = db_delete('thread', array('tid'=>$tid));
	// hook model_thread__delete_end.php
	return $r;
}

function thread__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20) {
	// hook model_thread__find_start.php
	
	$arrlist = db_find('thread', $cond, $orderby, $page, $pagesize, 'tid', array('tid'));
	if(empty($arrlist)) return array();
	
	$tidarr = arrlist_values($arrlist, 'tid');
	$threadlist = db_find('thread', array('tid'=>$tidarr), $orderby, 1, $pagesize, 'tid');
	
	// hook model_thread__find_end.php
	return $threadlist;
}

function thread_create($arr, &$pid) {
	global $conf, $gid;
	$fid = $arr['fid'];
	$uid = $arr['uid'];
	$subject = $arr['subject'];
	$message = $arr['message'];
	$time = $arr['time'];
	$longip = $arr['longip'];
	$doctype = $arr['doctype'];
	
	# 论坛帖子数据，一页显示，不分页。
	$post = array(
		'tid'=>0,
		'isfirst'=>1,
		'uid'=>$uid,
		'create_date'=>$time,
		'userip'=>$longip,
		'message'=>$message,
		'doctype'=>$doctype,
	);
	
	// hook model_thread_create_start.php
	
	$pid = post__create($post, $gid);
	if($pid === FALSE) return FALSE;
	
	// 创建主题
	$thread = array (
		'fid'=>$fid,
		'subject'=>$subject,
		'uid'=>$uid,
		'create_date'=>$time,
		'last_date'=>$time,
		'firstpid'=>$pid,
		'lastpid'=>$pid,
		'userip'=>$longip,
	);
	
	// hook model_thread__create_before.php
	
	$tid = thread__create($thread);
	if($tid === FALSE) {
		post__delete($pid);
		return FALSE;
	}
	// 板块总数+1, 用户发帖+1
	
	// 更新统计数据
	$uid AND user__update($uid, array('threads+'=>1));
	forum__update($fid, array('threads+'=>1, 'todaythreads+'=>1));
	
	// 关联
	post__update($pid, array('tid'=>$tid), $tid);

	// 我参与的发帖
	$uid AND mythread_create($uid, $tid);
	
	// 关联附件
	attach_assoc_post($pid);
	
	// 全站发帖数
	runtime_set('threads+', 1);
	runtime_set('todaythreads+', 1);
	
	// 更新板块信息。
	forum_list_cache_delete();
	// 主题列表缓存版本递增（使首页/版块首屏缓存失效）
	thread_list_cache_bump();
	
	// hook model_thread_create_end.php
	
	return $tid;
}

// 不要在大循环里调用此函数！比较耗费资源。
function thread_update($tid, $arr) {
	global $conf;
	$thread = thread__read($tid);
	
	// hook model_thread_update_start.php
	
	if(isset($arr['subject']) && $arr['subject'] != $thread['subject']) {
		$thread['top'] > 0 AND thread_top_cache_delete();
	}
	
	// 更改 fid, 移动主题，相关资源也需要更新
	if(isset($arr['fid']) && $arr['fid'] != $thread['fid']) {
		forum__update($arr['fid'], array('threads+'=>1));
		forum__update($thread['fid'], array('threads-'=>1));
		thread_top_update_by_tid($tid, $arr['fid']);
	}
	
	if(!$arr) return TRUE;
	
	$r = thread__update($tid, $arr);
	
	// 主题被修改（标题/置顶/板块等），首屏缓存失效
	thread_list_cache_bump();
	
	// hook model_thread_update_end.php
	return $r;
}

// views + 1
// 默认走「延迟批量累加」：把增量写入缓存，由 Cron（或累计阈值）异步落库，
// 避免每次阅读都在热路径上执行一次 UPDATE。可通过 $conf['update_views_delay']=0 关闭延迟、恢复实时写。
function thread_inc_views($tid, $n = 1) {
	// hook model_thread_inc_views_start.php
	global $conf, $db;
	if(empty($conf['update_views_on'])) return TRUE;
	$tid = intval($tid);
	$n = intval($n);
	if($tid <= 0 || $n == 0) return TRUE;

	// 关闭延迟：实时写库（旧行为）
	if(isset($conf['update_views_delay']) && !$conf['update_views_delay']) {
		return thread_inc_views_db($tid, $n);
	}

	// 延迟模式：走通用延迟计数（阈值即时落库，Cron 兜底）
	if(function_exists('queue_counter_add')) {
		return queue_counter_add('thread_views', $tid, $n);
	}
	// 退款：无通用助手时退回实时写
	return thread_inc_views_db($tid, $n);
	// hook model_thread_inc_views_end.php
}

// 单次实时写库（延迟关闭时使用）
function thread_inc_views_db($tid, $n = 1) {
	global $conf, $db;
	$tablepre = $db->tablepre;
	$tid = intval($tid);
	$n = intval($n);
	$sqladd = !in_array($conf['cache']['type'], array('mysql', 'pdo_mysql')) ? '' : ' LOW_PRIORITY';
	return db_exec("UPDATE$sqladd `{$tablepre}thread` SET views=views+$n WHERE tid='$tid'");
}

// queue_counter_add('thread_views', ...) 的落库回调
function queue_counter_flush_thread_views($tid, $delta) {
	return thread_inc_views_db(intval($tid), intval($delta));
}

// 将延迟累计的 views 落库（Cron 调用）
function thread_views_flush($views = NULL) {
	if($views === NULL) {
		if(function_exists('queue_counter_flush')) {
			return queue_counter_flush('thread_views');
		}
		$views = cache_get('thread_views_pending');
	}
	if(empty($views) || !is_array($views)) return 0;
	$n = 0;
	foreach($views as $tid=>$delta) {
		$delta = intval($delta);
		$tid = intval($tid);
		if($tid > 0 && $delta != 0) {
			thread_inc_views_db($tid, $delta);
			$n++;
		}
	}
	return $n;
}

function thread_read($tid) {
	// hook model_thread_read_start.php
	$thread = thread__read($tid);
	thread_format($thread);
	// hook model_thread_read_end.php
	return $thread;
}

// 从缓存中读取，避免重复从数据库取数据，主要用来前端显示，可能有延迟。重要业务逻辑不要调用此函数，数据可能不准确，因为并没有清理缓存，针对 request 生命周期有效。
function thread_read_cache($tid) {
	// hook model_thread_read_cache_start.php
	static $cache = array(); // 用静态变量只能在当前 request 生命周期缓存，要跨进程，可以再加一层缓存： memcached/xcache/apc/
	if(isset($cache[$tid])) return $cache[$tid];
	$cache[$tid] = thread_read($tid);
	// hook model_thread_read_cache_end.php
	return $cache[$tid];
}

// 删除主题
function thread_delete($tid) {
	global $conf;
	$thread = thread__read($tid);
	if(empty($thread)) return TRUE;
	$fid = $thread['fid'];
	$uid = $thread['uid'];
	
	// hook model_thread_delete_start.php
	
	// 删除所有回帖，同时更新 posts 统计数
	$n = post_delete_by_tid($tid);
	
	// 删除我的主题
	$uid AND mythread_delete($uid, $tid);
	
	// 清除相关缓存
	forum_list_cache_delete();
	thread_list_cache_bump();
	
	$r = thread__delete($tid);
	if($r === FALSE) return FALSE;
	
	// 更新统计
	forum__update($fid, array('threads-'=>1));
	user__update($uid, array('threads-'=>1));
	
	// 全站统计
	runtime_set('threads-', 1);
	
	// hook model_thread_delete_end.php
	
	return $r;
}

function thread_find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20) {
	// hook model_thread_find_start.php
	$threadlist = thread__find($cond, $orderby, $page, $pagesize);
	if($threadlist) {
		// 批量预载作者，消除 thread_format 中的 N+1 查询
		if(function_exists('user_read_cache_bulk')) {
			$bulk_uids = array();
			foreach($threadlist as $t) {
				!empty($t['uid']) AND $bulk_uids[] = $t['uid'];
				!empty($t['lastuid']) AND $bulk_uids[] = $t['lastuid'];
			}
			$bulk_uids AND user_read_cache_bulk($bulk_uids);
		}
		foreach ($threadlist as &$thread) thread_format($thread);
	}
	// hook model_thread_find_end.php
	return $threadlist;
}

// $order: tid/lastpid
// 按照: 发帖时间/最后回复时间 倒序，不包含置顶帖
function thread__find_by_fid($fid, $page = 1, $pagesize = 20, $order = 'lastpid') {
	global $conf, $forumlist, $runtime;
	$forum = $fid ? $forumlist[$fid] : array();
	$threads = empty($forum) ? $runtime['threads'] : $forum['threads'];
	
	// hook model__thread_find_by_fid_start.php
	
	$cond = array();
	$fid AND $cond['fid'] = $fid;
	
	$desc = TRUE;
	$limitpage = 50000; // 如果需要防止 CC 攻击，可以调整为 5000
	if($page > 100) {
		$totalpage = ceil($threads / $pagesize);
		$halfpage = ceil($totalpage / 2);
		if($halfpage > $limitpage && $page < ($totalpage - $limitpage)) {
			$page = $limitpage;
		}
		if($page > $halfpage) {
			$page = max(1, $totalpage - $page + 1) ;
			$threadlist = thread_find($cond, array($order=>1), $page, $pagesize);
			$threadlist = array_reverse($threadlist, TRUE);
			$desc = FALSE;
		}
	}
	if($desc) {
		$orderby = array($order=>-1);
		$threadlist = thread_find($cond, $orderby, $page, $pagesize);
	}
	
	// hook model__thread_find_by_fid_end.php
	
	return $threadlist;
}

// ------------> 主题列表首屏缓存（版本号失效，避免逐条失效的复杂度）
// 任何写操作（发主题/删主题/改主题/回帖）都会递增版本号，从而让旧缓存整体失效。
function thread_list_cache_version() {
	$v = cache_get('thread_list_ver');
	if($v === NULL || $v === FALSE) {
		$v = 1;
		cache_set('thread_list_ver', $v, 86400);
	}
	return intval($v);
}

function thread_list_cache_bump() {
	$v = thread_list_cache_version() + 1;
	cache_set('thread_list_ver', $v, 86400);
	return $v;
}

// $order: tid/lastpid
// 按照: 发帖时间/最后回复时间 倒序，包含置顶帖
function thread_find_by_fid($fid, $page = 1, $pagesize = 20, $order = 'lastpid') {
	global $conf, $forumlist, $runtime;

	// hook model_thread_find_by_fid_start.php
	
	// 缓存前 N 页（$conf['cache_thread_list_pages'] 为最大页数），仅在配置开启时
	$max_cache_pages = max(0, intval($conf['cache_thread_list_pages']));
	$cacheable = $max_cache_pages > 0 && $page >= 1 && $page <= $max_cache_pages && $order == $conf['order_default'];
	if($cacheable) {
		// 注意：cache 表 k 列 char(32)，且 cachepre='bbs_' 占 4 字符，故原始键须 <= 28；
		// 这里用短键 tlf{fid}_{order前3}_{pagesize}_{page}_{ver}
		$ver = thread_list_cache_version();
		$ck = "tlf{$fid}_".substr($order, 0, 3)."_{$pagesize}_{$page}_{$ver}";
		$cached = cache_get($ck);
		if($cached !== NULL && $cached !== FALSE) {
			// 取出后重算相对时间显示，避免缓存内的时间文案过时
			foreach($cached as &$t) {
				if(isset($t['create_date'])) $t['create_date_fmt'] = humandate($t['create_date']);
				if(isset($t['last_date']) && $t['last_date'] != $t['create_date']) {
					$t['last_date_fmt'] = humandate($t['last_date']);
				}
			}
			unset($t);
			// hook model_thread_find_by_fid_end.php
			return $cached;
		}
	}

	$threadlist = thread__find_by_fid($fid, $page, $pagesize, $order);

	// hook model_thread_find_by_fid_middle.php
	
	// 查找置顶帖
	if($order == $conf['order_default'] && $page == 1) {
		$toplist3 = thread_top_find(0);
		$toplist1 = $fid ? thread_top_find($fid) : array();
		$threadlist = $toplist3 + $toplist1 + $threadlist;
	}
	
	if($cacheable && !empty($threadlist)) {
		// 缓存前剥离敏感字段，且剥离后不再包含可变时间格式（时间在取出时重算）
		$cache_data = array();
		foreach($threadlist as $k=>$t) {
			$cache_data[$k] = thread_safe_info($t);
		}
		// 页码越大越冷，TTL 逐页递减（首页 60s，其余最少 15s），兼顾命中与新鲜度
		$ttl = max(15, 60 - ($page - 1) * 10);
		cache_set($ck, $cache_data, $ttl);
	}
	
	// hook model_thread_find_by_fid_end.php
	return $threadlist;
}

// 从多个版块获取列表数据（首页/广场信息流；前 N 页走版本号缓存）
function thread_find_by_fids($fids, $page = 1, $pagesize = 20, $order = 'lastpid', $threads = FALSE) {
	global $conf;
	
	// hook model_thread_find_by_fids_start.php
	
	$max_cache_pages = isset($conf['cache_thread_list_pages']) ? max(0, intval($conf['cache_thread_list_pages'])) : 0;
	$cacheable = $max_cache_pages > 0 && $page >= 1 && $page <= $max_cache_pages && $order == $conf['order_default'];
	$threadlist = NULL;
	if($cacheable) {
		$scope = is_array($fids) ? implode(',', $fids) : (string)$fids;
		$ck = 'tlfh'.substr(md5($scope), 0, 8).'p'.intval($pagesize).'_'.intval($page).'_'.thread_list_cache_version();
		$cached = cache_get($ck);
		if($cached !== NULL && $cached !== FALSE) {
			foreach($cached as &$t) {
				if(isset($t['create_date'])) $t['create_date_fmt'] = humandate($t['create_date']);
				if(isset($t['last_date']) && $t['last_date'] != $t['create_date']) {
					$t['last_date_fmt'] = humandate($t['last_date']);
				}
			}
			unset($t);
			$threadlist = $cached;
		}
	}
	if($threadlist === NULL) {
		$threadlist = thread_find(array('fid'=>$fids), array($order=>-1), $page, $pagesize);
		if($cacheable && !empty($threadlist)) {
			$cache_data = array();
			foreach($threadlist as $k=>$t) {
				$cache_data[$k] = thread_safe_info($t);
			}
			$ttl = max(15, 60 - ($page - 1) * 10);
			cache_set($ck, $cache_data, $ttl);
		}
	}
	
	// hook model_thread_find_by_fids_end.php
	
	return $threadlist;
}

// 默认搜索标题
function thread_find_by_keyword($keyword) {
	// hook model_thread_find_by_keyword_start.php
	$threadlist = db_find('thread', array('subject'=>array('LIKE'=>$keyword)), array(), 1, 60);
	$threadlist = arrlist_multisort($threadlist, 'tid', FALSE); // 用 PHP 排序，mysql 排序消耗太大。
	if($threadlist) {
		foreach ($threadlist as &$thread) {
			thread_format($thread);
			$thread['subject'] = post_highlight_keyword($thread['subject'], $keyword);
		}
	}
	// hook model_thread_find_by_keyword_end.php
	return $threadlist;
}


function thread_format(&$thread) {
	
	global $conf, $forumlist;
	if(empty($thread)) return;
	
	// hook model_thread_format_start.php
	
	$thread['create_date_fmt'] = humandate($thread['create_date']);
	$thread['last_date_fmt'] = humandate($thread['last_date']);
	
	$user = user_read_cache($thread['uid']);
	$thread['username'] = $user['username'];
	$thread['user_avatar_url'] = $user['avatar_url'];
	$thread['user'] = $user;
	
	$forum = isset($forumlist[$thread['fid']]) ? $forumlist[$thread['fid']] : array('name'=>'');
	$thread['forumname'] = $forum['name'];
	
	if($thread['last_date'] == $thread['create_date']) {
		//$thread['last_date'] = 0;
		$thread['last_date_fmt'] = '';
		$thread['lastuid'] = 0;
		$thread['lastusername'] = '';
	} else {
		$lastuser = $thread['lastuid'] ? user_read_cache($thread['lastuid']) : array();
		$thread['lastusername'] = $thread['lastuid'] ? $lastuser['username'] : lang('guest');
	}
	
	$thread['url'] = "thread-$thread[tid].htm";
	$thread['user_url'] = "user-$thread[uid]".($thread['uid'] ? '' : "-$thread[firstpid]").".htm";
	
	$thread['top_class'] = $thread['top'] ? 'top_'.$thread['top'] : '';

	$thread['pages'] = ceil($thread['posts'] / $conf['postlist_pagesize']);
		
	// hook model_thread_format_end.php
}

function thread_format_last_date(&$thread) {
	// hook model_thread_format_last_date_start.php
	if($thread['last_date'] != $thread['create_date']) {
		$thread['last_date_fmt'] = humandate($thread['last_date']);
	} else {
		$thread['create_date_fmt'] = humandate($thread['create_date']);
	}
	// hook model_thread_format_last_date_end.php
}

function thread_count($cond = array()) {
	// hook model_thread_count_start.php
	$n = db_count('thread', $cond);
	// hook model_thread_count_end.php
	return $n;
}

function thread_maxid() {
	// hook model_thread_maxid_start.php
	$n = db_maxid('thread', 'tid');
	// hook model_thread_maxid_end.php
	return $n;
}

function thread_safe_info($thread) {
	// hook model_thread_safe_info_start.php
	unset($thread['userip']);
	if(!empty($thread['user'])) {
		$thread['user'] = user_safe_info($thread['user']);
	}
	// hook model_thread_safe_info_end.php
	return $thread;
}

function thread_get_level($n, $levelarr) {
	// hook model_thread_get_level_start.php
	foreach($levelarr as $k=>$level) {
		if($n <= $level) return $k;
	}
	// hook model_thread_get_level_end.php
	return $k;
}


// 对 $threadlist 权限过滤
function thread_list_access_filter(&$threadlist, $gid) {
	global $conf, $forumlist;
	if(empty($threadlist)) return;
	
	// hook model_thread_list_access_filter_start.php
	
	foreach($threadlist as $tid=>$thread) {
		if(empty($forumlist[$thread['fid']]['accesson'])) continue;
		if($thread['top'] > 0) continue;
		if(!forum_access_user($thread['fid'], $gid, 'allowread')) {
			unset($threadlist[$tid]);
		}
	}
	// hook model_thread_list_access_filter_end.php
}

function thread_find_by_tids($tids, $order = array()) {
	// hook model_thread_find_by_tids_start.php
	//$start = ($page - 1) * $pagesize;
	//$tids = array_slice($tids, $start, $pagesize);
	if(!$tids) return array();
	$threadlist = db_find('thread', array('tid'=>$tids), $order, 1, 1000, 'tid');
	if($threadlist) {
		if(function_exists('user_read_cache_bulk')) {
			$bulk_uids = array();
			foreach($threadlist as $t) {
				!empty($t['uid']) AND $bulk_uids[] = $t['uid'];
				!empty($t['lastuid']) AND $bulk_uids[] = $t['lastuid'];
			}
			$bulk_uids AND user_read_cache_bulk($bulk_uids);
		}
		foreach($threadlist as &$thread) thread_format($thread);
	}
	// hook model_thread_find_by_tids_end.php
	return $threadlist;
}

// 查找 lastpid
function thread_find_lastpid($tid) {
	$arr = db_find_one("post", array('tid'=>$tid), array('pid'=>-1), array('pid'));
	$lastpid = empty($arr) ? 0 : $arr['pid'];
	return $lastpid;
}

// 更新最后的 uid pid
function thread_update_last($tid) {
	$lastpid = thread_find_lastpid($tid);
	if(empty($lastpid)) return;
	
	$lastpost = post__read($lastpid);
	if(empty($lastpost)) return;
	
	$r = thread__update($tid, array('lastpid'=>$lastpid, 'lastuid'=>$lastpost['uid'], 'last_date'=>$lastpost['create_date']));

	return $r;
}

// hook model_thread_end.php

?>