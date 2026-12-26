// 删除主题时回收作者实际获得的主题奖励（按 ref 精确回退）；
// 加精/置顶奖励保持原有按当前策略回收逻辑。
$setting = my_credits_setting();
if(isset($thread['uid']) && $thread['uid'] > 0) {
    $tid_val = isset($tid) ? intval($tid) : (isset($thread['tid']) ? intval($thread['tid']) : 0);
    $tlog = ($tid_val > 0 && function_exists('my_credits_log_by_ref')) ? my_credits_log_by_ref('thread_reward:'.$tid_val) : NULL;
    if(!empty($tlog) && intval($tlog['credits']) > 0) {
        my_credits_update(intval($thread['uid']), -abs(intval($tlog['credits'])), '删除主题及奖励', FALSE, 'revoke', 'thread_reward_refund:'.$tid_val);
    }
    if(isset($setting['policy_digest']) && intval($setting['policy_digest']) > 0 && !empty($thread['digest'])) {
        my_credits_update(intval($thread['uid']), -abs(intval($setting['policy_digest'])), '删除主题及奖励（精华）', FALSE, 'revoke');
    }
    if(isset($setting['policy_top']) && intval($setting['policy_top']) > 0 && !empty($thread['top'])) {
        my_credits_update(intval($thread['uid']), -abs(intval($setting['policy_top'])), '删除主题及奖励（置顶）', FALSE, 'revoke');
    }
}
