<?php
!defined('DEBUG') AND exit('Access Denied.');

$q = my_search_clean_q(param('q', '', FALSE));
$type = (string)param('type', 'all');
$type_labels = array('all'=>'全部','thread'=>'话题','plaza'=>'广场','music'=>'音乐','user'=>'用户');
if(!isset($type_labels[$type])) $type = 'all';
$page = max(1, min(50, intval(param('page', 1))));
$pagesize = 20;
$thread_type = (string)param('thread_type', '');
$thread_tag = trim((string)param('tag', '', FALSE));
$thread_status = (string)param('status', '');
$thread_unanswered = param('unanswered') ? 1 : 0;
$thread_filters = array();
if($thread_type !== '') $thread_filters['type'] = $thread_type;
if($thread_tag !== '') $thread_filters['tag'] = $thread_tag;
if($thread_status !== '') $thread_filters['status'] = $thread_status;
if($thread_unanswered) $thread_filters['unanswered'] = 1;

$res = my_search_run($q, $type, intval($gid), $page, $pagesize, $thread_filters);
$counts = $res['counts'];
$total = $res['total'];
$search_extra = array();
foreach(array('thread_type'=>$thread_type, 'tag'=>$thread_tag, 'status'=>$thread_status, 'unanswered'=>$thread_unanswered ? 1 : '') as $k=>$v) { if($v !== '' && $v !== 0) $search_extra[$k] = $v; }

$header['title'] = ($q !== '' ? $q.' - ' : '').'全站搜索 - '.$conf['sitename'];
$header['keywords'] = $q !== '' ? $q.',搜索,话题,广场,音乐' : '搜索,话题,广场,音乐';
$header['description'] = $q !== '' ? ('搜索「'.$q.'」的相关话题、AI 内容广场、原创音乐与用户结果。') : '全站聚合搜索：话题、AI 内容广场、原创音乐与用户。';
$header['mobile_title'] = '搜索';

$pagination = '';
if($type !== 'all' && $total > $pagesize) {
	$pagination = pagination(url('search', array_merge(array('q'=>$q, 'type'=>$type, 'page'=>'{page}'), $search_extra)), $total, $page, $pagesize);
}

include _include(APP_PATH.'plugin/my_search/view/htm/search.htm');
