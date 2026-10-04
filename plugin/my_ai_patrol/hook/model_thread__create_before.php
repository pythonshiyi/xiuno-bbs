// 发主题内容检查（模型层钩子，覆盖前台及所有插件发布路径）。
// 注入点 model_thread__create_before：此时 $thread 已组装，但尚未写库。
// 原实现挂在 route/thread.php 的 thread_create_thread_start，插件路由（alchemy/aimusic）
// 直接调用 thread_create() 不会触发，导致敏感词/沙箱外链检查被绕过。
if(!empty($thread['uid']) && !function_exists('patrol_check_content')) {
    include_once APP_PATH.'plugin/my_ai_patrol/model/patrol.func.php';
}
if(!empty($thread['uid']) && function_exists('patrol_check_content')) {
    $patrol_uid = intval($thread['uid']);
    $patrol_gid = intval($gid);
    $patrol_user = user_read($patrol_uid);
    $patrol_subject = isset($thread['subject']) ? $thread['subject'] : '';
    $patrol_message = isset($thread['message']) ? $thread['message'] : '';
    patrol_check_content($patrol_uid, $patrol_gid, $patrol_user, $patrol_subject, $patrol_message, 'POST');
}
