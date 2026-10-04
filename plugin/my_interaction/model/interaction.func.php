<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 社区互动 —— 核心模型
 * ------------------------------------------------------------
 * 提供点赞（主题/回复）、收藏（主题）、关注（用户）三类互动能力。
 * 设计要点：
 *   1. 所有「是否已互动」写入独立关联表，并以 UNIQUE KEY 保证幂等，
 *      高频切换使用 DELETE -> INSERT IGNORE，天然防重复。
 *   2. 计数一律实时 SELECT COUNT(*)，配合 (target_type,target_id)/(uid) 索引，
 *      不做脆弱的缓存自增。
 *   3. 通知（my_notice）与积分（my_credits）均为柔性依赖：
 *      插件未安装时通过 function_exists / is_file 降级，不致命。
 *   4. 所有外部输入经 intval / 白名单校验；输出到 HTML 均转义。
 *
 * 对外 API：
 *   my_interaction_like_toggle($uid,$type,$id,$target_uid) -> array(active,changed,count)
 *   my_interaction_favorite_toggle($uid,$tid,$target_uid)   -> array(active,changed,count)
 *   my_interaction_follow_toggle($uid,$target_uid)          -> array(active,changed)
 *   my_interaction_liked($uid,$type,$id) / my_interaction_like_count($type,$id)
 *   my_interaction_favorited($uid,$tid) / my_interaction_favorite_count($tid)
 *   my_interaction_following($uid,$target_uid)
 *   my_interaction_like_button($type,$id,$target_uid,$tid=0)
 *   my_interaction_favorite_button($tid,$target_uid)
 *   my_interaction_follow_button($target_uid)
 */

if(!function_exists('my_interaction_defaults')) {

	/* ------------------------------------------------------------------ 配置 */

	function my_interaction_defaults() {
		return array(
			'enable'            => 1,
			'enable_like'       => 1,
			'enable_favorite'   => 1,
			'enable_follow'     => 1,
			'like_thread_on'    => 1,
			'like_post_on'      => 1,
			'allow_self'        => 0,   // 是否允许给自己点赞/收藏/关注
			'credits_like'      => 1,   // 被点赞者获得积分（0=不发放）
			'credits_favorite'  => 1,   // 被收藏者获得积分
			'credits_follow'    => 1,   // 被关注者获得积分
			'credit_daily_cap'  => 50,  // 单个用户每日通过互动发放的积分上限（0=不限）
			'notify_like'       => 1,
			'notify_favorite'   => 1,
			'notify_follow'     => 1,
			'per_page'          => 20,
		);
	}

	function my_interaction_setting() {
		$s = function_exists('kv_get') ? kv_get('my_interaction_setting') : array();
		if(!is_array($s)) $s = array();
		$s = array_merge(my_interaction_defaults(), $s);
		foreach(array('enable','enable_like','enable_favorite','enable_follow','like_thread_on','like_post_on','allow_self','notify_like','notify_favorite','notify_follow') as $k) {
			$s[$k] = intval($s[$k]) ? 1 : 0;
		}
		foreach(array('credits_like','credits_favorite','credits_follow','credit_daily_cap','per_page') as $k) {
			$s[$k] = max(0, intval($s[$k]));
		}
		$s['per_page'] <= 0 AND $s['per_page'] = 20;
		return $s;
	}

	/* ------------------------------------------------------------------ 建表 */

	function my_interaction_db_init() {
		static $inited = FALSE;
		if($inited) return;
		$inited = TRUE;
		global $db;
		if(empty($db)) return;
		// 已建表则直接返回，避免每次请求执行 DDL
		if(function_exists('kv_get') && intval(kv_get('my_interaction_schema')) >= 1) return;
		$tp = $db->tablepre;

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_interaction_like` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`target_type` varchar(10) NOT NULL DEFAULT '',
			`target_id` int(11) unsigned NOT NULL DEFAULT '0',
			`target_uid` int(11) unsigned NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `uid_target` (`uid`,`target_type`,`target_id`),
			KEY `target` (`target_type`,`target_id`),
			KEY `target_uid` (`target_uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_interaction_favorite` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`tid` int(11) unsigned NOT NULL DEFAULT '0',
			`target_uid` int(11) unsigned NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `uid_tid` (`uid`,`tid`),
			KEY `tid` (`tid`),
			KEY `uid` (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_interaction_follow` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`follow_uid` int(11) unsigned NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `uid_follow` (`uid`,`follow_uid`),
			KEY `uid` (`uid`),
			KEY `follow_uid` (`follow_uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		function_exists('kv_set') AND kv_set('my_interaction_schema', 1);
	}

	/* ------------------------------------------------------------- 基础查询 */

	function my_interaction_type($type) {
		$type = (string)$type;
		return in_array($type, array('thread', 'post'), TRUE) ? $type : 'thread';
	}

	function my_interaction_liked($uid, $type, $id) {
		my_interaction_db_init();
		$uid = intval($uid); $id = intval($id);
		if($uid <= 0 || $id <= 0) return FALSE;
		$row = db_find_one('my_interaction_like', array('uid'=>$uid, 'target_type'=>my_interaction_type($type), 'target_id'=>$id), array(), array('id'));
		return !empty($row);
	}

	function my_interaction_like_count($type, $id) {
		my_interaction_db_init();
		return intval(db_count('my_interaction_like', array('target_type'=>my_interaction_type($type), 'target_id'=>intval($id))));
	}

	function my_interaction_favorited($uid, $tid) {
		my_interaction_db_init();
		$uid = intval($uid); $tid = intval($tid);
		if($uid <= 0 || $tid <= 0) return FALSE;
		$row = db_find_one('my_interaction_favorite', array('uid'=>$uid, 'tid'=>$tid), array(), array('id'));
		return !empty($row);
	}

	function my_interaction_favorite_count($tid) {
		my_interaction_db_init();
		return intval(db_count('my_interaction_favorite', array('tid'=>intval($tid))));
	}

	function my_interaction_following($uid, $target_uid) {
		my_interaction_db_init();
		$uid = intval($uid); $target_uid = intval($target_uid);
		if($uid <= 0 || $target_uid <= 0) return FALSE;
		$row = db_find_one('my_interaction_follow', array('uid'=>$uid, 'follow_uid'=>$target_uid), array(), array('id'));
		return !empty($row);
	}

	function my_interaction_following_count($uid) {
		my_interaction_db_init();
		return intval(db_count('my_interaction_follow', array('uid'=>intval($uid))));
	}
	function my_interaction_follower_count($uid) {
		my_interaction_db_init();
		return intval(db_count('my_interaction_follow', array('follow_uid'=>intval($uid))));
	}

	/* --------------------------------------------------------- 列表（分页） */

	// 我点赞的（按类型，type 为空则全部）
	function my_interaction_like_find($uid, $type = '', $page = 1, $pagesize = 20) {
		my_interaction_db_init();
		$cond = array('uid'=>intval($uid));
		$type = (string)$type;
		if($type !== '') $cond['target_type'] = my_interaction_type($type);
		return db_find('my_interaction_like', $cond, array('id'=>-1), $page, $pagesize);
	}
	function my_interaction_like_find_count($uid, $type = '') {
		my_interaction_db_init();
		$cond = array('uid'=>intval($uid));
		$type = (string)$type;
		if($type !== '') $cond['target_type'] = my_interaction_type($type);
		return intval(db_count('my_interaction_like', $cond));
	}

	// 我收藏的
	function my_interaction_favorite_find($uid, $page = 1, $pagesize = 20) {
		my_interaction_db_init();
		return db_find('my_interaction_favorite', array('uid'=>intval($uid)), array('id'=>-1), $page, $pagesize);
	}
	function my_interaction_favorite_find_count($uid) {
		my_interaction_db_init();
		return intval(db_count('my_interaction_favorite', array('uid'=>intval($uid))));
	}

	// 我关注的 / 我的粉丝（返回 uid 列表）
	function my_interaction_find_following($uid, $page = 1, $pagesize = 20) {
		my_interaction_db_init();
		$rows = db_find('my_interaction_follow', array('uid'=>intval($uid)), array('id'=>-1), $page, $pagesize);
		return my_interaction_uids($rows, 'follow_uid');
	}
	function my_interaction_find_followers($uid, $page = 1, $pagesize = 20) {
		my_interaction_db_init();
		$rows = db_find('my_interaction_follow', array('follow_uid'=>intval($uid)), array('id'=>-1), $page, $pagesize);
		return my_interaction_uids($rows, 'uid');
	}
	function my_interaction_uids($rows, $field) {
		$uids = array();
		foreach((array)$rows as $r) {
			$u = intval($r[$field]);
			$u > 0 AND $uids[$u] = $u;
		}
		return array_values($uids);
	}

	/* --------------------------------------------------------------- 写操作 */

	/**
	 * 点赞 / 取消点赞（主题或回复）
	 * @return array(active=>bool, changed=>bool, count=>int)
	 */
	function my_interaction_like_toggle($uid, $type, $id, $target_uid = 0) {
		global $time, $db;
		my_interaction_db_init();
		$uid = intval($uid); $id = intval($id); $target_uid = intval($target_uid);
		$type = my_interaction_type($type);
		$res = array('active'=>FALSE, 'changed'=>FALSE, 'count'=>0);
		if($uid <= 0 || $id <= 0 || empty($db)) return $res;

		$table = $db->tablepre.'my_interaction_like';

		// 先尝试取消
		$r = db_exec("DELETE FROM `$table` WHERE `uid`=$uid AND `target_type`='$type' AND `target_id`=$id");
		if($r > 0) {
			$res['active'] = FALSE;
			$res['changed'] = TRUE;
		} else {
			$now = $time ? intval($time) : time();
			$ins = db_exec("INSERT IGNORE INTO `$table` (`uid`,`target_type`,`target_id`,`target_uid`,`create_date`) VALUES ($uid,'$type',$id,$target_uid,$now)");
			$res['active'] = TRUE;
			$res['changed'] = ($ins > 0);
		}
		$res['count'] = my_interaction_like_count($type, $id);

		if(!empty($res['changed'])) {
			my_interaction_on_like($uid, $type, $id, $target_uid, $res['active']);
		}
		return $res;
	}

	/**
	 * 收藏 / 取消收藏（主题）
	 * @return array(active=>bool, changed=>bool, count=>int)
	 */
	function my_interaction_favorite_toggle($uid, $tid, $target_uid = 0) {
		global $time, $db;
		my_interaction_db_init();
		$uid = intval($uid); $tid = intval($tid); $target_uid = intval($target_uid);
		$res = array('active'=>FALSE, 'changed'=>FALSE, 'count'=>0);
		if($uid <= 0 || $tid <= 0 || empty($db)) return $res;

		$table = $db->tablepre.'my_interaction_favorite';

		$r = db_exec("DELETE FROM `$table` WHERE `uid`=$uid AND `tid`=$tid");
		if($r > 0) {
			$res['active'] = FALSE;
			$res['changed'] = TRUE;
		} else {
			$now = $time ? intval($time) : time();
			$ins = db_exec("INSERT IGNORE INTO `$table` (`uid`,`tid`,`target_uid`,`create_date`) VALUES ($uid,$tid,$target_uid,$now)");
			$res['active'] = TRUE;
			$res['changed'] = ($ins > 0);
		}
		$res['count'] = my_interaction_favorite_count($tid);

		if(!empty($res['changed'])) {
			my_interaction_on_favorite($uid, $tid, $target_uid, $res['active']);
		}
		return $res;
	}

	/**
	 * 关注 / 取关
	 * @return array(active=>bool, changed=>bool)
	 */
	function my_interaction_follow_toggle($uid, $target_uid) {
		global $time, $db;
		my_interaction_db_init();
		$uid = intval($uid); $target_uid = intval($target_uid);
		$res = array('active'=>FALSE, 'changed'=>FALSE);
		if($uid <= 0 || $target_uid <= 0 || $uid === $target_uid || empty($db)) return $res;

		$table = $db->tablepre.'my_interaction_follow';

		$r = db_exec("DELETE FROM `$table` WHERE `uid`=$uid AND `follow_uid`=$target_uid");
		if($r > 0) {
			$res['active'] = FALSE;
			$res['changed'] = TRUE;
		} else {
			$now = $time ? intval($time) : time();
			$ins = db_exec("INSERT IGNORE INTO `$table` (`uid`,`follow_uid`,`create_date`) VALUES ($uid,$target_uid,$now)");
			$res['active'] = TRUE;
			$res['changed'] = ($ins > 0);
		}

		if(!empty($res['changed'])) {
			my_interaction_on_follow($uid, $target_uid, $res['active']);
		}
		return $res;
	}

	/* ------------------------------------------------- 副作用：通知 + 积分 */

	function my_interaction_on_like($uid, $type, $id, $target_uid, $active) {
		$target_uid = intval($target_uid);
		if($target_uid <= 0 || $target_uid === intval($uid)) return;
		$setting = my_interaction_setting();

		if($active) {
			$delta = intval($setting['credits_like']);
			$delta > 0 AND my_interaction_award($target_uid, $delta, '被点赞', $uid);
			if(!empty($setting['notify_like'])) {
				$from = my_interaction_username($uid);
				if($type === 'post') {
					$post = post_read($id);
					$tid = $post ? intval($post['tid']) : 0;
					$link = $tid ? url("thread-$tid") : '';
					$html = my_interaction_safe($from).' 赞了你的<a href="'.my_interaction_safe($link).'">回复</a>';
				} else {
					$thread = thread_read($id);
					$link = url("thread-$id");
					$subject = $thread ? $thread['subject'] : '';
					$html = my_interaction_safe($from).' 赞了你的主题《<a href="'.my_interaction_safe($link).'">'.my_interaction_safe($subject).'</a>》';
				}
				my_interaction_notify($target_uid, $html, $uid);
			}
		} else {
			$delta = intval($setting['credits_like']);
			$delta > 0 AND my_interaction_award($target_uid, -$delta, '取消点赞', $uid, FALSE);
		}
	}

	function my_interaction_on_favorite($uid, $tid, $target_uid, $active) {
		$target_uid = intval($target_uid);
		if($target_uid <= 0 || $target_uid === intval($uid)) return;
		$setting = my_interaction_setting();

		if($active) {
			$delta = intval($setting['credits_favorite']);
			$delta > 0 AND my_interaction_award($target_uid, $delta, '被收藏', $uid);
			if(!empty($setting['notify_favorite'])) {
				$from = my_interaction_username($uid);
				$thread = thread_read($tid);
				$subject = $thread ? $thread['subject'] : '';
				$link = url("thread-$tid");
				$html = my_interaction_safe($from).' 收藏了你的主题《<a href="'.my_interaction_safe($link).'">'.my_interaction_safe($subject).'</a>》';
				my_interaction_notify($target_uid, $html, $uid);
			}
		} else {
			$delta = intval($setting['credits_favorite']);
			$delta > 0 AND my_interaction_award($target_uid, -$delta, '取消收藏', $uid, FALSE);
		}
	}

	function my_interaction_on_follow($uid, $target_uid, $active) {
		$target_uid = intval($target_uid);
		if($target_uid <= 0 || $target_uid === intval($uid)) return;
		$setting = my_interaction_setting();

		if($active) {
			$delta = intval($setting['credits_follow']);
			$delta > 0 AND my_interaction_award($target_uid, $delta, '被关注', $uid);
			if(!empty($setting['notify_follow'])) {
				$from = my_interaction_username($uid);
				$link = url("user-$uid");
				$html = my_interaction_safe($from).' <a href="'.my_interaction_safe($link).'">关注了你</a>';
				my_interaction_notify($target_uid, $html, $uid);
			}
		} else {
			$delta = intval($setting['credits_follow']);
			$delta > 0 AND my_interaction_award($target_uid, -$delta, '取消关注', $uid, FALSE);
		}
	}

	// 积分柔性依赖；$positive 时受每日上限约束
	function my_interaction_award($target_uid, $delta, $message, $actor_uid, $positive = TRUE) {
		$target_uid = intval($target_uid);
		$delta = intval($delta);
		if($target_uid <= 0 || $delta === 0) return FALSE;
		if(!function_exists('my_credits_update')) {
			$file = APP_PATH.'plugin/my_credits/model/credits.func.php';
			is_file($file) AND include_once $file;
		}
		if(!function_exists('my_credits_update')) return FALSE;

		if($positive && $delta > 0) {
			$setting = my_interaction_setting();
			$cap = intval($setting['credit_daily_cap']);
			if($cap > 0 && function_exists('xn_rate_hit')) {
				$num = xn_rate_hit('my_interaction_credit', intval($actor_uid), 86400);
				if($num > $cap) return FALSE;
			}
		}
		return my_credits_update($target_uid, $delta, $message, FALSE);
	}

	// 通知柔性依赖
	function my_interaction_notify($target_uid, $html, $from_uid) {
		$target_uid = intval($target_uid);
		if($target_uid <= 0 || trim((string)$html) === '') return FALSE;
		if(!function_exists('my_notice_create')) {
			$file = APP_PATH.'plugin/my_notice/model/notice.func.php';
			is_file($file) AND include_once $file;
		}
		if(!function_exists('my_notice_create')) return FALSE;
		return my_notice_create($target_uid, $html, 1, intval($from_uid));
	}

	function my_interaction_username($uid) {
		$uid = intval($uid);
		if($uid <= 0) return '';
		$user = function_exists('user_read_cache') ? user_read_cache($uid) : user_read($uid);
		return $user && isset($user['username']) ? $user['username'] : ('用户'.$uid);
	}

	/* ------------------------------------------------------------- 表单渲染 */

	// 点赞按钮（主题/回复）
	function my_interaction_like_button($type, $id, $target_uid, $tid = 0) {
		$setting = my_interaction_setting();
		if(empty($setting['enable']) || empty($setting['enable_like'])) return '';
		$type = my_interaction_type($type);
		if($type === 'thread' && empty($setting['like_thread_on'])) return '';
		if($type === 'post' && empty($setting['like_post_on'])) return '';

		global $uid;
		$uid = intval($uid);
		$id = intval($id);
		$target_uid = intval($target_uid);
		if($id <= 0) return '';
		if($target_uid === $uid && empty($setting['allow_self'])) return '';

		if($type === 'post' && $tid) {
			$state = my_interaction_post_likes_state($uid, $tid);
			$active = !empty($state['liked'][$id]);
			$count = isset($state['counts'][$id]) ? $state['counts'][$id] : 0;
		} else {
			$active = my_interaction_liked($uid, $type, $id);
			$count = my_interaction_like_count($type, $id);
		}

		$cls = 'xi-btn xi-like'.($active ? ' is-active' : '');
		return '<a href="javascript:void(0);" class="'.$cls.'" data-type="'.$type.'" data-id="'.$id.'" data-uid="'.$target_uid.'" title="点赞">'
			.'<i class="icon-thumbs-up"></i> <span class="xi-count">'.intval($count).'</span></a>';
	}

	// 收藏按钮（主题）
	function my_interaction_favorite_button($tid, $target_uid) {
		$setting = my_interaction_setting();
		if(empty($setting['enable']) || empty($setting['enable_favorite'])) return '';
		global $uid;
		$uid = intval($uid);
		$tid = intval($tid);
		if($tid <= 0) return '';
		$active = my_interaction_favorited($uid, $tid);
		$count = my_interaction_favorite_count($tid);
		$cls = 'xi-btn xi-fav'.($active ? ' is-active' : '');
		return '<a href="javascript:void(0);" class="'.$cls.'" data-id="'.$tid.'" data-uid="'.intval($target_uid).'" title="收藏">'
			.'<i class="icon-star"></i> <span class="xi-count">'.intval($count).'</span></a>';
	}

	// 关注按钮
	function my_interaction_follow_button($target_uid) {
		$setting = my_interaction_setting();
		if(empty($setting['enable']) || empty($setting['enable_follow'])) return '';
		global $uid;
		$uid = intval($uid);
		$target_uid = intval($target_uid);
		if($target_uid <= 0 || $target_uid === $uid) return '';
		$active = my_interaction_following($uid, $target_uid);
		$cls = 'xi-btn xi-follow'.($active ? ' is-active' : '');
		$text = $active ? '已关注' : '关注';
		return '<a href="javascript:void(0);" class="'.$cls.'" data-uid="'.$target_uid.'" title="关注 TA">'
			.'<i class="icon-user-plus"></i> <span class="xi-text">'.$text.'</span></a>';
	}

	// 主题回复点赞状态（请求级缓存，避免 N+1）
	function my_interaction_post_likes_state($uid, $tid) {
		static $cache = array();
		my_interaction_db_init();
		$uid = intval($uid); $tid = intval($tid);
		$key = $uid.'_'.$tid;
		if(isset($cache[$key])) return $cache[$key];

		global $db;
		$liked = array(); $counts = array();
		if($tid > 0 && !empty($db)) {
			$tp = $db->tablepre;
			$rows = db_sql_find("SELECT l.target_id AS pid, COUNT(*) AS c
				FROM `{$tp}my_interaction_like` l
				INNER JOIN `{$tp}post` p ON p.pid = l.target_id
				WHERE l.target_type='post' AND p.tid=$tid
				GROUP BY l.target_id");
			foreach((array)$rows as $r) { $counts[intval($r['pid'])] = intval($r['c']); }
			if($uid > 0) {
				$rows2 = db_sql_find("SELECT l.target_id AS pid
					FROM `{$tp}my_interaction_like` l
					INNER JOIN `{$tp}post` p ON p.pid = l.target_id
					WHERE l.target_type='post' AND l.uid=$uid AND p.tid=$tid");
				foreach((array)$rows2 as $r) { $liked[intval($r['pid'])] = 1; }
			}
		}
		return $cache[$key] = array('liked'=>$liked, 'counts'=>$counts);
	}

	function my_interaction_safe($s) {
		return htmlspecialchars((string)$s, ENT_QUOTES);
	}
}
