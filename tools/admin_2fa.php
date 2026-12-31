<?php
if(PHP_SAPI !== 'cli') exit("CLI only\n");
define('DEBUG', 0);
define('APP_PATH', dirname(__DIR__).'/');
define('ADMIN_PATH', APP_PATH.'admin/');
define('XIUNOPHP_PATH', APP_PATH.'xiunophp/');
$conf = include APP_PATH.'conf/conf.php';
foreach(array('log_path','tmp_path','upload_path') as $k) if(substr($conf[$k],0,2)==='./') $conf[$k]=APP_PATH.substr($conf[$k],2);
$conf['version']='4.0.7'; $_SERVER['conf']=$conf;
include XIUNOPHP_PATH.'xiunophp.min.php';
include APP_PATH.'model/plugin.func.php';
include _include(APP_PATH.'model.inc.php');
$_SERVER['time']=time(); $time=time(); $_SERVER['ip']='127.0.0.1';
$cmd = isset($argv[1]) ? $argv[1] : 'status';
$uid = 1;
foreach($argv as $a) if(preg_match('/^--uid=(\d+)$/', $a, $m)) $uid = intval($m[1]);
$code = '';
foreach($argv as $a) if(preg_match('/^--code=(.+)$/', $a, $m)) $code = trim($m[1]);
$enable = in_array('--enable', $argv, TRUE);
if($cmd === 'status') {
	echo json_encode(admin_2fa_status($uid), JSON_UNESCAPED_UNICODE),"\n";
} elseif($cmd === 'setup') {
	$r = admin_2fa_generate_secret($uid);
	if(empty($r['ok'])) { echo json_encode($r, JSON_UNESCAPED_UNICODE),"\n"; exit(1); }
	if($enable) {
		$e = admin_2fa_enable($uid, '', TRUE);
		$r['backup_codes'] = $e['backup_codes'] ?? array();
		$r['enabled'] = !empty($e['ok']);
	}
	echo json_encode($r, JSON_UNESCAPED_UNICODE),"\n";
} elseif($cmd === 'enable') {
	$r = admin_2fa_enable($uid, $code, FALSE);
	echo json_encode($r, JSON_UNESCAPED_UNICODE),"\n";
} elseif($cmd === 'disable') {
	admin_2fa_disable($uid);
	echo json_encode(array('ok'=>TRUE,'uid'=>$uid,'enabled'=>FALSE)),"\n";
} elseif($cmd === 'verify') {
	echo json_encode(array('ok'=>admin_2fa_verify($uid, $code))),"\n";
} else {
	echo "usage: admin_2fa.php status|setup [--uid=1] [--enable]|enable --code=...|disable|verify --code=...\n";
}
