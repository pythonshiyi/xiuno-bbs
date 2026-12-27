<?php
/*
 * Xiuno BBS 系统定时任务（CLI）
 *
 * 将原「访问 footer 触发的 cron_run()」迁移到系统 cron 执行，避免依赖流量、时序可控。
 * 幂等：内部依赖 runtime 时间戳 + cache 锁，重复执行不会重复跑任务。
 *
 * cron（root，每 5 分钟，以 www 身份运行，保证 tmp 属主一致）：
 *   每 5 分钟执行：
 *   runuser -u www -- /usr/bin/php /path/to/xiuno-bbs/tools/cron.php
 *   （日志可重定向到 /path/to/backup/log/cron_web.log）
 */

if(PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

define('DEBUG', 0);
define('APP_PATH', dirname(__DIR__) . '/');
define('ADMIN_PATH', APP_PATH . 'admin/');
define('XIUNOPHP_PATH', APP_PATH . 'xiunophp/');

$conf = (@include APP_PATH . 'conf/conf.php') OR exit("conf/conf.php 缺失\n");
foreach(array('log_path', 'tmp_path', 'upload_path') as $k) {
	if(!empty($conf[$k]) && substr($conf[$k], 0, 2) === './') $conf[$k] = APP_PATH . substr($conf[$k], 2);
}
$conf['version'] = '4.0.7';
$_SERVER['conf'] = $conf;

include XIUNOPHP_PATH . 'xiunophp.min.php';
include APP_PATH . 'model/plugin.func.php';
include _include(APP_PATH . 'model.inc.php');
if(is_file(ADMIN_PATH . 'admin.func.php')) include_once ADMIN_PATH . 'admin.func.php';

// 请求上下文（cron_run 依赖 $time/$forumlist/$runtime）
$lang = include _include(APP_PATH . "lang/" . $conf['lang'] . "/bbs.php");
$_SERVER['lang'] = $lang;
$time = time();
$_SERVER['time'] = $time;
isset($_SERVER['ip']) OR $_SERVER['ip'] = '127.0.0.1';
$forumlist = forum_list_cache();
$grouplist = group_list_cache();
$runtime = runtime_init();

$t0 = microtime(1);
echo '[' . date('Y-m-d H:i:s') . '] cron_run 开始' . PHP_EOL;
cron_run();
echo '[' . date('Y-m-d H:i:s') . '] cron_run 结束，用时 ' . round(microtime(1) - $t0, 3) . 's' . PHP_EOL;

// AI 异步任务队列（兜底处理；独立 worker cron 每分钟更及时）
if(function_exists('my_ai_job_run_batch')) {
	$t1 = microtime(1);
	$jobs = my_ai_job_run_batch(2);
	foreach((array)$jobs as $jr) {
		if(!empty($jr['ok'])) echo '[' . date('Y-m-d H:i:s') . '] ai job #' . intval($jr['id']) . ' done (' . $jr['kind'] . ')' . PHP_EOL;
		else echo '[' . date('Y-m-d H:i:s') . '] ai job #' . intval($jr['id']) . ' failed: ' . $jr['error'] . PHP_EOL;
	}
	if($jobs) echo '[' . date('Y-m-d H:i:s') . '] ai worker 用时 ' . round(microtime(1) - $t1, 3) . 's' . PHP_EOL;
}

// 社区自动化运营（v2.4）：过期任务关闭 / 待验收提醒 / 周报事件 / 每周共创任务
if(function_exists('my_ai_engagement_automation_run')) {
	$t2 = microtime(1);
	$auto = my_ai_engagement_automation_run();
	$as = isset($auto['summary']) ? $auto['summary'] : array();
	echo '[' . date('Y-m-d H:i:s') . '] automation done: expired=' . intval($as['expired'] ?? 0)
		. ' reminders=' . intval($as['reminders'] ?? 0)
		. ' auto_accepted=' . intval($as['auto_accepted'] ?? 0)
		. ' room_reminders=' . intval($as['room_reminders'] ?? 0)
		. ' rooms_closed=' . intval($as['rooms_closed'] ?? 0)
		. ' rooms_expired=' . intval($as['rooms_expired'] ?? 0)
		. ' room_digests=' . intval($as['room_digests'] ?? 0)
		. ' webhook_retries=' . intval($as['webhook_retries'] ?? 0)
		. ' webhook_dead=' . intval($as['webhook_dead'] ?? 0)
		. ' seeded_rooms=' . intval($as['seeded_rooms'] ?? 0)
		. ' weekly_reports=' . intval($as['weekly_reports'] ?? 0)
		. ' weekly_task=' . (!empty($as['weekly_task']) ? '#'.intval($as['weekly_task']['id']) : '-')
		. ' (' . round(microtime(1) - $t2, 3) . 's)' . PHP_EOL;
}
