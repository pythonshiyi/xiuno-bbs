<?php
!defined('DEBUG') AND exit('Access Denied.');

/*
 * AI 异步任务队列（my_ai_queue）
 * 表 bbs_my_ai_job：0 pending / 1 running / 2 done / 3 failed
 * worker: tools/ai_worker.php（或由 tools/cron.php 周期触发）
 */

if(!function_exists('my_ai_job_defaults')) {

	function my_ai_job_defaults() {
		return array(
			'max_pending_per_user' => 3,
			'job_keep_days'        => 7,
			'worker_batch'         => 5,
			'stale_seconds'        => 900,
		);
	}

	function my_ai_job_setting() {
		$s = function_exists('kv_get') ? kv_get('my_ai_queue_setting') : array();
		if(!is_array($s)) $s = array();
		$s = array_merge(my_ai_job_defaults(), $s);
		foreach(array('max_pending_per_user','job_keep_days','worker_batch','stale_seconds') as $k) $s[$k] = max(0, intval($s[$k]));
		$s['worker_batch'] = max(1, min(50, $s['worker_batch']));
		$s['stale_seconds'] = max(60, $s['stale_seconds']);
		return $s;
	}

	function my_ai_job_sql($tp) {
		return "CREATE TABLE IF NOT EXISTS `{$tp}my_ai_job` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`kind` varchar(32) NOT NULL DEFAULT '',
			`status` tinyint(1) unsigned NOT NULL DEFAULT '0',
			`payload` mediumtext NOT NULL,
			`result` mediumtext NOT NULL,
			`error` varchar(255) NOT NULL DEFAULT '',
			`attempts` tinyint(3) unsigned NOT NULL DEFAULT '0',
			`worker` varchar(64) NOT NULL DEFAULT '',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			`start_date` int(11) unsigned NOT NULL DEFAULT '0',
			`finish_date` int(11) unsigned NOT NULL DEFAULT '0',
			`update_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			KEY `uid_create` (`uid`,`create_date`),
			KEY `status_id` (`status`,`id`),
			KEY `status_update` (`status`,`update_date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;";
	}

	function my_ai_job_db_init() {
		static $done = FALSE;
		if($done) return;
		$done = TRUE;
		global $db;
		if(empty($db)) return;
		if(intval(function_exists('kv_get') ? kv_get('my_ai_job_schema') : 0) >= 1) return;
		db_exec(my_ai_job_sql($db->tablepre));
		function_exists('kv_set') AND kv_set('my_ai_job_schema', 1);
	}

	function my_ai_job_allowed_kinds() {
		return array(
			'album_generate' => '专辑企划（含批量歌词）',
			'alchemy_fish'   => '灵感炼丹',
		);
	}

	function my_ai_job_status_text($status) {
		$map = array(0=>'排队中', 1=>'处理中', 2=>'已完成', 3=>'失败');
		return isset($map[intval($status)]) ? $map[intval($status)] : '未知';
	}

	function my_ai_job_clean_payload($payload) {
		if(is_string($payload)) {
			$d = json_decode($payload, TRUE);
			return is_array($d) ? $d : array();
		}
		return is_array($payload) ? $payload : array();
	}

	function my_ai_job_create($uid, $kind, $payload = array()) {
		$uid = intval($uid);
		$kind = preg_replace('/[^a-z0-9_]/', '', (string)$kind);
		$kinds = my_ai_job_allowed_kinds();
		if($uid <= 0) return array('ok'=>FALSE, 'error'=>'请先登录');
		if($kind === '' || !isset($kinds[$kind])) return array('ok'=>FALSE, 'error'=>'不支持的任务类型');
		my_ai_job_db_init();
		global $db;
		if(empty($db)) return array('ok'=>FALSE, 'error'=>'系统暂不可用');
		$setting = my_ai_job_setting();
		$max = intval($setting['max_pending_per_user']);
		if($max > 0) {
			$row = db_sql_find_one("SELECT COUNT(*) AS c FROM `{$db->tablepre}my_ai_job` WHERE uid=$uid AND status IN (0,1)");
			if($row && intval($row['c']) >= $max) return array('ok'=>FALSE, 'error'=>'您的后台任务较多，请等待已有任务完成（最多同时 '.$max.' 个）');
		}
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$json = function_exists('xn_json_encode') ? xn_json_encode($payload) : json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
		$id = db_insert('my_ai_job', array(
			'uid'=>$uid, 'kind'=>$kind, 'status'=>0, 'payload'=>$json, 'result'=>'', 'error'=>'',
			'attempts'=>0, 'worker'=>'', 'create_date'=>$now, 'start_date'=>0, 'finish_date'=>0, 'update_date'=>$now,
		));
		if(!$id) return array('ok'=>FALSE, 'error'=>'任务创建失败');
		return array('ok'=>TRUE, 'id'=>intval($id), 'status_url'=>url('aijob', array('id'=>intval($id))));
	}

	function my_ai_job_read($id) {
		my_ai_job_db_init();
		return db_find_one('my_ai_job', array('id'=>intval($id)));
	}

	function my_ai_job_status($job) {
		if(!is_array($job)) $job = my_ai_job_read($job);
		if(empty($job)) return array();
		$result = NULL;
		if((string)$job['result'] !== '') {
			$decoded = json_decode($job['result'], TRUE);
			$result = $decoded === NULL ? $job['result'] : $decoded;
		}
		return array(
			'id'          => intval($job['id']),
			'kind'        => (string)$job['kind'],
			'status'      => intval($job['status']),
			'status_text' => my_ai_job_status_text($job['status']),
			'result'      => $result,
			'error'       => (string)$job['error'],
			'create_date' => intval($job['create_date']),
			'start_date'  => intval($job['start_date']),
			'finish_date' => intval($job['finish_date']),
			'update_date' => intval($job['update_date']),
		);
	}

	function my_ai_job_claim_next($worker = '') {
		my_ai_job_db_init();
		global $db;
		if(empty($db)) return NULL;
		$tp = $db->tablepre;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$setting = my_ai_job_setting();
		$stale = max(60, intval($setting['stale_seconds']));
		// 回收超时未完成的任务（超过 stale_seconds 且尝试次数 < 3）
		db_exec("UPDATE `{$tp}my_ai_job` SET status=0, update_date=$now WHERE status=1 AND start_date < ".($now - $stale)." AND attempts < 3");
		db_exec("UPDATE `{$tp}my_ai_job` SET status=3, error='任务执行超时', finish_date=$now, update_date=$now WHERE status=1 AND start_date < ".($now - $stale)." AND attempts >= 3");
		for($i = 0; $i < 5; $i++) {
			$row = db_sql_find_one("SELECT * FROM `{$tp}my_ai_job` WHERE status=0 ORDER BY id ASC LIMIT 1");
			if(empty($row)) return NULL;
			$id = intval($row['id']);
			$w = mb_substr((string)$worker, 0, 60);
			$n = db_exec("UPDATE `{$tp}my_ai_job` SET status=1, attempts=attempts+1, worker='".addslashes($w)."', start_date=$now, update_date=$now WHERE id=$id AND status=0");
			if($n === 1) {
				$row['status'] = 1; $row['attempts'] = intval($row['attempts']) + 1; $row['start_date'] = $now; $row['worker'] = $w;
				return $row;
			}
		}
		return NULL;
	}

	function my_ai_job_complete($id, $result) {
		my_ai_job_db_init();
		global $db;
		if(empty($db)) return FALSE;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$json = function_exists('xn_json_encode') ? xn_json_encode($result) : json_encode($result, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
		return db_update('my_ai_job', array('id'=>intval($id)), array('status'=>2, 'result'=>$json, 'error'=>'', 'finish_date'=>$now, 'update_date'=>$now));
	}

	function my_ai_job_fail($id, $error) {
		my_ai_job_db_init();
		global $db;
		if(empty($db)) return FALSE;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$error = mb_substr(trim((string)$error), 0, 250);
		return db_update('my_ai_job', array('id'=>intval($id)), array('status'=>3, 'error'=>$error, 'finish_date'=>$now, 'update_date'=>$now));
	}

	function my_ai_job_run_one($worker = 'worker') {
		$job = my_ai_job_claim_next($worker);
		if(empty($job)) return array('ok'=>FALSE, 'empty'=>TRUE);
		$id = intval($job['id']);
		$kind = (string)$job['kind'];
		$payload = my_ai_job_clean_payload($job['payload']);
		$res = array('ok'=>FALSE, 'error'=>'未找到任务处理器：'.$kind);
		try {
			if($kind === 'album_generate') {
				if(!function_exists('my_album_generate_plan')) {
					$f = APP_PATH.'plugin/my_album_planner/model/album.func.php';
					is_file($f) AND include_once $f;
				}
				if(function_exists('my_album_generate_plan')) $res = my_album_generate_plan(intval($job['uid']), $payload);
				else $res = array('ok'=>FALSE, 'error'=>'专辑企划插件不可用');
			} elseif($kind === 'alchemy_fish') {
				if(!function_exists('my_alchemy_execute_fish')) {
					$f = APP_PATH.'plugin/my_inspiration_alchemy/model/alchemy.func.php';
					is_file($f) AND include_once $f;
				}
				if(function_exists('my_alchemy_execute_fish')) $res = my_alchemy_execute_fish(intval($job['uid']), $payload);
				else $res = array('ok'=>FALSE, 'error'=>'灵感炼丹插件不可用');
			}
		} catch(Throwable $e) {
			$res = array('ok'=>FALSE, 'error'=>'任务执行异常：'.$e->getMessage());
		}
		if(!empty($res['ok'])) {
			$result = isset($res['result']) ? $res['result'] : $res;
			unset($result['ok']);
			my_ai_job_complete($id, $result);
			return array('ok'=>TRUE, 'id'=>$id, 'kind'=>$kind, 'status'=>2, 'result'=>$result);
		}
		$err = isset($res['error']) && $res['error'] !== '' ? $res['error'] : '任务失败';
		my_ai_job_fail($id, $err);
		return array('ok'=>FALSE, 'id'=>$id, 'kind'=>$kind, 'status'=>3, 'error'=>$err);
	}

	function my_ai_job_run_batch($limit = 0) {
		$setting = my_ai_job_setting();
		$limit = intval($limit) > 0 ? intval($limit) : intval($setting['worker_batch']);
		$limit = max(1, min(50, $limit));
		$out = array();
		for($i = 0; $i < $limit; $i++) {
			$r = my_ai_job_run_one('cron');
			if(!empty($r['empty'])) break;
			$out[] = $r;
		}
		return $out;
	}

	function my_ai_job_gc($days = 0) {
		my_ai_job_db_init();
		global $db;
		if(empty($db)) return 0;
		if($days <= 0) {
			$s = my_ai_job_setting();
			$days = intval($s['job_keep_days']);
		}
		if($days <= 0) return 0;
		$now = isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time();
		$before = $now - $days * 86400;
		$tp = $db->tablepre;
		return db_exec("DELETE FROM `{$tp}my_ai_job` WHERE status IN (2,3) AND finish_date > 0 AND finish_date < $before");
	}
}
