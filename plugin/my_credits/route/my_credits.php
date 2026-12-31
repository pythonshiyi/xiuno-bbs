<?php

!defined('DEBUG') AND exit('Access Denied.');

$user = user_read($uid);
if(empty($user)) {
    message(-1, '请先登录');
}
if($user['gid'] == 7) {
    message(-1, '您的账号已被封禁，无法查看积分');
}

$setting = my_credits_setting();
$unit = isset($setting['credits_unit']) ? $setting['credits_unit'] : '分';

// ---------- POST：每日任务领取 / 转赠 / 兑换码 ----------
if($method == 'POST') {
    $do = trim((string)param('do', '', FALSE));
    if($do === 'task_claim') {
        $r = my_credits_task_claim($uid, (string)param('task', '', FALSE));
        empty($r['ok']) AND message(-1, isset($r['error']) ? $r['error'] : '领取失败');
        message(0, '领取成功：+'.intval($r['credits']).' '.$unit.'，当前余额 '.intval($r['balance']));
    }
    if($do === 'transfer') {
        $to_uid = intval(param('to_uid', 0));
        $to_name = trim((string)param('to_username', '', FALSE));
        if($to_uid <= 0 && $to_name !== '') {
            $u = user_read_by_username($to_name);
            $to_uid = $u ? intval($u['uid']) : 0;
        } elseif($to_uid > 0 && $to_name === '') {
            $u = user_read($to_uid);
            $to_name = $u ? $u['username'] : '';
        }
        $r = my_credits_transfer($uid, $to_uid, intval(param('amount', 0)), (string)param('note', '', FALSE));
        empty($r['ok']) AND message(-1, isset($r['error']) ? $r['error'] : '转赠失败');
        $msg = '已转赠 '.intval($r['credits']).' '.$unit;
        if(!empty($r['fee'])) $msg .= '（手续费 '.intval($r['fee']).' '.$unit.'）';
        $msg .= '，当前余额 '.intval($r['balance']);
        message(0, $msg);
    }
    if($do === 'redeem') {
        $r = my_credits_redeem($uid, (string)param('code', '', FALSE));
        empty($r['ok']) AND message(-1, isset($r['error']) ? $r['error'] : '兑换失败');
        message(0, '兑换成功：+'.intval($r['credits']).' '.$unit.'，当前余额 '.intval($r['balance']));
    }
    message(-1, '未知操作');
}

if($method != 'GET') {
    message(-1, '非法请求');
}

// SEO
$header['title'] = $setting['credits_name'].'记录 - 个人中心 - '.$conf['sitename'];
$header['keywords'] = $setting['credits_name'].'记录, 积分获取, 积分消费';
$header['description'] = '查看您的'.$setting['credits_name'].'获取与消费明细。';
$header['mobile_title'] = $setting['credits_name'];

$page = max(1, intval(param(2, 1)));
$pagesize = 20;

$dir = (string)param('dir', '');
in_array($dir, array('in', 'out'), TRUE) OR $dir = '';

$cond = array('uid'=>$uid);
if($dir === 'in') $cond['credits'] = array('>'=>0);
elseif($dir === 'out') $cond['credits'] = array('<' => 0);

$total = my_credits_log_count($cond);
$loglist = my_credits_log_find($cond, array('logid'=>-1), $page, $pagesize);
$pagination = pagination(url("my-credits-{page}", $dir !== '' ? array('dir'=>$dir) : array()), $total, $page, $pagesize);

// 当前用户收支汇总
global $db;
$tablepre = $db->tablepre;
$stat = db_sql_find_one("SELECT
    SUM(CASE WHEN credits > 0 THEN credits ELSE 0 END) AS income,
    SUM(CASE WHEN credits < 0 THEN -credits ELSE 0 END) AS outcome
    FROM `{$tablepre}user_credits_log` WHERE uid=".intval($uid));
$income = $stat && $stat['income'] !== NULL ? intval($stat['income']) : 0;
$outcome = $stat && $stat['outcome'] !== NULL ? intval($stat['outcome']) : 0;
$rank = function_exists('my_credits_rank') ? my_credits_rank($uid) : 0;
$balance = function_exists('my_credits_balance') ? my_credits_balance($uid) : intval($user['credits']);
$tasks = function_exists('my_credits_task_today') ? my_credits_task_today($uid) : array();
$transfer_on = !empty($setting['transfer_on']);

include _include(APP_PATH.'plugin/my_credits/view/htm/my_credits.htm');
