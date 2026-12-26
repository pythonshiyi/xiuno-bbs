<?php exit; ?>
<?php
// Hook: model_xn_html_safe_new_before.php
// 允许现代富文本编辑器（UMEditor / UEditor / TinyMCE）产生的标签与 CSS 属性，
// 使表格、颜色、对齐、标题、音视频等在帖子中正常显示。
//
// 注意：$white_tag 是“允许的标签名”的一维数组；属性白名单由 $white_value（普通属性）
// 与 $white_css（style 属性）统一控制，因此这里只追加标签名与属性，不做无意义的键值覆盖。

// 1) 追加允许的标签（幂等，已存在则不重复添加）
$theme_extra_tags = array(
	'video', 'audio', 'source', 'track',
	'strike', 's', 'sub', 'sup', 'small',
	'figure', 'figcaption', 'details', 'summary', 'mark'
);
foreach($theme_extra_tags as $theme_tag) {
	if(!in_array($theme_tag, $white_tag)) $white_tag[] = $theme_tag;
}

// 2) 追加允许的普通属性
$white_value['src']        = array('pcre', '', array($pattern['img_url']));
$white_value['poster']     = array('pcre', '', array($pattern['img_url']));
$white_value['controls']   = array('pcre', '', array('#^[\w\s\-]*$#'));
$white_value['preload']    = array('list', 'metadata', array('none', 'metadata', 'auto', ''));
$white_value['muted']      = array('pcre', '', array('#^[\w\s\-]*$#'));
$white_value['loop']       = array('pcre', '', array('#^[\w\s\-]*$#'));
$white_value['playsinline']= array('pcre', '', array('#^[\w\s\-]*$#'));
$white_value['colspan']    = array('range', 1, array(1, 100));
$white_value['rowspan']    = array('range', 1, array(1, 100));
$white_value['scope']      = array('list', '', array('row', 'col', 'rowgroup', 'colgroup'));

// 3) 追加允许的 CSS 属性（style 内联样式）
$white_css['display']       = array('list', 'block', array('block', 'inline', 'inline-block', 'table', 'table-cell', 'flex', 'grid', 'none'));
$white_css['overflow']      = array('list', 'auto', array('auto', 'scroll', 'hidden', 'visible'));
$white_css['overflow-x']    = array('list', 'auto', array('auto', 'scroll', 'hidden', 'visible'));
$white_css['overflow-y']    = array('list', 'auto', array('auto', 'scroll', 'hidden', 'visible'));
$white_css['box-shadow']    = array('pcre', '', array($pattern['css']));
$white_css['border-radius'] = array('pcre', '', array($pattern['css']));
$white_css['float']         = array('list', 'none', array('left', 'right', 'none'));
$white_css['text-decoration'] = array('pcre', '', array($pattern['safe']));
$white_css['white-space']   = array('list', 'normal', array('normal', 'nowrap', 'pre', 'pre-wrap'));
$white_css['word-wrap']     = array('list', 'normal', array('normal', 'break-word'));
$white_css['word-break']    = array('list', 'normal', array('normal', 'break-all', 'break-word'));
$white_css['opacity']       = array('range', 1, array(0, 1));
$white_css['letter-spacing']= array('pcre', '', array($pattern['safe']));
