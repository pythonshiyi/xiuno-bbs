<?php exit; ?>
<?php
// Hook: model_xn_html_safe_parse_before.php
// 真正落实 iframe 域名白名单：仅允许可信视频站点的 iframe，移除其余（防 XSS / 挂马）。

if(stripos($doc, '<iframe') !== FALSE) {

	$theme_trusted_domains = array(
		'youtube.com', 'youtube-nocookie.com', 'youtu.be',
		'vimeo.com', 'dailymotion.com',
		'bilibili.com', 'youku.com', 'iqiyi.com', 'tudou.com',
		'qq.com', 'v.qq.com', 'ixigua.com', 'douyin.com',
	);
	// 注意：不信任 HTTP_HOST（可被伪造）。如需嵌入本站 iframe，请显式加入上方白名单。

	$doc = preg_replace_callback('#<iframe\b[^>]*>(?:.*?</iframe>)?#is', function ($m) use ($theme_trusted_domains) {
		if(!preg_match('#\bsrc\s*=\s*(["\']?)(.*?)\1(?:\s|>|$)#is', $m[0], $sm)) {
			return '';
		}
		$src = trim($sm[2]);
		$parts = parse_url($src);
		$host = isset($parts['host']) ? strtolower($parts['host']) : '';
		// 允许协议相对地址 //host/path
		if($host === '' && strpos($src, '//') === 0) {
			$parts = parse_url('http:'.$src);
			$host = isset($parts['host']) ? strtolower($parts['host']) : '';
		}
		if($host === '') return '';

		foreach($theme_trusted_domains as $domain) {
			$domain = strtolower($domain);
			if($host === $domain || substr($host, -strlen('.'.$domain)) === '.'.$domain) {
				return $m[0];
			}
		}
		return '';
	}, $doc);
}
