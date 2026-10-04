// Markdown 模式：用 message_md 覆盖 message，并标记 doctype=2（发主题）。
if(isset($_POST['editor_mode']) && $_POST['editor_mode'] === 'md' && isset($_POST['message_md'])) {
    $_POST['message'] = (string)$_POST['message_md'];
    $_REQUEST['message'] = (string)$_POST['message_md'];
    $_POST['doctype'] = 2;
    $_REQUEST['doctype'] = 2;
}
