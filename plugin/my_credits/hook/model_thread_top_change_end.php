$setting = my_credits_setting();
if(intval(isset($setting['policy_top']) ? $setting['policy_top'] : 0) > 0) {
    if($r && isset($thread['uid']) && $thread['uid'] > 0) {
        if($top > 0 && $thread['top'] == 0) {
             my_credits_update(intval($thread['uid']), intval($setting['policy_top']), '主题被置顶', TRUE, 'reward');
        } elseif($top == 0 && $thread['top'] > 0) {
             my_credits_update(intval($thread['uid']), -intval($setting['policy_top']), '主题取消置顶', TRUE, 'revoke');
        }
    }
}
