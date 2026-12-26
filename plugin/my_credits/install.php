<?php
!defined('DEBUG') AND exit('Forbidden');

// 引入模型以复用表结构与默认配置
$model_file = APP_PATH.'plugin/my_credits/model/credits.func.php';
is_file($model_file) AND include_once $model_file;

// 建表 + 迁移（日志 / 幂等 ref / 每日计数）
if(function_exists('my_credits_db_init')) {
    my_credits_db_init(TRUE);
}

// 初始化默认设置（仅在尚未配置时）
if(function_exists('kv_get') && empty(kv_get('my_credits_setting')) && function_exists('my_credits_defaults')) {
    kv_set('my_credits_setting', my_credits_defaults());
}
