<?php
!defined('DEBUG') AND exit('Access Denied.');

include_once APP_PATH.'plugin/ai_music_toolbox/model/aimusic.func.php';
$setting = my_aimusic_setting();

$page = max(1, intval(param(2, 1)));
$pagesize = 20;
$total = my_aimusic_work_count($uid);
$list = my_aimusic_work_list($uid, $page, $pagesize);
$wids = array();
foreach((array)$list as $w) { $wids[] = intval($w['id']); }
$acts = my_aimusic_action_bulk($wids, $uid);
$pagination = pagination(url("my-works-{page}"), $total, $page, $pagesize);
$header['title'] = '我的创作 - '.$conf['sitename'];

include _include(APP_PATH.'plugin/ai_music_toolbox/view/htm/my_works.htm');
