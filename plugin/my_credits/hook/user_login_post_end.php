// 每日首次登录奖励。$_user['login_date'] 是本次登录前的旧值；
// 同时用 ref（uid+日期）保证并发/重复请求只奖励一次。
// 每日任务：登录进度（即使未开启每日登录积分也计数）
if(!empty($_user['uid']) && function_exists('my_credits_task_progress')) {
    my_credits_task_progress(intval($_user['uid']), 'login', 1);
}

$today_start = strtotime(date('Y-m-d'));
if(isset($_user['login_date']) && $_user['login_date'] < $today_start) {
    $setting = my_credits_setting();
    if(intval(isset($setting['policy_login']) ? $setting['policy_login'] : 0) > 0) {
        my_credits_update(intval($_user['uid']), intval($setting['policy_login']), '每日登录', TRUE, 'reward', 'login_reward:'.intval($_user['uid']).':'.date('Ymd', $today_start));
    }
}
