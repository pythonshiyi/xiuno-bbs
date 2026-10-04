<?php

!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/ai_music_toolbox/model/aimusic.func.php';

$action = param(3);
empty($action) AND $action = 'setting';

// 合并默认值后的完整配置（模型层负责默认与类型归一化）
$setting = my_aimusic_setting();

if($action == 'setting') {
	if($method == 'GET') {
		$usage = my_aimusic_usage_stats(30);
		include _include(APP_PATH.'plugin/ai_music_toolbox/view/htm/setting.htm');
		exit;
	}

	// 仅更新本次实际提交的字段，避免不同表单互相覆盖
	foreach(array('credits_cost','cost_lyrics','cost_prompts','cost_polish','cost_song','rate_limit_per_min','rate_limit_per_day') as $k) {
		isset($_POST[$k]) AND $setting[$k] = max(0, intval($_POST[$k]));
	}
	foreach(array('temperature','temperature_compose') as $k) {
		isset($_POST[$k]) AND $setting[$k] = max(0, min(2, floatval($_POST[$k])));
	}
	foreach(array('inline_tags','plaza_on','plaza_public_default','moderate_output','stream_on') as $k) {
		isset($_POST[$k]) AND $setting[$k] = param($k) ? 1 : 0;
	}
	isset($_POST['block_words'])  AND $setting['block_words'] = param('block_words', '', FALSE);
	isset($_POST['allow_gids'])   AND $setting['allow_gids'] = my_aimusic_sanitize(param('allow_gids', '', FALSE), 200);
	isset($_POST['forum_fid_lyrics'])  AND $setting['forum_fid_lyrics'] = intval($_POST['forum_fid_lyrics']);
	isset($_POST['forum_fid_prompts']) AND $setting['forum_fid_prompts'] = intval($_POST['forum_fid_prompts']);
	isset($_POST['forum_fid_polish'])  AND $setting['forum_fid_polish'] = intval($_POST['forum_fid_polish']);

	isset($_POST['prompt_lyrics'])  AND $setting['prompt_lyrics'] = param('prompt_lyrics', '', FALSE);
	isset($_POST['prompt_prompts']) AND $setting['prompt_prompts'] = param('prompt_prompts', '', FALSE);
	isset($_POST['prompt_polish'])  AND $setting['prompt_polish'] = param('prompt_polish', '', FALSE);

	// 音乐导航外链（每行 名称|图标|描述|URL）
	isset($_POST['nav_links_text']) AND $setting['nav_links'] = my_aimusic_parse_nav_text(param('nav_links_text', '', FALSE));

	// 清理历史遗留字段（API 已统一由 my_ai_core 网关管理）
	unset($setting['suno_key'], $setting['udio_key'], $setting['credit_unit'], $setting['credit_field'], $setting['forum_fid']);
	unset($setting['api_key'], $setting['api_url'], $setting['model_name']);

	kv_set('ai_music_toolbox_setting', $setting);
	message(0, '设置保存成功');

} elseif($action == 'category') {
	if($method == 'POST') {
		$cat_name = param('cat_name');
		$cat_id = param('cat_id');
		$op = param('op');
		if($op == 'add') {
			empty($cat_name) AND message(-1, '类目名称不能为空');
			$id = uniqid();
			$setting['categories'][$id] = array('name' => $cat_name, 'id' => $id);
			kv_set('ai_music_toolbox_setting', $setting);
			message(0, '添加成功');
		} elseif($op == 'delete') {
			if(isset($setting['categories'][$cat_id])) {
				unset($setting['categories'][$cat_id]);
				foreach((array)$setting['prompts'] as $pid => $prompt) {
					if(isset($prompt['cat_id']) && $prompt['cat_id'] == $cat_id) unset($setting['prompts'][$pid]);
				}
				kv_set('ai_music_toolbox_setting', $setting);
				message(0, '删除成功');
			}
			message(-1, '类目不存在');
		}
	}

} elseif($action == 'prompt') {
	if($method == 'POST') {
		$prompt_content = param('prompt_content');
		$prompt_id = param('prompt_id');
		$cat_id = param('cat_id');
		$op = param('op');
		if($op == 'add') {
			empty($prompt_content) AND message(-1, '提示词内容不能为空');
			empty($cat_id) AND message(-1, '请选择类目');
			$id = uniqid();
			$setting['prompts'][$id] = array('content' => $prompt_content, 'cat_id' => $cat_id, 'id' => $id);
			kv_set('ai_music_toolbox_setting', $setting);
			message(0, '添加成功');
		} elseif($op == 'delete') {
			if(isset($setting['prompts'][$prompt_id])) {
				unset($setting['prompts'][$prompt_id]);
				kv_set('ai_music_toolbox_setting', $setting);
				message(0, '删除成功');
			}
			message(-1, '提示词不存在');
		}
	}

} elseif($action == 'menu') {
	if($method == 'POST') {
		$op = param('op');
		if($op == 'add') {
			$name = param('name'); $type = param('type'); $target = param('target');
			$icon = param('icon'); $sort = param('sort');
			empty($name) AND message(-1, '名称不能为空');
			$id = uniqid();
			$setting['menu_items'][$id] = array(
				'name' => $name, 'type' => $type, 'target' => $target,
				'url' => $type == 'link' ? $target : '', 'icon' => $icon, 'sort' => $sort, 'id' => $id
			);
			uasort($setting['menu_items'], function($a, $b) { return $a['sort'] - $b['sort']; });
			kv_set('ai_music_toolbox_setting', $setting);
			message(0, '添加成功');
		} elseif($op == 'delete') {
			$id = param('id');
			if(isset($setting['menu_items'][$id])) {
				unset($setting['menu_items'][$id]);
				kv_set('ai_music_toolbox_setting', $setting);
				message(0, '删除成功');
			}
			message(-1, '菜单项不存在');
		} elseif($op == 'update_sort') {
			$id = param('id'); $sort = param('sort');
			if(isset($setting['menu_items'][$id])) {
				$setting['menu_items'][$id]['sort'] = $sort;
				uasort($setting['menu_items'], function($a, $b) { return $a['sort'] - $b['sort']; });
				kv_set('ai_music_toolbox_setting', $setting);
				message(0, '排序更新成功');
			}
		}
	}
}
