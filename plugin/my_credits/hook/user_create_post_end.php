$setting = my_credits_setting();
if($setting['policy_register'] > 0) {
    my_credits_update($uid, $setting['policy_register'], '注册奖励');
}