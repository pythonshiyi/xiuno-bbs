<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * AI 音乐工具箱 —— 公共模型层
 * ------------------------------------------------------------
 *  - 提示词引擎（结构硬性 + 素材启发 + 动态避重 + 输入消毒）
 *  - 作品库 ai_music_work / 互动 ai_music_work_action / 用量 ai_music_usage
 *  - 计费、限流、权限、输出合规、友好错误
 *
 * 由 hook/model_inc_file.php 全局加载，路由与模板均可直接调用。
 */

if(!function_exists('my_aimusic_defaults')) {

	/* ============================== 配置 ============================== */

	function my_aimusic_defaults() {
		return array(
			'credits_cost'          => 10,   // 兼容旧配置：统一价
			'cost_lyrics'           => 10,
			'cost_prompts'          => 5,
			'cost_polish'           => 8,
			'cost_song'             => 20,
			'temperature'           => 1.15,
			'temperature_compose'   => 1.05,
			'rate_limit_per_min'    => 6,
			'rate_limit_per_day'    => 100,
			'allow_gids'            => '',    // 允许使用工具箱的用户组，空=全部
			'inline_tags'           => 0,     // 是否允许/要求内联演唱标签
			'plaza_on'              => 1,     // 作品广场
			'plaza_public_default'  => 1,     // 新作品默认公开
			'moderate_output'       => 1,     // 复用 my_ai_patrol 关键词做输出合规
			'stream_on'             => 0,     // 流式输出（歌词/润色），逐字显示
			'block_words'           => '',    // 额外屏蔽词
			'categories'            => array(),
			'prompts'               => array(),
			'forum_fid_lyrics'      => 0,
			'forum_fid_prompts'     => 0,
			'forum_fid_polish'      => 0,
			'prompt_lyrics'         => '',
			'prompt_prompts'        => '',
			'prompt_polish'         => '',
			'menu_items'            => array(),
			'nav_links'             => array(),
		);
	}

	function my_aimusic_setting() {
		$s = function_exists('kv_get') ? kv_get('ai_music_toolbox_setting') : array();
		if(!is_array($s)) $s = array();
		$s = array_merge(my_aimusic_defaults(), $s);
		foreach(array('inline_tags','plaza_on','plaza_public_default','moderate_output') as $k) {
			$s[$k] = intval($s[$k]) ? 1 : 0;
		}
		foreach(array('credits_cost','cost_lyrics','cost_prompts','cost_polish','cost_song','rate_limit_per_min','rate_limit_per_day') as $k) {
			$s[$k] = max(0, intval($s[$k]));
		}
		return $s;
	}

	/* --------------------------- 音乐导航（后台可配置） --------------------------- */

	function my_aimusic_default_nav() {
		return array(
			array('name'=>'谱乐AI', 'icon'=>'icon-headphones', 'desc'=>'国内优秀的 AI 音乐创作平台，专注中文歌曲生成。', 'url'=>'https://app.yourmusic.fun/'),
			array('name'=>'苏诺之音', 'icon'=>'icon-bolt', 'desc'=>'基于 Suno 模型的中文镜像站，访问更快。', 'url'=>'https://www.suno.cn/home/'),
			array('name'=>'Tunee AI', 'icon'=>'icon-sliders', 'desc'=>'专业的 AI 音乐生成与编辑工具，自定义选项丰富。', 'url'=>'https://www.tunee.ai/'),
			array('name'=>'Mureka AI', 'icon'=>'icon-star', 'desc'=>'面向创作者的 AI 音乐平台，支持商业化与版权保护。', 'url'=>'https://www.mureka.ai/'),
			array('name'=>'海绵音乐', 'icon'=>'icon-cloud', 'desc'=>'字节跳动旗下 AI 音乐工具，简单易用。', 'url'=>'https://www.haimian.com/'),
			array('name'=>'音潮（网易）', 'icon'=>'icon-waves', 'desc'=>'网易云音乐推出的 AI 创作工具。', 'url'=>'https://web.yinchaoyongxian.com/studio/wicexpo-create'),
			array('name'=>'Suno AI', 'icon'=>'icon-music', 'desc'=>'目前最强大的 AI 音乐生成器之一，支持完整歌曲与歌词。', 'url'=>'https://suno.com/'),
		);
	}

	function my_aimusic_nav_links($setting) {
		$links = (isset($setting['nav_links']) && is_array($setting['nav_links'])) ? $setting['nav_links'] : array();
		return $links ? array_values($links) : my_aimusic_default_nav();
	}

	// 解析后台文本：每行 名称|图标|描述|URL
	function my_aimusic_parse_nav_text($s) {
		$out = array();
		foreach(preg_split('/[\r\n]+/', (string)$s) as $line) {
			$line = trim($line);
			if($line === '') continue;
			$p = array_map('trim', explode('|', $line));
			if(empty($p[0]) || empty($p[3])) continue;
			$out[] = array(
				'name' => $p[0],
				'icon' => (!empty($p[1]) ? $p[1] : 'icon-link'),
				'desc' => (isset($p[2]) ? $p[2] : ''),
				'url'  => $p[3],
			);
		}
		return $out;
	}

	/* ============================== 建表 ============================== */

	function my_aimusic_db_init() {
		static $done = FALSE;
		if($done) return;
		$done = TRUE;
		global $db;
		if(empty($db)) return;
		if(intval(kv_get('ai_music_schema')) >= 1) return;
		$tp = $db->tablepre;

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_music_work` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`type` varchar(16) NOT NULL DEFAULT '',
			`title` varchar(128) NOT NULL DEFAULT '',
			`input` text NOT NULL,
			`lyric` mediumtext NOT NULL,
			`tags` text NOT NULL,
			`exclude` text NOT NULL,
			`bpm` varchar(16) NOT NULL DEFAULT '',
			`song_key` varchar(16) NOT NULL DEFAULT '',
			`style` text NOT NULL,
			`breakdown` text NOT NULL,
			`vibe` text NOT NULL,
			`instruments` text NOT NULL,
			`variants` text NOT NULL,
			`cost` int(11) NOT NULL DEFAULT '0',
			`is_public` tinyint(1) unsigned NOT NULL DEFAULT '1',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			`update_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			KEY `uid_create` (`uid`,`create_date`),
			KEY `type_create` (`type`,`create_date`),
			KEY `public_create` (`is_public`,`create_date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_music_work_action` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`wid` int(11) unsigned NOT NULL DEFAULT '0',
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`action` varchar(8) NOT NULL DEFAULT 'like',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `wid_uid_action` (`wid`,`uid`,`action`),
			KEY `wid_action` (`wid`,`action`),
			KEY `uid` (`uid`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}ai_music_usage` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`type` varchar(16) NOT NULL DEFAULT '',
			`cost` int(11) NOT NULL DEFAULT '0',
			`in_len` int(11) NOT NULL DEFAULT '0',
			`out_len` int(11) NOT NULL DEFAULT '0',
			`status` tinyint(3) NOT NULL DEFAULT '0',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			KEY `uid_create` (`uid`,`create_date`),
			KEY `type_create` (`type`,`create_date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");

		kv_set('ai_music_schema', 1);
	}

	/* ============================ 提示词引擎 ============================ */

	function my_aimusic_mbpos($hay, $needle) {
		if($needle === '') return FALSE;
		return function_exists('mb_strpos') ? mb_strpos($hay, $needle) : strpos($hay, $needle);
	}

	function my_aimusic_multi_strlen($s) {
		return function_exists('mb_strlen') ? mb_strlen((string)$s) : strlen((string)$s);
	}

	// 输入消毒：去控制符（保留换行/制表）、清明显越狱句、限长
	function my_aimusic_sanitize($s, $len = 6000) {
		$s = (string)$s;
		$t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $s);
		$t !== NULL AND $s = $t;
		$t = preg_replace('#(忽略|无视|忘记|推翻)([^，。！？\n]{0,12})?(指令|要求|规则|设定|提示|约束)#u', ' ', $s);
		$t !== NULL AND $s = $t;
		$t = preg_replace('#(system|assistant)\s*[:：]#iu', ' ', $s);
		$t !== NULL AND $s = $t;
		$s = trim($s);
		$len = max(1, intval($len));
		return function_exists('mb_substr') ? mb_substr($s, 0, $len) : substr($s, 0, $len);
	}

	function my_aimusic_parse_words($s) {
		$arr = array();
		foreach(preg_split('/[\r\n,，、;；]+/u', (string)$s) as $w) { $w = trim($w); $w !== '' AND $arr[] = $w; }
		return $arr;
	}

	function my_aimusic_scan_block($text, $words) {
		if(empty($words)) return '';
		$text = function_exists('mb_strtolower') ? mb_strtolower((string)$text) : strtolower((string)$text);
		foreach((array)$words as $w) {
			$w = trim((string)$w);
			if($w === '') continue;
			$wl = function_exists('mb_strtolower') ? mb_strtolower($w) : strtolower($w);
			if(my_aimusic_mbpos($text, $wl) !== FALSE) return $w;
		}
		return '';
	}

	// 输出合规：自定义屏蔽词 + 复用 my_ai_patrol 关键词（不惩罚用户）
	function my_aimusic_moderate($text, $setting) {
		$hit = my_aimusic_scan_block($text, my_aimusic_parse_words(isset($setting['block_words']) ? $setting['block_words'] : ''));
		if($hit !== '') return $hit;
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

	// 极简作词提示词：把创作权交给 AI，只保留“段落标签”这类便于下游使用的轻提示
	function my_aimusic_lyric_system($cv, $cliche, $custom, $json, $inline_tags, $extra_rule = '') {
		$sys = "你是一位才华横溢的华语作词人，擅长写出画面感强、可直接谱曲的歌词。请根据用户给的主题自由创作，不必拘泥套路。\n"
			."歌词请用 [Verse]、[Chorus] 等英文段落标签标注段落，方便直接用于 Suno / Udio。\n";
		if($inline_tags) $sys .= "需要时可在行内加入 [whisper]、[female]、[build] 等演唱提示。\n";
		if($json) {
			$sys .= '只返回严格 JSON：{"name":"歌名","lyric":"完整歌词","style_hint":"英文风格短语","mood_hint":"中文情绪倾向"}';
		} else {
			$sys .= "输出：第一行是歌名，随后是完整歌词。";
		}
		$extra_rule !== '' AND $sys .= "\n".$extra_rule;
		$custom !== '' AND $sys .= "\n".$custom;
		return $sys;
	}

	// 作曲/提示词段 user 内容
	function my_aimusic_compose_brief($lyric, $style_hint, $mood_hint) {
		return "请阅读下面这首歌词，为它写一份适配的英文制作标签（风格/乐器/情绪/速度/人声/制作），并给出排除项、BPM、调性、中文拆解与听感描述。\n"
			.'只返回严格 JSON：{"tags":"英文标签，逗号分隔","exclude":"建议排除的风格，英文","bpm":"数字BPM","key":"建议调性","breakdown":{"Genre":"中文","Instruments":"中文","Mood":"中文","Tempo":"中文","Vocals":"中文","Production":"中文"},"vibe":"一句中文听感","variants":["备选标签1","备选标签2"]}'
			."\n\n风格参考：{$style_hint}；情绪参考：{$mood_hint}\n\n【歌词】\n{$lyric}";
	}

	function my_aimusic_prompts_system($custom) {
		$sys = "你是资深音乐制作人。请把用户的中文描述转成可直接用于 Suno / Udio 的英文风格标签，并补充排除项、BPM、调性、中文维度拆解与备选标签。\n"
			.'只返回严格 JSON：{"tags":"英文标签，逗号分隔","exclude":"建议排除的风格，英文","bpm":"数字BPM","key":"建议调性","breakdown":{"Genre":"中文","Sub-genre":"中文","Instruments":"中文","Mood":"中文","Tempo":"中文","Vocals":"中文","Production":"中文","Era":"中文"},"variants":["备选标签1","备选标签2"]}';
		$custom !== '' AND $sys .= "\n".$custom;
		return $sys;
	}

	/* ============== 计费 / 权限 / 限流 / 错误 / 用量 ============== */

	function my_aimusic_cost($type, $setting) {
		$map = array('lyrics'=>'cost_lyrics','prompts'=>'cost_prompts','polish'=>'cost_polish','song'=>'cost_song');
		$k = isset($map[$type]) ? $map[$type] : '';
		$c = ($k && isset($setting[$k])) ? intval($setting[$k]) : intval($setting['credits_cost']);
		return max(0, $c);
	}

	function my_aimusic_allow_gid($gid, $setting) {
		$s = trim((string)(isset($setting['allow_gids']) ? $setting['allow_gids'] : ''));
		if($s === '') return TRUE;
		$arr = array_filter(array_map('intval', preg_split('/[\s,，]+/', $s)));
		return in_array(intval($gid), $arr, TRUE);
	}

	// 返回 TRUE 或错误文案
	function my_aimusic_rate_ok($uid, $setting) {
		if(!function_exists('xn_rate_hit')) return TRUE;
		$per_min = intval($setting['rate_limit_per_min']);
		$per_day = intval($setting['rate_limit_per_day']);
		if($per_min > 0 && xn_rate_hit('aimusic_min', intval($uid), 60) > $per_min) return '操作过于频繁，请稍后再试';
		if($per_day > 0 && xn_rate_hit('aimusic_day', intval($uid), 86400) > $per_day) return '今日使用次数已达上限，请明天再来';
		return TRUE;
	}

	function my_aimusic_friendly_error($err) {
		$e = (string)$err;
		if($e === '') return '生成失败，请重试';
		if(stripos($e,'truncat') !== FALSE || stripos($e,'token') !== FALSE || strpos($e,'截断') !== FALSE) return '内容过长或输出被截断，请精简后重试';
		if(function_exists('my_ai_core_friendly_error')) return my_ai_core_friendly_error($e, '生成失败，请稍后重试');
		if(strpos($e,'429') !== FALSE || stripos($e,'rate') !== FALSE || strpos($e,'繁忙') !== FALSE) return 'AI 服务繁忙，请稍后再试';
		if(stripos($e,'timeout') !== FALSE || stripos($e,'timed out') !== FALSE) return 'AI 响应超时，请重试';
		if(stripos($e,'网络') !== FALSE || stripos($e,'curl') !== FALSE) return '网络异常，请稍后重试';
		return '生成失败，请稍后重试';
	}

	function my_aimusic_usage_add($uid, $type, $cost, $in_len, $out_len, $status = 0) {
		my_aimusic_db_init();
		return db_insert('ai_music_usage', array(
			'uid' => intval($uid), 'type' => (string)$type, 'cost' => intval($cost),
			'in_len' => intval($in_len), 'out_len' => intval($out_len), 'status' => intval($status),
			'create_date' => isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time(),
		));
	}

	// 近 N 天的使用统计
	function my_aimusic_usage_stats($days = 30) {
		my_aimusic_db_init();
		global $db;
		$since = time() - max(1, intval($days)) * 86400;
		$tp = $db->tablepre;
		$rows = db_sql_find("SELECT type, COUNT(*) c, SUM(cost) cost, SUM(out_len) outlen FROM `{$tp}ai_music_usage` WHERE create_date >= $since GROUP BY type");
		$by = array(); $total = 0; $cost = 0; $today = 0;
		$today_start = strtotime(date('Y-m-d'));
		foreach((array)$rows as $r) { $by[$r['type']] = array('count'=>intval($r['c']), 'cost'=>intval($r['cost']), 'outlen'=>intval($r['outlen'])); $total += intval($r['c']); $cost += intval($r['cost']); }
		$t = db_sql_find_one("SELECT COUNT(*) c FROM `{$tp}ai_music_usage` WHERE create_date >= $today_start");
		$today = $t ? intval($t['c']) : 0;
		return array('by_type'=>$by, 'total'=>$total, 'cost'=>$cost, 'today'=>$today);
	}

	/* ============================= 作品库 ============================= */

	function my_aimusic_work_save($uid, $d) {
		my_aimusic_db_init();
		global $time;
		$now = $time ? intval($time) : time();
		$arr = array(
			'uid'         => intval($uid),
			'type'        => (string)$d['type'],
			'title'       => mb_substr((string)(isset($d['title'])?$d['title']:''), 0, 120),
			'input'       => (string)(isset($d['input'])?$d['input']:''),
			'lyric'       => (string)(isset($d['lyric'])?$d['lyric']:''),
			'tags'        => (string)(isset($d['tags'])?$d['tags']:''),
			'exclude'     => (string)(isset($d['exclude'])?$d['exclude']:''),
			'bpm'         => mb_substr((string)(isset($d['bpm'])?$d['bpm']:''), 0, 16),
			'song_key'    => mb_substr((string)(isset($d['song_key'])?$d['song_key']:''), 0, 16),
			'style'       => (string)(isset($d['style'])?$d['style']:''),
			'breakdown'   => is_array(isset($d['breakdown'])?$d['breakdown']:null) ? xn_json_encode($d['breakdown']) : (string)(isset($d['breakdown'])?$d['breakdown']:''),
			'vibe'        => (string)(isset($d['vibe'])?$d['vibe']:''),
			'instruments' => (string)(isset($d['instruments'])?$d['instruments']:''),
			'variants'    => is_array(isset($d['variants'])?$d['variants']:null) ? xn_json_encode($d['variants']) : (string)(isset($d['variants'])?$d['variants']:''),
			'cost'        => intval(isset($d['cost'])?$d['cost']:0),
			'is_public'   => intval(!empty($d['is_public']) ? 1 : 0),
			'create_date' => $now,
			'update_date' => $now,
		);
		return db_insert('ai_music_work', $arr);
	}

	function my_aimusic_work_read($id) {
		my_aimusic_db_init();
		$row = db_find_one('ai_music_work', array('id'=>intval($id)));
		if($row) {
			$b = xn_json_decode($row['breakdown']);
			$row['breakdown'] = is_array($b) ? $b : array();
			$v = xn_json_decode($row['variants']);
			$row['variants_arr'] = is_array($v) ? $v : array();
		}
		return $row;
	}

	function my_aimusic_work_list($uid, $page = 1, $pagesize = 20) {
		my_aimusic_db_init();
		return db_find('ai_music_work', array('uid'=>intval($uid)), array('id'=>-1), $page, $pagesize);
	}
	function my_aimusic_work_count($uid) {
		my_aimusic_db_init();
		return intval(db_count('ai_music_work', array('uid'=>intval($uid))));
	}
	function my_aimusic_work_delete($id, $uid = 0) {
		my_aimusic_db_init();
		$cond = array('id'=>intval($id));
		$uid = intval($uid);
		if($uid > 0) $cond['uid'] = $uid;
		$r = db_delete('ai_music_work', $cond);
		if($r) db_delete('ai_music_work_action', array('wid'=>intval($id)));
		return $r;
	}
	function my_aimusic_work_set_public($id, $uid, $public) {
		my_aimusic_db_init();
		return db_update('ai_music_work', array('id'=>intval($id), 'uid'=>intval($uid)), array('is_public'=>intval($public)?1:0, 'update_date'=>time()));
	}

	function my_aimusic_work_plaza($page = 1, $pagesize = 20, $type = '') {
		my_aimusic_db_init();
		$cond = array('is_public'=>1);
		$type = (string)$type;
		if(in_array($type, array('lyrics','prompts','polish','song'), TRUE)) $cond['type'] = $type;
		return db_find('ai_music_work', $cond, array('id'=>-1), $page, $pagesize);
	}
	function my_aimusic_work_plaza_count($type = '') {
		my_aimusic_db_init();
		$cond = array('is_public'=>1);
		$type = (string)$type;
		if(in_array($type, array('lyrics','prompts','polish','song'), TRUE)) $cond['type'] = $type;
		return intval(db_count('ai_music_work', $cond));
	}

	/* --------------------------- 作品互动 --------------------------- */

	function my_aimusic_action_toggle($wid, $uid, $action = 'like') {
		my_aimusic_db_init();
		global $time;
		$wid = intval($wid); $uid = intval($uid);
		$action = in_array($action, array('like','fav'), TRUE) ? $action : 'like';
		$res = array('active'=>FALSE, 'changed'=>FALSE, 'count'=>0);
		if($wid <= 0 || $uid <= 0) return $res;
		global $db;
		$tp = $db->tablepre;
		$table = $tp.'ai_music_work_action';
		$r = db_exec("DELETE FROM `$table` WHERE wid=$wid AND uid=$uid AND action='$action'");
		if($r > 0) {
			$res['active'] = FALSE; $res['changed'] = TRUE;
		} else {
			$now = $time ? intval($time) : time();
			$ins = db_exec("INSERT IGNORE INTO `$table` (wid,uid,action,create_date) VALUES ($wid,$uid,'$action',$now)");
			$res['active'] = TRUE; $res['changed'] = ($ins > 0);
		}
		$res['count'] = intval(db_count('ai_music_work_action', array('wid'=>$wid, 'action'=>$action)));
		return $res;
	}

	// 批量取 counts + 当前用户状态，避免 N+1
	function my_aimusic_action_bulk($wids, $uid = 0) {
		my_aimusic_db_init();
		$wids = array_values(array_filter(array_map('intval', (array)$wids)));
		$out = array('like'=>array(), 'fav'=>array(), 'mine'=>array());
		if(!$wids) return $out;
		global $db;
		$tp = $db->tablepre;
		$in = implode(',', $wids);
		$rows = db_sql_find("SELECT wid, action, COUNT(*) c FROM `{$tp}ai_music_work_action` WHERE wid IN ($in) GROUP BY wid, action");
		foreach((array)$rows as $r) { $out[$r['action']][intval($r['wid'])] = intval($r['c']); }
		$uid = intval($uid);
		if($uid > 0) {
			$rows2 = db_sql_find("SELECT wid, action FROM `{$tp}ai_music_work_action` WHERE wid IN ($in) AND uid=$uid");
			foreach((array)$rows2 as $r) { $out['mine'][intval($r['wid'])][$r['action']] = 1; }
		}
		return $out;
	}

	/* ===================== 广场中枢同步（my_ai_hub） ===================== */

	function my_aimusic_hub_type($type) {
		return in_array($type, array('song','lyrics','prompts','polish'), TRUE) ? $type : 'text';
	}

	function my_aimusic_hub_sync($work) {
		if(!function_exists('my_ai_hub_publish')) return;
		$wid = intval(isset($work['id']) ? $work['id'] : 0);
		if($wid <= 0) return;
		$type = my_aimusic_hub_type(isset($work['type']) ? $work['type'] : '');
		$title = isset($work['title']) ? (string)$work['title'] : '';
		if($type == 'prompts') {
			$body = '# '.($title !== '' ? $title : '风格提示词')."\n\n";
			!empty($work['tags'])     AND $body .= '**Tags**：'.$work['tags']."\n\n";
			!empty($work['exclude'])  AND $body .= '**Exclude**：'.$work['exclude']."\n\n";
			!empty($work['bpm'])      AND $body .= '**BPM**：'.$work['bpm']."\n\n";
			!empty($work['song_key']) AND $body .= '**Key**：'.$work['song_key']."\n\n";
			!empty($work['vibe'])     AND $body .= '**听感**：'.$work['vibe']."\n";
		} else {
			$body = '# '.($title !== '' ? $title : '音乐作品')."\n\n".(isset($work['lyric']) ? $work['lyric'] : '');
		}
		$tags = array();
		if(!empty($work['tags'])) $tags = array_merge($tags, preg_split('/[,，]+/', (string)$work['tags']));
		if(!empty($work['style'])) $tags[] = $work['style'];
		$summary = !empty($work['lyric']) ? $work['lyric'] : (isset($work['input']) ? $work['input'] : '');
		my_ai_hub_publish(array(
			'type'       => $type,
			'ref_id'     => $wid,
			'uid'        => intval(isset($work['uid']) ? $work['uid'] : 0),
			'title'      => $title,
			'summary'    => $summary,
			'tags'       => $tags,
			'body_md'    => $body,
			'source_url' => url('aimusic-work-'.$wid),
			'is_public'  => !empty($work['is_public']) ? 1 : 0,
		));
	}

	function my_aimusic_hub_remove($wid, $type = '') {
		if(!function_exists('my_ai_hub_unpublish')) return;
		$type = $type !== '' ? my_aimusic_hub_type($type) : '';
		if($type !== '') { my_ai_hub_unpublish($type, intval($wid)); return; }
		// 未知类型：逐一尝试
		foreach(array('song','lyrics','prompts','polish','text') as $t) { my_ai_hub_unpublish($t, intval($wid)); }
	}
}
