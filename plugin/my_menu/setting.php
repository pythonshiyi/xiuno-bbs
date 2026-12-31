<?php

!defined('DEBUG') AND exit('Access Denied.');

if(!function_exists('my_menu_setting')) {
	$model_file = APP_PATH.'plugin/my_menu/model/menu.func.php';
	is_file($model_file) AND include_once $model_file;
}
if(!function_exists('kv_get')) {
	include_once APP_PATH.'model/kv.func.php';
}

$setting = my_menu_setting();

if($method == 'GET') {
	include _include(APP_PATH.'plugin/my_menu/view/htm/setting.htm');
	exit;
}

if(function_exists('xn_csrf_verify') && !xn_csrf_verify()) {
	message(-1, '安全校验失败，请刷新页面后重试。');
}

$setting['top_enable'] = param('top_enable') ? 1 : 0;
$setting['mobile_strip_enable'] = param('mobile_strip_enable') ? 1 : 0;

foreach(array('top_items_json', 'mobile_items_json') as $key) {
	$raw = trim((string)param($key, '', FALSE));
	if($raw !== '') {
		$decoded = function_exists('xn_json_decode') ? xn_json_decode($raw) : json_decode($raw, TRUE);
		if(!is_array($decoded)) {
			message(-1, ($key === 'top_items_json' ? '顶部主导航' : '移动端快捷条').' JSON 格式错误，请检查后重试。');
		}
		if(function_exists('mb_strlen') && mb_strlen($raw, 'UTF-8') > 20000) {
			message(-1, '菜单 JSON 过长（上限 20000 字符）。');
		}
	}
	$setting[$key] = $raw;
}

$key_item = preg_replace('/[^A-Za-z0-9_-]/', '', (string)param('key_item', 'prompts'));
$key_item === '' AND $key_item = 'prompts';
$setting['key_item'] = $key_item;

$order = my_menu_clean_order(param('rail_tools_order', ''));
$order === '' AND $order = $setting['rail_tools_order'];
$setting['rail_tools_order'] = $order;

kv_set('my_menu_setting', $setting);
message(0, '设置保存成功');
