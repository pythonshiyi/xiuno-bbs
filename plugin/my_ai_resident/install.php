<?php
!defined('DEBUG') AND exit('Forbidden');
include_once APP_PATH.'plugin/my_ai_resident/model/resident.func.php';
my_ai_resident_db_init();
if(function_exists('my_ai_resident_memory_db_init')) my_ai_resident_memory_db_init();
if(function_exists('my_ai_resident_growth_db_init')) my_ai_resident_growth_db_init();
my_ai_resident_ensure_group();
my_ai_resident_install();
