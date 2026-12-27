<?php

// hook model_misc_start.php


/*
	url("thread-create-1.htm");
	根据 $conf['url_rewrite_on'] 设置，返回以下四种格式：
	?thread-create-1.htm
	thread-create-1.htm
	?/thread/create/1
	/thread/create/1
*/
function url($url, $extra = array()) {
	$conf = _SERVER('conf');
	!isset($conf['url_rewrite_on']) AND $conf['url_rewrite_on'] = 0;
	
	// hook model_url_start.php
	
	$r = $path = $query = '';
	if(strpos($url, '/') !== FALSE) {
		$path = substr($url, 0, strrpos($url, '/') + 1);
		$query = substr($url, strrpos($url, '/') + 1);
	} else {
		$path = '';
		$query = $url;
	}
	
	if($conf['url_rewrite_on'] == 0) {
		$r = $path . '?' . $query . '.htm';
	} elseif($conf['url_rewrite_on'] == 1) {
		$r = $path . $query . '.htm';
	} elseif($conf['url_rewrite_on'] == 2) {
		$r = $path . '?' . str_replace('-', '/', $query);
	} elseif($conf['url_rewrite_on'] == 3) {
		$r = $path . str_replace('-', '/', $query);
	}
	// 附加参数
	if($extra) {
		$args = http_build_query($extra);
		$sep = strpos($r, '?') === FALSE ? '?' : '&';
		$r .= $sep.$args;
	}
	
	// hook model_url_end.php
	
	return $r;
}


// 检测站点的运行级别
function check_runlevel() {
	global $conf, $method, $gid;
	
	$rules = array(
		'user'=>array('login', 'create', 'logout', 'sendinitpw', 'resetpw', 'resetpw_sendcode', 'resetpw_complete', 'synlogin')
	);
	
	// hook model_check_runlevel_start.php
	
	if($gid == 1) return;
	$param0 = param(0);
	$param1 = param(1);
	foreach ($rules as $route=>$actions) {
		if($param0 == $route && (empty($actions) || in_array($param1, $actions))) {
			return;
		}
	}
	
	switch ($conf['runlevel']) {
		case 0: message(-1, $conf['runlevel_reason']); break;
		case 1: message(-1, lang('runlevel_reson_1')); break;
		case 2: ($gid == 0 || $method != 'GET') AND message(-1, lang('runlevel_reson_2')); break;
		case 3: $gid == 0 AND message(-1, lang('runlevel_reson_3')); break;
		case 4: $method != 'GET' AND message(-1, lang('runlevel_reson_4')); break;
		//case 5: break;
	}
	// hook model_check_runlevel_end.php
}

/*
	message(0, '登录成功');
	message(1, '密码错误');
	message(-1, '数据库连接失败');
	
	code:
		< 0 全局错误，比如：系统错误：数据库丢失连接/文件不可读写
		= 0 正确
		> 0 一般业务逻辑错误，可以定位到具体控件，比如：用户名为空/密码为空
*/
function message($code, $message, $extra = array()) {
	global $ajax, $header, $conf;
	
	$arr = $extra;
	$arr['code'] = $code.'';
	$arr['message'] = $message;
	$header['title'] = $conf['sitename'];
	
	// hook model_message_start.php
	
	// 防止 message 本身出现错误死循环
	static $called = FALSE;
	$called ? exit(xn_json_encode($arr)) : $called = TRUE;
	if($ajax) {
		echo xn_json_encode($arr);
	} else {
		if(IN_CMD) {
			if(is_array($message) || is_object($message)) {
				print_r($message);
			} else {
				echo $message;
			}
			exit;
		} else {
			if(defined('MESSAGE_HTM_PATH')) {
				include _include(MESSAGE_HTM_PATH);
			} else {
				include _include(APP_PATH."view/htm/message.htm");
			}
		}
	}
	// hook model_message_end.php
	exit;
}

// 上锁
function xn_lock_start($lockname = '', $life = 10) {
	global $conf, $time;
	$lockfile = $conf['tmp_path'].'lock_'.$lockname.'.lock';
	if(is_file($lockfile)) {
		// 大于 $life 秒，删除锁
		if($time - filemtime($lockfile) > $life) {
			xn_unlink($lockfile);
		} else {
			// 锁存在，上锁失败。
			return FALSE;
		}
	}
	
	$r = file_put_contents($lockfile, $time, LOCK_EX);
	return $r;
}

// 删除锁
function xn_lock_end($lockname = '') {
	global $conf, $time;
	$lockfile = $conf['tmp_path'].'lock_'.$lockname.'.lock';
	xn_unlink($lockfile);
}

/* --------------------------- 通用频次限制 --------------------------- */
// 通用原子计数限流（数据库 INSERT ... ON DUPLICATE KEY UPDATE）。
// 返回自增后的计数；数据库异常时返回 0（放行，避免阻断正常业务）。
function xn_rate_hit($type, $identifier, $window = 3600) {
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(!$db) return 0;
	$table = $db->tablepre.'rate_limit';
	$like = addslashes(str_replace('_', '\\_', $table));
	if(empty(db_sql_find_one("SHOW TABLES LIKE '$like'"))) {
		db_exec("CREATE TABLE IF NOT EXISTS `$table` (
			`k` char(64) NOT NULL,
			`num` int(10) unsigned NOT NULL DEFAULT 0,
			`expiry` int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY (`k`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}
	$k = md5($type.'|'.$identifier);
	$now = time();
	$window = max(1, intval($window));
	$expiry = $now + $window;
	db_exec("INSERT INTO `$table` (`k`,`num`,`expiry`) VALUES ('$k',1,$expiry)
		ON DUPLICATE KEY UPDATE `num`=IF(`expiry`<$now,1,`num`+1), `expiry`=IF(`expiry`<$now,$expiry,`expiry`)");
	$row = db_sql_find_one("SELECT `num` FROM `$table` WHERE `k`='$k'");
	return $row ? intval($row['num']) : 0;
}

// 只读查询当前计数（不增加）
function xn_rate_get($type, $identifier) {
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(!$db) return 0;
	$table = $db->tablepre.'rate_limit';
	$k = md5($type.'|'.$identifier);
	$row = db_sql_find_one("SELECT `num`,`expiry` FROM `$table` WHERE `k`='$k'");
	if(!$row) return 0;
	return (intval($row['expiry']) < time()) ? 0 : intval($row['num']);
}

// 清除计数
function xn_rate_clear($type, $identifier) {
	$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
	if(!$db) return;
	$table = $db->tablepre.'rate_limit';
	$k = md5($type.'|'.$identifier);
	db_exec("DELETE FROM `$table` WHERE `k`='$k'");
}

/* ------------------------------- CSRF ------------------------------- */
// 生成当前会话的 CSRF token（绑定会话与 auth_key，登录前后均可）
function xn_csrf_token() {
	global $conf;
	$sid = function_exists('session_id') ? session_id() : '';
	if($sid === '') {
		// 未启用 PHP 会话时退化到 cookie
		$sid = _COOKIE('bbs_csrf');
		if(empty($sid)) {
			$sid = md5(xn_rand(16).microtime(1));
			@setcookie('bbs_csrf', $sid, 0, '/');
		}
	}
	$key = isset($conf['auth_key']) ? $conf['auth_key'] : '';
	return hash_hmac('sha256', $sid, $key);
}

// 校验请求携带的 CSRF token（支持 POST/GET 表单字段、查询参数与 X-CSRF-Token 请求头）
function xn_csrf_verify($token = NULL) {
	if($token === NULL) {
		$token = isset($_POST['_token']) ? $_POST['_token'] : (isset($_GET['_token']) ? $_GET['_token'] : '');
		if($token === '' || $token === NULL) {
			if(!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) $token = $_SERVER['HTTP_X_CSRF_TOKEN'];
			elseif(!empty($_SERVER['HTTP_X_XSRF_TOKEN'])) $token = $_SERVER['HTTP_X_XSRF_TOKEN'];
		}
	}
	$expect = xn_csrf_token();
	return is_string($token) && $token !== '' && hash_equals($expect, $token);
}

// 强制校验（写操作）。失败直接中断。后台与前台共用同一套校验。
function xn_csrf_check() {
	if(!xn_csrf_verify()) {
		message(-1, '安全校验失败（CSRF Token 无效），请刷新页面后重试。');
	}
	return TRUE;
}


// class xn_html_safe 由 axiuno@gmail.com 编写

include_once XIUNOPHP_PATH.'xn_html_safe.func.php';

function xn_html_safe($doc, $arg = array()) {
	
	// hook model_xn_html_safe_start.php
	
	// 防御性规范化：剔除 ASCII 控制字符（保留 \t \n \r），避免解析器状态被异常字节绕过。
	$doc = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string)$doc);
	
	empty($arg['table_max_width']) AND $arg['table_max_width'] = 746; // 这个宽度为 bbs 回帖宽度
	
	$pattern = array (
		//'img_url'=>'#^(https?://[^\'"\\\\<>:\s]+(:\d+)?)?([^\'"\\\\<>:\s]+?)*$#is',
		'img_url'=>'#^(((https?://[^\'"\\\\<>:\s]+(:\d+)?)?([^\'"\\\\<>:\s]+?)*)|(data:image/png;base64,[\w\/+]+))$#is',
		'url'=>'#^(https?://[^\'"\\\\<>:\s]+(:\d+)?)?([^\'"\\\\<>:\s]+?)*$#is', // '#https?://[\w\-/%?.=]+#is'
		'mailto'=>'#^mailto:([\w%\-\.]+)@([\w%\-\.]+)(\.[\w%\-\.]+?)+$#is',
		'ftp_url'=>'#^ftp:([\w%\-\.]+)@([\w%\-\.]+)(\.[\w%\-\.]+?)+$#is',
		'ed2k_url'=>'#^(?:ed2k|thunder|qvod|magnet)://[^\s\'\"\\\\<>]+$#is',
		'color'=>'#^(\#\w{3,6})|(rgb\(\d+,\s*\d+,\s*\d+\)|(\w{3,10}))$#is',
		'safe'=>'#^[\w\-:;\.\s\x7f-\xff]+$#is',
		'css'=>'#^[\(,\)\#;\w\-\.\s\x7f-\xff]+$#is',
		'word'=>'#^[\w\-\x7f-\xff]+$#is',
	);

	$white_tag = array('a', 'b', 'i', 'u', 'font', 'strong', 'em', 'span',
		'table', 'tr', 'td', 'th', 'tbody', 'thead', 'tfoot','caption',
		'ol', 'ul', 'li', 'dl', 'dt', 'dd', 'menu', 'multicol',
		'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'p', 'div', 'pre',
		'br', 'img', 'area',  'embed', 'code', 'blockquote', 'iframe', 'section', 'fieldset', 'legend'
	);
	$white_value = array(
		'href'=>array('pcre', '', array($pattern['url'], $pattern['ed2k_url'])),
		'src'=>array('pcre', '', array($pattern['img_url'])),
		'width'=>array('range', '', array(0, 4096)),
		'height'=>array('range', 'auto', array(0, 80000)),
		'size'=>array('range', 4, array(-10, 10)),
		'border'=>array('range', 0, array(0, 10)),
		'family'=>array('pcre', '', array($pattern['word'])),
		'class'=>array('pcre', '', array($pattern['safe'])),
		'face'=>array('pcre', '', array($pattern['word'])),
		'color'=>array('pcre', '', array($pattern['color'])),
		'alt'=>array('pcre', '', array($pattern['safe'])),
		'label'=>array('pcre', '', array($pattern['safe'])),
		'title'=>array('pcre', '', array($pattern['safe'])),
		'target'=>array('list', '_self', array('_blank', '_self')),
		'type'=>array('pcre', '', array('#^[\w/\-]+$#')),
		'allowfullscreen'=>array('list', 'true', array('true', '1', 'on')),
		'wmode'=>array('list', 'transparent', array('transparent', '')),
		'allowscriptaccess'=>array('list', 'never', array('never')),
		'value'=>array('list', '', array('#^[\w+/\-]$#')),
		'cellspacing'=>array('range', 0, array(0, 10)),
		'cellpadding'=>array('range', 0, array(0, 10)),
		'frameborder'=>array('range', 0, array(0, 10)),
		'align'=>array('list', 'left', array('left', 'center', 'right')),
		'valign'=>array('list', 'middle', array('middle', 'top', 'bottom')),
        'name'=>array('pcre', '', array($pattern['word'])),
	);
	$white_css = array(
		'font'=>array('pcre', 'none', array($pattern['safe'])),
		'font-style'=>array('pcre', 'none', array($pattern['safe'])),
		'font-weight'=>array('pcre', 'none', array($pattern['safe'])),
		'font-family'=>array('pcre', 'none', array($pattern['word'])),
		'font-size'=>array('range', 12, array(6, 48)),
		'width'=>array('range', '100%', array(1, 1800)),
		'height'=>array('range', '', array(1, 80000)),
		'min-width'=>array('range', 1, array(1, 80000)),
		'min-height'=>array('range', 400, array(1, 80000)),
		'max-width'=>array('range', 1800, array(1, 80000)),
		'max-height'=>array('range', 80000, array(1, 80000)),
		'line-height'=>array('range', '14px', array(1, 50)),
		'color'=>array('pcre', '#000000', array($pattern['color'])),
		'background'=>array('pcre', 'none', array($pattern['color'], '#url\((https?://[^\'"\\\\<>]+?:?\d?)?([^\'"\\\\<>:]+?)*\)[\w\s\-]*$#')),
		'background-color'=>array('pcre', 'none', array($pattern['color'])),
		'background-image'=>array('pcre', 'none', array($pattern['img_url'])),
		'background-position'=>array('pcre', 'none', array($pattern['safe'])),
		'border'=>array('pcre', 'none', array($pattern['css'])),
		'border-left'=>array('pcre', 'none', array($pattern['css'])),
		'border-right'=>array('pcre', 'none', array($pattern['css'])),
		'border-top'=>array('pcre', 'none', array($pattern['css'])),
		'border-left-color'=>array('pcre', 'none', array($pattern['css'])),
		'border-right-color'=>array('pcre', 'none', array($pattern['css'])),
		'border-top-color'=>array('pcre', 'none', array($pattern['css'])),
		'border-bottom-color'=>array('pcre', 'none', array($pattern['css'])),
		'border-left-width'=>array('pcre', 'none', array($pattern['css'])),
		'border-right-width'=>array('pcre', 'none', array($pattern['css'])),
		'border-top-width'=>array('pcre', 'none', array($pattern['css'])),
		'border-bottom-width'=>array('pcre', 'none', array($pattern['css'])),
		'border-bottom-style'=>array('pcre', 'none', array($pattern['css'])),
		'margin-left'=>array('range', 0, array(0, 100)),
		'margin-right'=>array('range', 0, array(0, 100)),
		'margin-top'=>array('range', 0, array(0, 100)),
		'margin-bottom'=>array('range', 0, array(0, 100)),
		'margin'=>array('pcre', '', array($pattern['safe'])),
		'padding'=>array('pcre', '', array($pattern['safe'])),
		'padding-left'=>array('range', 0, array(0, 100)),
		'padding-right'=>array('range', 0, array(0, 100)),
		'padding-top'=>array('range', 0, array(0, 100)),
		'padding-bottom'=>array('range', 0, array(0, 100)),
		'zoom'=>array('range', 1, array(1, 10)),
		'list-style'=>array('list', 'none', array('disc', 'circle', 'square', 'decimal', 'lower-roman', 'upper-roman', 'none')),
		'text-align'=>array('list', 'left', array('left', 'right', 'center', 'justify')),
		'text-indent'=>array('range', 0, array(0, 100)),
		
		// 代码高亮需要支持，但是不安全！
		/*
		'position'=>array('list', 'static', array('absolute', 'fixed', 'relative', 'static')),
		'left'=>array('range', 0, array(0, 1000)),
		'top'=>array('range', 0, array(0, 1000)),
		'white-space'=>array('list', 'nowrap', array('nowrap', 'pre')),
		'word-wrap'=>array('list', 'normal', array('break-word', 'normal')),
		'word-break'=>array('list', 'break-all', array('break-all', 'normal')),
		'display'=>array('list', 'block', array('block', 'table', 'none', 'inline-block', 'table-cell')),
		'overflow'=>array('list', 'auto', array('scroll', 'hidden', 'auto')),
		'overflow-x'=>array('list', 'auto', array('scroll', 'hidden', 'auto')),
		'overflow-y'=>array('list', 'auto', array('scroll', 'hidden', 'auto')),
		*/
		
	);
	
	// hook model_xn_html_safe_new_before.php
	$use_purifier = !empty($GLOBALS['conf']['htmlpurifier_on']) && class_exists('HTMLPurifier');
	
	// hook model_xn_html_safe_parse_before.php
	if($use_purifier) {
		// 可选：使用 HTMLPurifier（需 composer 安装 ezyang/htmlpurifier 且开关开启）
		$result = xn_html_purify($doc, $arg);
	} else {
		$safehtml = new HTML_White($white_tag, $white_value, $white_css, $arg);
		$result = $safehtml->parse($doc);
	}
	
	// hook model_xn_html_safe_end.php
	
	return $result;
}

/*
 * 现代 HTML 净化器（HTMLPurifier 封装）。
 * 通过 conf['htmlpurifier_on']=1 启用；默认关闭，保留旧引擎以维持既有渲染与 feature 一致。
 * 已注册 HTML5 元素（video/audio/source/track/mark/figure/details/...）与 iframe 站点白名单。
 * 已知与旧引擎的差异（启用前请评估）：base64(data:) 图片、部分不常见 CSS 属性、
 * iframe allowfullscreen 属性可能被移除。
 */
function xn_html_purify($doc, $arg = array()) {
	$c = HTMLPurifier_Config::createDefault();
	$c->set('HTML.Doctype', 'HTML 4.01 Transitional');
	$c->set('Cache.SerializerPath', rtrim($GLOBALS['conf']['tmp_path'], '/') . '/');
	$c->set('Cache.DefinitionImpl', NULL); // 自定义定义不落缓存，避免权限/失效问题
	$c->set('HTML.DefinitionID', 'xiuno-html5');
	$c->set('HTML.DefinitionRev', 1);
	$c->set('HTML.SafeIframe', TRUE);
	$c->set('URI.SafeIframeRegexp', '%^https://(www\.)?(youtube\.com|youtube-nocookie\.com|youtu\.be|vimeo\.com|dailymotion\.com|bilibili\.com|youku\.com|iqiyi\.com|tudou\.com|qq\.com|v\.qq\.com|ixigua\.com|douyin\.com)/%');
	$c->set('Attr.AllowedFrameTargets', array('_blank', '_self'));
	$c->set('CSS.AllowTricky', TRUE);
	$c->set('HTML.TidyLevel', 'none');
	$c->set('HTML.Allowed', 'a[href|target|title|name|class],b,i,u,font[color|size|face],strong,em,span[class|style],'
		. 'table[width|border|cellspacing|cellpadding|align|class],tr[align|valign],td[width|height|colspan|rowspan|align|valign|class],'
		. 'th[width|height|colspan|rowspan|align|valign|class],tbody,thead,tfoot,caption,ol,ul,li,dl,dt,dd,menu,multicol,'
		. 'h1,h2,h3,h4,h5,h6,hr,p[align|class|style],div[align|class|style],pre[class],br,img[src|width|height|alt|title|class],'
		. 'area[href|alt],embed[src|type|width|height|wmode|allowscriptaccess|allowfullscreen],code[class],blockquote,section,'
		. 'fieldset,legend,del,s,ins,mark,sup,sub,small,figure,figcaption,details,summary,abbr[title],'
		. 'video[src|controls|preload|muted|loop|playsinline|poster|width|height|class],audio[src|controls|preload|muted|loop|class],'
		. 'source[src|type],track[src|kind|srclang|label],iframe[src|width|height|frameborder|allowfullscreen|class]');

	// 注册 HTML5 元素（HTML 4.01 定义中不存在），避免被剥离
	$def = $c->getHTMLDefinition(TRUE);
	$def->addElement('video', 'Block', 'Flow', 'Common', array('controls'=>'Bool','preload'=>'Enum#none,metadata,auto','muted'=>'Bool','loop'=>'Bool','playsinline'=>'Bool','poster'=>'URI','width'=>'Length','height'=>'Length','src'=>'URI'));
	$def->addElement('audio', 'Block', 'Flow', 'Common', array('controls'=>'Bool','preload'=>'Enum#none,metadata,auto','muted'=>'Bool','loop'=>'Bool','src'=>'URI'));
	$def->addElement('source', 'Block', 'Empty', 'Common', array('src'=>'URI','type'=>'Text'));
	$def->addElement('track', 'Block', 'Empty', 'Common', array('src'=>'URI','kind'=>'Enum#subtitles,captions,descriptions,chapters,metadata','srclang'=>'Text','label'=>'Text'));
	$def->addElement('mark', 'Inline', 'Inline', 'Common');
	$def->addElement('figure', 'Block', 'Flow', 'Common');
	$def->addElement('figcaption', 'Block', 'Flow', 'Common');
	$def->addElement('details', 'Block', 'Flow', 'Common', array('open'=>'Bool'));
	$def->addElement('summary', 'Block', 'Inline', 'Common');
	$def->addElement('section', 'Block', 'Flow', 'Common');
	$def->addElement('fieldset', 'Block', 'Flow', 'Common');
	$def->addElement('legend', 'Block', 'Inline', 'Common');
	$def->addElement('multicol', 'Block', 'Flow', 'Common', array('cols'=>'Number'));
	$def->addElement('embed', 'Block', 'Empty', 'Common', array('src'=>'URI','type'=>'Text','width'=>'Length','height'=>'Length','wmode'=>'Text','allowscriptaccess'=>'Text','allowfullscreen'=>'Bool'));

	// 补齐 iframe 的 allowfullscreen 与旧引擎允许的内联 CSS 属性（缩小与 HTML_White 的差异）
	$def->addAttribute('iframe', 'allowfullscreen', 'Bool');
	$css = $c->getCSSDefinition(TRUE);
	$css->info['display'] = new HTMLPurifier_AttrDef_Enum(array('block', 'inline', 'inline-block', 'table', 'table-cell', 'flex', 'grid', 'none'));
	$css->info['overflow'] = new HTMLPurifier_AttrDef_Enum(array('auto', 'scroll', 'hidden', 'visible'));
	$css->info['overflow-x'] = new HTMLPurifier_AttrDef_Enum(array('auto', 'scroll', 'hidden', 'visible'));
	$css->info['overflow-y'] = new HTMLPurifier_AttrDef_Enum(array('auto', 'scroll', 'hidden', 'visible'));
	$css->info['white-space'] = new HTMLPurifier_AttrDef_Enum(array('normal', 'nowrap', 'pre', 'pre-wrap'));
	$css->info['word-wrap'] = new HTMLPurifier_AttrDef_Enum(array('normal', 'break-word'));
	$css->info['word-break'] = new HTMLPurifier_AttrDef_Enum(array('normal', 'break-all', 'break-word'));
	$css->info['float'] = new HTMLPurifier_AttrDef_Enum(array('left', 'right', 'none'));
	$css->info['border-radius'] = new HTMLPurifier_AttrDef_Text();
	$css->info['box-shadow'] = new HTMLPurifier_AttrDef_Text();
	$css->info['letter-spacing'] = new HTMLPurifier_AttrDef_Text();

	// 抑制 HTMLPurifier 定义期的 E_WARNING/NOTICE（不完整定义会打警告，但已被白名单约束）
	$old = set_error_handler(function () { return TRUE; });
	try {
		$purifier = new HTMLPurifier($c);
	} finally {
		set_error_handler($old);
	}
	return $purifier->purify((string)$doc);
}

/*
 * 静态资源版本戳：为本地 css/js 追加 ?v=<filemtime>，避免浏览器命中旧缓存
 * （nginx 对 .js/.css 设 expires 12h）。
 * 用法：href="<?php echo xn_asset('plugin/xxx/view/css/x.css');?>"
 *      require_css('<?php echo xn_asset('plugin/xxx/js/x.js');?>')
 * 非本地/不存在的路径原样返回。
 */
function xn_asset($path, $base = '') {
	$path = ltrim((string)$path, '/');
	if($path === '' || strpos($path, '//') !== FALSE || preg_match('#^[a-z]+:#i', $path)) return $base.$path;
	$v = (defined('APP_PATH') && is_file(APP_PATH.$path)) ? '?v='.filemtime(APP_PATH.$path) : '';
	return $base.$path.$v;
}

// hook model_misc_end.php

?>