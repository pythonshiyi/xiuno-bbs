<?php

/*
	插件安装脚本
*/

!defined('DEBUG') AND exit('Forbidden');

$conf_path = APP_PATH.'conf/conf.php';
$s = file_get_contents($conf_path);

// 使用正则替换修改配置，避免 var_export 破坏文件结构或导致性能问题
$s = preg_replace("/'user_create_email_on'\s*=>\s*[\d]+/", "'user_create_email_on' => 1", $s);
$s = preg_replace("/'user_create_on'\s*=>\s*[\d]+/", "'user_create_on' => 1", $s);

if(file_put_contents($conf_path, $s) === FALSE) {
	message(-1, '写入配置文件 conf/conf.php 失败，请检查权限');
}

// 建立频次限制计数表（原子计数，防止并发漏计）
$db = isset($_SERVER['db']) ? $_SERVER['db'] : NULL;
if($db) {
	$table = $db->tablepre.'email_verify_rate';
	db_exec("CREATE TABLE IF NOT EXISTS `$table` (
		`k` char(64) NOT NULL,
		`num` int(10) unsigned NOT NULL DEFAULT 0,
		`expiry` int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`k`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// 显式跳转
message(0, '安装成功');

?>