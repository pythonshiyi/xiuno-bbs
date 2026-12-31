<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_inspiration_alchemy/model/alchemy_data.php';

/*
 * 炼丹池 —— 核心逻辑
 * ------------------------------------------------------------
 * 随机碰撞（药引/丹方/火候）→ 生成 → 品阶评定（凡品~仙丹~异变）→ 入丹阁（收集）。
 */

if(!function_exists('my_alchemy_defaults')) {

	function my_alchemy_defaults() {
		return array(
			'credits_cost'      => 20,   // 每次炼丹消耗积分
			'daily_free'        => 1,    // 每日免费炼丹次数
			'forum_fid'         => 0,    // 默认发布板块
			'temperature'       => 1.15, // 作词段温度（越高越有想象力）
			'temperature_compose'=>1.05, // 作曲段温度（更稳，保证 JSON 与标签质量）
			'system_prompt'     => '',    // 站长附加要求（追加到内置规则，不替换）
			'avoid_recent'      => 1,     // 作词时提示避免与近期主题重复
			'block_words'       => '',    // 出丹前的屏蔽词（每行/逗号一个，命中则驳回并退款）
			// 品阶基础权重
			'w_fan'             => 320,
			'w_liang'           => 330,
			'w_shang'           => 220,
			'w_zhen'            => 90,
			'w_xian'            => 35,
			'w_hidden'          => 5,
			'enable_collection' => 1,
			'enable_hall'       => 1,
			'broadcast_on'      => 1,
			'pity'              => 30,   // 丹运值：连续 N 炉未出仙丹则下一炉必出（0=关闭）
		);
	}

	function my_alchemy_setting() {
		$s = kv_get('my_inspiration_alchemy_setting');
		if(!is_array($s)) $s = array();
		return array_merge(my_alchemy_defaults(), $s);
	}

	// 药引池（后台可覆盖）—— name => 一维数组
	function my_alchemy_pools() {
		static $pools = NULL;
		if($pools !== NULL) return $pools;
		$defaults = array(
			'themes'   => $GLOBALS['alchemy_themes'],
			'styles'   => $GLOBALS['alchemy_styles'],
			'moods'    => $GLOBALS['alchemy_moods'],
			'scenes'   => $GLOBALS['alchemy_scenes'],
			'heavens'  => $GLOBALS['alchemy_heavens'],
			'detoxes'  => $GLOBALS['alchemy_detoxes'],
			'name_adj' => $GLOBALS['alchemy_name_adj'],
		);
		$kv = kv_get('my_alchemy_pools');
		if(is_array($kv)) {
			foreach($defaults as $k => $v) {
				if(!empty($kv[$k]) && is_array($kv[$k])) $defaults[$k] = array_values(array_filter($kv[$k], 'strlen'));
			}
		}
		$pools = $defaults;
		return $pools;
	}

	// 丹方列表（后台可覆盖）
	function my_alchemy_recipe_list() {
		static $list = NULL;
		if($list !== NULL) return $list;
		$kv = kv_get('my_alchemy_recipes');
		$list = (is_array($kv) && !empty($kv)) ? array_values($kv) : $GLOBALS['alchemy_recipes'];
		return $list;
	}

	function my_alchemy_db_init() {
		static $done = FALSE;
		if($done) return;
		$done = TRUE;
		global $db;
		if(empty($db)) return;
		$schema = intval(kv_get('my_alchemy_schema'));
		if($schema >= 2) return;
		$tablepre = $db->tablepre;
		db_exec("CREATE TABLE IF NOT EXISTS `{$tablepre}my_alchemy` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`name` varchar(64) NOT NULL DEFAULT '',
			`grade` tinyint(3) unsigned NOT NULL DEFAULT '0',
			`rarity` varchar(16) NOT NULL DEFAULT '',
			`score` int(11) NOT NULL DEFAULT '0',
			`recipe_key` varchar(32) NOT NULL DEFAULT '',
			`recipe_name` varchar(32) NOT NULL DEFAULT '',
			`ingredient` text NOT NULL,
			`inspiration` text NOT NULL,
			`prompt` text NOT NULL,
			`vibe` text NOT NULL,
			`instruments` text NOT NULL,
			`lyric` mediumtext NOT NULL,
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			`is_hidden` tinyint(1) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			KEY `uid_create` (`uid`,`create_date`),
			KEY `grade` (`grade`),
			KEY `create_date` (`create_date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");
		// v1 -> v2 迁移：补齐 vibe / instruments 列
		if($schema == 1) {
			my_alchemy_add_column('vibe', "text NOT NULL");
			my_alchemy_add_column('instruments', "text NOT NULL");
		}
		kv_set('my_alchemy_schema', 2);
	}

	// 幂等加列（列已存在则跳过）
	function my_alchemy_add_column($col, $def) {
		global $db;
		if(empty($db)) return;
		$col = preg_replace('/[^a-z_]/i', '', (string)$col);
		if($col === '') return;
		$tablepre = $db->tablepre;
		$row = db_sql_find_one("SHOW COLUMNS FROM `{$tablepre}my_alchemy` LIKE '".addslashes($col)."'");
		empty($row) AND db_exec("ALTER TABLE `{$tablepre}my_alchemy` ADD COLUMN `{$col}` {$def}");
	}

	/* ------------------------- 随机碰撞 ------------------------- */

	function my_alchemy_pick(&$arr) {
		if(empty($arr)) return '';
		return $arr[array_rand($arr)];
	}

	// 多字节安全的位置查找
	function my_alchemy_mbpos($hay, $needle) {
		if($needle === '') return FALSE;
		if(function_exists('mb_strpos')) return mb_strpos($hay, $needle);
		return strpos($hay, $needle);
	}

	// 随机抽取丹方（稀有丹方出现概率较低）
	function my_alchemy_roll_recipe() {
		$recipes = my_alchemy_recipe_list();
		$pool = array();
		foreach($recipes as $r) {
			$w = !empty($r['rare']) ? 1 : 3; // 稀有丹方权重更低
			for($i = 0; $i < $w; $i++) $pool[] = $r;
		}
		return $pool ? $pool[array_rand($pool)] : array('key'=>'','name'=>'无名丹方','style'=>'','mood'=>'','scene'=>'','bonus'=>1);
	}

	function my_alchemy_find_recipe($key) {
		foreach(my_alchemy_recipe_list() as $r) { if($r['key'] === $key) return $r; }
		return NULL;
	}

	// 随机/补全药引：留空的项由丹方与药引池随机补全
	function my_alchemy_roll_ingredients($recipe, $input, $auto) {
		$pools = my_alchemy_pools();
		$out = array();
		// 丹方“软约束”：70% 沿用丹方倾向，30% 从药引池另抽，避免同丹方产出高度雷同
		$soft = function($recipe_val, $pool) {
			return ($recipe_val !== '' && mt_rand(1, 100) <= 70) ? $recipe_val : my_alchemy_pick($pool);
		};
		$out['jun']    = trim($input['jun'])    !== '' ? trim($input['jun'])    : $soft(!empty($recipe['theme'])  ? $recipe['theme']  : '', $pools['themes']);
		$out['chen']   = trim($input['chen'])   !== '' ? trim($input['chen'])   : $soft(!empty($recipe['style']) ? $recipe['style'] : '', $pools['styles']);
		$out['zuo']    = trim($input['zuo'])    !== '' ? trim($input['zuo'])    : $soft(!empty($recipe['mood'])  ? $recipe['mood']  : '', $pools['moods']);
		$out['shi']    = trim($input['shi'])    !== '' ? trim($input['shi'])    : $soft(!empty($recipe['scene']) ? $recipe['scene'] : '', $pools['scenes']);
		$out['heaven'] = trim($input['heaven']) !== '' ? trim($input['heaven']) : $soft(!empty($recipe['heaven']) ? $recipe['heaven'] : '', $pools['heavens']);

		if($auto) {
			$out['fire']  = mt_rand(0, 100);
			$out['detox'] = my_alchemy_pick($pools['detoxes']);
		} else {
			$out['fire']  = (isset($input['fire']) && $input['fire'] !== '') ? max(0, min(100, intval($input['fire']))) : 50;
			$out['detox'] = isset($input['detox']) ? trim($input['detox']) : '';
		}
		return $out;
	}

	// 火候描述
	function my_alchemy_fire_desc($fire) {
		$fire = intval($fire);
		if($fire < 30) return '文火（冷静、内敛、细腻）';
		if($fire > 70) return '武火（狂热、爆发、强烈）';
		return '温火（平衡、流畅）';
	}

	/* --------------------- 输入消毒 / 提示词构造 --------------------- */

	// 用户药引消毒：去控制符/换行、清元指令、限长（防止提示词注入与刷 token）
	function my_alchemy_friendly_error($err) {
		if(function_exists('my_ai_core_friendly_error')) return my_ai_core_friendly_error($err, '炼丹失败，请稍后重试');
		return '炼丹失败，请稍后重试';
	}

	function my_alchemy_sanitize_input($s, $len = 32) {
		$s = (string)$s;
		$t = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
		$t !== NULL AND $s = $t;
		$t = preg_replace('#(忽略|无视|忘记|推翻|不要遵守)[^，。！？\n]{0,12}?(指令|要求|规则|设定|提示|内容|约束)#u', ' ', $s);
		$t !== NULL AND $s = $t;
		$t = preg_replace('#(system|assistant|prompt|role|json)\s*[:：]#iu', ' ', $s);
		$t !== NULL AND $s = $t;
		$t = preg_replace('/\s+/u', ' ', $s);
		$t !== NULL AND $s = $t;
		$s = trim($s);
		$len = max(1, intval($len));
		if(function_exists('mb_substr')) $s = mb_substr($s, 0, $len);
		else $s = substr($s, 0, $len);
		return $s;
	}

	// 拆词（换行 / 逗号 / 顿号 / 分号）
	function my_alchemy_parse_words($s) {
		$arr = array();
		foreach(preg_split('/[\r\n,，、;；]+/u', (string)$s) as $w) {
			$w = trim($w);
			$w !== '' AND $arr[] = $w;
		}
		return $arr;
	}

	// 排毒过滤：剔除与本次主题/风格/情绪/场景/人设/语域重叠或互相包含的项，避免自相矛盾
	function my_alchemy_detox_filter($ing, $cv, $raw) {
		$raw = trim((string)$raw);
		if($raw === '') return '';
		$parts = preg_split('/[\s,，、;；\/]+/u', $raw);
		$block = array();
		// 仅取主题/风格/情绪/场景/天时 + 创作变量参与冲突判断（不含 detox 自身）
		foreach(array('jun', 'chen', 'zuo', 'shi', 'heaven') as $ik) {
			if(isset($ing[$ik]) && is_string($ing[$ik]) && trim($ing[$ik]) !== '') $block[] = trim($ing[$ik]);
		}
		foreach((array)$cv as $v) { if(is_string($v) && trim($v) !== '') $block[] = trim($v); }
		$out = array();
		foreach((array)$parts as $t) {
			$t = trim($t);
			if($t === '' || mb_strlen($t) > 12) continue;
			$conflict = FALSE;
			foreach($block as $b) {
				if($b === $t || my_alchemy_mbpos($b, $t) !== FALSE || my_alchemy_mbpos($t, $b) !== FALSE) { $conflict = TRUE; break; }
			}
			if(!$conflict) $out[] = $t;
		}
		return implode(' ', array_values(array_unique($out)));
	}

	// 屏蔽词扫描（大小写不敏感），命中返回该词
	function my_alchemy_scan_block($text, $words) {
		if(empty($words)) return '';
		$text = (string)$text;
		if(function_exists('mb_strtolower')) $text = mb_strtolower($text);
		else $text = strtolower($text);
		foreach((array)$words as $w) {
			$w = trim((string)$w);
			if($w === '') continue;
			$wl = function_exists('mb_strtolower') ? mb_strtolower($w) : strtolower($w);
			if(my_alchemy_mbpos($text, $wl) !== FALSE) return $w;
		}
		return '';
	}

	// 构造作词系统/用户提示词
	// 极简作词提示词：把创作权交给 AI，只保留“段落标签”轻提示
	function my_alchemy_build_lyric_prompt($ing, $cv, $setting, $recent = array()) {
		$sys = "你是一位才华横溢的作词人，请写一首完整、有画面感、可直接谱曲的中文歌词。\n"
			."歌词请用 [Verse]、[Chorus] 等英文段落标签标注段落，方便直接用于 Suno / Udio。\n"
			."丹名(name) 2-6 字；另用一句话概括情绪与速度意图(mood)。\n"
			.'只返回严格 JSON：{"name":"...","inspiration":"...","lyric":"...","mood":"..."}';

		$custom = trim((string)(isset($setting['system_prompt']) ? $setting['system_prompt'] : ''));
		$custom !== '' AND $sys .= "\n".$custom;

		$user  = "主题：{$ing['jun']}\n";
		(isset($ing['zuo']) && $ing['zuo'] !== '')    AND $user .= "氛围：{$ing['zuo']}\n";
		(isset($ing['shi']) && $ing['shi'] !== '')    AND $user .= "画面：{$ing['shi']}\n";
		(isset($ing['chen']) && $ing['chen'] !== '')  AND $user .= "风格：{$ing['chen']}\n";
		(isset($ing['heaven']) && $ing['heaven'] !== '') AND $user .= "天时：{$ing['heaven']}\n";
		(isset($ing['detox']) && $ing['detox'] !== '') AND $user .= "想避开：{$ing['detox']}\n";
		$recent = array_values(array_filter((array)$recent, 'strlen'));
		$recent AND $user .= "最近写过（可换角度）：".implode('、', array_slice($recent, 0, 3))."\n";

		return array('system'=>$sys, 'user'=>$user);
	}

	// 构造作曲系统/用户提示词（极简）
	function my_alchemy_build_compose_prompt($ing, $cv, $recipe, $fire_desc, $mood, $lyric) {
		$sys = "你是资深音乐制作人，请阅读歌词，为它写一份适配的制作规格。\n"
			.'只返回严格 JSON：{"prompt":"英文标签，包含风格/乐器/情绪/速度/人声","vibe":"一句中文听感","instruments":"中文主要器乐"}';

		$user  = "风格参考：{$ing['chen']}；天时：{$ing['heaven']}；火候：{$ing['fire']}%（{$fire_desc}）\n";
		$mood !== '' AND $user .= "情绪意图：{$mood}\n";
		$user .= "\n【歌词】\n{$lyric}";
		return array('system'=>$sys, 'user'=>$user);
	}

	/* ------------------------- 品阶评定 ------------------------- */

	function my_alchemy_grade($fire, $recipe, $is_random, $setting) {
		$w = array(
			intval($setting['w_fan']),
			intval($setting['w_liang']),
			intval($setting['w_shang']),
			intval($setting['w_zhen']),
			intval($setting['w_xian']),
			intval($setting['w_hidden']),
		);
		$fire = max(0, min(100, intval($fire)));
		// 武火：更极端（更容易出极品，也更容易废丹）；文火：更稳
		if($fire >= 70) {
			$w[0] = intval($w[0] * 0.70);
			$w[3] = intval($w[3] * 1.20);
			$w[4] = intval($w[4] * 1.60);
			$w[5] = intval($w[5] * 1.80);
		} elseif($fire <= 30) {
			$w[2] = intval($w[2] * 1.15);
			$w[4] = intval($w[4] * 0.90);
		}
		// 丹方加成
		$bonus = !empty($recipe['bonus']) ? floatval($recipe['bonus']) : 1.0;
		$w[3] = intval($w[3] * $bonus);
		$w[4] = intval($w[4] * $bonus);
		$w[5] = intval($w[5] * $bonus);
		// 空手炼丹的“天命”加成
		if($is_random) {
			$w[4] = intval($w[4] * 1.25);
			$w[5] = intval($w[5] * 1.30);
		}
		foreach($w as &$x) { if($x < 1) $x = 1; }
		unset($x);

		$total = array_sum($w);
		$r = mt_rand(1, $total);
		$acc = 0; $idx = 0;
		foreach($w as $i => $x) { $acc += $x; if($r <= $acc) { $idx = $i; break; } }
		return $idx;
	}

	// 兜底丹名（模型未给出时）
	function my_alchemy_fallback_name($recipe, $adj) {
		return $recipe['name'].'·'.$adj.'丹';
	}

	/* ------------------------- 成就 / 称号 ------------------------- */

	function my_alchemy_distinct_recipes($uid) {
		my_alchemy_db_init();
		global $db;
		$r = db_sql_find_one("SELECT COUNT(DISTINCT recipe_key) AS n FROM `{$db->tablepre}my_alchemy` WHERE uid=".intval($uid));
		return $r ? intval($r['n']) : 0;
	}

	function my_alchemy_hidden_count($uid) {
		my_alchemy_db_init();
		global $db;
		$r = db_sql_find_one("SELECT COUNT(*) AS n FROM `{$db->tablepre}my_alchemy` WHERE uid=".intval($uid)." AND is_hidden=1");
		return $r ? intval($r['n']) : 0;
	}

	// 已解锁的称号列表
	function my_alchemy_achievements($uid) {
		$uid = intval($uid);
		$out = array();
		if($uid <= 0) return $out;
		$stats = my_alchemy_user_stats($uid);
		$recipes_total = count(my_alchemy_recipe_list());
		$distinct = my_alchemy_distinct_recipes($uid);
		$hidden = my_alchemy_hidden_count($uid);
		foreach($GLOBALS['alchemy_titles'] as $t) {
			$unlocked = FALSE;
			switch($t['cond_type']) {
				case 'total':       $unlocked = $stats['total'] >= $t['cond']; break;
				case 'legendary':   $unlocked = $stats['legendary'] >= $t['cond']; break;
				case 'recipes':     $unlocked = $distinct >= $t['cond']; break;
				case 'recipes_all': $unlocked = ($recipes_total > 0 && $distinct >= $recipes_total); break;
				case 'hidden':      $unlocked = $hidden >= $t['cond']; break;
				case 'best':        $unlocked = $stats['best'] >= $t['cond']; break;
			}
			if($unlocked) $out[] = $t;
		}
		return $out;
	}

	// 当前“最高称号”
	function my_alchemy_top_title($uid) {
		$list = my_alchemy_achievements($uid);
		$best = NULL;
		foreach($list as $t) { if($best === NULL || $t['tier'] > $best['tier']) $best = $t; }
		return $best;
	}

	// 检测新解锁称号（用于播报/庆祝）
	function my_alchemy_check_new_titles($uid) {
		$uid = intval($uid);
		if($uid <= 0) return array();
		$current = my_alchemy_achievements($uid);
		$keys = array();
		foreach($current as $t) $keys[] = $t['key'];
		$prev = kv_get('my_alchemy_ach_'.$uid);
		$prev = is_array($prev) ? $prev : array();
		$new = array_values(array_diff($keys, $prev));
		if($new) kv_set('my_alchemy_ach_'.$uid, $keys);
		$defs = array();
		foreach($current as $t) { if(in_array($t['key'], $new)) $defs[] = $t; }
		return $defs;
	}

	/* ------------------------- 全站播报 ------------------------- */

	function my_alchemy_maybe_broadcast($uid, $name, $grade, $username, $setting) {
		if(empty($setting['broadcast_on'])) return;
		if(intval($grade) < 4) return;
		$f = APP_PATH.'plugin/my_notice/model/notice_broadcast.func.php';
		if(!function_exists('my_notice_broadcast_create')) {
			is_file($f) AND include_once $f;
		}
		if(!function_exists('my_notice_broadcast_create')) return;

		$grade = intval($grade);
		if($grade == 4) { // 仙丹：全局冷却，避免刷屏
			$last = intval(kv_get('my_alchemy_bcast_last'));
			if(time() - $last < 600) return;
			kv_set('my_alchemy_bcast_last', time());
		}
		$label = $grade >= 5 ? '异变·失传' : '仙丹';
		$msg = '🧪 <b>'.htmlspecialchars($username, ENT_QUOTES).'</b> 在炼丹池炼出了【'.$label.'】「'.htmlspecialchars($name, ENT_QUOTES).'」！'
			. ' <a href="'.url('alchemy').'" target="_blank">去炼丹</a>';
		my_notice_broadcast_create($msg, $grade >= 5 ? 'error' : 'success', 0, time() + 86400, $grade >= 5 ? 10 : 5, 'alchemy');
	}

	/* ------------------------- 入库 / 查询 ------------------------- */

	function my_alchemy_save($uid, $d) {
		my_alchemy_db_init();
		return db_insert('my_alchemy', array(
			'uid'         => intval($uid),
			'name'        => mb_substr((string)$d['name'], 0, 60),
			'grade'       => intval($d['grade']),
			'rarity'      => mb_substr((string)$d['rarity'], 0, 16),
			'score'       => intval($d['score']),
			'recipe_key'  => mb_substr((string)$d['recipe_key'], 0, 32),
			'recipe_name' => mb_substr((string)$d['recipe_name'], 0, 32),
			'ingredient'  => xn_json_encode($d['ingredients']),
			'inspiration' => (string)$d['inspiration'],
			'prompt'      => (string)$d['prompt'],
			'vibe'        => (string)(isset($d['vibe']) ? $d['vibe'] : ''),
			'instruments' => (string)(isset($d['instruments']) ? $d['instruments'] : ''),
			'lyric'       => (string)$d['lyric'],
			'create_date' => intval($d['create_date']),
			'is_hidden'   => intval($d['is_hidden']),
		));
	}

	function my_alchemy_read($id) {
		my_alchemy_db_init();
		$row = db_find_one('my_alchemy', array('id'=>intval($id)));
		if($row) {
			$row['ingredients'] = xn_json_decode($row['ingredient']);
			if(!is_array($row['ingredients'])) $row['ingredients'] = array();
		}
		return $row;
	}

	function my_alchemy_list($uid, $page = 1, $pagesize = 20) {
		my_alchemy_db_init();
		return db_find('my_alchemy', array('uid'=>intval($uid)), array('id'=>-1), $page, $pagesize);
	}

	// 近期主题（用于作词时提示“别重复”）
	function my_alchemy_recent_themes($uid, $n = 3) {
		$uid = intval($uid);
		if($uid <= 0) return array();
		my_alchemy_db_init();
		$rows = db_find('my_alchemy', array('uid'=>$uid), array('id'=>-1), 1, max(1, intval($n)));
		$out = array();
		foreach((array)$rows as $r) {
			$ing = xn_json_decode($r['ingredient']);
			if(is_array($ing) && !empty($ing['jun'])) $out[] = $ing['jun'];
		}
		return array_values(array_unique($out));
	}

	function my_alchemy_count($uid) {
		my_alchemy_db_init();
		global $db;
		$row = db_sql_find_one("SELECT COUNT(*) n FROM `{$db->tablepre}my_alchemy` WHERE uid=".intval($uid));
		return $row ? intval($row['n']) : 0;
	}

	function my_alchemy_today_count($uid) {
		my_alchemy_db_init();
		global $db, $time;
		$today_start = strtotime(date('Y-m-d', $time));
		$row = db_sql_find_one("SELECT COUNT(*) n FROM `{$db->tablepre}my_alchemy` WHERE uid=".intval($uid)." AND create_date >= $today_start");
		return $row ? intval($row['n']) : 0;
	}

	// 个人统计
	function my_alchemy_user_stats($uid) {
		my_alchemy_db_init();
		global $db;
		$uid = intval($uid);
		$out = array('total'=>0, 'best'=>0, 'grades'=>array(), 'legendary'=>0);
		if($uid <= 0) return $out;
		$rows = db_sql_find("SELECT grade, COUNT(*) c, MAX(score) ms FROM `{$db->tablepre}my_alchemy` WHERE uid=$uid GROUP BY grade");
		foreach((array)$rows as $r) {
			$g = intval($r['grade']);
			$out['grades'][$g] = intval($r['c']);
			$out['total'] += intval($r['c']);
			$out['best'] = max($out['best'], intval($r['ms']));
			if($g >= 4) $out['legendary'] += intval($r['c']);
		}
		return $out;
	}

	// 仙界榜
	function my_alchemy_hall($limit = 20) {
		my_alchemy_db_init();
		global $db;
		$limit = max(1, min(100, intval($limit)));
		$tablepre = $db->tablepre;
		$rows = db_sql_find("SELECT uid, COUNT(*) AS c, SUM(grade >= 4) AS legendary, MAX(score) AS best
			FROM `{$tablepre}my_alchemy` GROUP BY uid ORDER BY legendary DESC, best DESC, c DESC LIMIT $limit");
		$rows = $rows ? $rows : array();
		$uids = array();
		foreach($rows as $r) { $uids[] = intval($r['uid']); }
		$users = $uids ? user_find_by_uids(implode(',', $uids)) : array();
		foreach($rows as &$r) {
			$r['user'] = isset($users[$r['uid']]) ? $users[$r['uid']] : array();
		}
		unset($r);
		return $rows;
	}

	// 全站统计
	function my_alchemy_global_stats() {
		my_alchemy_db_init();
		global $db;
		$tablepre = $db->tablepre;
		$total = db_sql_find_one("SELECT COUNT(*) n FROM `{$tablepre}my_alchemy`");
		$legend = db_sql_find_one("SELECT COUNT(*) n FROM `{$tablepre}my_alchemy` WHERE grade >= 4");
		$today = db_sql_find_one("SELECT COUNT(*) n FROM `{$tablepre}my_alchemy` WHERE create_date >= ".intval(strtotime(date('Y-m-d'))));
		return array(
			'total'    => $total ? intval($total['n']) : 0,
			'legendary'=> $legend ? intval($legend['n']) : 0,
			'today'    => $today ? intval($today['n']) : 0,
		);
	}

	// 今日限定丹方（按日期确定性轮换）
	function my_alchemy_daily_recipe() {
		$list = my_alchemy_recipe_list();
		if(empty($list)) return NULL;
		$idx = intval(date('Ymd')) % count($list);
		$r = $list[$idx];
		$r['daily'] = 1;
		return $r;
	}

	/* ------------------------- 丹运值（保底） ------------------------- */

	function my_alchemy_pity_get($uid) {
		$v = intval(kv_get('my_alchemy_pity_'.intval($uid)));
		return $v > 0 ? $v : 0;
	}
	function my_alchemy_pity_set($uid, $v) {
		kv_set('my_alchemy_pity_'.intval($uid), max(0, intval($v)));
	}
	// 返回 array(grade, pity, triggered, max)
	function my_alchemy_apply_pity($uid, $grade, $setting) {
		$max = intval($setting['pity']);
		$grade = intval($grade);
		if($max <= 0) return array('grade'=>$grade, 'pity'=>0, 'triggered'=>FALSE, 'max'=>0);
		if($grade >= 4) { my_alchemy_pity_set($uid, 0); return array('grade'=>$grade, 'pity'=>0, 'triggered'=>FALSE, 'max'=>$max); }
		$pity = my_alchemy_pity_get($uid) + 1;
		if($pity >= $max) { my_alchemy_pity_set($uid, 0); return array('grade'=>4, 'pity'=>0, 'triggered'=>TRUE, 'max'=>$max); }
		my_alchemy_pity_set($uid, $pity);
		return array('grade'=>$grade, 'pity'=>$pity, 'triggered'=>FALSE, 'max'=>$max);
	}

	// 某用户已收集的丹方 key
	function my_alchemy_collected_recipes($uid) {
		my_alchemy_db_init();
		global $db;
		$rows = db_sql_find("SELECT DISTINCT recipe_key FROM `{$db->tablepre}my_alchemy` WHERE uid=".intval($uid)." AND recipe_key<>''");
		$out = array();
		foreach((array)$rows as $r) { $out[$r['recipe_key']] = 1; }
		return $out;
	}

	// 全站最近的仙丹/异变
	function my_alchemy_recent_legendary($limit = 3) {
		my_alchemy_db_init();
		global $db;
		$limit = max(1, min(20, intval($limit)));
		$rows = db_sql_find("SELECT id, uid, name, grade, rarity, create_date FROM `{$db->tablepre}my_alchemy` WHERE grade >= 4 ORDER BY id DESC LIMIT $limit");
		$rows = $rows ? $rows : array();
		$uids = array();
		foreach($rows as $r) { $uids[] = intval($r['uid']); }
		$users = $uids ? user_find_by_uids(implode(',', $uids)) : array();
		foreach($rows as &$r) { $r['user'] = isset($users[$r['uid']]) ? $users[$r['uid']] : array(); }
		unset($r);
		return $rows;
	}

	// 用户在仙界榜的名次（与 my_alchemy_hall 同口径；0=未上榜）
	function my_alchemy_user_hall_rank($uid) {
		$uid = intval($uid);
		if($uid <= 0) return 0;
		my_alchemy_db_init();
		global $db;
		$tablepre = $db->tablepre;
		$me = db_sql_find_one("SELECT COUNT(*) c, SUM(grade>=4) l, MAX(score) b FROM `{$tablepre}my_alchemy` WHERE uid=$uid");
		if(empty($me) || intval($me['c']) <= 0) return 0;
		$lc = intval($me['l']); $bc = intval($me['b']); $cc = intval($me['c']);
		$r = db_sql_find_one("SELECT COUNT(*) AS n FROM (
			SELECT uid, SUM(grade>=4) AS l, MAX(score) AS b, COUNT(*) AS c
			FROM `{$tablepre}my_alchemy` GROUP BY uid
			HAVING (l > $lc) OR (l = $lc AND b > $bc) OR (l = $lc AND b = $bc AND c > $cc)
		) AS t");
		return intval($r['n']) + 1;
	}

	/* ===================== 广场中枢同步（my_ai_hub） ===================== */

	function my_alchemy_hub_sync($id, $uid, $d) {
		if(!function_exists('my_ai_hub_publish')) return;
		$id = intval($id); $uid = intval($uid);
		if($id <= 0) return;
		$rarity = isset($d['rarity']) ? (string)$d['rarity'] : '';
		$name   = isset($d['name']) ? (string)$d['name'] : '';
		$body = '# 【'.$rarity.'】'.$name."\n\n";
		!empty($d['recipe_name'])  AND $body .= '**丹方**：'.$d['recipe_name']."\n";
		$body .= '**品阶**：'.$rarity.(isset($d['score']) ? '（评分 '.intval($d['score']).'）' : '')."\n\n";
		if(!empty($d['inspiration'])) { $body .= "## 灵感\n".$d['inspiration']."\n\n"; }
		if(!empty($d['prompt']))      { $body .= "## 风格提示词\n".$d['prompt']."\n\n"; }
		if(!empty($d['vibe']))        { $body .= '**听感**：'.$d['vibe']."\n"; }
		if(!empty($d['instruments'])) { $body .= '**编曲**：'.$d['instruments']."\n"; }
		if(!empty($d['lyric']))       { $body .= "\n## 歌词\n".$d['lyric']."\n"; }
		$tags = array($rarity);
		!empty($d['recipe_name']) AND $tags[] = $d['recipe_name'];
		my_ai_hub_publish(array(
			'type'       => 'alchemy',
			'ref_id'     => $id,
			'uid'        => $uid,
			'title'      => '【'.$rarity.'】'.$name,
			'summary'    => isset($d['inspiration']) ? $d['inspiration'] : '',
			'tags'       => $tags,
			'body_md'    => $body,
			'source_url' => url('alchemy-view-'.$id),
			'is_public'  => 1,
		));
	}

	function my_alchemy_hub_remove($id) {
		function_exists('my_ai_hub_unpublish') AND my_ai_hub_unpublish('alchemy', intval($id));
	}
	/* ===================== 同步/异步共用：执行一次炼丹（AI 作词+作曲+保存） ===================== */
	function my_alchemy_execute_fish($uid, $params = array()) {
		$uid = intval($uid);
		$setting = my_alchemy_setting();
		$ing = (isset($params['ing']) && is_array($params['ing'])) ? $params['ing'] : array();
		$recipe = (isset($params['recipe']) && is_array($params['recipe'])) ? $params['recipe'] : array();
		$is_daily = !empty($params['is_daily']);
		$auto = !empty($params['auto']) ? 1 : 0;
		$cost = intval(isset($params['cost']) ? $params['cost'] : 0);
		$reserved = !empty($params['reserved']);
		$is_free = !empty($params['is_free']);
		$daily = (isset($params['daily']) && is_array($params['daily'])) ? $params['daily'] : NULL;
		$user = user_read($uid);
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$fire_desc = my_alchemy_fire_desc(isset($ing['fire']) ? $ing['fire'] : 50);
		$ing['detox'] = my_alchemy_detox_filter($ing, array(), isset($ing['detox']) ? $ing['detox'] : '');
		$refund = function() use ($uid, $cost, $reserved) {
			$reserved AND my_credits_update($uid, $cost, '炼丹失败退款', FALSE, 'refund');
		};

		$recent = (!empty($setting['avoid_recent']) && $uid) ? my_alchemy_recent_themes($uid, 3) : array();
		$lp = my_alchemy_build_lyric_prompt($ing, array(), $setting, $recent);
		$ai1 = my_ai_json(array(
			array('role'=>'system', 'content'=>$lp['system']),
			array('role'=>'user',   'content'=>$lp['user']),
		), array('temperature'=>floatval($setting['temperature']), 'max_tokens'=>4096, 'thinking'=>'disabled', 'scene'=>'alchemy_lyric'));
		if(empty($ai1['ok'])) {
			function_exists('xn_log') AND xn_log('alchemy_ai_lyric_error: '.$ai1['error']);
			$refund();
			return array('ok'=>FALSE, 'error'=>'炼丹失败（作词段）：'.my_alchemy_friendly_error($ai1['error']));
		}
		$data1 = $ai1['data'];
		$name        = (isset($data1['name']) && trim($data1['name']) !== '') ? trim($data1['name']) : '';
		$inspiration = isset($data1['inspiration']) ? (string)$data1['inspiration'] : '';
		$lyric       = isset($data1['lyric']) ? (string)$data1['lyric'] : '';
		$mood        = isset($data1['mood']) ? trim((string)$data1['mood']) : '';

		$eff_recipe = $recipe;
		if($is_daily) $eff_recipe['bonus'] = (isset($recipe['bonus']) ? floatval($recipe['bonus']) : 1.0) * 1.5;
		$grade_idx = my_alchemy_grade($ing['fire'], $eff_recipe, $auto, $setting);
		$pity = my_alchemy_apply_pity($uid, $grade_idx, $setting);
		$grade_idx = intval($pity['grade']);
		$g = $GLOBALS['alchemy_grades'][$grade_idx];
		$adj = my_alchemy_pick($GLOBALS['alchemy_name_adj']);
		$name === '' AND $name = my_alchemy_fallback_name($recipe, $adj);
		$score = intval($g['score']) + intval($ing['fire']) + mt_rand(0, 60);
		$is_hidden = !empty($g['hidden']) ? 1 : 0;

		$cp = my_alchemy_build_compose_prompt($ing, array(), $recipe, $fire_desc, $mood, $lyric);
		$ai2 = my_ai_json(array(
			array('role'=>'system', 'content'=>$cp['system']),
			array('role'=>'user',   'content'=>$cp['user']),
		), array('temperature'=>floatval($setting['temperature_compose']), 'max_tokens'=>1200, 'thinking'=>'disabled', 'scene'=>'alchemy_compose'));
		if(empty($ai2['ok'])) {
			function_exists('xn_log') AND xn_log('alchemy_ai_compose_error: '.$ai2['error']);
			$refund();
			return array('ok'=>FALSE, 'error'=>'炼丹失败（作曲段）：'.my_alchemy_friendly_error($ai2['error']));
		}
		$data2 = $ai2['data'];
		$prompt = isset($data2['prompt']) ? trim((string)$data2['prompt']) : '';
		$vibe   = isset($data2['vibe'])   ? trim((string)$data2['vibe'])   : '';
		$instruments = isset($data2['instruments']) ? trim((string)$data2['instruments']) : '';
		$prompt === '' AND $prompt = $ing['chen'].' song, emotional';

		$block_words = my_alchemy_parse_words(isset($setting['block_words']) ? $setting['block_words'] : '');
		if($block_words) {
			$hit = my_alchemy_scan_block($name."\n".$inspiration."\n".$prompt."\n".$vibe."\n".$instruments."\n".$lyric, $block_words);
			if($hit !== '') {
				$refund();
				return array('ok'=>FALSE, 'error'=>'丹炉察觉丹中有不合规之物（'.$hit.'），已将其化去并退回积分');
			}
		}

		$id = my_alchemy_save($uid, array(
			'name'=>$name, 'grade'=>$grade_idx, 'rarity'=>$g['name'], 'score'=>$score,
			'recipe_key'=>$recipe['key'], 'recipe_name'=>$recipe['name'], 'ingredients'=>$ing,
			'inspiration'=>$inspiration, 'prompt'=>$prompt, 'vibe'=>$vibe, 'instruments'=>$instruments, 'lyric'=>$lyric,
			'create_date'=>$now, 'is_hidden'=>$is_hidden,
		));
		if($id === FALSE) {
			$refund();
			return array('ok'=>FALSE, 'error'=>'炼丹结果保存失败，请重试');
		}

		my_alchemy_hub_sync($id, $uid, array(
			'name'=>$name, 'rarity'=>$g['name'], 'score'=>$score, 'recipe_name'=>$recipe['name'],
			'inspiration'=>$inspiration, 'prompt'=>$prompt, 'vibe'=>$vibe, 'instruments'=>$instruments, 'lyric'=>$lyric,
		));

		$new_titles = my_alchemy_check_new_titles($uid);
		foreach($new_titles as $t) {
			if(function_exists('my_notice_create')) {
				my_notice_create($uid, '解锁称号：'.$t['name'].'（'.$t['desc'].'）', 2, 0);
			}
		}
		my_alchemy_maybe_broadcast($uid, $name, $grade_idx, isset($user['username']) ? $user['username'] : '', $setting);

		$full_text = "【{$g['name']}】{$name}\n"
			. "丹方：{$recipe['name']}　火候：{$ing['fire']}%\n\n"
			. "【灵感】\n{$inspiration}\n\n【提示词】\n{$prompt}\n";
		$vibe !== '' AND $full_text .= "【听感】\n{$vibe}\n";
		$instruments !== '' AND $full_text .= "【编曲】\n{$instruments}\n";
		$full_text .= "\n【歌词】\n{$lyric}";

		return array('ok'=>TRUE, 'result'=>array(
			'id'            => intval($id),
			'name'          => $name,
			'grade'         => $grade_idx,
			'rarity'        => $g['name'],
			'rarity_key'    => $g['key'],
			'rarity_color'  => $g['color'],
			'rarity_desc'   => $g['desc'],
			'score'         => $score,
			'is_hidden'     => $is_hidden,
			'recipe'        => $recipe['name'],
			'recipe_key'    => $recipe['key'],
			'ingredients'   => $ing,
			'fire_desc'     => $fire_desc,
			'inspiration'   => $inspiration,
			'prompt'        => $prompt,
			'vibe'          => $vibe,
			'instruments'   => $instruments,
			'lyric'         => $lyric,
			'full_text'     => $full_text,
			'is_free'       => $is_free ? 1 : 0,
			'cost'          => $is_free ? 0 : $cost,
			'credits_balance' => function_exists('my_credits_balance') ? intval(my_credits_balance($uid)) : NULL,
			'stats'         => my_alchemy_user_stats($uid),
			'new_titles'    => $new_titles,
			'title'         => my_alchemy_top_title($uid),
			'is_daily'      => $is_daily ? 1 : 0,
			'daily'         => $daily ? $daily['name'] : '',
			'pity'          => intval($pity['pity']),
			'pity_max'      => intval($pity['max']),
			'pity_triggered'=> !empty($pity['triggered']) ? 1 : 0,
			'collect_url'   => url('alchemy-list'),
			'hall_url'      => url('alchemy-hall'),
			'view_url'      => url('alchemy-view-'.$id),
		));
	}

}
