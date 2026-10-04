// 回帖内容检查
include_once APP_PATH.'plugin/my_ai_patrol/model/patrol.func.php';
$patrol_subject = param('subject');
$patrol_message = param('message', '', FALSE);
patrol_check_content($uid, $gid, $user, $patrol_subject, $patrol_message, 'REPLY');
