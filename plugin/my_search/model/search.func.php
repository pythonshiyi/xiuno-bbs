<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 全站聚合搜索
 * ------------------------------------------------------------
 * 聚合：论坛主题（标题 + 首帖正文，按版块权限过滤）、AI 内容广场、
 *       原创音乐、用户；统一关键词清洗 / 高亮 / 摘要。
 */

if(!function_exists('my_search_clean_q')) {

	function my_search_clean_q($q) {
		$q = strip_tags((string)$q);
		$q = str_replace(array('%', '_', '\\'), '', $q);
		$q = trim(preg_replace('/\s+/u', ' ', $q));
		if(function_exists('mb_substr')) {
			$q = mb_substr($q, 0, 60, 'UTF-8');
		} else {
			$q = substr($q, 0, 60);
		}
		return $q;
	}

	function my_search_hl($text, $q) {
		$text = htmlspecialchars((string)$text, ENT_QUOTES);
		if($q === '') return $text;
		$hq = htmlspecialchars($q, ENT_QUOTES);
		if($hq === '') return $text;
		$out = preg_replace('/'.preg_quote($hq, '/').'/iu', '<mark>$0</mark>', $text);
		return $out === NULL ? $text : $out;
	}

	function my_search_snippet($text, $q, $len = 140) {
		$text = strip_tags((string)$text);
		$text = trim(preg_replace('/\s+/u', ' ', $text));
		if($text === '') return '';
		if(function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $len) {
			$text = mb_substr($text, 0, $len, 'UTF-8').'…';
		}
		return my_search_hl($text, $q);
	}

	// 论坛主题：标题 + 首帖内容，权限过滤；支持社区类型/状态/标签筛选
	function my_search_threads($q, $gid, $limit = 300, $filters = array()) {
		global $db, $forumlist;
		if(empty($db)) return array();
		$tp = $db->tablepre;
		$like = addslashes($q);
		$limit = max(1, min(500, intval($limit)));
		$extra_sql = '';
		$type = isset($filters['type']) ? trim((string)$filters['type']) : '';
		if($type !== '' && function_exists('my_community_types') && isset(my_community_types()[$type])) $extra_sql .= " AND m.`type`='".addslashes($type)."'";
		$status = isset($filters['status']) ? trim((string)$filters['status']) : '';
		if($status !== '' && function_exists('my_community_statuses') && isset(my_community_statuses()[$status])) $extra_sql .= " AND m.`status`='".addslashes($status)."'";
		$tag = isset($filters['tag']) ? trim((string)$filters['tag']) : '';
		if($tag !== '' && function_exists('my_community_clean_tag')) {
			$tag = my_community_clean_tag($tag);
			if($tag !== '') $extra_sql .= " AND FIND_IN_SET('".addslashes($tag)."', m.`tags`)>0";
		}
		if(!empty($filters['unanswered'])) $extra_sql .= " AND t.`posts`=0";
		$rows = db_sql_find("SELECT t.tid,t.fid,t.uid,t.subject,t.create_date,t.last_date,t.posts,t.views,t.top,p.message AS first_message,m.type AS mc_type,m.status AS mc_status,m.tags AS mc_tags,m.featured AS mc_featured
			FROM `{$tp}thread` t
			LEFT JOIN `{$tp}post` p ON p.tid=t.tid AND p.isfirst=1
			LEFT JOIN `{$tp}thread_meta` m ON m.tid=t.tid
			WHERE (t.subject LIKE '%{$like}%' OR p.message LIKE '%{$like}%') {$extra_sql}
			ORDER BY t.last_date DESC LIMIT {$limit}");
		$rows = is_array($rows) ? $rows : array();
		$out = array();
		$uids = array();
		foreach($rows as $r) {
			$fid = intval($r['fid']);
			if(!forum_access_user($fid, $gid, 'allowread')) continue;
			$uids[] = intval($r['uid']);
			$out[] = $r;
		}
		$users = $uids && function_exists('user_read_cache_bulk') ? user_read_cache_bulk(array_values(array_unique($uids))) : array();
		foreach($out as &$r) {
			$u = (isset($users[intval($r['uid'])]) && is_array($users[intval($r['uid'])])) ? $users[intval($r['uid'])] : array();
			$f = (isset($forumlist[intval($r['fid'])]) && is_array($forumlist[intval($r['fid'])])) ? $forumlist[intval($r['fid'])] : array();
			$r['username']   = isset($u['username']) ? $u['username'] : '访客';
			$r['forum_name'] = isset($f['name']) ? $f['name'] : '';
			$r['title_hl']   = my_search_hl($r['subject'], $q);
			$r['snippet']    = my_search_snippet(isset($r['first_message']) ? $r['first_message'] : $r['subject'], $q, 150);
			$r['url']        = url('thread-'.intval($r['tid']));
			$r['mc_tags']    = !empty($r['mc_tags']) ? array_values(array_filter(explode(',', $r['mc_tags']))) : array();
			unset($r['first_message']);
		}
		unset($r);
		return $out;
	}

	// AI 内容广场（公开条目）
	function my_search_plaza($q, $limit = 300) {
		global $db;
		if(empty($db) || !function_exists('my_ai_hub_db_init')) return array();
		my_ai_hub_db_init();
		$tp = $db->tablepre;
		$like = addslashes($q);
		$limit = max(1, min(500, intval($limit)));
		$rows = db_sql_find("SELECT * FROM `{$tp}my_ai_hub_item`
			WHERE is_public=1 AND (title LIKE '%{$like}%' OR summary LIKE '%{$like}%' OR tags LIKE '%{$like}%' OR body_md LIKE '%{$like}%')
			ORDER BY update_date DESC LIMIT {$limit}");
		$rows = is_array($rows) ? $rows : array();
		$uids = array();
		foreach($rows as $r) { $uids[] = intval($r['uid']); }
		$users = $uids && function_exists('user_read_cache_bulk') ? user_read_cache_bulk(array_values(array_unique($uids))) : array();
		$out = array();
		foreach($rows as $r) {
			if(function_exists('my_ai_hub_row_decode')) $r = my_ai_hub_row_decode($r);
			$uid = intval($r['uid']);
			$u = isset($users[$uid]) ? $users[$uid] : array();
			$tm = function_exists('my_ai_hub_type_meta') ? my_ai_hub_type_meta($r['type']) : array('name'=>$r['type'], 'icon'=>'icon-file-text-o');
			$r['username']  = isset($u['username']) ? $u['username'] : '用户#'.$uid;
			$r['type_name'] = isset($tm['name']) ? $tm['name'] : $r['type'];
			$r['type_icon'] = isset($tm['icon']) ? $tm['icon'] : 'icon-file-text-o';
			$r['title_hl']  = my_search_hl($r['title'], $q);
			$src = $r['summary'] !== '' ? $r['summary'] : preg_replace('/[#*`>\[\]()!\-_]+/', ' ', (string)$r['body_md']);
			$r['snippet']   = my_search_snippet($src, $q, 140);
			$r['url']       = url('plaza-view-'.intval($r['id']));
			unset($r['body_md']);
			$out[] = $r;
		}
		return $out;
	}

	// 原创音乐
	function my_search_music($q, $limit = 300) {
		if(!function_exists('my_music_search')) return array();
		$limit = max(1, min(500, intval($limit)));
		$rows = my_music_search($q, '', 1, $limit, 'new', TRUE);
		$rows = is_array($rows) ? $rows : array();
		$uids = array();
		foreach($rows as $r) { $uids[] = intval($r['uid']); }
		$users = $uids && function_exists('user_read_cache_bulk') ? user_read_cache_bulk(array_values(array_unique($uids))) : array();
		$out = array();
		foreach($rows as $r) {
			$uid = intval($r['uid']);
			$u = isset($users[$uid]) ? $users[$uid] : array();
			$pm = function_exists('my_music_platform_meta') ? my_music_platform_meta($r['platform']) : array('name'=>$r['platform'], 'icon'=>'icon-music', 'color'=>'#6366f1');
			$r['username']      = isset($u['username']) ? $u['username'] : '用户#'.$uid;
			$r['platform_name'] = isset($pm['name']) ? $pm['name'] : $r['platform'];
			$r['platform_icon'] = isset($pm['icon']) ? $pm['icon'] : 'icon-music';
			$r['platform_color']= isset($pm['color']) ? $pm['color'] : '#6366f1';
			$label = $r['title'].($r['artist'] !== '' ? ' - '.$r['artist'] : '');
			$r['title_hl']      = my_search_hl($label, $q);
			$r['snippet']       = my_search_snippet($r['summary'] !== '' ? $r['summary'] : $label, $q, 120);
			$r['url']           = url('music-view-'.intval($r['id']));
			$out[] = $r;
		}
		return $out;
	}

	// 用户
	function my_search_users($q, $limit = 100) {
		global $db, $grouplist;
		if(empty($db)) return array();
		$tp = $db->tablepre;
		$like = addslashes($q);
		$limit = max(1, min(200, intval($limit)));
		$rows = db_sql_find("SELECT uid,username,gid FROM `{$tp}user` WHERE username LIKE '%{$like}%' ORDER BY uid ASC LIMIT {$limit}");
		$rows = is_array($rows) ? $rows : array();
		$uids = array();
		foreach($rows as $r) $uids[] = intval($r['uid']);
		$users = $uids && function_exists('user_read_cache_bulk') ? user_read_cache_bulk(array_values(array_unique($uids))) : array();
		$out = array();
		foreach($rows as $r) {
			$uid = intval($r['uid']);
			$u = isset($users[$uid]) ? $users[$uid] : array();
			$gid = intval($r['gid']);
			$r['username']  = isset($u['username']) ? $u['username'] : $r['username'];
			$r['avatar_url']= isset($u['avatar_url']) ? $u['avatar_url'] : (isset($GLOBALS['conf']['view_url']) ? $GLOBALS['conf']['view_url'].'img/avatar.png' : 'view/img/avatar.png');
			$r['group_name']= (isset($grouplist[$gid]['name'])) ? $grouplist[$gid]['name'] : '';
			$r['name_hl']   = my_search_hl($r['username'], $q);
			$r['url']       = url('user-'.$uid);
			$out[] = $r;
		}
		return $out;
	}

	// 聚合执行：返回各类型 total 及按 type/page 切片后的结果
	function my_search_run($q, $type = 'all', $gid = 0, $page = 1, $pagesize = 20, $thread_filters = array()) {
		$q = my_search_clean_q($q);
		$type = in_array($type, array('all', 'thread', 'plaza', 'music', 'user'), TRUE) ? $type : 'all';
		$page = max(1, intval($page));
		$pagesize = max(1, min(50, intval($pagesize)));
		$res = array(
			'q' => $q, 'type' => $type, 'page' => $page, 'pagesize' => $pagesize,
			'counts' => array('thread'=>0,'plaza'=>0,'music'=>0,'user'=>0),
			'groups' => array(), 'total' => 0, 'items' => array(),
		);
		if($q === '') return $res;

		$threads = my_search_threads($q, intval($gid), 500, $thread_filters);
		$plaza   = my_search_plaza($q, 500);
		$music   = my_search_music($q, 500);
		$users   = my_search_users($q, 100);

		$res['counts'] = array(
			'thread' => count($threads),
			'plaza'  => count($plaza),
			'music'  => count($music),
			'user'   => count($users),
		);

		if($type === 'all') {
			// 每个分类展示前 5 条，并给出总数
			$res['groups']['thread'] = array('name'=>'话题','icon'=>'icon-comment','total'=>count($threads),'items'=>array_slice($threads, 0, 5));
			$res['groups']['plaza']  = array('name'=>'广场','icon'=>'icon-globe','total'=>count($plaza),'items'=>array_slice($plaza, 0, 5));
			$res['groups']['music']  = array('name'=>'音乐','icon'=>'icon-headphones','total'=>count($music),'items'=>array_slice($music, 0, 5));
			$res['groups']['user']   = array('name'=>'用户','icon'=>'icon-user','total'=>count($users),'items'=>array_slice($users, 0, 5));
			$res['total'] = count($threads) + count($plaza) + count($music) + count($users);
		} else {
			$map = array('thread'=>$threads, 'plaza'=>$plaza, 'music'=>$music, 'user'=>$users);
			$all = isset($map[$type]) ? $map[$type] : array();
			$res['total'] = count($all);
			$offset = ($page - 1) * $pagesize;
			$res['items'] = array_slice($all, $offset, $pagesize);
		}
		return $res;
	}
}
