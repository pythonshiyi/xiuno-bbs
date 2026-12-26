// 删除回帖时回收该回复实际获得的奖励（按 ref 精确回退，不再按当前策略盲扣）。
if(isset($post['uid']) && $post['uid'] > 0 && empty($post['isfirst'])) {
    $pid_val = isset($post['pid']) ? intval($post['pid']) : 0;
    $log = $pid_val > 0 && function_exists('my_credits_log_by_ref') ? my_credits_log_by_ref('post_reward:'.$pid_val) : NULL;
    if(!empty($log) && intval($log['credits']) > 0) {
        my_credits_update(intval($post['uid']), -abs(intval($log['credits'])), '回帖被删除', TRUE, 'revoke', 'post_reward_refund:'.$pid_val);
    }
}
