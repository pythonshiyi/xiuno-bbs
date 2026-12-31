<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 全站菜单中枢（my_menu）
 * ============================================================
 * 菜单位置：
 *   top          顶部主导航（桌面 / 平板顶栏，header 内）
 *   mobile_strip 移动端顶部快捷条（rsn-mtabs，位于「首页 / 热门」之后）
 *
 * 默认顶部主导航：
 *   1. 首页
 *   2. 内容广场
 *   3. 提示词工坊（第三位，key 强调）
 *
 * 扩展 API：
 *   my_menu_register($location, $item)  运行时追加菜单项
 *   my_menu_items($location)            读取清洗后的菜单项
 *   my_menu_render_top()                渲染顶部主导航
 *   my_menu_render_mobile_strip()       渲染移动端快捷条
 *
 * 约定：条目 requires 可填函数名，函数不存在时自动隐藏；
 *       url 仅允许站内相对地址 / ?查询 / http(s)，拒绝 javascript: 等危险协议。
 */

if(!function_exists('my_menu_defaults')) {

	function my_menu_clean_order($order) {
		$parts = preg_split('/[\s,|]+/', (string)$order);
		$out = array();
		foreach((array)$parts as $p) {
			$p = strtolower(preg_replace('/[^A-Za-z0-9_-]/', '', (string)$p));
			if($p === '' || isset($out[$p])) continue;
			$out[$p] = TRUE;
			if(count($out) >= 40) break;
		}
		return implode(',', array_keys($out));
	}

	function my_menu_defaults() {
		return array(
			'top_enable'          => 1,
			'top_items_json'      => '',
			'mobile_strip_enable' => 1,
			'mobile_items_json'   => '',
			'key_item'            => 'prompts',
			'rail_tools_order'    => 'aimusic,alchemy,album,music,tasks,rooms,airesident,residents,assets,boards,stats',
		);
	}

	function my_menu_setting() {
		$s = function_exists('kv_get') ? kv_get('my_menu_setting') : array();
		if(!is_array($s)) $s = array();
		$s = array_merge(my_menu_defaults(), $s);
		$s['top_enable'] = !empty($s['top_enable']) ? 1 : 0;
		$s['mobile_strip_enable'] = !empty($s['mobile_strip_enable']) ? 1 : 0;
		$s['top_items_json'] = trim((string)$s['top_items_json']);
		$s['mobile_items_json'] = trim((string)$s['mobile_items_json']);
		$s['key_item'] = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$s['key_item']);
		$s['key_item'] === '' AND $s['key_item'] = 'prompts';
		$s['rail_tools_order'] = my_menu_clean_order($s['rail_tools_order']);
		$s['rail_tools_order'] === '' AND $s['rail_tools_order'] = 'aimusic,alchemy,album,music,tasks,rooms,airesident,residents,assets,boards,stats';
		return $s;
	}

	function my_menu_h($s) {
		return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
	}

	function my_menu_clip($s, $len = 24) {
		$s = trim(strip_tags((string)$s));
		if(function_exists('mb_substr')) {
			return mb_strlen($s, 'UTF-8') > $len ? mb_substr($s, 0, $len, 'UTF-8') : $s;
		}
		return strlen($s) > $len ? substr($s, 0, $len) : $s;
	}

	function my_menu_url($url, $default = '') {
		$url = trim((string)$url);
		if($url === '') return $default;
		// 拒绝协议相对地址 //host 与危险协议
		if(strpos($url, '//') === 0) return $default;
		if(preg_match('/^(?:javascript|vbscript|data)\s*:/i', $url)) return $default;
		return preg_match('~^(?:https?://|/(?!/)|\?|\./|\#|[A-Za-z0-9_./\-?=&%#]+$)~i', $url) ? $url : $default;
	}

	function my_menu_icon($icon) {
		$icon = trim((string)$icon);
		if($icon === '') return '';
		return preg_match('/^(?:icon-[a-z0-9-]+|fa-[a-z0-9-]+)$/i', $icon) ? $icon : '';
	}

	function my_menu_item_base($id, $label, $url, $icon, $routes = array(), $extra = array()) {
		return array_merge(array(
			'id'       => $id,
			'label'    => $label,
			'url'      => $url,
			'icon'     => $icon,
			'routes'   => (array)$routes,
			'key'      => 0,
			'requires' => '',
			'visible'  => 1,
			'target'   => '',
		), $extra);
	}

	function my_menu_default_top_items() {
		$items = array();
		$items[] = my_menu_item_base('index', '首页', '.', 'icon-home', array('index'));
		$items[] = my_menu_item_base('plaza', '内容广场', function_exists('url') ? url('plaza') : '?plaza.htm', 'icon-globe', array('plaza'), array(
			'requires' => 'my_ai_hub_read',
		));
		$items[] = my_menu_item_base('prompts', '提示词工坊', function_exists('url') ? url('prompts') : '?prompts.htm', 'icon-lightbulb-o', array('prompts'), array(
			'requires' => 'my_ai_prompt_read',
			'key'      => 1,
		));
		return $items;
	}

	function my_menu_default_mobile_items() {
		$items = array();
		$items[] = my_menu_item_base('index', '首页', '.', 'icon-home', array('index'));
		$items[] = my_menu_item_base('plaza', '内容广场', function_exists('url') ? url('plaza') : '?plaza.htm', 'icon-globe', array('plaza'), array(
			'requires' => 'my_ai_hub_read',
		));
		$items[] = my_menu_item_base('prompts', '提示词工坊', function_exists('url') ? url('prompts') : '?prompts.htm', 'icon-lightbulb-o', array('prompts'), array(
			'requires' => 'my_ai_prompt_read',
			'key'      => 1,
		));
		return $items;
	}

	function my_menu_normalize_routes($routes) {
		if(is_string($routes)) $routes = preg_split('/[\s,|]+/', $routes);
		if(!is_array($routes)) return array();
		$out = array();
		foreach($routes as $r) {
			$r = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$r);
			if($r === '') continue;
			$out[$r] = TRUE;
			if(count($out) >= 12) break;
		}
		return array_keys($out);
	}

	// 清洗 JSON 配置中的菜单项；非法返回空数组，调用方回退默认项
	function my_menu_parse_items($json, $location = 'top', $key_item = 'prompts') {
		$json = trim((string)$json);
		if($json === '') return array();
		$data = function_exists('xn_json_decode') ? xn_json_decode($json) : json_decode($json, TRUE);
		if(!is_array($data)) return array();
		$out = array();
		$seen = array();
		foreach($data as $it) {
			if(!is_array($it)) continue;
			$id = isset($it['id']) ? preg_replace('/[^A-Za-z0-9_-]/', '', (string)$it['id']) : '';
			if($id === '') $id = 'item'.(count($out) + 1);
			if(isset($seen[$id])) continue;
			$label = my_menu_clip(isset($it['label']) ? $it['label'] : (isset($it['name']) ? $it['name'] : ''), 20);
			if($label === '') continue;
			$url = my_menu_url(isset($it['url']) ? $it['url'] : '', '');
			if($url === '') continue;
			$visible = array_key_exists('visible', $it) ? ((!empty($it['visible']) && $it['visible'] !== '0') ? 1 : 0) : 1;
			$icon = my_menu_icon(isset($it['icon']) ? $it['icon'] : '');
			$routes = my_menu_normalize_routes(isset($it['routes']) ? $it['routes'] : (isset($it['route']) ? $it['route'] : ''));
			$requires = isset($it['requires']) ? preg_replace('/[^A-Za-z0-9_]/', '', (string)$it['requires']) : '';
			$target = (isset($it['target']) && $it['target'] === '_blank') ? '_blank' : '';
			$key = !empty($it['key']) || $id === $key_item ? 1 : 0;
			$seen[$id] = TRUE;
			$out[] = array(
				'id'       => $id,
				'label'    => $label,
				'url'      => $url,
				'icon'     => $icon,
				'routes'   => $routes,
				'key'      => $key,
				'requires' => $requires,
				'visible'  => $visible,
				'target'   => $target,
			);
			if(count($out) >= 8) break;
		}
		return $out;
	}

	// 运行时注册队列（供其他插件在模型加载后追加）
	function my_menu_registry($location = NULL, $item = NULL) {
		static $registry = array();
		if($location === NULL) return $registry;
		if($item === NULL) {
			return isset($registry[$location]) ? $registry[$location] : array();
		}
		!isset($registry[$location]) AND $registry[$location] = array();
		$registry[$location][] = $item;
		return TRUE;
	}

	function my_menu_register($location, $item) {
		return my_menu_registry($location, $item);
	}

	function my_menu_items($location = 'top') {
		$setting = my_menu_setting();
		$key_item = $setting['key_item'];

		if($location === 'top') {
			if(empty($setting['top_enable'])) return array();
			$items = my_menu_parse_items($setting['top_items_json'], 'top', $key_item);
			if(empty($items)) $items = my_menu_default_top_items();
		} elseif($location === 'mobile_strip') {
			if(empty($setting['mobile_strip_enable'])) return array();
			$items = my_menu_parse_items($setting['mobile_items_json'], 'mobile_strip', $key_item);
			if(empty($items)) $items = my_menu_default_mobile_items();
		} else {
			$items = array();
		}

		$extra = my_menu_registry($location);
		if(!empty($extra)) $items = array_merge($items, $extra);

		$out = array();
		foreach($items as $it) {
			if(!is_array($it)) continue;
			if(array_key_exists('visible', $it) && empty($it['visible'])) continue;
			$requires = isset($it['requires']) ? trim((string)$it['requires']) : '';
			if($requires !== '' && !function_exists($requires)) continue;
			$routes = isset($it['routes']) ? my_menu_normalize_routes($it['routes']) : array();
			$out[] = array(
				'id'       => isset($it['id']) && $it['id'] !== '' ? preg_replace('/[^A-Za-z0-9_-]/', '', (string)$it['id']) : 'item'.(count($out) + 1),
				'label'    => my_menu_clip(isset($it['label']) ? $it['label'] : '', 20),
				'url'      => my_menu_url(isset($it['url']) ? $it['url'] : '', ''),
				'icon'     => my_menu_icon(isset($it['icon']) ? $it['icon'] : ''),
				'routes'   => $routes,
				'key'      => (!empty($it['key']) || (isset($it['id']) && $it['id'] === $key_item)) ? 1 : 0,
				'target'   => (isset($it['target']) && $it['target'] === '_blank') ? '_blank' : '',
			);
		}
		return $out;
	}

	function my_menu_is_active($item, $route = NULL) {
		if($route === NULL) $route = isset($GLOBALS['route']) ? (string)$GLOBALS['route'] : '';
		$route = (string)$route;
		if($route === '' || empty($item['routes'])) return FALSE;
		return in_array($route, (array)$item['routes'], TRUE);
	}

	function my_menu_render_top() {
		$items = my_menu_items('top');
		if(empty($items)) return '';
		$html = '<ul class="navbar-nav rsn-topnav me-auto" aria-label="主导航" data-menu-location="top">';
		$pos = 0;
		foreach($items as $it) {
			if($it['label'] === '' || $it['url'] === '') continue;
			$pos++;
			$active = my_menu_is_active($it);
			$classes = 'nav-item rsn-topnav-item';
			if($active) $classes .= ' active';
			if(!empty($it['key'])) $classes .= ' is-key';
			$html .= '<li class="'.my_menu_h($classes).'" data-menu-id="'.my_menu_h($it['id']).'" data-menu-routes="'.my_menu_h(implode(',', $it['routes'])).'">';
			$attrs = 'href="'.my_menu_h($it['url']).'"';
			if($active) $attrs .= ' aria-current="page"';
			if($it['target'] === '_blank') $attrs .= ' target="_blank" rel="noopener noreferrer"';
			$html .= '<a class="nav-link" '.$attrs.'>';
			$html .= '<span class="rsn-topnav-idx" aria-hidden="true">'.sprintf('%02d', $pos).'</span>';
			$html .= '<span class="rsn-topnav-label">'.my_menu_h($it['label']).'</span></a></li>';
		}
		$html .= '</ul>';
		return $html;
	}

	function my_menu_render_mobile_strip() {
		$items = my_menu_items('mobile_strip');
		if(empty($items)) return '';
		$html = '';
		$pos = 0;
		foreach($items as $it) {
			if($it['label'] === '' || $it['url'] === '') continue;
			$pos++;
			$active = my_menu_is_active($it);
			$classes = 'rsn-mtab rsn-mtab-item';
			if($active) $classes .= ' active';
			if(!empty($it['key'])) $classes .= ' is-key';
			$attrs = 'href="'.my_menu_h($it['url']).'"';
			if($active) $attrs .= ' aria-current="page"';
			if($it['target'] === '_blank') $attrs .= ' target="_blank" rel="noopener noreferrer"';
			$html .= '<a class="'.my_menu_h($classes).'" '.$attrs.' data-menu-id="'.my_menu_h($it['id']).'" data-menu-routes="'.my_menu_h(implode(',', $it['routes'])).'">';
			$html .= '<span class="rsn-mtab-idx" aria-hidden="true">'.sprintf('%02d', $pos).'</span>';
			$html .= '<span class="rsn-mtab-label">'.my_menu_h($it['label']).'</span></a>';
		}
		return $html;
	}

	function my_menu_rail_tool_key($href) {
		$href = html_entity_decode((string)$href, ENT_QUOTES, 'UTF-8');
		if(preg_match('#[?&/]([A-Za-z0-9_]+)(?:[-\.]|$)#', $href, $m)) {
			return strtolower($m[1]);
		}
		return '';
	}

	function my_menu_process_rail_tools($html) {
		$html = (string)$html;
		if($html === '') return '';

		$top_urls = array();
		foreach(my_menu_items('top') as $it) {
			if(!empty($it['url'])) $top_urls[$it['url']] = TRUE;
		}

		$setting = my_menu_setting();
		$order_list = explode(',', (string)$setting['rail_tools_order']);
		$order = array();
		foreach($order_list as $i => $k) {
			if($k !== '' && !isset($order[$k])) $order[$k] = $i;
		}

		if(!preg_match_all('#<li\b[^>]*>.*?</li>#is', $html, $m) || empty($m[0])) {
			return $html;
		}

		$items = array();
		$seq = 0;
		foreach($m[0] as $li) {
			$href = '';
			if(preg_match('#href=(["\'])(.*?)\1#i', $li, $h)) $href = html_entity_decode($h[2], ENT_QUOTES, 'UTF-8');
			if($href !== '' && isset($top_urls[$href])) continue;
			$key = my_menu_rail_tool_key($href);
			$items[] = array(
				'html' => $li,
				'rank' => isset($order[$key]) ? $order[$key] : 1000,
				'seq'  => $seq++,
			);
		}

		usort($items, function($a, $b) {
			if($a['rank'] !== $b['rank']) return $a['rank'] < $b['rank'] ? -1 : 1;
			return $a['seq'] < $b['seq'] ? -1 : ($a['seq'] > $b['seq'] ? 1 : 0);
		});

		$out = array();
		foreach($items as $it) $out[] = $it['html'];
		return implode("\n", $out);
	}

	function my_menu_filter_rail_tools($html) {
		return my_menu_process_rail_tools($html);
	}

	function my_menu_head_assets() {
		$css = function_exists('xn_asset') ? xn_asset('plugin/my_menu/view/css/menu.css') : 'plugin/my_menu/view/css/menu.css';
		$js  = function_exists('xn_asset') ? xn_asset('plugin/my_menu/view/js/menu.js') : 'plugin/my_menu/view/js/menu.js';
		return '<link rel="stylesheet" href="'.my_menu_h($css).'">'."\n"
			.'<script src="'.my_menu_h($js).'" defer></script>'."\n";
	}

	function my_menu_locations_info() {
		return array(
			'top' => array(
				'name' => '顶部主导航',
				'desc' => '顶栏编辑部索引签，默认依次为 01 首页 / 02 内容广场 / 03 提示词工坊。',
			),
			'mobile_strip' => array(
				'name' => '移动端快捷条',
				'desc' => '移动端顶部快捷频道，默认前三位为 01 首页 / 02 内容广场 / 03 提示词工坊，其后接热门与版块。',
			),
		);
	}
}
