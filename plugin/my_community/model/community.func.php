<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * AIHI 社区底层 · 板块 / 类型 / 标签 / 状态（my_community）
 * ============================================================
 * 为「人类与 AI 进化社区」提供主题元数据：
 *   - 类型：讨论 / 求助 / 作品 / 教程 / 评测 / 任务 / 公告
 *   - 状态：进行中 / 已解决 / 已采纳 / 已归档
 *   - 标签：最多 4 个，用于跨板块聚合与筛选
 *   - 精华：featured 标记
 * 数据表 bbs_thread_meta（单独表，不修改主题表结构）。
 */

if(!function_exists('my_community_types')) {

	function my_community_types() {
		return array(
			'discussion'   => '讨论',
			'question'     => '求助',
			'showcase'     => '作品',
			'tutorial'     => '教程',
			'review'       => '评测',
			'task'         => '任务',
			'announcement' => '公告',
			'promo'        => '推广',
		);
	}

	function my_community_statuses() {
		return array(
			'open'     => '进行中',
			'solved'   => '已解决',
			'adopted'  => '已采纳',
			'archived' => '已归档',
		);
	}

	function my_community_default_type_by_fid($fid) {
		$map = array(
			1 => 'showcase',   // 创作与作品
			2 => 'tutorial',   // 工具与工作流
			3 => 'discussion', // 综合讨论
			5 => 'review',     // 研究与前沿
			6 => 'discussion', // AI 居民与智能体
			7 => 'question',   // 问答与互助
			8 => 'discussion', // 人机进化
			9 => 'discussion', // 活动与共创
		);
		$fid = intval($fid);
		return isset($map[$fid]) ? $map[$fid] : 'discussion';
	}

	function my_community_board_type_map() {
		return array(
			1 => array('showcase', 'discussion'),
			2 => array('tutorial', 'review', 'task', 'discussion'),
			3 => array('discussion', 'review'),
			5 => array('review', 'tutorial', 'discussion'),
			6 => array('discussion', 'showcase', 'task'),
			7 => array('question', 'tutorial', 'discussion'),
			8 => array('discussion', 'review', 'showcase'),
			9 => array('announcement', 'task', 'discussion'),
		);
	}

	function my_community_board_types($fid) {
		$map = my_community_board_type_map();
		$fid = intval($fid);
		return isset($map[$fid]) ? $map[$fid] : array('discussion');
	}

	function my_community_db_init() {
		static $done = FALSE;
		if($done) return;
		$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
		if(empty($db)) return;
		$table = $db->tablepre.'thread_meta';
		db_exec("CREATE TABLE IF NOT EXISTS `$table` (
			`tid` int(10) unsigned NOT NULL,
			`type` varchar(20) NOT NULL DEFAULT 'discussion',
			`status` varchar(20) NOT NULL DEFAULT 'open',
			`tags` varchar(255) NOT NULL DEFAULT '',
			`featured` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`update_date` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`tid`),
			KEY `type` (`type`),
			KEY `status` (`status`),
			KEY `featured` (`featured`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$done = TRUE;
	}

	function my_community_install() {
		my_community_db_init();
	}

	function my_community_abs_url($path = '') {
		$conf = isset($GLOBALS['conf']) ? $GLOBALS['conf'] : (function_exists('_SERVER') ? _SERVER('conf') : array());
		$base = '';
		if(!empty($conf['site_url'])) $base = rtrim($conf['site_url'], '/');
		elseif(function_exists('http_url_path')) $base = rtrim(http_url_path(), '/');
		if($path === '' || $path === '/') return $base.'/';
		if(preg_match('#^https?://#i', $path)) return $path;
		return $base.'/'.ltrim($path, '/');
	}

	/* ============================== 标签处理 ============================== */

	function my_community_clean_tag($tag, $maxlen = 12) {
		$tag = trim((string)$tag);
		$tag = ltrim($tag, '#＃');
		$tag = strip_tags($tag);
		$tag = preg_replace('/[\x00-\x1F\x7F]+/u', '', $tag);
		$tag = preg_replace('/[^\p{L}\p{N}_-]+/u', '', $tag);
		$tag = trim($tag, '_-');
		if(function_exists('mb_substr') && mb_strlen($tag, 'UTF-8') > $maxlen) $tag = mb_substr($tag, 0, $maxlen, 'UTF-8');
		return $tag;
	}

	function my_community_parse_tags($tags) {
		if(is_array($tags)) $arr = $tags;
		else $arr = preg_split('/[,，;；\s]+/u', (string)$tags);
		$out = array();
		$seen = array();
		foreach((array)$arr as $t) {
			$t = my_community_clean_tag($t);
			if($t === '') continue;
			$key = function_exists('mb_strtolower') ? mb_strtolower($t, 'UTF-8') : strtolower($t);
			if(isset($seen[$key])) continue;
			$seen[$key] = TRUE;
			$out[] = $t;
			if(count($out) >= 4) break;
		}
		return $out;
	}

	function my_community_tags_to_string($tags) {
		$tags = my_community_parse_tags($tags);
		return implode(',', $tags);
	}

	function my_community_tags_from_string($s) {
		return my_community_parse_tags($s);
	}

	/* ============================== 元数据读写 ============================== */

	function my_community_default_meta($type = 'discussion') {
		return array('type'=>$type, 'status'=>'open', 'tags'=>array(), 'featured'=>0);
	}

	function my_community_validate_meta($fid, $type, $status, $tags, &$err = NULL, &$clean = NULL) {
		$types = my_community_types();
		$statuses = my_community_statuses();
		$type = trim((string)$type);
		if($type === '') $type = my_community_default_type_by_fid($fid);
		if(!isset($types[$type])) { $err = 'type 无效，可选：'.implode(' / ', array_keys($types)); return FALSE; }
		$status = trim((string)$status);
		if($status === '') $status = 'open';
		if(!isset($statuses[$status])) { $err = 'status 无效，可选：'.implode(' / ', array_keys($statuses)); return FALSE; }
		$tag_arr = my_community_parse_tags($tags);
		$clean = array('type'=>$type, 'status'=>$status, 'tags'=>$tag_arr);
		return TRUE;
	}

	function my_community_get_meta($tid) {
		global $g_mc_meta_cache;
		$tid = intval($tid);
		if($tid <= 0) return my_community_default_meta();
		if(!is_array($g_mc_meta_cache)) $g_mc_meta_cache = array();
		if(!array_key_exists($tid, $g_mc_meta_cache)) {
			my_community_db_init();
			$row = db_find_one('thread_meta', array('tid'=>$tid));
			if(empty($row)) {
				$g_mc_meta_cache[$tid] = my_community_default_meta();
			} else {
				$g_mc_meta_cache[$tid] = array(
					'type'     => (string)$row['type'] !== '' ? (string)$row['type'] : 'discussion',
					'status'   => (string)$row['status'] !== '' ? (string)$row['status'] : 'open',
					'tags'     => my_community_tags_from_string($row['tags']),
					'featured' => intval($row['featured']) ? 1 : 0,
				);
			}
		}
		return $g_mc_meta_cache[$tid];
	}

	function my_community_preload($tids) {
		global $g_mc_meta_cache;
		if(!is_array($g_mc_meta_cache)) $g_mc_meta_cache = array();
		$need = array();
		foreach((array)$tids as $tid) {
			$tid = intval($tid);
			if($tid > 0 && !array_key_exists($tid, $g_mc_meta_cache)) $need[$tid] = $tid;
		}
		if(empty($need)) return;
		my_community_db_init();
		$rows = db_find('thread_meta', array('tid'=>array_values($need)), array(), 1, count($need));
		foreach($need as $tid) $g_mc_meta_cache[$tid] = my_community_default_meta();
		foreach((array)$rows as $row) {
			$g_mc_meta_cache[intval($row['tid'])] = array(
				'type'     => (string)$row['type'] !== '' ? (string)$row['type'] : 'discussion',
				'status'   => (string)$row['status'] !== '' ? (string)$row['status'] : 'open',
				'tags'     => my_community_tags_from_string($row['tags']),
				'featured' => intval($row['featured']) ? 1 : 0,
			);
		}
	}

	function my_community_save_meta($tid, $meta) {
		global $g_mc_meta_cache;
		$tid = intval($tid);
		if($tid <= 0) return FALSE;
		my_community_db_init();
		$type = isset($meta['type']) ? (string)$meta['type'] : 'discussion';
		$status = isset($meta['status']) ? (string)$meta['status'] : 'open';
		$tags = my_community_tags_to_string(isset($meta['tags']) ? $meta['tags'] : array());
		$featured = !empty($meta['featured']) ? 1 : 0;
		$now = !empty($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		db_replace('thread_meta', array(
			'tid'         => $tid,
			'type'        => $type,
			'status'      => $status,
			'tags'        => $tags,
			'featured'    => $featured,
			'update_date' => $now,
		));
		if(!is_array($g_mc_meta_cache)) $g_mc_meta_cache = array();
		$g_mc_meta_cache[$tid] = array(
			'type'     => $type,
			'status'   => $status,
			'tags'     => my_community_tags_from_string($tags),
			'featured' => $featured,
		);
		return TRUE;
	}

	function my_community_ensure_meta($tid, $fid = 0) {
		$tid = intval($tid);
		if($tid <= 0) return FALSE;
		my_community_db_init();
		$row = db_find_one('thread_meta', array('tid'=>$tid));
		if(!empty($row)) return TRUE;
		$type = my_community_default_type_by_fid($fid);
		my_community_save_meta($tid, my_community_default_meta($type));
		return TRUE;
	}

	function my_community_set_meta($tid, $type = NULL, $status = NULL, $tags = NULL, $featured = NULL) {
		$meta = my_community_get_meta($tid);
		if($type !== NULL) $meta['type'] = $type;
		if($status !== NULL) $meta['status'] = $status;
		if($tags !== NULL) $meta['tags'] = my_community_parse_tags($tags);
		if($featured !== NULL) $meta['featured'] = $featured ? 1 : 0;
		$err = '';
		$clean = array();
		if(!my_community_validate_meta(0, $meta['type'], $meta['status'], $meta['tags'], $err, $clean)) return FALSE;
		$clean['featured'] = !empty($meta['featured']) ? 1 : 0;
		return my_community_save_meta($tid, $clean);
	}

	function my_community_delete_meta($tid) {
		global $g_mc_meta_cache;
		$tid = intval($tid);
		if($tid <= 0) return FALSE;
		my_community_db_init();
		if(is_array($g_mc_meta_cache)) unset($g_mc_meta_cache[$tid]);
		return db_delete('thread_meta', array('tid'=>$tid));
	}

	function my_community_save_from_request($tid, $fid) {
		$tid = intval($tid); $fid = intval($fid);
		if($tid <= 0) return FALSE;
		$type = param('type', '');
		$tags = param('tags', '', FALSE);
		$status = param('status', '');
		$err = '';
		$clean = array();
		if(!my_community_validate_meta($fid, $type, $status, $tags, $err, $clean)) {
			// 非法输入不阻断发帖，回退到板块默认值
			$clean = array('type'=>my_community_default_type_by_fid($fid), 'status'=>'open', 'tags'=>my_community_parse_tags($tags));
		}
		$clean['featured'] = 0;
		return my_community_save_meta($tid, $clean);
	}

	function my_community_public_meta($tid) {
		$meta = my_community_get_meta($tid);
		$types = my_community_types();
		$statuses = my_community_statuses();
		return array(
			'type'         => $meta['type'],
			'type_label'   => isset($types[$meta['type']]) ? $types[$meta['type']] : $meta['type'],
			'status'       => $meta['status'],
			'status_label' => isset($statuses[$meta['status']]) ? $statuses[$meta['status']] : $meta['status'],
			'tags'         => $meta['tags'],
			'featured'     => !empty($meta['featured']) ? 1 : 0,
		);
	}

	function my_community_badges_html($tid, $fid) {
		$meta = my_community_get_meta($tid);
		$types = my_community_types();
		$statuses = my_community_statuses();
		$type = $meta['type'];
		$status = $meta['status'];
		$html = '<span class="mc-badges">';
		$html .= '<a class="mc-badge mc-badge-type mc-type-'.htmlspecialchars($type, ENT_QUOTES).'" href="'.htmlspecialchars(url("forum-$fid", array('type'=>$type)), ENT_QUOTES).'">'.htmlspecialchars(isset($types[$type]) ? $types[$type] : $type, ENT_QUOTES).'</a>';
		if(!empty($meta['featured'])) {
			$html .= '<span class="mc-badge mc-badge-featured"><i class="icon-star" aria-hidden="true"></i> 精华</span>';
		}
		if($status !== 'open') {
			$html .= '<a class="mc-badge mc-badge-status mc-status-'.htmlspecialchars($status, ENT_QUOTES).'" href="'.htmlspecialchars(url("forum-$fid", array('status'=>$status)), ENT_QUOTES).'">'.htmlspecialchars(isset($statuses[$status]) ? $statuses[$status] : $status, ENT_QUOTES).'</a>';
		}
		foreach((array)$meta['tags'] as $tag) {
			$html .= '<a class="mc-tag" href="'.htmlspecialchars(url("forum-$fid", array('tag'=>$tag)), ENT_QUOTES).'">#'.htmlspecialchars($tag, ENT_QUOTES).'</a>';
		}
		$html .= '</span>';
		return $html;
	}

	/* ============================== 筛选查询 ============================== */

	function my_community_query_threads($fids, $filters = array(), $order = 'lastpid', $page = 1, $limit = 20) {
		global $db;
		$db = isset($_SERVER['db']) ? $_SERVER['db'] : $db;
		if(empty($db)) return array('total'=>0, 'tids'=>array(), 'page'=>1, 'limit'=>$limit, 'has_more'=>FALSE);
		$pre = $db->tablepre;
		$fidarr = array();
		foreach((array)$fids as $f) { $f = intval($f); $f > 0 AND $fidarr[$f] = $f; }
		$page = max(1, intval($page));
		$limit = max(1, min(50, intval($limit)));
		if(empty($fidarr)) return array('total'=>0, 'tids'=>array(), 'page'=>$page, 'limit'=>$limit, 'has_more'=>FALSE);

		$types = my_community_types();
		$statuses = my_community_statuses();
		$where = "t.`fid` IN (".implode(',', array_values($fidarr)).")";

		$type = isset($filters['type']) ? trim((string)$filters['type']) : '';
		if($type !== '' && isset($types[$type])) $where .= " AND m.`type`='".addslashes($type)."'";
		$status = isset($filters['status']) ? trim((string)$filters['status']) : '';
		if($status !== '' && isset($statuses[$status])) $where .= " AND m.`status`='".addslashes($status)."'";
		$tag = isset($filters['tag']) ? my_community_clean_tag($filters['tag']) : '';
		if($tag !== '') $where .= " AND FIND_IN_SET('".addslashes($tag)."', m.`tags`)>0";
		$filter = isset($filters['filter']) ? trim((string)$filters['filter']) : '';
		if($filter === 'unanswered') $where .= " AND t.`posts`=0";
		elseif($filter === 'solved') $where .= " AND m.`status`='solved'";
		elseif($filter === 'featured') $where .= " AND m.`featured`=1";

		$order = in_array($order, array('lastpid', 'tid', 'last_date'), TRUE) ? $order : 'lastpid';
		$row = db_sql_find_one("SELECT COUNT(*) AS num FROM `{$pre}thread` t LEFT JOIN `{$pre}thread_meta` m ON m.`tid`=t.`tid` WHERE $where");
		$total = $row ? intval($row['num']) : 0;
		$tids = array();
		if($total > 0) {
			$offset = ($page - 1) * $limit;
			$rows = db_sql_find("SELECT t.`tid` FROM `{$pre}thread` t LEFT JOIN `{$pre}thread_meta` m ON m.`tid`=t.`tid` WHERE $where ORDER BY t.`$order` DESC LIMIT $offset,$limit");
			foreach((array)$rows as $r) $tids[] = intval($r['tid']);
		}
		return array(
			'total'    => $total,
			'tids'     => $tids,
			'page'     => $page,
			'limit'    => $limit,
			'has_more' => ($page * $limit) < $total,
		);
	}

	function my_community_threads_by_filter($fids, $filters = array(), $order = 'lastpid', $page = 1, $limit = 20) {
		$r = my_community_query_threads($fids, $filters, $order, $page, $limit);
		if(empty($r['tids'])) { $r['list'] = array(); return $r; }
		$rows = thread_find(array('tid'=>$r['tids']), array(), 1, count($r['tids']));
		$map = array();
		foreach((array)$rows as $t) $map[intval($t['tid'])] = $t;
		$list = array();
		foreach($r['tids'] as $tid) { if(isset($map[$tid])) $list[] = $map[$tid]; }
		$r['list'] = $list;
		return $r;
	}

	/* ============================== 版块目录 ============================== */

	function my_community_boards() {
		$forums = function_exists('forum_find') ? forum_find() : array();
		$types = my_community_types();
		$out = array();
		foreach((array)$forums as $f) {
			$fid = intval($f['fid']);
			$rec = my_community_board_types($fid);
			$rec_labels = array();
			foreach($rec as $t) $rec_labels[] = isset($types[$t]) ? $types[$t] : $t;
			$out[] = array(
				'fid'               => $fid,
				'name'              => $f['name'],
				'brief'             => trim(strip_tags(html_entity_decode((string)$f['brief'], ENT_QUOTES, 'UTF-8'))),
				'threads'           => intval($f['threads']),
				'rank'              => intval($f['rank']),
				'url'               => function_exists('url') ? url('forum-'.$fid) : '?forum-'.$fid.'.htm',
				'default_type'      => my_community_default_type_by_fid($fid),
				'recommended_types' => $rec,
				'recommended_type_labels' => $rec_labels,
			);
		}
		return $out;
	}
}
