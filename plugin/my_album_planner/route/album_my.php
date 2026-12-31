<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_album_planner/model/album.func.php';
my_album_db_init();

empty($uid) AND message(-1, '请先登录');

$page     = max(1, intval(param(2, 1)));
$pagesize = 12;
$total    = my_album_count($uid);
$list     = my_album_list($uid, $page, $pagesize);
$pagination = pagination(url("my-albums-{page}"), $total, $page, $pagesize);

$setting = my_album_setting();
$header['title'] = '我的专辑企划 - '.$conf['sitename'];
$header['mobile_title'] = '我的企划';

include _include(APP_PATH.'plugin/my_album_planner/view/htm/my_albums.htm');
