// 回帖奖励：支持每日上限与 ref 幂等（同一回复只奖励一次）
// 每日任务：回帖进度
function_exists('my_credits_task_progress') AND my_credits_task_progress(intval($uid), 'post', 1);
$setting = my_credits_setting();
$policy = intval(isset($setting['policy_post']) ? $setting['policy_post'] : 0);
if($policy > 0 && !empty($uid)) {
    $pid_val = isset($pid) ? intval($pid) : 0;
    $limit = intval(isset($setting['daily_post_max']) ? $setting['daily_post_max'] : 0);
    $allow = ($limit <= 0 || my_credits_daily_take(intval($uid), 'post', $limit));
    if($allow) {
        $ref = $pid_val > 0 ? 'post_reward:'.$pid_val : '';
        my_credits_update(intval($uid), $policy, '回帖', TRUE, 'reward', $ref);
    }
}
