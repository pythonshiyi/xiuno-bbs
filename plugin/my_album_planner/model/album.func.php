<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * AI 专辑企划助手 —— 公共模型层（my_album_planner）
 * ------------------------------------------------------------
 *  - 输入消毒 / 输出合规（复用 my_ai_patrol）
 *  - 计费 / 权限 / 限流 / 友好错误
 *  - 提示词引擎（企划概念 + 曲目表 + 歌词）
 *  - 企划库 my_album_plan（保存 / 读取 / 列表 / 广场 / 删除 / 公开）
 *
 * 由 hook/model_inc_file.php 全局加载，路由与模板均可直接调用。
 */

if(!function_exists('my_album_defaults')) {

	/* ============================== 配置 ============================== */

	function my_album_defaults() {
		return array(
			'enable'            => 1,
			'cost_plan'         => 15,   // 生成企划（概念 + 曲目表）
			'cost_lyrics'       => 12,   // 为整张专辑生成核心段落歌词
			'cost_lyric_one'    => 5,    // 单曲展开完整歌词
			'temperature_plan'  => 0.95,
			'temperature_lyric' => 1.1,
			'max_tokens'        => 7000,
			'rate_limit_per_min'=> 3,
			'rate_limit_per_day'=> 30,
			'allow_gids'        => '',   // 允许使用的用户组，空=全部
			'default_tracks'    => 10,   // 默认曲目数
			'max_tracks'        => 12,   // 曲目数上限
			'lyrics_default'    => 0,    // 生成时是否默认带歌词
			'moderate_output'   => 1,
			'block_words'       => '',
			'plaza_on'          => 1,    // 公开企划广场
			'plaza_public_default' => 1, // 新企划默认公开
			'forum_fid'         => 0,    // 一键晒到论坛的版块 id（0=关闭）
			'prompt_extra'      => '',   // 追加到企划系统提示词
		);
	}

	function my_album_setting() {
		$s = function_exists('kv_get') ? kv_get('my_album_planner_setting') : array();
		if(!is_array($s)) $s = array();
		$s = array_merge(my_album_defaults(), $s);
		foreach(array('enable','lyrics_default','moderate_output','plaza_on','plaza_public_default') as $k) {
			$s[$k] = intval($s[$k]) ? 1 : 0;
		}
		foreach(array('cost_plan','cost_lyrics','cost_lyric_one','max_tokens','rate_limit_per_min','rate_limit_per_day','default_tracks','max_tracks','forum_fid') as $k) {
			$s[$k] = max(0, intval($s[$k]));
		}
		foreach(array('temperature_plan','temperature_lyric') as $k) {
			$s[$k] = min(2, max(0, floatval($s[$k])));
		}
		$s['default_tracks'] = max(4, min($s['max_tracks'] > 0 ? $s['max_tracks'] : 12, $s['default_tracks']));
		return $s;
	}

	/* ============================== 建表 ============================== */

	function my_album_db_init() {
		static $done = FALSE;
		if($done) return;
		$done = TRUE;
		global $db;
		if(empty($db)) return;
		$tp = $db->tablepre;
		$ver = intval(kv_get('my_album_schema'));

		if($ver < 1) {
			db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_album_plan` (
				`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
				`uid` int(11) unsigned NOT NULL DEFAULT '0',
				`title` varchar(160) NOT NULL DEFAULT '',
				`idea` text NOT NULL,
				`genre` varchar(64) NOT NULL DEFAULT '',
				`language` varchar(32) NOT NULL DEFAULT '',
				`tracks_count` int(11) NOT NULL DEFAULT '0',
				`concept` text NOT NULL,
				`story` text NOT NULL,
				`style` text NOT NULL,
				`palette` text NOT NULL,
				`tracks` mediumtext NOT NULL,
				`cost` int(11) NOT NULL DEFAULT '0',
				`is_public` tinyint(1) unsigned NOT NULL DEFAULT '1',
				`create_date` int(11) unsigned NOT NULL DEFAULT '0',
				`update_date` int(11) unsigned NOT NULL DEFAULT '0',
				PRIMARY KEY (`id`),
				KEY `uid_create` (`uid`,`create_date`),
				KEY `public_create` (`is_public`,`create_date`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");
			kv_set('my_album_schema', 1);
			$ver = 1;
		}

		// v2：富企划案元数据（定位/概念内核/声音设计/不做的事/专辑信息/情绪曲线…）
		if($ver < 2) {
			$col = db_sql_find_one("SHOW COLUMNS FROM `{$tp}my_album_plan` LIKE 'meta'");
			if(empty($col)) {
				db_exec("ALTER TABLE `{$tp}my_album_plan` ADD COLUMN `meta` text NOT NULL AFTER `palette`");
			}
			kv_set('my_album_schema', 2);
		}
	}

	/* ============================ 工具函数 ============================ */

	function my_album_mb_strlen($s) {
		return function_exists('mb_strlen') ? mb_strlen((string)$s) : strlen((string)$s);
	}

	// 输入消毒：去控制符（保留换行/制表）、清明显越狱句、限长
	function my_album_sanitize($s, $len = 2000) {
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

	// 保留换行的截断（用于歌词，尽量整段）
	function my_album_clip($s, $len = 4000) {
		$s = (string)$s;
		$t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $s);
		$t !== NULL AND $s = $t;
		$s = trim($s);
		$len = max(1, intval($len));
		if(my_album_mb_strlen($s) <= $len) return $s;
		return function_exists('mb_substr') ? mb_substr($s, 0, $len) : substr($s, 0, $len);
	}

	function my_album_parse_words($s) {
		$arr = array();
		foreach(preg_split('/[\r\n,，、;；]+/u', (string)$s) as $w) { $w = trim($w); $w !== '' AND $arr[] = $w; }
		return $arr;
	}

	function my_album_scan_block($text, $words) {
		if(empty($words)) return '';
		$text = function_exists('mb_strtolower') ? mb_strtolower((string)$text) : strtolower((string)$text);
		foreach((array)$words as $w) {
			$w = trim((string)$w);
			if($w === '') continue;
			$wl = function_exists('mb_strtolower') ? mb_strtolower($w) : strtolower($w);
			$pos = function_exists('mb_strpos') ? mb_strpos($text, $wl) : strpos($text, $wl);
			if($pos !== FALSE) return $w;
		}
		return '';
	}

	function my_album_moderate($text, $setting) {
		$hit = my_album_scan_block($text, my_album_parse_words(isset($setting['block_words']) ? $setting['block_words'] : ''));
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

	/* ============== 计费 / 权限 / 限流 / 错误 ============== */

	function my_album_cost($type, $setting) {
		$map = array('plan'=>'cost_plan', 'lyrics_all'=>'cost_lyrics', 'lyric_one'=>'cost_lyric_one');
		$k = isset($map[$type]) ? $map[$type] : 'cost_plan';
		return max(0, intval(isset($setting[$k]) ? $setting[$k] : 0));
	}

	function my_album_allow_gid($gid, $setting) {
		$s = trim((string)(isset($setting['allow_gids']) ? $setting['allow_gids'] : ''));
		if($s === '') return TRUE;
		$arr = array_filter(array_map('intval', preg_split('/[\s,，]+/', $s)));
		return in_array(intval($gid), $arr, TRUE);
	}

	// 返回 TRUE 或错误文案
	function my_album_rate_ok($uid, $setting) {
		if(!function_exists('xn_rate_hit')) return TRUE;
		$per_min = intval($setting['rate_limit_per_min']);
		$per_day = intval($setting['rate_limit_per_day']);
		if($per_min > 0 && xn_rate_hit('my_album_min', intval($uid), 60) > $per_min) return '操作过于频繁，请稍后再试';
		if($per_day > 0 && xn_rate_hit('my_album_day', intval($uid), 86400) > $per_day) return '今日使用次数已达上限，请明天再来';
		return TRUE;
	}

	function my_album_friendly_error($err) {
		$e = (string)$err;
		if($e === '') return '生成失败，请重试';
		if(stripos($e, 'truncat') !== FALSE || stripos($e, 'token') !== FALSE || strpos($e, '截断') !== FALSE) return '内容过长或输出被截断，请减少曲目数后重试';
		if(function_exists('my_ai_core_friendly_error')) return my_ai_core_friendly_error($e, '生成失败，请稍后重试');
		if(strpos($e, '429') !== FALSE || stripos($e, 'rate') !== FALSE || strpos($e, '繁忙') !== FALSE) return 'AI 服务繁忙，请稍后再试';
		if(stripos($e, 'timeout') !== FALSE || stripos($e, 'timed out') !== FALSE) return 'AI 响应超时，请重试';
		if(stripos($e, '网络') !== FALSE || stripos($e, 'curl') !== FALSE) return '网络异常，请稍后重试';
		return '生成失败，请稍后重试';
	}

	/* ============================ 提示词引擎 ============================ */

	// 第一阶段：专辑企划案（详实版，像正式企划文档，而非寥寥数语）
	function my_album_prompt_plan($idea, $genre, $language, $tracks, $setting) {
		$extra = trim((string)(isset($setting['prompt_extra']) ? $setting['prompt_extra'] : ''));
		$sys = "你是一位顶尖的音乐企划总监、A&R 与专辑制作人，擅长策划主题统一、曲目彼此呼应的概念专辑。请根据用户给的主题，产出一份**详实、专业、可直接落地的专辑企划案**。\n"
			."要求：内容要具体、有观点、有画面感，避免空泛套话与千篇一律的形容词；每个字段都要写足，不要偷懒缩写。\n"
			."只返回严格 JSON，不要任何多余文字或代码块，结构如下：\n"
			.'{"title":"专辑名（中文）","title_en":"英文名","tagline":"一句话定位（20字内）",'
			.'"positioning":"专辑定位与制作方式（中文，150-300字）",'
			.'"concept":"企划概念 / 概念内核：讲清灵感来源、为什么做这张、核心母题与内在矛盾（中文，400-800字，可分段）",'
			.'"story":"叙事线与情绪弧线：曲目如何推进、情绪如何起伏（中文，200-400字）",'
			.'"style":"整体风格定位（英文标签，逗号分隔）",'
			.'"mood_curve":"情绪曲线（用 → 连接，如 开场热闹 → 人间烟火 → … → 收尾）",'
			.'"palette":["母题关键词1","关键词2","关键词3","关键词4","关键词5"],'
			.'"info":{"english":"英文名","lead_track":"首波主打及理由（一句）","duration":"时长预估（如 约 37 分钟）","motif_words":["母题词1","母题词2","母题词3"]},'
			.'"sound_design":["声音设计要点1（律动/配器/人声/场地感等，具体）","要点2","要点3","要点4"],'
			.'"avoid":["明确不做的1（避免套路）","不做的2","不做的3"],'
			.'"references":["参考对象/流派/作品1","参考2"],'
			.'"tracks":[{"no":1,"title":"曲名","scene":"对应的行当/场景/意象","bpm":104,"key":"Em","function":"该曲在专辑中的功能/定位（一句）","style":"该曲英文风格标签","mood":"中文情绪","summary":"该曲内容 / 编曲 / 配器 / 人声处理 / 情绪走向（中文，120-200字，写具体）","hook":"核心副歌钩子（一句）"}]}';
		$extra !== '' AND $sys .= "\n".$extra;

		$user = "主题概念：".($idea !== '' ? $idea : '（由你自由发挥一个有画面感、有内在矛盾的主题）')."\n"
			."风格倾向：".($genre !== '' ? $genre : '不限，请自行判断最契合主题的方向')."\n"
			."演唱语言：".($language !== '' ? $language : '中文')."\n"
			."曲目数量：{$tracks} 首（每首都要有清晰的场景与功能，彼此呼应、形成完整叙事）。";
		return array('system'=>$sys, 'user'=>$user);
	}

	// 第二阶段：为整张专辑生成完整歌词（一次调用）
	function my_album_prompt_lyrics($plan, $setting) {
		$sys = "你是一位才华横溢的华语作词人，擅长写出画面感强、可直接谱曲、有传唱度的歌词。\n"
			."下面是一张专辑的曲目表，请为每一首歌写出一首**完整**的歌词（不是片段）：包含主歌、副歌，必要时加桥段/尾声；每首不少于 16 行，副歌可重复。\n"
			."用 [Verse]、[Chorus]、[Bridge]、[Outro] 等英文段落标签标注段落，标签独占一行，方便直接用于 Suno / Udio。\n"
			."忠于每首的场景/情绪/钩子，避免陈词滥调与 AI 腔。\n"
			.'只返回严格 JSON，不要任何多余文字或代码块：{"lyrics":[{"no":1,"lyric":"完整歌词"}]}';
		$brief = my_album_tracks_brief($plan);
		return array('system'=>$sys, 'user'=>$brief);
	}

	// 单曲：展开完整歌词
	function my_album_prompt_lyric_one($plan, $track, $setting) {
		$sys = "你是一位资深华语作词人。请为下面这首歌写出一首**完整**的歌词：主歌 + 副歌（+ 桥段/尾声），不少于 16 行，副歌可重复。\n"
			."用 [Verse]、[Chorus]、[Bridge]、[Outro] 等英文段落标签标注段落，标签独占一行。忠于场景与情绪，避免陈词滥调。\n"
			.'只返回严格 JSON，不要任何多余文字或代码块：{"lyric":"完整歌词"}';
		$user = "专辑：《".(isset($plan['title']) ? $plan['title'] : '')."》\n"
			."专辑概念：".(isset($plan['concept']) ? $plan['concept'] : '')."\n"
			."曲目：第 ".intval($track['no'])." 首《".$track['title']."》\n"
			.(!empty($track['scene']) ? ("场景：".$track['scene']."\n") : '')
			."风格：".$track['style']."\n"
			."情绪：".$track['mood']."\n"
			.(!empty($track['function']) ? ("功能定位：".$track['function']."\n") : '')
			."内容简述：".$track['summary']."\n"
			."核心钩子：".$track['hook'];
		return array('system'=>$sys, 'user'=>$user);
	}

	// 曲目表摘要（喂给歌词阶段）
	function my_album_tracks_brief($plan) {
		$lines = array('专辑：《'.(isset($plan['title']) ? $plan['title'] : '').'》');
		if(!empty($plan['concept'])) { $lines[] = '概念：'.$plan['concept']; }
		if(!empty($plan['style']))   { $lines[] = '整体风格：'.$plan['style']; }
		$lines[] = '';
		foreach((array)(isset($plan['tracks']) ? $plan['tracks'] : array()) as $t) {
			$seg = '第 '.intval($t['no']).' 首《'.$t['title'].'》';
			!empty($t['scene'])    AND $seg .= '｜场景：'.$t['scene'];
			!empty($t['bpm'])      AND $seg .= '｜BPM：'.$t['bpm'];
			!empty($t['key'])      AND $seg .= '｜调：'.$t['key'];
			!empty($t['function']) AND $seg .= '｜功能：'.$t['function'];
			$seg .= '｜风格：'.$t['style'].'｜情绪：'.$t['mood'].'｜简述：'.$t['summary'].'｜钩子：'.$t['hook'];
			$lines[] = $seg;
		}
		return implode("\n", $lines);
	}

	/* ========================= 数据归一化 ========================= */

	// 规整 AI 返回的曲目数组（富字段：场景/BPM/调/功能）
	function my_album_normalize_tracks($arr, $max) {
		$out = array();
		$i = 1;
		foreach((array)$arr as $t) {
			if(!is_array($t)) continue;
			$title    = my_album_sanitize(isset($t['title']) ? $t['title'] : '', 100);
			$scene    = my_album_sanitize(isset($t['scene']) ? $t['scene'] : '', 120);
			$bpm      = my_album_sanitize(isset($t['bpm']) ? $t['bpm'] : '', 16);
			$key      = my_album_sanitize(isset($t['key']) ? $t['key'] : '', 20);
			$function = my_album_sanitize(isset($t['function']) ? $t['function'] : '', 200);
			$style    = my_album_sanitize(isset($t['style']) ? $t['style'] : '', 300);
			$mood     = my_album_sanitize(isset($t['mood']) ? $t['mood'] : '', 100);
			$summary  = my_album_sanitize(isset($t['summary']) ? $t['summary'] : '', 800);
			$hook     = my_album_sanitize(isset($t['hook']) ? $t['hook'] : '', 400);
			$lyric    = isset($t['lyric']) ? my_album_clip($t['lyric'], 6000) : '';
			if($title === '' && $style === '' && $summary === '') continue;
			$out[] = array(
				'no'       => $i,
				'title'    => ($title !== '' ? $title : ('Track '.$i)),
				'scene'    => $scene,
				'bpm'      => $bpm,
				'key'      => $key,
				'function' => $function,
				'style'    => $style,
				'mood'     => $mood,
				'summary'  => $summary,
				'hook'     => $hook,
				'lyric'    => $lyric,
			);
			$i++;
			if($max > 0 && $i > $max) break;
		}
		return $out;
	}

	// 规整字符串数组（声音设计/不做的事/参考等）
	function my_album_norm_strlist($arr, $maxitems = 8, $maxlen = 200) {
		$out = array();
		foreach((array)$arr as $v) {
			if(is_array($v)) continue;
			$v = my_album_sanitize($v, $maxlen);
			if($v !== '') $out[] = $v;
			if(count($out) >= $maxitems) break;
		}
		return $out;
	}

	function my_album_norm_palette($arr) {
		$out = array();
		foreach((array)$arr as $k => $v) {
			$v = my_album_sanitize($v, 40);
			$v !== '' AND $out[] = $v;
			if(count($out) >= 8) break;
		}
		return $out;
	}

	/* ============================= 企划库 ============================= */

	function my_album_save($uid, $d) {
		my_album_db_init();
		global $time;
		$now = $time ? intval($time) : time();
		$tracks = isset($d['tracks']) && is_array($d['tracks']) ? $d['tracks'] : array();
		$palette = isset($d['palette']) && is_array($d['palette']) ? $d['palette'] : array();
		$arr = array(
			'uid'          => intval($uid),
			'title'        => my_album_sanitize(isset($d['title']) ? $d['title'] : '', 150),
			'idea'         => (string)(isset($d['idea']) ? $d['idea'] : ''),
			'genre'        => my_album_sanitize(isset($d['genre']) ? $d['genre'] : '', 60),
			'language'     => my_album_sanitize(isset($d['language']) ? $d['language'] : '', 30),
			'tracks_count' => count($tracks),
			'concept'      => (string)(isset($d['concept']) ? $d['concept'] : ''),
			'story'        => (string)(isset($d['story']) ? $d['story'] : ''),
			'style'        => (string)(isset($d['style']) ? $d['style'] : ''),
			'palette'      => xn_json_encode($palette),
			'tracks'       => xn_json_encode($tracks),
			'meta'         => xn_json_encode(isset($d['meta']) && is_array($d['meta']) ? $d['meta'] : array()),
			'cost'         => intval(isset($d['cost']) ? $d['cost'] : 0),
			'is_public'    => intval(!empty($d['is_public']) ? 1 : 0),
			'create_date'  => $now,
			'update_date'  => $now,
		);
		$arr['title'] === '' AND $arr['title'] = '未命名专辑';
		return db_insert('my_album_plan', $arr);
	}

	function my_album_read($id) {
		my_album_db_init();
		$row = db_find_one('my_album_plan', array('id'=>intval($id)));
		if($row) {
			$t = xn_json_decode($row['tracks']);
			$row['tracks'] = is_array($t) ? $t : array();
			$p = xn_json_decode($row['palette']);
			$row['palette'] = is_array($p) ? $p : array();
			$m = isset($row['meta']) ? xn_json_decode($row['meta']) : NULL;
			$row['meta'] = is_array($m) ? $m : array();
		}
		return $row;
	}

	function my_album_update_tracks($id, $uid, $tracks) {
		my_album_db_init();
		return db_update('my_album_plan', array('id'=>intval($id), 'uid'=>intval($uid)), array(
			'tracks'      => xn_json_encode($tracks),
			'tracks_count'=> count($tracks),
			'update_date' => isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time(),
		));
	}

	function my_album_list($uid, $page = 1, $pagesize = 20) {
		my_album_db_init();
		return db_find('my_album_plan', array('uid'=>intval($uid)), array('id'=>-1), $page, $pagesize);
	}
	function my_album_count($uid) {
		my_album_db_init();
		return intval(db_count('my_album_plan', array('uid'=>intval($uid))));
	}
	function my_album_delete($id, $uid = 0) {
		my_album_db_init();
		$cond = array('id'=>intval($id));
		$uid = intval($uid);
		if($uid > 0) $cond['uid'] = $uid;
		return db_delete('my_album_plan', $cond);
	}
	function my_album_set_public($id, $uid, $public) {
		my_album_db_init();
		return db_update('my_album_plan', array('id'=>intval($id), 'uid'=>intval($uid)), array(
			'is_public'   => intval($public) ? 1 : 0,
			'update_date' => isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time(),
		));
	}
	function my_album_plaza($page = 1, $pagesize = 16) {
		my_album_db_init();
		return db_find('my_album_plan', array('is_public'=>1), array('id'=>-1), $page, $pagesize);
	}
	function my_album_plaza_count() {
		my_album_db_init();
		return intval(db_count('my_album_plan', array('is_public'=>1)));
	}

	/* ============================= 导出 ============================= */

	// 生成 Markdown 企划案，便于复制 / 晒帖
	function my_album_markdown($plan) {
		$meta = isset($plan['meta']) && is_array($plan['meta']) ? $plan['meta'] : array();
		$info = isset($meta['info']) && is_array($meta['info']) ? $meta['info'] : array();
		$L = array();
		$L[] = '# 《'.$plan['title'].'》 — 专辑企划案';
		if(!empty($meta['tagline'])) $L[] = '';
		if(!empty($meta['tagline'])) $L[] = '> '.$meta['tagline'];
		$L[] = '';
		!empty($plan['style'])            AND $L[] = '**风格**：'.$plan['style'];
		!empty($info['english'])          AND $L[] = '**英文名**：'.$info['english'];
		!empty($info['lead_track'])       AND $L[] = '**首波主打**：'.$info['lead_track'];
		!empty($info['duration'])         AND $L[] = '**时长预估**：'.$info['duration'];
		if(!empty($info['motif_words']) && is_array($info['motif_words'])) $L[] = '**母题词**：'.implode(' / ', $info['motif_words']);
		!empty($meta['mood_curve'])       AND $L[] = '**情绪曲线**：'.$meta['mood_curve'];

		if(!empty($meta['positioning'])) { $L[] = ''; $L[] = '## 定位与制作方式'; $L[] = $meta['positioning']; }
		if(!empty($plan['concept']))     { $L[] = ''; $L[] = '## 一、概念内核'; $L[] = $plan['concept']; }
		if(!empty($plan['story']))       { $L[] = ''; $L[] = '## 二、叙事线与情绪弧线'; $L[] = $plan['story']; }
		if(!empty($meta['sound_design']) && is_array($meta['sound_design'])) {
			$L[] = ''; $L[] = '## 三、音乐定位与声音设计';
			foreach($meta['sound_design'] as $s) { $L[] = '- '.$s; }
		}
		if(!empty($meta['avoid']) && is_array($meta['avoid'])) {
			$L[] = ''; $L[] = '**明确不做**：';
			foreach($meta['avoid'] as $s) { $L[] = '- '.$s; }
		}
		if(!empty($meta['references']) && is_array($meta['references'])) {
			$L[] = ''; $L[] = '**参考**：'.implode('；', $meta['references']);
		}
		if(!empty($plan['palette'])) { $L[] = ''; $L[] = '**关键词**：'.implode(' · ', (array)$plan['palette']); }

		$L[] = '';
		$L[] = '## 四、曲目与叙事结构';
		$L[] = '';
		$L[] = '| # | 曲名 | 场景 | BPM | 调 | 功能 |';
		$L[] = '|---|---|---|---|---|---|';
		foreach((array)$plan['tracks'] as $t) {
			$L[] = '| '.sprintf('%02d', intval($t['no'])).' | '.$t['title'].' | '.$t['scene'].' | '.$t['bpm'].' | '.$t['key'].' | '.$t['function'].' |';
		}

		$L[] = '';
		$L[] = '## 五、曲目详情';
		foreach((array)$plan['tracks'] as $t) {
			$L[] = '';
			$L[] = '### '.sprintf('%02d', intval($t['no'])).'. '.$t['title'].($t['scene'] !== '' ? '（'.$t['scene'].'）' : '');
			$m = array();
			$t['style'] !== ''    AND $m[] = '风格：'.$t['style'];
			$t['mood'] !== ''     AND $m[] = '情绪：'.$t['mood'];
			$t['bpm'] !== ''      AND $m[] = 'BPM：'.$t['bpm'];
			$t['key'] !== ''      AND $m[] = '调：'.$t['key'];
			$m AND $L[] = '> '.implode('｜', $m);
			$t['function'] !== '' AND $L[] = '**功能**：'.$t['function'];
			$t['summary'] !== ''  AND $L[] = $t['summary'];
			$t['hook'] !== ''     AND $L[] = '**Hook**：'.$t['hook'];
			if(!empty($t['lyric'])) { $L[] = ''; $L[] = $t['lyric']; }
		}
		return implode("\n", $L);
	}

	/* ===================== 广场中枢同步（my_ai_hub） ===================== */

	function my_album_hub_sync($plan) {
		if(!function_exists('my_ai_hub_publish')) return;
		$id = intval(isset($plan['id']) ? $plan['id'] : 0);
		if($id <= 0) return;
		$tags = array();
		if(!empty($plan['style'])) $tags = array_merge($tags, preg_split('/[,，\/]+/', (string)$plan['style']));
		if(!empty($plan['palette']) && is_array($plan['palette'])) $tags = array_merge($tags, $plan['palette']);
		if(!empty($plan['genre'])) $tags[] = $plan['genre'];
		$summary = '';
		if(!empty($plan['meta']['tagline'])) $summary = $plan['meta']['tagline'];
		elseif(!empty($plan['concept'])) $summary = $plan['concept'];
		my_ai_hub_publish(array(
			'type'       => 'album',
			'ref_id'     => $id,
			'uid'        => intval(isset($plan['uid']) ? $plan['uid'] : 0),
			'title'      => isset($plan['title']) ? $plan['title'] : '',
			'summary'    => $summary,
			'tags'       => $tags,
			'body_md'    => my_album_markdown($plan),
			'source_url' => url('album-view-'.$id),
			'is_public'  => !empty($plan['is_public']) ? 1 : 0,
		));
	}

	function my_album_hub_remove($id) {
		if(function_exists('my_ai_hub_unpublish')) my_ai_hub_unpublish('album', intval($id));
	}
	/* ===================== 异步/同步共用：生成企划（含可选批量歌词） ===================== */

	// $params: idea,genre,language,tracks,with_lyrics,cost_plan,cost_lyrics,cost_total,reserved
	function my_album_generate_plan($uid, $params = array()) {
		$uid = intval($uid);
		$setting = my_album_setting();
		$idea     = my_album_sanitize(isset($params['idea']) ? $params['idea'] : '', 800);
		$genre    = my_album_sanitize(isset($params['genre']) ? $params['genre'] : '', 60);
		$language = my_album_sanitize(isset($params['language']) ? $params['language'] : '', 30);
		$max_tr   = max(4, intval($setting['max_tracks']));
		$tracks   = max(4, min($max_tr, intval(isset($params['tracks']) ? $params['tracks'] : $setting['default_tracks'])));
		$with_lyrics = !empty($params['with_lyrics']) ? 1 : 0;
		$cost_plan   = intval(isset($params['cost_plan']) ? $params['cost_plan'] : my_album_cost('plan', $setting));
		$cost_lyrics = $with_lyrics ? intval(isset($params['cost_lyrics']) ? $params['cost_lyrics'] : my_album_cost('lyrics_all', $setting)) : 0;
		$cost_total  = intval(isset($params['cost_total']) ? $params['cost_total'] : ($cost_plan + $cost_lyrics));
		$reserved    = !empty($params['reserved']);
		$refund = function($amount, $msg) use ($uid, $reserved) {
			if($reserved && $amount > 0) my_credits_update($uid, $amount, $msg, FALSE, 'refund');
		};
		if(!function_exists('my_ai_json')) return array('ok'=>FALSE, 'error'=>'AI 核心网关不可用');
		$call = function($system, $user, $temp, $max_tokens) {
			return my_ai_json(array(
				array('role'=>'system', 'content'=>$system),
				array('role'=>'user',   'content'=>$user),
			), array('temperature'=>$temp, 'max_tokens'=>$max_tokens, 'thinking'=>'disabled', 'scene'=>'album'));
		};

		$p1 = my_album_prompt_plan($idea, $genre, $language, $tracks, $setting);
		$ai1 = $call($p1['system'], $p1['user'], floatval($setting['temperature_plan']), intval($setting['max_tokens']));
		if(empty($ai1['ok'])) {
			$refund($cost_total, 'AI专辑企划失败退款');
			return array('ok'=>FALSE, 'error'=>my_album_friendly_error($ai1['error']));
		}
		$d = $ai1['data'];
		$info_raw = (isset($d['info']) && is_array($d['info'])) ? $d['info'] : array();
		$meta = array(
			'title_en'     => my_album_sanitize(isset($d['title_en']) ? $d['title_en'] : (isset($info_raw['english']) ? $info_raw['english'] : ''), 160),
			'tagline'      => my_album_sanitize(isset($d['tagline']) ? $d['tagline'] : '', 120),
			'positioning'  => my_album_sanitize(isset($d['positioning']) ? $d['positioning'] : '', 1500),
			'mood_curve'   => my_album_sanitize(isset($d['mood_curve']) ? $d['mood_curve'] : '', 600),
			'sound_design' => my_album_norm_strlist(isset($d['sound_design']) ? $d['sound_design'] : array(), 8, 240),
			'avoid'        => my_album_norm_strlist(isset($d['avoid']) ? $d['avoid'] : array(), 8, 200),
			'references'   => my_album_norm_strlist(isset($d['references']) ? $d['references'] : array(), 6, 160),
			'info'         => array(
				'english'     => my_album_sanitize(isset($info_raw['english']) ? $info_raw['english'] : (isset($d['title_en']) ? $d['title_en'] : ''), 160),
				'lead_track'  => my_album_sanitize(isset($info_raw['lead_track']) ? $info_raw['lead_track'] : '', 200),
				'duration'    => my_album_sanitize(isset($info_raw['duration']) ? $info_raw['duration'] : '', 60),
				'motif_words' => my_album_norm_strlist(isset($info_raw['motif_words']) ? $info_raw['motif_words'] : array(), 8, 40),
			),
		);
		$plan = array(
			'title'   => my_album_sanitize(isset($d['title']) ? $d['title'] : '', 150),
			'concept' => my_album_sanitize(isset($d['concept']) ? $d['concept'] : '', 3000),
			'story'   => my_album_sanitize(isset($d['story']) ? $d['story'] : '', 2000),
			'style'   => my_album_sanitize(isset($d['style']) ? $d['style'] : '', 500),
			'palette' => my_album_norm_palette(isset($d['palette']) ? $d['palette'] : array()),
			'tracks'  => my_album_normalize_tracks(isset($d['tracks']) ? $d['tracks'] : array(), $tracks),
			'meta'    => $meta,
		);
		if(empty($plan['tracks'])) {
			$refund($cost_total, 'AI专辑企划失败退款');
			return array('ok'=>FALSE, 'error'=>'曲目表解析失败，请重试');
		}

		// 第二阶段（可选）：批量核心段落歌词
		$warn = '';
		if($with_lyrics) {
			$p2 = my_album_prompt_lyrics($plan, $setting);
			$ai2 = $call($p2['system'], $p2['user'], floatval($setting['temperature_lyric']), intval($setting['max_tokens']));
			if(empty($ai2['ok'])) {
				$refund($cost_lyrics, 'AI专辑歌词失败退款');
				$warn = '歌词生成失败，仅保留了企划与曲目表。';
			} else {
				$map = array();
				$ld = isset($ai2['data']['lyrics']) ? $ai2['data']['lyrics'] : array();
				foreach((array)$ld as $x) {
					if(is_array($x) && isset($x['no'])) $map[intval($x['no'])] = my_album_clip(isset($x['lyric']) ? $x['lyric'] : '', 6000);
				}
				foreach($plan['tracks'] as &$t) {
					$n = intval($t['no']);
					if(isset($map[$n]) && $map[$n] !== '') $t['lyric'] = $map[$n];
				}
				unset($t);
			}
		}

		$mod = $plan['title']."\n".$plan['concept']."\n".$plan['story']."\n".$meta['tagline']."\n".$meta['positioning'];
		foreach($plan['tracks'] as $t) { $mod .= "\n".$t['title']."\n".$t['summary']."\n".$t['hook']."\n".$t['lyric']; }
		$hit = my_album_moderate($mod, $setting);
		if($hit !== '') {
			$refund($cost_total, 'AI专辑企划失败退款');
			return array('ok'=>FALSE, 'error'=>'生成内容命中合规规则，已退回积分');
		}

		$plan['idea']     = $idea;
		$plan['genre']    = $genre;
		$plan['language'] = $language;
		$plan['cost']     = $cost_total;
		$plan['is_public'] = !empty($setting['plaza_public_default']) ? 1 : 0;
		$id = my_album_save($uid, $plan);
		if($id === FALSE) {
			$refund($cost_total, 'AI专辑企划失败退款');
			return array('ok'=>FALSE, 'error'=>'企划保存失败，请联系管理员');
		}
		$plan['id']  = intval($id);
		$plan['uid'] = $uid;
		!empty($plan['is_public']) AND my_album_hub_sync($plan);

		return array('ok'=>TRUE, 'result'=>array(
			'id'       => intval($id),
			'view_url' => url('album-view-'.$id),
			'warn'     => $warn,
			'title'    => $plan['title'],
		));
	}

}
