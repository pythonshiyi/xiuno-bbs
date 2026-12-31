<?php
/*
 * Xiuno BBS AI 异步任务 Worker（CLI）
 * 用法：
 *   php tools/ai_worker.php            # 处理一批（默认 worker_batch）
 *   php tools/ai_worker.php --limit=3  # 本次最多处理 3 个
 *   php tools/ai_worker.php --loop     # 常驻轮询（每 2 秒）
 * 建议 cron（root，每分钟，flock 防重入）：
 *   flock -xn /tmp/xiuno_ai_worker.lock runuser -u www -- /usr/bin/php /path/to/xiuno-bbs/tools/ai_worker.php --limit=3
 */
if(PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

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

$lang = include _include(APP_PATH . "lang/" . $conf['lang'] . "/bbs.php");
$_SERVER['lang'] = $lang;
$time = time();
$_SERVER['time'] = $time;
isset($_SERVER['ip']) OR $_SERVER['ip'] = '127.0.0.1';
$forumlist = forum_list_cache();
$grouplist = group_list_cache();
$runtime = runtime_init();

$limit = 0;
$loop = FALSE;
foreach((array)$argv as $a) {
	if(strpos($a, '--limit=') === 0) $limit = max(1, intval(substr($a, 8)));
	if($a === '--loop') $loop = TRUE;
}

if(!function_exists('my_ai_job_run_batch')) {
	echo "my_ai_queue 未启用或未加载\n";
	exit(1);
}

function ai_worker_log($msg) { echo '['.date('Y-m-d H:i:s').'] '.$msg."\n"; }

if($loop) {
	ai_worker_log('worker loop started');
	while(TRUE) {
		$res = my_ai_job_run_batch($limit > 0 ? $limit : 1);
		if(!$res) { sleep(2); continue; }
		foreach($res as $r) {
			if(!empty($r['ok'])) ai_worker_log('done #'.intval($r['id']).' '.$r['kind']);
			else ai_worker_log('fail #'.intval($r['id']).' '.$r['kind'].' '.$r['error']);
		}
	}
} else {
	$res = my_ai_job_run_batch($limit);
	if(!$res) { echo "无待处理任务\n"; }
	foreach((array)$res as $r) {
		if(!empty($r['ok'])) echo 'done #'.intval($r['id']).' '.$r['kind']."\n";
		else echo 'fail #'.intval($r['id']).' '.$r['kind'].' '.$r['error']."\n";
	}
	$gc = my_ai_job_gc();
	if($gc) echo "gc $gc old jobs\n";
}
