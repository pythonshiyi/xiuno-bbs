// Markdown（doctype=2）渲染为 HTML
if(!empty($arr['doctype']) && intval($arr['doctype']) == 2) {
    include_once APP_PATH.'plugin/xn_tinymce/model/markdown.func.php';
    xn_tinymce_markdown_format($arr, $gid);
}
