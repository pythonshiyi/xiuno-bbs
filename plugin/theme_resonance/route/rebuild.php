<?php
!defined('DEBUG') AND exit('Forbidden.');

// ============================================================
// Resonance (棱镜) —— 主题资源重编译接口（管理员专属）
// GET  ?themerebuild.htm  重新构建 src/ -> view/ 资产，并清理主题相关编译缓存
// ============================================================

global $conf;

if(!isset($gid) || intval($gid) !== 1) {
	message(-1, '仅管理员可重建主题资源');
}

if($method !== 'POST') {
	message(-1, '请通过后台「重建」按钮操作。');
}
if(function_exists('xn_csrf_verify') && !xn_csrf_verify()) {
	message(-1, '安全校验失败，请刷新页面后重试。');
}

$build = APP_PATH.'plugin/theme_resonance/build.php';
if(!is_file($build)) {
	message(-1, '未找到 build.php');
}
include_once $build;
if(!function_exists('resonance_build')) {
	message(-1, '构建函数不可用');
}

$result = resonance_build();

// 清理与本主题相关的编译产物（hook / model / route），避免旧缓存导致改动不生效。
$tmp = isset($conf['tmp_path']) ? $conf['tmp_path'] : './tmp/';
$patterns = array(
	$tmp.'plugin_theme_resonance_*',
	$tmp.'view_htm_header.inc.htm',
	$tmp.'view_htm_footer.inc.htm',
	$tmp.'model.min.php',
);
$cleared = 0;
foreach($patterns as $p) {
	$files = glob($p);
	if(!$files) continue;
	foreach($files as $f) {
		if(is_file($f) && @unlink($f)) $cleared++;
	}
}

message(0, array(
	'message'   => '主题资源已重建，编译缓存已清理（'.$cleared.' 个文件）。',
	'css'       => $result['css_bytes'].' bytes',
	'js'        => $result['js_bytes'].' bytes',
	'hash'      => $result['manifest']['hash'],
	'built_at'  => $result['manifest']['built_at'],
));
