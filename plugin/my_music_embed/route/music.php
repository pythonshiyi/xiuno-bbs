<?php
!defined('DEBUG') AND exit('Forbidden');

include_once APP_PATH.'plugin/my_music_embed/model/music.func.php';
my_music_db_init();

$setting = my_music_setting();
empty($setting['enable']) AND message(-1, '原创音乐分享广场未开启');

$action = param('action');
$sub    = param(1);
$uid    = intval(isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0);
$gid    = intval(isset($GLOBALS['gid']) ? $GLOBALS['gid'] : 0);

/* ============ 元数据（公开，GET；供帖子内音乐卡展示富信息） ============ */
if($action == 'meta') {
	my_music_meta_rate_ok() OR message(-1, '请求过于频繁，请稍后再试');
	$u = trim((string)param('url', '', FALSE));
	$p = my_music_parse_url($u);
	empty($p['ok']) AND message(-1, '无法识别该链接');
	$meta = my_music_fetch_meta($p);
	message(0, array(
		'platform'      => $p['platform'],
		'platform_name' => $p['platform_name'],
		'page_url'      => $p['page_url'],
		'embed_url'     => !empty($setting['embed_enabled']) ? $p['embed_url'] : '',
		'embed'         => (!empty($setting['embed_enabled']) && !empty($p['embed_url'])) ? 1 : 0,
		'title'         => isset($meta['title']) ? $meta['title'] : '',
		'artist'        => isset($meta['artist']) ? $meta['artist'] : '',
		'cover'         => isset($meta['cover']) ? $meta['cover'] : '',
		'summary'       => isset($meta['summary']) ? $meta['summary'] : '',
	));
}

/* ============================ 解析预览 ============================ */
if($method == 'POST' && $action == 'parse') {
	empty($uid) AND $setting['require_login_to_publish'] AND message(-1, '请先登录');
	my_music_rate_ok($uid) OR message(-1, '操作过于频繁，请稍后再试');
	$url = trim((string)param('url', '', FALSE));
	$parsed = my_music_parse_url($url);
	empty($parsed['ok']) AND message(-1, '无法识别该链接，请粘贴网易云 / QQ音乐 / 汽水音乐的分享链接');
	$meta = my_music_fetch_meta($parsed);
	message(0, array(
		'platform'      => $parsed['platform'],
		'platform_name' => $parsed['platform_name'],
		'page_url'      => $parsed['page_url'],
		'embed_url'     => ($setting['embed_enabled'] ? $parsed['embed_url'] : ''),
		'embed'         => ($setting['embed_enabled'] && !empty($parsed['embed_url'])) ? 1 : 0,
		'title'         => isset($meta['title']) ? $meta['title'] : '',
		'artist'        => isset($meta['artist']) ? $meta['artist'] : '',
		'cover'         => isset($meta['cover']) ? $meta['cover'] : '',
		'summary'       => isset($meta['summary']) ? $meta['summary'] : '',
	));
}

/* ============================== 发布 ============================== */
if($method == 'POST' && $action == 'publish') {
	empty($uid) AND message(-1, '请先登录');
	my_music_rate_ok($uid) OR message(-1, '操作过于频繁，请稍后再试');
	$url = trim((string)param('url', '', FALSE));
	$parsed = my_music_parse_url($url);
	empty($parsed['ok']) AND message(-1, '无法识别该链接');

	// 用户可补充/修正标题与歌手（为空则用抓取结果）
	$meta = my_music_fetch_meta($parsed);
	$user_title  = trim((string)param('title', '', FALSE));
	$user_artist = trim((string)param('artist', '', FALSE));
	if($user_title !== '')  $meta['title']  = $user_title;
	if($user_artist !== '') $meta['artist'] = $user_artist;

	my_music_moderate($meta['title'].' '.$meta['artist']) OR message(-1, '内容包含被屏蔽的词语');
	if(function_exists('xn_strlen') && $parsed['platform'] === 'other') {
		// 外部链接仍需登录与基础校验，但允许发布为跳转卡片
	}

	$is_public = param('is_public', 1) ? 1 : 0;
	$r = my_music_publish($uid, $parsed, $meta, $is_public);
	empty($r['ok']) AND message(-1, $r['error']);
	$item = my_music_read($r['id']);

	// 同步内容广场（可选）
	$item AND my_music_hub_sync($item);

	$share = url('music-view-'.intval($r['id']));
	message(0, array(
		'id'      => intval($r['id']),
		'updated' => !empty($r['updated']) ? 1 : 0,
		'url'     => $share,
	));
}

/* ============================== 删除 ============================== */
if($method == 'POST' && $action == 'delete') {
	empty($uid) AND message(-1, '请先登录');
	$id = intval(param('id'));
	my_music_delete($id, $uid, $gid) OR message(-1, '无权删除');
	message(0, '已删除');
}

/* ============================ 互动：赞 / 藏 ============================ */
if($method == 'POST' && in_array($action, array('like','fav'), TRUE)) {
	empty($uid) AND message(-1, '请先登录');
	$id = intval(param('id'));
	$item = my_music_read($id);
	empty($item) AND message(-1, '内容不存在');
	$r = my_music_action_toggle($id, $uid, $action);
	if(!empty($r['changed']) && !empty($r['active']) && intval($item['uid']) !== $uid) {
		$label = $action == 'like' ? '点赞' : '收藏';
		if(function_exists('my_ai_hub_notify')) {
			my_ai_hub_notify(intval($item['uid']), '有人'.$label.'了你的音乐《'.my_music_clip($item['title'], 30).'》', $uid);
		}
	}
	message(0, array('active'=>!empty($r['active']) ? 1 : 0, 'count'=>intval($r['count'])));
}

/* ============================ 晒到论坛 ============================ */
if($method == 'POST' && $action == 'post_thread') {
	empty($uid) AND message(-1, '请先登录');
	empty($setting['forum_fid']) AND message(-1, '管理员尚未配置「晒到论坛」目标版块');
	$id = intval(param('id'));
	$item = my_music_read($id);
	empty($item) AND message(-1, '内容不存在');
	(intval($item['uid']) === $uid || $gid == 1) OR message(-1, '无权操作');
	$r = my_music_post_thread($item, intval($setting['forum_fid']), $uid);
	empty($r['ok']) AND message(-1, $r['error']);
	message(0, url('thread-'.$r['tid']));
}

/* ============================== 详情页 ============================== */
if($sub == 'view') {
	$id = intval(param(2, 0));
	$item = my_music_read($id);
	empty($item) AND message(-1, '内容不存在或已删除');
	if(empty($item['is_public']) && intval($item['uid']) !== $uid && $gid != 1) message(-1, '该内容未公开');
	my_music_view_inc($id);
	$item['views'] = intval($item['views']) + 1;

	$author = $item['uid'] ? user_read_cache(intval($item['uid'])) : array();
	$platform = my_music_platform_meta($item['platform']);
	$is_owner = (intval($item['uid']) === $uid);
	$mme_embed = !empty($setting['embed_enabled']) && $item['embed_url'] !== '';

	$acts = my_music_action_bulk(array($id), $uid);
	$like_count = isset($acts['like'][$id]) ? $acts['like'][$id] : 0;
	$fav_count  = isset($acts['fav'][$id]) ? $acts['fav'][$id] : 0;
	$liked = !empty($acts['mine'][$id]['like']);
	$faved = !empty($acts['mine'][$id]['fav']);
	$related = my_music_related($item, 6);
	$rel_info = my_music_enrich($related, $uid);
	$rel_authors = $rel_info['authors'];
	$rel_acts = $rel_info['acts'];

	$header['title'] = $item['title'].($item['artist'] !== '' ? ' - '.$item['artist'] : '').' - 音乐 - '.$conf['sitename'];
	$header['mobile_title'] = $item['title'];
	$header['description'] = my_music_clip($item['summary'], 120);
	include _include(APP_PATH.'plugin/my_music_embed/view/htm/music_detail.htm');
	exit;
}

/* ============================ 我的音乐 ============================ */
if($sub == 'my') {
	empty($uid) AND message(-1, '请先登录');
	$page = max(1, intval(param(2, 1)));
	$pagesize = intval($setting['per_page']);
	$cond = array('uid'=>$uid);
	$total = my_music_count($cond);
	$list = my_music_list($cond, $page, $pagesize);
	$pagination = pagination(url('music-my-{page}'), $total, $page, $pagesize);
	$enrich = my_music_enrich($list, $uid);
	$acts = $enrich['acts'];
	$authors = $enrich['authors'];
	$type = '';
	$mme_tab = 'my';
	$mme_logged = !empty($uid);
	$header['title'] = '我的音乐 - '.$conf['sitename'];
	include _include(APP_PATH.'plugin/my_music_embed/view/htm/music.htm');
	exit;
}

/* ============================ 音乐墙（默认） ============================ */
$types = my_music_platforms();
// 路由段：?music.htm | ?music-wall-{page}.htm | ?music-{platform}[-{page}].htm
$type = '';
if($sub === 'wall') {
	$page = max(1, intval(param(2, 1)));
	$urlbase = 'music-wall-{page}';
} elseif($sub !== '' && isset($types[$sub])) {
	$type = $sub;
	$page = max(1, intval(param(2, 1)));
	$urlbase = 'music-'.$type.'-{page}';
} else {
	$page = 1;
	$urlbase = 'music-wall-{page}';
}
$pagesize = intval($setting['per_page']);
$sort = param('sort', 'new');
in_array($sort, array('new','hot'), TRUE) OR $sort = 'new';
$q = trim((string)param('q', '', FALSE));
$cond = array('is_public'=>1);
$type !== '' AND $cond['platform'] = $type;
if($q !== '') {
	$total = my_music_search_count($q, $type);
	$list = my_music_search($q, $type, $page, $pagesize, $sort);
} else {
	$total = my_music_count($cond);
	$list = my_music_list($cond, $page, $pagesize, $sort);
}
$qs = ($sort !== 'new' ? '&sort='.$sort : '').($q !== '' ? '&q='.urlencode($q) : '');
$pagination = pagination(url($urlbase).$qs, $total, $page, $pagesize);
$enrich = my_music_enrich($list, $uid);
$acts = $enrich['acts'];
$authors = $enrich['authors'];
$mme_tab = 'wall';
$mme_logged = !empty($uid);
$header['title'] = '原创音乐分享广场 - '.$conf['sitename'];
$header['mobile_title'] = '原创音乐分享广场';
include _include(APP_PATH.'plugin/my_music_embed/view/htm/music.htm');
exit;
