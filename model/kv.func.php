<?php

// 如果环境支持，可以直接改为 redis get() set() 持久存储相关 API，提高速度。


// 请求内静态缓存（用全局变量，便于 kv_delete 失效）
$g_kv_static = array();

// 无缓存
function kv__get($k) {
	$arr = db_find_one('kv', array('k'=>$k));
	if(empty($arr)) return NULL;
	// 过期则清理并视为不存在
	if(!empty($arr['expiry']) && $arr['expiry'] < time()) {
		db_delete('kv', array('k'=>$k));
		return NULL;
	}
	return xn_json_decode($arr['v']);
}
function kv_get($k) {
	global $g_kv_static;
	strlen($k) > 32 AND $k = md5($k);
	if(!array_key_exists($k, $g_kv_static)) {
		$g_kv_static[$k] = kv__get($k);
	}
	return $g_kv_static[$k];
}
function kv_set($k, $v, $life = 0) {
	global $g_kv_static;
	strlen($k) > 32 AND $k = md5($k);
	$arr = array(
		'k'=>$k,
		'v'=>xn_json_encode($v),
		'expiry'=>$life ? (time() + intval($life)) : 0,
	);
	$r = db_replace('kv', $arr);
	if($r !== FALSE) {
		// 已过期（$life<0）的写入不应留在请求内缓存
		if($life && $life < 0) {
			unset($g_kv_static[$k]);
		} else {
			$g_kv_static[$k] = $v;
		}
	}
	return $r;
}
function kv_delete($k) {
	global $g_kv_static;
	strlen($k) > 32 AND $k = md5($k);
	unset($g_kv_static[$k]);
	$r = db_delete('kv', array('k'=>$k));
	return $r;
}



// --------------------> kv + cache
function kv_cache_get($k) {
	$r = cache_get($k);
	if($r === NULL) {
		$r = kv_get($k);
	}
	return $r;
}
function kv_cache_set($k, $v, $life = 0) {
	cache_set($k, $v, $life);
	$r = kv_set($k, $v);
	return $r;
}
function kv_cache_delete($k) {
	cache_delete($k);
	$r = kv_delete($k);
	return $r;
}



// ------------> kv + cache + setting
$g_setting = FALSE;
function setting_get($k) {
	global $g_setting;
	$g_setting === FALSE AND $g_setting = kv_cache_get('setting', $g_setting);
	empty($g_setting) AND $g_setting = array();
	return array_value($g_setting, $k, NULL);
}
// 全站的设置，全局变量 $g_setting = array();
function setting_set($k, $v) {
	global $g_setting;
	$g_setting === FALSE AND $g_setting = kv_cache_get('setting', $g_setting);
	empty($g_setting) AND $g_setting = array();
	$g_setting[$k] = $v;
	return kv_cache_set('setting', $g_setting);
}
function setting_delete($k) {
	global $g_setting;
	$g_setting === FALSE AND $g_setting = kv_cache_get('setting', $g_setting);
	empty($g_setting) AND $g_setting = array();
	if(isset($g_setting[$k])) unset($g_setting[$k]);
	kv_cache_set('setting', $g_setting);
	return TRUE;
}

?>