<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * Markdown 支持（服务端）
 * ------------------------------------------------------------
 * Xiuno 帖子的 doctype 字段本身预留了：0=HTML, 1=TXT, 2=Markdown, 3=UBB。
 * 本插件实现 doctype=2：将 message 原始 Markdown 渲染为 HTML 存入 message_fmt。
 */

if(!function_exists('xn_tinymce_markdown')) {

	// 获取（并缓存）Markdown 解析器实例
	function xn_tinymce_markdown_parser() {
		static $parser = NULL;
		if($parser !== NULL) return $parser;
		require_once APP_PATH.'plugin/xn_tinymce/vendor/XnParsedown.php';
		$parser = new XnParsedown();
		$parser->setBreaksEnabled(TRUE);  // 单个换行视为换行（符合编辑器直觉）
		$parser->setSafeMode(TRUE);       // 转义原始 HTML，防止 XSS
		return $parser;
	}

	// Markdown -> HTML
	function xn_tinymce_markdown($text) {
		$text = (string)$text;
		if(trim($text) === '') return '';
		return xn_tinymce_markdown_parser()->text($text);
	}

	// 将 Markdown 渲染结果写入帖子（doctype=2）。非管理员经 xn_html_safe 过滤。
	function xn_tinymce_markdown_format(&$arr, $gid) {
		if(!isset($arr['doctype']) || intval($arr['doctype']) != 2) return;
		$html = xn_tinymce_markdown($arr['message']);
		$arr['message_fmt'] = ($gid == 1) ? $html : xn_html_safe($html);
	}
}
