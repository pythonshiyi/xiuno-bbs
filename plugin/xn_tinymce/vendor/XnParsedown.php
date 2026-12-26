<?php

if(!class_exists('Parsedown')) {
	include_once __DIR__.'/Parsedown.php';
}

/*
 * XnParsedown —— 在 Parsedown 基础上补充 GFM 任务列表（- [ ] / - [x]）。
 * Parsedown 1.8 的 AST 结构已变化，这里改为在 text() 输出后做轻量后处理，
 * 生成文本复选框（&#9744; / &#9745;），避免 <input> 带来的安全问题。
 * 该实现对 Parsedown 1.7 / 1.8 均兼容。
 */
class XnParsedown extends Parsedown {

	public function text($text) {
		$markup = parent::text($text);
		return preg_replace_callback(
			'#(<li>(?:<p>)?)\s*\[([ xX])\]\s+#',
			function ($m) {
				$box = ($m[2] !== ' ') ? '&#9745;' : '&#9744;';
				return $m[1].'<span class="md-taskbox">'.$box.'</span> ';
			},
			$markup
		);
	}
}
