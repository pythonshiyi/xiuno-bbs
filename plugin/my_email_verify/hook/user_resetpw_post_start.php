<?php exit; ?>
<?php
// 邮箱验证增强 —— 找回密码提交前：验证码时效校验
if(!function_exists('my_email_verify_setting')) {
    include_once APP_PATH.'plugin/my_email_verify/model/email_verify.func.php';
}

$ev_setting = my_email_verify_setting();

// 仅在“输入验证码”这一步(resetpw)校验，避免影响后续 resetpw_complete 流程
if($ev_setting['enable'] && $action == 'resetpw' && !empty($conf['user_resetpw_on'])) {
    if(my_email_verify_code_expired('user_resetpw', $ev_setting)) {
        unset($_SESSION['user_resetpw_code']);
        message('code', '【符箓失效】验证码已过期，请重新获取。');
    }
}
