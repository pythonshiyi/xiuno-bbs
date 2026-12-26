<?php
!defined('DEBUG') AND exit('Forbidden');
function_exists('kv_delete') AND kv_delete('my_ai_job_schema');
function_exists('kv_delete') AND kv_delete('my_ai_queue_setting');
