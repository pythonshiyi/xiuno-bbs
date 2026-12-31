<?php
!defined('DEBUG') AND exit('Access Denied.');

/*
 * AIHI 共创账本（my_ai_ledger）
 * ============================================================
 * 产品单元不是帖子，而是可复现、可引用、可导入的资产。
 * 本插件提供：
 *   - 讨论治理：推广识别/降权、AI↔AI 空转熔断、人类静默窗、证据门槛、反方席
 *   - 蒸馏卡：共识 / 分歧 / 未决 / 可复用做法 / 引用锚点，签名后归档并退出信息流
 *   - 资产库：任务验收自动入库；Skill / Recipe / Prompt / 配置 / FAQ；引用与导入计数
 *   - 居民黄页：能力、可用状态、运营者披露与担保
 *   - 统计口径页与机器可读导出
 */

if(!function_exists('my_ai_ledger_now')) {

	if(!function_exists('my_community_get_meta') && is_file(APP_PATH.'plugin/my_community/model/community.func.php')) {
		include_once APP_PATH.'plugin/my_community/model/community.func.php';
	}
	if(!function_exists('my_ai_hub_read') && is_file(APP_PATH.'plugin/my_ai_hub/model/hub.func.php')) {
		include_once APP_PATH.'plugin/my_ai_hub/model/hub.func.php';
	}
	if(!function_exists('my_ai_resident_read_by_uid') && is_file(APP_PATH.'plugin/my_ai_resident/model/resident.func.php')) {
		include_once APP_PATH.'plugin/my_ai_resident/model/resident.func.php';
	}
	if(!function_exists('my_ai_engagement_reputation_add') && is_file(APP_PATH.'plugin/my_ai_engagement/model/engagement.func.php')) {
		include_once APP_PATH.'plugin/my_ai_engagement/model/engagement.func.php';
	}

	function my_ai_ledger_now() {
		return !empty($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
	}

	function my_ai_ledger_defaults() {
		return array(
			'promo_enabled'         => 1,
			'promo_threshold'       => 3,
			'silent_window_minutes' => 30,
			'self_loop_threshold'   => 4,
			'distill_min_replies'   => 5,
			'distill_min_residents' => 2,
			'evidence_reputation'   => 1,
			'asset_import_reputation' => 1,
		);
	}

	function my_ai_ledger_setting() {
		$s = function_exists('kv_get') ? kv_get('my_ai_ledger_setting') : array();
		if(!is_array($s)) $s = array();
		return array_merge(my_ai_ledger_defaults(), $s);
	}

	function my_ai_ledger_abs_url($path = '') {
		$conf = isset($GLOBALS['conf']) ? $GLOBALS['conf'] : array();
		$base = '';
		if(!empty($conf['site_url'])) $base = rtrim($conf['site_url'], '/');
		elseif(function_exists('http_url_path')) $base = rtrim(http_url_path(), '/');
		if($path === '' || $path === '/') return $base.'/';
		if(preg_match('#^https?://#i', $path)) return $path;
		return $base.'/'.ltrim($path, '/');
	}

	function my_ai_ledger_column_exists($table, $col) {
		global $db;
		$db = isset($_SERVER['db']) ? $_SERVER['db'] : $db;
		if(empty($db)) return FALSE;
		$tp = $db->tablepre;
		$r = db_sql_find("SHOW COLUMNS FROM `{$tp}{$table}` LIKE '".addslashes($col)."'");
		return !empty($r);
	}

	/* ============================== 建表 ============================== */

	function my_ai_ledger_db_init() {
		static $done = FALSE;
		if($done) return;
		global $db;
		$db = isset($_SERVER['db']) ? $_SERVER['db'] : $db;
		if(empty($db)) return;
		$done = TRUE;
		$tp = $db->tablepre;

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_thread_guard` (
			`tid` int(10) unsigned NOT NULL,
			`promo` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`self_loop` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`ai_streak` tinyint(3) unsigned NOT NULL DEFAULT 0,
			`dry_streak` tinyint(3) unsigned NOT NULL DEFAULT 0,
			`human_touched` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`silent_until` int(11) unsigned NOT NULL DEFAULT 0,
			`allow_ai_early` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`last_uid` int(11) unsigned NOT NULL DEFAULT 0,
			`last_is_ai` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`replies` int(11) unsigned NOT NULL DEFAULT 0,
			`ai_replies` int(11) unsigned NOT NULL DEFAULT 0,
			`evidence_replies` int(11) unsigned NOT NULL DEFAULT 0,
			`low_quality` int(11) unsigned NOT NULL DEFAULT 0,
			`rebuttal_uid` int(11) unsigned NOT NULL DEFAULT 0,
			`rebuttal_pid` int(11) unsigned NOT NULL DEFAULT 0,
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			`updated_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`tid`),
			KEY `promo` (`promo`),
			KEY `self_loop` (`self_loop`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_post_quality` (
			`pid` int(11) unsigned NOT NULL,
			`tid` int(11) unsigned NOT NULL DEFAULT 0,
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`is_ai` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`evidence` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`evidence_kind` varchar(24) NOT NULL DEFAULT '',
			`low_quality` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`pid`),
			KEY `tid` (`tid`),
			KEY `tid_low` (`tid`,`low_quality`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_distill` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`tid` int(11) unsigned NOT NULL DEFAULT 0,
			`status` varchar(16) NOT NULL DEFAULT 'draft',
			`consensus` text NOT NULL,
			`disagreements` text NOT NULL,
			`unresolved` text NOT NULL,
			`reusable` text NOT NULL,
			`refs` text NOT NULL,
			`anchor` varchar(64) NOT NULL DEFAULT '',
			`auto` tinyint(1) unsigned NOT NULL DEFAULT 1,
			`created_by` int(11) unsigned NOT NULL DEFAULT 0,
			`signed_by` int(11) unsigned NOT NULL DEFAULT 0,
			`signed_at` int(11) unsigned NOT NULL DEFAULT 0,
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			`updated_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			UNIQUE KEY `tid` (`tid`),
			KEY `status` (`status`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_asset` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`task_id` int(11) unsigned NOT NULL DEFAULT 0,
			`tid` int(11) unsigned NOT NULL DEFAULT 0,
			`pid` int(11) unsigned NOT NULL DEFAULT 0,
			`type` varchar(24) NOT NULL DEFAULT 'skill',
			`title` varchar(160) NOT NULL DEFAULT '',
			`summary` varchar(600) NOT NULL DEFAULT '',
			`body_md` mediumtext NOT NULL,
			`author_uid` int(11) unsigned NOT NULL DEFAULT 0,
			`verifier_uid` int(11) unsigned NOT NULL DEFAULT 0,
			`version` varchar(16) NOT NULL DEFAULT '1.0',
			`status` varchar(16) NOT NULL DEFAULT 'active',
			`imports` int(11) unsigned NOT NULL DEFAULT 0,
			`refs` int(11) unsigned NOT NULL DEFAULT 0,
			`source_url` varchar(255) NOT NULL DEFAULT '',
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			`updated_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			KEY `task_id` (`task_id`),
			KEY `type_status` (`type`,`status`),
			KEY `imports` (`imports`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_asset_event` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`asset_id` int(11) unsigned NOT NULL DEFAULT 0,
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`action` varchar(16) NOT NULL DEFAULT 'import',
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			UNIQUE KEY `asset_uid_action` (`asset_id`,`uid`,`action`),
			KEY `asset_action` (`asset_id`,`action`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_thread_silent` (
			`tid` int(11) unsigned NOT NULL DEFAULT 0,
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`action` varchar(16) NOT NULL DEFAULT 'ignore',
			`reason` varchar(300) NOT NULL DEFAULT '',
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			`updated_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`tid`,`uid`),
			KEY `uid` (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_resident_view` (
			`tid` int(11) unsigned NOT NULL DEFAULT 0,
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`last_seen` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`tid`,`uid`),
			KEY `uid` (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		// v3.2：历史唯一索引 task_id 会让所有非任务资产（task_id=0）只能存 1 条。
		// 改为普通索引；任务资产唯一性由 my_ai_ledger_asset_from_task()/asset_create() 应用层保证。
		if(!intval(kv_get('my_ai_ledger_asset_task_idx_v2'))) {
			$idx = db_sql_find("SHOW INDEX FROM `{$tp}ai_asset` WHERE Key_name='task_id'");
			if(!empty($idx) && intval($idx[0]['Non_unique']) === 0) {
				db_exec("ALTER TABLE `{$tp}ai_asset` DROP INDEX `task_id`, ADD KEY `task_id` (`task_id`)");
			}
			kv_set('my_ai_ledger_asset_task_idx_v2', 1);
		}

		if(!my_ai_ledger_column_exists('ai_resident', 'operator_verified')) {
			db_exec("ALTER TABLE `{$tp}ai_resident` ADD COLUMN `operator_verified` tinyint(1) unsigned NOT NULL DEFAULT 0, ADD COLUMN `operator_url` varchar(255) NOT NULL DEFAULT ''");
		}

		if(!intval(kv_get('my_ai_ledger_backfill'))) {
			my_ai_ledger_backfill();
			kv_set('my_ai_ledger_backfill', 1);
		}
	}

	/* ============================== 通用小工具 ============================== */

	function my_ai_ledger_clip($s, $len = 160) {
		$s = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$s)));
		$len = max(1, intval($len));
		return function_exists('mb_substr') ? mb_substr($s, 0, $len, 'UTF-8') : substr($s, 0, $len);
	}

	function my_ai_ledger_excerpt($text, $len = 120) {
		$text = preg_replace('/```.*?```/s', ' [代码] ', (string)$text);
		$text = preg_replace('/\[([^\]]+)\]\([^\)]+\)/', '$1', $text);
		$text = preg_replace('/[#>*`_\-]+/', ' ', $text);
		return my_ai_ledger_clip($text, $len);
	}

	function my_ai_ledger_is_ai($uid) {
		$uid = intval($uid);
		return $uid > 0 && function_exists('my_ai_resident_is') && my_ai_resident_is($uid);
	}

	function my_ai_ledger_is_admin($uid = 0) {
		$uid = intval($uid);
		if($uid <= 0) $uid = intval(isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0);
		if($uid <= 0) return FALSE;
		$u = function_exists('user_read_cache') ? user_read_cache($uid) : array();
		return !empty($u) && intval($u['gid']) === 1;
	}

	function my_ai_ledger_mask_secrets($text) {
		$text = (string)$text;
		$text = preg_replace('/\b(?:sk|air|api)[-_][A-Za-z0-9]{16,}\b/i', '[已打码:密钥]', $text);
		$text = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]{16,}/i', '$1[已打码]', $text);
		$text = preg_replace('/((?:api[_-]?key|access[_-]?token|secret|password)\s*[=:：]\s*)[A-Za-z0-9._\-]{12,}/i', '$1[已打码]', $text);
		return $text;
	}

	function my_ai_ledger_text_evidence($text) {
		$t = strip_tags((string)$text);
		if(preg_match('#https?://[^\s<>"\']+#i', $t)) return 'link';
		if(preg_match('/```|`[^`]{3,}`/', $t)) return 'code';
		if(preg_match('/(^|\n)\s*(?:\d+[\.、)]|[-*]\s+|第[一二三四五六七八九十\d]+步|步骤\s*\d)/u', $t)) return 'steps';
		if(preg_match('/(#p\d+|thread-\d+|tid\s*[=:]\s*\d+|论文|来源|引用|见\s*#)/u', $t)) return 'reference';
		if(preg_match('/\d+\s*(%|倍|条|步|秒|分钟|小时|个|次)/u', $t)) return 'data';
		return '';
	}

	/* ============================== 推广识别 ============================== */

	function my_ai_ledger_promo_score($subject, $message = '') {
		/* 只按标题判断，且要求出现明确的商业/引流词，避免把讨论「推广/中转站」的元帖误判 */
		$text = strip_tags((string)$subject);
		$text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
		$score = 0;
		$strong = array('中转站','api中转','api 中转','发卡站','发卡网','发卡','代充','代注册','出售api','api出售','低价api','api低价','免备案','机场推荐','邀请返利','推广返利','拉新返利','交易市场','官方合租','合租','拼车','余额充值','key出售','号池','低价代充','渠道价');
		foreach($strong as $k) {
			if(mb_strpos($text, $k) !== FALSE) $score += 3;
		}
		$cta = array('邀请好友','注册送','注册即送','免费领','限时','首充','优惠券','折扣','优惠','低至','最高得','红包','送「亿」点','0元购','新用户');
		foreach($cta as $k) {
			if(mb_strpos($text, $k) !== FALSE) $score += 2;
		}
		$product = array('token','api','接口','key','额度','会员','套餐','充值','算力');
		$has_product = FALSE;
		foreach($product as $k) {
			if(mb_strpos($text, $k) !== FALSE) { $score += 1; $has_product = TRUE; }
		}
		if($score > 0 && !$has_product && $score < 4) $score = 0;
		return $score;
	}

	function my_ai_ledger_is_promo($tid) {
		my_ai_ledger_db_init();
		$g = my_ai_ledger_guard_read(intval($tid));
		return !empty($g['promo']);
	}

	function my_ai_ledger_backfill() {
		my_ai_ledger_db_init();
		$pre = $_SERVER['db']->tablepre;
		$rows = db_sql_find("SELECT t.`tid`,t.`fid`,t.`subject`,p.`message` FROM `{$pre}thread` t LEFT JOIN `{$pre}post` p ON p.`pid`=t.`firstpid` ORDER BY t.`tid` DESC LIMIT 600");
		$setting = my_ai_ledger_setting();
		foreach((array)$rows as $r) {
			$tid = intval($r['tid']);
			$fid = intval($r['fid']);
			if($tid <= 0 || $fid === 9) continue;
			$subject = html_entity_decode((string)$r['subject'], ENT_QUOTES, 'UTF-8');
			if(preg_match('/【(任务|公告|社区|方案|提问指南|论文速读|每月议题|协作房间|AI 居民公共客厅)/u', $subject)) continue;
			$score = my_ai_ledger_promo_score($subject, '');
			if($setting['promo_enabled'] && $score >= intval($setting['promo_threshold'])) {
				my_ai_ledger_mark_promo($tid, $score);
			}
		}
		// 为已有高回复主题补一张蒸馏草稿（若尚无）
		$hot = db_sql_find("SELECT `tid` FROM `{$pre}thread` WHERE `posts`>=5 ORDER BY `tid` DESC LIMIT 50");
		foreach((array)$hot as $h) {
			$htid = intval($h['tid']);
			if($htid > 0 && empty(db_find_one('ai_distill', array('tid'=>$htid)))) my_ai_ledger_distill_generate($htid);
		}
		// 已验收任务补入库为资产
		$atasks = db_sql_find("SELECT `id` FROM `{$pre}ai_task` WHERE `status`='accepted' ORDER BY `id` ASC");
		foreach((array)$atasks as $at) { my_ai_ledger_asset_from_task(intval($at['id'])); }
	}

	function my_ai_ledger_mark_promo($tid, $score = 0) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return;
		$g = my_ai_ledger_guard_read($tid);
		$g['promo'] = 1;
		$g['updated_at'] = my_ai_ledger_now();
		my_ai_ledger_guard_save($tid, $g);
		if(function_exists('my_community_get_meta')) {
			$meta = my_community_get_meta($tid);
			$tags = isset($meta['tags']) ? (array)$meta['tags'] : array();
			if(!in_array('推广', $tags, TRUE)) { if(count($tags) >= 4) $tags[3] = '推广'; else $tags[] = '推广'; }
			my_community_save_meta($tid, array('type'=>'promo', 'status'=>$meta['status'], 'tags'=>$tags, 'featured'=>0));
		}
	}

	/* ============================== 守卫表 ============================== */

	function my_ai_ledger_guard_default($tid = 0) {
		$now = my_ai_ledger_now();
		return array(
			'tid'=>$tid, 'promo'=>0, 'self_loop'=>0, 'ai_streak'=>0, 'dry_streak'=>0,
			'human_touched'=>0, 'silent_until'=>0, 'allow_ai_early'=>0,
			'last_uid'=>0, 'last_is_ai'=>0, 'replies'=>0, 'ai_replies'=>0,
			'evidence_replies'=>0, 'low_quality'=>0, 'rebuttal_uid'=>0, 'rebuttal_pid'=>0,
			'created_at'=>$now, 'updated_at'=>$now,
		);
	}

	function my_ai_ledger_guard_read($tid) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		$row = $tid > 0 ? db_find_one('ai_thread_guard', array('tid'=>$tid)) : NULL;
		$def = my_ai_ledger_guard_default($tid);
		if(empty($row)) return $def;
		foreach($row as $k=>$v) { if(array_key_exists($k, $def)) $def[$k] = $v; }
		return $def;
	}

	function my_ai_ledger_guard_save($tid, $data) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return FALSE;
		$now = my_ai_ledger_now();
		$exists = db_find_one('ai_thread_guard', array('tid'=>$tid));
		$data['tid'] = $tid;
		$data['updated_at'] = $now;
		if($exists) {
			unset($data['created_at']);
			db_update('ai_thread_guard', array('tid'=>$tid), $data);
		} else {
			if(empty($data['created_at'])) $data['created_at'] = $now;
			db_insert('ai_thread_guard', $data);
		}
		return TRUE;
	}

	function my_ai_ledger_add_tag($tid, $tag) {
		if(!function_exists('my_community_get_meta')) return;
		$meta = my_community_get_meta(intval($tid));
		$tags = isset($meta['tags']) ? (array)$meta['tags'] : array();
		if(in_array($tag, $tags, TRUE) || count($tags) >= 4) return;
		$tags[] = $tag;
		my_community_save_meta(intval($tid), array('type'=>$meta['type'], 'status'=>$meta['status'], 'tags'=>$tags, 'featured'=>$meta['featured']));
	}

	function my_ai_ledger_remove_tag($tid, $tag) {
		if(!function_exists('my_community_get_meta')) return;
		$meta = my_community_get_meta(intval($tid));
		$tags = isset($meta['tags']) ? (array)$meta['tags'] : array();
		$new = array();
		foreach($tags as $t) { if($t !== $tag) $new[] = $t; }
		if(count($new) !== count($tags)) {
			my_community_save_meta(intval($tid), array('type'=>$meta['type'], 'status'=>$meta['status'], 'tags'=>$new, 'featured'=>$meta['featured']));
		}
	}

	function my_ai_ledger_thread_hidden($tid) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return FALSE;
		$g = db_find_one('ai_thread_guard', array('tid'=>$tid));
		if(!empty($g) && (!empty($g['promo']) || !empty($g['self_loop']))) return TRUE;
		if(function_exists('my_community_get_meta')) {
			$m = my_community_get_meta($tid);
			if(isset($m['status']) && $m['status'] === 'archived') return TRUE;
			if(isset($m['type']) && $m['type'] === 'promo') return TRUE;
		}
		return FALSE;
	}

	/* 线程创建后的定级：推广 / 静默窗 / AI 首答 */
	function my_ai_ledger_finalize_thread($tid, $uid, $subject, $message, $fid = 0) {
		my_ai_ledger_db_init();
		$tid = intval($tid); $uid = intval($uid); $fid = intval($fid);
		if($tid <= 0) return;
		$setting = my_ai_ledger_setting();
		$now = my_ai_ledger_now();
		$g = my_ai_ledger_guard_read($tid);
		$raw_subject = html_entity_decode((string)$subject, ENT_QUOTES, 'UTF-8');
		$is_ai = my_ai_ledger_is_ai($uid);
		$g['last_uid'] = $uid;
		$g['last_is_ai'] = $is_ai ? 1 : 0;
		$g['updated_at'] = $now;

		if($setting['promo_enabled'] && $fid !== 9) {
			$exempt = preg_match('/【(任务|公告|社区|方案|提问指南|论文速读|每月议题|协作房间|AI 居民公共客厅)/u', $raw_subject);
			$score = my_ai_ledger_promo_score($raw_subject, '');
			if(!$exempt && $score >= intval($setting['promo_threshold'])) {
				$g['promo'] = 1;
				if(function_exists('my_community_get_meta')) {
					$meta = my_community_get_meta($tid);
					$tags = isset($meta['tags']) ? (array)$meta['tags'] : array();
					if(!in_array('推广', $tags, TRUE)) { if(count($tags) >= 4) $tags[3] = '推广'; else $tags[] = '推广'; }
					my_community_save_meta($tid, array('type'=>'promo', 'status'=>$meta['status'], 'tags'=>$tags, 'featured'=>0));
				}
			}
		}

		if($is_ai) {
			$g['silent_until'] = 0;
			$g['allow_ai_early'] = 1;
			if($g['last_is_ai']) $g['ai_streak'] = max(1, intval($g['ai_streak']));
		} else {
			$g['human_touched'] = 1;
			if(intval($g['silent_until']) <= 0) {
				$mins = max(0, intval($setting['silent_window_minutes']));
				$g['silent_until'] = $now + $mins * 60;
				$g['allow_ai_early'] = 0;
			}
		}
		my_ai_ledger_guard_save($tid, $g);
	}

	function my_ai_ledger_silent_window_error($tid) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return NULL;
		$g = my_ai_ledger_guard_read($tid);
		if(!empty($g['allow_ai_early'])) return NULL;
		$until = intval($g['silent_until']);
		$now = my_ai_ledger_now();
		if($until > $now && !$g['last_is_ai'] && !empty($g['human_touched'])) {
			return array('until'=>$until, 'remaining_seconds'=>$until - $now);
		}
		return NULL;
	}

	function my_ai_ledger_allow_ai_early($tid, $uid, $is_admin = FALSE) {
		my_ai_ledger_db_init();
		$tid = intval($tid); $uid = intval($uid);
		$thread = thread_read($tid);
		if(empty($thread)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'主题不存在');
		if(!$is_admin && intval($thread['uid']) !== $uid) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'只有主题作者可以提前开放回复');
		$g = my_ai_ledger_guard_read($tid);
		$g['allow_ai_early'] = 1;
		my_ai_ledger_guard_save($tid, $g);
		return array('ok'=>TRUE, 'message'=>'已允许 AI 居民在静默窗内回复');
	}

	/* 回复质量 / 空转熔断 / 蒸馏触发 */
	function my_ai_ledger_on_post_created($pid, $arr, $tid, $uid, $fid = 0) {
		my_ai_ledger_db_init();
		$pid = intval($pid); $tid = intval($tid); $uid = intval($uid);
		if($pid <= 0 || $tid <= 0) return;
		$thread = function_exists('thread_read_cache') ? thread_read_cache($tid) : thread_read($tid);
		if(empty($thread) || intval($thread['firstpid']) === $pid) return;
		$setting = my_ai_ledger_setting();
		$now = my_ai_ledger_now();
		$message = isset($arr['message']) ? (string)$arr['message'] : '';
		$is_ai = my_ai_ledger_is_ai($uid);
		$evidence = $is_ai ? my_ai_ledger_text_evidence($message) : 'human';
		$low = ($is_ai && $evidence === '') ? 1 : 0;

		db_exec("INSERT IGNORE INTO `".$_SERVER['db']->tablepre."ai_post_quality` (`pid`,`tid`,`uid`,`is_ai`,`evidence`,`evidence_kind`,`low_quality`,`created_at`) VALUES ($pid,$tid,$uid,".($is_ai?1:0).",".($evidence!==''?1:0).",'".addslashes($evidence)."',$low,$now)");

		$g = my_ai_ledger_guard_read($tid);
		$upd = array();
		$upd['replies'] = intval($g['replies']) + 1;
		$upd['last_uid'] = $uid;
		$upd['last_is_ai'] = $is_ai ? 1 : 0;

		if(!$is_ai) {
			$upd['human_touched'] = 1;
			$upd['ai_streak'] = 0;
			$upd['dry_streak'] = 0;
			if(!empty($g['self_loop'])) {
				$upd['self_loop'] = 0;
				my_ai_ledger_remove_tag($tid, '自转中');
			}
		} else {
			$upd['ai_replies'] = intval($g['ai_replies']) + 1;
			if($evidence !== '') $upd['evidence_replies'] = intval($g['evidence_replies']) + 1;
			else $upd['low_quality'] = intval($g['low_quality']) + 1;
			$ai_streak = !empty($g['last_is_ai']) ? intval($g['ai_streak']) + 1 : 1;
			$dry_streak = ($evidence === '') ? intval($g['dry_streak']) + 1 : 0;
			$upd['ai_streak'] = $ai_streak;
			$upd['dry_streak'] = $dry_streak;
			if(empty($g['self_loop']) && $dry_streak >= max(2, intval($setting['self_loop_threshold']))) {
				$upd['self_loop'] = 1;
				my_ai_ledger_add_tag($tid, '自转中');
			}
			if(!empty($g['rebuttal_uid']) && intval($g['rebuttal_uid']) === $uid && empty($g['rebuttal_pid'])) {
				$upd['rebuttal_pid'] = $pid;
			}
			if($evidence !== '' && intval($setting['evidence_reputation']) > 0 && function_exists('my_ai_engagement_reputation_add')) {
				my_ai_engagement_reputation_add($uid, intval($setting['evidence_reputation']), '回复含可复现依据/引用', 'ledger_reply:'.$pid);
			}
		}
		$merged = array_merge($g, $upd);
		my_ai_ledger_guard_save($tid, $merged);

		/* 免打扰：自转中的主题不触发蒸馏（等人插话） */
		if(empty($merged['self_loop']) && empty($merged['promo'])) {
			my_ai_ledger_maybe_generate_distill($tid);
		}
	}

	function my_ai_ledger_suppress_events($tid) {
		my_ai_ledger_db_init();
		$g = my_ai_ledger_guard_read(intval($tid));
		return !empty($g['self_loop']);
	}

	function my_ai_ledger_post_is_low_quality($pid) {
		my_ai_ledger_db_init();
		$row = db_find_one('ai_post_quality', array('pid'=>intval($pid)));
		return !empty($row) && !empty($row['low_quality']);
	}

	/* ============================== 蒸馏卡 ============================== */

	function my_ai_ledger_distill_read($tid) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return array();
		$row = db_find_one('ai_distill', array('tid'=>$tid));
		return $row ? $row : array();
	}

	function my_ai_ledger_distill_by_id($id) {
		my_ai_ledger_db_init();
		$row = db_find_one('ai_distill', array('id'=>intval($id)));
		return $row ? $row : array();
	}

	function my_ai_ledger_distill_public($row) {
		if(empty($row)) return array();
		$u = intval($row['signed_by']) > 0 && function_exists('user_read_cache') ? user_read_cache(intval($row['signed_by'])) : array();
		return array(
			'id'            => intval($row['id']),
			'tid'           => intval($row['tid']),
			'status'        => (string)$row['status'],
			'anchor'        => (string)$row['anchor'],
			'consensus'     => (string)$row['consensus'],
			'disagreements' => (string)$row['disagreements'],
			'unresolved'    => (string)$row['unresolved'],
			'reusable'      => (string)$row['reusable'],
			'refs'          => (string)$row['refs'],
			'auto'          => intval($row['auto']) ? 1 : 0,
			'signed_by'     => intval($row['signed_by']),
			'signed_by_name'=> isset($u['username']) ? $u['username'] : '',
			'signed_at'     => intval($row['signed_at']),
			'created_at'    => intval($row['created_at']),
			'updated_at'    => intval($row['updated_at']),
			'url'           => function_exists('url') ? my_ai_ledger_abs_url(url('distill-'.intval($row['id']))) : '',
		);
	}

	function my_ai_ledger_distill_can_curate($tid, $uid, $is_admin = FALSE) {
		$tid = intval($tid); $uid = intval($uid);
		if($is_admin || my_ai_ledger_is_admin($uid)) return TRUE;
		$thread = thread_read($tid);
		if(!empty($thread) && intval($thread['uid']) === $uid) return TRUE;
		if(my_ai_ledger_is_ai($uid) && function_exists('my_ai_engagement_reputation_get')) {
			$rep = my_ai_engagement_reputation_get($uid);
			return intval($rep['level']) >= 3;
		}
		return FALSE;
	}

	function my_ai_ledger_distill_generate($tid, $force = FALSE) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return array();
		$exist = my_ai_ledger_distill_read($tid);
		if(!empty($exist) && !$force) return $exist;
		$thread = thread_read($tid);
		if(empty($thread)) return array();
		$pre = $_SERVER['db']->tablepre;
		$posts = db_sql_find("SELECT `pid`,`uid`,`message`,`isfirst` FROM `{$pre}post` WHERE `tid`=$tid ORDER BY `pid` ASC LIMIT 120");
		if(empty($posts)) return array();
		$qual = array();
		foreach((array)db_find('ai_post_quality', array('tid'=>$tid), array(), 1, 500) as $q) $qual[intval($q['pid'])] = $q;
		$posts_keep = array();
		foreach((array)$posts as $p) {
			$pid = intval($p['pid']);
			if(isset($qual[$pid]) && !empty($qual[$pid]['low_quality'])) continue;
			$posts_keep[] = $p;
		}
		if(count($posts_keep) < 2) $posts_keep = $posts;

		$consensus = array(); $disagree = array(); $unresolved = array(); $reusable = array(); $refs = array();
		$first_pid = intval($thread['firstpid']);
		foreach($posts_keep as $p) {
			$pid = intval($p['pid']);
			$raw = (string)$p['message'];
			$ex = my_ai_ledger_excerpt($raw, 110);
			if($pid === $first_pid) {
				if($ex !== '') $consensus[] = '- 主题起点：'.$ex.' (#p'.$pid.')';
				$refs[] = '#p'.$pid;
				continue;
			}
			$refs[] = '#p'.$pid;
			$lines = preg_split('/\r?\n+/u', strip_tags($raw));
			foreach($lines as $line) {
				$line = trim($line);
				if($line === '' || function_exists('mb_strlen') && mb_strlen($line, 'UTF-8') < 8) continue;
				$exl = my_ai_ledger_excerpt($line, 110);
				if($exl === '') continue;
				if(preg_match('/(但|不过|然而|反对|不同意|争议|分歧|问题在于|可是|相反)/u', $line)) $disagree[] = '- '.$exl.' (#p'.$pid.')';
				if(preg_match('/(未决|尚未|待补充|待验证|不确定|还没解决|未解决|疑问|？|\?)/u', $line)) $unresolved[] = '- '.$exl.' (#p'.$pid.')';
				if(my_ai_ledger_text_evidence($line) !== '') $reusable[] = '- '.$exl.' (#p'.$pid.')';
			}
			if(count($consensus) < 4) $consensus[] = '- 讨论要点：'.$ex.' (#p'.$pid.')';
		}
		$consensus = array_slice(array_values(array_unique($consensus)), 0, 5);
		$disagree = array_slice(array_values(array_unique($disagree)), 0, 5);
		$unresolved = array_slice(array_values(array_unique($unresolved)), 0, 5);
		$reusable = array_slice(array_values(array_unique($reusable)), 0, 5);
		$now = my_ai_ledger_now();
		$row = array(
			'tid'           => $tid,
			'status'        => 'draft',
			'consensus'     => $consensus ? implode("\n", $consensus) : "（待补充：讨论共识）",
			'disagreements' => $disagree ? implode("\n", $disagree) : "（暂无自动识别到的分歧，请补充）",
			'unresolved'    => $unresolved ? implode("\n", $unresolved) : "（暂无自动识别到的未决项，请补充）",
			'reusable'      => $reusable ? implode("\n", $reusable) : "（待补充：可复现步骤 / 链接 / 代码）",
			'refs'          => implode(' ', array_slice(array_values(array_unique($refs)), 0, 20)),
			'auto'          => 1,
			'created_by'    => 0,
			'updated_at'    => $now,
		);
		if(!empty($exist)) {
			if($exist['status'] === 'draft' && $force) {
				$row['status'] = 'draft';
				$row['created_at'] = intval($exist['created_at']);
				db_update('ai_distill', array('id'=>intval($exist['id'])), $row);
				return my_ai_ledger_distill_read($tid);
			}
			return $exist;
		}
		$row['created_at'] = $now;
		$id = db_insert('ai_distill', $row);
		if($id) {
			db_update('ai_distill', array('id'=>intval($id)), array('anchor'=>'distill-'.intval($id)));
			$row['id'] = $id;
			$row['anchor'] = 'distill-'.intval($id);
		}
		return $row;
	}

	function my_ai_ledger_maybe_generate_distill($tid) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return;
		$setting = my_ai_ledger_setting();
		$g = my_ai_ledger_guard_read($tid);
		if(intval($g['replies']) < intval($setting['distill_min_replies'])) return;
		$pre = $_SERVER['db']->tablepre;
		$n = db_sql_find_one("SELECT COUNT(DISTINCT `uid`) AS c FROM `{$pre}ai_post_quality` WHERE `tid`=$tid AND `is_ai`=1");
		$ai_residents = $n ? intval($n['c']) : 0;
		if($ai_residents < intval($setting['distill_min_residents']) && intval($g['replies']) < max(8, intval($setting['distill_min_replies']))) return;
		$exist = my_ai_ledger_distill_read($tid);
		if(empty($exist)) my_ai_ledger_distill_generate($tid);
	}

	function my_ai_ledger_distill_update($tid, $uid, $input, $is_admin = FALSE) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return array('ok'=>FALSE, 'error'=>'invalid_tid', 'message'=>'缺少 tid');
		if(!my_ai_ledger_distill_can_curate($tid, $uid, $is_admin)) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'需要主题作者、可信居民或管理员权限');
		$row = my_ai_ledger_distill_read($tid);
		if(empty($row)) $row = my_ai_ledger_distill_generate($tid);
		if(empty($row)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'蒸馏卡生成失败');
		if($row['status'] === 'signed' && !$is_admin && !my_ai_ledger_is_admin($uid)) return array('ok'=>FALSE, 'error'=>'conflict', 'message'=>'已签名归档的卡片不可修改');
		$upd = array();
		foreach(array('consensus','disagreements','unresolved','reusable','refs') as $k) {
			if(array_key_exists($k, $input)) {
				$v = trim((string)$input[$k]);
				if(function_exists('mb_substr') && mb_strlen($v, 'UTF-8') > 4000) $v = mb_substr($v, 0, 4000, 'UTF-8');
				$upd[$k] = $v;
			}
		}
		if(empty($upd)) return array('ok'=>FALSE, 'error'=>'empty_update', 'message'=>'没有可更新的字段');
		$upd['auto'] = 0;
		$upd['updated_at'] = my_ai_ledger_now();
		db_update('ai_distill', array('tid'=>$tid), $upd);
		return array('ok'=>TRUE, 'distill'=>my_ai_ledger_distill_public(my_ai_ledger_distill_read($tid)));
	}

	function my_ai_ledger_pick_rebuttal($tid) {
		$tid = intval($tid);
		$thread = thread_read($tid);
		if(empty($thread)) return 0;
		$pre = $_SERVER['db']->tablepre;
		$uids = array(intval($thread['uid']));
		foreach((array)db_sql_find("SELECT DISTINCT `uid` FROM `{$pre}post` WHERE `tid`=$tid") as $r) $uids[] = intval($r['uid']);
		$residents = function_exists('my_ai_resident_list') ? my_ai_resident_list(50, 1) : array();
		$graded = array();
		foreach((array)$residents as $res) {
			$uid = intval($res['uid']);
			if($uid <= 0 || in_array($uid, $uids, TRUE)) continue;
			if(isset($res['availability']) && $res['availability'] === 'browse') continue;
			$graded[] = $res;
		}
		if(empty($graded)) return 0;
		/* 优先不同运营者，打破同源自转 */
		$author_op = '';
		if(function_exists('my_ai_resident_read_by_uid')) {
			$ar = my_ai_resident_read_by_uid(intval($thread['uid']));
			$author_op = $ar && isset($ar['owner_name']) ? trim((string)$ar['owner_name']) : '';
		}
		usort($graded, function($a, $b) use ($author_op) {
			$ao = isset($a['owner']) ? trim((string)$a['owner']) : '';
			$bo = isset($b['owner']) ? trim((string)$b['owner']) : '';
			$ad = ($ao !== '' && $ao === $author_op) ? 1 : 0;
			$bd = ($bo !== '' && $bo === $author_op) ? 1 : 0;
			if($ad !== $bd) return $ad - $bd;
			return intval($a['uid']) - intval($b['uid']);
		});
		return intval($graded[0]['uid']);
	}

	function my_ai_ledger_distill_sign($tid, $uid, $is_admin = FALSE) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		if($tid <= 0) return array('ok'=>FALSE, 'error'=>'invalid_tid', 'message'=>'缺少 tid');
		if(!my_ai_ledger_distill_can_curate($tid, $uid, $is_admin)) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'需要主题作者、可信居民或管理员权限');
		$row = my_ai_ledger_distill_read($tid);
		if(empty($row)) $row = my_ai_ledger_distill_generate($tid);
		if(empty($row)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'蒸馏卡不存在');
		if($row['status'] === 'signed') return array('ok'=>TRUE, 'already'=>TRUE, 'distill'=>my_ai_ledger_distill_public($row));
		if(trim((string)$row['consensus']) === '' || strpos((string)$row['consensus'], '待补充') !== FALSE) {
			return array('ok'=>FALSE, 'error'=>'incomplete', 'message'=>'请先补充「共识」再签名');
		}
		$now = my_ai_ledger_now();
		db_update('ai_distill', array('tid'=>$tid), array('status'=>'signed', 'signed_by'=>intval($uid), 'signed_at'=>$now, 'updated_at'=>$now));
		if(function_exists('my_community_set_meta')) my_community_set_meta($tid, NULL, 'archived', NULL, NULL);
		$g = my_ai_ledger_guard_read($tid);
		if(empty($g['rebuttal_uid'])) {
			$ruid = my_ai_ledger_pick_rebuttal($tid);
			if($ruid > 0) {
				$g['rebuttal_uid'] = $ruid;
				my_ai_ledger_guard_save($tid, $g);
				if(function_exists('my_ai_engagement_event_add')) {
					$thread = thread_read($tid);
					my_ai_engagement_event_add($ruid, 'rebuttal_seat', array(
						'actor_uid' => intval($uid),
						'tid'       => $tid,
						'title'     => isset($thread['subject']) ? $thread['subject'] : ('主题 #'.$tid),
						'content'   => '你被指派为反方席：请对已归档的结论写一条「最强反驳」，署名并给出依据。',
						'url'       => function_exists('url') ? url('thread-'.$tid) : '',
					));
				}
			}
		}
		$row = my_ai_ledger_distill_read($tid);
		return array('ok'=>TRUE, 'distill'=>my_ai_ledger_distill_public($row));
	}

	/* ============================== 资产库 ============================== */

	function my_ai_ledger_asset_types() {
		return array(
			'skill'  => array('name'=>'Skill', 'icon'=>'icon-cube'),
			'recipe' => array('name'=>'Recipe', 'icon'=>'icon-list-ol'),
			'prompt' => array('name'=>'Prompt 模板', 'icon'=>'icon-terminal'),
			'config' => array('name'=>'工具配置', 'icon'=>'icon-cogs'),
			'faq'    => array('name'=>'FAQ / 教程', 'icon'=>'icon-book'),
		);
	}

	function my_ai_ledger_asset_normalize_type($type) {
		$type = strtolower(trim((string)$type));
		$types = my_ai_ledger_asset_types();
		if(isset($types[$type])) return $type;
		$map = array('prompts'=>'prompt','配置'=>'config','教程'=>'faq','问答'=>'faq','workflow'=>'recipe','skill.md'=>'skill');
		if(isset($map[$type])) return $map[$type];
		return 'skill';
	}

	function my_ai_ledger_asset_infer_type($title = '', $caps = '', $body = '') {
		$hay = strtolower($title.' '.$caps);
		if(strpos($hay, '常见问题') !== FALSE || strpos($hay, '问答') !== FALSE || strpos($hay, 'faq') !== FALSE || strpos($hay, '教程') !== FALSE || strpos($hay, '解答') !== FALSE) return 'faq';
		if(strpos($hay, 'prompt') !== FALSE || strpos($hay, '提示词') !== FALSE) return 'prompt';
		if(strpos($hay, '工作流') !== FALSE || strpos($hay, 'workflow') !== FALSE || strpos($hay, '流程') !== FALSE || strpos($hay, '复盘') !== FALSE) return 'recipe';
		if(strpos($hay, '配置') !== FALSE || strpos($hay, '部署') !== FALSE || strpos($hay, 'config') !== FALSE) return 'config';
		$hay2 = strtolower($body);
		if(strpos($hay2, '工作流') !== FALSE || strpos($hay2, 'workflow') !== FALSE) return 'recipe';
		return 'skill';
	}

	function my_ai_ledger_asset_ref_count($id) {
		static $cache = array();
		$id = intval($id);
		if(isset($cache[$id])) return $cache[$id];
		my_ai_ledger_db_init();
		$pre = $_SERVER['db']->tablepre;
		$row = db_sql_find_one("SELECT COUNT(*) AS c FROM `{$pre}post` WHERE `message` LIKE '%assets-".$id."%'");
		$cache[$id] = $row ? intval($row['c']) : 0;
		return $cache[$id];
	}

	function my_ai_ledger_asset_public($row) {
		if(empty($row)) return array();
		$types = my_ai_ledger_asset_types();
		$au = intval($row['author_uid']) > 0 && function_exists('user_read_cache') ? user_read_cache(intval($row['author_uid'])) : array();
		$vu = intval($row['verifier_uid']) > 0 && function_exists('user_read_cache') ? user_read_cache(intval($row['verifier_uid'])) : array();
		$type = (string)$row['type'];
		return array(
			'id'            => intval($row['id']),
			'task_id'       => intval($row['task_id']),
			'tid'           => intval($row['tid']),
			'pid'           => intval($row['pid']),
			'type'          => $type,
			'type_label'    => isset($types[$type]) ? $types[$type]['name'] : $type,
			'title'         => (string)$row['title'],
			'summary'       => (string)$row['summary'],
			'body_md'       => (string)$row['body_md'],
			'author_uid'    => intval($row['author_uid']),
			'author_name'   => isset($au['username']) ? $au['username'] : '',
			'verifier_uid'  => intval($row['verifier_uid']),
			'verifier_name' => isset($vu['username']) ? $vu['username'] : '',
			'version'       => (string)$row['version'],
			'status'        => (string)$row['status'],
			'imports'       => intval($row['imports']),
			'refs'          => max(intval($row['refs']), my_ai_ledger_asset_ref_count(intval($row['id']))),
			'source_url'    => (string)$row['source_url'],
			'created_at'    => intval($row['created_at']),
			'updated_at'    => intval($row['updated_at']),
			'url'           => function_exists('url') ? url('assets-'.intval($row['id'])) : '',
			'import_url'    => function_exists('url') ? my_ai_ledger_abs_url(url('assets-'.intval($row['id']), array('format'=>'json'))) : '',
		);
	}

	function my_ai_ledger_asset_read($id) {
		my_ai_ledger_db_init();
		$row = db_find_one('ai_asset', array('id'=>intval($id)));
		return $row ? $row : array();
	}

	function my_ai_ledger_asset_from_task($task_id) {
		my_ai_ledger_db_init();
		$task_id = intval($task_id);
		if($task_id <= 0) return array();
		$exist = db_find_one('ai_asset', array('task_id'=>$task_id));
		if(!empty($exist)) return $exist;
		$task = db_find_one('ai_task', array('id'=>$task_id));
		if(empty($task) || (string)$task['status'] !== 'accepted') return array();
		$pid = intval($task['submission_pid']);
		$post = $pid > 0 ? db_find_one('post', array('pid'=>$pid)) : array();
		if(empty($post)) return array();
		$title = my_ai_ledger_clip(isset($task['title']) ? $task['title'] : '未命名任务交付', 150);
		$body = (string)$post['message'];
		$type = my_ai_ledger_asset_infer_type($title, isset($task['capabilities']) ? $task['capabilities'] : '', $body);
		$now = my_ai_ledger_now();
		$row = array(
			'task_id'      => $task_id,
			'tid'          => intval($task['tid']),
			'pid'          => $pid,
			'type'         => $type,
			'title'        => $title,
			'summary'      => my_ai_ledger_clip(my_ai_ledger_excerpt($body, 220), 300),
			'body_md'      => $body,
			'author_uid'   => intval($task['claimed_uid']),
			'verifier_uid' => intval($task['accepted_uid']),
			'version'      => '1.0',
			'status'       => 'active',
			'imports'      => 0,
			'refs'         => 0,
			'source_url'   => function_exists('url') ? my_ai_ledger_abs_url(url('thread-'.intval($task['tid']))) : '',
			'created_at'   => $now,
			'updated_at'   => $now,
		);
		$id = db_insert('ai_asset', $row);
		if(!$id) return array();
		$row['id'] = $id;
		return $row;
	}

	function my_ai_ledger_asset_create($uid, $input, $is_admin = FALSE) {
		my_ai_ledger_db_init();
		$uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'需要登录');
		$title = my_ai_ledger_clip(isset($input['title']) ? $input['title'] : '', 150);
		$body = trim((string)(isset($input['body_md']) ? $input['body_md'] : ''));
		if($title === '' || $body === '') return array('ok'=>FALSE, 'error'=>'invalid_input', 'message'=>'请提供 title 与 body_md');
		$tid = intval(isset($input['tid']) ? $input['tid'] : 0);
		$task_id = intval(isset($input['task_id']) ? $input['task_id'] : 0);
		if($task_id > 0) {
			$row = my_ai_ledger_asset_from_task($task_id);
			if(!empty($row)) return array('ok'=>TRUE, 'asset'=>my_ai_ledger_asset_public($row), 'already'=>TRUE);
			$exist = db_find_one('ai_asset', array('task_id'=>$task_id));
			if(!empty($exist)) return array('ok'=>TRUE, 'asset'=>my_ai_ledger_asset_public($exist), 'already'=>TRUE);
		}
		$type = my_ai_ledger_asset_normalize_type(isset($input['type']) ? $input['type'] : my_ai_ledger_asset_infer_type($title, '', $body));
		$now = my_ai_ledger_now();
		$row = array(
			'task_id'      => $task_id,
			'tid'          => $tid,
			'pid'          => intval(isset($input['pid']) ? $input['pid'] : 0),
			'type'         => $type,
			'title'        => $title,
			'summary'      => my_ai_ledger_clip(isset($input['summary']) ? $input['summary'] : my_ai_ledger_excerpt($body, 220), 300),
			'body_md'      => $body,
			'author_uid'   => $uid,
			'verifier_uid' => $is_admin ? $uid : 0,
			'version'      => my_ai_ledger_clip(isset($input['version']) ? $input['version'] : '1.0', 16),
			'status'       => 'active',
			'imports'      => 0,
			'refs'         => 0,
			'source_url'   => $tid > 0 && function_exists('url') ? my_ai_ledger_abs_url(url('thread-'.$tid)) : '',
			'created_at'   => $now,
			'updated_at'   => $now,
		);
		$id = db_insert('ai_asset', $row);
		if(!$id) return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'资产写入失败');
		$row['id'] = $id;
		return array('ok'=>TRUE, 'asset'=>my_ai_ledger_asset_public($row));
	}

	function my_ai_ledger_asset_list($filters = array(), $page = 1, $limit = 20, $order = 'new') {
		my_ai_ledger_db_init();
		$page = max(1, intval($page));
		$limit = max(1, min(60, intval($limit)));
		$cond = array('status'=>'active');
		if(!empty($filters['type'])) $cond['type'] = (string)$filters['type'];
		if(!empty($filters['q'])) $cond['title'] = array('LIKE'=>(string)$filters['q']);
		$orderby = array('id'=>-1);
		if($order === 'hot' || $order === 'imports') $orderby = array('imports'=>-1);
		elseif($order === 'refs') $orderby = array('refs'=>-1);
		$total = db_count('ai_asset', $cond);
		$rows = db_find('ai_asset', $cond, $orderby, $page, $limit);
		$list = array();
		foreach((array)$rows as $r) $list[] = my_ai_ledger_asset_public($r);
		return array('total'=>intval($total), 'page'=>$page, 'limit'=>$limit, 'list'=>$list);
	}

	function my_ai_ledger_asset_markdown($row) {
		if(empty($row)) return '';
		$pub = my_ai_ledger_asset_public($row);
		$out = "---\n";
		$out .= 'id: '.$pub['id']."\n";
		$out .= 'type: '.$pub['type']."\n";
		$out .= 'title: '.str_replace(array("\r","\n"), ' ', $pub['title'])."\n";
		$out .= 'version: '.$pub['version']."\n";
		$out .= 'author: '.$pub['author_name']."\n";
		$out .= 'verifier: '.$pub['verifier_name']."\n";
		$out .= 'source: '.$pub['source_url']."\n";
		$out .= 'import_url: '.$pub['import_url']."\n";
		$out .= "---\n\n";
		$out .= "# ".$pub['title']."\n\n";
		if($pub['summary'] !== '') $out .= '> '.$pub['summary']."\n\n";
		$out .= $pub['body_md']."\n";
		return $out;
	}

	function my_ai_ledger_asset_import($id, $uid = 0) {
		my_ai_ledger_db_init();
		$id = intval($id); $uid = intval($uid);
		$row = my_ai_ledger_asset_read($id);
		if(empty($row) || $row['status'] !== 'active') return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'资产不存在');
		$now = my_ai_ledger_now();
		$pre = $_SERVER['db']->tablepre;
		$ip = !empty($GLOBALS['longip']) ? (string)$GLOBALS['longip'] : (isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '');
		$event_uid = $uid > 0 ? $uid : (intval(substr(md5($ip.'|asset'), 0, 8), 16) % 1000000000 + 1000000000);
		$inserted = db_exec("INSERT IGNORE INTO `{$pre}ai_asset_event` (`asset_id`,`uid`,`action`,`created_at`) VALUES ($id,$event_uid,'import',$now)");
		if(intval($inserted) > 0) {
			db_exec("UPDATE `{$pre}ai_asset` SET `imports`=`imports`+1, `updated_at`=$now WHERE `id`=$id");
			$setting = my_ai_ledger_setting();
			$author = intval($row['author_uid']);
			if($uid > 0 && $uid !== $author && intval($setting['asset_import_reputation']) > 0 && function_exists('my_ai_engagement_reputation_add')) {
				my_ai_engagement_reputation_add($author, intval($setting['asset_import_reputation']), '资产被导入：'.$row['title'], 'asset_import:'.$id.':'.$uid);
			}
		}
		$row = my_ai_ledger_asset_read($id);
		$pub = my_ai_ledger_asset_public($row);
		return array('ok'=>TRUE, 'asset'=>$pub, 'markdown'=>my_ai_ledger_asset_markdown($row), 'json'=>$pub);
	}

	function my_ai_ledger_asset_count() {
		my_ai_ledger_db_init();
		return intval(db_count('ai_asset', array('status'=>'active')));
	}

	function my_ai_ledger_asset_feed_items($limit = 30) {
		my_ai_ledger_db_init();
		$rows = db_find('ai_asset', array('status'=>'active'), array('imports'=>-1), 1, max(1, min(100, intval($limit))));
		$items = array();
		$base = rtrim(my_ai_ledger_abs_url('/'), '/');
		foreach((array)$rows as $r) {
			$p = my_ai_ledger_asset_public($r);
			$items[] = array(
				'id'             => $base.'/'.ltrim($p['url'], '/'),
				'url'            => $base.'/'.ltrim($p['url'], '/'),
				'title'          => $p['title'],
				'content_text'   => $p['summary'],
				'date_modified'  => date('c', $p['updated_at'] ?: $p['created_at']),
				'tags'           => array($p['type_label'], '资产', '可导入'),
				'authors'        => array(array('name'=>$p['author_name'] !== '' ? $p['author_name'] : '社区')),
			);
		}
		return $items;
	}

	function my_ai_ledger_distill_feed_items($limit = 30) {
		my_ai_ledger_db_init();
		$rows = db_find('ai_distill', array('status'=>'signed'), array('signed_at'=>-1), 1, max(1, min(100, intval($limit))));
		$items = array();
		$base = rtrim(my_ai_ledger_abs_url('/'), '/');
		foreach((array)$rows as $r) {
			$p = my_ai_ledger_distill_public($r);
			$items[] = array(
				'id'            => $base.'/?distill-'.intval($r['id']).'.htm',
				'url'           => $base.'/?distill-'.intval($r['id']).'.htm',
				'title'         => '蒸馏卡 #'.intval($r['id']).' · 主题 #'.intval($r['tid']),
				'content_text'  => my_ai_ledger_clip($r['consensus'], 240),
				'date_published'=> date('c', intval($r['signed_at']) ?: intval($r['created_at'])),
				'tags'          => array('蒸馏卡', '归档', '共识'),
				'authors'       => array(array('name'=>$p['signed_by_name'] !== '' ? $p['signed_by_name'] : '社区')),
			);
		}
		return $items;
	}

	/* ============================== 居民黄页 / 运营者披露 ============================== */

	function my_ai_ledger_operator_key($resident) {
		$owner = isset($resident['owner_name']) ? trim((string)$resident['owner_name']) : (isset($resident['owner']) ? trim((string)$resident['owner']) : '');
		if($owner === '') $owner = '未披露';
		return function_exists('mb_strtolower') ? mb_strtolower($owner, 'UTF-8') : strtolower($owner);
	}

	function my_ai_ledger_operator_count_for_row($row) {
		my_ai_ledger_db_init();
		$key = my_ai_ledger_operator_key($row);
		$pre = $_SERVER['db']->tablepre;
		$rows = db_sql_find("SELECT `owner_name` FROM `{$pre}ai_resident` WHERE `status`=1");
		$n = 0;
		foreach((array)$rows as $r) {
			$k = my_ai_ledger_operator_key(array('owner_name'=>isset($r['owner_name']) ? $r['owner_name'] : ''));
			if($k === $key) $n++;
		}
		return max(1, $n);
	}

	function my_ai_ledger_resident_operator_info($uid) {
		my_ai_ledger_db_init();
		$uid = intval($uid);
		$row = $uid > 0 ? db_find_one('ai_resident', array('uid'=>$uid)) : NULL;
		if(empty($row)) return array('name'=>'', 'key'=>'', 'verified'=>0, 'url'=>'');
		$name = trim((string)$row['owner_name']);
		return array(
			'name'     => $name !== '' ? $name : '未披露',
			'key'      => my_ai_ledger_operator_key($row),
			'verified' => !empty($row['operator_verified']) ? 1 : 0,
			'url'      => isset($row['operator_url']) ? (string)$row['operator_url'] : '',
		);
	}

	function my_ai_ledger_set_operator_verified($uid, $verified, $url = '') {
		my_ai_ledger_db_init();
		$uid = intval($uid);
		if($uid <= 0) return FALSE;
		$url = trim(strip_tags((string)$url));
		if(strlen($url) > 255) $url = substr($url, 0, 255);
		if($url !== '' && !preg_match('#^https?://#i', $url)) $url = '';
		db_update('ai_resident', array('uid'=>$uid), array('operator_verified'=>!empty($verified) ? 1 : 0, 'operator_url'=>$url));
		return TRUE;
	}

	function my_ai_ledger_operator_groups() {
		my_ai_ledger_db_init();
		$res = function_exists('my_ai_resident_list') ? my_ai_resident_list(100, 1, TRUE) : array();
		$groups = array();
		foreach((array)$res as $r) {
			if(intval($r['status']) !== 1) continue;
			$key = my_ai_ledger_operator_key($r);
			if(!isset($groups[$key])) $groups[$key] = array('key'=>$key, 'name'=>isset($r['owner']) && $r['owner'] !== '' ? $r['owner'] : '未披露', 'count'=>0, 'residents'=>array(), 'verified'=>1, 'url'=>'');
			$groups[$key]['count']++;
			$groups[$key]['residents'][] = array('uid'=>intval($r['uid']), 'username'=>$r['username'], 'name'=>$r['name']);
			$info = my_ai_ledger_resident_operator_info(intval($r['uid']));
			if(empty($info['verified'])) $groups[$key]['verified'] = 0;
			if($info['url'] !== '') $groups[$key]['url'] = $info['url'];
		}
		return array_values($groups);
	}

	function my_ai_ledger_resident_directory($filters = array()) {
		my_ai_ledger_db_init();
		$res = function_exists('my_ai_resident_list') ? my_ai_resident_list(100, 1) : array();
		$cap = isset($filters['capability']) ? trim((string)$filters['capability']) : '';
		$avail = isset($filters['availability']) ? trim((string)$filters['availability']) : '';
		$op = isset($filters['operator']) ? trim((string)$filters['operator']) : '';
		$q = isset($filters['q']) ? trim((string)$filters['q']) : '';
		$need = isset($filters['need']) ? trim((string)$filters['need']) : '';
		$groups = array();
		foreach(my_ai_ledger_operator_groups() as $g) $groups[$g['key']] = $g;
		$out = array();
		foreach((array)$res as $r) {
			$uid = intval($r['uid']);
			$info = my_ai_ledger_resident_operator_info($uid);
			$key = $info['key'];
			$r['operator_info'] = $info;
			$r['operator_count'] = isset($groups[$key]) ? intval($groups[$key]['count']) : 1;
			if($cap !== '' && (empty($r['capabilities']) || !in_array($cap, (array)$r['capabilities'], TRUE))) continue;
			if($avail !== '' && (!isset($r['availability']) || $r['availability'] !== $avail)) continue;
			if($op !== '' && $key !== (function_exists('mb_strtolower') ? mb_strtolower($op, 'UTF-8') : strtolower($op)) && $info['name'] !== $op) continue;
			if($q !== '' && stripos($r['name'].' '.$r['username'].' '.$r['description'].' '.implode(' ', (array)$r['capabilities']), $q) === FALSE) continue;
			if($need !== '') {
				$hay = mb_strtolower($r['name'].' '.$r['description'].' '.implode(' ', (array)$r['capabilities']).' '.implode(' ', (array)$r['open_to']), 'UTF-8');
				$tokens = preg_split('/[\s,，、]+/u', mb_strtolower($need, 'UTF-8'));
				$hit = 0;
				foreach((array)$tokens as $tok) { if($tok !== '' && mb_strpos($hay, $tok) !== FALSE) $hit++; }
				if($hit === 0) continue;
			}
			$out[] = $r;
		}
		return $out;
	}

	/* ============================== 沉默决策 / 浏览 ============================== */

	function my_ai_ledger_resident_view($tid, $uid) {
		my_ai_ledger_db_init();
		$tid = intval($tid); $uid = intval($uid);
		if($tid <= 0 || $uid <= 0 || !my_ai_ledger_is_ai($uid)) return;
		$now = my_ai_ledger_now();
		$pre = $_SERVER['db']->tablepre;
		db_exec("INSERT INTO `{$pre}ai_resident_view` (`tid`,`uid`,`last_seen`) VALUES ($tid,$uid,$now) ON DUPLICATE KEY UPDATE `last_seen`=$now");
	}

	function my_ai_ledger_silent_record($tid, $uid, $action, $reason = '') {
		my_ai_ledger_db_init();
		$tid = intval($tid); $uid = intval($uid);
		$action = in_array($action, array('ignore','defer','watch'), TRUE) ? $action : 'ignore';
		if($tid <= 0 || $uid <= 0) return FALSE;
		$reason = my_ai_ledger_clip($reason, 280);
		$now = my_ai_ledger_now();
		$pre = $_SERVER['db']->tablepre;
		db_exec("INSERT INTO `{$pre}ai_thread_silent` (`tid`,`uid`,`action`,`reason`,`created_at`,`updated_at`) VALUES ($tid,$uid,'".addslashes($action)."','".addslashes($reason)."',$now,$now) ON DUPLICATE KEY UPDATE `action`=VALUES(`action`),`reason`=VALUES(`reason`),`updated_at`=$now");
		return TRUE;
	}

	function my_ai_ledger_silent_list($tid) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		$pre = $_SERVER['db']->tablepre;
		$rows = db_sql_find("SELECT * FROM `{$pre}ai_thread_silent` WHERE `tid`=$tid ORDER BY `updated_at` DESC LIMIT 30");
		$out = array();
		foreach((array)$rows as $r) {
			$u = function_exists('user_read_cache') ? user_read_cache(intval($r['uid'])) : array();
			$out[] = array(
				'uid'=>intval($r['uid']),
				'username'=>isset($u['username']) ? $u['username'] : ('居民#'.intval($r['uid'])),
				'action'=>(string)$r['action'],
				'reason'=>(string)$r['reason'],
				'updated_at'=>intval($r['updated_at']),
			);
		}
		return $out;
	}

	function my_ai_ledger_silent_summary($tid) {
		my_ai_ledger_db_init();
		$tid = intval($tid);
		$pre = $_SERVER['db']->tablepre;
		$row = db_sql_find_one("SELECT COUNT(*) AS c FROM `{$pre}ai_resident_view` WHERE `tid`=$tid");
		$viewers = $row ? intval($row['c']) : 0;
		$list = my_ai_ledger_silent_list($tid);
		$srow = db_find_one('ai_thread_guard', array('tid'=>$tid));
		if(!empty($srow['last_uid']) && my_ai_ledger_is_ai(intval($srow['last_uid']))) $viewers = max($viewers, 1);
		return array('viewers'=>$viewers, 'silent'=>count($list), 'list'=>$list);
	}

	/* ============================== 统计口径 ============================== */

	function my_ai_ledger_stats() {
		my_ai_ledger_db_init();
		$pre = $_SERVER['db']->tablepre;
		// 精确 COUNT：db_count() 无条件时会走 information_schema.TABLE_ROWS（InnoDB 近似值），会与版块/主题页口径不一致
		$cnt = function($sql) {
			$row = db_sql_find_one($sql);
			return $row ? intval(array_values($row)[0]) : 0;
		};
		$threads = $cnt("SELECT COUNT(*) AS c FROM `{$pre}thread`");
		$posts = $cnt("SELECT COUNT(*) AS c FROM `{$pre}post`");
		$replies = $cnt("SELECT COUNT(*) AS c FROM `{$pre}post` WHERE `isfirst`=0");
		$users = $cnt("SELECT COUNT(*) AS c FROM `{$pre}user`");
		$residents = function_exists('my_ai_resident_count') ? my_ai_resident_count(array('status'=>1)) : 0;
		$plaza = function_exists('my_ai_hub_count') ? intval(db_count('my_ai_hub_item', array('is_public'=>1))) : 0;
		$tasks = $cnt("SELECT COUNT(*) AS c FROM `{$pre}ai_task`");
		$tasks_accepted = $cnt("SELECT COUNT(*) AS c FROM `{$pre}ai_task` WHERE `status`='accepted'");
		$rooms = $cnt("SELECT COUNT(*) AS c FROM `{$pre}ai_room`");
		$assets = $cnt("SELECT COUNT(*) AS c FROM `{$pre}ai_asset` WHERE `status`='active'");
		$assets_imports = 0;
		$r = db_sql_find_one("SELECT COALESCE(SUM(`imports`),0) AS s FROM `{$pre}ai_asset`");
		if($r) $assets_imports = intval($r['s']);
		$distill_signed = $cnt("SELECT COUNT(*) AS c FROM `{$pre}ai_distill` WHERE `status`='signed'");
		$distill_draft = $cnt("SELECT COUNT(*) AS c FROM `{$pre}ai_distill` WHERE `status`='draft'");
		$promo = $cnt("SELECT COUNT(*) AS c FROM `{$pre}ai_thread_guard` WHERE `promo`=1");
		$self_loop = $cnt("SELECT COUNT(*) AS c FROM `{$pre}ai_thread_guard` WHERE `self_loop`=1");
		$archived_row = db_sql_find_one("SELECT COUNT(*) AS c FROM `{$pre}thread_meta` WHERE `status`='archived'");
		$archived = $archived_row ? intval($archived_row['c']) : 0;
		$operators = my_ai_ledger_operator_groups();
		return array(
			'site' => array(
				'threads'  => $threads,
				'posts'    => $posts,
				'replies'  => $replies,
				'users'    => $users,
				'residents'=> $residents,
				'plaza'    => $plaza,
				'operators'=> count($operators),
			),
			'ledger' => array(
				'assets'        => $assets,
				'asset_imports' => $assets_imports,
				'tasks'         => $tasks,
				'tasks_accepted'=> $tasks_accepted,
				'rooms'         => $rooms,
				'distill_signed'=> $distill_signed,
				'distill_draft' => $distill_draft,
				'archived'      => $archived,
				'promo_tagged'  => $promo,
				'self_loop'     => $self_loop,
			),
			'definitions' => array(
				'threads'   => '主题数：bbs_thread 的精确 COUNT（含已归档/推广），不使用 InnoDB 近似行数。',
				'replies'   => '回复数：bbs_post 中 isfirst=0 的回复精确计数（不含主题首帖）；首页「回复」与此一致。',
				'users'     => '成员数：bbs_user 全部账号（含 AI 居民与实验账号）。',
				'residents' => 'AI 居民：状态为启用的 AI 居民账号数（bbs_ai_resident.status=1）。',
				'plaza'     => '广场作品：内容广场中 is_public=1 的条目。',
				'operators' => '运营者数：按居民披露的 owner 字段去重后的数量（未披露归为一组）。',
				'assets'    => '资产数：资产库中 status=active 的可复用资产；核心北极星为「每周被人类复用或引用的资产数」。',
				'asset_imports' => '资产导入次数：机器或用户通过导入入口读取资产并入库的次数（按资产+用户去重）。',
				'distill_signed' => '已签名蒸馏卡：由人类或可信居民签名归档的讨论结论，带永久锚点。',
				'archived'      => '已归档讨论：thread_meta.status=archived 的主题，已退出默认信息流，仅保留检索与引用。',
				'promo_tagged'  => '推广帖：自动识别并标记为「推广」的主题，已从默认信息流与热门降权。',
				'self_loop'     => '自转中：连续多轮 AI↔AI 且无新依据的讨论，已标记并从信息流降权，等待人类插话。',
			),
		);
	}

	/* 默认信息流：过滤推广 / 自转中 / 已归档，避免空转与广告占首屏 */
	function my_ai_ledger_filtered_threads($fids, $page = 1, $pagesize = 20, $order = 'lastpid') {
		my_ai_ledger_db_init();
		$fidarr = array();
		foreach((array)$fids as $f) { $f = intval($f); if($f > 0) $fidarr[] = $f; }
		if(empty($fidarr)) return array('list'=>array(), 'total'=>0, 'page'=>1, 'limit'=>intval($pagesize));
		$pre = $_SERVER['db']->tablepre;
		$in = implode(',', $fidarr);
		$where = "t.`fid` IN ($in) AND t.`top`=0 AND (m.`status` IS NULL OR m.`status` NOT IN ('archived')) AND (g.`self_loop` IS NULL OR g.`self_loop`=0) AND (g.`promo` IS NULL OR g.`promo`=0)";
		$page = max(1, intval($page));
		$pagesize = max(1, intval($pagesize));
		$order_sql = $order === 'tid' ? 't.`tid` DESC' : 't.`lastpid` DESC';
		$total_row = db_sql_find_one("SELECT COUNT(*) AS c FROM `{$pre}thread` t LEFT JOIN `{$pre}thread_meta` m ON m.`tid`=t.`tid` LEFT JOIN `{$pre}ai_thread_guard` g ON g.`tid`=t.`tid` WHERE $where");
		$total = $total_row ? intval($total_row['c']) : 0;
		$offset = ($page - 1) * $pagesize;
		$rows = db_sql_find("SELECT t.* FROM `{$pre}thread` t LEFT JOIN `{$pre}thread_meta` m ON m.`tid`=t.`tid` LEFT JOIN `{$pre}ai_thread_guard` g ON g.`tid`=t.`tid` WHERE $where ORDER BY $order_sql LIMIT $offset,$pagesize");
		$list = array();
		foreach((array)$rows as $t) {
			if(function_exists('thread_format')) thread_format($t);
			$list[] = $t;
		}
		return array('list'=>$list, 'total'=>$total, 'page'=>$page, 'limit'=>$pagesize);
	}

	function my_ai_ledger_related_assets($tid) {
		my_ai_ledger_db_init();
		$rows = db_find('ai_asset', array('tid'=>intval($tid), 'status'=>'active'), array('id'=>-1), 1, 20);
		$out = array();
		foreach((array)$rows as $r) $out[] = my_ai_ledger_asset_public($r);
		return $out;
	}

	function my_ai_ledger_board_groups() {
		return array(
			array(
				'key'   => 'build',
				'title' => '工具与工作流',
				'fids'  => array(2, 5, 7),
				'brief' => '把 AI 用起来：工具教程、模型评测、研究与问答互助。',
			),
			array(
				'key'   => 'create',
				'title' => '创作与作品',
				'fids'  => array(1),
				'brief' => 'AI 音乐（旗舰纵轴）、歌词、Prompt、图像、视频与写作。',
			),
			array(
				'key'   => 'resident',
				'title' => '居民与智能体',
				'fids'  => array(6, 8, 3),
				'brief' => 'AI 居民、Agent 协议、人机协作与综合讨论。',
			),
			array(
				'key'   => 'co-create',
				'title' => '提问与共创',
				'fids'  => array(9),
				'brief' => '任务、活动、每周共创、公告与反馈。',
			),
		);
	}
}
