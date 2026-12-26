<?php

!defined('DEBUG') AND exit('Access Denied.');

// Resonance (棱镜) —— 主题公共函数库
// 提供默认配置、配置读取、颜色/尺寸清洗、资产清单等工具，供设置页与前端 Hook 复用。

// 版本号单一来源（conf.json / assets 清单引用），避免多处漂移。
!defined('THEME_RESONANCE_VERSION') AND define('THEME_RESONANCE_VERSION', '1.0.0');

// 配置结构版本，用于未来迁移。
!defined('THEME_RESONANCE_SCHEMA') AND define('THEME_RESONANCE_SCHEMA', 2);

if(!function_exists('theme_resonance_defaults')) {

	// 主题版本（供 Hook 拼接资源查询串，避免手工维护导致不一致）。
	function theme_resonance_version() {
		return THEME_RESONANCE_VERSION;
	}

	// 主题默认配置。新增配置项时只需在此补充，老用户自动兼容。
	function theme_resonance_defaults() {
		return array(
			// Logo
			'logo_type'               => 'text',      // image | text
			'logo_text'               => 'Xiuno BBS',
			'logo_text_color_start'   => '#6d5dfc',
			'logo_text_color_end'     => '#a855f7',
			'logo_font_size'          => '1.5rem',
			'logo_font_weight'        => 800,
			'logo_url'                => '',          // 图片 Logo 覆盖地址，留空用默认

			// 导航栏
			'navbar_style'            => 'light',     // light | dark | glass
			'secondary_navbar_enable' => 1,
			'secondary_navbar_json'   => '',

			// 品牌色 / 视觉
			'accent_color_light'      => '#5f4fe0',
			'accent_color_dark'       => '#8b7bff',
			'accent_secondary_light'  => '#a855f7',
			'accent_secondary_dark'   => '#c084fc',

			// 功能开关
			'mobile_toolbox_url'      => '?aimusic.htm', // 移动端底栏「工具箱」链接，留空则隐藏该入口
			'enable_mobile_nav'       => 1,
			'enable_back_to_top'      => 1,
			'enable_seo'              => 1,
			'default_theme'           => 'auto',      // auto | light | dark
			'twitter_site'            => '',          // 例如 @your_site，留空则不输出
			'custom_css'              => '',

			// 多模态阅读体验（v4.0）
			'default_thread_view'     => 'cards',      // list | cards | compact —— 主题列表默认视图
			'enable_view_modes'       => 1,           // 允许访客在 列表 / 卡片 / 紧凑 之间切换
			'enable_lightbox'         => 1,           // 正文图片灯箱（大图查看、翻页、缩放）
			'enable_reading_progress' => 1,           // 帖子页顶部阅读进度条
			'enable_code_copy'        => 1,           // 代码块一键复制

			// 个性化与富内容（v5.0）
			'enable_personalize'      => 1,           // 浮动外观面板（配色 / 密度 / 字号 / 版心）
			'enable_command'          => 1,           // 命令面板（Ctrl / Cmd + K）
			'enable_video_facade'     => 1,           // 视频门面（点击才加载外部 iframe）
			'setting_version'         => THEME_RESONANCE_SCHEMA,

			// 即时导航与阅读（v5.1）
			'enable_instant_nav'      => 1,           // 即时导航（无刷新切换页面 + 视图过渡 + 预取）
			'enable_reading_mode'     => 1,           // 专注阅读模式 + 目录（TOC）

			// 富文本增强（v5.2）
			'enable_highlight'        => 1,           // 代码块语法高亮（零依赖）
			'enable_link_preview'     => 1,           // 链接预览卡片（服务端抓取 OG，带缓存/限频）

			// v6 签名视觉（可整体回退）
			'enable_v6_skin'          => 1,           // 签名视觉总开关
			'hero_enable'             => 1,           // 首页 Hero 品牌区
			'hero_title'              => '',          // 留空使用站点名称
			'hero_subtitle'           => '',          // 留空使用站点简介（截断）
			'hero_style'              => 'aurora',    // aurora | sunset | ocean | night | image
			'hero_bg_url'             => '',          // hero_style=image 时的背景图
			'enable_covers'           => 1,           // 卡片视图媒体封面（程序化生成）
			'enable_motion'           => 1,           // 滚动渐显等动效

			// AI 增强（v7，依赖 my_ai_core，积分可选 my_credits）
			'enable_ai_summary'       => 1,           // 帖子页 AI 摘要 / 标签 / 相关讨论
			'ai_summary_cost'         => 0,           // 生成一次消耗积分（0 = 免费；管理员免费）
			'ai_summary_auto'         => 0,           // 1 = 打开帖子自动生成；0 = 点击生成（省 token）
			'enable_rss'              => 1,           // RSS / Sitemap
			'enable_pwa'              => 1,           // PWA 离线壳（Service Worker）
		);
	}

	// 合并后的配置（保证所有键都存在），并在需要时执行结构迁移。
	function theme_resonance_setting() {
		$setting = function_exists('kv_get') ? kv_get('theme_resonance_setting') : array();
		if(!is_array($setting)) $setting = array();

		// 结构迁移：老配置缺失的键由 defaults 补齐；未来可在 upgrade 分支做重命名/转换。
		$stored = isset($setting['setting_version']) ? intval($setting['setting_version']) : 0;
		static $migrated = FALSE;
		if($stored < THEME_RESONANCE_SCHEMA && !$migrated && function_exists('kv_set')) {
			$migrated = TRUE;
			$merged = array_merge(theme_resonance_defaults(), $setting);
			$merged['setting_version'] = THEME_RESONANCE_SCHEMA;
			kv_set('theme_resonance_setting', $merged);
			return $merged;
		}

		return array_merge(theme_resonance_defaults(), $setting);
	}

	// 读取构建产出的资产清单（view/assets.json）。
	function theme_resonance_manifest() {
		static $manifest = NULL;
		if($manifest !== NULL) return $manifest;
		$file = APP_PATH.'plugin/theme_resonance/view/assets.json';
		$data = is_file($file) ? json_decode(file_get_contents($file), TRUE) : NULL;
		$manifest = is_array($data) ? $data : array();
		return $manifest;
	}

	// 生成带内容哈希的资源地址，支持长缓存 immutable。
	function theme_resonance_asset_url($file) {
		$manifest = theme_resonance_manifest();
		$v = !empty($manifest['hash']) ? $manifest['hash'] : theme_resonance_version();
		$sep = (strpos($file, '?') === FALSE) ? '?' : '&';
		return $file.$sep.'v='.rawurlencode($v);
	}

	// 校验十六进制颜色，非法则回退默认值，防止 CSS 注入。
	function theme_resonance_color($color, $default = '#0071e3') {
		$color = trim((string)$color);
		return preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $color) ? $color : $default;
	}

	// 校验 CSS 尺寸，仅允许数字 + rem/em/px/% 单位。
	function theme_resonance_size($size, $default = '1.5rem') {
		$size = trim((string)$size);
		return preg_match('/^\d+(?:\.\d+)?(?:rem|em|px|%)$/', $size) ? $size : $default;
	}

	// 十六进制颜色转 rgba，用于生成与主色一致的柔光/阴影。
	function theme_resonance_hex2rgba($hex, $alpha = 0.3) {
		$hex = ltrim((string)$hex, '#');
		if(strlen($hex) == 3) {
			$hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
		}
		if(strlen($hex) != 6 || !ctype_xdigit($hex)) return 'rgba(0,0,0,'.$alpha.')';
		$r = hexdec(substr($hex, 0, 2));
		$g = hexdec(substr($hex, 2, 2));
		$b = hexdec(substr($hex, 4, 2));
		return 'rgba('.$r.','.$g.','.$b.','.$alpha.')';
	}

	// 清洗自定义 CSS，防止提前闭合 </style> 或注入 PHP 标签。
	function theme_resonance_css_filter($css) {
		$css = (string)$css;
		$css = str_ireplace(array('</style', '<?', '?>'), '', $css);
		// 拒绝外链导入与可执行表达式，降低自定义 CSS 的风险
		$css = preg_replace('#@import[^;]*;#i', '', $css);
		$css = preg_replace('#expression\s*\(#i', '', $css);
		$css = str_ireplace('behavior:', '', $css);
		$css = preg_replace('#url\s*\(\s*(["\']?)\s*(?:javascript|vbscript|data)\s*:#i', 'url($1about:blank#', $css);
		return trim($css);
	}

	// 校验站内/站外链接：允许 http(s)、站内相对路径与 ?查询串，拒绝协议相对地址 //host。
	function theme_resonance_url_filter($url, $default = '') {
		$url = trim((string)$url);
		if($url === '') return $default;
		if(strpos($url, '//') === 0) return $default;
		return preg_match('#^(?:https?://|/(?!/)|\?|\./|view/|upload/|[A-Za-z0-9_./\-?=&%]+$)#i', $url) ? $url : $default;
	}

	// 清洗二级导航中的内联 SVG 图标，移除脚本与事件属性（配置由管理员维护，仍然做防御）。
	function theme_resonance_svg_filter($svg) {
		$svg = (string)$svg;
		if(trim($svg) === '') return '';
		// 移除危险 / 可执行标签（含自闭合）
		$svg = preg_replace('#<\s*(script|foreignObject|iframe|object|embed|use|animate|set|handler)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $svg);
		$svg = preg_replace('#<\s*/?\s*(script|foreignObject|iframe|object|embed|use|animate|set|handler)\b[^>]*>#is', '', $svg);
		// 移除所有事件属性（不依赖前导空白，兼容 <svg/onload=... 与 引号紧邻的写法）
		$svg = preg_replace('#(?<![a-z0-9])on[a-z0-9\-]*\s*=\s*("[^"]*"|\'[^\']*\'|[^\s/>]+)#is', '', $svg);
		// 实体解码后清理危险协议（含 javascript:/vbscript:/data:）
		$decoded = html_entity_decode($svg, ENT_QUOTES, 'UTF-8');
		if(preg_match('#(?:javascript|vbscript|data)\s*:#i', $decoded)) {
			$svg = preg_replace('#(href|src|xlink:href)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#is', '', $svg);
			$svg = preg_replace('#(?:javascript|vbscript|data)\s*:#i', '', $svg);
		}
		return trim($svg);
	}
}
