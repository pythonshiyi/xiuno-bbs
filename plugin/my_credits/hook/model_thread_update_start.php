if(isset($arr['digest'])) {
    $setting = my_credits_setting();
    if(intval(isset($setting['policy_digest']) ? $setting['policy_digest'] : 0) > 0) {
        if(isset($thread['uid']) && $thread['uid'] > 0) {
            if($arr['digest'] > 0 && $thread['digest'] == 0) {
                 my_credits_update(intval($thread['uid']), intval($setting['policy_digest']), '主题被加精', TRUE, 'reward');
            } elseif($arr['digest'] == 0 && $thread['digest'] > 0) {
                 my_credits_update(intval($thread['uid']), -intval($setting['policy_digest']), '主题取消精华', TRUE, 'revoke');
            }
        }
    }
}
