<?php

!defined('DEBUG') AND exit('Access Denied.');

// hook my_credits_start.php

if($method != 'GET') {
    message(-1, '非法请求');
}

$user = user_read($uid);
if(empty($user)) {
    message(-1, '请先登录');
}
if($user['gid'] == 7) {
    message(-1, '您的账号已被封禁，无法查看积分');
}

$setting = my_credits_setting();

// SEO
$header['title'] = $setting['credits_name'].'记录 - 个人中心 - '.$conf['sitename'];
$header['keywords'] = $setting['credits_name'].'记录, 积分获取, 积分消费';
$header['description'] = '查看您的'.$setting['credits_name'].'获取与消费明细。';
$header['mobile_title'] = $setting['credits_name'];

$page = max(1, intval(param(2, 1)));
$pagesize = 20;

$cond = array('uid'=>$uid);
$total = my_credits_log_count($cond);
$loglist = my_credits_log_find($cond, array('logid'=>-1), $page, $pagesize);
$pagination = pagination(url("my-credits-{page}"), $total, $page, $pagesize);

// 当前用户收支汇总
global $db;
$tablepre = $db->tablepre;
$stat = db_sql_find_one("SELECT
    SUM(CASE WHEN credits > 0 THEN credits ELSE 0 END) AS income,
    SUM(CASE WHEN credits < 0 THEN -credits ELSE 0 END) AS outcome
    FROM `{$tablepre}user_credits_log` WHERE uid=".intval($uid));
$income = $stat && $stat['income'] !== NULL ? intval($stat['income']) : 0;
$outcome = $stat && $stat['outcome'] !== NULL ? intval($stat['outcome']) : 0;

include _include(APP_PATH.'plugin/my_credits/view/htm/my_credits.htm');
