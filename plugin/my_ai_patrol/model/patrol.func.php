<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_ai_patrol/model/patrol_log.func.php';

/*
 * AI巡逻卫士 —— 核心风控库
 * ------------------------------------------------------------
 * 目标：在不误伤正常用户的前提下拦截垃圾/广告内容。
 *  - 观察模式(dry_run)：只记录不拦截，便于站长调参
 *  - 新用户沙箱：仅对“注册未满 N 小时且发帖数少于 M”的用户生效
 *  - 关键词：剥离 HTML/链接后匹配，支持白名单与 拦截/替换/仅记录 三种动作
 *  - 违规计数带时间窗口，自动衰减
 *  - 自动封禁默认关闭，且用户封禁为“到期自动解封”
 */

if(!function_exists('patrol_defaults')) {

	// 默认配置（新增项自动补齐到旧配置）
	function patrol_defaults() {
		return array(
			// 新用户沙箱
			'sandbox_on'            => 1,
			'sandbox_hours'         => 24,
			'sandbox_min_posts'     => 5,          // 发帖数达到此值即视为可信，脱离沙箱
			'sandbox_exempt_gids'   => '1,2,4,5',  // 豁免用户组（管理员/版主等）
			'post_limit_per_hour'   => 10,         // 沙箱期每小时发帖上限
			'post_limit_window'     => 3600,       // 统计窗口（秒）
			'link_ban_on'           => 1,

			// 关键词
			'keyword_filter_on'     => 1,
			'keywords'              => '代开票|办证|博彩',
			'keyword_whitelist'     => '',
			'keyword_action'        => 'block',    // block | replace | log
			'dry_run'               => 0,          // 观察模式：只记录不拦截

			// 自动封禁
			'auto_ban_on'           => 0,          // 默认关闭，避免误封
			'ban_threshold'         => 10,
			'violation_window_hours'=> 24,         // 违规计数窗口（小时），0=不衰减
			'ban_duration'          => 1,          // 封禁天数，0=永久

			// 其他
			'whitelist_uids'        => '',
			'log_retention_days'    => 30,
			'notify_user'           => 1,
		);
	}

	// 合并后的配置
	function patrol_setting() {
		$s = kv_get('my_ai_patrol_conf');
		if(!is_array($s)) $s = array();
		return array_merge(patrol_defaults(), $s);
	}

	// 解析 "1,2,3" / "1 2 3" 为整数数组
	function patrol_parse_ints($str) {
		$out = array();
		foreach(preg_split('/[,\s]+/', (string)$str) as $v) {
			$v = intval($v);
			$v AND $out[] = $v;
		}
		return $out;
	}

	// 白名单用户（免检）
	function patrol_is_whitelisted($uid, $setting = NULL) {
		$uid = intval($uid);
		if($uid <= 0) return FALSE;
		$setting === NULL AND $setting = patrol_setting();
		return in_array($uid, patrol_parse_ints($setting['whitelist_uids']), TRUE);
	}

	// 豁免用户组（管理员始终豁免）
	function patrol_group_exempt($gid, $setting = NULL) {
		$gid = intval($gid);
		if($gid === 1) return TRUE;
		$setting === NULL AND $setting = patrol_setting();
		return in_array($gid, patrol_parse_ints($setting['sandbox_exempt_gids']), TRUE);
	}

	// 是否为“受限的新用户”
	function patrol_is_sandboxed($user, $setting = NULL) {
		$setting === NULL AND $setting = patrol_setting();
		if(empty($setting['sandbox_on'])) return FALSE;
		if(empty($user) || empty($user['uid'])) return FALSE;
		if(patrol_group_exempt(isset($user['gid']) ? $user['gid'] : 0, $setting)) return FALSE;

		$created = intval($user['create_date']);
		$now = !empty($GLOBALS['time']) ? $GLOBALS['time'] : time();
		if($created <= 0) return FALSE;

		$hours = max(0, intval($setting['sandbox_hours']));
		if($hours > 0 && ($now - $created) >= $hours * 3600) return FALSE;

		$min_posts = intval($setting['sandbox_min_posts']);
		$posts = intval($user['posts']) + intval($user['threads']);
		if($min_posts > 0 && $posts >= $min_posts) return FALSE;

		return TRUE;
	}

	/* ------------------------- 发帖频率 ------------------------- */

	function patrol_rate_key($uid) {
		return 'patrol_rate_'.intval($uid);
	}

	function patrol_rate_get($uid, $window) {
		$now = !empty($GLOBALS['time']) ? $GLOBALS['time'] : time();
		$data = kv_get(patrol_rate_key($uid));
		if(!is_array($data) || empty($data['start']) || ($window > 0 && ($now - intval($data['start'])) > $window)) {
			$data = array('start'=>$now, 'count'=>0);
		}
		return $data;
	}

	function patrol_rate_inc($uid, $window) {
		$data = patrol_rate_get($uid, $window);
		$data['count'] = intval($data['count']) + 1;
		kv_set(patrol_rate_key($uid), $data);
		return $data['count'];
	}

	/* ------------------------- 关键词 ------------------------- */

	// 归一化待检测文本：解码实体、去标签、去链接
	function patrol_prepare_text($s) {
		$s = htmlspecialchars_decode((string)$s);
		$s = strip_tags($s);
		$s = str_replace(array('&nbsp;', "\xc2\xa0"), ' ', $s);
		$s = preg_replace('#\b(?:https?://|www\.)\S+#i', ' ', $s);
		return trim($s);
	}

	// 解析关键词（支持 | 和换行分隔）
	function patrol_parse_keywords($str) {
		$arr = preg_split('/[|\r\n]+/u', (string)$str);
		$out = array();
		foreach($arr as $v) {
			$v = trim($v);
			$v !== '' AND $out[] = $v;
		}
		return $out;
	}

	// 在文本中查找命中的关键词；ASCII 词按单词边界匹配，中文按子串匹配
	function patrol_find_keyword($text, $keywords, $whitelist = array()) {
		if($text === '' || empty($keywords)) return NULL;
		foreach($whitelist as $w) {
			$w !== '' AND $text = str_ireplace($w, ' ', $text);
		}
		foreach($keywords as $kw) {
			if($kw === '') continue;
			if(preg_match('/^[\x20-\x7e]+$/', $kw)) {
				if(preg_match('/\b'.preg_quote($kw, '/').'\b/i', $text)) return $kw;
			} else {
				if(mb_stripos($text, $kw) !== FALSE) return $kw;
			}
		}
		return NULL;
	}

	/* ------------------------- 违规计数 / 封禁 ------------------------- */

	function patrol_violation_inc($uid, $longip, $setting) {
		$now = !empty($GLOBALS['time']) ? $GLOBALS['time'] : time();
		$window = intval($setting['violation_window_hours']) * 3600;

		if($uid > 0) {
			$key = 'patrol_violation_uid_'.intval($uid);
		} else {
			$key = 'patrol_violation_ip_'.intval($longip);
		}

		$data = kv_get($key);
		if(!is_array($data) || empty($data['first']) || ($window > 0 && ($now - intval($data['first'])) > $window)) {
			$data = array('first'=>$now, 'count'=>0);
		}
		$data['count'] = intval($data['count']) + 1;
		kv_set($key, $data);
		return array('key'=>$key, 'count'=>$data['count']);
	}

	// 给登录用户设置临时封禁（到期自动解封）
	function patrol_user_ban_apply($uid, $days, $reason = '') {
		$uid = intval($uid);
		if($uid <= 0) return FALSE;
		$u = user_read($uid);
		if(empty($u) || $u['gid'] == 1 || $u['gid'] == 7) return FALSE;

		$now = !empty($GLOBALS['time']) ? $GLOBALS['time'] : time();
		$days = intval($days);
		$expiry = $days > 0 ? $now + $days * 86400 : 0;
		kv_set('patrol_ban_uid_'.$uid, array(
			'old_gid' => intval($u['gid']),
			'expiry'  => $expiry,
			'ban_time'=> $now,
			'reason'  => $reason,
		));
		user_update($uid, array('gid'=>7));
		return TRUE;
	}

	// 若封禁到期则自动解封
	function patrol_user_ban_lift($uid) {
		$uid = intval($uid);
		if($uid <= 0) return FALSE;
		$rec = kv_get('patrol_ban_uid_'.$uid);
		if(!is_array($rec)) return FALSE;

		$now = !empty($GLOBALS['time']) ? $GLOBALS['time'] : time();
		if(!empty($rec['expiry']) && $now < intval($rec['expiry'])) return FALSE;

		$u = user_read($uid);
		if(!empty($u) && $u['gid'] == 7) {
			$old = !empty($rec['old_gid']) ? intval($rec['old_gid']) : 101;
			if($old == 7 || $old <= 1) $old = 101;
			user_update($uid, array('gid'=>$old));
		}
		kv_delete('patrol_ban_uid_'.$uid);
		return TRUE;
	}

	function patrol_user_ban_check($uid) {
		$uid = intval($uid);
		if($uid <= 0) return;
		$rec = kv_get('patrol_ban_uid_'.$uid);
		if(is_array($rec) && !empty($rec['expiry'])) {
			$now = !empty($GLOBALS['time']) ? $GLOBALS['time'] : time();
			if($now >= intval($rec['expiry'])) patrol_user_ban_lift($uid);
		}
	}

	/* ------------------------- 主检查入口 ------------------------- */

	function patrol_check_content($uid, $gid, $user, $subject, $message, $action_type = 'POST') {
		$setting = patrol_setting();

		// 到期自动解封
		$uid > 0 AND patrol_user_ban_check($uid);

		// 白名单 / 豁免组
		if(patrol_is_whitelisted($uid, $setting) || patrol_group_exempt($gid, $setting)) return;

		$dry_run = !empty($setting['dry_run']);

		// 1. 新用户沙箱
		if(patrol_is_sandboxed($user, $setting)) {

			// 1.1 发帖频率
			$limit = intval($setting['post_limit_per_hour']);
			$window = intval($setting['post_limit_window']);
			$window <= 0 AND $window = 3600;
			if($limit > 0) {
				$rate = patrol_rate_get($uid, $window);
				if(intval($rate['count']) >= $limit) {
					$mins = max(1, (int)ceil((intval($rate['start']) + $window - time()) / 60));
					patrol_handle_violation($uid, $action_type, 'Rate Limit Exceeded (Newbie)', array('limit'=>$limit, 'count'=>$rate['count']), $setting);
					$msg = !empty($setting['notify_user'])
						? '【发布频率限制】新用户考察期内每小时最多发布 '.$limit.' 帖，请约 '.$mins.' 分钟后再试。'
						: '【发布频率限制】您操作过于频繁，请稍后再试。';
					!$dry_run AND message(-1, $msg);
				}
			}

			// 1.2 外链限制
			if(!empty($setting['link_ban_on'])) {
				$plain = patrol_prepare_text($message);
				if($plain !== '' && preg_match('#(?:https?://|www\.)#i', htmlspecialchars_decode((string)$message))) {
					patrol_handle_violation($uid, $action_type, 'Link Ban (Newbie)', array('snippet'=>mb_substr($plain, 0, 50)), $setting);
					$msg = !empty($setting['notify_user'])
						? '【新用户保护】考察期内暂不支持发布外部链接，请先参与社区互动。'
						: '【内容不通过】请修改后重试。';
					!$dry_run AND message('message', $msg);
				}
			}
		}

		// 2. 关键词过滤
		if(empty($setting['keyword_filter_on'])) return;

		$keywords = patrol_parse_keywords($setting['keywords']);
		if(empty($keywords)) return;
		$whitelist = patrol_parse_keywords($setting['keyword_whitelist']);

		$subject_text = patrol_prepare_text($subject);
		$message_text = patrol_prepare_text($message);

		$hit_subject = $subject_text !== '' ? patrol_find_keyword($subject_text, $keywords, $whitelist) : NULL;
		$hit_message = $message_text !== '' ? patrol_find_keyword($message_text, $keywords, $whitelist) : NULL;
		if($hit_subject === NULL && $hit_message === NULL) return;

		$field = $hit_subject !== NULL ? 'subject' : 'message';
		$hit_kw = $hit_subject !== NULL ? $hit_subject : $hit_message;
		$action = isset($setting['keyword_action']) ? $setting['keyword_action'] : 'block';

		// 仅记录
		if($action == 'log') {
			patrol_log_create(($action_type == 'POST' ? 'POST' : 'REPLY').'_KEYWORD_LOG', 'Keyword Log Only', array('keyword'=>$hit_kw, 'field'=>$field));
			return;
		}

		// 替换为 ***，仍需警告但不拦截
		if($action == 'replace') {
			patrol_replace_keyword($_POST, 'message', $hit_kw);
			patrol_replace_keyword($_REQUEST, 'message', $hit_kw);
			patrol_replace_keyword($_POST, 'subject', $hit_kw);
			patrol_replace_keyword($_REQUEST, 'subject', $hit_kw);
			patrol_log_create(($action_type == 'POST' ? 'POST' : 'REPLY').'_KEYWORD_REPLACE', 'Keyword Replaced', array('keyword'=>$hit_kw, 'field'=>$field));
			!$dry_run AND message(-1, '提示：您的部分敏感词汇已被自动替换（'.$hit_kw.'）。');
			return;
		}

		// 默认：拦截
		patrol_handle_violation($uid, $action_type, 'Keyword Match ('.($field == 'subject' ? 'Subject' : 'Message').')', array('keyword'=>$hit_kw), $setting);
		if(!$dry_run) {
			$msg = !empty($setting['notify_user'])
				? '【内容违规】您的发布包含违规内容或敏感词「'.$hit_kw.'」，请修改后重试。'
				: '【内容违规】您的发布包含违规内容，请修改后重试。';
			message($field, $msg);
		}
	}

	// 在数组中替换关键词为 ***
	function patrol_replace_keyword(&$arr, $key, $kw) {
		if(empty($kw) || !isset($arr[$key]) || !is_string($arr[$key])) return;
		if(preg_match('/^[\x20-\x7e]+$/', $kw)) {
			$arr[$key] = preg_replace('/\b'.preg_quote($kw, '/').'\b/i', '***', $arr[$key]);
		} else {
			$arr[$key] = str_ireplace($kw, '***', $arr[$key]);
		}
	}

	// 处理违规：记录日志、计数、达到阈值自动封禁
	function patrol_handle_violation($uid, $action_type, $reason, $extra = array(), $setting = NULL) {
		global $longip;
		$setting === NULL AND $setting = patrol_setting();
		$uid = intval($uid);

		$log_action = ($action_type == 'POST' ? 'POST_BLOCK' : 'REPLY_BLOCK');

		// 观察模式：只记录，不计数、不封禁
		if(!empty($setting['dry_run'])) {
			patrol_log_create('DRY_RUN', $reason, array_merge($extra, array('would_action'=>$log_action)));
			return;
		}

		patrol_log_create($log_action, $reason, $extra);

		// 自动封禁默认关闭；关闭时无需计数，避免无谓的 KV 写入与日志膨胀
		if(empty($setting['auto_ban_on'])) return;

		// 违规计数（带时间窗口衰减）
		$res = patrol_violation_inc($uid, $longip, $setting);
		patrol_log_create('DEBUG', 'Violation Counter', array('key'=>$res['key'], 'current_count'=>$res['count'], 'uid'=>$uid));

		$threshold = max(1, intval($setting['ban_threshold']));
		if($res['count'] < $threshold) return;

		// 达到阈值：重置计数，避免“连坐”
		kv_delete($res['key']);
		patrol_log_create('DEBUG', 'Ban Threshold Reached', array('uid'=>$uid, 'count'=>$res['count']));

		$ban_days = intval($setting['ban_duration']);
		$expiry = $ban_days > 0 ? time() + $ban_days * 86400 : 0;

		if($uid > 0) {
			if(patrol_user_ban_apply($uid, $ban_days, $reason)) {
				patrol_log_create('USER_BAN', 'Auto Ban (Threshold Exceeded)', array('uid'=>$uid, 'days'=>$ban_days, 'expiry'=>$expiry));
			}
		} else {
			if(!function_exists('banip_read_by_ip')) {
				$banip_file = APP_PATH.'plugin/my_ai_patrol/model/banip.func.php';
				is_file($banip_file) && include_once $banip_file;
			}
			if(function_exists('banip_read_by_ip') && function_exists('banip_create')) {
				$ban = banip_read_by_ip($longip);
				if(empty($ban)) {
					$ban_id = banip_create(array(
						'ip0'=>$longip, 'ip1'=>$longip, 'ip2'=>$longip, 'ip3'=>$longip,
						'create_date'=>time(), 'expiry'=>$expiry, 'uid'=>0,
					));
					if($ban_id) {
						patrol_log_create('IP_BAN', 'Auto Ban (Threshold Exceeded)', array('ban_id'=>$ban_id, 'expiry'=>date('Y-m-d H:i:s', $expiry)));
						function_exists('banip_clean_cache') AND banip_clean_cache($longip);
					}
				}
			}
		}
	}

	// 日志轮转清理
	function patrol_log_rotate($days = 30) {
		$days = intval($days);
		if($days <= 0) return;
		$now = time();
		$files = glob(patrol_log_dir().'patrol_*.*');
		if(!$files) return;
		foreach($files as $file) {
			if(!is_file($file)) continue;
			if(preg_match('/patrol_(\d{8})\.(php|log)$/', basename($file), $m)) {
				$file_date = strtotime($m[1]);
				if($file_date && ($now - $file_date) > $days * 86400) {
					@unlink($file);
				}
			}
		}
	}
}
