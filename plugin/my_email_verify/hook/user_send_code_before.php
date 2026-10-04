<?php exit; ?>
<?php
// 邮箱验证增强 —— 发送验证码前：安全校验 + 频次限制 + 炼丹主题邮件
// 生效范围：注册(user_create) 与 找回密码(user_resetpw)
if(!function_exists('my_email_verify_setting')) {
    include_once APP_PATH.'plugin/my_email_verify/model/email_verify.func.php';
}

$ev_setting = my_email_verify_setting();

if($ev_setting['enable'] && ($action2 == 'user_create' || $action2 == 'user_resetpw')) {

    // 引入日志函数（跨插件，可选）
    if(is_file(APP_PATH.'plugin/my_ai_patrol/model/patrol_log.func.php')) {
        include_once APP_PATH.'plugin/my_ai_patrol/model/patrol_log.func.php';
    }
    $ev_log = function($type, $msg, $extra = array()) {
        if(function_exists('patrol_log_create')) patrol_log_create($type, $msg, $extra);
    };

    // ==========================================
    // 1. 邮箱域名白名单（来自后台设置）
    // ==========================================
    if(!my_email_verify_domain_allowed($email, $ev_setting)) {
        $ev_log('REG_BLOCK', 'Email Domain Not Allowed', array('email' => $email));
        message(-1, '【结界阻挡】本站仅接受白名单内的仙籍（邮箱）。暂不支持此类凡间（其他/临时）邮箱注册。');
    }

    // ==========================================
    // 2. 蜜罐 + 时间 + UA 校验
    // ==========================================
    $v1 = param('website_url');
    if(!empty($v1)) {
        $ev_log('REG_BLOCK', 'Honeypot Triggered', array('input' => $v1));
        message(-1, '【天雷刑罚】检测到傀儡术（Robot Detected）。请勿使用自动化脚本。');
    }

    $min_seconds = intval($ev_setting['min_seconds']);
    $ts = _SESSION('alchemy_reg_start');
    if($ts && $min_seconds > 0 && (time() - $ts < $min_seconds)) {
        $ev_log('REG_BLOCK', 'Too Fast (Time Check)', array('duration' => time() - $ts));
        message(-1, '【欲速不达】您的操作速度超越了人类极限。请慢一点，静心感受灵气。');
    }

    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
    if(empty($ua) || preg_match('/(python|curl|wget|httpclient|scrapy)/i', $ua)) {
        $ev_log('REG_BLOCK', 'Bot UA Detected', array('ua' => $ua));
        message(-1, '【神识异常】您的浏览器特征不属于人类范畴。');
    }

    // ==========================================
    // 3. 频次限制（IP + 邮箱，均来自后台设置）
    //    rate_check 内部以数据库原子自增占用配额，无需再 commit
    // ==========================================
    $ev_ip = ip();
    $rate = my_email_verify_rate_check($ev_ip, $email, $ev_setting);
    if(empty($rate['ok'])) {
        if($rate['reason'] === 'ip') {
            message(-1, '【灵力枯竭】您的 IP 请求过于频繁，请休整一小时后再试。');
        } else {
            message(-1, '【信符燃尽】此灵符（邮箱）近期接收传讯过多，请稍作休息，一小时后再试。');
        }
    }

    // ==========================================
    // 4. 炼丹主题邮件（可后台自定义模板）
    // ==========================================
    $ev_minutes = intval($ev_setting['code_expire_minutes']);
    $vars = array(
        'code'     => $code,
        'sitename' => $conf['sitename'],
        'year'     => date('Y'),
        'minutes'  => $ev_minutes,
    );
    $subject = my_email_verify_render_subject($ev_setting, $vars);
    $message = my_email_verify_render_body($ev_setting, $vars);

    // 记录验证码生成时间，供提交时做时效校验
    my_email_verify_code_stamp($action2);
}
