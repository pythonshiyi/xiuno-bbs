<?php
/*
 * Copyright (C) xiuno.com
 */

// 0: Production mode; 1: Developer mode; 2: Plugin developement mode;
// 0: 线上模式; 1: 调试模式; 2: 插件开发模式;
!defined('DEBUG') AND define('DEBUG', 0);
define('APP_PATH', dirname(__FILE__).'/'); // __DIR__
!defined('ADMIN_PATH') AND define('ADMIN_PATH', APP_PATH.'admin/');
!defined('XIUNOPHP_PATH') AND define('XIUNOPHP_PATH', APP_PATH.'xiunophp/');

// !ini_get('zlib.output_compression') AND ob_start('ob_gzhandler');

//ob_start('ob_gzhandler');
$conf = (@include APP_PATH.'conf/conf.php') OR exit('<script>window.location="install/"</script>');

// 兼容 4.0.3 的配置文件	
!isset($conf['user_create_on']) AND $conf['user_create_on'] = 1;
!isset($conf['logo_mobile_url']) AND $conf['logo_mobile_url'] = 'view/img/logo.png';
!isset($conf['logo_pc_url']) AND $conf['logo_pc_url'] = 'view/img/logo.png';
!isset($conf['logo_water_url']) AND $conf['logo_water_url'] = 'view/img/water-small.png';
!isset($conf['update_views_delay']) AND $conf['update_views_delay'] = 1; // 兼容旧配置：默认启用浏览量延迟落库
$conf['version'] = '4.0.7';		// 定义版本号！避免手工修改 conf/conf.php

// 兼容 nginx 内部 rewrite 的稳定地址（如 /prompts/5.md -> /index.php?prompts-5.htm&format=md）
if(!empty($_SERVER['QUERY_STRING']) && isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '?') === FALSE) {
	$_SERVER['REQUEST_URI'] = '/?'.$_SERVER['QUERY_STRING'];
}

// 转换为绝对路径，防止被包含时出错。
substr($conf['log_path'], 0, 2) == './' AND $conf['log_path'] = APP_PATH.$conf['log_path']; 
substr($conf['tmp_path'], 0, 2) == './' AND $conf['tmp_path'] = APP_PATH.$conf['tmp_path']; 
substr($conf['upload_path'], 0, 2) == './' AND $conf['upload_path'] = APP_PATH.$conf['upload_path']; 

$_SERVER['conf'] = $conf;

// Composer 自动加载（PHP 依赖：PHPMailer、Sentry 等）。不存在时回退到手工 include，保证兼容。
is_file(APP_PATH.'vendor/autoload.php') AND include APP_PATH.'vendor/autoload.php';

// Sentry 错误追踪（可选）：配置 conf['sentry_dsn'] 或环境变量 SENTRY_DSN 后自动启用。
// 未配置时完全惰性，不影响站点。
$sentry_dsn = getenv('SENTRY_DSN');
empty($sentry_dsn) AND !empty($conf['sentry_dsn']) AND $sentry_dsn = $conf['sentry_dsn'];
if($sentry_dsn && function_exists('Sentry\\init')) {
	try {
		Sentry\init(array(
			'dsn' => $sentry_dsn,
			'environment' => DEBUG ? 'development' : 'production',
			'release' => 'xiuno-'.(isset($conf['version']) ? $conf['version'] : '4.0.7'),
			'traces_sample_rate' => 0.05,
		));
	} catch (Throwable $e) {
		// 追踪初始化失败不应影响站点
	}
}

if(DEBUG > 1) {
	include XIUNOPHP_PATH.'xiunophp.php';
} else {
	include XIUNOPHP_PATH.'xiunophp.min.php';
}

// 测试数据库连接 / try to connect database
//db_connect() OR exit($errstr);

include APP_PATH.'model/plugin.func.php';
include _include(APP_PATH.'model.inc.php');
include _include(APP_PATH.'index.inc.php');

?>
