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
        include _include(APP_PATH.'plugin/my_credits/view/htm/setting.htm');
        exit;
    }

    // 保存设置
    $defaults = my_credits_defaults();

    $credits_name = trim(param('credits_name', '', FALSE));
    $credits_unit = trim(param('credits_unit', '', FALSE));
    if($credits_name === '' || $credits_unit === '') {
        message(-1, '积分名称和单位不能为空');
    }

    $credit_icon = trim(param('credits_icon', '', FALSE));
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
        'notify'          => param('notify') ? 1 : 0,
        'log_keep_days'   => max(0, intval(param('log_keep_days', 0))),
    );

    kv_set('my_credits_setting', $setting);
    message(0, '设置保存成功');

} elseif($action == 'list') {

    $page = max(1, intval(param(4, 1)));
    $pagesize = 20;
    $filter_uid = intval(param('uid'));

    $cond = array();
    $filter_uid AND $cond['uid'] = $filter_uid;

    $total = my_credits_log_count($cond);
    $loglist = my_credits_log_find($cond, array('logid'=>-1), $page, $pagesize);

    $pagination = pagination(url("plugin-setting-my_credits-list-{page}", $filter_uid ? array('uid'=>$filter_uid) : array()), $total, $page, $pagesize);

    if($loglist) {
        $uids = arrlist_values($loglist, 'uid');
        $userlist = $uids ? user_find_by_uids(implode(',', $uids)) : array();
    } else {
        $userlist = array();
    }

    // 汇总统计（收入 / 支出）
    global $db;
    $tablepre = $db->tablepre;
    $where = $filter_uid ? "WHERE uid=".intval($filter_uid) : '';
    $stat = db_sql_find_one("SELECT COUNT(*) AS cnt,
        SUM(CASE WHEN credits > 0 THEN credits ELSE 0 END) AS income,
        SUM(CASE WHEN credits < 0 THEN -credits ELSE 0 END) AS outcome
        FROM `{$tablepre}user_credits_log` $where");
    $stat = $stat ? $stat : array('cnt'=>0, 'income'=>0, 'outcome'=>0);

    $setting = my_credits_setting();
    include _include(APP_PATH.'plugin/my_credits/view/htm/setting_list.htm');

} elseif($action == 'adjust') {

    // 手动调整用户积分
    if($method != 'POST') message(-1, '非法请求');

    $target_uid = intval(param('uid'));
    $username = trim(param('username', '', FALSE));
    if($target_uid <= 0 && $username !== '') {
        $u = user_read_by_username($username);
        $target_uid = $u ? intval($u['uid']) : 0;
    }
    if($target_uid <= 0) message(-1, '请填写有效的用户 UID 或用户名');

    $target = user_read($target_uid);
    if(empty($target)) message(-1, '用户不存在');

    $amount = intval(param('amount'));
    if($amount === 0) message(-1, '变动数额不能为 0');

    $reason = trim(param('reason', '', FALSE));
    $reason === '' AND $reason = '未填写原因';
    mb_strlen($reason) > 100 AND $reason = mb_substr($reason, 0, 100);

    my_credits_update($target_uid, $amount, '管理员调整：'.$reason, FALSE);
    message(0, '操作成功，'.$target['username'].' 当前余额：'.my_credits_balance($target_uid));

} elseif($action == 'clean') {

    // 清理历史流水
    if($method != 'POST') message(-1, '非法请求');
    $days = intval(param('days'));
    if($days <= 0) message(-1, '请输入有效的天数（大于 0）');

    $rows = my_credits_log_clean($days);
    message(0, '已清理 '.(int)$rows.' 条历史流水（'.$days.' 天前）');
}
