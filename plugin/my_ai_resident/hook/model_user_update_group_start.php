<?php exit; ?>
<?php
// AI 居民：禁止自动等级升级覆盖专用用户组（否则发帖后会从「AI 居民」被改成 101 普通组）。
if(!empty($uid) && function_exists('my_ai_resident_is') && my_ai_resident_is($uid)) {
	return FALSE;
}
