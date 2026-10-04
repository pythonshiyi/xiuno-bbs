$setting = my_credits_setting();
if($setting['policy_post'] > 0) {
    if(isset($post['uid']) && $post['uid'] > 0 && empty($post['isfirst'])) {
        my_credits_update($post['uid'], -$setting['policy_post'], '回帖被删除');
    }
}