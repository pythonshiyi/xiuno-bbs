<?php
// PHPStan 引导文件：定义框架常量，避免分析期未定义常量告警。
define('DEBUG', 0);
define('APP_PATH', dirname(__DIR__, 2) . '/');
define('ADMIN_PATH', APP_PATH . 'admin/');
define('XIUNOPHP_PATH', APP_PATH . 'xiunophp/');
