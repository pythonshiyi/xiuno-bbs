<?php

!defined('DEBUG') AND exit('Access Denied.');

// 安全引入主题函数库（后台可能在 model 未加载完毕时进入）
if(!function_exists('theme_resonance_defaults')) {
	$model_file = APP_PATH.'plugin/theme_resonance/model/theme.func.php';
	is_file($model_file) AND include_once $model_file;
}
if(!function_exists('kv_get')) {
	include_once APP_PATH.'model/kv.func.php';
}

$action = param('action');

// GET：渲染设置页
if($method == 'GET') {
	$setting = theme_resonance_setting();
	include _include(APP_PATH.'plugin/theme_resonance/view/htm/setting.htm');
	exit;
}

// POST：CSRF 校验（后台已通过 $.ajaxPrefilter / 隐藏字段自动附带 _token）
if(function_exists('xn_csrf_verify') && !xn_csrf_verify()) {
	message(-1, '安全校验失败，请刷新页面后重试。');
}

// POST：校验并保存
$defaults = theme_resonance_defaults();
$setting  = theme_resonance_setting();
$existing = $setting; // 保存前快照，用于「旧表单缺字段时保留原值」

// Logo 类型
$logo_type = param('logo_type');
$setting['logo_type'] = in_array($logo_type, array('image', 'text'), TRUE) ? $logo_type : $defaults['logo_type'];

// Logo 文字：去掉首尾空白并限制长度
$setting['logo_text'] = mb_substr(trim(param('logo_text', $defaults['logo_text'], FALSE)), 0, 32);
empty($setting['logo_text']) AND $setting['logo_text'] = $defaults['logo_text'];

// 颜色 / 尺寸
$setting['logo_text_color_start'] = theme_resonance_color(param('logo_text_color_start'), $defaults['logo_text_color_start']);
$setting['logo_text_color_end']   = theme_resonance_color(param('logo_text_color_end'), $defaults['logo_text_color_end']);
$setting['logo_font_size']        = theme_resonance_size(param('logo_font_size'), $defaults['logo_font_size']);

$font_weight = intval(param('logo_font_weight', $defaults['logo_font_weight']));
$setting['logo_font_weight'] = max(400, min(900, $font_weight ? $font_weight : $defaults['logo_font_weight']));

// 图片 Logo 地址，仅允许站内相对路径或 http(s) 链接（拒绝 //host 协议相对地址）
$setting['logo_url'] = theme_resonance_url_filter(param('logo_url', '', FALSE), '');

// 导航栏风格
$navbar_style = param('navbar_style');
$setting['navbar_style'] = in_array($navbar_style, array('light', 'dark', 'glass'), TRUE) ? $navbar_style : $defaults['navbar_style'];

// 二级导航
$setting['secondary_navbar_enable'] = param('secondary_navbar_enable') ? 1 : 0;
$secondary_navbar_json = param('secondary_navbar_json', '', FALSE);
// 校验 JSON，非法则保存为空（前端会回退到自动版块列表）
if(!empty($secondary_navbar_json) && function_exists('xn_json_decode')) {
	if(xn_json_decode($secondary_navbar_json) === NULL) $secondary_navbar_json = '';
}
$setting['secondary_navbar_json'] = trim($secondary_navbar_json);

// 品牌色 / 视觉
$setting['accent_color_light']     = theme_resonance_color(param('accent_color_light'), $defaults['accent_color_light']);
$setting['accent_color_dark']      = theme_resonance_color(param('accent_color_dark'), $defaults['accent_color_dark']);
$setting['accent_secondary_light'] = theme_resonance_color(param('accent_secondary_light'), $defaults['accent_secondary_light']);
$setting['accent_secondary_dark']  = theme_resonance_color(param('accent_secondary_dark'), $defaults['accent_secondary_dark']);

// 功能开关
$setting['mobile_toolbox_url'] = theme_resonance_url_filter(param('mobile_toolbox_url', $defaults['mobile_toolbox_url'], FALSE), '');
$setting['enable_mobile_nav']  = param('enable_mobile_nav') ? 1 : 0;
$setting['enable_back_to_top'] = param('enable_back_to_top') ? 1 : 0;
$setting['enable_seo']         = param('enable_seo') ? 1 : 0;

$default_theme = param('default_theme');
$setting['default_theme'] = in_array($default_theme, array('auto', 'light', 'dark'), TRUE) ? $default_theme : 'auto';

// 多模态阅读体验（v4.0）
$thread_view = param('default_thread_view');
$setting['default_thread_view'] = in_array($thread_view, array('list', 'cards', 'compact'), TRUE) ? $thread_view : $defaults['default_thread_view'];
$setting['enable_view_modes']       = param('enable_view_modes') ? 1 : 0;
$setting['enable_lightbox']         = param('enable_lightbox') ? 1 : 0;
$setting['enable_reading_progress'] = param('enable_reading_progress') ? 1 : 0;
$setting['enable_code_copy']        = param('enable_code_copy') ? 1 : 0;

// 个性化与富内容（v5.0）
$setting['enable_personalize']  = param('enable_personalize') ? 1 : 0;
$setting['enable_command']      = param('enable_command') ? 1 : 0;
$setting['enable_video_facade'] = param('enable_video_facade') ? 1 : 0;

// 即时导航与阅读（v5.1）
$setting['enable_instant_nav']  = param('enable_instant_nav') ? 1 : 0;
$setting['enable_reading_mode'] = param('enable_reading_mode') ? 1 : 0;

// 富文本增强（v5.2）
$setting['enable_highlight']    = param('enable_highlight') ? 1 : 0;
$setting['enable_link_preview'] = param('enable_link_preview') ? 1 : 0;

// v6 签名视觉
$setting['enable_v6_skin'] = param('enable_v6_skin') ? 1 : 0;
$setting['hero_enable']    = param('hero_enable') ? 1 : 0;
$setting['hero_title']     = mb_substr(trim(param('hero_title', '', FALSE)), 0, 40);
$setting['hero_subtitle']  = mb_substr(trim(param('hero_subtitle', '', FALSE)), 0, 120);
$hero_style = param('hero_style');
$setting['hero_style'] = in_array($hero_style, array('aurora', 'sunset', 'ocean', 'night', 'image'), TRUE) ? $hero_style : 'aurora';
$setting['hero_bg_url'] = theme_resonance_url_filter(param('hero_bg_url', '', FALSE), '');
$setting['enable_covers']  = param('enable_covers') ? 1 : 0;
$setting['enable_motion']  = param('enable_motion') ? 1 : 0;

// AI 增强（v7）
$setting['enable_ai_summary'] = param('enable_ai_summary') ? 1 : 0;
$setting['ai_summary_cost']   = max(0, min(100000, intval(param('ai_summary_cost', 0))));
$setting['ai_summary_auto']   = param('ai_summary_auto') ? 1 : 0;
$setting['enable_rss']        = param('enable_rss') ? 1 : 0;
$setting['enable_pwa']        = param('enable_pwa') ? 1 : 0;
$setting['setting_version']     = defined('THEME_RESONANCE_SCHEMA') ? THEME_RESONANCE_SCHEMA : 2;

// Twitter 账号，仅保留 @ 与字母数字下划线
$twitter = trim(param('twitter_site', '', FALSE));
$setting['twitter_site'] = preg_match('/^@?[A-Za-z0-9_]{1,15}$/', $twitter) ? (strpos($twitter, '@') === 0 ? $twitter : '@'.$twitter) : '';

// 自定义 CSS
$setting['custom_css'] = theme_resonance_css_filter(param('custom_css', '', FALSE));
mb_strlen($setting['custom_css']) > 20000 AND $setting['custom_css'] = mb_substr($setting['custom_css'], 0, 20000);

// 容错：旧表单/局部提交未包含的字段，保持原值（避免新增开关被静默重置为 0）
$prism_keys = array(
	'logo_type', 'logo_text', 'logo_font_size', 'logo_font_weight', 'logo_url',
	'logo_text_color_start', 'logo_text_color_end',
	'navbar_style', 'secondary_navbar_enable', 'secondary_navbar_json',
	'accent_color_light', 'accent_color_dark', 'accent_secondary_light', 'accent_secondary_dark',
	'mobile_toolbox_url', 'enable_mobile_nav', 'enable_back_to_top', 'enable_seo', 'default_theme', 'twitter_site', 'custom_css',
	'default_thread_view', 'enable_view_modes', 'enable_lightbox', 'enable_reading_progress', 'enable_code_copy',
	'enable_personalize', 'enable_command', 'enable_video_facade',
	'enable_instant_nav', 'enable_reading_mode',
	'enable_highlight', 'enable_link_preview',
	'enable_v6_skin', 'hero_enable', 'hero_title', 'hero_subtitle', 'hero_style', 'hero_bg_url', 'enable_covers', 'enable_motion',
	'enable_ai_summary', 'ai_summary_cost', 'ai_summary_auto', 'enable_rss', 'enable_pwa',
);
foreach($prism_keys as $pk) {
	if(!array_key_exists($pk, $_POST) && !array_key_exists($pk, $_GET) && array_key_exists($pk, $existing)) {
		$setting[$pk] = $existing[$pk];
	}
}

kv_set('theme_resonance_setting', $setting);

// 配置项在请求时动态读取，无需清理编译缓存即可立即生效
message(0, '设置保存成功');
