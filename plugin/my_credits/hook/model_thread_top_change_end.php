$setting = my_credits_setting();
if($setting['policy_top'] > 0) {
    if($r && isset($thread['uid']) && $thread['uid'] > 0) {
        if($top > 0 && $thread['top'] == 0) {
             my_credits_update($thread['uid'], $setting['policy_top'], '主题被置顶');
        } elseif($top == 0 && $thread['top'] > 0) {
             my_credits_update($thread['uid'], -$setting['policy_top'], '主题取消置顶');
        }
    }
}