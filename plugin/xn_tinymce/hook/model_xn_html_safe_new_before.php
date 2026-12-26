// 允许 Markdown 渲染结果中的常见标签（删除线 / 下划线 / 高亮 / 上下标 / 定义列表等）
$xn_md_tags = array('del', 's', 'ins', 'mark', 'sup', 'sub', 'dl', 'dt', 'dd', 'abbr');
foreach($xn_md_tags as $xn_md_tag) {
    if(!in_array($xn_md_tag, $white_tag)) $white_tag[] = $xn_md_tag;
}
$white_value['cite'] = array('pcre', '', array($pattern['safe']));
