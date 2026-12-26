<?php
// ============================================================
// Resonance (棱镜) · build pipeline
// ------------------------------------------------------------
// CSS:  src/css/*.css                -> view/css/resonance.css (+ .min.css)
// JS:   按页面拆分，减小首屏体积：
//   core     -> view/js/resonance.js         （运行时 + 全站通用岛 + covers）
//   content  -> view/js/resonance.content.js （帖子页：正文/灯箱/目录/进度/摘要/链接预览…）
//   list     -> view/js/resonance.list.js    （列表页：视图切换 / 滚动渐显）
// 写入 view/assets.json（内容哈希用于缓存失效）。
//
// CLI:   php build.php
// Admin: route/rebuild.php  (?themerebuild.htm)
// ============================================================

!defined('DEBUG') AND define('DEBUG', 0);

function resonance_build() {
	$base = __DIR__;
	$srcCss = $base . '/src/css';
	$a = array();

	// 构建锁：避免并发触发（后台重建按钮 / CLI）导致产物写坏
	$lock = @fopen($base . '/view/.build.lock', 'c');
	$lock && @flock($lock, LOCK_EX);

	// make the version constant available (safe if already loaded)
	if (!defined('THEME_RESONANCE_VERSION')) {
		!defined('DEBUG') AND define('DEBUG', 0);
		$mf = $base . '/model/theme.func.php';
		if (is_file($mf)) include_once $mf;
	}

	// ---------- CSS ----------
	$css = '';
	$header = $srcCss . '/_header.css';
	if (is_file($header)) $css .= rtrim(file_get_contents($header)) . "\n\n";
	$files = glob($srcCss . '/[0-9][0-9]-*.css');
	sort($files, SORT_STRING);
	foreach ($files as $f) {
		$css .= "/* ---- " . basename($f) . " ---- */\n" . rtrim(file_get_contents($f)) . "\n\n";
	}
	$a['css_files'] = count($files) + ($header ? 1 : 0);
	$a['css_bytes'] = strlen($css);

	// ---------- JS（拆分 core / content / list） ----------
	$contentIslands = array('ai-summary', 'lightbox', 'link-preview', 'player', 'progress', 'quick-reply', 'reading', 'share', 'thread-tools');
	$listIslands    = array('motion', 'view-modes');
	// 其余岛（nav/theme/personalize/command/instant-nav/pwa/user-menu/covers 及未知）统一进 core，保证不丢功能

	$jsCore = '';
	$jsContent = '';
	$jsList = '';

	$core = $base . '/src/js/core.js';
	if (is_file($core)) $jsCore .= rtrim(file_get_contents($core)) . "\n\n";

	// lib（highlight 等）：随 core 加载，供 content 等岛使用
	$libs = glob($base . '/src/js/lib/*.js');
	sort($libs, SORT_STRING);
	foreach ($libs as $f) {
		$jsCore .= "/* ---- lib/" . basename($f) . " ---- */\n" . rtrim(file_get_contents($f)) . "\n\n";
	}

	$islands = glob($base . '/src/js/islands/*.js');
	sort($islands, SORT_STRING);
	foreach ($islands as $f) {
		$name = basename($f, '.js');
		$block = "/* ---- islands/" . basename($f) . " ---- */\n" . rtrim(file_get_contents($f)) . "\n\n";
		if (in_array($name, $contentIslands, TRUE)) {
			$jsContent .= $block;
		} elseif (in_array($name, $listIslands, TRUE)) {
			$jsList .= $block;
		} else {
			$jsCore .= $block;
		}
	}

	// bootstrap：每个 bundle 末尾挂载（mountAll 幂等，重复挂载安全）
	$bootstrap = "/* ---- bootstrap ---- */\n"
		. "(function () {\n"
		. "\tvar A = window.Resonance;\n"
		. "\tif (!A) return;\n"
		. "\tfunction go() { A.mountAll(document); }\n"
		. "\tif (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();\n"
		. "})();\n";
	$jsCore .= $bootstrap;
	if ($jsContent !== '') $jsContent .= $bootstrap;
	if ($jsList !== '') $jsList .= $bootstrap;

	$a['js_files'] = count($islands) + count($libs) + 1;
	$a['js_bytes'] = strlen($jsCore) + strlen($jsContent) + strlen($jsList);

	// ---------- write ----------
	$cssOut = $base . '/view/css/resonance.css';
	$r1 = file_put_contents($cssOut, $css);
	$a['css_written'] = $r1;

	file_put_contents($base . '/view/js/resonance.js', $jsCore);
	file_put_contents($base . '/view/js/resonance.content.js', $jsContent);
	file_put_contents($base . '/view/js/resonance.list.js', $jsList);
	@unlink($base . '/view/js/resonance.min.js');

	// conservative minification (CSS only; JS 直接由服务器 gzip)
	file_put_contents($base . '/view/css/resonance.min.css', resonance_min_css($css));

	// ---------- manifest ----------
	$manifest = array(
		'name'     => 'Resonance',
		'version'  => defined('THEME_RESONANCE_VERSION') ? THEME_RESONANCE_VERSION : 'dev',
		'built_at' => date('Y-m-d H:i:s'),
		'hash'     => substr(md5($css . '|' . $jsCore . '|' . $jsContent . '|' . $jsList), 0, 10),
		'css'      => 'plugin/theme_resonance/view/css/resonance.css',
		'js'       => 'plugin/theme_resonance/view/js/resonance.js',
	);
	file_put_contents($base . '/view/assets.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
	$a['manifest'] = $manifest;

	$lock && (@flock($lock, LOCK_UN) || TRUE) && @fclose($lock);
	return $a;
}

// Conservative CSS minifier: strip comments and redundant whitespace.
function resonance_min_css($css) {
	$css = preg_replace('#/\*.*?\*/#s', '', $css);
	$css = preg_replace('#\s+#', ' ', $css);
	$css = str_replace(array(' {', '{ ', ' }', '} ', '; ', ' ;', ': ', ' ,', ', ', ' > ', '> '), array('{', '{', '}', '}', ';', ';', ':', ',', ',', '>', '>'), $css);
	return trim($css);
}

if (PHP_SAPI === 'cli' && realpath($argv[0]) === realpath(__FILE__)) {
	$r = resonance_build();
	echo "Resonance build complete\n";
	echo "  CSS: {$r['css_files']} files, {$r['css_bytes']} bytes -> view/css/resonance.css\n";
	echo "  JS : {$r['js_files']} files, {$r['js_bytes']} bytes (core + content + list)\n";
	echo "  hash: {$r['manifest']['hash']}\n";
}
