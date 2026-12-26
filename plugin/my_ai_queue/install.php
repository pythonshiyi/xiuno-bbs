<?php
!defined('DEBUG') AND exit('Forbidden');
$f = APP_PATH.'plugin/my_ai_queue/model/queue.func.php';
is_file($f) AND include_once $f;
function_exists('my_ai_job_db_init') AND my_ai_job_db_init();
