<?php

!defined('DEBUG') AND exit('Access Denied.');

$custom_action = param('custom_action');

if($custom_action == 'broadcast') {
    if($method == 'POST') {
        include_once APP_PATH.'plugin/my_notice/model/notice_broadcast.func.php';

        $message = param('message', '', FALSE); // Allow HTML
        $type = param('type');
        $hours = intval(param('hours', 24));
        $priority = intval(param('priority', 100));

        if(trim($message) === '') message(1, '公告内容不能为空');
        $allowed_types = array('info', 'success', 'warning', 'error', 'system');
        if(!in_array($type, $allowed_types, TRUE)) $type = 'info';

        $start_time = time();
        $end_time = $hours > 0 ? $start_time + ($hours * 3600) : 0; // 0 = 永久

        my_notice_broadcast_create($message, $type, $start_time, $end_time, $priority, 'admin');
        message(0, '全站公告已发布');
    }
} elseif($custom_action == 'broadcast_delete') {
    if($method == 'POST') {
        include_once APP_PATH.'plugin/my_notice/model/notice_broadcast.func.php';
        $bid = intval(param('bid'));
        if($bid <= 0) message(1, '参数错误');
        my_notice_broadcast_delete($bid);
        message(0, '公告已删除');
    }
} elseif($custom_action == 'save_setting') {
    if($method == 'POST') {
        
        // 保存设置
        $duration = max(1000, intval(param('duration', 5000)));
        $position = param('position');
        $allowed_pos = array('top', 'center', 'bottom');
        if(!in_array($position, $allowed_pos, TRUE)) $position = 'top';
        $enable_credits = param('enable_credits', 0); // Default to 0 if not present (unchecked checkbox)
        $poll_interval = max(5000, intval(param('poll_interval', 30000)));

        $setting = array(
            'duration' => $duration,
            'position' => $position,
            'enable_credits' => $enable_credits,
            'poll_interval' => $poll_interval,
        );

        kv_set('my_notice_setting', $setting);

        message(0, '设置保存成功');
    }
} else {
    // Default setting page logic
    if($method == 'GET') {
        
        // 读取设置
        $setting = kv_get('my_notice_setting');
        if(empty($setting)) {
            $setting = array(
                'duration' => 5000,
                'position' => 'top', // top, center, bottom
                'enable_credits' => 1,
            );
        }
        
        // 全站公告列表（含历史，管理用）
        include_once APP_PATH.'plugin/my_notice/model/notice_broadcast.func.php';
        $broadcast_source = param('source', ''); // admin / alchemy / '' = 全部
        $broadcastlist = array();
        $broadcast_counts = array();
        if(function_exists('my_notice_broadcast_all')) {
            $broadcastlist = my_notice_broadcast_all(50, $broadcast_source);
        }
        if(function_exists('my_notice_broadcast_source_counts')) {
            $broadcast_counts = my_notice_broadcast_source_counts();
        }

        // 显示表单
        include _include(APP_PATH.'plugin/my_notice/view/htm/setting.htm');
    }
}

?>
