<?php

!defined('DEBUG') AND exit('Access Denied.');

// 安全引入积分模型（后台 model 可能尚未加载）
if(!function_exists('my_credits_update')) {
    $model_file = APP_PATH.'plugin/my_credits/model/credits.func.php';
    is_file($model_file) AND include_once $model_file;
}

$action = param(3);
if(empty($action)) $action = 'setting';

if($action == 'setting') {

    if($method == 'GET') {
        $setting = my_credits_setting();
        $stats = my_credits_global_stats();
        include _include(APP_PATH.'plugin/my_credits/view/htm/setting.htm');
        exit;
    }

    // 保存设置
    $defaults = my_credits_defaults();

    $credits_name = trim((string)param('credits_name', '', FALSE));
    $credits_unit = trim((string)param('credits_unit', '', FALSE));
    if($credits_name === '' || $credits_unit === '') {
        message(-1, '积分名称和单位不能为空');
    }

    $credit_icon = trim((string)param('credits_icon', '', FALSE));
    $credit_icon = preg_match('/^[A-Za-z0-9_\- ]+$/', $credit_icon) ? $credit_icon : $defaults['credits_icon'];

    $setting = array(
        'credits_name'    => mb_substr($credits_name, 0, 20),
        'credits_unit'    => mb_substr($credits_unit, 0, 10),
        'credits_icon'    => $credit_icon,
        'policy_register' => intval(param('policy_register', 0)),
        'policy_login'    => intval(param('policy_login', 0)),
        'policy_thread'   => intval(param('policy_thread', 0)),
        'policy_post'     => intval(param('policy_post', 0)),
        'policy_digest'   => intval(param('policy_digest', 0)),
        'policy_top'      => intval(param('policy_top', 0)),
        'daily_thread_max'=> max(0, intval(param('daily_thread_max', 0))),
        'daily_post_max'  => max(0, intval(param('daily_post_max', 0))),
        'notify'          => param('notify') ? 1 : 0,
        'log_keep_days'   => max(0, intval(param('log_keep_days', 0))),
        'inflation_warn_percent' => max(1, min(100, intval(param('inflation_warn_percent', 70)))),
        // 每日任务
        'task_checkin_on'      => param('task_checkin_on') ? 1 : 0,
        'task_checkin_credits' => max(0, min(100000, intval(param('task_checkin_credits', 5)))),
        'task_login_on'        => param('task_login_on') ? 1 : 0,
        'task_login_credits'   => max(0, min(100000, intval(param('task_login_credits', 3)))),
        'task_thread_on'       => param('task_thread_on') ? 1 : 0,
        'task_thread_credits'  => max(0, min(100000, intval(param('task_thread_credits', 5)))),
        'task_post_on'         => param('task_post_on') ? 1 : 0,
        'task_post_credits'    => max(0, min(100000, intval(param('task_post_credits', 5)))),
        'task_post_target'     => max(1, min(100, intval(param('task_post_target', 3)))),
        // 转赠
        'transfer_on'          => param('transfer_on') ? 1 : 0,
        'transfer_min'         => max(1, intval(param('transfer_min', 1))),
        'transfer_fee_percent' => max(0, min(100, floatval(param('transfer_fee_percent', 0)))),
        'transfer_daily_max'   => max(0, intval(param('transfer_daily_max', 0))),
    );

    kv_set('my_credits_setting', $setting);
    message(0, '设置保存成功');

} elseif($action == 'list') {

    $page = max(1, intval(param(4, 1)));
    $pagesize = 30;

    $filter_uid = intval(param('uid'));
    $filter_username = trim((string)param('username', '', FALSE));
    if($filter_uid <= 0 && $filter_username !== '') {
        $u = user_read_by_username($filter_username);
        $filter_uid = $u ? intval($u['uid']) : -1;
    }
    $filter_type = trim((string)param('type', '', FALSE));
    $types = my_credits_type_labels();
    if(!isset($types[$filter_type])) $filter_type = '';
    $filter_keyword = trim((string)param('keyword', '', FALSE));

    $cond = array();
    if($filter_uid > 0) $cond['uid'] = $filter_uid;
    elseif($filter_uid < 0) $cond['uid'] = -1;
    if($filter_type !== '') $cond['type'] = $filter_type;
    if($filter_keyword !== '') $cond['message'] = array('LIKE' => $filter_keyword);

    $total = my_credits_log_count($cond);
    $loglist = my_credits_log_find($cond, array('logid'=>-1), $page, $pagesize);

    $url_args = array();
    $filter_uid > 0 AND $url_args['uid'] = $filter_uid;
    $filter_type !== '' AND $url_args['type'] = $filter_type;
    $filter_keyword !== '' AND $url_args['keyword'] = $filter_keyword;
    $pagination = pagination(url("plugin-setting-my_credits-list-{page}", $url_args), $total, $page, $pagesize);

    if($loglist) {
        $uids = arrlist_values($loglist, 'uid');
        $userlist = $uids ? user_find_by_uids(implode(',', $uids)) : array();
    } else {
        $userlist = array();
    }

    // 当前筛选条件下的收支汇总
    global $db;
    $tablepre = $db->tablepre;
    $condadd = db_cond_to_sqladd($cond);
    $stat = db_sql_find_one("SELECT COUNT(*) AS cnt,
        SUM(CASE WHEN credits > 0 THEN credits ELSE 0 END) AS income,
        SUM(CASE WHEN credits < 0 THEN -credits ELSE 0 END) AS outcome
        FROM `{$tablepre}user_credits_log` $condadd");
    if(!$stat) $stat = array('cnt'=>0, 'income'=>0, 'outcome'=>0);

    $stats = my_credits_global_stats();
    $inflation = my_credits_inflation_stats(7);
    $top_balances = my_credits_top_balances(8);
    $setting = my_credits_setting();
    include _include(APP_PATH.'plugin/my_credits/view/htm/setting_list.htm');

} elseif($action == 'redeem') {

    if($method == 'POST') {
        $do = trim((string)param('do', '', FALSE));
        if($do === 'create') {
            $r = my_credits_redeem_create(
                intval(param('credits', 0)),
                max(0, intval(param('max_uses', 1))),
                max(0, intval(param('expire_days', 0))),
                trim((string)param('note', '', FALSE))
            );
            empty($r['ok']) AND message(-1, !empty($r['error']) ? $r['error'] : '生成失败');
            message(0, '已生成兑换码：'.$r['code']);
        } elseif($do === 'delete') {
            my_credits_redeem_delete(intval(param('id', 0))) OR message(-1, '兑换码不存在');
            message(0, '已删除');
        } elseif($do === 'toggle') {
            my_credits_redeem_toggle(intval(param('id', 0)), param('enabled') ? 1 : 0);
            message(0, '已更新状态');
        }
        message(-1, '未知操作');
    }

    $page = max(1, intval(param(4, 1)));
    $pagesize = 30;
    $total = my_credits_redeem_count();
    $list = my_credits_redeem_list($page, $pagesize);
    $pagination = pagination(url('plugin-setting-my_credits-redeem-{page}'), $total, $page, $pagesize);
    include _include(APP_PATH.'plugin/my_credits/view/htm/redeem.htm');

} elseif($action == 'adjust') {

    // 手动调整用户积分
    if($method != 'POST') message(-1, '非法请求');

    $target_uid = intval(param('uid'));
    $username = trim((string)param('username', '', FALSE));
    if($target_uid <= 0 && $username !== '') {
        $u = user_read_by_username($username);
        $target_uid = $u ? intval($u['uid']) : 0;
    }
    if($target_uid <= 0) message(-1, '请填写有效的用户 UID 或用户名');

    $target = user_read($target_uid);
    if(empty($target)) message(-1, '用户不存在');

    $amount = intval(param('amount'));
    if($amount === 0) message(-1, '变动数额不能为 0');

    $reason = trim((string)param('reason', '', FALSE));
    $reason === '' AND $reason = '未填写原因';
    mb_strlen($reason) > 100 AND $reason = mb_substr($reason, 0, 100);

    $before = my_credits_balance($target_uid, TRUE);
    $operator_uid = intval(isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0);
    $ok = my_credits_update($target_uid, $amount, '管理员调整：'.$reason, FALSE, 'admin', '', $operator_uid);
    if(!$ok) message(-1, '调整失败，请稍后重试');
    $after = my_credits_balance($target_uid, TRUE);
    $actual = $after - $before;
    $msg = '操作成功，'.$target['username'].' 当前余额：'.$after;
    if($actual !== $amount) {
        $msg .= '（实际变动 '.($actual > 0 ? '+' : '').$actual.'，负向调整已按 0 封顶）';
    }
    message(0, $msg);

} elseif($action == 'clean') {

    // 清理历史流水
    if($method != 'POST') message(-1, '非法请求');
    $days = intval(param('days'));
    if($days <= 0) message(-1, '请输入有效的天数（大于 0）');

    $rows = my_credits_log_clean($days);
    message(0, '已清理 '.(int)$rows.' 条历史流水（'.$days.' 天前）');
}
