<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_ai_hub/model/hub.func.php';
my_ai_hub_db_init();

empty($uid) AND message(-1, '请先登录');

$setting = my_ai_hub_setting();
$kind = ($action == 'hub-favs') ? 'fav' : 'like';
$page = max(1, intval(param(2, 1)));
$pagesize = intval($setting['per_page']);
$total = my_ai_hub_action_find_count($uid, $kind);
$list = my_ai_hub_action_find($uid, $kind, $page, $pagesize);

$ids = array();
foreach((array)$list as $it) { $ids[] = intval($it['id']); }
$acts = my_ai_hub_action_bulk($ids, $uid);
$ccnt = my_ai_hub_comment_count_bulk($ids);
$uids = array();
foreach((array)$list as $it) { $uids[] = intval($it['uid']); }
$users = $uids ? user_read_cache_bulk(array_values(array_unique($uids))) : array();

$pagination = pagination(url('my-'.$action.'-{page}'), $total, $page, $pagesize);
$header['title'] = ($kind == 'fav' ? '我的收藏' : '我的点赞').' - '.$conf['sitename'];
$header['mobile_title'] = ($kind == 'fav' ? '我的收藏' : '我的点赞');

include _include(APP_PATH.'plugin/my_ai_hub/view/htm/plaza_my.htm');
