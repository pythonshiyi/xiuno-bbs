<?php
!defined('DEBUG') AND exit('Access Denied.');

$id = intval(param('id', 0));
if($id <= 0) message(-1, '参数错误');
$uid = intval(isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0);
$gid = intval(isset($GLOBALS['gid']) ? $GLOBALS['gid'] : 0);
$job = my_ai_job_read($id);
if(empty($job)) message(-1, '任务不存在');
if($uid <= 0) message(-1, '请先登录');
if(intval($job['uid']) !== $uid && $gid !== 1) message(-1, '无权查看该任务');
message(0, my_ai_job_status($job));
