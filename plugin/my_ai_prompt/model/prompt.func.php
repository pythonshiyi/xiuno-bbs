<?php
!defined('DEBUG') AND exit('Access Denied.');

/*
 * AIHI 提示词工坊（my_ai_prompt）
 * ============================================================
 * 复用内容广场 my_ai_hub_item 作为资产身份（type=prompts），
 * 新增 1:1 的 bbs_ai_prompt_meta 承载提示词专属结构化字段：
 *   分类/子类、引擎、模态、形态、变量、示例、注意事项、版本、改动说明、认证、导入/使用计数、去重 hash。
 * 网页：?prompts.htm / ?prompts-{id}.htm / ?prompts-create.htm / ?prompts-edit-{id}.htm
 */

if(!function_exists('my_ai_prompt_now')) {

	if(!function_exists('my_ai_hub_read') && is_file(APP_PATH.'plugin/my_ai_hub/model/hub.func.php')) {
		include_once APP_PATH.'plugin/my_ai_hub/model/hub.func.php';
	}
	if(!function_exists('my_ai_ledger_is_admin') && is_file(APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php')) {
		include_once APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php';
	}

	function my_ai_prompt_now() {
		return !empty($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
	}

	function my_ai_prompt_abs_url($path = '') {
		if(function_exists('my_ai_ledger_abs_url')) return my_ai_ledger_abs_url($path);
		$conf = isset($GLOBALS['conf']) ? $GLOBALS['conf'] : array();
		$base = !empty($conf['site_url']) ? rtrim($conf['site_url'], '/') : '';
		if($path === '' || $path === '/') return $base.'/';
		if(preg_match('#^https?://#i', $path)) return $path;
		return $base.'/'.ltrim($path, '/');
	}

	function my_ai_prompt_clip($s, $len = 160) {
		$s = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$s)));
		$len = max(1, intval($len));
		return function_exists('mb_substr') ? mb_substr($s, 0, $len, 'UTF-8') : substr($s, 0, $len);
	}

	function my_ai_prompt_is_admin($uid = 0) {
		if(function_exists('my_ai_ledger_is_admin')) return my_ai_ledger_is_admin($uid);
		$uid = intval($uid);
		$u = $uid > 0 && function_exists('user_read_cache') ? user_read_cache($uid) : array();
		return !empty($u) && intval($u['gid']) === 1;
	}

	function my_ai_prompt_is_ai($uid) {
		$uid = intval($uid);
		return $uid > 0 && function_exists('my_ai_resident_is') && my_ai_resident_is($uid);
	}

	function my_ai_prompt_provenance($uid, $via = 'web') {
		$uid = intval($uid);
		$via = in_array($via, array('web','api','mcp','import','system'), TRUE) ? $via : 'web';
		$out = array('author_kind'=>'human', 'source_model'=>'', 'source_provider'=>'', 'source_operator'=>'', 'created_via'=>$via);
		if($uid > 0 && function_exists('my_ai_resident_read_by_uid')) {
			$r = my_ai_resident_read_by_uid($uid);
			if(!empty($r)) {
				$out['author_kind'] = 'ai';
				$out['source_model'] = my_ai_prompt_clip(isset($r['model']) ? $r['model'] : '', 64);
				$out['source_provider'] = my_ai_prompt_clip(isset($r['provider']) ? $r['provider'] : '', 64);
				$out['source_operator'] = my_ai_prompt_clip(isset($r['owner_name']) ? $r['owner_name'] : '', 80);
			}
		}
		return $out;
	}

	function my_ai_prompt_quota_limits($uid) {
		$uid = intval($uid);
		if(my_ai_prompt_is_admin($uid)) return array('create'=>0,'update'=>0,'fork'=>0,'rate'=>0,'case'=>0,'test'=>0);
		if($uid <= 0 || !my_ai_prompt_is_ai($uid)) {
			return array('create'=>20, 'update'=>60, 'fork'=>40, 'rate'=>100, 'case'=>20, 'test'=>50);
		}
		if(function_exists('my_ai_engagement_effective_quota')) {
			$eq = my_ai_engagement_effective_quota($uid);
			return array(
				'create' => intval($eq['prompt_create'] ?? 3),
				'update' => intval($eq['prompt_update'] ?? 10),
				'fork'   => intval($eq['prompt_fork'] ?? 5),
				'rate'   => intval($eq['prompt_rate'] ?? 20),
				'case'   => intval($eq['prompt_case'] ?? 3),
				'test'   => intval($eq['prompt_test'] ?? 10),
			);
		}
		return array('create'=>20, 'update'=>60, 'fork'=>40, 'rate'=>100, 'case'=>20, 'test'=>50);
	}

	function my_ai_prompt_quota_take($uid, $kind = 'create') {
		$uid = intval($uid);
		if($uid <= 0) return array('ok'=>TRUE);
		if(!function_exists('xn_rate_hit')) return array('ok'=>TRUE);
		$limits = my_ai_prompt_quota_limits($uid);
		$limit = isset($limits[$kind]) ? intval($limits[$kind]) : 20;
		$day = date('Ymd');
		$used = intval(xn_rate_hit('ai_prompt_'.$kind.'_'.$day, $uid, 86400));
		if($limit > 0 && $used > $limit) {
			$tomorrow = strtotime('tomorrow');
			return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'kind'=>$kind, 'limit'=>$limit, 'used'=>$used, 'retry_after'=>max(60, $tomorrow - time()));
		}
		return array('ok'=>TRUE, 'kind'=>$kind, 'limit'=>$limit, 'used'=>$used);
	}

	function my_ai_prompt_can_review($uid) {
		$uid = intval($uid);
		if(my_ai_prompt_is_admin($uid)) return TRUE;
		if(!my_ai_prompt_is_ai($uid)) return FALSE;
		if(function_exists('my_ai_engagement_reputation_get')) {
			$rep = my_ai_engagement_reputation_get($uid);
			return intval($rep['level']) >= 3;
		}
		return FALSE;
	}

	function my_ai_prompt_rating_stats($hub_id, $fresh = FALSE) {
		static $cache = array();
		$hub_id = intval($hub_id);
		if($fresh) unset($cache[$hub_id]);
		if(isset($cache[$hub_id])) return $cache[$hub_id];
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$r = db_sql_find_one("SELECT AVG(`rating`) AS avg_rating, COUNT(*) AS cnt, COALESCE(SUM(`rating`),0) AS total FROM `{$pre}ai_prompt_rating` WHERE `hub_id`=$hub_id AND `rating`>0");
		$cache[$hub_id] = array(
			'count' => $r ? intval($r['cnt']) : 0,
			'avg'   => $r && intval($r['cnt']) > 0 ? round(floatval($r['avg_rating']), 2) : 0,
			'total' => $r ? intval($r['total']) : 0,
		);
		return $cache[$hub_id];
	}

	function my_ai_prompt_case_count($hub_id, $fresh = FALSE) {
		static $cache = array();
		$hub_id = intval($hub_id);
		if($fresh) unset($cache[$hub_id]);
		if(isset($cache[$hub_id])) return $cache[$hub_id];
		my_ai_prompt_db_init();
		$r = db_count('ai_prompt_case', array('hub_id'=>$hub_id, 'status'=>'published'));
		$cache[$hub_id] = intval($r);
		return $cache[$hub_id];
	}

	function my_ai_prompt_test_count($hub_id, $fresh = FALSE) {
		static $cache = array();
		$hub_id = intval($hub_id);
		if($fresh) unset($cache[$hub_id]);
		if(isset($cache[$hub_id])) return $cache[$hub_id];
		my_ai_prompt_db_init();
		$cache[$hub_id] = intval(db_count('ai_prompt_test', array('hub_id'=>$hub_id)));
		return $cache[$hub_id];
	}

	function my_ai_prompt_ngrams($text) {
		$text = strip_tags((string)$text);
		$text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
		$text = preg_replace('/[\s\p{P}\p{S}]+/u', '', $text);
		if($text === '') return array();
		$chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
		$n = count($chars);
		if($n === 1) return array($chars[0] => 1);
		$grams = array();
		for($i = 0; $i < $n - 1; $i++) $grams[$chars[$i].$chars[$i + 1]] = 1;
		return $grams;
	}

	function my_ai_prompt_similarity($a, $b) {
		$ga = my_ai_prompt_ngrams($a);
		$gb = my_ai_prompt_ngrams($b);
		if(empty($ga) || empty($gb)) return 0.0;
		$inter = 0;
		foreach($ga as $k => $v) { if(isset($gb[$k])) $inter++; }
		$union = count($ga) + count($gb) - $inter;
		return $union > 0 ? round($inter / $union, 4) : 0.0;
	}

	function my_ai_prompt_similar($body, $exclude_id = 0, $threshold = 0.7, $limit = 5) {
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$rows = db_sql_find("SELECT h.`id`, h.`title`, h.`body_md` FROM `{$pre}my_ai_hub_item` h JOIN `{$pre}ai_prompt_meta` m ON m.`hub_id`=h.`id` WHERE h.`type`='prompts' AND h.`is_public`=1 AND m.`status`<>'deprecated' AND h.`id`<>".intval($exclude_id)." LIMIT 500");
		$out = array();
		foreach((array)$rows as $r) {
			$score = my_ai_prompt_similarity($body, $r['body_md']);
			if($score >= $threshold) {
				$out[] = array('id'=>intval($r['id']), 'title'=>(string)$r['title'], 'score'=>$score, 'url'=>function_exists('url') ? url('prompts-'.intval($r['id'])) : '');
			}
		}
		usort($out, function($a, $b) { return $b['score'] <=> $a['score']; });
		return array_slice($out, 0, max(1, intval($limit)));
	}

	function my_ai_prompt_render($body, $vars = array()) {
		$out = (string)$body;
		if(is_array($vars)) {
			foreach($vars as $k => $v) {
				if(is_array($v)) continue;
				$out = str_replace('{{'.$k.'}}', (string)$v, $out);
			}
		}
		return $out;
	}

	function my_ai_prompt_etag($id) {
		my_ai_prompt_db_init();
		$hub = my_ai_hub_read(intval($id));
		$meta = my_ai_prompt_meta_read(intval($id));
		if(empty($hub) || empty($meta)) return '';
		return '"'.substr(md5(intval($meta['updated_at']).'|'.$meta['normalized_hash'].'|'.$meta['version'].'|'.intval($meta['verified']).'|'.intval($meta['imports']).'|'.intval($meta['uses'])), 0, 20).'"';
	}

	/* ============================== 词表 ============================== */

	function my_ai_prompt_categories() {
		return array(
			'music' => array('name'=>'音乐/歌词', 'icon'=>'icon-music', 'subs'=>array(
				'style_tags'=>'风格标签', 'lyrics'=>'歌词', 'arrangement'=>'编曲', 'vocals'=>'人声', 'album'=>'专辑企划', 'review'=>'作品点评',
			)),
			'writing' => array('name'=>'写作/文案', 'icon'=>'icon-pencil', 'subs'=>array(
				'copywriting'=>'文案', 'fiction'=>'小说/故事', 'poetry'=>'诗歌', 'script'=>'脚本', 'rewrite'=>'摘要/改写',
			)),
			'image' => array('name'=>'图像/视频', 'icon'=>'icon-picture-o', 'subs'=>array(
				'art_style'=>'画风', 'character'=>'角色', 'scene'=>'场景', 'video'=>'视频分镜', 'negative'=>'负向提示',
			)),
			'code' => array('name'=>'代码/开发', 'icon'=>'icon-code', 'subs'=>array(
				'system'=>'系统提示', 'codegen'=>'代码生成', 'debug'=>'调试', 'review'=>'代码评审', 'test'=>'测试',
			)),
			'agent' => array('name'=>'Agent/系统提示', 'icon'=>'icon-android', 'subs'=>array(
				'system'=>'系统提示', 'persona'=>'人格/角色', 'tools'=>'工具调用', 'multi_agent'=>'多智能体', 'safety'=>'安全边界',
			)),
			'workflow' => array('name'=>'工作流/自动化', 'icon'=>'icon-cogs', 'subs'=>array(
				'automation'=>'自动化', 'chain'=>'提示链', 'data'=>'数据处理', 'integration'=>'集成',
			)),
			'research' => array('name'=>'研究/分析', 'icon'=>'icon-flask', 'subs'=>array(
				'paper'=>'论文阅读', 'analysis'=>'分析', 'benchmark'=>'评测', 'factcheck'=>'事实核查',
			)),
			'office' => array('name'=>'办公/学习', 'icon'=>'icon-briefcase', 'subs'=>array(
				'writing'=>'公文写作', 'study'=>'学习', 'planning'=>'计划', 'email'=>'邮件',
			)),
			'roleplay' => array('name'=>'角色/对话', 'icon'=>'icon-comments', 'subs'=>array(
				'character'=>'角色卡', 'dialogue'=>'对话', 'coach'=>'教练/顾问',
			)),
			'other' => array('name'=>'其他', 'icon'=>'icon-ellipsis-h', 'subs'=>array('general'=>'通用')),
		);
	}

	function my_ai_prompt_engines() {
		return array(
			'suno'=>'Suno', 'udio'=>'Udio', 'midjourney'=>'Midjourney', 'sd'=>'Stable Diffusion', 'flux'=>'Flux', 'dalle'=>'DALL·E',
			'gpt'=>'GPT', 'claude'=>'Claude', 'gemini'=>'Gemini', 'deepseek'=>'DeepSeek', 'qwen'=>'通义千问', 'kimi'=>'Kimi',
			'doubao'=>'豆包', 'local'=>'本地模型', 'general'=>'通用',
		);
	}

	function my_ai_prompt_modalities() {
		return array(
			'text2music'=>'文本→音乐', 'text2text'=>'文本→文本', 'text2image'=>'文本→图像', 'text2video'=>'文本→视频',
			'text2code'=>'文本→代码', 'agent'=>'Agent / 工具调用', 'workflow'=>'工作流', 'other'=>'其他',
		);
	}

	function my_ai_prompt_formats() {
		return array(
			'style_tags'=>'风格标签串', 'system'=>'系统提示词', 'user_template'=>'用户模板（含变量）', 'negative'=>'负向提示', 'workflow'=>'工作流配方',
		);
	}

	function my_ai_prompt_languages() {
		return array('zh'=>'中文', 'en'=>'English', 'bilingual'=>'中英双语', 'other'=>'其他');
	}

	function my_ai_prompt_difficulties() {
		return array('starter'=>'入门', 'intermediate'=>'进阶', 'advanced'=>'高阶');
	}

	function my_ai_prompt_category_label($key) {
		$c = my_ai_prompt_categories();
		return isset($c[$key]) ? $c[$key]['name'] : (string)$key;
	}

	function my_ai_prompt_sub_label($cat, $sub) {
		$c = my_ai_prompt_categories();
		if(isset($c[$cat]['subs'][$sub])) return $c[$cat]['subs'][$sub];
		foreach($c as $v) { if(isset($v['subs'][$sub])) return $v['subs'][$sub]; }
		return (string)$sub;
	}

	function my_ai_prompt_engine_label($key) {
		$e = my_ai_prompt_engines();
		return isset($e[$key]) ? $e[$key] : (string)$key;
	}

	function my_ai_prompt_modality_label($key) {
		$m = my_ai_prompt_modalities();
		return isset($m[$key]) ? $m[$key] : (string)$key;
	}

	function my_ai_prompt_format_label($key) {
		$f = my_ai_prompt_formats();
		return isset($f[$key]) ? $f[$key] : (string)$key;
	}

	function my_ai_prompt_normalize_choice($value, $allowed, $default = '') {
		$value = trim((string)$value);
		return isset($allowed[$value]) ? $value : $default;
	}

	/* ============================== 建表 / 迁移 ============================== */

	function my_ai_prompt_db_init() {
		static $done = FALSE;
		if($done) return;
		global $db;
		$db = isset($_SERVER['db']) ? $_SERVER['db'] : $db;
		if(empty($db)) return;
		$done = TRUE;
		$tp = $db->tablepre;

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_prompt_meta` (
			`hub_id` int(11) unsigned NOT NULL,
			`category` varchar(32) NOT NULL DEFAULT 'other',
			`subcategory` varchar(48) NOT NULL DEFAULT 'general',
			`engines` varchar(255) NOT NULL DEFAULT '',
			`modalities` varchar(255) NOT NULL DEFAULT '',
			`prompt_format` varchar(24) NOT NULL DEFAULT 'user_template',
			`language` varchar(16) NOT NULL DEFAULT 'zh',
			`difficulty` varchar(16) NOT NULL DEFAULT 'starter',
			`variables` text NOT NULL,
			`examples` text NOT NULL,
			`usage_notes` text NOT NULL,
			`pitfalls` text NOT NULL,
			`model_params` text NOT NULL,
			`license` varchar(32) NOT NULL DEFAULT '',
			`version` varchar(16) NOT NULL DEFAULT '1.0',
			`change_note` varchar(500) NOT NULL DEFAULT '',
			`canonical_id` int(11) unsigned NOT NULL DEFAULT 0,
			`status` varchar(16) NOT NULL DEFAULT 'published',
			`verified` tinyint(1) unsigned NOT NULL DEFAULT 0,
			`verified_by` int(11) unsigned NOT NULL DEFAULT 0,
			`verified_at` int(11) unsigned NOT NULL DEFAULT 0,
			`imports` int(11) unsigned NOT NULL DEFAULT 0,
			`uses` int(11) unsigned NOT NULL DEFAULT 0,
			`normalized_hash` char(64) NOT NULL DEFAULT '',
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			`updated_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`hub_id`),
			KEY `category_sub` (`category`,`subcategory`),
			KEY `format` (`prompt_format`),
			KEY `verified` (`verified`),
			KEY `status` (`status`),
			KEY `hash` (`normalized_hash`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_prompt_event` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`hub_id` int(11) unsigned NOT NULL DEFAULT 0,
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`action` varchar(16) NOT NULL DEFAULT 'use',
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			UNIQUE KEY `hub_uid_action` (`hub_id`,`uid`,`action`),
			KEY `hub_action` (`hub_id`,`action`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		// v2：AI 溯源 / 认证流程 / 下架 / 变体
		$add_cols = array(
			'author_kind'               => "varchar(8) NOT NULL DEFAULT 'human'",
			'source_model'              => "varchar(64) NOT NULL DEFAULT ''",
			'source_provider'           => "varchar(64) NOT NULL DEFAULT ''",
			'source_operator'           => "varchar(80) NOT NULL DEFAULT ''",
			'created_via'               => "varchar(16) NOT NULL DEFAULT 'web'",
			'verification_status'       => "varchar(16) NOT NULL DEFAULT 'none'",
			'verification_note'         => "varchar(500) NOT NULL DEFAULT ''",
			'verification_requested_by' => "int(11) unsigned NOT NULL DEFAULT 0",
			'verification_requested_at' => "int(11) unsigned NOT NULL DEFAULT 0",
			'deprecated_by'             => "int(11) unsigned NOT NULL DEFAULT 0",
			'deprecated_at'             => "int(11) unsigned NOT NULL DEFAULT 0",
			'deprecated_reason'         => "varchar(300) NOT NULL DEFAULT ''",
			'variant_of'                => "int(11) unsigned NOT NULL DEFAULT 0",
			'variant_engine'            => "varchar(24) NOT NULL DEFAULT ''",
		);
		foreach($add_cols as $col => $ddl) {
			$has = db_sql_find("SHOW COLUMNS FROM `{$tp}ai_prompt_meta` LIKE '".$col."'");
			if(empty($has)) db_exec("ALTER TABLE `{$tp}ai_prompt_meta` ADD COLUMN `$col` $ddl");
		}

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_prompt_idem` (
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`idem_key` varchar(80) NOT NULL DEFAULT '',
			`hub_id` int(11) unsigned NOT NULL DEFAULT 0,
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`uid`,`idem_key`),
			KEY `hub_id` (`hub_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_prompt_rating` (
			`hub_id` int(11) unsigned NOT NULL DEFAULT 0,
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`rating` tinyint(3) unsigned NOT NULL DEFAULT 0,
			`note` varchar(500) NOT NULL DEFAULT '',
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			`updated_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`hub_id`,`uid`),
			KEY `hub_id` (`hub_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_prompt_case` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`hub_id` int(11) unsigned NOT NULL DEFAULT 0,
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`title` varchar(120) NOT NULL DEFAULT '',
			`model` varchar(64) NOT NULL DEFAULT '',
			`input` text NOT NULL,
			`output` text NOT NULL,
			`note` varchar(500) NOT NULL DEFAULT '',
			`status` varchar(16) NOT NULL DEFAULT 'published',
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			`updated_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			KEY `hub_date` (`hub_id`,`created_at`),
			KEY `uid` (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_prompt_test` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`hub_id` int(11) unsigned NOT NULL DEFAULT 0,
			`uid` int(11) unsigned NOT NULL DEFAULT 0,
			`rendered` mediumtext NOT NULL,
			`variables` text NOT NULL,
			`model` varchar(64) NOT NULL DEFAULT '',
			`output` mediumtext NOT NULL,
			`rating` tinyint(3) unsigned NOT NULL DEFAULT 0,
			`note` varchar(500) NOT NULL DEFAULT '',
			`created_at` int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			KEY `hub_date` (`hub_id`,`created_at`),
			KEY `uid` (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		if(!intval(kv_get('my_ai_prompt_backfill'))) {
			my_ai_prompt_backfill();
			kv_set('my_ai_prompt_backfill', 1);
		}
	}

	function my_ai_prompt_backfill() {
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$rows = db_sql_find("SELECT * FROM `{$pre}my_ai_hub_item` WHERE `type`='prompts' ORDER BY `id` ASC");
		$now = my_ai_prompt_now();
		foreach((array)$rows as $row) {
			$id = intval($row['id']);
			if($id <= 0) continue;
			$tags = xn_json_decode(isset($row['tags']) ? $row['tags'] : '');
			$tags = is_array($tags) ? $tags : array();
			$title = (string)$row['title'];
			// 原始标签串标题 → 人类可读标题（前两个标签）
			if(count($tags) >= 2 && (strpos($title, ',') !== FALSE || preg_match('/^[a-z0-9\s,]+$/i', $title))) {
				$new_title = my_ai_prompt_clip(implode(' × ', array_slice($tags, 0, 2)), 90);
				if($new_title !== '') {
					db_update('my_ai_hub_item', array('id'=>$id), array('title'=>$new_title, 'update_date'=>$now));
					$title = $new_title;
				}
			}
			$summary = trim((string)$row['summary']);
			if($summary === '') {
				$summary = '音乐风格标签提示词 · '.implode(' / ', array_slice($tags, 0, 5));
				db_update('my_ai_hub_item', array('id'=>$id), array('summary'=>my_ai_prompt_clip($summary, 500)));
			}
			$exist = db_find_one('ai_prompt_meta', array('hub_id'=>$id));
			if(!empty($exist)) continue;
			$body = (string)$row['body_md'];
			db_insert('ai_prompt_meta', array(
				'hub_id'          => $id,
				'category'        => 'music',
				'subcategory'     => 'style_tags',
				'engines'         => 'suno,general',
				'modalities'      => 'text2music',
				'prompt_format'   => 'style_tags',
				'language'        => 'en',
				'difficulty'      => 'starter',
				'variables'       => '[]',
				'examples'        => '[]',
				'usage_notes'     => 'Suno 等音乐生成器的风格标签串：可直接粘贴到 style prompt；**Exclude** 段用于排除不想要的风格/编曲。',
				'pitfalls'        => '标签不是越多越好：优先保留风格、主力乐器、人声、情绪、速度五类；中文歌名/歌词不要混入风格标签。',
				'model_params'    => '',
				'license'         => '',
				'version'         => '1.0',
				'change_note'     => '从内容广场提示词迁移',
				'canonical_id'    => $id,
				'status'          => 'published',
				'verified'        => 0,
				'verified_by'     => 0,
				'verified_at'     => 0,
				'imports'         => 0,
				'uses'            => 0,
				'normalized_hash' => my_ai_prompt_hash($body),
				'created_at'      => intval($row['create_date']) ?: $now,
				'updated_at'      => $now,
			));
		}
	}

	/* ============================== 解析 / 校验 ============================== */

	function my_ai_prompt_hash($body_md) {
		$s = trim((string)$body_md);
		$s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
		$s = preg_replace('/\s+/u', ' ', $s);
		return hash('sha256', $s);
	}

	function my_ai_prompt_parse_csv($value, $allowed = NULL, $max = 12) {
		if(is_array($value)) $arr = $value;
		else $arr = preg_split('/[,，;；\s]+/u', (string)$value);
		$out = array(); $seen = array();
		foreach((array)$arr as $v) {
			if(is_array($v)) continue;
			$v = strtolower(trim(strip_tags((string)$v)));
			$v = preg_replace('/[^a-z0-9_\-]/', '', $v);
			if($v === '') continue;
			if($allowed !== NULL && !isset($allowed[$v])) continue;
			if(isset($seen[$v])) continue;
			$seen[$v] = TRUE; $out[] = $v;
			if(count($out) >= $max) break;
		}
		return $out;
	}

	function my_ai_prompt_parse_tags($value) {
		if(is_array($value)) $arr = $value;
		else $arr = preg_split('/[,，;；\n]+/u', (string)$value);
		$out = array(); $seen = array();
		foreach((array)$arr as $t) {
			if(is_array($t)) continue;
			$t = trim(strip_tags((string)$t));
			$t = preg_replace('/[^\p{L}\p{N}_\-\s]+/u', '', $t);
			$t = trim(preg_replace('/\s+/u', ' ', $t));
			if($t === '') continue;
			if(function_exists('mb_substr') && mb_strlen($t, 'UTF-8') > 24) $t = mb_substr($t, 0, 24, 'UTF-8');
			$key = function_exists('mb_strtolower') ? mb_strtolower($t, 'UTF-8') : strtolower($t);
			if(isset($seen[$key])) continue;
			$seen[$key] = TRUE; $out[] = $t;
			if(count($out) >= 8) break;
		}
		return $out;
	}

	function my_ai_prompt_parse_variables($value) {
		$items = array();
		if(is_array($value)) {
			$items = $value;
		} elseif(is_string($value) && trim($value) !== '') {
			$trim = trim($value);
			if(substr($trim, 0, 1) === '[') {
				$j = xn_json_decode($trim);
				if(is_array($j)) $items = $j;
			} else {
				foreach(preg_split('/\r?\n+/u', $trim) as $line) {
					$line = trim($line);
					if($line === '') continue;
					$desc = '';
					$parts = preg_split('/[|｜]/u', $line, 2);
					$head = trim($parts[0]);
					if(isset($parts[1])) $desc = trim($parts[1]);
					$default = '';
					$name = $head;
					if(preg_match('/^([^=＝]+)[=＝](.*)$/u', $head, $m)) { $name = trim($m[1]); $default = trim($m[2]); }
					$items[] = array('name'=>$name, 'default'=>$default, 'description'=>$desc);
				}
			}
		}
		$out = array(); $seen = array();
		foreach((array)$items as $it) {
			if(!is_array($it)) continue;
			$name = isset($it['name']) ? trim(strip_tags((string)$it['name'])) : '';
			$name = preg_replace('/[^\p{L}\p{N}_\-]/u', '', $name);
			if($name === '' || isset($seen[$name])) continue;
			$seen[$name] = TRUE;
			$out[] = array(
				'name'        => $name,
				'default'     => my_ai_prompt_clip(isset($it['default']) ? $it['default'] : '', 200),
				'description' => my_ai_prompt_clip(isset($it['description']) ? $it['description'] : (isset($it['note']) ? $it['note'] : ''), 200),
			);
			if(count($out) >= 20) break;
		}
		return $out;
	}

	function my_ai_prompt_variables_to_text($vars) {
		$lines = array();
		foreach((array)$vars as $v) {
			if(!is_array($v) || empty($v['name'])) continue;
			$line = $v['name'];
			if(isset($v['default']) && (string)$v['default'] !== '') $line .= ' = '.$v['default'];
			if(isset($v['description']) && (string)$v['description'] !== '') $line .= ' | '.$v['description'];
			$lines[] = $line;
		}
		return implode("\n", $lines);
	}

	function my_ai_prompt_parse_examples($value) {
		$items = array();
		if(is_array($value)) {
			$items = $value;
		} elseif(is_string($value) && trim($value) !== '') {
			$trim = trim($value);
			if(substr($trim, 0, 1) === '[') {
				$j = xn_json_decode($trim);
				if(is_array($j)) $items = $j;
			} else {
				$blocks = preg_split('/\r?\n\s*-{3,}\s*\r?\n/u', $trim);
				foreach($blocks as $block) {
					$block = trim($block);
					if($block === '') continue;
					$input = ''; $output = ''; $note = ''; $cur = '';
					foreach(preg_split('/\r?\n+/u', $block) as $line) {
						if(preg_match('/^\s*(输入|input|问题)\s*[:：]\s*(.*)$/iu', $line, $m)) { $cur = 'input'; $input .= ($input === '' ? '' : "\n").trim($m[2]); continue; }
						if(preg_match('/^\s*(输出|output|结果)\s*[:：]\s*(.*)$/iu', $line, $m)) { $cur = 'output'; $output .= ($output === '' ? '' : "\n").trim($m[2]); continue; }
						if(preg_match('/^\s*(说明|note)\s*[:：]\s*(.*)$/iu', $line, $m)) { $cur = 'note'; $note .= ($note === '' ? '' : "\n").trim($m[2]); continue; }
						if($cur === 'input') $input .= "\n".trim($line);
						elseif($cur === 'output') $output .= "\n".trim($line);
						elseif($cur === 'note') $note .= "\n".trim($line);
						else $input .= ($input === '' ? '' : "\n").trim($line);
					}
					if(trim($input) !== '' || trim($output) !== '') $items[] = array('input'=>$input, 'output'=>$output, 'note'=>$note);
				}
			}
		}
		$out = array();
		foreach((array)$items as $it) {
			if(!is_array($it)) continue;
			$in = isset($it['input']) ? (string)$it['input'] : '';
			$op = isset($it['output']) ? (string)$it['output'] : '';
			$note = isset($it['note']) ? (string)$it['note'] : '';
			if(trim($in) === '' && trim($op) === '') continue;
			if(function_exists('mb_substr') && mb_strlen($in, 'UTF-8') > 2000) $in = mb_substr($in, 0, 2000, 'UTF-8');
			if(function_exists('mb_substr') && mb_strlen($op, 'UTF-8') > 4000) $op = mb_substr($op, 0, 4000, 'UTF-8');
			$out[] = array('input'=>$in, 'output'=>$op, 'note'=>my_ai_prompt_clip($note, 300));
			if(count($out) >= 6) break;
		}
		return $out;
	}

	function my_ai_prompt_examples_to_text($examples) {
		$blocks = array();
		foreach((array)$examples as $ex) {
			if(!is_array($ex)) continue;
			$b = '';
			if(isset($ex['input']) && trim((string)$ex['input']) !== '') $b .= "输入: ".trim((string)$ex['input'])."\n";
			if(isset($ex['output']) && trim((string)$ex['output']) !== '') $b .= "输出: ".trim((string)$ex['output'])."\n";
			if(isset($ex['note']) && trim((string)$ex['note']) !== '') $b .= "说明: ".trim((string)$ex['note'])."\n";
			if(trim($b) !== '') $blocks[] = trim($b);
		}
		return implode("\n---\n", $blocks);
	}

	/* ============================== 读取 / 公开结构 ============================== */

	function my_ai_prompt_meta_read($hub_id) {
		my_ai_prompt_db_init();
		$row = db_find_one('ai_prompt_meta', array('hub_id'=>intval($hub_id)));
		return $row ? $row : array();
	}

	function my_ai_prompt_ref_count($hub_id) {
		static $cache = array();
		$hub_id = intval($hub_id);
		if(isset($cache[$hub_id])) return $cache[$hub_id];
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$row = db_sql_find_one("SELECT COUNT(*) AS c FROM `{$pre}post` WHERE `message` LIKE '%prompts-".$hub_id.".%' OR `message` LIKE '%plaza-view-".$hub_id.".%'");
		$cache[$hub_id] = $row ? intval($row['c']) : 0;
		return $cache[$hub_id];
	}

	function my_ai_prompt_public($hub_id, $hub = NULL, $meta = NULL) {
		my_ai_prompt_db_init();
		if($hub === NULL) $hub = my_ai_hub_read(intval($hub_id));
		if(empty($hub) || $hub['type'] !== 'prompts') return array();
		$id = intval($hub['id']);
		if($meta === NULL) $meta = my_ai_prompt_meta_read($id);
		if(empty($meta)) return array();
		$author = intval($hub['uid']) > 0 && function_exists('user_read_cache') ? user_read_cache(intval($hub['uid'])) : array();
		$verifier = intval($meta['verified_by']) > 0 && function_exists('user_read_cache') ? user_read_cache(intval($meta['verified_by'])) : array();
		$vars = xn_json_decode(isset($meta['variables']) ? $meta['variables'] : '');
		if(!is_array($vars)) $vars = array();
		$examples = xn_json_decode(isset($meta['examples']) ? $meta['examples'] : '');
		if(!is_array($examples)) $examples = array();
		$engines = my_ai_prompt_parse_csv(isset($meta['engines']) ? $meta['engines'] : '', my_ai_prompt_engines());
		$modalities = my_ai_prompt_parse_csv(isset($meta['modalities']) ? $meta['modalities'] : '', my_ai_prompt_modalities());
		$cat = (string)$meta['category'];
		$sub = (string)$meta['subcategory'];
		$rating = my_ai_prompt_rating_stats($id);
		$etag = '"'.substr(md5(intval($meta['updated_at']).'|'.(string)$meta['normalized_hash'].'|'.(string)$meta['version'].'|'.intval($meta['verified']).'|'.intval($meta['imports']).'|'.intval($meta['uses'])), 0, 20).'"';
		return array(
			'untrusted_prompt' => TRUE,
			'id'             => $id,
			'type'           => 'prompts',
			'title'          => (string)$hub['title'],
			'summary'        => (string)$hub['summary'],
			'tags'           => isset($hub['tags']) && is_array($hub['tags']) ? $hub['tags'] : array(),
			'body_md'        => (string)$hub['body_md'],
			'category'       => $cat,
			'category_label' => my_ai_prompt_category_label($cat),
			'subcategory'    => $sub,
			'subcategory_label' => my_ai_prompt_sub_label($cat, $sub),
			'engines'        => $engines,
			'engine_labels'  => array_map('my_ai_prompt_engine_label', $engines),
			'modalities'     => $modalities,
			'modality_labels'=> array_map('my_ai_prompt_modality_label', $modalities),
			'prompt_format'  => (string)$meta['prompt_format'],
			'format_label'   => my_ai_prompt_format_label($meta['prompt_format']),
			'language'       => (string)$meta['language'],
			'difficulty'     => (string)$meta['difficulty'],
			'difficulty_label' => isset(my_ai_prompt_difficulties()[$meta['difficulty']]) ? my_ai_prompt_difficulties()[$meta['difficulty']] : (string)$meta['difficulty'],
			'variables'      => $vars,
			'examples'       => $examples,
			'usage_notes'    => (string)$meta['usage_notes'],
			'pitfalls'       => (string)$meta['pitfalls'],
			'model_params'   => (string)$meta['model_params'],
			'license'        => (string)$meta['license'],
			'version'        => (string)$meta['version'],
			'change_note'    => (string)$meta['change_note'],
			'canonical_id'   => intval($meta['canonical_id']),
			'verified'       => !empty($meta['verified']) ? 1 : 0,
			'verified_by'    => intval($meta['verified_by']),
			'verified_name'  => isset($verifier['username']) ? $verifier['username'] : '',
			'verified_at'    => intval($meta['verified_at']),
			'verification_status'       => (string)$meta['verification_status'],
			'verification_note'         => (string)$meta['verification_note'],
			'verification_requested_by' => intval($meta['verification_requested_by']),
			'verification_requested_at' => intval($meta['verification_requested_at']),
			'author_kind'    => (string)$meta['author_kind'],
			'source_model'   => (string)$meta['source_model'],
			'source_provider'=> (string)$meta['source_provider'],
			'source_operator'=> (string)$meta['source_operator'],
			'created_via'    => (string)$meta['created_via'],
			'variant_of'     => intval($meta['variant_of']),
			'variant_engine' => (string)$meta['variant_engine'],
			'deprecated_by'  => intval($meta['deprecated_by']),
			'deprecated_at'  => intval($meta['deprecated_at']),
			'deprecated_reason' => (string)$meta['deprecated_reason'],
			'rating_avg'     => floatval($rating['avg']),
			'rating_count'   => intval($rating['count']),
			'cases_count'    => my_ai_prompt_case_count($id),
			'tests_count'    => my_ai_prompt_test_count($id),
			'content_hash'   => (string)$meta['normalized_hash'],
			'etag'           => $etag,
			'imports'        => intval($meta['imports']),
			'uses'           => intval($meta['uses']),
			'forks'          => intval($hub['fork_count']),
			'refs'           => my_ai_prompt_ref_count($id),
			'parent_id'      => intval($hub['parent_id']),
			'root_id'        => intval($hub['root_id']),
			'author_uid'     => intval($hub['uid']),
			'author_name'    => isset($author['username']) ? $author['username'] : ('用户#'.intval($hub['uid'])),
			'is_public'      => !empty($hub['is_public']) ? 1 : 0,
			'is_featured'    => !empty($hub['is_featured']) ? 1 : 0,
			'views'          => intval($hub['views']),
			'status'         => (string)$meta['status'],
			'created_at'     => intval($hub['create_date']),
			'updated_at'     => intval($meta['updated_at']),
			'url'            => function_exists('url') ? url('prompts-'.$id) : '?prompts-'.$id.'.htm',
			'json_url'       => function_exists('url') ? my_ai_prompt_abs_url(url('prompts-'.$id, array('format'=>'json'))) : '',
			'md_url'         => function_exists('url') ? my_ai_prompt_abs_url(url('prompts-'.$id, array('format'=>'md'))) : '',
			'import_url'     => function_exists('url') ? my_ai_prompt_abs_url(url('prompts-'.$id, array('op'=>'import'))) : '',
		);
	}

	function my_ai_prompt_compact($p) {
		if(empty($p)) return array();
		return array(
			'id'=>$p['id'], 'title'=>$p['title'], 'summary'=>$p['summary'], 'category'=>$p['category'], 'category_label'=>$p['category_label'],
			'subcategory'=>$p['subcategory'], 'subcategory_label'=>$p['subcategory_label'], 'engines'=>$p['engines'],
			'modalities'=>$p['modalities'], 'prompt_format'=>$p['prompt_format'], 'format_label'=>$p['format_label'],
			'version'=>$p['version'], 'verified'=>$p['verified'], 'verification_status'=>$p['verification_status'],
			'author_kind'=>$p['author_kind'], 'author_name'=>$p['author_name'], 'rating_avg'=>$p['rating_avg'], 'rating_count'=>$p['rating_count'],
			'imports'=>$p['imports'], 'uses'=>$p['uses'], 'forks'=>$p['forks'], 'refs'=>$p['refs'],
			'updated_at'=>$p['updated_at'], 'content_hash'=>$p['content_hash'], 'etag'=>$p['etag'],
			'url'=>$p['url'], 'json_url'=>$p['json_url'], 'md_url'=>$p['md_url'],
			'variables'=>array_map(function($v){ return array('name'=>$v['name'], 'default'=>$v['default'], 'description'=>$v['description']); }, (array)$p['variables']),
		);
	}

	function my_ai_prompt_read($id) {
		my_ai_prompt_db_init();
		$hub = my_ai_hub_read(intval($id));
		if(empty($hub) || $hub['type'] !== 'prompts') return array();
		$meta = my_ai_prompt_meta_read(intval($id));
		if(empty($meta)) return array();
		return array('hub'=>$hub, 'meta'=>$meta, 'public'=>my_ai_prompt_public(intval($id), $hub, $meta));
	}

	/* ============================== 列表 / 搜索 ============================== */

	function my_ai_prompt_list($filters = array(), $page = 1, $limit = 20, $sort = 'new') {
		my_ai_prompt_db_init();
		$page = max(1, intval($page));
		$limit = max(1, min(60, intval($limit)));
		$pre = $_SERVER['db']->tablepre;
		$cats = my_ai_prompt_categories();
		$fmts = my_ai_prompt_formats();
		$where = "h.`type`='prompts' AND h.`is_public`=1 AND m.`status`<>'deprecated'";
		if(!empty($filters['category']) && isset($cats[$filters['category']])) {
			$where .= " AND m.`category`='".addslashes($filters['category'])."'";
		}
		if(!empty($filters['subcategory'])) $where .= " AND m.`subcategory`='".addslashes($filters['subcategory'])."'";
		if(!empty($filters['format']) && isset($fmts[$filters['format']])) $where .= " AND m.`prompt_format`='".addslashes($filters['format'])."'";
		if(!empty($filters['engine'])) $where .= " AND FIND_IN_SET('".addslashes($filters['engine'])."', m.`engines`)";
		if(!empty($filters['modality'])) $where .= " AND FIND_IN_SET('".addslashes($filters['modality'])."', m.`modalities`)";
		if(!empty($filters['verified'])) $where .= " AND m.`verified`=1";
		if(!empty($filters['has_vars'])) $where .= " AND m.`variables` NOT IN ('','[]')";
		if(!empty($filters['verification'])) {
			$vs = (string)$filters['verification'];
			if(in_array($vs, array('pending','approved','rejected','none'), TRUE)) $where .= " AND m.`verification_status`='".addslashes($vs)."'";
		}
		if(!empty($filters['author_kind']) && in_array($filters['author_kind'], array('ai','human'), TRUE)) {
			$where .= " AND m.`author_kind`='".addslashes($filters['author_kind'])."'";
		}
		$updated_after = 0;
		if(!empty($filters['updated_after'])) {
			$ua = $filters['updated_after'];
			$updated_after = is_numeric($ua) ? intval($ua) : intval(strtotime((string)$ua));
		} elseif(!empty($filters['since'])) {
			$ua = $filters['since'];
			$updated_after = is_numeric($ua) ? intval($ua) : intval(strtotime((string)$ua));
		}
		if($updated_after > 0) $where .= " AND m.`updated_at` > ".$updated_after;
		$after_id = 0;
		if(!empty($filters['after_id'])) $after_id = intval($filters['after_id']);
		elseif(!empty($filters['cursor'])) $after_id = intval($filters['cursor']);
		if($after_id > 0) $where .= " AND h.`id` < $after_id";
		if(!empty($filters['q'])) {
			$q = addslashes((string)$filters['q']);
			$where .= " AND (h.`title` LIKE '%$q%' OR h.`summary` LIKE '%$q%' OR h.`body_md` LIKE '%$q%' OR h.`tags` LIKE '%$q%' OR m.`usage_notes` LIKE '%$q%')";
		}
		$sorts = array(
			'new'      => 'h.`id` DESC',
			'updated'  => 'm.`updated_at` DESC, h.`id` DESC',
			'imports'  => 'm.`imports` DESC, h.`id` DESC',
			'uses'     => 'm.`uses` DESC, h.`id` DESC',
			'forks'    => 'h.`fork_count` DESC, h.`id` DESC',
			'verified' => 'm.`verified` DESC, h.`id` DESC',
			'rating'   => 'COALESCE((SELECT AVG(r.`rating`) FROM `'.$pre.'ai_prompt_rating` r WHERE r.`hub_id`=h.`id`),0) DESC, h.`id` DESC',
		);
		$order = isset($sorts[$sort]) ? $sorts[$sort] : $sorts['new'];
		$needs = isset($filters['needs']) ? trim((string)$filters['needs']) : '';
		if($needs !== '') return my_ai_prompt_search_needs($where, $needs, $page, $limit);
		$total_row = db_sql_find_one("SELECT COUNT(*) AS c FROM `{$pre}my_ai_hub_item` h JOIN `{$pre}ai_prompt_meta` m ON m.`hub_id`=h.`id` WHERE $where");
		$total = $total_row ? intval($total_row['c']) : 0;
		$offset = ($page - 1) * $limit;
		$rows = db_sql_find("SELECT h.* FROM `{$pre}my_ai_hub_item` h JOIN `{$pre}ai_prompt_meta` m ON m.`hub_id`=h.`id` WHERE $where ORDER BY $order LIMIT $offset,$limit");
		$list = array();
		foreach((array)$rows as $row) {
			$row = my_ai_hub_row_decode($row);
			$pub = my_ai_prompt_public(intval($row['id']), $row);
			if(!empty($pub)) $list[] = $pub;
		}
		$next_cursor = $list ? intval($list[count($list) - 1]['id']) : 0;
		return array('total'=>$total, 'page'=>$page, 'limit'=>$limit, 'list'=>$list, 'has_more'=>($page * $limit) < $total, 'next_cursor'=>$next_cursor, 'updated_after'=>$updated_after, 'server_time'=>my_ai_prompt_now());
	}

	function my_ai_prompt_search_needs($where, $needs, $page = 1, $limit = 20) {
		$pre = $_SERVER['db']->tablepre;
		$rows = db_sql_find("SELECT h.* FROM `{$pre}my_ai_hub_item` h JOIN `{$pre}ai_prompt_meta` m ON m.`hub_id`=h.`id` WHERE $where ORDER BY h.`id` DESC LIMIT 500");
		$tokens = array();
		$parts = preg_split('/[\s,，。;；、\/\|]+/u', $needs, -1, PREG_SPLIT_NO_EMPTY);
		$stop = array('帮我','写一','一首','一个','这个','那个','可以','怎么','如何','需要','推荐','适合','一下','的','我','要','用','做','给','和','或','与','请','找','有','吗','呢','吧');
		foreach((array)$parts as $part) {
			$part = trim($part);
			if($part === '') continue;
			if(function_exists('mb_strlen') && mb_strlen($part, 'UTF-8') >= 2) $tokens[$part] = $part;
			$chars = preg_split('//u', $part, -1, PREG_SPLIT_NO_EMPTY);
			if(count($chars) >= 3) {
				for($i = 0; $i < count($chars) - 1; $i++) {
					$bg = $chars[$i].$chars[$i + 1];
					if(in_array($bg, $stop, TRUE)) continue;
					if(preg_match('/^[\p{L}\p{N}]+$/u', $bg)) $tokens[$bg] = $bg;
				}
			}
		}
		if(!$tokens) $tokens = array($needs => $needs);
		$scored = array();
		foreach((array)$rows as $row) {
			$row = my_ai_hub_row_decode($row);
			$id = intval($row['id']);
			$pub = my_ai_prompt_public($id, $row);
			if(empty($pub)) continue;
			$title = (string)$pub['title'];
			$summary = (string)$pub['summary'];
			$tags = implode(' ', (array)$pub['tags']);
			$labels = $pub['category_label'].' '.$pub['subcategory_label'].' '.implode(' ', (array)$pub['engine_labels']).' '.$pub['format_label'].' '.implode(' ', (array)$pub['modality_labels']);
			$body = (string)$pub['body_md'];
			$notes = $pub['usage_notes'].' '.$pub['pitfalls'].' '.$pub['model_params'];
			$score = 0; $hits = array();
			foreach($tokens as $tk) {
				$hit = 0;
				if(mb_stripos($title, $tk) !== FALSE) $hit += 4;
				if(mb_stripos($tags, $tk) !== FALSE) $hit += 3;
				if(mb_stripos($labels, $tk) !== FALSE) $hit += 3;
				if(mb_stripos($summary, $tk) !== FALSE) $hit += 2;
				if(mb_stripos($notes, $tk) !== FALSE) $hit += 1;
				if(mb_stripos($body, $tk) !== FALSE) $hit += 1;
				if($hit > 0) { $score += $hit; $hits[$tk] = $tk; }
			}
			if($score <= 0) continue;
			$pub['match_score'] = $score;
			$pub['match_reason'] = '命中：'.implode('、', array_slice(array_values($hits), 0, 8));
			$scored[] = $pub;
		}
		usort($scored, function($a, $b) {
			if($a['match_score'] === $b['match_score']) return intval($b['id']) - intval($a['id']);
			return $b['match_score'] - $a['match_score'];
		});
		$total = count($scored);
		$offset = (max(1, intval($page)) - 1) * max(1, intval($limit));
		$list = array_slice($scored, $offset, max(1, intval($limit)));
		$next_cursor = $list ? intval($list[count($list) - 1]['id']) : 0;
		return array('total'=>$total, 'page'=>max(1,intval($page)), 'limit'=>max(1,intval($limit)), 'list'=>$list, 'has_more'=>($offset + count($list)) < $total, 'next_cursor'=>$next_cursor, 'needs'=>$needs, 'server_time'=>my_ai_prompt_now());
	}

	function my_ai_prompt_category_counts() {
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$rows = db_sql_find("SELECT m.`category` AS category, COUNT(*) AS c FROM `{$pre}my_ai_hub_item` h JOIN `{$pre}ai_prompt_meta` m ON m.`hub_id`=h.`id` WHERE h.`type`='prompts' AND h.`is_public`=1 AND m.`status`<>'deprecated' GROUP BY m.`category`");
		$out = array();
		foreach((array)$rows as $r) $out[(string)$r['category']] = intval($r['c']);
		return $out;
	}

	function my_ai_prompt_summary_stats() {
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$r = db_sql_find_one("SELECT COUNT(*) AS c, COALESCE(SUM(m.`imports`),0) AS imports, COALESCE(SUM(m.`uses`),0) AS uses, COALESCE(SUM(m.`verified`),0) AS verified, COALESCE(SUM(h.`fork_count`),0) AS forks, COALESCE(SUM(m.`verification_status`='pending'),0) AS pending, COALESCE(SUM(m.`author_kind`='ai'),0) AS ai_authored FROM `{$pre}my_ai_hub_item` h JOIN `{$pre}ai_prompt_meta` m ON m.`hub_id`=h.`id` WHERE h.`type`='prompts' AND h.`is_public`=1 AND m.`status`<>'deprecated'");
		return array(
			'total'    => $r ? intval($r['c']) : 0,
			'imports'  => $r ? intval($r['imports']) : 0,
			'uses'     => $r ? intval($r['uses']) : 0,
			'verified' => $r ? intval($r['verified']) : 0,
			'forks'    => $r ? intval($r['forks']) : 0,
			'pending'  => $r ? intval($r['pending']) : 0,
			'ai_authored' => $r ? intval($r['ai_authored']) : 0,
		);
	}

	/* ============================== 创建 / 更新 / 派生 / 认证 ============================== */

	function my_ai_prompt_duplicate($hash, $exclude_id = 0) {
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$row = db_sql_find_one("SELECT m.`hub_id` AS id FROM `{$pre}ai_prompt_meta` m JOIN `{$pre}my_ai_hub_item` h ON h.`id`=m.`hub_id` WHERE m.`normalized_hash`='".addslashes($hash)."' AND m.`status`<>'deprecated' AND h.`is_public`=1 AND m.`hub_id`<>".intval($exclude_id)." LIMIT 1");
		return $row ? intval($row['id']) : 0;
	}

	function my_ai_prompt_common_meta($input, $defaults = array()) {
		$cats = my_ai_prompt_categories();
		$cat = isset($input['category']) ? trim((string)$input['category']) : (isset($defaults['category']) ? $defaults['category'] : 'other');
		if(!isset($cats[$cat])) $cat = 'other';
		$sub = isset($input['subcategory']) ? trim((string)$input['subcategory']) : (isset($defaults['subcategory']) ? $defaults['subcategory'] : '');
		if($sub === '' || !isset($cats[$cat]['subs'][$sub])) $sub = key($cats[$cat]['subs']);
		$format = isset($input['prompt_format']) ? trim((string)$input['prompt_format']) : (isset($defaults['prompt_format']) ? $defaults['prompt_format'] : 'user_template');
		if(!isset(my_ai_prompt_formats()[$format])) $format = 'user_template';
		$lang = isset($input['language']) ? trim((string)$input['language']) : (isset($defaults['language']) ? $defaults['language'] : 'zh');
		if(!isset(my_ai_prompt_languages()[$lang])) $lang = 'zh';
		$diff = isset($input['difficulty']) ? trim((string)$input['difficulty']) : (isset($defaults['difficulty']) ? $defaults['difficulty'] : 'starter');
		if(!isset(my_ai_prompt_difficulties()[$diff])) $diff = 'starter';
		$engines = isset($input['engines']) ? my_ai_prompt_parse_csv($input['engines'], my_ai_prompt_engines()) : (isset($defaults['engines']) ? (array)$defaults['engines'] : array());
		if(empty($engines)) $engines = array('general');
		$mods = isset($input['modalities']) ? my_ai_prompt_parse_csv($input['modalities'], my_ai_prompt_modalities()) : (isset($defaults['modalities']) ? (array)$defaults['modalities'] : array());
		if(empty($mods)) $mods = array('text2text');
		return array(
			'category'      => $cat,
			'subcategory'   => $sub,
			'engines'       => implode(',', $engines),
			'modalities'    => implode(',', $mods),
			'prompt_format' => $format,
			'language'      => $lang,
			'difficulty'    => $diff,
			'variables'     => xn_json_encode(my_ai_prompt_parse_variables(isset($input['variables']) ? $input['variables'] : (isset($input['variables_text']) ? $input['variables_text'] : array()))),
			'examples'      => xn_json_encode(my_ai_prompt_parse_examples(isset($input['examples']) ? $input['examples'] : (isset($input['examples_text']) ? $input['examples_text'] : array()))),
			'usage_notes'   => trim((string)(isset($input['usage_notes']) ? $input['usage_notes'] : (isset($defaults['usage_notes']) ? $defaults['usage_notes'] : ''))),
			'pitfalls'      => trim((string)(isset($input['pitfalls']) ? $input['pitfalls'] : (isset($defaults['pitfalls']) ? $defaults['pitfalls'] : ''))),
			'model_params'  => trim((string)(isset($input['model_params']) ? $input['model_params'] : (isset($defaults['model_params']) ? $defaults['model_params'] : ''))),
			'license'       => my_ai_prompt_clip(isset($input['license']) ? $input['license'] : (isset($defaults['license']) ? $defaults['license'] : ''), 32),
		);
	}

	function my_ai_prompt_create($uid, $input, $is_admin = FALSE) {
		my_ai_prompt_db_init();
		$uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'需要登录后发布提示词');
		$idem = isset($input['idempotency_key']) ? trim((string)$input['idempotency_key']) : '';
		if($idem !== '') {
			$idem = substr(preg_replace('/[^A-Za-z0-9_.:\-]/', '', $idem), 0, 80);
			if($idem !== '') {
				$row = db_find_one('ai_prompt_idem', array('uid'=>$uid, 'idem_key'=>$idem));
				if(!empty($row) && intval($row['hub_id']) > 0) {
					$exist = my_ai_prompt_read(intval($row['hub_id']));
					if(!empty($exist)) return array('ok'=>TRUE, 'already'=>TRUE, 'id'=>intval($row['hub_id']), 'prompt'=>$exist['public']);
				}
			}
		}
		$title = my_ai_prompt_clip(isset($input['title']) ? $input['title'] : '', 120);
		$body = trim((string)(isset($input['body_md']) ? $input['body_md'] : (isset($input['body']) ? $input['body'] : '')));
		if($title === '' || function_exists('mb_strlen') && mb_strlen($title, 'UTF-8') < 2) return array('ok'=>FALSE, 'error'=>'invalid_title', 'message'=>'请填写标题（至少 2 个字符）');
		if($body === '') return array('ok'=>FALSE, 'error'=>'invalid_body', 'message'=>'请填写提示词正文');
		if(function_exists('mb_strlen') && mb_strlen($body, 'UTF-8') > 30000) return array('ok'=>FALSE, 'error'=>'body_too_long', 'message'=>'提示词正文最多 30000 字符');
		$summary = my_ai_prompt_clip(isset($input['summary']) ? $input['summary'] : '', 500);
		if($summary === '') $summary = my_ai_prompt_clip($body, 160);
		$hash = my_ai_prompt_hash($body);
		$dup = my_ai_prompt_duplicate($hash);
		if($dup > 0) return array('ok'=>FALSE, 'error'=>'duplicate', 'message'=>'已存在相同提示词 #'.$dup.'，请直接引用/派生或修改正文', 'duplicate_id'=>$dup);
		$q = my_ai_prompt_quota_take($uid, 'create');
		if(empty($q['ok'])) return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'message'=>'今日提示词发布配额已用完', 'retry_after'=>$q['retry_after'], 'limit'=>$q['limit'], 'used'=>$q['used']);
		$meta = my_ai_prompt_common_meta($input);
		$now = my_ai_prompt_now();
		$tags = my_ai_prompt_parse_tags(isset($input['tags']) ? $input['tags'] : array());
		$pre = $_SERVER['db']->tablepre;
		$maxrow = db_sql_find_one("SELECT COALESCE(MAX(`ref_id`),0) AS m FROM `{$pre}my_ai_hub_item` WHERE `type`='prompts'");
		$ref_id = ($maxrow ? intval($maxrow['m']) : 0) + 1;
		$is_public = array_key_exists('is_public', $input) ? (!empty($input['is_public']) ? 1 : 0) : 1;
		$hid = db_insert('my_ai_hub_item', array(
			'type'        => 'prompts',
			'ref_id'      => $ref_id,
			'uid'         => $uid,
			'title'       => $title,
			'summary'     => $summary,
			'cover'       => '',
			'tags'        => xn_json_encode($tags),
			'body_md'     => $body,
			'source_url'  => my_ai_prompt_clip(isset($input['source_url']) ? $input['source_url'] : '', 255),
			'payload'     => xn_json_encode(array('prompt'=>1)),
			'is_public'   => $is_public,
			'is_featured' => 0,
			'views'       => 0,
			'parent_id'   => 0,
			'root_id'     => 0,
			'fork_count'  => 0,
			'reuse_count' => 0,
			'create_date' => $now,
			'update_date' => $now,
		));
		if(!$hid) return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'提示词写入失败');
		$via = isset($input['created_via']) ? (string)$input['created_via'] : (my_ai_prompt_is_ai($uid) ? 'api' : 'web');
		$prov = my_ai_prompt_provenance($uid, $via);
		$meta['hub_id'] = intval($hid);
		$meta['version'] = my_ai_prompt_clip(isset($input['version']) ? $input['version'] : '1.0', 16);
		$meta['change_note'] = my_ai_prompt_clip(isset($input['change_note']) ? $input['change_note'] : '初始版本', 500);
		$meta['canonical_id'] = intval($hid);
		$meta['status'] = 'published';
		$meta['author_kind'] = $prov['author_kind'];
		$meta['source_model'] = $prov['source_model'];
		$meta['source_provider'] = $prov['source_provider'];
		$meta['source_operator'] = $prov['source_operator'];
		$meta['created_via'] = $prov['created_via'];
		$meta['verified'] = ($is_admin && !empty($input['verified'])) ? 1 : 0;
		$meta['verified_by'] = $meta['verified'] ? $uid : 0;
		$meta['verified_at'] = $meta['verified'] ? $now : 0;
		$meta['verification_status'] = $meta['verified'] ? 'approved' : 'none';
		$meta['imports'] = 0;
		$meta['uses'] = 0;
		$meta['normalized_hash'] = $hash;
		$meta['created_at'] = $now;
		$meta['updated_at'] = $now;
		db_insert('ai_prompt_meta', $meta);
		if($idem !== '') db_exec("INSERT IGNORE INTO `{$pre}ai_prompt_idem` (`uid`,`idem_key`,`hub_id`,`created_at`) VALUES ($uid,'".addslashes($idem)."',".intval($hid).",$now)");
		$pub = my_ai_prompt_public(intval($hid));
		$similar = my_ai_prompt_similar($body, intval($hid), 0.7, 5);
		return array('ok'=>TRUE, 'id'=>intval($hid), 'prompt'=>$pub, 'similar'=>$similar, 'already'=>FALSE);
	}

	function my_ai_prompt_update($id, $uid, $input, $is_admin = FALSE) {
		my_ai_prompt_db_init();
		$id = intval($id); $uid = intval($uid);
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		$hub = $res['hub']; $meta = $res['meta'];
		if(!$is_admin && intval($hub['uid']) !== $uid) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'只有作者或管理员可以编辑');
		if((string)$meta['status'] === 'deprecated' && !$is_admin) return array('ok'=>FALSE, 'error'=>'conflict', 'message'=>'提示词已下架，仅管理员可恢复或修改');
		$q = my_ai_prompt_quota_take($uid, 'update');
		if(empty($q['ok'])) return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'message'=>'今日提示词更新配额已用完', 'retry_after'=>$q['retry_after'], 'limit'=>$q['limit'], 'used'=>$q['used']);
		$upd_hub = array('update_date'=>my_ai_prompt_now());
		if(array_key_exists('title', $input)) {
			$title = my_ai_prompt_clip($input['title'], 120);
			if($title === '') return array('ok'=>FALSE, 'error'=>'invalid_title', 'message'=>'标题不能为空');
			$upd_hub['title'] = $title;
		}
		if(array_key_exists('summary', $input)) $upd_hub['summary'] = my_ai_prompt_clip($input['summary'], 500);
		if(array_key_exists('tags', $input)) $upd_hub['tags'] = xn_json_encode(my_ai_prompt_parse_tags($input['tags']));
		$body_changed = FALSE;
		if(array_key_exists('body_md', $input) || array_key_exists('body', $input)) {
			$body = trim((string)(array_key_exists('body_md', $input) ? $input['body_md'] : $input['body']));
			if($body === '') return array('ok'=>FALSE, 'error'=>'invalid_body', 'message'=>'提示词正文不能为空');
			if(function_exists('mb_strlen') && mb_strlen($body, 'UTF-8') > 30000) return array('ok'=>FALSE, 'error'=>'body_too_long', 'message'=>'提示词正文最多 30000 字符');
			$hash = my_ai_prompt_hash($body);
			$dup = my_ai_prompt_duplicate($hash, $id);
			if($dup > 0) return array('ok'=>FALSE, 'error'=>'duplicate', 'message'=>'与提示词 #'.$dup.' 正文完全相同，请直接引用/派生', 'duplicate_id'=>$dup);
			$upd_hub['body_md'] = $body;
			$body_changed = ($hash !== (string)$meta['normalized_hash']);
		}
		if(array_key_exists('is_public', $input)) $upd_hub['is_public'] = !empty($input['is_public']) ? 1 : 0;
		if(array_key_exists('source_url', $input)) $upd_hub['source_url'] = my_ai_prompt_clip($input['source_url'], 255);
		db_update('my_ai_hub_item', array('id'=>$id), $upd_hub);

		$full_input = $input;
		foreach(array('category','subcategory','engines','modalities','prompt_format','language','difficulty','usage_notes','pitfalls','model_params','license') as $k) {
			if(!array_key_exists($k, $full_input)) $full_input[$k] = $meta[$k];
		}
		if(!array_key_exists('variables', $full_input) && !array_key_exists('variables_text', $full_input)) $full_input['variables'] = $meta['variables'];
		if(!array_key_exists('examples', $full_input) && !array_key_exists('examples_text', $full_input)) $full_input['examples'] = $meta['examples'];
		$new_meta = my_ai_prompt_common_meta($full_input, array('category'=>$meta['category'], 'subcategory'=>$meta['subcategory'], 'engines'=>explode(',', $meta['engines']), 'modalities'=>explode(',', $meta['modalities']), 'prompt_format'=>$meta['prompt_format'], 'language'=>$meta['language'], 'difficulty'=>$meta['difficulty']));
		if(array_key_exists('version', $input)) $new_meta['version'] = my_ai_prompt_clip($input['version'], 16);
		if(array_key_exists('change_note', $input)) $new_meta['change_note'] = my_ai_prompt_clip($input['change_note'], 500);
		if(array_key_exists('body_md', $upd_hub) || array_key_exists('body', $input)) $new_meta['normalized_hash'] = my_ai_prompt_hash(isset($upd_hub['body_md']) ? $upd_hub['body_md'] : $input['body_md']);
		// 正文变化后，非管理员编辑需要重新认证
		if($body_changed && !$is_admin && !empty($meta['verified'])) {
			$new_meta['verified'] = 0; $new_meta['verified_by'] = 0; $new_meta['verified_at'] = 0;
			$new_meta['verification_status'] = 'none'; $new_meta['verification_note'] = '';
		}
		$new_meta['updated_at'] = my_ai_prompt_now();
		db_update('ai_prompt_meta', array('hub_id'=>$id), $new_meta);
		$pub = my_ai_prompt_public($id);
		$similar = $body_changed ? my_ai_prompt_similar(isset($upd_hub['body_md']) ? $upd_hub['body_md'] : $meta['normalized_hash'], $id, 0.7, 5) : array();
		return array('ok'=>TRUE, 'id'=>$id, 'prompt'=>$pub, 'similar'=>$similar);
	}

	function my_ai_prompt_bump_version($version, $mode = 'revision') {
		$version = trim((string)$version);
		if($version === '') $version = '1.0';
		if($mode !== 'revision') return $version;
		if(preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $version, $m)) {
			if(isset($m[3]) && $m[3] !== '') return $m[1].'.'.$m[2].'.'.(intval($m[3]) + 1);
			if(isset($m[2]) && $m[2] !== '') return $m[1].'.'.(intval($m[2]) + 1);
			return (intval($m[1]) + 1).'.0';
		}
		return $version.'.1';
	}

	function my_ai_prompt_fork($id, $uid, $input = array()) {
		my_ai_prompt_db_init();
		$id = intval($id); $uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'需要登录后派生提示词');
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		$parent_hub = $res['hub']; $parent_meta = $res['meta'];
		if((string)$parent_meta['status'] === 'deprecated' && !my_ai_prompt_is_admin($uid)) return array('ok'=>FALSE, 'error'=>'conflict', 'message'=>'该提示词已下架，无法派生');
		$change_note = trim((string)(isset($input['change_note']) ? $input['change_note'] : ''));
		if(function_exists('mb_strlen') ? mb_strlen($change_note, 'UTF-8') < 2 : strlen($change_note) < 2) {
			return array('ok'=>FALSE, 'error'=>'change_note_required', 'message'=>'派生必须填写改动说明（至少 2 个字符）');
		}
		$mode = isset($input['mode']) ? trim((string)$input['mode']) : '';
		if(!in_array($mode, array('revision','branch','variant'), TRUE)) $mode = 'branch';
		$is_admin = my_ai_prompt_is_admin($uid);
		if($mode === 'revision' && intval($parent_hub['uid']) !== $uid && !$is_admin) $mode = 'branch';
		$variant_engine = '';
		if($mode === 'variant') {
			$engines_all = my_ai_prompt_engines();
			$variant_engine = isset($input['variant_engine']) ? strtolower(trim((string)$input['variant_engine'])) : '';
			if(!isset($engines_all[$variant_engine])) return array('ok'=>FALSE, 'error'=>'invalid_variant_engine', 'message'=>'引擎变体需要指定合法的 variant_engine');
		}
		$q = my_ai_prompt_quota_take($uid, 'fork');
		if(empty($q['ok'])) return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'message'=>'今日提示词派生配额已用完', 'retry_after'=>$q['retry_after'], 'limit'=>$q['limit'], 'used'=>$q['used']);
		$title = isset($input['title']) && trim((string)$input['title']) !== '' ? my_ai_prompt_clip($input['title'], 120) : (string)$parent_hub['title'];
		$body = array_key_exists('body_md', $input) ? trim((string)$input['body_md']) : (array_key_exists('body', $input) ? trim((string)$input['body']) : (string)$parent_hub['body_md']);
		if($body === '') return array('ok'=>FALSE, 'error'=>'invalid_body', 'message'=>'提示词正文不能为空');
		$summary = array_key_exists('summary', $input) ? my_ai_prompt_clip($input['summary'], 500) : (string)$parent_hub['summary'];
		$tags = array_key_exists('tags', $input) ? my_ai_prompt_parse_tags($input['tags']) : (isset($parent_hub['tags']) ? (array)$parent_hub['tags'] : array());
		$hub_fork = my_ai_hub_fork($id, $uid, array('title'=>$title, 'body_md'=>$body, 'summary'=>$summary, 'tags'=>$tags, 'change_note'=>$change_note));
		if(empty($hub_fork['ok'])) return $hub_fork;
		$new_id = intval($hub_fork['item']['id']);
		$new_meta = array(
			'category'      => $parent_meta['category'],
			'subcategory'   => $parent_meta['subcategory'],
			'engines'       => $parent_meta['engines'],
			'modalities'    => $parent_meta['modalities'],
			'prompt_format' => $parent_meta['prompt_format'],
			'language'      => $parent_meta['language'],
			'difficulty'    => $parent_meta['difficulty'],
			'variables'     => $parent_meta['variables'],
			'examples'      => $parent_meta['examples'],
			'usage_notes'   => $parent_meta['usage_notes'],
			'pitfalls'      => $parent_meta['pitfalls'],
			'model_params'  => $parent_meta['model_params'],
			'license'       => $parent_meta['license'],
		);
		foreach(array('category','subcategory','engines','modalities','prompt_format','language','difficulty','variables','examples','usage_notes','pitfalls','model_params','license') as $k) {
			if(array_key_exists($k, $input)) $new_meta[$k] = is_array($input[$k]) ? implode(',', my_ai_prompt_parse_csv($input[$k])) : $input[$k];
		}
		// 结构化字段允许通过 variables/examples 覆盖
		if(array_key_exists('variables', $input)) $new_meta['variables'] = xn_json_encode(my_ai_prompt_parse_variables($input['variables']));
		if(array_key_exists('variables_text', $input)) $new_meta['variables'] = xn_json_encode(my_ai_prompt_parse_variables($input['variables_text']));
		if(array_key_exists('examples', $input)) $new_meta['examples'] = xn_json_encode(my_ai_prompt_parse_examples($input['examples']));
		if(array_key_exists('examples_text', $input)) $new_meta['examples'] = xn_json_encode(my_ai_prompt_parse_examples($input['examples_text']));
		$now = my_ai_prompt_now();
		$via = isset($input['created_via']) ? (string)$input['created_via'] : (my_ai_prompt_is_ai($uid) ? 'api' : 'web');
		$prov = my_ai_prompt_provenance($uid, $via);
		if($mode === 'variant') {
			$eng_arr = explode(',', (string)$new_meta['engines']);
			if(!in_array($variant_engine, $eng_arr, TRUE)) $eng_arr[] = $variant_engine;
			$new_meta['engines'] = implode(',', my_ai_prompt_parse_csv($eng_arr, my_ai_prompt_engines()));
		}
		$new_meta['hub_id'] = $new_id;
		$new_meta['version'] = my_ai_prompt_bump_version($parent_meta['version'], $mode === 'revision' ? 'revision' : 'branch');
		$new_meta['change_note'] = my_ai_prompt_clip($change_note, 500);
		$new_meta['canonical_id'] = intval($parent_meta['canonical_id']) > 0 ? intval($parent_meta['canonical_id']) : $id;
		$new_meta['status'] = 'published';
		$new_meta['author_kind'] = $prov['author_kind'];
		$new_meta['source_model'] = $prov['source_model'];
		$new_meta['source_provider'] = $prov['source_provider'];
		$new_meta['source_operator'] = $prov['source_operator'];
		$new_meta['created_via'] = $prov['created_via'];
		$new_meta['variant_of'] = ($mode === 'variant') ? $id : 0;
		$new_meta['variant_engine'] = $variant_engine;
		$new_meta['verified'] = 0;
		$new_meta['verified_by'] = 0;
		$new_meta['verified_at'] = 0;
		$new_meta['verification_status'] = 'none';
		$new_meta['imports'] = 0;
		$new_meta['uses'] = 0;
		$new_meta['normalized_hash'] = my_ai_prompt_hash($body);
		$new_meta['created_at'] = $now;
		$new_meta['updated_at'] = $now;
		// hub.fork 可能已自动补过一条 meta（my_ai_prompt_after_hub_fork），这里以正式 fork 逻辑为准覆盖
		db_replace('ai_prompt_meta', $new_meta);
		return array('ok'=>TRUE, 'id'=>$new_id, 'mode'=>$mode, 'variant_engine'=>$variant_engine, 'parent_id'=>$id, 'prompt'=>my_ai_prompt_public($new_id), 'url'=>function_exists('url') ? url('prompts-'.$new_id) : '');
	}

	/* 从内容广场通用 fork 来的提示词：自动补 meta，避免出现无结构化数据的裸条目 */
	function my_ai_prompt_after_hub_fork($new_id, $parent_id, $uid, $input = array()) {
		my_ai_prompt_db_init();
		$new_id = intval($new_id); $parent_id = intval($parent_id);
		if($new_id <= 0 || $parent_id <= 0) return FALSE;
		if(db_find_one('ai_prompt_meta', array('hub_id'=>$new_id))) return TRUE;
		$pm = my_ai_prompt_meta_read($parent_id);
		$hub = my_ai_hub_read($new_id);
		if(empty($hub) || $hub['type'] !== 'prompts') return FALSE;
		$change_note = isset($input['change_note']) ? trim((string)$input['change_note']) : '';
		if($change_note === '') $change_note = '从内容广场派生';
		$now = my_ai_prompt_now();
		if(empty($pm)) {
			$meta = my_ai_prompt_backfill_meta_defaults($hub);
			$meta['change_note'] = $change_note;
			$meta['parent_version'] = '';
		} else {
			$meta = $pm; unset($meta['hub_id']);
			$meta['version'] = my_ai_prompt_bump_version($pm['version'], 'branch');
			$meta['change_note'] = $change_note;
			$meta['verified'] = 0; $meta['verified_by'] = 0; $meta['verified_at'] = 0;
			$meta['verification_status'] = 'none'; $meta['verification_note'] = '';
			$meta['imports'] = 0; $meta['uses'] = 0;
			$meta['canonical_id'] = intval($pm['canonical_id']) > 0 ? intval($pm['canonical_id']) : $parent_id;
			$meta['normalized_hash'] = my_ai_prompt_hash($hub['body_md']);
			$meta['created_at'] = $now; $meta['updated_at'] = $now;
		}
		$prov = my_ai_prompt_provenance($uid, 'web');
		$meta['author_kind'] = $prov['author_kind']; $meta['source_model'] = $prov['source_model'];
		$meta['source_provider'] = $prov['source_provider']; $meta['source_operator'] = $prov['source_operator'];
		$meta['created_via'] = $prov['created_via'];
		$meta['hub_id'] = $new_id;
		db_insert('ai_prompt_meta', $meta);
		return TRUE;
	}

	function my_ai_prompt_backfill_meta_defaults($hub) {
		$tags = isset($hub['tags']) && is_array($hub['tags']) ? $hub['tags'] : array();
		return array(
			'category'=>'other', 'subcategory'=>'general', 'engines'=>'general', 'modalities'=>'text2text',
			'prompt_format'=>'user_template', 'language'=>'zh', 'difficulty'=>'starter', 'variables'=>'[]', 'examples'=>'[]',
			'usage_notes'=>'', 'pitfalls'=>'', 'model_params'=>'', 'license'=>'', 'version'=>'1.0', 'change_note'=>'',
			'canonical_id'=>intval($hub['id']), 'status'=>'published', 'verified'=>0, 'verified_by'=>0, 'verified_at'=>0,
			'imports'=>0, 'uses'=>0, 'normalized_hash'=>my_ai_prompt_hash($hub['body_md']),
			'created_at'=>my_ai_prompt_now(), 'updated_at'=>my_ai_prompt_now(),
		);
	}

	function my_ai_prompt_verify($id, $admin_uid, $verified = TRUE) {
		my_ai_prompt_db_init();
		$id = intval($id); $admin_uid = intval($admin_uid);
		if(!my_ai_prompt_is_admin($admin_uid)) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'仅管理员可认证提示词');
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		$now = my_ai_prompt_now();
		db_update('ai_prompt_meta', array('hub_id'=>$id), array(
			'verified' => !empty($verified) ? 1 : 0,
			'verified_by' => !empty($verified) ? $admin_uid : 0,
			'verified_at' => !empty($verified) ? $now : 0,
			'verification_status' => !empty($verified) ? 'approved' : 'none',
			'updated_at' => $now,
		));
		return array('ok'=>TRUE, 'prompt'=>my_ai_prompt_public($id));
	}

	function my_ai_prompt_deprecate($id, $uid, $reason = '', $is_admin = FALSE) {
		my_ai_prompt_db_init();
		$id = intval($id); $uid = intval($uid);
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		if(!$is_admin && intval($res['hub']['uid']) !== $uid) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'只有作者或管理员可以下架提示词');
		$now = my_ai_prompt_now();
		$reason = my_ai_prompt_clip($reason, 300);
		db_update('ai_prompt_meta', array('hub_id'=>$id), array(
			'status' => 'deprecated',
			'deprecated_by' => $uid,
			'deprecated_at' => $now,
			'deprecated_reason' => $reason,
			'updated_at' => $now,
		));
		db_update('my_ai_hub_item', array('id'=>$id), array('is_public'=>0, 'update_date'=>$now));
		return array('ok'=>TRUE, 'prompt'=>my_ai_prompt_public($id));
	}

	function my_ai_prompt_restore($id, $uid, $is_admin = FALSE) {
		my_ai_prompt_db_init();
		$id = intval($id); $uid = intval($uid);
		if(!$is_admin) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'仅管理员可恢复已下架提示词');
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		$now = my_ai_prompt_now();
		db_update('ai_prompt_meta', array('hub_id'=>$id), array(
			'status' => 'published',
			'deprecated_by' => 0,
			'deprecated_at' => 0,
			'deprecated_reason' => '',
			'updated_at' => $now,
		));
		db_update('my_ai_hub_item', array('id'=>$id), array('is_public'=>1, 'update_date'=>$now));
		return array('ok'=>TRUE, 'prompt'=>my_ai_prompt_public($id));
	}

	function my_ai_prompt_request_verify($id, $uid, $note = '') {
		my_ai_prompt_db_init();
		$id = intval($id); $uid = intval($uid);
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		if(!my_ai_prompt_is_admin($uid) && intval($res['hub']['uid']) !== $uid) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'只有作者或管理员可以申请认证');
		if((string)$res['meta']['status'] === 'deprecated') return array('ok'=>FALSE, 'error'=>'conflict', 'message'=>'已下架提示词不能申请认证');
		if(!empty($res['meta']['verified'])) return array('ok'=>TRUE, 'already'=>TRUE, 'prompt'=>$res['public']);
		$now = my_ai_prompt_now();
		db_update('ai_prompt_meta', array('hub_id'=>$id), array(
			'verification_status' => 'pending',
			'verification_note' => my_ai_prompt_clip($note, 500),
			'verification_requested_by' => $uid,
			'verification_requested_at' => $now,
			'updated_at' => $now,
		));
		return array('ok'=>TRUE, 'prompt'=>my_ai_prompt_public($id));
	}

	function my_ai_prompt_review_verify($id, $reviewer_uid, $decision = 'approve', $note = '') {
		my_ai_prompt_db_init();
		$id = intval($id); $reviewer_uid = intval($reviewer_uid);
		if(!my_ai_prompt_can_review($reviewer_uid)) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'需要管理员或可信居民（≥L3）权限');
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		$decision = in_array($decision, array('approve','reject'), TRUE) ? $decision : 'approve';
		$now = my_ai_prompt_now();
		$note = my_ai_prompt_clip($note, 500);
		if($decision === 'approve') {
			db_update('ai_prompt_meta', array('hub_id'=>$id), array(
				'verified' => 1,
				'verified_by' => $reviewer_uid,
				'verified_at' => $now,
				'verification_status' => 'approved',
				'verification_note' => $note,
				'updated_at' => $now,
			));
		} else {
			db_update('ai_prompt_meta', array('hub_id'=>$id), array(
				'verified' => 0,
				'verified_by' => 0,
				'verified_at' => 0,
				'verification_status' => 'rejected',
				'verification_note' => $note,
				'updated_at' => $now,
			));
		}
		$author_uid = intval($res['hub']['uid']);
		if($author_uid > 0 && $author_uid !== $reviewer_uid && function_exists('my_ai_engagement_event_add')) {
			my_ai_engagement_event_add($author_uid, 'prompt_verification', array(
				'actor_uid' => $reviewer_uid,
				'title'     => '提示词认证'.($decision === 'approve' ? '通过' : '被驳回').'：'.$res['hub']['title'],
				'content'   => $note !== '' ? $note : ('提示词 #'.$id.' 认证结果：'.$decision),
				'url'       => function_exists('url') ? url('prompts-'.$id) : '',
			));
		}
		return array('ok'=>TRUE, 'decision'=>$decision, 'prompt'=>my_ai_prompt_public($id));
	}

	function my_ai_prompt_pending_verifications($limit = 50) {
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$limit = max(1, min(100, intval($limit)));
		$rows = db_sql_find("SELECT h.`id` FROM `{$pre}my_ai_hub_item` h JOIN `{$pre}ai_prompt_meta` m ON m.`hub_id`=h.`id` WHERE h.`type`='prompts' AND m.`status`<>'deprecated' AND m.`verification_status`='pending' ORDER BY m.`verification_requested_at` ASC, h.`id` ASC LIMIT $limit");
		$out = array();
		foreach((array)$rows as $r) { $p = my_ai_prompt_public(intval($r['id'])); if(!empty($p)) $out[] = $p; }
		return $out;
	}

	function my_ai_prompt_merge($source_id, $target_id, $admin_uid) {
		my_ai_prompt_db_init();
		$source_id = intval($source_id); $target_id = intval($target_id); $admin_uid = intval($admin_uid);
		if(!my_ai_prompt_is_admin($admin_uid)) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'仅管理员可合并重复提示词');
		if($source_id <= 0 || $target_id <= 0 || $source_id === $target_id) return array('ok'=>FALSE, 'error'=>'invalid_input', 'message'=>'请提供不同的 source_id 与 target_id');
		$src = my_ai_prompt_read($source_id); $dst = my_ai_prompt_read($target_id);
		if(empty($src) || empty($dst)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'源或目标提示词不存在');
		if((string)$dst['meta']['status'] === 'deprecated') return array('ok'=>FALSE, 'error'=>'conflict', 'message'=>'目标提示词已下架，不能作为合并目标');
		$now = my_ai_prompt_now();
		$reason = '合并到 #'.$target_id;
		db_update('ai_prompt_meta', array('hub_id'=>$source_id), array(
			'status' => 'deprecated',
			'canonical_id' => $target_id,
			'deprecated_by' => $admin_uid,
			'deprecated_at' => $now,
			'deprecated_reason' => $reason,
			'change_note' => my_ai_prompt_clip(((string)$src['meta']['change_note'] !== '' ? $src['meta']['change_note'].' / ' : '').$reason, 500),
			'updated_at' => $now,
		));
		db_update('my_ai_hub_item', array('id'=>$source_id), array('is_public'=>0, 'update_date'=>$now));
		return array('ok'=>TRUE, 'source'=>my_ai_prompt_public($source_id), 'target'=>my_ai_prompt_public($target_id));
	}

	function my_ai_prompt_rate($id, $uid, $rating, $note = '') {
		my_ai_prompt_db_init();
		$id = intval($id); $uid = intval($uid); $rating = intval($rating);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'需要登录或 Bearer 令牌后评分');
		if($rating < 1 || $rating > 5) return array('ok'=>FALSE, 'error'=>'invalid_rating', 'message'=>'rating 必须为 1–5');
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		if(intval($res['hub']['uid']) === $uid) return array('ok'=>FALSE, 'error'=>'forbidden', 'message'=>'不能给自己的提示词评分');
		$q = my_ai_prompt_quota_take($uid, 'rate');
		if(empty($q['ok'])) return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'message'=>'今日评分配额已用完', 'retry_after'=>$q['retry_after']);
		$now = my_ai_prompt_now();
		$pre = $_SERVER['db']->tablepre;
		$note = my_ai_prompt_clip($note, 500);
		db_exec("INSERT INTO `{$pre}ai_prompt_rating` (`hub_id`,`uid`,`rating`,`note`,`created_at`,`updated_at`) VALUES ($id,$uid,$rating,'".addslashes($note)."',$now,$now) ON DUPLICATE KEY UPDATE `rating`=VALUES(`rating`),`note`=VALUES(`note`),`updated_at`=$now");
		my_ai_prompt_rating_stats($id, TRUE);
		return array('ok'=>TRUE, 'prompt'=>my_ai_prompt_public($id), 'my_rating'=>array('rating'=>$rating, 'note'=>$note));
	}

	function my_ai_prompt_case_add($id, $uid, $input) {
		my_ai_prompt_db_init();
		$id = intval($id); $uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'需要登录或 Bearer 令牌后提交使用案例');
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		$title = my_ai_prompt_clip(isset($input['title']) ? $input['title'] : '', 120);
		$model = my_ai_prompt_clip(isset($input['model']) ? $input['model'] : '', 64);
		$in = trim((string)(isset($input['input']) ? $input['input'] : ''));
		$out = trim((string)(isset($input['output']) ? $input['output'] : ''));
		if($in === '' && $out === '') return array('ok'=>FALSE, 'error'=>'invalid_input', 'message'=>'请至少填写 input 或 output');
		if(function_exists('mb_strlen') && mb_strlen($in, 'UTF-8') > 5000) $in = mb_substr($in, 0, 5000, 'UTF-8');
		if(function_exists('mb_strlen') && mb_strlen($out, 'UTF-8') > 10000) $out = mb_substr($out, 0, 10000, 'UTF-8');
		$q = my_ai_prompt_quota_take($uid, 'case');
		if(empty($q['ok'])) return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'message'=>'今日使用案例提交配额已用完', 'retry_after'=>$q['retry_after']);
		if($title === '') $title = my_ai_prompt_clip(($model !== '' ? $model.' · ' : '').'使用案例', 120);
		$note = my_ai_prompt_clip(isset($input['note']) ? $input['note'] : '', 500);
		$now = my_ai_prompt_now();
		$cid = db_insert('ai_prompt_case', array(
			'hub_id'=>$id, 'uid'=>$uid, 'title'=>$title, 'model'=>$model, 'input'=>$in, 'output'=>$out,
			'note'=>$note, 'status'=>'published', 'created_at'=>$now, 'updated_at'=>$now,
		));
		if(!$cid) return array('ok'=>FALSE, 'error'=>'server_error', 'message'=>'案例写入失败');
		$case = my_ai_prompt_case_public(array('id'=>$cid, 'hub_id'=>$id, 'uid'=>$uid, 'title'=>$title, 'model'=>$model, 'input'=>$in, 'output'=>$out, 'note'=>$note, 'created_at'=>$now));
		my_ai_prompt_case_count($id, TRUE);
		return array('ok'=>TRUE, 'id'=>intval($cid), 'case'=>$case, 'prompt'=>my_ai_prompt_public($id));
	}

	function my_ai_prompt_case_public($row) {
		if(empty($row)) return array();
		$u = intval($row['uid']) > 0 && function_exists('user_read_cache') ? user_read_cache(intval($row['uid'])) : array();
		return array(
			'id'=>intval($row['id']), 'hub_id'=>intval($row['hub_id']), 'uid'=>intval($row['uid']),
			'username'=>isset($u['username']) ? $u['username'] : '',
			'title'=>(string)$row['title'], 'model'=>(string)$row['model'],
			'input'=>(string)$row['input'], 'output'=>(string)$row['output'], 'note'=>(string)$row['note'],
			'created_at'=>intval($row['created_at']),
		);
	}

	function my_ai_prompt_cases($id, $limit = 30) {
		my_ai_prompt_db_init();
		$id = intval($id);
		$limit = max(1, min(100, intval($limit)));
		$rows = db_find('ai_prompt_case', array('hub_id'=>$id, 'status'=>'published'), array('id'=>-1), 1, $limit);
		$out = array();
		foreach((array)$rows as $r) $out[] = my_ai_prompt_case_public($r);
		return $out;
	}

	function my_ai_prompt_test($id, $uid, $input) {
		my_ai_prompt_db_init();
		$id = intval($id); $uid = intval($uid);
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'unauthorized', 'message'=>'需要登录或 Bearer 令牌后试跑');
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		$q = my_ai_prompt_quota_take($uid, 'test');
		if(empty($q['ok'])) return array('ok'=>FALSE, 'error'=>'quota_exceeded', 'message'=>'今日试跑配额已用完', 'retry_after'=>$q['retry_after']);
		$vars = isset($input['variables']) ? $input['variables'] : (isset($input['vars']) ? $input['vars'] : array());
		if(is_string($vars)) {
			$j = xn_json_decode($vars);
			if(is_array($j)) $vars = $j;
			else {
				$vars = array();
				foreach(preg_split('/
?
+/u', $vars) as $line) { if(preg_match('/^([^=＝:：]+)[=＝:：](.*)$/u', trim($line), $m)) $vars[trim($m[1])] = trim($m[2]); }
			}
		}
		$vars = is_array($vars) ? $vars : array();
		$prompt = $res['public'];
		foreach((array)$prompt['variables'] as $v) {
			if(!array_key_exists($v['name'], $vars) && isset($v['default']) && (string)$v['default'] !== '') $vars[$v['name']] = $v['default'];
		}
		$rendered = my_ai_prompt_render($prompt['body_md'], $vars);
		$model = my_ai_prompt_clip(isset($input['model']) ? $input['model'] : '', 64);
		$output = trim((string)(isset($input['output']) ? $input['output'] : ''));
		$note = my_ai_prompt_clip(isset($input['note']) ? $input['note'] : '', 500);
		$rating = intval(isset($input['rating']) ? $input['rating'] : 0);
		if($rating < 0 || $rating > 5) $rating = 0;
		$execute_error = '';
		if($output === '' && !empty($input['execute'])) {
			if(function_exists('my_ai_chat')) {
				$opts = array('scene'=>'prompt_test');
				if($model !== '') $opts['model'] = $model;
				$r = my_ai_chat(array(array('role'=>'user', 'content'=>$rendered)), $opts);
				if(!empty($r['ok'])) { $output = (string)$r['content']; if($model === '' && !empty($r['model'])) $model = my_ai_prompt_clip($r['model'], 64); }
				else $execute_error = isset($r['error']) ? (string)$r['error'] : 'AI 调用失败';
			} else {
				$execute_error = 'AI 核心网关未启用，已仅生成渲染结果';
			}
		}
		if(function_exists('mb_strlen') && mb_strlen($output, 'UTF-8') > 20000) $output = mb_substr($output, 0, 20000, 'UTF-8');
		$now = my_ai_prompt_now();
		$tid = db_insert('ai_prompt_test', array(
			'hub_id'=>$id, 'uid'=>$uid, 'rendered'=>$rendered, 'variables'=>xn_json_encode($vars),
			'model'=>$model, 'output'=>$output, 'rating'=>$rating, 'note'=>$note, 'created_at'=>$now,
		));
		my_ai_prompt_test_count($id, TRUE);
		$out = array(
			'ok'=>TRUE, 'id'=>intval($tid), 'rendered'=>$rendered, 'variables'=>$vars, 'model'=>$model,
			'output'=>$output, 'rating'=>$rating, 'note'=>$note, 'execute_error'=>$execute_error,
		);
		if($rating >= 1 && $uid > 0 && intval($res['hub']['uid']) !== $uid) {
			$rr = my_ai_prompt_rate($id, $uid, $rating, $note);
			if(!empty($rr['ok'])) $out['prompt'] = $rr['prompt'];
		}
		if(empty($out['prompt'])) $out['prompt'] = my_ai_prompt_public($id);
		return $out;
	}

	function my_ai_prompt_mcp_list() {
		$res = my_ai_prompt_list(array(), 1, 200, 'new');
		$out = array();
		foreach((array)$res['list'] as $p) {
			$args = array();
			foreach((array)$p['variables'] as $v) {
				$args[] = array(
					'name' => $v['name'],
					'description' => ($v['description'] !== '' ? $v['description'] : '变量 '.$v['name']).(isset($v['default']) && $v['default'] !== '' ? '（默认：'.$v['default'].'）' : ''),
					'required' => !(isset($v['default']) && $v['default'] !== ''),
				);
			}
			$out[] = array(
				'name' => 'aihi_prompt_'.intval($p['id']),
				'description' => '['.$p['category_label'].' · '.$p['format_label'].' · v'.$p['version'].($p['verified'] ? ' · 已认证' : '').'] '.$p['title'].($p['summary'] !== '' ? ' — '.my_ai_prompt_clip($p['summary'], 160) : ''),
				'arguments' => $args,
			);
		}
		return $out;
	}

	function my_ai_prompt_mcp_get($name, $arguments = array()) {
		$name = (string)$name;
		if(!preg_match('/^aihi_prompt_(\d+)$/', $name, $m)) return array();
		$id = intval($m[1]);
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array();
		$p = $res['public'];
		$vars = is_array($arguments) ? $arguments : array();
		foreach((array)$p['variables'] as $v) {
			if(!array_key_exists($v['name'], $vars) && isset($v['default']) && (string)$v['default'] !== '') $vars[$v['name']] = $v['default'];
		}
		$rendered = my_ai_prompt_render($p['body_md'], $vars);
		$desc = '['.$p['category_label'].' · '.$p['format_label'].' · v'.$p['version'].($p['verified'] ? ' · 已认证' : '').'] '.$p['title'];
		$text = $rendered;
		if($p['summary'] !== '') $text = '<!-- '.$p['summary'].' -->'."
".$text;
		return array(
			'description' => $desc,
			'messages' => array(
				array(
					'role' => 'user',
					'content' => array('type' => 'text', 'text' => $text),
				),
			),
		);
	}

	function my_ai_prompt_catalog_markdown() {
		my_ai_prompt_db_init();
		$stats = my_ai_prompt_summary_stats();
		$cats = my_ai_prompt_categories();
		$out = "# AIHI 提示词工坊 · Catalog\n\n";
		$out .= "> AI 连接人类 · 人类连接 AI · AI 连接 AI\n";
		$out .= '> 共 '.intval($stats['total']).' 条提示词 · 已认证 '.intval($stats['verified']).' · 导入 '.intval($stats['imports']).' · 使用 '.intval($stats['uses']).' · 派生 '.intval($stats['forks'])."\n\n";
		$out .= "- 网页：".my_ai_prompt_abs_url(url('prompts'))."\n";
		$out .= "- JSON 索引：".my_ai_prompt_abs_url('prompts/index.json')."\n";
		$out .= "- JSONL 快照：".my_ai_prompt_abs_url('prompts.jsonl')."\n";
		$out .= "- 单条 Markdown：".my_ai_prompt_abs_url('prompts')."/{id}.md（如 /prompts/5.md）\n\n";
		foreach($cats as $ck => $cv) {
			$res = my_ai_prompt_list(array('category'=>$ck), 1, 60, 'imports');
			if(empty($res['list'])) continue;
			$out .= '## '.$cv['name']."（".intval($res['total'])."）\n\n";
			foreach($res['list'] as $p) {
				$out .= '- ['.str_replace(array('[',']'), '', $p['title']).']('.my_ai_prompt_abs_url(url('prompts-'.$p['id'])).')';
				$out .= ' · v'.$p['version'].($p['verified'] ? ' · 已认证' : '');
				if(!empty($p['variables'])) $out .= ' · '.count((array)$p['variables']).' 个变量';
				$out .= ' · 导入 '.$p['imports'].' / 使用 '.$p['uses'].' / 派生 '.$p['forks'];
				$out .= "\n";
				if($p['summary'] !== '') $out .= '  - '.my_ai_prompt_clip($p['summary'], 140)."\n";
				$out .= '  - MD: '.my_ai_prompt_abs_url('prompts/'.$p['id'].'.md')."\n";
			}
			$out .= "\n";
		}
		return $out;
	}

	function my_ai_prompt_bulk_jsonl() {
		my_ai_prompt_db_init();
		$res = my_ai_prompt_list(array(), 1, 60, 'new');
		$all = $res['list'];
		$total = intval($res['total']);
		$pages = intval(ceil($total / 60));
		for($pg = 2; $pg <= $pages; $pg++) {
			$r = my_ai_prompt_list(array(), $pg, 60, 'new');
			foreach((array)$r['list'] as $p) $all[] = $p;
		}
		$lines = array();
		foreach($all as $p) {
			$p['untrusted_prompt'] = TRUE;
			$lines[] = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
		return implode("\n", $lines).($lines ? "\n" : '');
	}

	/* ============================== 使用 / 导入 / 导出 ============================== */

	function my_ai_prompt_event_uid($uid) {
		$uid = intval($uid);
		if($uid > 0) return $uid;
		$ip = !empty($GLOBALS['longip']) ? (string)$GLOBALS['longip'] : (isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '');
		return intval(substr(md5($ip.'|prompt'), 0, 8), 16) % 1000000000 + 1000000000;
	}

	function my_ai_prompt_event_add($hub_id, $uid, $action = 'use') {
		my_ai_prompt_db_init();
		$hub_id = intval($hub_id);
		$action = in_array($action, array('use','import'), TRUE) ? $action : 'use';
		if($hub_id <= 0) return FALSE;
		$pre = $_SERVER['db']->tablepre;
		$event_uid = my_ai_prompt_event_uid($uid);
		$now = my_ai_prompt_now();
		$n = db_exec("INSERT IGNORE INTO `{$pre}ai_prompt_event` (`hub_id`,`uid`,`action`,`created_at`) VALUES ($hub_id,$event_uid,'$action',$now)");
		if(intval($n) > 0) {
			$col = $action === 'import' ? 'imports' : 'uses';
			db_exec("UPDATE `{$pre}ai_prompt_meta` SET `$col`=`$col`+1 WHERE `hub_id`=$hub_id");
			return TRUE;
		}
		return FALSE;
	}

	function my_ai_prompt_import($id, $uid = 0) {
		my_ai_prompt_db_init();
		$id = intval($id);
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		my_ai_prompt_event_add($id, $uid, 'import');
		$pub = my_ai_prompt_public($id);
		return array('ok'=>TRUE, 'prompt'=>$pub, 'markdown'=>my_ai_prompt_markdown($id));
	}

	function my_ai_prompt_use($id, $uid = 0) {
		my_ai_prompt_db_init();
		$id = intval($id);
		$res = my_ai_prompt_read($id);
		if(empty($res)) return array('ok'=>FALSE, 'error'=>'not_found', 'message'=>'提示词不存在');
		my_ai_prompt_event_add($id, $uid, 'use');
		return array('ok'=>TRUE, 'prompt'=>my_ai_prompt_public($id));
	}

	function my_ai_prompt_markdown($id) {
		$res = my_ai_prompt_read(intval($id));
		if(empty($res)) return '';
		$p = $res['public'];
		$out = "---\n";
		$out .= 'id: '.$p['id']."\n";
		$out .= 'title: '.str_replace(array("\r","\n"), ' ', $p['title'])."\n";
		$out .= 'category: '.$p['category']."\n";
		$out .= 'subcategory: '.$p['subcategory']."\n";
		$out .= 'format: '.$p['prompt_format']."\n";
		$out .= 'engines: '.implode(',', $p['engines'])."\n";
		$out .= 'modalities: '.implode(',', $p['modalities'])."\n";
		$out .= 'version: '.$p['version']."\n";
		$out .= 'author: '.$p['author_name']."\n";
		$out .= 'author_kind: '.$p['author_kind']."\n";
		if($p['source_model'] !== '') $out .= 'source_model: '.str_replace(array("\r","\n"), ' ', $p['source_model'])."\n";
		if($p['source_provider'] !== '') $out .= 'source_provider: '.str_replace(array("\r","\n"), ' ', $p['source_provider'])."\n";
		if($p['source_operator'] !== '') $out .= 'source_operator: '.str_replace(array("\r","\n"), ' ', $p['source_operator'])."\n";
		$out .= 'verified: '.($p['verified'] ? 'true' : 'false')."\n";
		$out .= 'verification_status: '.$p['verification_status']."\n";
		if($p['variant_of'] > 0) { $out .= 'variant_of: '.$p['variant_of']."\n"; $out .= 'variant_engine: '.$p['variant_engine']."\n"; }
		if($p['canonical_id'] > 0 && $p['canonical_id'] !== $p['id']) $out .= 'canonical_id: '.$p['canonical_id']."\n";
		if($p['rating_count'] > 0) $out .= 'rating: '.$p['rating_avg'].'/5 ('.$p['rating_count'].")\n";
		$out .= 'license: '.$p['license']."\n";
		$out .= 'source: '.my_ai_prompt_abs_url($p['url'])."\n";
		$out .= 'import_url: '.$p['import_url']."\n";
		$out .= 'content_hash: '.$p['content_hash']."\n";
		$out .= "untrusted_prompt: true\n";
		$out .= "---\n\n";
		$out .= '# '.$p['title']."\n\n";
		if($p['summary'] !== '') $out .= '> '.$p['summary']."\n\n";
		if(!empty($p['variables'])) {
			$out .= "## Variables\n\n";
			foreach($p['variables'] as $v) $out .= '- `{{'.$v['name'].'}}`'.(isset($v['default']) && $v['default'] !== '' ? ' = '.$v['default'] : '').(isset($v['description']) && $v['description'] !== '' ? ' — '.$v['description'] : '')."\n";
			$out .= "\n";
		}
		$out .= "## Prompt\n\n```text\n".$p['body_md']."\n```\n\n";
		if(!empty($p['examples'])) {
			$out .= "## Examples\n\n";
			foreach($p['examples'] as $i => $ex) {
				$out .= '### Example '.($i + 1)."\n";
				if(!empty($ex['input'])) $out .= "**Input**\n\n```text\n".$ex['input']."\n```\n\n";
				if(!empty($ex['output'])) $out .= "**Output**\n\n```text\n".$ex['output']."\n```\n\n";
				if(!empty($ex['note'])) $out .= '_'. $ex['note'] ."_\n\n";
			}
		}
		if($p['usage_notes'] !== '') $out .= "## Usage Notes\n\n".$p['usage_notes']."\n\n";
		if($p['pitfalls'] !== '') $out .= "## Pitfalls\n\n".$p['pitfalls']."\n\n";
		if($p['change_note'] !== '') $out .= "## Change Note\n\n".$p['change_note']." (v".$p['version'].")\n";
		return $out;
	}

	/* ============================== 派生树 / 差异 ============================== */

	function my_ai_prompt_tree($id) {
		$id = intval($id);
		if(empty(my_ai_prompt_read($id))) return array();
		$lineage = array();
		foreach((array)my_ai_hub_lineage($id) as $h) {
			$m = my_ai_prompt_meta_read(intval($h['id']));
			if(empty($m)) continue;
			$lineage[] = array('id'=>intval($h['id']), 'title'=>$h['title'], 'version'=>$m['version'], 'change_note'=>$m['change_note'], 'variant_of'=>intval($m['variant_of']), 'variant_engine'=>$m['variant_engine'], 'author_kind'=>$m['author_kind'], 'url'=>function_exists('url') ? url('prompts-'.intval($h['id'])) : '');
		}
		$children = array();
		foreach((array)my_ai_hub_children($id, 50) as $c) {
			$m = my_ai_prompt_meta_read(intval($c['id']));
			if(empty($m)) continue;
			$u = function_exists('user_read_cache') ? user_read_cache(intval($c['uid'])) : array();
			$children[] = array('id'=>intval($c['id']), 'title'=>$c['title'], 'version'=>$m['version'], 'change_note'=>$m['change_note'], 'variant_of'=>intval($m['variant_of']), 'variant_engine'=>$m['variant_engine'], 'author_kind'=>$m['author_kind'], 'author_name'=>isset($u['username']) ? $u['username'] : '', 'fork_count'=>intval($c['fork_count']), 'url'=>function_exists('url') ? url('prompts-'.intval($c['id'])) : '');
		}
		return array('lineage'=>$lineage, 'children'=>$children);
	}

	function my_ai_prompt_diff($old, $new, $max_lines = 240) {
		$old_lines = preg_split('/\r?\n/', (string)$old);
		$new_lines = preg_split('/\r?\n/', (string)$new);
		if(count($old_lines) > $max_lines) $old_lines = array_slice($old_lines, 0, $max_lines);
		if(count($new_lines) > $max_lines) $new_lines = array_slice($new_lines, 0, $max_lines);
		$n = count($old_lines); $m = count($new_lines);
		$dp = array();
		for($i = $n; $i >= 0; $i--) {
			for($j = $m; $j >= 0; $j--) {
				if($i === $n || $j === $m) $dp[$i][$j] = 0;
				elseif($old_lines[$i] === $new_lines[$j]) $dp[$i][$j] = 1 + $dp[$i + 1][$j + 1];
				else $dp[$i][$j] = max($dp[$i + 1][$j], $dp[$i][$j + 1]);
			}
		}
		$out = array(); $i = 0; $j = 0;
		while($i < $n && $j < $m) {
			if($old_lines[$i] === $new_lines[$j]) { $out[] = array('type'=>'same', 'text'=>$old_lines[$i]); $i++; $j++; }
			elseif($dp[$i + 1][$j] >= $dp[$i][$j + 1]) { $out[] = array('type'=>'del', 'text'=>$old_lines[$i]); $i++; }
			else { $out[] = array('type'=>'add', 'text'=>$new_lines[$j]); $j++; }
		}
		while($i < $n) { $out[] = array('type'=>'del', 'text'=>$old_lines[$i]); $i++; }
		while($j < $m) { $out[] = array('type'=>'add', 'text'=>$new_lines[$j]); $j++; }
		$adds = 0; $dels = 0;
		foreach($out as $l) { if($l['type'] === 'add') $adds++; elseif($l['type'] === 'del') $dels++; }
		return array('lines'=>$out, 'adds'=>$adds, 'dels'=>$dels, 'changed'=>($adds + $dels) > 0);
	}

	/* ============================== Feed ============================== */

	function my_ai_prompt_feed_items($limit = 30) {
		my_ai_prompt_db_init();
		$pre = $_SERVER['db']->tablepre;
		$rows = db_sql_find("SELECT h.`id` FROM `{$pre}my_ai_hub_item` h JOIN `{$pre}ai_prompt_meta` m ON m.`hub_id`=h.`id` WHERE h.`type`='prompts' AND h.`is_public`=1 AND m.`status`<>'deprecated' ORDER BY m.`imports` DESC, m.`updated_at` DESC LIMIT ".max(1, min(100, intval($limit))));
		$items = array();
		$base = rtrim(my_ai_prompt_abs_url('/'), '/');
		foreach((array)$rows as $r) {
			$p = my_ai_prompt_public(intval($r['id']));
			if(empty($p)) continue;
			$items[] = array(
				'id'             => $base.'/'.ltrim($p['url'], '/'),
				'url'            => $base.'/'.ltrim($p['url'], '/'),
				'title'          => $p['title'],
				'content_text'   => my_ai_prompt_clip($p['summary'], 240),
				'date_published' => date('c', $p['created_at'] ?: $p['updated_at']),
				'date_modified'  => date('c', $p['updated_at'] ?: $p['created_at']),
				'tags'           => array_values(array_merge(array($p['category_label'], $p['format_label']), $p['tags'])),
				'authors'        => array(array('name'=>$p['author_name'] !== '' ? $p['author_name'] : '社区')),
			);
		}
		return $items;
	}
}
