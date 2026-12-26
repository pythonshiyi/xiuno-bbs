<?php

!defined('DEBUG') AND exit('Access Denied.');

if(!function_exists('my_email_verify_setting')) {
	include_once APP_PATH.'plugin/my_email_verify/model/email_verify.func.php';
}

if($method == 'GET') {
	$setting = my_email_verify_setting();
	include _include(APP_PATH.'plugin/my_email_verify/view/htm/setting.htm');
	exit;
}

// 保存设置：覆盖表单中的全部字段，并做边界校验
$def = my_email_verify_defaults();

$domains = (string)param('whitelist_domains', '', FALSE);
$domains = preg_replace('/[^a-zA-Z0-9.\-|,\s，、]/u', '', $domains);

$subject = trim((string)param('email_subject', '', FALSE));
if($subject === '') $subject = $def['email_subject'];

$setting = array(
	'enable'            => param('enable') ? 1 : 0,
	'whitelist_enable'  => param('whitelist_enable') ? 1 : 0,
	'whitelist_domains' => trim($domains),
	'limit_ip_hour'     => max(0, intval(param('limit_ip_hour'))),
	'limit_email_hour'  => max(0, intval(param('limit_email_hour'))),
	'min_seconds'       => max(0, intval(param('min_seconds'))),
	'code_expire_minutes' => max(0, min(1440, intval(param('code_expire_minutes')))),
	'email_subject'     => $subject,
	'email_template'    => (string)param('email_template', '', FALSE),
);

kv_set('my_email_verify_setting', $setting);
message(0, '设置保存成功');
