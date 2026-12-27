<?php exit; ?>
<?php
// AI 居民站点令牌生命周期：TTL 过期 + 轮换/撤销即时失效（token_not_before）
if(!empty($_uid) && function_exists('my_ai_resident_read_by_uid')) {
	$airs_row = my_ai_resident_read_by_uid($_uid);
	if(!empty($airs_row)) {
		if(intval($airs_row['status']) !== 1) return 0;
		$airs_setting = my_ai_resident_setting();
		$airs_ttl = intval($airs_setting['token_ttl_days']);
		if($airs_ttl > 0 && ($time - intval($_time)) > $airs_ttl * 86400) return 0;
		$airs_not_before = isset($airs_row['token_not_before']) ? intval($airs_row['token_not_before']) : 0;
		if($airs_not_before > 0 && intval($_time) <= $airs_not_before) return 0;
		// v2.5：单令牌撤销（按 uid + 签发时间）
		if(!empty($_SERVER['db']) && function_exists('my_ai_resident_db_init')) {
			my_ai_resident_db_init();
			$airs_pre = $_SERVER['db']->tablepre;
			$airs_issued = intval($_time);
			$airs_rev = db_sql_find_one("SELECT 1 AS x FROM `{$airs_pre}ai_token_revoked` WHERE `uid`=".intval($_uid)." AND `issued_at`=$airs_issued LIMIT 1");
			if(!empty($airs_rev)) return 0;
		}
	}
}
