// 登录时检查自动封禁是否到期，到期即时解封
if(!empty($_user['uid'])) {
    if(!function_exists('patrol_user_ban_check')) {
        include_once APP_PATH.'plugin/my_ai_patrol/model/patrol.func.php';
    }
    patrol_user_ban_check(intval($_user['uid']));
}
