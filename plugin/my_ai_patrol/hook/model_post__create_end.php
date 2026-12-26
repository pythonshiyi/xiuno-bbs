// 新用户沙箱：发主题成功后计数，供“每小时发帖上限”使用。
// 注入点 model_post__create_end（主题首帖），与回帖的 model_post_create_end 互补。
if(isset($arr['uid']) && $arr['uid'] > 0 && !empty($arr['isfirst'])) {
    if(!function_exists('patrol_setting')) {
        include_once APP_PATH.'plugin/my_ai_patrol/model/patrol.func.php';
    }
    $patrol_setting = patrol_setting();
    if(!empty($patrol_setting['sandbox_on'])) {
        $patrol_uid = intval($arr['uid']);
        $patrol_user = user_read($patrol_uid);
        if(!empty($patrol_user)
            && !patrol_is_whitelisted($patrol_uid, $patrol_setting)
            && patrol_is_sandboxed($patrol_user, $patrol_setting)) {
            $patrol_window = intval($patrol_setting['post_limit_window']);
            $patrol_window <= 0 AND $patrol_window = 3600;
            patrol_rate_inc($patrol_uid, $patrol_window);
        }
    }
}
