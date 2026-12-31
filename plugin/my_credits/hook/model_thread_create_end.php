// 发布主题成功后统一发放积分奖励（模型层钩子，覆盖前台发帖与插件发布路径）。
// 注入点 model_thread_create_end：此处 $tid 已生成，$uid 为发帖人。
// 支持每日奖励次数上限（daily_thread_max）与 ref 幂等（同一主题只奖励一次）。
if(!empty($tid) && !empty($uid)) {
    if(!function_exists('my_credits_setting')) {
        include_once APP_PATH.'plugin/my_credits/model/credits.func.php';
    }
    function_exists('my_credits_task_progress') AND my_credits_task_progress(intval($uid), 'thread', 1);
    $my_credits_setting = my_credits_setting();
    $policy = intval(isset($my_credits_setting['policy_thread']) ? $my_credits_setting['policy_thread'] : 0);
    if($policy > 0) {
        $limit = intval(isset($my_credits_setting['daily_thread_max']) ? $my_credits_setting['daily_thread_max'] : 0);
        $allow = ($limit <= 0 || my_credits_daily_take(intval($uid), 'thread', $limit));
        if($allow) {
            my_credits_update(intval($uid), $policy, '发主题', TRUE, 'reward', 'thread_reward:'.intval($tid));
        }
    }
}
