<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/my_ai_core/model/ai.func.php';

$action = param(3);
empty($action) AND $action = 'setting';

if($action == 'setting') {

	if($method == 'GET') {
		$setting = my_ai_core_setting();
		include _include(APP_PATH.'plugin/my_ai_core/view/htm/setting.htm');
		exit;
	}

	$setting = my_ai_core_setting();
	$setting['enable']      = param('enable') ? 1 : 0;
	$api_style = param('api_style');
	$setting['api_style']   = in_array($api_style, array('auto', 'chat', 'responses'), TRUE) ? $api_style : 'auto';
	$setting['api_url']     = trim(param('api_url', '', FALSE));
	// API Key：仅当提交了非掩码的新值时才覆盖，避免掩码显示时误清空
	$new_api_key = trim((string)param('api_key', '', FALSE));
	if($new_api_key !== '' && strpos($new_api_key, '•') === FALSE && $new_api_key !== '******') {
		$setting['api_key'] = $new_api_key;
	}
	$setting['model']       = trim(param('model', '', FALSE));
	$setting['timeout']     = max(10, min(600, intval(param('timeout', 100))));
	$setting['max_tokens']  = max(256, min(65536, intval(param('max_tokens', 4096))));
	$setting['temperature'] = max(0, min(2, floatval(param('temperature', 1.0))));
	$setting['thinking']    = param('thinking') == 'auto' ? 'auto' : 'disabled';
	$setting['retry']       = max(0, min(5, intval(param('retry', 1))));

	empty($setting['api_url']) AND message(-1, 'API 地址不能为空');
	empty($setting['model']) AND message(-1, '模型名称不能为空');

	kv_set('my_ai_core_setting', $setting);
	message(0, '设置保存成功');

} elseif($action == 'test') {

	if($method != 'POST') message(-1, '非法请求');

	$r = my_ai_core_ping();
	if(!empty($r['ok'])) {
		message(0, '连通正常 · 模型：'.$r['model'].' · 接口：'.$r['style'].' · 返回：'.mb_substr($r['content'], 0, 60));
	} else {
		message(-1, '连接失败：'.$r['error']);
	}
}
