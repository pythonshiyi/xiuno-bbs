<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * AI 核心网关 (my_ai_core)
 * ------------------------------------------------------------
 * 全站统一的 AI 调用入口。其他插件通过本网关调用大模型，无需各自实现 HTTP/解析。
 *
 * 统一能力：
 *  - 同时兼容 火山引擎/OpenAI 的 Chat Completions 与 Responses 两种接口；
 *  - 自动按 api_url 识别接口风格（/responses 或 /chat/completions）；
 *  - 兼容推理模型（deepseek 4.x）：可关闭思考(thinking)以获得稳定 JSON 输出；自动收集 output_text；
 *  - 统一超时、重试、错误信息、token 上限；
 *  - 提供“纯文本 / JSON”两种便捷返回。
 *
 * 主要 API：
 *   my_ai_chat($messages, $opts)   -> array(ok, content, reasoning, error, usage, style, model, raw)
 *   my_ai_text($messages, $opts)   -> string | FALSE
 *   my_ai_json($messages, $opts)   -> array(ok, data, error, raw)
 *   my_ai_extract_json($text)      -> array | NULL
 *
 * $messages 支持：字符串 "你好" 或 [['role'=>'system','content'=>'...'], ['role'=>'user','content'=>'...']]
 */

if(!function_exists('my_ai_core_defaults')) {

	function my_ai_core_defaults() {
		return array(
			'enable'      => 1,
			'api_style'   => 'auto',      // auto | chat | responses
			'api_url'     => 'https://ark.cn-beijing.volces.com/api/v3/responses',
			'api_key'     => '',
			'model'       => 'deepseek-v4-1-flash-260910',
			'timeout'     => 100,
			'max_tokens'  => 4096,
			'temperature' => 1.0,
			'thinking'    => 'disabled',  // disabled（稳定）/ auto（开启推理，更慢更贵）
			'retry'       => 1,
		);
	}

	function my_ai_core_setting() {
		$s = function_exists('kv_get') ? kv_get('my_ai_core_setting') : array();
		if(!is_array($s)) $s = array();
		return array_merge(my_ai_core_defaults(), $s);
	}

	// 依据 URL / 配置判断接口风格
	function my_ai_core_style($url, $style = 'auto') {
		if($style == 'chat' || $style == 'responses') return $style;
		return (strpos((string)$url, '/responses') !== FALSE) ? 'responses' : 'chat';
	}

	// 规整消息为 [{role,content}]
	function my_ai_core_messages($messages) {
		if(is_string($messages)) $messages = array(array('role'=>'user', 'content'=>$messages));
		$out = array();
		foreach((array)$messages as $m) {
			if(!is_array($m)) continue;
			$role = isset($m['role']) ? $m['role'] : 'user';
			$content = isset($m['content']) ? $m['content'] : '';
			if(is_array($content)) {
				$text = '';
				foreach($content as $p) { $text .= is_array($p) && isset($p['text']) ? $p['text'] : (is_string($p) ? $p : ''); }
				$content = $text;
			}
			$out[] = array('role'=>$role, 'content'=>(string)$content);
		}
		return $out;
	}

	// 底层 HTTP
	function my_ai_core_http($url, $api_key, $data, $timeout) {
		$out = array('ok'=>FALSE, 'http'=>0, 'body'=>'', 'json'=>NULL, 'error'=>'', 'retryable'=>FALSE);
		if(!function_exists('curl_init')) { $out['error'] = '服务器未安装 cURL 扩展'; return $out; }

		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_CUSTOMREQUEST  => 'POST',
			CURLOPT_POSTFIELDS     => xn_json_encode($data),
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_HTTPHEADER     => array('Content-Type: application/json', 'Authorization: Bearer '.$api_key),
			CURLOPT_TIMEOUT        => max(5, intval($timeout)),
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_SSL_VERIFYPEER => TRUE,
			CURLOPT_SSL_VERIFYHOST => 2,
		));
		$body = curl_exec($ch);
		$errno = curl_errno($ch);
		$errstr = curl_error($ch);
		$http = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
		// PHP 8.0+ curl_close 已无实际作用，8.5 起标记为废弃，故仅在老版本调用
		PHP_VERSION_ID < 80000 AND curl_close($ch);

		if($errno) {
			$out['error'] = '网络错误：'.$errstr;
			$out['retryable'] = TRUE;
			return $out;
		}
		$out['http'] = $http;
		$out['body'] = $body;
		$json = json_decode($body, TRUE);
		$out['json'] = $json;

		if($http == 429 || $http >= 500) {
			$out['error'] = (is_array($json) && isset($json['error']['message'])) ? $json['error']['message'] : ('AI 服务繁忙（HTTP '.$http.'）');
			$out['retryable'] = TRUE;
			return $out;
		}
		if($http < 200 || $http >= 300) {
			$out['error'] = (is_array($json) && isset($json['error']['message'])) ? $json['error']['message'] : ('请求失败（HTTP '.$http.'）');
			return $out;
		}
		if(!is_array($json)) { $out['error'] = 'AI 返回内容不是合法 JSON'; return $out; }
		if(isset($json['error'])) {
			$e = $json['error'];
			$out['error'] = is_array($e) ? (isset($e['message']) ? $e['message'] : json_encode($e, JSON_UNESCAPED_UNICODE)) : (string)$e;
			return $out;
		}
		$out['ok'] = TRUE;
		return $out;
	}

	/**
	 * 统一对话调用
	 * $opts 可覆写：api_url / api_key / model / temperature / max_tokens / timeout / api_style / thinking
	 */
	function my_ai_chat($messages, $opts = array()) {
		$setting = my_ai_core_setting();
		$res = array('ok'=>FALSE, 'content'=>'', 'reasoning'=>'', 'error'=>'', 'usage'=>array(), 'style'=>'', 'model'=>'', 'status'=>'', 'raw'=>NULL);

		if(empty($setting['enable'])) { $res['error'] = 'AI 核心网关未开启'; return $res; }

		$api_key = !empty($opts['api_key']) ? $opts['api_key'] : $setting['api_key'];
		if(empty($api_key)) { $res['error'] = 'AI API Key 未配置，请在「AI 核心网关」中设置'; return $res; }

		$url         = !empty($opts['api_url']) ? $opts['api_url'] : $setting['api_url'];
		$model       = !empty($opts['model']) ? $opts['model'] : $setting['model'];
		$temperature = isset($opts['temperature']) ? floatval($opts['temperature']) : floatval($setting['temperature']);
		$max_tokens  = isset($opts['max_tokens']) ? intval($opts['max_tokens']) : intval($setting['max_tokens']);
		$timeout     = isset($opts['timeout']) ? intval($opts['timeout']) : intval($setting['timeout']);
		$thinking    = isset($opts['thinking']) ? $opts['thinking'] : $setting['thinking'];
		$style       = my_ai_core_style($url, isset($opts['api_style']) ? $opts['api_style'] : (isset($setting['api_style']) ? $setting['api_style'] : 'auto'));

		$max_tokens <= 0 AND $max_tokens = 4096;
		$timeout <= 0 AND $timeout = 100;
		$msgs = my_ai_core_messages($messages);

		// 组装请求体
		$data = array('model'=>$model);
		if($style == 'responses') {
			$data['input'] = $msgs;
			$data['max_output_tokens'] = $max_tokens;
			if($temperature > 0) $data['temperature'] = $temperature;
		} else {
			$data['messages'] = $msgs;
			$data['max_tokens'] = $max_tokens;
			$data['temperature'] = $temperature;
		}
		if($thinking == 'disabled') {
			$data['thinking'] = array('type'=>'disabled');
		}

		$retry = max(0, intval($setting['retry']));
		$http = NULL;
		for($i = 0; $i <= $retry; $i++) {
			$http = my_ai_core_http($url, $api_key, $data, $timeout);
			if($http['ok'] || empty($http['retryable'])) break;
			usleep(300000);
		}

		$res['raw'] = $http['body'];
		$res['style'] = $style;
		$res['model'] = $model;
		if(empty($http['ok'])) { $res['error'] = $http['error']; return $res; }

		$json = $http['json'];
		if($style == 'responses') {
			$content = ''; $reasoning = '';
			if(!empty($json['output']) && is_array($json['output'])) {
				foreach($json['output'] as $item) {
					$type = isset($item['type']) ? $item['type'] : '';
					if($type == 'reasoning') {
						if(!empty($item['summary']) && is_array($item['summary'])) {
							foreach($item['summary'] as $s) { isset($s['text']) AND $reasoning .= $s['text']; }
						}
					} elseif($type == 'message') {
						if(!empty($item['content']) && is_array($item['content'])) {
							foreach($item['content'] as $c) {
								if(is_array($c) && isset($c['text'])) $content .= $c['text'];
								elseif(is_string($c)) $content .= $c;
							}
						}
					}
				}
			}
			if($content === '' && isset($json['output_text'])) $content = $json['output_text'];
			$res['content'] = $content;
			$res['reasoning'] = $reasoning;
			$res['usage'] = isset($json['usage']) ? $json['usage'] : array();
			$res['status'] = isset($json['status']) ? $json['status'] : '';
		} else {
			$choice = isset($json['choices'][0]) ? $json['choices'][0] : array();
			$msg = isset($choice['message']) ? $choice['message'] : array();
			$res['content'] = isset($msg['content']) ? (string)$msg['content'] : '';
			$res['reasoning'] = isset($msg['reasoning_content']) ? (string)$msg['reasoning_content'] : '';
			$res['usage'] = isset($json['usage']) ? $json['usage'] : array();
			$res['status'] = isset($choice['finish_reason']) ? $choice['finish_reason'] : '';
		}

		$res['ok'] = ($res['content'] !== '');
		if(!$res['ok']) {
			$incomplete = in_array($res['status'], array('length', 'incomplete', TRUE), TRUE);
			$res['error'] = $incomplete
				? 'AI 输出被截断（token 不足），请调大「最大输出 token」或在网关中关闭思考模式'
				: 'AI 未返回内容';
		}
		return $res;
	}

	// 只要文本内容
	function my_ai_text($messages, $opts = array()) {
		$r = my_ai_chat($messages, $opts);
		return $r['ok'] ? $r['content'] : FALSE;
	}

	// 便捷：返回 JSON（默认关闭思考，保证稳定输出 JSON）
	function my_ai_json($messages, $opts = array()) {
		if(!isset($opts['thinking'])) $opts['thinking'] = 'disabled';
		$r = my_ai_chat($messages, $opts);
		if(empty($r['ok'])) return array('ok'=>FALSE, 'data'=>NULL, 'error'=>$r['error'], 'raw'=>$r);
		$data = my_ai_extract_json($r['content']);
		if($data === NULL) return array('ok'=>FALSE, 'data'=>NULL, 'error'=>'AI 未返回合法 JSON', 'raw'=>$r);
		return array('ok'=>TRUE, 'data'=>$data, 'error'=>'', 'raw'=>$r);
	}

	// 从文本中提取 JSON（兼容 ```json 代码块 / 前后废话）
	function my_ai_extract_json($text) {
		$text = trim((string)$text);
		if($text === '') return NULL;
		if(preg_match('/```(?:json)?\s*(.*?)\s*```/is', $text, $m)) $text = $m[1];
		$d = json_decode($text, TRUE);
		if(json_last_error() === JSON_ERROR_NONE && is_array($d)) return $d;
		$a = strpos($text, '{'); $b = strrpos($text, '}');
		if($a !== FALSE && $b !== FALSE && $b > $a) {
			$d = json_decode(substr($text, $a, $b - $a + 1), TRUE);
			if(json_last_error() === JSON_ERROR_NONE && is_array($d)) return $d;
		}
		return NULL;
	}

	// 连通性自检（后台使用）
	function my_ai_core_ping($opts = array()) {
		$opts['max_tokens'] = 64;
		$opts['thinking'] = 'disabled';
		$r = my_ai_chat(array(array('role'=>'user', 'content'=>'回复两个字：正常')), $opts);
		return $r;
	}

	/**
	 * 流式对话调用：逐块通过 $on_delta($text) 回调输出。
	 * 兼容 火山/OpenAI Responses（response.output_text.delta）与 Chat Completions（choices[0].delta.content）。
	 * 返回结构与 my_ai_chat 相同（content 为完整文本）。
	 */
	function my_ai_chat_stream($messages, $opts = array(), $on_delta = NULL) {
		$setting = my_ai_core_setting();
		$res = array('ok'=>FALSE, 'content'=>'', 'reasoning'=>'', 'error'=>'', 'usage'=>array(), 'style'=>'', 'model'=>'', 'status'=>'', 'raw'=>'');
		if(empty($setting['enable'])) { $res['error'] = 'AI 核心网关未开启'; return $res; }

		$api_key = !empty($opts['api_key']) ? $opts['api_key'] : $setting['api_key'];
		if(empty($api_key)) { $res['error'] = 'AI API Key 未配置，请在「AI 核心网关」中设置'; return $res; }
		if(!function_exists('curl_init')) { $res['error'] = '服务器未安装 cURL 扩展'; return $res; }

		$url         = !empty($opts['api_url']) ? $opts['api_url'] : $setting['api_url'];
		$model       = !empty($opts['model']) ? $opts['model'] : $setting['model'];
		$temperature = isset($opts['temperature']) ? floatval($opts['temperature']) : floatval($setting['temperature']);
		$max_tokens  = isset($opts['max_tokens']) ? intval($opts['max_tokens']) : intval($setting['max_tokens']);
		$timeout     = isset($opts['timeout']) ? intval($opts['timeout']) : intval($setting['timeout']);
		$thinking    = isset($opts['thinking']) ? $opts['thinking'] : $setting['thinking'];
		$style       = my_ai_core_style($url, isset($opts['api_style']) ? $opts['api_style'] : (isset($setting['api_style']) ? $setting['api_style'] : 'auto'));

		$max_tokens <= 0 AND $max_tokens = 4096;
		$timeout <= 0 AND $timeout = 100;
		$msgs = my_ai_core_messages($messages);

		$data = array('model'=>$model, 'stream'=>TRUE);
		if($style == 'responses') {
			$data['input'] = $msgs;
			$data['max_output_tokens'] = $max_tokens;
			if($temperature > 0) $data['temperature'] = $temperature;
		} else {
			$data['messages'] = $msgs;
			$data['max_tokens'] = $max_tokens;
			$data['temperature'] = $temperature;
		}
		if($thinking == 'disabled') $data['thinking'] = array('type'=>'disabled');

		$content = ''; $buffer = ''; $http = 0;
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_CUSTOMREQUEST  => 'POST',
			CURLOPT_POSTFIELDS     => xn_json_encode($data),
			CURLOPT_HTTPHEADER     => array('Content-Type: application/json', 'Authorization: Bearer '.$api_key),
			CURLOPT_TIMEOUT        => max(5, $timeout),
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_SSL_VERIFYPEER => TRUE,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_WRITEFUNCTION  => function($ch, $chunk) use (&$buffer, &$content, $on_delta) {
				$buffer .= $chunk;
				while(($pos = strpos($buffer, "\n")) !== FALSE) {
					$line = substr($buffer, 0, $pos);
					$buffer = substr($buffer, $pos + 1);
					$line = trim($line);
					if($line === '' || strpos($line, 'data:') !== 0) continue;
					$json = trim(substr($line, 5));
					if($json === '' || $json === '[DONE]') continue;
					$ev = json_decode($json, TRUE);
					if(!is_array($ev)) continue;
					$d = '';
					if(isset($ev['type']) && $ev['type'] === 'response.output_text.delta' && isset($ev['delta'])) {
						$d = (string)$ev['delta'];
					} elseif(isset($ev['choices'][0]['delta']['content'])) {
						$d = (string)$ev['choices'][0]['delta']['content'];
					}
					if($d !== '') {
						$content .= $d;
						if($on_delta !== NULL && is_callable($on_delta)) call_user_func($on_delta, $d);
					}
				}
				return strlen($chunk);
			},
		));
		curl_exec($ch);
		$errno = curl_errno($ch);
		$errstr = curl_error($ch);
		$http = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
		PHP_VERSION_ID < 80000 AND curl_close($ch);

		$res['http'] = $http;
		$res['style'] = $style;
		$res['model'] = $model;
		if($errno) { $res['error'] = '网络错误：'.$errstr; return $res; }
		if($http < 200 || $http >= 300) {
			$res['error'] = '请求失败（HTTP '.$http.'）'.($content !== '' ? '：'.mb_substr($content, 0, 120) : '');
			return $res;
		}
		$res['content'] = $content;
		$res['ok'] = ($content !== '');
		if(!$res['ok']) $res['error'] = 'AI 未返回内容';
		return $res;
	}
}
