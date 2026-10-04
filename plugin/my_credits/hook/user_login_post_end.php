// 每日首次登录奖励。$_user['login_date'] 是本次登录前的旧值，
// 因此该判断天然具备“每天仅一次”的语义。
$today_start = strtotime(date('Y-m-d'));
if(isset($_user['login_date']) && $_user['login_date'] < $today_start) {
    $setting = my_credits_setting();
    if($setting['policy_login'] > 0) {
        my_credits_update($_user['uid'], $setting['policy_login'], '每日登录');
    }
}
