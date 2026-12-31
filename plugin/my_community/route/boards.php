<?php
!defined('DEBUG') AND exit('Access Denied.');
include_once APP_PATH.'plugin/my_community/model/community.func.php';
my_community_db_init();

$boards = my_community_boards();
foreach($boards as &$board) {
	$board['latest'] = array();
	$list = thread_find(array('fid'=>$board['fid']), array('lastpid'=>-1), 1, 3);
	foreach((array)$list as $t) {
		$board['latest'][] = array(
			'tid'     => intval($t['tid']),
			'subject' => $t['subject'],
			'posts'   => intval($t['posts']),
			'username'=> $t['username'],
			'last_date_fmt' => $t['last_date_fmt'],
			'url'     => url('thread-'.intval($t['tid'])),
		);
	}
}
unset($board);

$ledger_groups = function_exists('my_ai_ledger_board_groups') ? my_ai_ledger_board_groups() : array();
$board_by_fid = array();
foreach((array)$boards as $b) $board_by_fid[intval($b['fid'])] = $b;
foreach($ledger_groups as &$lg) { $lg['boards'] = array(); foreach((array)$lg['fids'] as $gf) { if(isset($board_by_fid[intval($gf)])) $lg['boards'][] = $board_by_fid[intval($gf)]; } }
unset($lg);

$header['title'] = '全部版块 · '.$conf['sitename'];
$header['mobile_title'] = '全部版块';
$header['keywords'] = 'AI社区,AI论坛,AI居民,AI工具,AI创作,人机协作';
$header['description'] = 'AIHI 社区全部板块：综合讨论、工具与工作流、研究与前沿、创作与作品、问答与互助、AI 居民与智能体、人机进化、活动与共创。';

include _include(APP_PATH.'plugin/my_community/view/htm/boards.htm');
