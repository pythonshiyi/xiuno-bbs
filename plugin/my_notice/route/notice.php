<?php
!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// 引入 model
include_once APP_PATH.'plugin/my_notice/model/notice.func.php';

/*
 * 通知中心路由
 *   ?notice.htm                 通知列表页（需登录）
 *   ?notice-unread.htm          未读数（JSON）
 *   ?notice-listdata-{page}.htm 通知列表数据（JSON，供面板分页拉取）
 *   ?notice-read-{nid}.htm      单条已读 / ?notice-read.htm 全部已读
 *   ?notice-delete-{nid}.htm    删除单条
 *   ?notice-broadcast_list.htm  当前有效全站公告（JSON）
 */

if($action == 'broadcast_list') {
	include_once APP_PATH.'plugin/my_notice/model/notice_broadcast.func.php';
	if(function_exists('my_notice_broadcast_find_active')) {
		$list = my_notice_broadcast_find_active();
		// 只暴露必要字段
		$out = array();
		foreach((array)$list as $b) {
			$out[] = array(
				'bid'     => intval($b['bid']),
				'message' => $b['message'],
				'type'    => $b['type'],
			);
		}
		message(0, $out);
	}
	message(0, array());

} elseif($action == 'unread') {
	if(empty($uid)) message(0, array('data' => 0));
	message(0, array('data' => my_notice_unread_count($uid)));

} elseif($action == 'listdata') {
	if(empty($uid)) message(1, '请先登录');
	$page = max(1, intval(param(2, 1)));
	$pagesize = 15;
	$cond = array('uid' => $uid);
	$total = my_notice_count($cond);
	$noticelist = my_notice_find($cond, array('nid' => -1), $page, $pagesize);
	$types = my_notice_types();
	$out = array();
	foreach((array)$noticelist as $n) {
		$tm = my_notice_type_meta($n['type']);
		$out[] = array(
			'nid'      => intval($n['nid']),
			'type'     => intval($n['type']),
			'type_name'=> $tm['name'],
			'type_key' => $tm['key'],
			'content'  => my_notice_content_html($n['content'], TRUE),
			'is_read'  => intval($n['is_read']),
			'time'     => intval($n['create_date']),
			'time_str' => date('Y-m-d H:i', intval($n['create_date'])),
		);
	}
	message(0, array(
		'list'       => $out,
		'total'      => $total,
		'page'       => $page,
		'pagesize'   => $pagesize,
		'total_page' => $pagesize > 0 ? ceil($total / $pagesize) : 1,
		'unread'     => my_notice_unread_count($uid),
	));

} elseif($action == 'read') {
	if(empty($uid)) message(1, '请先登录');
	xn_csrf_check();
	$nid = intval(param(2, 0));
	if($nid) {
		$notice = my_notice_read_one($nid);
		if(empty($notice) || intval($notice['uid']) !== intval($uid)) message(1, '通知不存在或无权操作');
		my_notice_read_set($nid, 1, $uid);
		message(0, '已读');
	} else {
		my_notice_read_all($uid);
		message(0, '全部已读');
	}

} elseif($action == 'delete') {
	if(empty($uid)) message(1, '请先登录');
	xn_csrf_check();
	$nid = intval(param(2, 0));
	if($nid <= 0) message(1, '参数错误');
	$notice = my_notice_read_one($nid);
	if(empty($notice) || intval($notice['uid']) !== intval($uid)) message(1, '通知不存在或无权操作');
	my_notice_delete($nid, $uid);
	message(0, '删除成功');

} else {
	// 通知列表页
	if(empty($uid)) message(-1, '请先登录后查看通知');

	$page = max(1, intval(param(2, 1)));
	$pagesize = 20;
	$cond = array('uid' => $uid);
	$total = my_notice_count($cond);
	$noticelist = my_notice_find($cond, array('nid' => -1), $page, $pagesize);
	$pagination = pagination(url("notice-list-{page}"), $total, $page, $pagesize);

	$header['title'] = '通知中心 - '.$conf['sitename'];

	include _include(APP_PATH.'plugin/my_notice/view/htm/notice_list.htm');
}

?>
