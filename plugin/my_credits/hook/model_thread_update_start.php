if(isset($arr['digest'])) {
    $setting = my_credits_setting();
    if($setting['policy_digest'] > 0) {
        if(isset($thread['uid']) && $thread['uid'] > 0) {
            if($arr['digest'] > 0 && $thread['digest'] == 0) {
                 my_credits_update($thread['uid'], $setting['policy_digest'], '主题被加精');
            } elseif($arr['digest'] == 0 && $thread['digest'] > 0) {
                 my_credits_update($thread['uid'], -$setting['policy_digest'], '主题取消精华');
            }
        }
    }
}