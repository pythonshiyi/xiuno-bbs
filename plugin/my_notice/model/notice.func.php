<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * 通知中心 —— 核心数据层
 * 通知类型 type：0 系统 / 1 消息 / 2 奖励
 * 对外 API：my_notice_create / my_notice_flash / my_notice_broadcast_* 保持不变，供其它插件调用。
 */

if(!function_exists('my_notice_create')) {

	// 1. 创建通知（$content 允许含 HTML，仅信任服务端/管理员来源）
	function my_notice_create($uid, $content, $type = 0, $from_uid = 0) {
		global $time;
		$uid = intval($uid);
		if($uid <= 0) return FALSE;
		$content = (string)$content;
		if(trim($content) === '') return FALSE;
		$arr = array(
			'uid'         => $uid,
			'from_uid'    => intval($from_uid),
			'type'        => intval($type), // 0:系统, 1:消息, 2:奖励
			'content'     => $content,
			'is_read'     => 0,
			'create_date' => $time,
		);
		return db_create('my_notice', $arr);
	}

	// 2. 未读数量
	function my_notice_unread_count($uid) {
		$uid = intval($uid);
		if($uid <= 0) return 0;
		return intval(db_count('my_notice', array('uid' => $uid, 'is_read' => 0)));
	}

	// 3. 读取单条（用于归属校验）
	function my_notice_read_one($nid) {
		$nid = intval($nid);
		if($nid <= 0) return array();
		return db_find_one('my_notice', array('nid' => $nid));
	}

	// 4. 标记为已读（$uid > 0 时校验归属，防止越权）
	function my_notice_read_set($nid, $is_read = 1, $uid = 0) {
		$nid = intval($nid);
		$cond = array('nid' => $nid);
		if(intval($uid) > 0) $cond['uid'] = intval($uid);
		return db_update('my_notice', $cond, array('is_read' => intval($is_read) ? 1 : 0));
	}

	// 5. 全部标记为已读
	function my_notice_read_all($uid) {
		$uid = intval($uid);
		if($uid <= 0) return 0;
		return db_update('my_notice', array('uid' => $uid, 'is_read' => 0), array('is_read' => 1));
	}

	// 6. 删除通知（$uid > 0 时校验归属，防止越权）
	function my_notice_delete($nid, $uid = 0) {
		$nid = intval($nid);
		if($nid <= 0) return FALSE;
		$cond = array('nid' => $nid);
		if(intval($uid) > 0) $cond['uid'] = intval($uid);
		return db_delete('my_notice', $cond);
	}

	// 7. 查找通知列表（支持分页 / 条件）
	function my_notice_find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20) {
		return db_find('my_notice', $cond, $orderby, $page, $pagesize);
	}

	// 8. 统计数量（分页用）
	function my_notice_count($cond = array()) {
		return intval(db_count('my_notice', $cond));
	}

	// 9. 通知类型标签 / 颜色
	function my_notice_types() {
		return array(
			0 => array('name' => '系统', 'key' => 'system'),
			1 => array('name' => '消息', 'key' => 'info'),
			2 => array('name' => '奖励', 'key' => 'success'),
		);
	}
	function my_notice_type_meta($type) {
		$map = my_notice_types();
		$type = intval($type);
		return isset($map[$type]) ? $map[$type] : $map[0];
	}

	// 10. 安全输出：内容默认转义，白名单放行少量标签（服务端内容源）
	function my_notice_content_html($content, $allow_html = TRUE) {
		$content = (string)$content;
		if(!$allow_html) return htmlspecialchars($content, ENT_QUOTES);
		// 使用 xn_html_safe 进行属性级白名单过滤，避免 strip_tags 保留危险属性（如 href="javascript:"）
		if(function_exists('xn_html_safe')) {
			$safe = xn_html_safe($content, array());
			return $safe === FALSE ? htmlspecialchars($content, ENT_QUOTES) : $safe;
		}
		return htmlspecialchars($content, ENT_QUOTES);
	}

	// 11. 发送即时提示 (Flash Message)：用 urlencode 保证中文/特殊字符安全
	if(!function_exists('my_notice_flash')) {
		function my_notice_flash($message, $type = 'success') {
			global $time;
			$message = (string)$message;
			$allowed = array('success', 'error', 'info', 'warning', 'system');
			$type = in_array($type, $allowed, TRUE) ? $type : 'success';
			// 用 base64 编码避免 cookie 分隔符/编码问题；JSON 承载 type
			$payload = base64_encode(json_encode(array('m' => $message, 't' => $type), JSON_UNESCAPED_UNICODE));
			setcookie('my_notice_flash', $payload, $time + 60, '/');
		}
	}
}
