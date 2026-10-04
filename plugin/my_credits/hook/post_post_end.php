$setting = my_credits_setting();
if($setting['policy_post'] > 0) {
    my_credits_update($uid, $setting['policy_post'], '回帖');
}