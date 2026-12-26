<?php
/*
 * Xiuno BBS 核心数据库升级（幂等，可重复执行）
 * 用法：runuser -u www -- php tools/db_upgrade.php
 */
if(PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
define('APP_PATH', dirname(__DIR__) . '/');
$conf = include APP_PATH . 'conf/conf.php';
$d = $conf['db']['pdo_mysql']['master'];
$host = $d['host'];
$port = 3306;
if(strpos($host, ':') !== FALSE) {
	list($host, $port) = explode(':', $host, 2);
}
try {
	$pdo = new PDO("mysql:host={$host};port={$port};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['password'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
} catch(Throwable $e) {
	fwrite(STDERR, "DB connect failed: ".$e->getMessage()."\n");
	exit(1);
}
$tp = $d['tablepre'];

// ---------- 1. 字段升级 ----------
$userfull = $tp.'user';
try {
	$col = $pdo->query("SHOW COLUMNS FROM `{$userfull}` LIKE 'password'")->fetch(PDO::FETCH_ASSOC);
	if($col && stripos((string)$col['Type'], 'varchar(255)') === FALSE) {
		$pdo->exec("ALTER TABLE `{$userfull}` MODIFY `password` varchar(255) NOT NULL DEFAULT ''");
		echo "alter user.password -> varchar(255)\n";
	} else {
		echo "ok   user.password\n";
	}
} catch(Throwable $e) {
	echo "ERR  user.password: ".$e->getMessage()."\n";
}

// ---------- 2. 索引补齐 ----------
$targets = array(
	'session'      => array('last_date'   => '`last_date`'),
	'session_data' => array('last_date'   => '`last_date`'),
	'user'         => array('credits'     => '`credits`'),
	'cache'        => array('expiry'      => '`expiry`'),
	'kv'           => array('expiry'      => '`expiry`'),
);
$added = 0;
foreach($targets as $table => $keys) {
	$full = $tp.$table;
	try {
		$exists = $pdo->query("SHOW TABLES LIKE '".addslashes($full)."'")->fetchColumn();
	} catch(Throwable $e) { $exists = FALSE; }
	if(!$exists) { echo "skip $table (table not exists)\n"; continue; }
	$idx = array();
	foreach($pdo->query("SHOW INDEX FROM `{$full}`") as $r) { $idx[$r['Key_name']] = TRUE; }
	foreach($keys as $name => $cols) {
		if(!empty($idx[$name])) { echo "ok   $table.$name\n"; continue; }
		try {
			$pdo->exec("ALTER TABLE `{$full}` ADD KEY `{$name}` ({$cols})");
			echo "add  $table.$name ($cols)\n";
			$added++;
		} catch(Throwable $e) {
			echo "ERR  $table.$name: ".$e->getMessage()."\n";
		}
	}
}
echo "done, added $added index(es)\n";
