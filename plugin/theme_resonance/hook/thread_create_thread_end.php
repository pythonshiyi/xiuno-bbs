// 发帖成功后返回新主题地址；前端据此直接跳转到帖子内容页，而不是停留在成功提示页。
message(0, lang('create_thread_sucessfully'), array('rsn_redirect' => url("thread-$tid")));
