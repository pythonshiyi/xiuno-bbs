<?php
!defined('DEBUG') AND exit('Forbidden.');

// Resonance —— PWA Manifest
$setting = theme_resonance_setting();
if(empty($setting['enable_pwa'])) message(-1, 'PWA 已关闭');
$accent = theme_resonance_color(isset($setting['accent_color_light']) ? $setting['accent_color_light'] : '#4f46e5', '#4f46e5');
$base = rtrim(http_url_path(), '/');
$name = strip_tags($conf['sitename']);
$short = function_exists('mb_substr') ? mb_substr($name, 0, 12, 'UTF-8') : substr($name, 0, 12);

$logo = !empty($setting['logo_url']) ? $setting['logo_url'] : 'view/img/logo.png';
if(!preg_match('#^https?://#i', $logo)) $logo = $base . '/' . ltrim($logo, '/');

$manifest = array(
	'name'             => $name,
	'short_name'       => $short,
	'description'      => strip_tags($conf['sitebrief']),
	'start_url'        => $base . '/',
	'scope'            => $base . '/',
	'display'          => 'standalone',
	'background_color' => '#f4f5f8',
	'theme_color'      => $accent,
	'icons'            => array(
		array('src' => $base . '/view/img/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'),
		array('src' => $base . '/view/img/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'),
		array('src' => $base . '/view/img/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'),
	),
);

header('Content-Type: application/manifest+json; charset=utf-8');
echo json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
