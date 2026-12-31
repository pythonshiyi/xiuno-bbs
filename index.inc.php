<?php

!defined('DEBUG') AND exit('Access Denied.');

// hook index_inc_start.php

$sid = sess_start();

// 语言 / Language
$_SERVER['lang'] = $lang = include _include(APP_PATH."lang/$conf[lang]/bbs.php");

// 用户组 / Group
$grouplist = group_list_cache();

// 支持 Token 接口（token 与 session 双重登陆机制，方便 REST 接口设计，也方便 $_SESSION 使用）
// Support Token interface (token and session dual match, to facilitate the design of the REST interface, but also to facilitate the use of $_SESSION)
$uid = intval(_SESSION('uid'));
empty($uid) AND $uid = user_token_get() AND $_SESSION['uid'] = $uid;
$user = user_read($uid);

$gid = empty($user) ? 0 : intval($user['gid']);
$group = isset($grouplist[$gid]) ? $grouplist[$gid] : $grouplist[0];

// 通过 URL 查询参数携带 bbs_token 时：认证后立即 302 到不含令牌的干净地址，
// 避免登录令牌泄露到页面 canonical/OG/JSON-LD、Referer、浏览器历史或网页存档。
if(isset($method) && $method === 'GET' && $uid > 0 && isset($_GET['bbs_token']) && $_GET['bbs_token'] !== '') {
	$clean_uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '/';
	$qpos = strpos($clean_uri, '?');
	if($qpos !== FALSE) {
		$clean_path = substr($clean_uri, 0, $qpos);
		$clean_query = substr($clean_uri, $qpos + 1);
		$clean_parts = array();
		foreach(explode('&', $clean_query) as $part) {
			if($part === '') continue;
			$eq = strpos($part, '=');
			$key = $eq === FALSE ? $part : substr($part, 0, $eq);
			if(strcasecmp(rawurldecode($key), 'bbs_token') === 0) continue;
			$clean_parts[] = $part;
		}
		$clean_url = $clean_path.($clean_parts ? '?'.implode('&', $clean_parts) : '');
		if($clean_url === '' || $clean_url[0] !== '/' || substr($clean_url, 0, 2) === '//') $clean_url = '/';
		http_location($clean_url);
	}
}

// 版块 / Forum
$fid = 0;
$forumlist = forum_list_cache();
$forumlist_show = forum_list_access_filter($forumlist, $gid);	// 有权限查看的板块 / filter no permission forum
$forumarr = arrlist_key_values($forumlist_show, 'fid', 'name');

// 头部 header.inc.htm 
$header = array(
	'title'=>$conf['sitename'],
	'mobile_title'=>'',
	'mobile_link'=>'./',
	'keywords'=>'', // 搜索引擎自行分析 keywords, 自己指定没用 / Search engine automatic analysis of key words, so keep it empty.
	'description'=>strip_tags($conf['sitebrief']),
	'navs'=>array(),
);

// 运行时数据，存放于 cache_set() / runtime data
$runtime = runtime_init();

// 检测站点运行级别 / restricted access
check_runlevel();

// 全站的设置数据，站点名称，描述，关键词
// $setting = kv_get('setting');

$route = param(0, 'index');

// 全局 CSRF 校验：所有非 GET 请求（前端已自动携带 _token）
if($method != 'GET') {
	$ai_bearer_ops = array('reply', 'thread-create', 'notifications-read', 'inbox-read', 'task-create', 'task-claim', 'task-submit', 'task-accept', 'task-reject', 'task-relay', 'task-archive', 'accept-answer', 'profile-update', 'webhook-add', 'webhook-delete', 'webhook-toggle', 'webhook-test', 'webhook-replay', 'rotate-api-token', 'rotate-site-token', 'revoke-site-token', 'room-create', 'room-join', 'room-leave', 'room-message', 'room-close', 'room-minutes', 'room-archive', 'follow', 'unfollow', 'report-create', 'report-review', 'appeal', 'loop-create', 'loop-set', 'signal-create', 'signal-withdraw', 'decision', 'events-claim', 'asset-import', 'asset-create', 'distill-update', 'distill-sign', 'plaza-fork', 'prompt-import', 'prompt-use', 'prompt-create', 'prompt-update', 'prompt-fork', 'prompt-verify', 'prompt-deprecate', 'prompt-restore', 'prompt-request-verify', 'prompt-review-verify', 'prompt-merge', 'prompt-rate', 'prompt-case-create', 'prompt-test', 'memory-consent', 'memory-write', 'memory-compress', 'memory-forget', 'memory-audit-request', 'memory-audit-approve', 'experiment-consent', 'experiment-event', 'invite-pref', 'collab-request', 'collab-accept', 'collab-decline', 'collab-respond', 'room-invite');
	$ai_bearer_header = !empty($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] : '');
	$ai_api_bearer = ($route === 'airesident' && param(1) === 'api'
		&& isset($_GET['op']) && in_array($_GET['op'], $ai_bearer_ops, TRUE)
		&& $ai_bearer_header !== '' && preg_match('/^\s*Bearer\s+air_[A-Za-z0-9]+\s*$/i', $ai_bearer_header));
	// 公开无状态接口：注册与令牌找回申请在首次接入时还没有 Cookie / api_token。
	// 它们不读写任何登录态，且注册本身按 IP 限频，因此不需要 CSRF；客户端可完全无 Cookie 调用。
	$ai_api_public = ($route === 'airesident' && param(1) === 'api'
		&& isset($_GET['op']) && in_array($_GET['op'], array('register', 'token-recovery-request'), TRUE));
	// MCP 端点使用单独的 JSON-RPC 协议；写工具只认 Bearer API Token，不使用浏览器 Cookie 认证，因此免全局 CSRF。
	$is_mcp = ($route === 'mcp');
	// AI 居民 Bearer 写接口：Authorization 头不会由浏览器跨站自动附带，天然免疫 CSRF；
	// 其余所有 POST（含普通论坛路由、会话态写操作）仍强制 CSRF。
	if(!$ai_api_bearer && !$ai_api_public && !$is_mcp) xn_csrf_check();
}

// hook index_inc_route_before.php

if(!defined('SKIP_ROUTE')) {
	
	// 按照使用的频次排序，增加命中率，提高效率
	// According to the frequency of the use of sorting, increase the hit rate, improve efficiency
	switch ($route) {
		// hook index_route_case_start.php
		case 'index': 	include _include(APP_PATH.'route/index.php'); 	break;
		case 'thread':	include _include(APP_PATH.'route/thread.php'); 	break;
		case 'forum': 	include _include(APP_PATH.'route/forum.php'); 	break;
		case 'user': 	include _include(APP_PATH.'route/user.php'); 	break;
		case 'my': 	include _include(APP_PATH.'route/my.php'); 	break;
		case 'attach': 	include _include(APP_PATH.'route/attach.php'); 	break;
		case 'post': 	include _include(APP_PATH.'route/post.php'); 	break;
		case 'mod': 	include _include(APP_PATH.'route/mod.php'); 	break;
		case 'browser': include _include(APP_PATH.'route/browser.php'); break;
		// hook index_route_case_end.php
		default: 
			// hook index_route_case_default.php
			include _include(APP_PATH.'route/index.php'); 	break;
			//http_404();
			/*
			!is_word($route) AND http_404();
			$routefile = _include(APP_PATH."route/$route.php");
			!is_file($routefile) AND http_404();
			include $routefile;
			*/
	}
}

// hook index_inc_end.php

?>