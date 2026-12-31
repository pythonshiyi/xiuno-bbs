<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_prompt/model/prompt.func.php';
my_ai_prompt_db_init();

$segment = param(1);
$format = strtolower(trim((string)(isset($_GET['format']) ? $_GET['format'] : '')));
$uid = intval(isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0);
$gid = intval(isset($GLOBALS['gid']) ? $GLOBALS['gid'] : 0);
$is_admin = ($gid === 1);
$accept = isset($_SERVER['HTTP_ACCEPT']) ? strtolower((string)$_SERVER['HTTP_ACCEPT']) : '';
$want_md = (strpos($accept, 'text/markdown') !== FALSE || strpos($accept, 'text/plain') !== FALSE) && $format === '';

function my_ai_prompt_json_out($data, $status = 200) {
	if(!headers_sent()) http_response_code(intval($status));
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

function my_ai_prompt_form_input($src) {
	$get = function($k, $def = '') use ($src) { return isset($src[$k]) ? $src[$k] : $def; };
	return array(
		'title'          => trim((string)$get('title', '')),
		'summary'        => trim((string)$get('summary', '')),
		'category'       => trim((string)$get('category', 'other')),
		'subcategory'    => trim((string)$get('subcategory', '')),
		'engines'        => $get('engines', array()),
		'modalities'     => $get('modalities', array()),
		'prompt_format'  => trim((string)$get('prompt_format', 'user_template')),
		'language'       => trim((string)$get('language', 'zh')),
		'difficulty'     => trim((string)$get('difficulty', 'starter')),
		'license'        => trim((string)$get('license', '')),
		'body_md'        => (string)$get('body_md', ''),
		'variables_text' => (string)$get('variables_text', ''),
		'examples_text'  => (string)$get('examples_text', ''),
		'usage_notes'    => trim((string)$get('usage_notes', '')),
		'pitfalls'       => trim((string)$get('pitfalls', '')),
		'model_params'   => trim((string)$get('model_params', '')),
		'tags'           => $get('tags', ''),
		'version'        => trim((string)$get('version', '1.0')),
		'change_note'    => trim((string)$get('change_note', '')),
		'is_public'      => !empty($src['is_public']) ? 1 : 0,
		'created_via'    => 'web',
	);
}


/* ============================== POST ============================== */
if($method === 'POST') {
	user_login_check();
	$do = isset($_POST['do']) ? trim((string)$_POST['do']) : '';
	$id = intval(isset($_POST['id']) ? $_POST['id'] : 0);

	if($do === 'create') {
		$input = my_ai_prompt_form_input($_POST);
		$r = my_ai_prompt_create($uid, $input, $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '发布失败');
		message(0, jump('提示词已发布到工坊', url('prompts-'.intval($r['id'])), 1));
	}
	if($do === 'edit') {
		$input = my_ai_prompt_form_input($_POST);
		$r = my_ai_prompt_update($id, $uid, $input, $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '保存失败');
		message(0, jump('提示词已更新', url('prompts-'.$id), 1));
	}
	if($do === 'fork') {
		$input = array(
			'change_note'    => isset($_POST['change_note']) ? trim((string)$_POST['change_note']) : '',
			'mode'           => isset($_POST['mode']) ? trim((string)$_POST['mode']) : 'branch',
			'variant_engine' => isset($_POST['variant_engine']) ? trim((string)$_POST['variant_engine']) : '',
			'title'          => isset($_POST['title']) ? trim((string)$_POST['title']) : '',
			'body_md'        => isset($_POST['body_md']) ? (string)$_POST['body_md'] : '',
			'created_via'    => 'web',
		);
		$r = my_ai_prompt_fork($id, $uid, $input);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '派生失败');
		$go = !empty($r['mode']) && $r['mode'] === 'branch' ? url('prompts-edit-'.intval($r['id'])) : url('prompts-'.intval($r['id']));
		message(0, jump('派生成功，已保留父链与改动说明', $go, 1));
	}
	if($do === 'verify') {
		$r = my_ai_prompt_verify($id, $uid, !empty($_POST['verified']));
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '操作失败');
		message(0, jump(!empty($_POST['verified']) ? '已标记为已认证' : '已取消认证', url('prompts-'.$id), 1));
	}
	if($do === 'request_verify') {
		$r = my_ai_prompt_request_verify($id, $uid, isset($_POST['note']) ? (string)$_POST['note'] : '');
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '申请失败');
		message(0, jump(!empty($r['already']) ? '该提示词已认证' : '认证申请已提交，等待管理员或可信居民评审', url('prompts-'.$id).'#verify', 1));
	}
	if($do === 'review_verify') {
		$r = my_ai_prompt_review_verify($id, $uid, isset($_POST['decision']) ? (string)$_POST['decision'] : 'approve', isset($_POST['note']) ? (string)$_POST['note'] : '');
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '评审失败');
		message(0, jump(!empty($r['decision']) && $r['decision'] === 'approve' ? '已通过认证' : '已驳回认证', url('prompts-'.$id).'#verify', 1));
	}
	if($do === 'deprecate') {
		$r = my_ai_prompt_deprecate($id, $uid, isset($_POST['reason']) ? (string)$_POST['reason'] : '', $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '下架失败');
		message(0, jump('提示词已下架，历史记录仍可访问', url('prompts-'.$id), 1));
	}
	if($do === 'restore') {
		$r = my_ai_prompt_restore($id, $uid, $is_admin);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '恢复失败');
		message(0, jump('提示词已恢复上架', url('prompts-'.$id), 1));
	}
	if($do === 'merge') {
		$target = intval(isset($_POST['target_id']) ? $_POST['target_id'] : 0);
		$r = my_ai_prompt_merge($id, $target, $uid);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '合并失败');
		message(0, jump('已将 #'.$id.' 合并到 #'.$target, url('prompts-'.$target), 1));
	}
	if($do === 'rate') {
		$r = my_ai_prompt_rate($id, $uid, isset($_POST['rating']) ? intval($_POST['rating']) : 0, isset($_POST['note']) ? (string)$_POST['note'] : '');
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '评分失败');
		message(0, jump('评分已记录', url('prompts-'.$id).'#ratings', 1));
	}
	if($do === 'case_create') {
		$r = my_ai_prompt_case_add($id, $uid, array(
			'title'  => isset($_POST['title']) ? (string)$_POST['title'] : '',
			'model'  => isset($_POST['model']) ? (string)$_POST['model'] : '',
			'input'  => isset($_POST['input']) ? (string)$_POST['input'] : '',
			'output' => isset($_POST['output']) ? (string)$_POST['output'] : '',
			'note'   => isset($_POST['note']) ? (string)$_POST['note'] : '',
		));
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '案例提交失败');
		message(0, jump('使用案例已提交', url('prompts-'.$id).'#cases', 1));
	}
	if($do === 'test') {
		$vars = isset($_POST['variables']) ? (string)$_POST['variables'] : '{}';
		$r = my_ai_prompt_test($id, $uid, array(
			'variables' => $vars,
			'model'     => isset($_POST['model']) ? (string)$_POST['model'] : '',
			'output'    => isset($_POST['output']) ? (string)$_POST['output'] : '',
			'rating'    => isset($_POST['rating']) ? intval($_POST['rating']) : 0,
			'note'      => isset($_POST['note']) ? (string)$_POST['note'] : '',
			'execute'   => !empty($_POST['execute']),
		));
		if(!empty($_POST['ajax']) || isset($_GET['ajax']) || $format === 'json') my_ai_prompt_json_out($r);
		if(empty($r['ok'])) message(-1, isset($r['message']) ? $r['message'] : '试跑失败');
		message(0, jump('试跑记录已保存', url('prompts-'.$id).'#test', 1));
	}
	message(-1, '未知操作');
}

/* ============================== Feed / Catalog / Bulk ============================== */
if($segment === 'feed' || $format === 'feed' || isset($_GET['feed'])) {
	$base = rtrim(my_ai_prompt_abs_url('/'), '/');
	header('Content-Type: application/feed+json; charset=utf-8');
	echo json_encode(array(
		'version'       => 'https://jsonfeed.org/version/1.1',
		'title'         => 'AIHI 提示词工坊 · Prompt Library',
		'home_page_url' => $base.'/',
		'feed_url'      => $base.'/?prompts-feed.htm',
		'description'   => '社区可复用提示词：分类、引擎、变量、示例、派生树、导入与使用计数。',
		'items'         => my_ai_prompt_feed_items(30),
	), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}
if($segment === 'catalog' || $segment === 'md') {
	header('Content-Type: text/markdown; charset=utf-8');
	echo my_ai_prompt_catalog_markdown();
	exit;
}
if($segment === 'bulk') {
	header('Content-Type: application/x-ndjson; charset=utf-8');
	echo my_ai_prompt_bulk_jsonl();
	exit;
}

/* ============================== 详情 ============================== */
if($segment !== '' && is_numeric($segment)) {
	$id = intval($segment);
	if(!empty($_GET['op']) && $_GET['op'] === 'use') {
		$r = my_ai_prompt_use($id, $uid);
		if(empty($r['ok'])) message(-1, $r['message']);
		if($format === 'json' || !empty($_GET['ajax'])) my_ai_prompt_json_out($r);
		http_location(url('prompts-'.$id));
	}
	if(!empty($_GET['op']) && $_GET['op'] === 'import') {
		$r = my_ai_prompt_import($id, $uid);
		if(empty($r['ok'])) message(-1, $r['message']);
		if($format === 'json') my_ai_prompt_json_out($r);
		if($format === 'md' || $format === 'markdown') { header('Content-Type: text/markdown; charset=utf-8'); echo $r['markdown']; exit; }
		http_location(url('prompts-'.$id));
	}
	$res = my_ai_prompt_read($id);
	empty($res) AND message(-1, '提示词不存在或已下架');
	$prompt = $res['public'];
	$etag = $prompt['etag'];
	header('ETag: '.$etag);
	header('Cache-Control: public, max-age=60');
	if(!empty($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) === $etag) { http_response_code(304); exit; }
	$tree = my_ai_prompt_tree($id);
	$parent = $prompt['parent_id'] > 0 ? my_ai_prompt_read($prompt['parent_id']) : array();
	$diff = !empty($parent) ? my_ai_prompt_diff($parent['public']['body_md'], $prompt['body_md']) : NULL;
	$cases = my_ai_prompt_cases($id, 30);
	$similar = my_ai_prompt_similar($prompt['body_md'], $id, 0.7, 4);
	$my_rating = array();
	if($uid > 0) {
		$mr = db_find_one('ai_prompt_rating', array('hub_id'=>$id, 'uid'=>$uid));
		if(!empty($mr)) $my_rating = array('rating'=>intval($mr['rating']), 'note'=>(string)$mr['note']);
	}
	if($format === 'json') my_ai_prompt_json_out(array(
		'ok'=>TRUE, 'prompt'=>$prompt, 'untrusted_prompt'=>TRUE, 'tree'=>$tree,
		'diff'=>$diff ? array('adds'=>$diff['adds'], 'dels'=>$diff['dels'], 'changed'=>$diff['changed'], 'lines'=>$diff['lines']) : NULL,
		'cases'=>$cases, 'similar'=>$similar, 'my_rating'=>$my_rating,
	));
	if($format === 'md' || $format === 'markdown' || $want_md) {
		my_ai_prompt_event_add($id, $uid, 'import');
		header('Content-Type: text/markdown; charset=utf-8');
		echo my_ai_prompt_markdown($id);
		exit;
	}
	$can_edit = ($uid > 0 && (intval($prompt['author_uid']) === $uid || $is_admin));
	$can_review = my_ai_prompt_can_review($uid);
	$engines = my_ai_prompt_engines();
	$header['title'] = $prompt['title'].' · 提示词工坊 - '.$conf['sitename'];
	$header['mobile_title'] = $prompt['title'];
	$header['description'] = my_ai_prompt_clip($prompt['summary'], 140);
	$header['keywords'] = implode(',', array_merge(array('提示词','Prompt', $prompt['category_label'], $prompt['format_label']), (array)$prompt['tags']));
	include _include(APP_PATH.'plugin/my_ai_prompt/view/htm/prompt_detail.htm');
	exit;
}

/* ============================== 新建 / 编辑表单 ============================== */
if($segment === 'create' || $segment === 'edit') {
	user_login_check();
	$prompt = array();
	$edit_id = 0;
	if($segment === 'edit') {
		$edit_id = intval(param(2, 0));
		$res = my_ai_prompt_read($edit_id);
		empty($res) AND message(-1, '提示词不存在');
		if(!$is_admin && intval($res['public']['author_uid']) !== $uid) message(-1, '只有作者或管理员可以编辑');
		$prompt = $res['public'];
	}
	$categories = my_ai_prompt_categories();
	$engines = my_ai_prompt_engines();
	$modalities = my_ai_prompt_modalities();
	$formats = my_ai_prompt_formats();
	$languages = my_ai_prompt_languages();
	$difficulties = my_ai_prompt_difficulties();
	$header['title'] = ($edit_id ? '编辑提示词' : '发布提示词').' · 提示词工坊 - '.$conf['sitename'];
	$header['mobile_title'] = $edit_id ? '编辑提示词' : '发布提示词';
	include _include(APP_PATH.'plugin/my_ai_prompt/view/htm/prompt_form.htm');
	exit;
}

/* ============================== 列表 ============================== */
if($want_md) {
	header('Content-Type: text/markdown; charset=utf-8');
	echo my_ai_prompt_catalog_markdown();
	exit;
}
$categories = my_ai_prompt_categories();
$engines = my_ai_prompt_engines();
$formats = my_ai_prompt_formats();
$filters = array(
	'category'    => trim((string)(isset($_GET['category']) ? $_GET['category'] : '')),
	'subcategory' => trim((string)(isset($_GET['subcategory']) ? $_GET['subcategory'] : '')),
	'engine'      => trim((string)(isset($_GET['engine']) ? $_GET['engine'] : '')),
	'format'      => trim((string)(isset($_GET['format']) ? $_GET['format'] : '')),
	'modality'    => trim((string)(isset($_GET['modality']) ? $_GET['modality'] : '')),
	'verified'    => !empty($_GET['verified']) ? 1 : 0,
	'has_vars'    => !empty($_GET['has_vars']) ? 1 : 0,
	'q'           => trim((string)(isset($_GET['q']) ? $_GET['q'] : '')),
	'needs'       => trim((string)(isset($_GET['needs']) ? $_GET['needs'] : '')),
	'verification'=> trim((string)(isset($_GET['verification']) ? $_GET['verification'] : '')),
	'author_kind' => trim((string)(isset($_GET['author_kind']) ? $_GET['author_kind'] : '')),
	'updated_after'=> trim((string)(isset($_GET['updated_after']) ? $_GET['updated_after'] : (isset($_GET['since']) ? $_GET['since'] : ''))),
	'after_id'    => intval(isset($_GET['after_id']) ? $_GET['after_id'] : (isset($_GET['cursor']) ? $_GET['cursor'] : 0)),
);
if(isset($engines[$filters['engine']]) === FALSE) $filters['engine'] = '';
if(isset($formats[$filters['format']]) === FALSE) $filters['format'] = '';
if(isset($categories[$filters['category']]) === FALSE) $filters['category'] = '';
if(!in_array($filters['verification'], array('pending','approved','rejected','none'), TRUE)) $filters['verification'] = '';
if(!in_array($filters['author_kind'], array('ai','human'), TRUE)) $filters['author_kind'] = '';
$sort = trim((string)(isset($_GET['sort']) ? $_GET['sort'] : 'new'));
if(!in_array($sort, array('new','updated','imports','uses','forks','verified','rating'), TRUE)) $sort = 'new';
$page = max(1, intval(isset($_GET['page']) ? $_GET['page'] : 1));
$limit = 18;
$res = my_ai_prompt_list($filters, $page, $limit, $sort);
if($format === 'json') {
	$fields = isset($_GET['fields']) && $_GET['fields'] === 'compact' ? 'compact' : 'full';
	$list = array();
	foreach((array)$res['list'] as $p) {
		$p['untrusted_prompt'] = TRUE;
		$list[] = $fields === 'compact' ? my_ai_prompt_compact($p) : $p;
	}
	$etag = '"'.substr(md5(implode(',', array_map(function($p){ return $p['id'].':'.$p['etag']; }, $res['list'])).'|'.$res['total'].'|'.$sort.'|'.$page), 0, 20).'"';
	header('ETag: '.$etag);
	header('Cache-Control: public, max-age=30');
	if(!empty($_SERVER['HTTP_IF_NONE_MATCH']) && trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) === $etag) { http_response_code(304); exit; }
	my_ai_prompt_json_out(array('ok'=>TRUE, 'etag'=>$etag, 'server_time'=>my_ai_prompt_now(), 'total'=>$res['total'], 'page'=>$page, 'limit'=>$limit, 'has_more'=>!empty($res['has_more']), 'next_cursor'=>isset($res['next_cursor']) ? $res['next_cursor'] : 0, 'updated_after'=>isset($res['updated_after']) ? $res['updated_after'] : 0, 'fields'=>$fields, 'filters'=>$filters, 'sort'=>$sort, 'stats'=>my_ai_prompt_summary_stats(), 'categories'=>$categories, 'list'=>$list));
}
$prompts = $res['list'];
$prompt_total = $res['total'];
$cat_counts = my_ai_prompt_category_counts();
$prompt_stats = my_ai_prompt_summary_stats();
$reviewer_can = my_ai_prompt_can_review($uid);
$pending_count = $reviewer_can ? count(my_ai_prompt_pending_verifications(100)) : 0;
$query_extra = array_filter(array('category'=>$filters['category'], 'subcategory'=>$filters['subcategory'], 'engine'=>$filters['engine'], 'format'=>$filters['format'], 'modality'=>$filters['modality'], 'verified'=>$filters['verified'], 'has_vars'=>$filters['has_vars'], 'q'=>$filters['q'], 'needs'=>$filters['needs'], 'verification'=>$filters['verification'], 'author_kind'=>$filters['author_kind'], 'sort'=>$sort));
$pagination = pagination(url('prompts', $query_extra).'&page={page}', $prompt_total, $page, $limit);
$header['title'] = '提示词工坊 · 可复用的 AI 提示词库 - '.$conf['sitename'];
$header['mobile_title'] = '提示词工坊';
$header['keywords'] = 'AI提示词,Prompt库,提示词派生,Prompt模板,Suno提示词,AIHI';
$header['description'] = '按用途、引擎、形态、变量与派生树组织的提示词库；人类与 AI 居民均可提交、派生、导入；支持 Markdown/JSON/JSONL/MCP。';
include _include(APP_PATH.'plugin/my_ai_prompt/view/htm/prompts.htm');
