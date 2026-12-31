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

	$providers = my_ai_core_providers();
	$provider = (string)param('provider');
	$setting['provider'] = isset($providers[$provider]) ? $provider : 'auto';

	$api_style = param('api_style');
	$setting['api_style']   = in_array($api_style, array('auto', 'chat', 'responses', 'anthropic'), TRUE) ? $api_style : 'auto';
	$setting['api_url']     = trim(param('api_url', '', FALSE));
	// API Key：仅当提交了非掩码的新值时才覆盖，避免掩码显示时误清空
	$new_api_key = trim((string)param('api_key', '', FALSE));
	if($new_api_key !== '' && strpos($new_api_key, '•') === FALSE && $new_api_key !== '******') {
		$setting['api_key'] = $new_api_key;
	}
	$setting['model']       = trim(param('model', '', FALSE));
	$setting['timeout']     = max(10, min(600, intval(param('timeout', 100))));
	$setting['max_tokens']  = max(256, min(393216, intval(param('max_tokens', 8192))));
	$setting['temperature'] = max(0, min(2, floatval(param('temperature', 1.0))));

	$thinking = param('thinking');
	$setting['thinking']    = in_array($thinking, array('auto', 'enabled', 'disabled'), TRUE) ? $thinking : 'auto';
	$setting['reasoning_effort'] = my_ai_core_normalize_effort(param('reasoning_effort'));
	$setting['json_mode']   = param('json_mode') ? 1 : 0;
	$setting['retry']       = max(0, min(5, intval(param('retry', 1))));

	// —— 多模态（#29）——
	$setting['image_enable'] = param('image_enable') ? 1 : 0;
	$setting['image_url']    = trim((string)param('image_url', '', FALSE));
	$setting['image_model']  = trim((string)param('image_model', '', FALSE));
	$setting['image_size']   = trim((string)param('image_size', '1024x1024', FALSE));
	$setting['vision_model'] = trim((string)param('vision_model', '', FALSE));
	$setting['tts_enable']   = param('tts_enable') ? 1 : 0;
	$setting['tts_url']      = trim((string)param('tts_url', '', FALSE));
	$setting['tts_model']    = trim((string)param('tts_model', '', FALSE));
	$setting['tts_voice']    = trim((string)param('tts_voice', '', FALSE));
	$setting['tts_format']   = trim((string)param('tts_format', '', FALSE));

	// —— 成本计价（元 / 每 1K 单位）——
	$setting['price_in']    = max(0, floatval(param('price_in', '0', FALSE)));
	$setting['price_cache'] = max(0, floatval(param('price_cache', '0', FALSE)));
	$setting['price_out']   = max(0, floatval(param('price_out', '0', FALSE)));
	$setting['price_image'] = max(0, floatval(param('price_image', '0', FALSE)));
	$setting['price_tts']   = max(0, floatval(param('price_tts', '0', FALSE)));

	// —— 计量（#30）——
	$setting['meter_on']        = param('meter_on') ? 1 : 0;
	$setting['meter_keep_days'] = max(0, min(3650, intval(param('meter_keep_days', 90))));

	empty($setting['api_url']) AND message(-1, 'API 地址不能为空');
	empty($setting['model']) AND message(-1, '模型名称不能为空');

	kv_set('my_ai_core_setting', $setting);
	message(0, '设置保存成功');

} elseif($action == 'usage') {

	my_ai_core_db_init();
	$setting = my_ai_core_setting();

	if($method == 'POST' && param('do') == 'clean') {
		$keep = intval($setting['meter_keep_days']);
		$keep > 0 AND my_ai_core_usage_clean($keep);
		message(0, '已清理过期用量记录');
	}

	$days      = max(1, min(90, intval(param('days', 14))));
	$since_30  = time() - 30 * 86400;
	$summary   = my_ai_core_usage_summary(0);
	$summary30 = my_ai_core_usage_summary($since_30);
	$by_kind   = my_ai_core_usage_by('kind', $since_30, 10);
	$by_scene  = my_ai_core_usage_by('scene', $since_30, 10);
	$by_model  = my_ai_core_usage_by('model', $since_30, 10);
	$top_users = my_ai_core_usage_top_users($since_30, 10);
	$trend     = my_ai_core_usage_trend($days);

	$page      = max(1, intval(param(4, 1)));
	$pagesize  = 30;
	$total     = my_ai_core_usage_count();
	$recent    = my_ai_core_usage_recent($page, $pagesize);
	$pagination = pagination(url("plugin-setting-my_ai_core-usage-{page}"), $total, $page, $pagesize);

	include _include(APP_PATH.'plugin/my_ai_core/view/htm/usage.htm');
	exit;

} elseif($action == 'models') {

	if($method != 'POST') message(-1, '非法请求');
	$r = my_ai_core_fetch_models(array('refresh' => param('refresh') ? TRUE : FALSE));
	if(empty($r['ok'])) message(-1, $r['error']);
	message(0, $r['models']);

} elseif($action == 'test') {

	if($method != 'POST') message(-1, '非法请求');

	$r = my_ai_core_ping();
	if(!empty($r['ok'])) {
		message(0, '连通正常 · 模型：'.$r['model'].' · 接口：'.$r['style'].' · 返回：'.mb_substr($r['content'], 0, 60));
	} else {
		message(-1, '连接失败：'.$r['error']);
	}
}
