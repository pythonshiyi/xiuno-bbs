<?php
!defined('DEBUG') AND exit('Forbidden.');

// ============================================================
// Resonance 主题 —— 侧栏排序持久化接口（管理员专属）
// GET  ?theme-resonance-sidebar-order.htm  -> 读取已保存的排序
// POST 同地址 order=[...]                  -> 保存排序（需 gid=1 且 CSRF 校验）
// ============================================================

$is_admin = (isset($gid) && intval($gid) === 1);

$data = kv_get('theme_resonance_sidebar_order');
if(!is_array($data)) $data = array();

if($method == 'GET') {
	// 权威排序对所有访客开放（仅卡片 ID 列表，不含敏感信息），保证全站布局一致。
	message(0, array('order' => array_values($data)));
}

// ---------- 写操作 ----------
if(!$is_admin) {
	message(-1, '仅管理员可调整侧栏排序');
}

// POST 已在 index.inc.php 全局完成 CSRF 校验，此处再做一次防御性校验。
if(function_exists('xn_csrf_verify') && !xn_csrf_verify()) {
	message(-1, '安全校验失败，请刷新页面后重试。');
}

$order_json = param('order', '', FALSE);
$order = json_decode((string)$order_json, TRUE);
if(!is_array($order)) {
	message(-1, '排序数据格式错误');
}

// 清洗：仅保留合法标识符，去重，限制条目数量，防止脏数据写入。
$clean = array();
foreach($order as $id) {
	if(!is_string($id)) continue;
	$id = trim($id);
	if($id === '' || strlen($id) > 64) continue;
	if(!preg_match('/^[A-Za-z0-9_-]+$/', $id)) continue;
	if(isset($clean[$id])) continue;
	$clean[$id] = TRUE;
	if(count($clean) >= 50) break;
}

kv_set('theme_resonance_sidebar_order', array_keys($clean));
message(0, '侧栏排序已保存');
