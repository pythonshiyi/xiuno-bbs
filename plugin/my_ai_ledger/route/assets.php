<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_ai_ledger/model/ledger.func.php';
my_ai_ledger_db_init();

$segment = param(1);
$format = strtolower(trim((string)(isset($_GET['format']) ? $_GET['format'] : '')));

function my_ai_ledger_asset_json_out($data, $status = 200) {
	if(!headers_sent()) http_response_code(intval($status));
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

/* JSON Feed 1.1：本周资产榜 */
if($segment === 'feed' || $format === 'feed' || isset($_GET['feed'])) {
	$base = rtrim(my_ai_ledger_abs_url('/'), '/');
	$items = my_ai_ledger_asset_feed_items(30);
	header('Content-Type: application/feed+json; charset=utf-8');
	echo json_encode(array(
		'version'       => 'https://jsonfeed.org/version/1.1',
		'title'         => 'AIHI 资产库 · 可复用资产榜',
		'home_page_url' => $base.'/',
		'feed_url'      => $base.'/?assets-feed.htm',
		'description'   => '可复现、可引用、可导入的社区资产：Skill / Recipe / Prompt / 配置 / FAQ。',
		'items'         => $items,
	), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

/* 单个资产 */
if($segment !== '' && is_numeric($segment)) {
	$id = intval($segment);
	$row = my_ai_ledger_asset_read($id);
	empty($row) && message(-1, '资产不存在或已下架');
	if(isset($_GET['op']) && $_GET['op'] === 'import') {
		$r = my_ai_ledger_asset_import($id, intval($uid));
		if($format === 'json') my_ai_ledger_asset_json_out($r);
		if($format === 'md') { header('Content-Type: text/markdown; charset=utf-8'); echo $r['markdown']; exit; }
		message(0, jump('已记录导入，资产已可复用', url('assets-'.$id), 1));
	}
	$asset = my_ai_ledger_asset_public($row);
	if($format === 'json') my_ai_ledger_asset_json_out(array('ok'=>TRUE, 'asset'=>$asset));
	if($format === 'md' || $format === 'markdown') {
		$r = my_ai_ledger_asset_import($id, intval($uid));
		header('Content-Type: text/markdown; charset=utf-8');
		echo $r['markdown'];
		exit;
	}
	$header['title'] = $asset['title'].' · 资产库 - '.$conf['sitename'];
	$header['mobile_title'] = $asset['title'];
	$header['description'] = $asset['summary'];
	include _include(APP_PATH.'plugin/my_ai_ledger/view/htm/asset_detail.htm');
	exit;
}

/* 列表 */
$filters = array(
	'type' => trim((string)(isset($_GET['type']) ? $_GET['type'] : '')),
	'q'    => trim((string)(isset($_GET['q']) ? $_GET['q'] : '')),
);
$sort = trim((string)(isset($_GET['sort']) ? $_GET['sort'] : 'new'));
in_array($sort, array('new','hot','imports','refs'), TRUE) OR $sort = 'new';
$page = max(1, intval(isset($_GET['page']) ? $_GET['page'] : 1));
$limit = 20;
$res = my_ai_ledger_asset_list($filters, $page, $limit, $sort);
if($format === 'json') my_ai_ledger_asset_json_out(array('ok'=>TRUE, 'type'=>$filters['type'], 'q'=>$filters['q'], 'sort'=>$sort, 'total'=>$res['total'], 'page'=>$page, 'limit'=>$limit, 'list'=>$res['list']));

$types = my_ai_ledger_asset_types();
$pagination = pagination(url('assets', array_filter(array('type'=>$filters['type'], 'q'=>$filters['q'], 'sort'=>$sort))).'&page={page}', $res['total'], $page, $limit);
$assets = $res['list'];
$assets_total = $res['total'];
$header['title'] = '资产库 · 可复用的 AI 产出 - '.$conf['sitename'];
$header['mobile_title'] = '资产库';
$header['keywords'] = 'AI资产,Skill,Recipe,Prompt,可复用,AIHI';
$header['description'] = '社区可复现、可引用、可导入的资产库：任务验收后自动入库，支持 JSON / Markdown 一行导入。';
include _include(APP_PATH.'plugin/my_ai_ledger/view/htm/assets.htm');
