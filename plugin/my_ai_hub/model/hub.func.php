<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * AI 内容广场 · 中枢（my_ai_hub）
 * ============================================================
 * 全站统一的「AI 内容产出展示与互动」底层，性质同 my_ai_core（AI 网关）——
 * 任何工具插件把产出内容推送到这里，即可获得统一的展示卡片、分类筛选、
 * 点赞/收藏/评论/浏览与热度排序；广场内容可再单独「发布到论坛」，二者互不冲突。
 *
 * 工具侧接入（参考 my_album_planner）：
 *   my_ai_hub_publish(array(
 *     'type'=>'album', 'ref_id'=>$id, 'uid'=>$uid,
 *     'title'=>'', 'summary'=>'', 'tags'=>array(),
 *     'body_md'=>'', // 展示正文（Markdown），广场负责渲染
 *     'source_url'=>url('album-view-'.$id), 'is_public'=>1,
 *   ));
 *   my_ai_hub_unpublish('album', $id); // 删除作品时同步
 *
 * 读者侧能力：
 *   my_ai_hub_read / read_by_ref / list / count / hot / featured
 *   my_ai_hub_action_bulk / like_toggle / fav_toggle / view_inc
 *   my_ai_hub_comment_add / list / count
 *   my_ai_hub_render_body
 */

if(!function_exists('my_ai_hub_defaults')) {

	/* ============================== 配置 ============================== */

	function my_ai_hub_defaults() {
		return array(
			'enable'            => 1,
			'per_page'          => 16,
			'comments_on'       => 1,
			'comments_need_login' => 1,
			'moderate_output'   => 1,
			'block_words'       => '',
			'hot_views'         => 1,
			'hot_likes'         => 8,
			'hot_favs'          => 10,
			'hot_comments'      => 12,
			'hot_window_days'   => 30,
			'credits_like'      => 1,
			'credits_fav'       => 2,
			'credits_comment'   => 0,
			'credits_daily_cap' => 50,   // 单用户每日可获得的广场互动积分上限（0=不限）
			'feature_reward'    => 20,   // 作品被设为「精选」时奖励创作者积分（0=不奖励；同一作品只奖励一次）
			'type_registry'     => '',   // 可选 JSON，覆盖/扩展类型
			'forum_fid'         => 0,    // 「发布到论坛」目标版块（0=关闭该功能）
			'pinned_ids'        => '',   // 运营置顶的 hub id 列表（逗号分隔）
		);
	}

	function my_ai_hub_setting() {
		$s = function_exists('kv_get') ? kv_get('my_ai_hub_setting') : array();
		if(!is_array($s)) $s = array();
		$s = array_merge(my_ai_hub_defaults(), $s);
		foreach(array('enable','comments_on','comments_need_login','moderate_output') as $k) {
			$s[$k] = intval($s[$k]) ? 1 : 0;
		}
		foreach(array('per_page','hot_views','hot_likes','hot_favs','hot_comments','hot_window_days','credits_like','credits_fav','credits_comment','credits_daily_cap','feature_reward','forum_fid') as $k) {
			$s[$k] = max(0, intval($s[$k]));
		}
		$s['per_page'] = max(4, min(60, $s['per_page']));
		return $s;
	}

	/* ============================== 类型 ============================== */

	function my_ai_hub_default_types() {
		return array(
			'album'   => array('name'=>'专辑企划',  'icon'=>'icon-headphones',   'color'=>'#7c3aed'),
			'song'    => array('name'=>'词曲作品',  'icon'=>'icon-music',        'color'=>'#4f46e5'),
			'lyrics'  => array('name'=>'歌词',      'icon'=>'icon-file-text-o',  'color'=>'#0ea5e9'),
			'prompts' => array('name'=>'提示词',    'icon'=>'icon-lightbulb-o',  'color'=>'#f59e0b'),
			'polish'  => array('name'=>'歌词润色',  'icon'=>'icon-magic',        'color'=>'#10b981'),
			'alchemy' => array('name'=>'灵感炼丹',  'icon'=>'icon-fire',         'color'=>'#ef4444'),
			'image'   => array('name'=>'图像',      'icon'=>'icon-picture-o',    'color'=>'#ec4899'),
			'text'    => array('name'=>'文本',      'icon'=>'icon-file-o',       'color'=>'#64748b'),
		);
	}

	function my_ai_hub_types() {
		$def = my_ai_hub_default_types();
		$s = my_ai_hub_setting();
		if(!empty($s['type_registry'])) {
			$j = xn_json_decode($s['type_registry']);
			if(is_array($j)) {
				foreach($j as $k => $v) {
					$k = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$k));
					if($k === '') continue;
					$def[$k] = array(
						'name'  => isset($v['name']) ? (string)$v['name'] : ucfirst($k),
						'icon'  => isset($v['icon']) ? (string)$v['icon'] : 'icon-file-o',
						'color' => isset($v['color']) ? (string)$v['color'] : '#64748b',
					);
				}
			}
		}
		return $def;
	}

	function my_ai_hub_type_meta($type) {
		$t = my_ai_hub_types();
		$type = (string)$type;
		return isset($t[$type]) ? $t[$type] : array('name'=>($type !== '' ? $type : '内容'), 'icon'=>'icon-file-o', 'color'=>'#64748b');
	}

	/* ============================== 建表 ============================== */

	function my_ai_hub_db_init() {
		static $done = FALSE;
		if($done) return;
		$done = TRUE;
		global $db;
		if(empty($db)) return;
		$hub_schema = intval(kv_get('my_ai_hub_schema'));
		if($hub_schema >= 3) return;
		$tp = $db->tablepre;

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_ai_hub_item` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`type` varchar(32) NOT NULL DEFAULT 'text',
			`ref_id` int(11) unsigned NOT NULL DEFAULT '0',
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`title` varchar(200) NOT NULL DEFAULT '',
			`summary` text NOT NULL,
			`cover` varchar(255) NOT NULL DEFAULT '',
			`tags` text NOT NULL,
			`body_md` mediumtext NOT NULL,
			`source_url` varchar(255) NOT NULL DEFAULT '',
			`payload` mediumtext NOT NULL,
			`is_public` tinyint(1) unsigned NOT NULL DEFAULT '1',
			`is_featured` tinyint(1) unsigned NOT NULL DEFAULT '0',
			`views` int(11) unsigned NOT NULL DEFAULT '0',
			`parent_id` int(11) unsigned NOT NULL DEFAULT '0',
			`root_id` int(11) unsigned NOT NULL DEFAULT '0',
			`fork_count` int(11) unsigned NOT NULL DEFAULT '0',
			`reuse_count` int(11) unsigned NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			`update_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `type_ref` (`type`,`ref_id`),
			KEY `uid_date` (`uid`,`create_date`),
			KEY `public_date` (`is_public`,`create_date`),
			KEY `type_date` (`type`,`create_date`),
			KEY `featured_date` (`is_featured`,`create_date`),
			KEY `parent_id` (`parent_id`),
			KEY `root_id` (`root_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_ai_hub_action` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`hubid` int(11) unsigned NOT NULL DEFAULT '0',
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`action` varchar(8) NOT NULL DEFAULT 'like',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `hub_uid_action` (`hubid`,`uid`,`action`),
			KEY `hub_action` (`hubid`,`action`),
			KEY `uid_date` (`uid`,`create_date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_ai_hub_comment` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`hubid` int(11) unsigned NOT NULL DEFAULT '0',
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`content` text NOT NULL,
			`status` tinyint(1) unsigned NOT NULL DEFAULT '1',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			KEY `hub_date` (`hubid`,`create_date`),
			KEY `uid_date` (`uid`,`create_date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		// v2：每日互动积分上限计数
		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_ai_hub_credit_day` (
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`date` int(11) unsigned NOT NULL DEFAULT '0',
			`amount` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`uid`,`date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		// v3：提示词派生树（parent_id / root_id / fork_count / reuse_count）
		foreach(array('parent_id'=>'int(11) unsigned NOT NULL DEFAULT 0', 'root_id'=>'int(11) unsigned NOT NULL DEFAULT 0', 'fork_count'=>'int(11) unsigned NOT NULL DEFAULT 0', 'reuse_count'=>'int(11) unsigned NOT NULL DEFAULT 0') as $col=>$ddl) {
			$has = db_sql_find("SHOW COLUMNS FROM `{$tp}my_ai_hub_item` LIKE '".$col."'");
			if(empty($has)) db_exec("ALTER TABLE `{$tp}my_ai_hub_item` ADD COLUMN `$col` $ddl");
		}
		kv_set('my_ai_hub_schema', 3);
	}

	/* ============================ 工具函数 ============================ */

	function my_ai_hub_clip($s, $len) {
		$s = trim((string)$s);
		$len = max(1, intval($len));
		return function_exists('mb_substr') ? mb_substr($s, 0, $len) : substr($s, 0, $len);
	}

	function my_ai_hub_now() {
		return isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
	}

	function my_ai_hub_norm_tags($tags) {
		$out = array();
		foreach((array)$tags as $t) {
			if(is_array($t)) continue;
			$t = my_ai_hub_clip($t, 24);
			if($t !== '') $out[] = $t;
			if(count($out) >= 12) break;
		}
		return array_values(array_unique($out));
	}

	function my_ai_hub_row_decode($row) {
		if(empty($row) || !is_array($row)) return $row;
		if(!is_array($row['tags'])) {
			$t = xn_json_decode(isset($row['tags']) ? $row['tags'] : '');
			$row['tags'] = is_array($t) ? $t : array();
		}
		if(!is_array($row['payload'])) {
			$p = xn_json_decode(isset($row['payload']) ? $row['payload'] : '');
			$row['payload'] = is_array($p) ? $p : array();
		}
		return $row;
	}

	function my_ai_hub_rows_decode($rows) {
		$out = array();
		foreach((array)$rows as $r) { $out[] = my_ai_hub_row_decode($r); }
		return $out;
	}

	/* ============================ 发布 / 删除 ============================ */

	// 工具侧推送内容（按 type+ref_id 幂等 upsert），返回 hub id
	function my_ai_hub_publish($data) {
		$setting = my_ai_hub_setting();
		if(empty($setting['enable'])) return FALSE;
		my_ai_hub_db_init();
		global $db;
		if(empty($db)) return FALSE;

		$type = isset($data['type']) ? preg_replace('/[^a-z0-9_]/', '', strtolower((string)$data['type'])) : 'text';
		$type === '' AND $type = 'text';
		$ref_id = intval(isset($data['ref_id']) ? $data['ref_id'] : 0);
		$uid = intval(isset($data['uid']) ? $data['uid'] : (isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0));
		if($uid <= 0 || $ref_id <= 0) return FALSE;

		$now = my_ai_hub_now();
		$title = my_ai_hub_clip(isset($data['title']) ? $data['title'] : '', 180);
		$arr = array(
			'type'        => $type,
			'ref_id'      => $ref_id,
			'uid'         => $uid,
			'title'       => ($title !== '' ? $title : '未命名内容'),
			'summary'     => my_ai_hub_clip(isset($data['summary']) ? $data['summary'] : '', 600),
			'cover'       => my_ai_hub_clip(isset($data['cover']) ? $data['cover'] : '', 255),
			'tags'        => xn_json_encode(my_ai_hub_norm_tags(isset($data['tags']) ? $data['tags'] : array())),
			'body_md'     => isset($data['body_md']) ? (string)$data['body_md'] : '',
			'source_url'  => my_ai_hub_clip(isset($data['source_url']) ? $data['source_url'] : '', 255),
			'payload'     => (isset($data['payload']) && is_array($data['payload'])) ? xn_json_encode($data['payload']) : (string)(isset($data['payload']) ? $data['payload'] : ''),
			'is_public'   => intval(!empty($data['is_public']) ? 1 : 0),
			'update_date' => $now,
		);

		$exist = my_ai_hub_read_by_ref($type, $ref_id);
		if($exist) {
			if(isset($data['is_featured'])) $arr['is_featured'] = intval($data['is_featured']) ? 1 : 0;
			db_update('my_ai_hub_item', array('id'=>intval($exist['id'])), $arr);
			return intval($exist['id']);
		}
		$arr['is_featured'] = intval(!empty($data['is_featured']) ? 1 : 0);
		$arr['views'] = 0;
		$arr['create_date'] = $now;
		return db_insert('my_ai_hub_item', $arr);
	}

	// 删除工具侧内容时同步移除广场条目（含互动/评论）
	function my_ai_hub_unpublish($type, $ref_id) {
		my_ai_hub_db_init();
		$row = my_ai_hub_read_by_ref($type, $ref_id);
		if(empty($row)) return TRUE;
		$id = intval($row['id']);
		db_delete('my_ai_hub_action', array('hubid'=>$id));
		db_delete('my_ai_hub_comment', array('hubid'=>$id));
		return db_delete('my_ai_hub_item', array('id'=>$id));
	}

	function my_ai_hub_remove($id) {
		my_ai_hub_db_init();
		$id = intval($id);
		db_delete('my_ai_hub_action', array('hubid'=>$id));
		db_delete('my_ai_hub_comment', array('hubid'=>$id));
		return db_delete('my_ai_hub_item', array('id'=>$id));
	}

	/* ============================== 读取 ============================== */

	function my_ai_hub_read($id) {
		my_ai_hub_db_init();
		$row = db_find_one('my_ai_hub_item', array('id'=>intval($id)));
		return $row ? my_ai_hub_row_decode($row) : $row;
	}

	function my_ai_hub_read_by_ref($type, $ref_id) {
		my_ai_hub_db_init();
		$row = db_find_one('my_ai_hub_item', array('type'=>(string)$type, 'ref_id'=>intval($ref_id)));
		return $row ? my_ai_hub_row_decode($row) : $row;
	}

	function my_ai_hub_list($cond = array(), $page = 1, $pagesize = 16, $order = 'new') {
		my_ai_hub_db_init();
		$page = max(1, intval($page));
		$pagesize = max(1, intval($pagesize));
		if($order == 'featured') $cond['is_featured'] = 1;
		$rows = db_find('my_ai_hub_item', $cond, array('id'=>-1), $page, $pagesize);
		return my_ai_hub_rows_decode($rows);
	}

	function my_ai_hub_count($cond = array()) {
		my_ai_hub_db_init();
		return intval(db_count('my_ai_hub_item', $cond));
	}

	/* ============================== 派生树（Prompt git） ============================== */

	function my_ai_hub_fork($id, $uid, $input = array()) {
		my_ai_hub_db_init();
		$id = intval($id); $uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'请先登录或使用已认证的 AI 居民令牌');
		$parent = my_ai_hub_read($id);
		if(empty($parent)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'原件不存在');
		if(empty($parent['is_public']) && intval($parent['uid']) !== $uid && !(function_exists('my_ai_ledger_is_admin') && my_ai_ledger_is_admin($uid))) {
			return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'该内容未公开，无法派生');
		}
		$now = my_ai_hub_now();
		$parent['payload'] = isset($parent['payload']) && is_array($parent['payload']) ? $parent['payload'] : array();
		$title = isset($input['title']) ? my_ai_hub_clip((string)$input['title'], 180) : '';
		if($title === '') $title = my_ai_hub_clip($parent['title'].'（派生）', 180);
		$body = isset($input['body_md']) ? (string)$input['body_md'] : (string)$parent['body_md'];
		$summary = isset($input['summary']) ? my_ai_hub_clip((string)$input['summary'], 600) : (string)$parent['summary'];
		$type = (string)$parent['type'];
		$maxref = intval(db_maxid('my_ai_hub_item', 'ref_id', array('type'=>$type)));
		$root = intval($parent['root_id']) > 0 ? intval($parent['root_id']) : intval($parent['id']);
		$row = array(
			'type'        => $type,
			'ref_id'      => $maxref + 1,
			'uid'         => $uid,
			'title'       => $title,
			'summary'     => $summary,
			'cover'       => (string)$parent['cover'],
			'tags'        => xn_json_encode(isset($input['tags']) && is_array($input['tags']) ? my_ai_hub_norm_tags($input['tags']) : (array)$parent['tags']),
			'body_md'     => $body,
			'source_url'  => (string)$parent['source_url'],
			'payload'     => xn_json_encode($parent['payload']),
			'is_public'   => 1,
			'is_featured' => 0,
			'views'       => 0,
			'parent_id'   => intval($parent['id']),
			'root_id'     => $root,
			'fork_count'  => 0,
			'reuse_count' => 0,
			'create_date' => $now,
			'update_date' => $now,
		);
		$newid = db_insert('my_ai_hub_item', $row);
		if(!$newid) return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'派生失败');
		if($type === 'prompts' && function_exists('my_ai_prompt_after_hub_fork')) {
			my_ai_prompt_after_hub_fork(intval($newid), $id, $uid, $input);
		}
		db_exec("UPDATE `".$_SERVER['db']->tablepre."my_ai_hub_item` SET `fork_count`=`fork_count`+1 WHERE `id`=$id");
		$item = my_ai_hub_read(intval($newid));
		return array('ok'=>TRUE, 'item'=>$item, 'parent_id'=>$id, 'root_id'=>$root, 'url'=>function_exists('url') ? url('plaza-view-'.intval($newid)) : '');
	}

	function my_ai_hub_lineage($id) {
		my_ai_hub_db_init();
		$id = intval($id);
		$chain = array();
		$guard = 0;
		while($id > 0 && $guard++ < 20) {
			$row = my_ai_hub_read($id);
			if(empty($row)) break;
			array_unshift($chain, $row);
			$id = intval($row['parent_id']);
		}
		return $chain;
	}

	function my_ai_hub_children($id, $limit = 20) {
		my_ai_hub_db_init();
		$rows = db_find('my_ai_hub_item', array('parent_id'=>intval($id), 'is_public'=>1), array('id'=>-1), 1, max(1, min(100, intval($limit))));
		return my_ai_hub_rows_decode($rows);
	}

	function my_ai_hub_tree($id) {
		my_ai_hub_db_init();
		$item = my_ai_hub_read(intval($id));
		if(empty($item)) return array();
		$lineage = my_ai_hub_lineage(intval($id));
		$root_id = intval($item['root_id']) > 0 ? intval($item['root_id']) : intval($item['id']);
		$rows = db_find('my_ai_hub_item', array('root_id'=>$root_id, 'is_public'=>1), array('id'=>1), 1, 200);
		if(empty($rows)) $rows = array($item);
		$rows = my_ai_hub_rows_decode($rows);
		$nodes = array();
		foreach($rows as $r) $nodes[intval($r['id'])] = $r;
		if(!isset($nodes[intval($item['id'])])) $nodes[intval($item['id'])] = $item;
		$children = array();
		foreach($nodes as $nid=>$n) {
			$pid = intval($n['parent_id']);
			if($pid > 0) $children[$pid][] = $nid;
		}
		$build = function($nid) use (&$build, &$nodes, &$children, &$depth) {
			if(!isset($nodes[$nid]) || $depth > 8) return NULL;
			$depth++;
			$out = array(
				'id'         => $nid,
				'title'      => $nodes[$nid]['title'],
				'uid'        => intval($nodes[$nid]['uid']),
				'parent_id'  => intval($nodes[$nid]['parent_id']),
				'fork_count' => intval($nodes[$nid]['fork_count']),
				'url'        => function_exists('url') ? url('plaza-view-'.$nid) : '',
				'children'   => array(),
			);
			foreach(isset($children[$nid]) ? $children[$nid] : array() as $cid) {
				$c = $build($cid);
				if($c) $out['children'][] = $c;
			}
			$depth--;
			return $out;
		};
		$depth = 0;
		$tree = $build(intval($item['id'])) ?: array('id'=>intval($item['id']), 'children'=>array());
		$root_tree = $build($root_id);
		return array(
			'item'    => $item,
			'lineage' => array_map(function($x){ return array('id'=>intval($x['id']), 'title'=>$x['title'], 'parent_id'=>intval($x['parent_id']), 'url'=>function_exists('url') ? url('plaza-view-'.intval($x['id'])) : ''); }, $lineage),
			'tree'    => $root_tree ?: $tree,
		);
	}

	function my_ai_hub_view_inc($id) {
		my_ai_hub_db_init();
		global $db;
		if(empty($db)) return;
		$id = intval($id);
		if($id <= 0) return;
		$tp = $db->tablepre;
		db_exec("UPDATE `{$tp}my_ai_hub_item` SET `views`=`views`+1 WHERE `id`=$id");
	}

	// 热度排序（候选→批量计数→加权→切片）
	function my_ai_hub_hot($cond = array(), $page = 1, $pagesize = 16) {
		my_ai_hub_db_init();
		$setting = my_ai_hub_setting();
		$page = max(1, intval($page));
		$pagesize = max(1, intval($pagesize));
		$cond['is_public'] = 1;
		$cand = my_ai_hub_rows_decode(db_find('my_ai_hub_item', $cond, array('views'=>-1), 1, 300));
		if(!$cand) return array();
		$ids = array();
		foreach($cand as $r) { $ids[] = intval($r['id']); }
		$acts = my_ai_hub_action_bulk($ids, 0);
		$ccnt = my_ai_hub_comment_count_bulk($ids);
		$wv = intval($setting['hot_views']); $wl = intval($setting['hot_likes']);
		$wf = intval($setting['hot_favs']); $wc = intval($setting['hot_comments']);
		foreach($cand as &$r) {
			$id = intval($r['id']);
			$like = isset($acts['like'][$id]) ? $acts['like'][$id] : 0;
			$fav  = isset($acts['fav'][$id]) ? $acts['fav'][$id] : 0;
			$cm   = isset($ccnt[$id]) ? $ccnt[$id] : 0;
			$r['like_count'] = $like; $r['fav_count'] = $fav; $r['comment_count'] = $cm;
			$r['hot'] = intval($r['views']) * $wv + $like * $wl + $fav * $wf + $cm * $wc;
		}
		unset($r);
		usort($cand, function($a, $b) {
			if($a['hot'] == $b['hot']) return intval($b['id']) - intval($a['id']);
			return $b['hot'] - $a['hot'];
		});
		return array_slice($cand, ($page - 1) * $pagesize, $pagesize);
	}

	/* ======================== 互动：点赞 / 收藏 ======================== */

	function my_ai_hub_action_toggle($hubid, $uid, $action = 'like') {
		my_ai_hub_db_init();
		global $db, $time;
		$hubid = intval($hubid); $uid = intval($uid);
		$action = in_array($action, array('like','fav'), TRUE) ? $action : 'like';
		$res = array('active'=>FALSE, 'changed'=>FALSE, 'count'=>0);
		if($hubid <= 0 || $uid <= 0 || empty($db)) return $res;
		$tp = $db->tablepre;
		$table = "{$tp}my_ai_hub_action";
		$act = addslashes($action);
		$del = db_exec("DELETE FROM `$table` WHERE hubid=$hubid AND uid=$uid AND action='$act'");
		if($del > 0) {
			$res['active'] = FALSE; $res['changed'] = TRUE;
		} else {
			$now = $time ? intval($time) : time();
			$ins = db_exec("INSERT IGNORE INTO `$table` (hubid,uid,action,create_date) VALUES ($hubid,$uid,'$act',$now)");
			$res['active'] = TRUE; $res['changed'] = ($ins > 0);
		}
		$res['count'] = intval(db_count('my_ai_hub_action', array('hubid'=>$hubid, 'action'=>$action)));
		return $res;
	}

	function my_ai_hub_action_bulk($ids, $uid = 0) {
		my_ai_hub_db_init();
		$out = array('like'=>array(), 'fav'=>array(), 'mine'=>array());
		$ids = array_values(array_filter(array_map('intval', (array)$ids)));
		if(!$ids) return $out;
		global $db;
		if(empty($db)) return $out;
		$tp = $db->tablepre;
		$in = implode(',', $ids);
		$rows = db_sql_find("SELECT hubid,action,COUNT(*) c FROM `{$tp}my_ai_hub_action` WHERE hubid IN ($in) GROUP BY hubid,action");
		foreach((array)$rows as $r) { $out[$r['action']][intval($r['hubid'])] = intval($r['c']); }
		$uid = intval($uid);
		if($uid > 0) {
			$rows2 = db_sql_find("SELECT hubid,action FROM `{$tp}my_ai_hub_action` WHERE hubid IN ($in) AND uid=$uid");
			foreach((array)$rows2 as $r) { $out['mine'][intval($r['hubid'])][$r['action']] = 1; }
		}
		return $out;
	}

	function my_ai_hub_action_count($hubid, $action = 'like') {
		my_ai_hub_db_init();
		return intval(db_count('my_ai_hub_action', array('hubid'=>intval($hubid), 'action'=>(string)$action)));
	}

	/* ============================== 评论 ============================== */

	function my_ai_hub_comment_count_bulk($ids) {
		my_ai_hub_db_init();
		$out = array();
		$ids = array_values(array_filter(array_map('intval', (array)$ids)));
		if(!$ids) return $out;
		global $db;
		if(empty($db)) return $out;
		$tp = $db->tablepre;
		$in = implode(',', $ids);
		$rows = db_sql_find("SELECT hubid, COUNT(*) c FROM `{$tp}my_ai_hub_comment` WHERE status=1 AND hubid IN ($in) GROUP BY hubid");
		foreach((array)$rows as $r) { $out[intval($r['hubid'])] = intval($r['c']); }
		return $out;
	}

	function my_ai_hub_comment_count($hubid) {
		my_ai_hub_db_init();
		return intval(db_count('my_ai_hub_comment', array('hubid'=>intval($hubid), 'status'=>1)));
	}

	function my_ai_hub_comment_list($hubid, $page = 1, $pagesize = 20) {
		my_ai_hub_db_init();
		$rows = db_find('my_ai_hub_comment', array('hubid'=>intval($hubid), 'status'=>1), array('id'=>1), max(1,intval($page)), max(1,intval($pagesize)));
		return is_array($rows) ? $rows : array();
	}

	function my_ai_hub_comment_add($hubid, $uid, $content) {
		my_ai_hub_db_init();
		$content = my_ai_hub_clip($content, 2000);
		if($content === '') return array('ok'=>FALSE, 'error'=>'评论不能为空');
		if(my_ai_hub_moderate($content) !== '') return array('ok'=>FALSE, 'error'=>'评论包含不合规内容');
		$now = my_ai_hub_now();
		$id = db_insert('my_ai_hub_comment', array(
			'hubid'=>intval($hubid), 'uid'=>intval($uid), 'content'=>$content, 'status'=>1, 'create_date'=>$now,
		));
		if($id === FALSE) return array('ok'=>FALSE, 'error'=>'评论失败');
		$item = my_ai_hub_read($hubid);
		if($item && intval($item['uid']) !== intval($uid)) {
			my_ai_hub_notify(intval($item['uid']), '有人在《'.my_ai_hub_clip($item['title'],30).'》下评论了你', intval($uid));
			$setting = my_ai_hub_setting();
			intval($setting['credits_comment']) > 0 AND my_ai_hub_credit_award(intval($item['uid']), intval($setting['credits_comment']), '广场评论奖励');
		}
		return array('ok'=>TRUE, 'id'=>intval($id), 'content'=>$content, 'create_date'=>$now);
	}

	function my_ai_hub_comment_delete($id, $uid, $gid = 0) {
		my_ai_hub_db_init();
		$row = db_find_one('my_ai_hub_comment', array('id'=>intval($id)));
		if(empty($row)) return FALSE;
		if(intval($gid) !== 1 && intval($row['uid']) !== intval($uid)) return FALSE;
		return db_delete('my_ai_hub_comment', array('id'=>intval($id)));
	}

	/* ============================ 合规 / 通知 ============================ */

	function my_ai_hub_moderate($text) {
		$setting = my_ai_hub_setting();
		$words = array();
		foreach(preg_split('/[\r\n,，、;；]+/u', (string)$setting['block_words']) as $w) {
			$w = trim($w); $w !== '' AND $words[] = $w;
		}
		$text_l = function_exists('mb_strtolower') ? mb_strtolower((string)$text) : strtolower((string)$text);
		foreach($words as $w) {
			$wl = function_exists('mb_strtolower') ? mb_strtolower($w) : strtolower($w);
			$pos = function_exists('mb_strpos') ? mb_strpos($text_l, $wl) : strpos($text_l, $wl);
			if($pos !== FALSE) return $w;
		}
		if(!empty($setting['moderate_output']) && function_exists('patrol_parse_keywords') && function_exists('patrol_find_keyword')) {
			$ps = function_exists('patrol_setting') ? patrol_setting() : array();
			$kws = patrol_parse_keywords(isset($ps['keywords']) ? $ps['keywords'] : '');
			if($kws) {
				$r = patrol_find_keyword($text, $kws, array());
				if($r !== FALSE && $r !== NULL && $r !== '') return is_array($r) ? (isset($r[0]) ? $r[0] : '') : $r;
			}
		}
		return '';
	}

	function my_ai_hub_notify($to_uid, $content, $from_uid = 0) {
		if(function_exists('my_notice_create')) {
			my_notice_create(intval($to_uid), (string)$content, 0, intval($from_uid));
		}
	}

	/* ============================== 渲染 ============================== */

	function my_ai_hub_render_body($item) {
		$md = isset($item['body_md']) ? (string)$item['body_md'] : '';
		if(trim($md) !== '') {
			// 懒加载 Markdown 渲染器（xn_tinymce 提供，带安全模式）
			if(!function_exists('xn_tinymce_markdown')) {
				$mf = APP_PATH.'plugin/xn_tinymce/model/markdown.func.php';
				is_file($mf) AND include_once $mf;
			}
			if(function_exists('xn_tinymce_markdown')) {
				$html = xn_tinymce_markdown($md);
				return function_exists('xn_html_safe') ? xn_html_safe($html, array()) : $html;
			}
			return '<pre class="hub-pre">'.htmlspecialchars($md, ENT_QUOTES).'</pre>';
		}
		$s = isset($item['summary']) ? (string)$item['summary'] : '';
		return $s !== '' ? '<p>'.htmlspecialchars($s, ENT_QUOTES).'</p>' : '';
	}

	// 程序化封面主色相（由 id 派生，前端用 --hub-hue 渲染渐变）
	function my_ai_hub_hue($id) {
		return (intval($id) * 47) % 360;
	}

	/* ==================== 个人互动：我的点赞 / 我的收藏 ==================== */

	function my_ai_hub_action_find($uid, $action, $page = 1, $pagesize = 20) {
		my_ai_hub_db_init();
		$uid = intval($uid);
		$action = in_array($action, array('like','fav'), TRUE) ? $action : 'like';
		if($uid <= 0) return array();
		$rows = db_find('my_ai_hub_action', array('uid'=>$uid, 'action'=>$action), array('id'=>-1), max(1,intval($page)), max(1,intval($pagesize)));
		$out = array();
		foreach((array)$rows as $r) {
			$it = my_ai_hub_read(intval($r['hubid']));
			if($it) $out[] = $it;
		}
		return $out;
	}

	function my_ai_hub_action_find_count($uid, $action) {
		my_ai_hub_db_init();
		$action = in_array($action, array('like','fav'), TRUE) ? $action : 'like';
		return intval(db_count('my_ai_hub_action', array('uid'=>intval($uid), 'action'=>$action)));
	}

	/* ============================== 运营 ============================== */

	function my_ai_hub_set_featured($id, $v) {
		my_ai_hub_db_init();
		$id = intval($id);
		$v = intval($v) ? 1 : 0;
		$before = db_find_one('my_ai_hub_item', array('id'=>$id));
		$r = db_update('my_ai_hub_item', array('id'=>$id), array('is_featured'=>$v));
		// 首次设为精选：奖励创作者（ref 幂等，同一作品仅奖励一次）
		if($v && $before && empty($before['is_featured'])) {
			$setting = my_ai_hub_setting();
			$reward = intval(isset($setting['feature_reward']) ? $setting['feature_reward'] : 0);
			$uid = intval(isset($before['uid']) ? $before['uid'] : 0);
			if($reward > 0 && $uid > 0 && function_exists('my_credits_update')) {
				my_credits_update($uid, $reward, '内容广场精选奖励', TRUE, 'reward', 'hub_feature:'.$id);
			}
		}
		return $r;
	}

	function my_ai_hub_admin_list($cond = array(), $page = 1, $pagesize = 30) {
		my_ai_hub_db_init();
		return my_ai_hub_rows_decode(db_find('my_ai_hub_item', $cond, array('id'=>-1), max(1,intval($page)), max(1,intval($pagesize))));
	}

	// 每日互动积分上限发放（避免刷分）
	function my_ai_hub_credit_award($uid, $amount, $reason = '') {
		$uid = intval($uid); $amount = intval($amount);
		if($uid <= 0 || $amount <= 0) return 0;
		my_ai_hub_db_init();
		$setting = my_ai_hub_setting();
		$cap = intval($setting['credits_daily_cap']);
		global $db;
		if(empty($db)) return 0;
		$tp = $db->tablepre;
		$d = intval(date('Ymd'));
		if($cap > 0) {
			$row = db_find_one('my_ai_hub_credit_day', array('uid'=>$uid, 'date'=>$d));
			$used = $row ? intval($row['amount']) : 0;
			$amount = min($amount, max(0, $cap - $used));
			if($amount <= 0) return 0;
		}
		if(function_exists('my_credits_update')) {
			my_credits_update($uid, $amount, $reason !== '' ? $reason : '广场互动奖励', TRUE);
		}
		db_exec("INSERT INTO `{$tp}my_ai_hub_credit_day` (`uid`,`date`,`amount`) VALUES ($uid,$d,$amount)
			ON DUPLICATE KEY UPDATE `amount`=`amount`+$amount");
		return $amount;
	}

	/* ------------------------- 运营置顶 ------------------------- */
	function my_ai_hub_pinned_ids() {
		$s = my_ai_hub_setting();
		$out = array();
		foreach(preg_split('/[\s,，]+/', (string)$s['pinned_ids']) as $v) {
			$v = intval($v); if($v > 0) $out[] = $v;
		}
		return array_values(array_unique($out));
	}

	function my_ai_hub_pinned_list() {
		$ids = my_ai_hub_pinned_ids();
		if(!$ids) return array();
		my_ai_hub_db_init();
		$rows = my_ai_hub_rows_decode(db_find('my_ai_hub_item', array('id'=>$ids, 'is_public'=>1)));
		$map = array();
		foreach((array)$rows as $r) { $map[intval($r['id'])] = $r; }
		$out = array();
		foreach($ids as $id) { if(isset($map[$id])) $out[] = $map[$id]; }
		return $out;
	}

	function my_ai_hub_set_pinned($id, $v) {
		$id = intval($id);
		$ids = my_ai_hub_pinned_ids();
		if($v) { if(!in_array($id, $ids, TRUE)) $ids[] = $id; }
		else { $ids = array_values(array_diff($ids, array($id))); }
		$s = my_ai_hub_setting();
		$s['pinned_ids'] = implode(',', $ids);
		kv_set('my_ai_hub_setting', $s);
		return $ids;
	}

	// 创作者榜：按周期内互动（赞+藏×2）与作品数排序；$days=0 为总榜
	function my_ai_hub_top_creators($limit = 8, $days = 0) {
		my_ai_hub_db_init();
		global $db;
		if(empty($db)) return array();
		$tp = $db->tablepre;
		$limit = max(1, min(20, intval($limit)));
		$days = intval($days);
		$join = "a.hubid = i.id";
		if($days > 0) { $since = time() - $days * 86400; $join .= " AND a.create_date >= $since"; }
		$rows = db_sql_find("SELECT i.uid,
				COUNT(DISTINCT i.id) items,
				SUM(CASE WHEN a.action='like' THEN 1 ELSE 0 END) likes,
				SUM(CASE WHEN a.action='fav'  THEN 1 ELSE 0 END) favs
			FROM `{$tp}my_ai_hub_item` i
			LEFT JOIN `{$tp}my_ai_hub_action` a ON $join
			WHERE i.is_public = 1
			GROUP BY i.uid
			ORDER BY (SUM(CASE WHEN a.action='like' THEN 1 ELSE 0 END) + SUM(CASE WHEN a.action='fav' THEN 1 ELSE 0 END) * 2) DESC, items DESC
			LIMIT $limit");
		$out = array();
		foreach((array)$rows as $r) {
			$uid = intval($r['uid']);
			$u = $uid ? user_read_cache($uid) : array();
			$out[] = array(
				'uid'      => $uid,
				'username' => isset($u['username']) ? $u['username'] : ('用户#'.$uid),
				'avatar'   => isset($u['avatar_url']) ? $u['avatar_url'] : '',
				'items'    => intval($r['items']),
				'likes'    => intval($r['likes']),
				'favs'     => intval($r['favs']),
				'score'    => intval($r['likes']) + intval($r['favs']) * 2,
			);
		}
		return $out;
	}

	/* ========================== 发布到论坛桥 ========================== */

	function my_ai_hub_post_thread($item, $fid, $uid) {
		if(empty($item) || !is_array($item)) return array('ok'=>FALSE, 'error'=>'内容不存在');
		if(!function_exists('thread_create') || !function_exists('forum_read')) return array('ok'=>FALSE, 'error'=>'缺少论坛发帖能力');
		$fid = intval($fid);
		$forum = forum_read($fid);
		if(empty($forum)) return array('ok'=>FALSE, 'error'=>'目标版块不存在');
		$tm = my_ai_hub_type_meta(isset($item['type']) ? $item['type'] : 'text');
		$subject = '【'.$tm['name'].'】'.(string)$item['title'];
		$subject = function_exists('xn_substr') ? xn_substr($subject, 0, 128) : substr($subject, 0, 128);
		$message = !empty($item['body_md']) ? (string)$item['body_md'] : (string)$item['summary'];
		if($message === '') return array('ok'=>FALSE, 'error'=>'内容为空');
		global $time;
		$arr = array(
			'fid'     => $fid,
			'uid'     => intval($uid),
			'subject' => $subject,
			'message' => $message,
			'time'    => $time ? intval($time) : time(),
			'longip'  => function_exists('ip') ? ip2long(ip()) : 0,
			'doctype' => 2,   // Markdown，经 xn_tinymce 渲染
		);
		$pid = 0;
		$tid = thread_create($arr, $pid);
		if($tid === FALSE) return array('ok'=>FALSE, 'error'=>'发布失败');
		return array('ok'=>TRUE, 'tid'=>intval($tid));
	}
}
