// 发布主题成功后统一发放积分奖励（模型层钩子，覆盖前台发帖与插件发布路径）。
// 注入点 model_thread_create_end：此处 $tid 已生成，$uid 为发帖人。
// 原实现分散在各路由里，插件路由（alchemy/aimusic）需各自复制一份，容易遗漏；现集中于此。
if(!empty($tid) && !empty($uid)) {
    if(!function_exists('my_credits_setting')) {
        include_once APP_PATH.'plugin/my_credits/model/credits.func.php';
    }
    $my_credits_setting = my_credits_setting();
    if(isset($my_credits_setting['policy_thread']) && intval($my_credits_setting['policy_thread']) > 0) {
        my_credits_update(intval($uid), intval($my_credits_setting['policy_thread']), '发主题');
    }
}
