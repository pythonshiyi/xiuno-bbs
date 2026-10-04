// 删除主题时回收作者获得的奖励（主题发布 + 加精 + 置顶）。
// 回帖奖励由 model_post_delete_start.php 逐条回收，此处不重复处理。
$setting = my_credits_setting();
if(isset($thread['uid']) && $thread['uid'] > 0) {
    $delta = 0;
    if($setting['policy_thread'] > 0) $delta -= $setting['policy_thread'];
    if($setting['policy_digest'] > 0 && !empty($thread['digest'])) $delta -= $setting['policy_digest'];
    if($setting['policy_top'] > 0 && !empty($thread['top'])) $delta -= $setting['policy_top'];
    if($delta < 0) {
        my_credits_update($thread['uid'], $delta, '删除主题及奖励', FALSE);
    }
}
