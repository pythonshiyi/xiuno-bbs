<?php
/*
 * Xiuno BBS 健康检查 + 故障邮件告警（CLI，cron 每 5 分钟）
 *
 * 检查项：HTTPS 首页/DB 路由、MySQL、Redis、磁盘、tmp 可写
 * 告警项：状态由 OK→FAIL 时立即邮件；持续 FAIL 每 30 分钟复提醒一次
 * 状态文件：默认 tmp/health.state（可用环境变量 XIUNO_HEALTH_STATE 覆盖）
 *
 * 用法：php tools/healthcheck.php
 */

define('APP_PATH', dirname(__DIR__) . '/');
define('XIUNOPHP_PATH', APP_PATH . 'xiunophp/');
define('DEBUG', 0);

$conf = include APP_PATH . 'conf/conf.php';
foreach(array('tmp_path', 'log_path') as $__k) {
	if(!empty($conf[$__k]) && substr($conf[$__k], 0, 2) === './') $conf[$__k] = APP_PATH . substr($conf[$__k], 2);
}
$statefile = getenv('XIUNO_HEALTH_STATE') ?: (rtrim($conf['tmp_path'], '/') . '/health.state');
$host = isset($conf['sitename']) ? $conf['sitename'] : 'Xiuno BBS';
$site_url = rtrim((string)(getenv('HEALTHCHECK_URL') ?: (isset($conf['site_url']) ? $conf['site_url'] : '')), '/');
$site = $site_url !== '' ? parse_url($site_url, PHP_URL_HOST) : '';

$fails = array();
function fail(&$fails, $msg) { $fails[] = $msg; }

// 手工测试告警邮件：php tools/healthcheck.php --test-mail
if(isset($argv[1]) && $argv[1] === '--test-mail') {
	send_alert($host, $conf, array('这是一封健康检查告警测试邮件（可忽略）。'));
	exit(0);
}

// ---------- 1. HTTPS 可用性 ----------
function http_code($url, $resolve = '') {
	$ch = curl_init($url);
	$opts = array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER => false,
		CURLOPT_NOBODY => false,
		CURLOPT_TIMEOUT => 15,
		CURLOPT_CONNECTTIMEOUT => 8,
		CURLOPT_SSL_VERIFYPEER => false,
		CURLOPT_SSL_VERIFYHOST => 0,
		CURLOPT_FOLLOWLOCATION => false,
	);
	if($resolve !== '') $opts[CURLOPT_RESOLVE] = array($resolve);
	curl_setopt_array($ch, $opts);
	curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err = curl_error($ch);
	return $err ? 0 : $code;
}
// 可选：通过环境变量 HEALTHCHECK_RESOLVE_IP=127.0.0.1 将站点域名解析到本机
$resolve = '';
$resolve_ip = getenv('HEALTHCHECK_RESOLVE_IP');
if($site !== '' && $resolve_ip) $resolve = $site . ':443:' . $resolve_ip;
if($site_url !== '') {
	$c1 = http_code($site_url . '/', $resolve);
	if($c1 !== 200) fail($fails, "HTTPS 首页返回 $c1（期望 200）");
	$c2 = http_code($site_url . '/?sitemap.htm', $resolve);
	if($c2 !== 200) fail($fails, "DB 路由 ?sitemap.htm 返回 $c2（期望 200）");
} else {
	echo "提示：未配置 site_url / HEALTHCHECK_URL，跳过 HTTP 可用性检查\n";
}

// ---------- 2. MySQL ----------
try {
	$d = $conf['db']['pdo_mysql']['master'];
	$dsn = "mysql:host={$d['host']};port=3306;dbname={$d['name']};charset=utf8mb4";
	$pdo = new PDO($dsn, $d['user'], $d['password'], array(PDO::ATTR_TIMEOUT => 5, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
	$pdo->query('SELECT 1');
	$n = $pdo->query("SELECT COUNT(*) FROM `{$d['tablepre']}user`")->fetchColumn();
	if($n === false) fail($fails, 'MySQL 查询异常');
	// AI 异步队列积压检查（存在且超过 10 分钟未处理）
	try {
		$jobtbl = $d['tablepre'].'my_ai_job';
		$exists = $pdo->query("SHOW TABLES LIKE ".$pdo->quote($jobtbl))->fetchColumn();
		if($exists) {
			$stuck = intval($pdo->query("SELECT COUNT(*) FROM `{$jobtbl}` WHERE status IN (0,1) AND create_date < ".(time()-600))->fetchColumn());
			if($stuck > 0) fail($fails, "AI 异步任务积压 {$stuck} 个（>10 分钟未处理，请检查 worker/cron）");
		}
	} catch (Throwable $e) {}
} catch (Throwable $e) {
	fail($fails, 'MySQL 连接失败：' . $e->getMessage());
}

// ---------- 3. Redis ----------
if(isset($conf['cache']['type']) && $conf['cache']['type'] === 'redis' && class_exists('Redis')) {
	try {
		$r = new Redis();
		$rc = $conf['cache']['redis'];
		$r->connect($rc['host'], intval($rc['port']), 3.0);
		$r->setOption(Redis::OPT_READ_TIMEOUT, 3.0);
		if($r->ping() !== '+PONG' && $r->ping() !== true) fail($fails, 'Redis PING 失败');
		$mem = $r->info('memory');
		if(is_array($mem) && isset($mem['used_memory'])) {
			$used = intval($mem['used_memory']);
			$max = isset($mem['maxmemory']) ? intval($mem['maxmemory']) : 0;
			if($max > 0 && $used > $max * 0.85) fail($fails, 'Redis 内存使用率 >85%（'.round($used*100/$max,1).'%）');
			elseif($max == 0 && $used > 512 * 1024 * 1024) fail($fails, 'Redis 内存占用过高：'.round($used/1048576,1).'MB');
		}
		$r->close();
	} catch (Throwable $e) {
		fail($fails, 'Redis 连接失败：' . $e->getMessage());
	}
}

// ---------- 4. 磁盘 ----------
$total = @disk_total_space('/');
$free = @disk_free_space('/');
if($total && $free) {
	$used_pct = (1 - $free / $total) * 100;
	if($used_pct > 90) fail($fails, sprintf('磁盘使用率 %.1f%%（>90%%）', $used_pct));
}

// ---------- 5. tmp 可写 ----------
$tmp = $conf['tmp_path'];
if(!is_dir($tmp) || !is_writable($tmp)) fail($fails, "tmp 目录不可写：$tmp");

// ---------- 结果处理 ----------
$ok = empty($fails);
$prev = is_file($statefile) ? trim((string)@file_get_contents($statefile)) : 'OK';
$parts = explode('|', $prev);
$prev_status = isset($parts[0]) ? $parts[0] : 'OK';
$prev_count = isset($parts[1]) ? intval($parts[1]) : 0;

$line = date('Y-m-d H:i:s') . ' ' . ($ok ? 'OK' : 'FAIL') . ($ok ? '' : ' :: ' . implode(' ; ', $fails));
echo $line . PHP_EOL;

if($ok) {
	@file_put_contents($statefile, 'OK|0');
	exit(0);
}

// 失败：OK→FAIL 立即告警；持续失败每 6 次（约 30 分钟）复提醒
$should_alert = ($prev_status !== 'FAIL') || ($prev_count % 6 === 0);
@file_put_contents($statefile, 'FAIL|' . ($prev_status === 'FAIL' ? $prev_count + 1 : 1));

if($should_alert) {
	send_alert($host, $conf, $fails);
}
exit(1);

// ---------- 发送告警邮件 ----------
function send_alert($host, $conf, $fails) {
	$autoload = APP_PATH . 'vendor/autoload.php';
	$smtpfile = APP_PATH . 'conf/smtp.conf.php';
	if(!is_file($autoload) || !is_file($smtpfile)) {
		echo "告警邮件跳过：缺少 autoload 或 smtp 配置" . PHP_EOL;
		return;
	}
	require_once $autoload;
	$smtplist = include $smtpfile;
	$smtp = is_array($smtplist) && isset($smtplist[0]) ? $smtplist[0] : $smtplist;
	if(!is_array($smtp) || empty($smtp['email'])) {
		echo "告警邮件跳过：smtp 配置无效" . PHP_EOL;
		return;
	}

	$body = '<h3>' . htmlspecialchars($host, ENT_QUOTES) . ' 健康检查告警</h3><p>时间：' . date('Y-m-d H:i:s') . '</p><ul>';
	foreach($fails as $f) $body .= '<li>' . htmlspecialchars($f, ENT_QUOTES) . '</li>';
	$body .= '</ul><p>请尽快登录服务器排查。</p>';

	try {
		$mail = new PHPMailer\PHPMailer\PHPMailer(true);
		$mail->isSMTP();
		$mail->CharSet = 'UTF-8';
		$mail->Encoding = 'base64';
		$mail->Timeout = 8;
		$mail->Host = preg_replace('#^(ssl|tls)://#i', '', $smtp['host']);
		$mail->Port = intval($smtp['port']);
		$mail->SMTPAuth = true;
		$mail->Username = $smtp['user'];
		$mail->Password = $smtp['pass'];
		if(stripos($smtp['host'], 'ssl://') === 0) $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
		elseif(stripos($smtp['host'], 'tls://') === 0) $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
		elseif(intval($smtp['port']) === 465) $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
		$mail->setFrom($smtp['email'], $host);
		$mail->addAddress($smtp['email']);
		$mail->isHTML(true);
		$mail->Subject = '[' . $host . '] 健康检查告警';
		$mail->msgHTML($body);
		$mail->send();
		echo "告警邮件已发送至 {$smtp['email']}" . PHP_EOL;
	} catch (Throwable $e) {
		echo "告警邮件发送失败：" . $e->getMessage() . PHP_EOL;
	}
}
