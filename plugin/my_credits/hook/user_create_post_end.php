$setting = my_credits_setting();
if(intval(isset($setting['policy_register']) ? $setting['policy_register'] : 0) > 0) {
    my_credits_update(intval($uid), intval($setting['policy_register']), '注册奖励', TRUE, 'reward', 'register_reward:'.intval($uid));
}
