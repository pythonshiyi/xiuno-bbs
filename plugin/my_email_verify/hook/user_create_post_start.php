<?php exit; ?>
<?php
// 邮箱验证增强 —— 注册提交前的安全校验
if(!function_exists('my_email_verify_setting')) {
    include_once APP_PATH.'plugin/my_email_verify/model/email_verify.func.php';
}

$ev_setting = my_email_verify_setting();

if($ev_setting['enable']) {

    // 日志函数（可选）
    if(is_file(APP_PATH.'plugin/my_ai_patrol/model/patrol_log.func.php')) {
        include_once APP_PATH.'plugin/my_ai_patrol/model/patrol_log.func.php';
    }
    $ev_log = function($type, $msg, $extra = array()) {
        if(function_exists('patrol_log_create')) patrol_log_create($type, $msg, $extra);
    };

    // 验证码时效：超过后台设定时长则作废，需重新获取
    if(!empty($conf['user_create_email_on']) && my_email_verify_code_expired('user_create', $ev_setting)) {
        unset($_SESSION['user_create_code']);
        $ev_log('REG_SUBMIT_BLOCK', 'Verify Code Expired', array('email' => param('email')));
        message('code', '【符箓失效】验证码已过期，请重新获取。');
    }

    // 蜜罐
    $v1 = param('website_url');
    if(!empty($v1)) {
        $ev_log('REG_SUBMIT_BLOCK', 'Honeypot Triggered', array('input' => $v1));
        message('username', '【天雷刑罚】检测到傀儡术（Robot Detected）。');
    }

    // 时间校验（与发送验证码阈值一致）
    $min_seconds = intval($ev_setting['min_seconds']);
    $ts = _SESSION('alchemy_reg_start');
    if($ts && $min_seconds > 0 && (time() - $ts < $min_seconds)) {
        $ev_log('REG_SUBMIT_BLOCK', 'Too Fast (Time Check)', array('duration' => time() - $ts));
        message('username', '【欲速不达】修行之路需脚踏实地，您的注册速度过快。');
    }

    // UA 校验
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
    if(empty($ua) || preg_match('/(python|curl|wget|httpclient|scrapy)/i', $ua)) {
        $ev_log('REG_SUBMIT_BLOCK', 'Bot UA Detected', array('ua' => $ua));
        message('username', '【神识异常】您的浏览器特征不属于人类范畴。');
    }

    // 邮箱域名白名单（来自后台设置）
    $email = param('email');
    if($email && !my_email_verify_domain_allowed($email, $ev_setting)) {
        $ev_log('REG_SUBMIT_BLOCK', 'Email Domain Not Allowed', array('email' => $email));
        message('email', '【结界阻挡】本站仅接受白名单内的仙籍（邮箱）。暂不支持此类凡间（其他/临时）邮箱注册。');
    }
}
