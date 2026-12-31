<?php

!defined('DEBUG') AND exit('Access Denied.');

/*
 * AI 核心网关 (my_ai_core) v2.0
 * ------------------------------------------------------------
 * 全站统一的 AI 调用入口。其他插件通过本网关调用大模型，无需各自实现 HTTP/解析。
 *
 * 统一能力：
 *  - 兼容 OpenAI Chat Completions、OpenAI Responses、Anthropic Messages 三种协议；
 *  - 支持 DeepSeek 官方最新版（deepseek-flash = V4.1-Flash / deepseek-v4-pro）与火山方舟；
 *  - 支持 OpenCode Zen / OpenCode Go / OpenAI / Anthropic / OpenRouter 等第三方服务商预设与模型列表拉取；
 *  - 自动按 API 地址 / 模型识别接口风格（/chat/completions、/responses、/messages）；
 *  - 思考模式适配：DeepSeek thinking + reasoning_effort、方舟 thinking、OpenAI reasoning.effort、Claude thinking budget；
 *  - 支持多模态消息、工具调用（tools / tool_choice）、JSON 输出模式、流式输出（SSE）；
 *  - 统一超时、重试、错误信息、token 上限、缓存命中/推理 token 计量与成本估算；
 *  - 提供“纯文本 / JSON”两种便捷返回。
 *
 * 主要 API：
 *   my_ai_chat($messages, $opts)        -> array(ok, content, reasoning, tool_calls, error, usage, style, model, status, raw)
 *   my_ai_text($messages, $opts)        -> string | FALSE
 *   my_ai_json($messages, $opts)        -> array(ok, data, error, raw)
 *   my_ai_extract_json($text)           -> array | NULL
 *   my_ai_chat_stream($messages, $opts, $on_delta) -> 同 my_ai_chat（content 为完整文本）
 *   my_ai_vision($prompt, $image, $opts)
 *   my_ai_image($prompt, $opts)
 *   my_ai_tts($text, $opts)
 *   my_ai_core_fetch_models($opts)      -> array(ok, models, error, url)
 *
 * $messages 支持：字符串 "你好" 或 [['role'=>'system','content'=>'...'], ['role'=>'user','content'=>'...']]
 * 多模态 content 支持 [['type'=>'text','text'=>'...'], ['type'=>'image_url','image_url'=>['url'=>'...']]]
 */

if(!function_exists('my_ai_core_defaults')) {

	function my_ai_core_defaults() {
		return array(
			'enable'      => 1,
			'provider'    => 'auto',      // auto | deepseek | opencode | opencode_go | volcengine | openai | anthropic | openrouter | custom
			'api_style'   => 'auto',      // auto | chat | responses | anthropic
			'api_url'     => 'https://api.deepseek.com/chat/completions',
			'api_key'     => '',
			'model'       => 'deepseek-flash',
			'timeout'     => 100,
			'max_tokens'  => 8192,
			'temperature' => 1.0,
			'thinking'    => 'disabled',  // disabled（稳定/快/省 token）| auto（跟随模型默认）| enabled（强制开启思考）
			'reasoning_effort' => 'auto', // auto | none | low | medium | high | max（DeepSeek 支持 low/high/max）
			'json_mode'   => 1,           // my_ai_json 是否优先使用 JSON 输出模式（失败自动回退）
			'retry'       => 1,

			// —— 多模态（#29）：文生图 / 图片理解 / 语音合成 ——
			'image_enable' => 0,                              // 文生图开关
			'image_url'    => '',                             // 留空则按 api_url 推导 .../images/generations
			'image_model'  => '',                             // 如 doubao-seedream-3-0-t2i-250415
			'image_size'   => '1024x1024',
			'vision_model' => '',                             // 留空则用 chat 的 model（DeepSeek 用 deepseek-flash 支持图片理解）
			'tts_enable'   => 0,                              // 语音合成开关
			'tts_url'      => '',                             // 留空则按 api_url 推导 .../audio/speech
			'tts_model'    => 'gpt-4o-mini-tts',
			'tts_voice'    => 'alloy',
			'tts_format'   => 'mp3',

			// —— 成本计价（元 / 每 1000 单位；0 表示不启用成本估算）——
			'price_in'     => 0,                              // 每 1K 输入 token
			'price_cache'  => 0,                              // 每 1K 缓存命中输入 token（0 = 按 price_in）
			'price_out'    => 0,                              // 每 1K 输出 token
			'price_image'  => 0,                              // 每张图
			'price_tts'    => 0,                              // 每 1K 字符

			// —— 调用计量（#30）——
			'meter_on'        => 1,                           // 记录每次调用（供成本面板统计）
			'meter_keep_days' => 90,                          // 用量记录保留天数（0=永久）
		);
	}

	function my_ai_core_setting() {
		$s = function_exists('kv_get') ? kv_get('my_ai_core_setting') : array();
		if(!is_array($s)) $s = array();
		return array_merge(my_ai_core_defaults(), $s);
	}

	/* ============================================================
	 * 服务商预设（DeepSeek 最新版 / OpenCode / 第三方模型）
	 * ============================================================ */

	function my_ai_core_providers() {
		return array(
			'auto' => array(
				'name'      => '自动识别（按 API 地址 / 模型）',
				'api_url'   => '',
				'api_style' => 'auto',
				'model'     => '',
				'models'    => array(),
				'note'      => '根据 API 地址自动识别协议与思考参数，适合已手动填写地址的情况。',
			),
			'deepseek' => array(
				'name'      => 'DeepSeek 官方 API',
				'api_url'   => 'https://api.deepseek.com/chat/completions',
				'api_style' => 'chat',
				'model'     => 'deepseek-flash',
				'models'    => array(
					'deepseek-flash'               => 'DeepSeek V4.1 Flash（默认，非思考/思考均可，支持图片理解）',
					'deepseek-v4-pro'              => 'DeepSeek V4 Pro（旗舰推理，不支持图片）',
					'deepseek-v4-flash'            => '旧别名（已指向 V4.1 Flash）',
					'deepseek-v4-flash-vision-exp' => '旧视觉别名（已指向 V4.1 Flash）',
				),
				'note'      => '官方支持 Chat Completions / Responses / Anthropic 三种协议；思考模式默认开启，论坛 JSON 任务建议保持“关闭思考”。',
			),
			'opencode' => array(
				'name'      => 'OpenCode Zen（第三方聚合，按量计费）',
				'api_url'   => 'https://opencode.ai/inference/openai/v1/chat/completions',
				'api_style' => 'chat',
				'model'     => 'deepseek-v4.1-flash',
				'models'    => array(
					'deepseek-v4.1-flash'      => 'DeepSeek V4.1 Flash 1214（OpenCode，推荐）',
					'deepseek-v4.1-flash-fast' => 'DeepSeek V4.1 Flash Fast（OpenCode）',
					'deepseek-v4-pro'          => 'DeepSeek V4 Pro（OpenCode）',
					'gpt-6.3-astra'            => 'GPT-6.3 Astra（Responses 原生，Chat 亦兼容）',
					'gpt-6-luna'               => 'GPT-6 Luna',
					'claude-opus-5-6'          => 'Claude Opus 5.6',
					'claude-sonnet-5-6'        => 'Claude Sonnet 5.6',
					'gemini-4-neon'            => 'Gemini 4 Neon',
					'kimi-k3'                  => 'Kimi K3',
					'glm-5.3'                  => 'GLM 5.3',
					'qwen3.8-max'              => 'Qwen3.8 Max',
					'minimax-m3'               => 'MiniMax M3',
					'big-pickle'               => 'Big Pickle（免费）',
					'deepseek-v4.1-flash-free' => 'DeepSeek V4.1 Flash Free（免费）',
				),
				'note'      => '新的 OpenAI 兼容统一入口为 /inference/openai/v1，所有文本模型均可走 Chat Completions；旧 /zen/v1 仍兼容。实际模型以「拉取模型列表」返回为准。',
			),
			'opencode_go' => array(
				'name'      => 'OpenCode Go（订阅制）',
				'api_url'   => 'https://opencode.ai/inference/go/openai/v1/chat/completions',
				'api_style' => 'chat',
				'model'     => 'deepseek-v4.1-flash',
				'models'    => array(
					'deepseek-v4.1-flash'      => 'DeepSeek V4.1 Flash 1214（Go，推荐）',
					'deepseek-v4.1-flash-fast' => 'DeepSeek V4.1 Flash Fast（Go）',
					'deepseek-v4-pro'          => 'DeepSeek V4 Pro（Go）',
					'kimi-k3'                  => 'Kimi K3（Go）',
					'kimi-k3.1-pro'            => 'Kimi K3.1 Pro（Go）',
					'glm-5.3'                  => 'GLM 5.3（Go）',
					'qwen3.8-max'              => 'Qwen3.8 Max（Go）',
					'minimax-m3'               => 'MiniMax M3（Go）',
					'gemini-4-neon'            => 'Gemini 4 Neon（Go）',
					'gpt-6-luna'               => 'GPT-6 Luna（Go）',
				),
				'note'      => 'Go 端点要求携带 x-opencode-session 会话头（本网关自动生成并透传），旧入口 /zen/go/v1 仍兼容；模型以 /inference/go/v1/models 返回为准。',
			),
			'volcengine' => array(
				'name'      => '火山引擎方舟（Ark）',
				'api_url'   => 'https://ark.cn-beijing.volces.com/api/v3/responses',
				'api_style' => 'auto',
				'model'     => 'deepseek-v4-1-flash-260910',
				'models'    => array(
					'deepseek-v4-1-flash-260910' => 'DeepSeek V4.1 Flash（方舟推理接入点）',
					'doubao-seed-1-6-vision'     => '豆包视觉模型（示例，按实际接入点填写）',
				),
				'note'      => '方舟使用 thinking 参数控制思考模式；具体模型名以控制台推理接入点 ID 为准。',
			),
			'openai' => array(
				'name'      => 'OpenAI 官方',
				'api_url'   => 'https://api.openai.com/v1/responses',
				'api_style' => 'responses',
				'model'     => 'gpt-5.4',
				'models'    => array(
					'gpt-5.4'       => 'GPT-5.4',
					'gpt-5.4-pro'   => 'GPT-5.4 Pro',
					'gpt-5.4-mini'  => 'GPT-5.4 Mini',
					'gpt-5.3-codex' => 'GPT-5.3 Codex（Responses）',
					'gpt-5.2'       => 'GPT-5.2',
				),
				'note'      => 'GPT-5 / Codex 系列推荐 Responses 协议；旧模型可把接口地址改为 /v1/chat/completions。',
			),
			'anthropic' => array(
				'name'      => 'Anthropic Claude（Messages API）',
				'api_url'   => 'https://api.anthropic.com/v1/messages',
				'api_style' => 'anthropic',
				'model'     => 'claude-sonnet-4-6',
				'models'    => array(
					'claude-opus-4-6'   => 'Claude Opus 4.6',
					'claude-sonnet-4-6' => 'Claude Sonnet 4.6',
					'claude-haiku-4-5'  => 'Claude Haiku 4.5',
					'claude-sonnet-4-5' => 'Claude Sonnet 4.5',
				),
				'note'      => 'Anthropic 官方 / OpenCode / DeepSeek 的 Anthropic 兼容协议；DeepSeek 可用 https://api.deepseek.com/anthropic/v1/messages。',
			),
			'openrouter' => array(
				'name'      => 'OpenRouter（第三方聚合）',
				'api_url'   => 'https://openrouter.ai/api/v1/chat/completions',
				'api_style' => 'chat',
				'model'     => 'deepseek/deepseek-chat',
				'models'    => array(
					'deepseek/deepseek-chat'      => 'DeepSeek Chat（OpenRouter）',
					'deepseek/deepseek-reasoner'  => 'DeepSeek Reasoner（OpenRouter）',
					'openai/gpt-5.4'              => 'GPT-5.4（OpenRouter）',
					'anthropic/claude-sonnet-4.6' => 'Claude Sonnet 4.6（OpenRouter）',
					'google/gemini-3.1-pro'       => 'Gemini 3.1 Pro（OpenRouter）',
				),
				'note'      => '模型名以 OpenRouter 模型列表为准；可点击设置页「拉取模型列表」获取。',
			),
			'custom' => array(
				'name'      => '自定义 / 其他 OpenAI 兼容服务',
				'api_url'   => '',
				'api_style' => 'auto',
				'model'     => '',
				'models'    => array(),
				'note'      => '兼容任意 OpenAI Chat Completions / Responses / Anthropic Messages 网关。',
			),
		);
	}

	function my_ai_core_detect_provider($url, $model = '') {
		$host = strtolower((string)parse_url((string)$url, PHP_URL_HOST));
		$path = strtolower((string)parse_url((string)$url, PHP_URL_PATH));
		if(strpos($host, 'opencode.ai') !== FALSE) {
			return strpos($path, '/go/') !== FALSE ? 'opencode_go' : 'opencode';
		}
		if(strpos($host, 'deepseek.com') !== FALSE) return 'deepseek';
		if(strpos($host, 'volces.com') !== FALSE) return 'volcengine';
		if(strpos($host, 'api.openai.com') !== FALSE) return 'openai';
		if(strpos($host, 'api.anthropic.com') !== FALSE) return 'anthropic';
		if(strpos($host, 'openrouter.ai') !== FALSE) return 'openrouter';
		return 'custom';
	}

	function my_ai_core_provider($setting = NULL) {
		$setting = is_array($setting) ? $setting : my_ai_core_setting();
		$providers = my_ai_core_providers();
		$p = isset($setting['provider']) ? (string)$setting['provider'] : 'auto';
		if($p !== 'auto' && $p !== 'custom' && isset($providers[$p])) return $p;
		if($p === 'custom') return 'custom';
		return my_ai_core_detect_provider(isset($setting['api_url']) ? $setting['api_url'] : '', isset($setting['model']) ? $setting['model'] : '');
	}

	function my_ai_core_is_deepseek_model($model) {
		return stripos((string)$model, 'deepseek') !== FALSE;
	}

	function my_ai_core_is_ark_url($url) {
		return strpos(strtolower((string)$url), 'volces.com') !== FALSE;
	}

	function my_ai_core_is_openai_reasoning_model($model) {
		$model = strtolower(trim((string)$model));
		return (bool)preg_match('/^(o[1-9](?:$|[-_])|gpt-5)/', $model);
	}

	// 依据 URL / 配置 / 模型判断接口风格
	function my_ai_core_style($url, $style = 'auto', $model = '') {
		$style = strtolower(trim((string)$style));
		if(in_array($style, array('chat', 'responses', 'anthropic'), TRUE)) return $style;
		$url = (string)$url;
		$host = strtolower((string)parse_url($url, PHP_URL_HOST));
		$path = strtolower((string)parse_url($url, PHP_URL_PATH));
		if(strpos($path, '/messages') !== FALSE || strpos($path, '/anthropic') !== FALSE || $host === 'api.anthropic.com') return 'anthropic';
		if(strpos($path, '/responses') !== FALSE) return 'responses';
		if(strpos($path, '/chat/completions') !== FALSE) return 'chat';
		// 未带端点后缀时，针对 OpenCode Zen 旧路径按模型推断
		$model_l = strtolower(trim((string)$model));
		if(strpos($host, 'opencode.ai') !== FALSE && strpos($url, '/zen/') !== FALSE) {
			if(strpos($model_l, 'claude') === 0) return 'anthropic';
			if(strpos($model_l, 'gpt-') === 0 || preg_match('/^o[1-9]/', $model_l)) return 'responses';
		}
		if($host === 'api.anthropic.com') return 'anthropic';
		return 'chat';
	}

	function my_ai_core_is_known_endpoint_url($url) {
		$path = strtolower((string)parse_url((string)$url, PHP_URL_PATH));
		foreach(array('/chat/completions', '/responses', '/messages', '/images/generations', '/audio/speech') as $suffix) {
			if(substr($path, -strlen($suffix)) === $suffix) return TRUE;
		}
		return FALSE;
	}

	// 规整 API 地址为具体端点
	function my_ai_core_endpoint($url, $style = 'chat') {
		$url = trim((string)$url);
		if($url === '') return '';
		if(my_ai_core_is_known_endpoint_url($url)) return rtrim($url, '/');
		$u = rtrim($url, '/');
		$path = strtolower((string)parse_url($u, PHP_URL_PATH));
		if($style === 'responses') return $u.'/responses';
		if($style === 'anthropic') {
			if(preg_match('#/v1$#i', $path)) return $u.'/messages';
			return $u.'/v1/messages';
		}
		return $u.'/chat/completions';
	}

	function my_ai_core_normalize_thinking($v) {
		if(is_bool($v)) return $v ? 'enabled' : 'disabled';
		$v = strtolower(trim((string)$v));
		if(in_array($v, array('disabled', 'off', 'none', 'false', '0'), TRUE)) return 'disabled';
		if(in_array($v, array('enabled', 'on', 'true', '1', 'low', 'medium', 'high', 'max'), TRUE)) return 'enabled';
		return 'auto';
	}

	function my_ai_core_normalize_effort($v) {
		if(is_array($v) && isset($v['effort'])) $v = $v['effort'];
		$v = strtolower(trim((string)$v));
		$map = array('minimal' => 'low', 'xhigh' => 'high', 'ultra' => 'max');
		if(isset($map[$v])) $v = $map[$v];
		if(in_array($v, array('none', 'low', 'medium', 'high', 'max'), TRUE)) return $v;
		return 'auto';
	}

	/* ============================================================
	 * 调用上下文（配置解析 + 覆盖项）
	 * ============================================================ */

	function my_ai_core_context($opts = array()) {
		$setting = my_ai_core_setting();
		$api_key = !empty($opts['api_key']) ? (string)$opts['api_key'] : (string)$setting['api_key'];
		$api_key = str_replace(array("\r", "\n"), '', $api_key);
		$api_url = !empty($opts['api_url']) ? (string)$opts['api_url'] : (string)$setting['api_url'];
		$model   = !empty($opts['model']) ? (string)$opts['model'] : (string)$setting['model'];
		$style_raw = isset($opts['api_style']) ? $opts['api_style'] : (isset($setting['api_style']) ? $setting['api_style'] : 'auto');
		$style   = my_ai_core_style($api_url, $style_raw, $model);
		$endpoint = my_ai_core_endpoint($api_url, $style);
		$temperature = isset($opts['temperature']) ? floatval($opts['temperature']) : floatval($setting['temperature']);
		$max_tokens  = isset($opts['max_tokens']) ? intval($opts['max_tokens']) : intval($setting['max_tokens']);
		if($max_tokens <= 0) $max_tokens = 8192;
		$max_tokens = max(1, min(393216, $max_tokens));
		$timeout = isset($opts['timeout']) ? intval($opts['timeout']) : intval($setting['timeout']);
		if($timeout <= 0) $timeout = 100;
		$thinking = my_ai_core_normalize_thinking(isset($opts['thinking']) ? $opts['thinking'] : (isset($setting['thinking']) ? $setting['thinking'] : 'auto'));
		$effort = my_ai_core_normalize_effort(isset($opts['reasoning_effort']) ? $opts['reasoning_effort'] : (isset($setting['reasoning_effort']) ? $setting['reasoning_effort'] : 'auto'));
		if($thinking === 'disabled') $effort = 'none';
		elseif($thinking === 'enabled' && $effort === 'none') $effort = 'auto';
		$retry = isset($opts['retry']) ? intval($opts['retry']) : intval($setting['retry']);
		$retry = max(0, min(5, $retry));
		$json_mode = !empty($opts['json_mode']);
		$provider = !empty($opts['provider']) ? (string)$opts['provider'] : my_ai_core_provider($setting);
		return array(
			'setting' => $setting,
			'provider' => $provider,
			'api_key' => $api_key,
			'api_url' => $api_url,
			'endpoint' => $endpoint,
			'style' => $style,
			'model' => $model,
			'temperature' => $temperature,
			'max_tokens' => $max_tokens,
			'timeout' => $timeout,
			'thinking' => $thinking,
			'effort' => $effort,
			'retry' => $retry,
			'json_mode' => $json_mode,
		);
	}

	/* ============================================================
	 * 多模态派生地址（#29）
	 * ============================================================ */

	// 从任意 API URL 推导基地址（去掉具体端点后缀）
	function my_ai_core_base_url($url) {
		$url = rtrim((string)$url, '/');
		foreach(array('/responses', '/chat/completions', '/messages', '/images/generations', '/audio/speech', '/models') as $suffix) {
			if(substr($url, -strlen($suffix)) === $suffix) { $url = substr($url, 0, -strlen($suffix)); break; }
		}
		return rtrim($url, '/');
	}

	function my_ai_core_image_url($setting) {
		if(!empty($setting['image_url'])) return trim((string)$setting['image_url']);
		return my_ai_core_base_url($setting['api_url']).'/images/generations';
	}

	function my_ai_core_tts_url($setting) {
		if(!empty($setting['tts_url'])) return trim((string)$setting['tts_url']);
		return my_ai_core_base_url($setting['api_url']).'/audio/speech';
	}

	/* ============================================================
	 * 消息与请求构造
	 * ============================================================ */

	// 从字符串 / content 数组提取纯文本
	function my_ai_core_content_text($c) {
		if(is_string($c)) return $c;
		if(is_numeric($c)) return (string)$c;
		if(!is_array($c)) return '';
		$out = '';
		foreach($c as $p) {
			if(is_string($p)) { $out .= $p; continue; }
			if(!is_array($p)) continue;
			if(isset($p['text'])) { $out .= (string)$p['text']; continue; }
			if(isset($p['content'])) { $out .= my_ai_core_content_text($p['content']); continue; }
			if(isset($p['refusal'])) { $out .= (string)$p['refusal']; continue; }
		}
		return $out;
	}

	// 生成 OpenCode 等会话型网关需要的稳定会话 ID（基于 system + 首条 user 消息）
	function my_ai_core_session_id($messages, $opts = array()) {
		if(!empty($opts['session_id'])) {
			$sid = preg_replace('/[^A-Za-z0-9_\-\.]/', '', (string)$opts['session_id']);
			if($sid !== '') return substr($sid, 0, 64);
		}
		$sys = ''; $user = '';
		if(is_string($messages)) {
			$user = $messages;
		} else {
			foreach((array)$messages as $m) {
				if(!is_array($m)) continue;
				$role = isset($m['role']) ? (string)$m['role'] : 'user';
				$txt = my_ai_core_content_text(isset($m['content']) ? $m['content'] : '');
				if(($role === 'system' || $role === 'developer') && $sys === '') $sys = $txt;
				if($role === 'user') { $user = $txt; break; }
			}
		}
		$conf = (isset($GLOBALS['conf']) && is_array($GLOBALS['conf'])) ? $GLOBALS['conf'] : array();
		$site = !empty($conf['site_url']) ? $conf['site_url'] : (!empty($conf['sitename']) ? $conf['sitename'] : 'localhost');
		return 'xiuno-'.substr(sha1($site.'\n'.$sys.'\n'.$user), 0, 32);
	}

	function my_ai_core_normalize_tool_calls($calls) {
		$out = array();
		foreach((array)$calls as $c) {
			if(!is_array($c)) continue;
			$id = ''; $name = ''; $args = '';
			if(isset($c['function']) && is_array($c['function'])) {
				$fn = $c['function'];
				$id = isset($c['id']) ? $c['id'] : (isset($c['call_id']) ? $c['call_id'] : '');
				$name = isset($fn['name']) ? $fn['name'] : '';
				$args = isset($fn['arguments']) ? $fn['arguments'] : (isset($fn['input']) ? $fn['input'] : '');
			} else {
				$id = isset($c['id']) ? $c['id'] : (isset($c['call_id']) ? $c['call_id'] : '');
				$name = isset($c['name']) ? $c['name'] : '';
				$args = isset($c['arguments']) ? $c['arguments'] : (isset($c['input']) ? $c['input'] : '');
			}
			if(is_array($args)) $args = function_exists('xn_json_encode') ? xn_json_encode($args) : json_encode($args, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
			$name = (string)$name;
			$id = (string)$id;
			if($name === '' && $id === '') continue;
			$out[] = array('id' => $id, 'type' => 'function', 'function' => array('name' => $name, 'arguments' => (string)$args));
		}
		return $out;
	}

	// 规整消息为 [{role,content,...}]；$style=responses 时转换多模态 part 类型
	function my_ai_core_messages($messages, $style = 'chat') {
		if(is_string($messages)) $messages = array(array('role' => 'user', 'content' => $messages));
		$out = array();
		foreach((array)$messages as $m) {
			if(!is_array($m)) continue;
			$role = isset($m['role']) ? (string)$m['role'] : 'user';
			$content = isset($m['content']) ? $m['content'] : '';
			if(is_array($content)) {
				$parts = array();
				$has_media = FALSE;
				foreach($content as $p) {
					if(is_string($p)) {
						$parts[] = ($style === 'responses') ? array('type' => 'input_text', 'text' => $p) : array('type' => 'text', 'text' => $p);
						continue;
					}
					if(!is_array($p)) continue;
					$t = isset($p['type']) ? (string)$p['type'] : '';
					if($t === 'image_url' || $t === 'input_image') {
						$has_media = TRUE;
						$img = isset($p['image_url']) ? $p['image_url'] : (isset($p['url']) ? $p['url'] : '');
						if($style === 'responses') {
							if(is_array($img)) $img = isset($img['url']) ? $img['url'] : '';
							$part = array('type' => 'input_image', 'image_url' => (string)$img);
							if(!empty($p['detail'])) $part['detail'] = $p['detail'];
							$parts[] = $part;
						} else {
							if(!is_array($img)) $img = array('url' => (string)$img);
							$part = array('type' => 'image_url', 'image_url' => $img);
							if(!empty($p['detail'])) $part['detail'] = $p['detail'];
							$parts[] = $part;
						}
						continue;
					}
					if($t === 'text' || $t === 'input_text' || $t === 'output_text') {
						$txt = isset($p['text']) ? (string)$p['text'] : '';
						$parts[] = ($style === 'responses') ? array('type' => 'input_text', 'text' => $txt) : array('type' => 'text', 'text' => $txt);
						continue;
					}
					if(isset($p['text']) && $t === '') {
						$parts[] = ($style === 'responses') ? array('type' => 'input_text', 'text' => (string)$p['text']) : array('type' => 'text', 'text' => (string)$p['text']);
						continue;
					}
					$parts[] = $p;
				}
				if(!$has_media) {
					$txt = '';
					foreach($parts as $p) { if(isset($p['text'])) $txt .= (string)$p['text']; }
					$content = $txt;
				} else {
					$content = $parts;
				}
			} else {
				$content = (string)$content;
			}
			$row = array('role' => $role, 'content' => $content);
			foreach(array('name', 'tool_calls', 'tool_call_id', 'reasoning_content', 'function_call') as $k) {
				if(isset($m[$k])) $row[$k] = $m[$k];
			}
			$out[] = $row;
		}
		return $out;
	}

	function my_ai_core_responses_input($messages) {
		$msgs = my_ai_core_messages($messages, 'responses');
		$input = array();
		foreach($msgs as $m) {
			$role = $m['role'];
			if($role === 'tool') {
				$input[] = array(
					'type' => 'function_call_output',
					'call_id' => (string)(isset($m['tool_call_id']) ? $m['tool_call_id'] : ''),
					'output' => $m['content'],
				);
				continue;
			}
			if($role === 'assistant' && !empty($m['tool_calls']) && is_array($m['tool_calls'])) {
				if($m['content'] !== '') $input[] = array('role' => 'assistant', 'content' => $m['content']);
				foreach($m['tool_calls'] as $tc) {
					if(!is_array($tc)) continue;
					$id = isset($tc['id']) ? $tc['id'] : (isset($tc['call_id']) ? $tc['call_id'] : '');
					$fn = (isset($tc['function']) && is_array($tc['function'])) ? $tc['function'] : $tc;
					$name = isset($fn['name']) ? $fn['name'] : '';
					$args = isset($fn['arguments']) ? $fn['arguments'] : (isset($fn['input']) ? $fn['input'] : '');
					if(is_array($args)) $args = function_exists('xn_json_encode') ? xn_json_encode($args) : json_encode($args, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
					$input[] = array('type' => 'function_call', 'call_id' => (string)$id, 'name' => (string)$name, 'arguments' => (string)$args);
				}
				continue;
			}
			$row = array('role' => $role, 'content' => $m['content']);
			if(isset($m['name']) && $m['name'] !== '') $row['name'] = $m['name'];
			$input[] = $row;
		}
		return $input;
	}

	function my_ai_core_anthropic_parts($parts) {
		$out = array();
		foreach((array)$parts as $p) {
			if(is_string($p)) { $out[] = array('type' => 'text', 'text' => $p); continue; }
			if(!is_array($p)) continue;
			$t = isset($p['type']) ? (string)$p['type'] : 'text';
			if($t === 'text' || $t === 'input_text' || $t === 'output_text') {
				$out[] = array('type' => 'text', 'text' => (string)(isset($p['text']) ? $p['text'] : ''));
				continue;
			}
			if($t === 'image_url' || $t === 'input_image') {
				$img = isset($p['image_url']) ? $p['image_url'] : (isset($p['url']) ? $p['url'] : '');
				if(is_array($img)) $img = isset($img['url']) ? $img['url'] : '';
				$img = (string)$img;
				if(preg_match('#^data:([^;,]+);base64,(.*)$#is', $img, $m)) {
					$out[] = array('type' => 'image', 'source' => array('type' => 'base64', 'media_type' => $m[1], 'data' => $m[2]));
				} elseif($img !== '') {
					$out[] = array('type' => 'image', 'source' => array('type' => 'url', 'url' => $img));
				}
				continue;
			}
			$out[] = $p;
		}
		return $out;
	}

	// 返回 array($system, $messages)
	function my_ai_core_anthropic_messages($messages) {
		if(is_string($messages)) $messages = array(array('role' => 'user', 'content' => $messages));
		$system_parts = array();
		$out = array();
		foreach((array)$messages as $m) {
			if(!is_array($m)) continue;
			$role = isset($m['role']) ? (string)$m['role'] : 'user';
			$content = isset($m['content']) ? $m['content'] : '';
			if($role === 'system' || $role === 'developer') {
				$txt = my_ai_core_content_text($content);
				if(trim($txt) !== '') $system_parts[] = $txt;
				continue;
			}
			if($role === 'tool') {
				$block = array(
					'type' => 'tool_result',
					'tool_use_id' => (string)(isset($m['tool_call_id']) ? $m['tool_call_id'] : ''),
					'content' => my_ai_core_content_text($content),
				);
				$last = count($out) - 1;
				if($last >= 0 && $out[$last]['role'] === 'user' && is_array($out[$last]['content'])) {
					$out[$last]['content'][] = $block;
				} else {
					$out[] = array('role' => 'user', 'content' => array($block));
				}
				continue;
			}
			if(is_array($content)) {
				$content = my_ai_core_anthropic_parts($content);
			} else {
				$content = (string)$content;
			}
			if($role === 'assistant' && !empty($m['tool_calls']) && is_array($m['tool_calls'])) {
				$blocks = is_array($content) ? $content : ($content !== '' ? array(array('type' => 'text', 'text' => $content)) : array());
				foreach($m['tool_calls'] as $tc) {
					if(!is_array($tc)) continue;
					$id = isset($tc['id']) ? $tc['id'] : (isset($tc['call_id']) ? $tc['call_id'] : '');
					$fn = (isset($tc['function']) && is_array($tc['function'])) ? $tc['function'] : $tc;
					$name = isset($fn['name']) ? $fn['name'] : '';
					$args = isset($fn['arguments']) ? $fn['arguments'] : (isset($fn['input']) ? $fn['input'] : array());
					if(is_string($args)) {
						$decoded = json_decode($args, TRUE);
						$input = is_array($decoded) ? $decoded : array();
					} elseif(is_array($args)) {
						$input = $args;
					} else {
						$input = array();
					}
					$blocks[] = array('type' => 'tool_use', 'id' => (string)$id, 'name' => (string)$name, 'input' => $input);
				}
				$content = $blocks;
			} elseif($content === '' && $role === 'user') {
				$content = ' ';
			}
			if($role !== 'assistant') $role = 'user';
			$out[] = array('role' => $role, 'content' => $content);
		}
		return array(implode("\n\n", $system_parts), $out);
	}

	function my_ai_core_responses_tools($tools) {
		$out = array();
		foreach((array)$tools as $t) {
			if(!is_array($t)) continue;
			if(isset($t['function']) && is_array($t['function'])) {
				$fn = $t['function'];
				$row = array('type' => 'function', 'name' => (string)(isset($fn['name']) ? $fn['name'] : ''));
				if(!empty($fn['description'])) $row['description'] = (string)$fn['description'];
				$row['parameters'] = isset($fn['parameters']) ? $fn['parameters'] : array('type' => 'object', 'properties' => array());
				if(isset($fn['strict'])) $row['strict'] = $fn['strict'];
				$out[] = $row;
			} else {
				$out[] = $t;
			}
		}
		return $out;
	}

	function my_ai_core_anthropic_tools($tools) {
		$out = array();
		foreach((array)$tools as $t) {
			if(!is_array($t)) continue;
			if(isset($t['name']) && isset($t['input_schema'])) { $out[] = $t; continue; }
			$fn = (isset($t['function']) && is_array($t['function'])) ? $t['function'] : $t;
			if(empty($fn['name'])) continue;
			$row = array(
				'name' => (string)$fn['name'],
				'input_schema' => isset($fn['parameters']) ? $fn['parameters'] : array('type' => 'object', 'properties' => array()),
			);
			if(!empty($fn['description'])) $row['description'] = (string)$fn['description'];
			$out[] = $row;
		}
		return $out;
	}

	function my_ai_core_anthropic_tool_choice($tc) {
		if(is_string($tc)) {
			if($tc === 'auto') return array('type' => 'auto');
			if($tc === 'required' || $tc === 'any') return array('type' => 'any');
			if($tc === 'none') return array('type' => 'none');
			return NULL;
		}
		if(is_array($tc)) {
			if(isset($tc['type']) && $tc['type'] === 'tool') return $tc;
			if(isset($tc['function']['name'])) return array('type' => 'tool', 'name' => (string)$tc['function']['name']);
			if(isset($tc['name'])) return array('type' => 'tool', 'name' => (string)$tc['name']);
		}
		return NULL;
	}

	function my_ai_core_responses_tool_choice($tc) {
		if(is_array($tc) && isset($tc['function']['name'])) {
			return array('type' => 'function', 'name' => (string)$tc['function']['name']);
		}
		return $tc;
	}

	function my_ai_core_apply_thinking(&$data, $ctx, $style) {
		$model = strtolower((string)$ctx['model']);
		$thinking = $ctx['thinking']; // auto | enabled | disabled
		$effort = $ctx['effort'];     // auto | none | low | medium | high | max
		$is_ds = my_ai_core_is_deepseek_model($model);
		$is_ark = my_ai_core_is_ark_url($ctx['api_url']);
		$effort_set = in_array($effort, array('low', 'medium', 'high', 'max'), TRUE);

		if($style === 'responses') {
			if($is_ark) {
				if($thinking === 'disabled' || $effort === 'none') $data['thinking'] = array('type' => 'disabled');
				elseif($thinking === 'enabled' || $effort_set) $data['thinking'] = array('type' => 'enabled');
				return;
			}
			if($is_ds) {
				if($thinking === 'disabled' || $effort === 'none') $data['reasoning'] = array('effort' => 'none');
				elseif($effort_set) $data['reasoning'] = array('effort' => $effort);
				elseif($thinking === 'enabled') $data['reasoning'] = array('effort' => 'high');
				return;
			}
			// OpenAI / 第三方 Responses
			if($thinking === 'disabled' || $effort === 'none') return;
			if($effort_set) $data['reasoning'] = array('effort' => $effort);
			elseif($thinking === 'enabled') $data['reasoning'] = array('effort' => 'high');
			return;
		}

		if($style === 'anthropic') {
			if($is_ds && !$is_ark) {
				if($thinking === 'disabled' || $effort === 'none') $data['thinking'] = array('type' => 'disabled');
				elseif($thinking === 'enabled') $data['thinking'] = array('type' => 'enabled');
				if($effort_set) $data['output_config'] = array('effort' => $effort);
				return;
			}
			// Claude
			if($thinking === 'enabled') {
				$max = intval(isset($data['max_tokens']) ? $data['max_tokens'] : 4096);
				$budget = min(8192, max(1024, intval($max / 2)));
				if($max <= $budget) $data['max_tokens'] = $budget + 1024;
				$data['thinking'] = array('type' => 'enabled', 'budget_tokens' => $budget);
				if(isset($data['temperature'])) $data['temperature'] = 1;
			}
			return;
		}

		// Chat Completions
		if($is_ark) {
			if($thinking === 'disabled' || $effort === 'none') $data['thinking'] = array('type' => 'disabled');
			elseif($thinking === 'enabled' || $effort_set) $data['thinking'] = array('type' => 'enabled');
			return;
		}
		if($is_ds) {
			if($thinking === 'disabled' || $effort === 'none') $data['thinking'] = array('type' => 'disabled');
			elseif($thinking === 'enabled') $data['thinking'] = array('type' => 'enabled');
			if($effort_set) $data['reasoning_effort'] = $effort;
			return;
		}
		// OpenAI / OpenCode / OpenRouter 等第三方模型
		if($thinking === 'disabled' || $effort === 'none') return;
		if($effort_set) $data['reasoning_effort'] = $effort;
		elseif($thinking === 'enabled') $data['reasoning_effort'] = 'high';
	}

	function my_ai_core_build_request($ctx, $messages, $opts = array(), $stream = FALSE) {
		$style = $ctx['style'];
		$model = $ctx['model'];
		$is_ds = my_ai_core_is_deepseek_model($model);
		$is_ark = my_ai_core_is_ark_url($ctx['api_url']);
		$openai_reasoning = my_ai_core_is_openai_reasoning_model($model) && !$is_ds && !$is_ark;
		$data = array();

		if($style === 'chat') {
			$data['model'] = $model;
			$data['messages'] = my_ai_core_messages($messages, 'chat');
			if($openai_reasoning) $data['max_completion_tokens'] = $ctx['max_tokens'];
			else $data['max_tokens'] = $ctx['max_tokens'];
			if($ctx['temperature'] > 0 && !$openai_reasoning) $data['temperature'] = $ctx['temperature'];
			if(isset($opts['top_p']) && $opts['top_p'] !== '' && $opts['top_p'] !== NULL) $data['top_p'] = floatval($opts['top_p']);
			if(!empty($opts['stop'])) $data['stop'] = $opts['stop'];
			if(!empty($opts['tools']) && is_array($opts['tools'])) $data['tools'] = $opts['tools'];
			if(isset($opts['tool_choice']) && $opts['tool_choice'] !== '' && $opts['tool_choice'] !== NULL) $data['tool_choice'] = $opts['tool_choice'];
			$rf = isset($opts['response_format']) ? $opts['response_format'] : NULL;
			if(empty($rf) && !empty($ctx['json_mode'])) $rf = array('type' => 'json_object');
			if(!empty($rf)) $data['response_format'] = $rf;
			if($stream) $data['stream'] = TRUE;
			my_ai_core_apply_thinking($data, $ctx, 'chat');
			return $data;
		}

		if($style === 'responses') {
			$data['model'] = $model;
			$data['input'] = my_ai_core_responses_input($messages);
			$data['max_output_tokens'] = $ctx['max_tokens'];
			if($ctx['temperature'] > 0 && !$openai_reasoning) $data['temperature'] = $ctx['temperature'];
			if(!empty($opts['top_p']) && $opts['top_p'] !== '' && $opts['top_p'] !== NULL) $data['top_p'] = floatval($opts['top_p']);
			if(!empty($opts['tools']) && is_array($opts['tools'])) $data['tools'] = my_ai_core_responses_tools($opts['tools']);
			if(isset($opts['tool_choice']) && $opts['tool_choice'] !== '' && $opts['tool_choice'] !== NULL) $data['tool_choice'] = my_ai_core_responses_tool_choice($opts['tool_choice']);
			$fmt = NULL;
			if(isset($opts['response_format']) && is_array($opts['response_format'])) {
				$type = isset($opts['response_format']['type']) ? (string)$opts['response_format']['type'] : '';
				if($type === 'json_object') $fmt = array('type' => 'json_object');
				else $fmt = $opts['response_format'];
			} elseif(!empty($ctx['json_mode'])) {
				$fmt = array('type' => 'json_object');
			}
			if(!empty($fmt)) $data['text'] = array('format' => $fmt);
			if($stream) $data['stream'] = TRUE;
			my_ai_core_apply_thinking($data, $ctx, 'responses');
			return $data;
		}

		// Anthropic Messages
		list($system, $amsgs) = my_ai_core_anthropic_messages($messages);
		$data['model'] = $model;
		$data['max_tokens'] = $ctx['max_tokens'];
		if($system !== '') $data['system'] = $system;
		$data['messages'] = $amsgs;
		if($ctx['temperature'] >= 0) $data['temperature'] = min(1.0, max(0.0, $ctx['temperature']));
		if(!empty($opts['tools']) && is_array($opts['tools'])) {
			$atools = my_ai_core_anthropic_tools($opts['tools']);
			if($atools) $data['tools'] = $atools;
		}
		if(isset($opts['tool_choice']) && $opts['tool_choice'] !== '' && $opts['tool_choice'] !== NULL) {
			$atc = my_ai_core_anthropic_tool_choice($opts['tool_choice']);
			if($atc !== NULL) $data['tool_choice'] = $atc;
		}
		if($stream) $data['stream'] = TRUE;
		my_ai_core_apply_thinking($data, $ctx, 'anthropic');
		return $data;
	}

	function my_ai_core_headers($api_key, $style = 'chat', $url = '', $session_id = '') {
		$api_key = str_replace(array("\r", "\n"), '', (string)$api_key);
		$host = strtolower((string)parse_url((string)$url, PHP_URL_HOST));
		$headers = array('Content-Type: application/json');
		if(strpos($host, 'opencode.ai') !== FALSE && $session_id !== '') {
			$headers[] = 'x-opencode-session: '.preg_replace('/[^A-Za-z0-9_\-\.]/', '', (string)$session_id);
		}
		if($style === 'anthropic') {
			$headers[] = 'x-api-key: '.$api_key;
			$headers[] = 'anthropic-version: 2023-06-01';
			if($host !== 'api.anthropic.com') $headers[] = 'Authorization: Bearer '.$api_key;
		} else {
			$headers[] = 'Authorization: Bearer '.$api_key;
		}
		if(strpos($host, 'openrouter.ai') !== FALSE) {
			$conf = (isset($GLOBALS['conf']) && is_array($GLOBALS['conf'])) ? $GLOBALS['conf'] : array();
			$site = !empty($conf['site_url']) ? $conf['site_url'] : 'http://localhost';
			$headers[] = 'HTTP-Referer: '.$site;
			$headers[] = 'X-Title: '.(!empty($conf['sitename']) ? $conf['sitename'] : 'Xiuno BBS');
		}
		$headers[] = 'User-Agent: Xiuno-BBS/2.0';
		return $headers;
	}

	function my_ai_core_error_text($json, $body = '', $http = 0) {
		$msg = '';
		if(is_array($json)) {
			if(isset($json['error']) && $json['error'] !== NULL && $json['error'] !== '') {
				$e = $json['error'];
				if(is_array($e)) {
					if(isset($e['message'])) $msg = (string)$e['message'];
					elseif(isset($e['type'])) $msg = (string)$e['type'];
					else $msg = function_exists('xn_json_encode') ? xn_json_encode($e) : json_encode($e, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
				} else {
					$msg = (string)$e;
				}
			} elseif(isset($json['message']) && is_string($json['message'])) {
				$msg = $json['message'];
			} elseif(isset($json['detail'])) {
				$msg = is_string($json['detail']) ? $json['detail'] : json_encode($json['detail'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
			} elseif(isset($json['msg']) && is_string($json['msg'])) {
				$msg = $json['msg'];
			}
		}
		if($msg === '' && is_string($body) && trim($body) !== '') {
			$s = trim(strip_tags($body));
			if(strlen($s) > 300) $s = substr($s, 0, 300).'...';
			$msg = $s;
		}
		if($msg === '' && $http) $msg = 'HTTP '.$http;
		return trim($msg);
	}

	// 底层 HTTP（JSON 请求）
	function my_ai_core_http($url, $api_key, $data, $timeout, $opts = array()) {
		$out = array('ok' => FALSE, 'http' => 0, 'body' => '', 'json' => NULL, 'error' => '', 'retryable' => FALSE);
		if(!function_exists('curl_init')) { $out['error'] = '服务器未安装 cURL 扩展'; return $out; }
		$style = isset($opts['style']) ? (string)$opts['style'] : 'chat';
		$session_id = isset($opts['session_id']) ? (string)$opts['session_id'] : '';

		$ch = curl_init($url);
		$payload = function_exists('xn_json_encode') ? xn_json_encode($data) : json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
		curl_setopt_array($ch, array(
			CURLOPT_CUSTOMREQUEST  => 'POST',
			CURLOPT_POSTFIELDS     => $payload,
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_HTTPHEADER     => my_ai_core_headers($api_key, $style, $url, $session_id),
			CURLOPT_TIMEOUT        => max(5, intval($timeout)),
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_SSL_VERIFYPEER => TRUE,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_FOLLOWLOCATION => FALSE,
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
		$out['body'] = is_string($body) ? $body : '';
		$json = json_decode($out['body'], TRUE);
		$out['json'] = $json;

		if($http == 408 || $http == 429 || $http >= 500) {
			$out['error'] = my_ai_core_error_text($json, $out['body'], $http);
			$out['retryable'] = TRUE;
			return $out;
		}
		if($http < 200 || $http >= 300) {
			$out['error'] = my_ai_core_error_text($json, $out['body'], $http);
			if(preg_match('/rate.?limit|overload|temporar|timeout|busy|繁忙|限流/i', $out['error'])) $out['retryable'] = TRUE;
			return $out;
		}
		if(!is_array($json)) {
			$out['error'] = $out['body'] === '' ? 'AI 返回空响应' : 'AI 返回内容不是合法 JSON';
			return $out;
		}
		if(isset($json['error']) && $json['error'] !== NULL && $json['error'] !== '') {
			$out['error'] = my_ai_core_error_text($json, '', $http);
			if(is_array($json['error']) && !empty($json['error']['retryable'])) $out['retryable'] = TRUE;
			return $out;
		}
		$out['ok'] = TRUE;
		return $out;
	}

	/* ============================================================
	 * 响应解析（Chat / Responses / Anthropic 统一结构）
	 * ============================================================ */

	function my_ai_core_parse_responses_json($json, $out) {
		$content = ''; $reasoning = ''; $tool_calls = array();
		$status = isset($json['status']) ? (string)$json['status'] : '';
		if(!empty($json['output']) && is_array($json['output'])) {
			foreach($json['output'] as $item) {
				if(!is_array($item)) continue;
				$type = isset($item['type']) ? (string)$item['type'] : '';
				if($type === 'reasoning' || $type === 'reasoning_summary') {
					$txt = '';
					if(isset($item['summary'])) $txt = my_ai_core_content_text($item['summary']);
					if($txt === '' && isset($item['content'])) $txt = my_ai_core_content_text($item['content']);
					if($txt === '' && isset($item['text'])) $txt = (string)$item['text'];
					$reasoning .= $txt;
				} elseif($type === 'message' || $type === 'assistant_message' || $type === 'output_text') {
					if(isset($item['content'])) $content .= my_ai_core_content_text($item['content']);
					elseif(isset($item['text'])) $content .= (string)$item['text'];
				} elseif($type === 'function_call' || $type === 'custom_tool_call' || $type === 'tool_call') {
					$args = isset($item['arguments']) ? $item['arguments'] : (isset($item['input']) ? $item['input'] : '');
					if(is_array($args)) $args = function_exists('xn_json_encode') ? xn_json_encode($args) : json_encode($args, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
					$tool_calls[] = array(
						'id' => (string)(isset($item['call_id']) ? $item['call_id'] : (isset($item['id']) ? $item['id'] : '')),
						'type' => 'function',
						'function' => array('name' => (string)(isset($item['name']) ? $item['name'] : ''), 'arguments' => (string)$args),
					);
				} elseif($type === '') {
					if(isset($item['content'])) $content .= my_ai_core_content_text($item['content']);
				}
			}
		}
		if($content === '' && isset($json['output_text']) && is_string($json['output_text'])) $content = $json['output_text'];
		if($reasoning === '') {
			if(isset($json['reasoning']) && is_string($json['reasoning'])) $reasoning = $json['reasoning'];
			elseif(isset($json['reasoning_content'])) $reasoning = my_ai_core_content_text($json['reasoning_content']);
		}
		$out['content'] = $content;
		$out['reasoning'] = $reasoning;
		$out['tool_calls'] = $tool_calls;
		$out['status'] = $status;
		return $out;
	}

	function my_ai_core_parse_anthropic_json($json, $out) {
		$content = ''; $reasoning = ''; $tool_calls = array();
		if(!empty($json['content']) && is_array($json['content'])) {
			foreach($json['content'] as $b) {
				if(is_string($b)) { $content .= $b; continue; }
				if(!is_array($b)) continue;
				$t = isset($b['type']) ? (string)$b['type'] : '';
				if($t === 'text') {
					$content .= isset($b['text']) ? (string)$b['text'] : '';
				} elseif($t === 'thinking') {
					$reasoning .= isset($b['thinking']) ? (string)$b['thinking'] : (isset($b['text']) ? (string)$b['text'] : '');
				} elseif($t === 'tool_use') {
					$input = isset($b['input']) ? $b['input'] : array();
					if(is_array($input)) $input = function_exists('xn_json_encode') ? xn_json_encode($input) : json_encode($input, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
					$tool_calls[] = array(
						'id' => (string)(isset($b['id']) ? $b['id'] : ''),
						'type' => 'function',
						'function' => array('name' => (string)(isset($b['name']) ? $b['name'] : ''), 'arguments' => (string)$input),
					);
				}
			}
		} elseif(isset($json['content']) && is_string($json['content'])) {
			$content = $json['content'];
		}
		$out['content'] = $content;
		$out['reasoning'] = $reasoning;
		$out['tool_calls'] = $tool_calls;
		$out['status'] = isset($json['stop_reason']) ? (string)$json['stop_reason'] : '';
		return $out;
	}

	function my_ai_core_parse_response($json, $style = 'chat') {
		$out = array('content' => '', 'reasoning' => '', 'tool_calls' => array(), 'usage' => array(), 'status' => '');
		if(!is_array($json)) return $out;
		$out['usage'] = (isset($json['usage']) && is_array($json['usage'])) ? $json['usage'] : array();

		if($style === 'anthropic') {
			return my_ai_core_parse_anthropic_json($json, $out);
		}
		if($style === 'responses') {
			return my_ai_core_parse_responses_json($json, $out);
		}

		// Chat Completions
		if(isset($json['choices'][0]) && is_array($json['choices'][0])) {
			$ch = $json['choices'][0];
			$msg = (isset($ch['message']) && is_array($ch['message'])) ? $ch['message'] : array();
			$out['content'] = my_ai_core_content_text(isset($msg['content']) ? $msg['content'] : (isset($ch['text']) ? $ch['text'] : ''));
			if(isset($msg['reasoning_content'])) $out['reasoning'] = my_ai_core_content_text($msg['reasoning_content']);
			elseif(isset($msg['reasoning'])) $out['reasoning'] = my_ai_core_content_text($msg['reasoning']);
			if(!empty($msg['tool_calls']) && is_array($msg['tool_calls'])) $out['tool_calls'] = my_ai_core_normalize_tool_calls($msg['tool_calls']);
			$out['status'] = isset($ch['finish_reason']) ? (string)$ch['finish_reason'] : '';
		}
		// 兼容：服务商忽略 style 提示，返回了 Responses / Anthropic 结构
		if($out['content'] === '' && $out['reasoning'] === '' && !$out['tool_calls']) {
			if(isset($json['output']) || isset($json['output_text'])) {
				$alt = my_ai_core_parse_responses_json($json, $out);
				if($alt['content'] !== '' || $alt['reasoning'] !== '' || $alt['tool_calls']) $out = $alt;
			} elseif(isset($json['content']) && is_array($json['content'])) {
				$alt = my_ai_core_parse_anthropic_json($json, $out);
				if($alt['content'] !== '' || $alt['reasoning'] !== '' || $alt['tool_calls']) $out = $alt;
			}
		}
		return $out;
	}

	function my_ai_core_parse_chat($json, $style) {
		return my_ai_core_parse_response($json, $style === NULL ? 'chat' : $style);
	}

	function my_ai_core_status_incomplete($status) {
		return in_array(strtolower((string)$status), array('length', 'max_tokens', 'incomplete', 'content_filter'), TRUE);
	}

	// 将网关/上游错误映射为面向用户的安全提示（不泄露内部地址、Key 与原始响应）
	function my_ai_core_friendly_error($err, $fallback = '') {
		$e = trim((string)$err);
		if($fallback === '') $fallback = 'AI 服务暂时不可用，请稍后重试';
		if($e === '') return $fallback;
		$l = strtolower($e);
		if(strpos($l, 'x-opencode-session') !== FALSE) return 'AI 网关缺少会话头（x-opencode-session），请联系管理员检查网关设置';
		if(strpos($e, 'AI 核心网关未开启') !== FALSE || stripos($e, 'API Key 未配置') !== FALSE || stripos($e, 'API 地址不能为空') !== FALSE) return 'AI 网关尚未配置，请联系管理员';
		if(strpos($e, '截断') !== FALSE || strpos($l, 'truncat') !== FALSE || strpos($l, 'max_tokens') !== FALSE || strpos($l, 'max_output_tokens') !== FALSE || strpos($l, 'maximum context') !== FALSE || strpos($l, 'context length') !== FALSE || strpos($l, 'token 不足') !== FALSE) return '内容过长或输出被截断，请精简后重试';
		if(strpos($l, '401') !== FALSE || strpos($l, '403') !== FALSE || strpos($l, 'unauthorized') !== FALSE || strpos($l, 'invalid api key') !== FALSE || strpos($l, 'authentication') !== FALSE || strpos($l, 'forbidden') !== FALSE || strpos($l, 'invalid_api_key') !== FALSE) return 'AI 网关鉴权失败，请联系管理员检查 API Key';
		if(strpos($l, '429') !== FALSE || strpos($l, 'rate limit') !== FALSE || strpos($l, 'rate_limit') !== FALSE || strpos($l, 'too many requests') !== FALSE || strpos($e, '繁忙') !== FALSE || strpos($l, 'overload') !== FALSE || strpos($l, 'quota') !== FALSE || strpos($l, 'insufficient') !== FALSE || strpos($e, '限流') !== FALSE) return 'AI 服务繁忙或额度不足，请稍后再试';
		if(strpos($l, 'timeout') !== FALSE || strpos($l, 'timed out') !== FALSE || strpos($e, '超时') !== FALSE) return 'AI 响应超时，请重试';
		if(strpos($l, 'model') !== FALSE && (strpos($l, 'not found') !== FALSE || strpos($l, 'not exist') !== FALSE || strpos($l, 'unsupported') !== FALSE || strpos($l, 'invalid') !== FALSE)) return 'AI 模型不可用，请联系管理员检查网关模型配置';
		if(strpos($l, 'json') !== FALSE) return 'AI 返回格式异常，请重试';
		if(strpos($e, '网络') !== FALSE || strpos($l, 'curl') !== FALSE || strpos($l, 'network') !== FALSE || strpos($l, 'resolve host') !== FALSE || strpos($l, 'connection') !== FALSE || strpos($e, 'empty') !== FALSE || strpos($e, '空响应') !== FALSE) return '网络异常，请稍后重试';
		return $fallback;
	}

	/* ============================================================
	 * 调用计量与成本（#30）
	 * ============================================================ */

	function my_ai_core_db_init() {
		static $done = FALSE;
		if($done) return;
		global $db;
		if(empty($db)) return;
		$done = TRUE;
		$ver = intval(kv_get('my_ai_core_schema'));
		if($ver >= 2) return;
		$tp = $db->tablepre;
		db_exec("CREATE TABLE IF NOT EXISTS `{$tp}my_ai_usage` (
			`id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			`uid` int(11) unsigned NOT NULL DEFAULT '0',
			`scene` varchar(32) NOT NULL DEFAULT '',
			`kind` varchar(16) NOT NULL DEFAULT 'chat',
			`model` varchar(96) NOT NULL DEFAULT '',
			`tokens_in` int(11) NOT NULL DEFAULT '0',
			`tokens_out` int(11) NOT NULL DEFAULT '0',
			`tokens_total` int(11) NOT NULL DEFAULT '0',
			`tokens_cached` int(11) NOT NULL DEFAULT '0',
			`tokens_reasoning` int(11) NOT NULL DEFAULT '0',
			`in_len` int(11) NOT NULL DEFAULT '0',
			`out_len` int(11) NOT NULL DEFAULT '0',
			`cost` decimal(12,6) NOT NULL DEFAULT '0.000000',
			`status` tinyint(1) NOT NULL DEFAULT '0',
			`http` int(11) NOT NULL DEFAULT '0',
			`duration_ms` int(11) NOT NULL DEFAULT '0',
			`error` varchar(255) NOT NULL DEFAULT '',
			`ip` varchar(45) NOT NULL DEFAULT '',
			`create_date` int(11) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			KEY `uid_create` (`uid`,`create_date`),
			KEY `scene_create` (`scene`,`create_date`),
			KEY `model_create` (`model`,`create_date`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;");
		// schema v2：补齐缓存命中 / 推理 token 列（兼容 v1 已建表）
		foreach(array(
			'tokens_cached'    => "`tokens_cached` int(11) NOT NULL DEFAULT '0'",
			'tokens_reasoning' => "`tokens_reasoning` int(11) NOT NULL DEFAULT '0'",
		) as $col => $ddl) {
			$exists = db_sql_find_one("SHOW COLUMNS FROM `{$tp}my_ai_usage` LIKE '{$col}'");
			if(empty($exists)) {
				@db_exec("ALTER TABLE `{$tp}my_ai_usage` ADD COLUMN {$ddl}");
			}
		}
		kv_set('my_ai_core_schema', 2);
	}

	// 统一提取 usage 明细（兼容 chat / responses / anthropic）
	function my_ai_core_usage_detail($json, $style = 'chat') {
		$in = 0; $out = 0; $cached = 0; $reasoning = 0;
		if(is_array($json) && isset($json['usage']) && is_array($json['usage'])) {
			$u = $json['usage'];
			if($style === 'anthropic') {
				$base_in = intval(isset($u['input_tokens']) ? $u['input_tokens'] : 0);
				$cr = intval(isset($u['cache_read_input_tokens']) ? $u['cache_read_input_tokens'] : 0);
				$cc = intval(isset($u['cache_creation_input_tokens']) ? $u['cache_creation_input_tokens'] : 0);
				$in = $base_in + $cr + $cc;
				$cached = $cr;
				$out = intval(isset($u['output_tokens']) ? $u['output_tokens'] : 0);
			} else {
				$in = isset($u['prompt_tokens']) ? intval($u['prompt_tokens']) : (isset($u['input_tokens']) ? intval($u['input_tokens']) : 0);
				$out = isset($u['completion_tokens']) ? intval($u['completion_tokens']) : (isset($u['output_tokens']) ? intval($u['output_tokens']) : 0);
				if(isset($u['prompt_cache_hit_tokens'])) $cached = intval($u['prompt_cache_hit_tokens']);
				elseif(isset($u['prompt_tokens_details']['cached_tokens'])) $cached = intval($u['prompt_tokens_details']['cached_tokens']);
				elseif(isset($u['input_tokens_details']['cached_tokens'])) $cached = intval($u['input_tokens_details']['cached_tokens']);
				elseif(isset($u['cache_read_input_tokens'])) $cached = intval($u['cache_read_input_tokens']);
			}
			if(isset($u['completion_tokens_details']['reasoning_tokens'])) $reasoning = intval($u['completion_tokens_details']['reasoning_tokens']);
			elseif(isset($u['output_tokens_details']['reasoning_tokens'])) $reasoning = intval($u['output_tokens_details']['reasoning_tokens']);
			elseif(isset($u['reasoning_tokens'])) $reasoning = intval($u['reasoning_tokens']);
		}
		$cached = max(0, min($in, $cached));
		$reasoning = max(0, min($out, $reasoning));
		return array('in' => $in, 'out' => $out, 'cached' => $cached, 'reasoning' => $reasoning);
	}

	// 从响应 usage 提取 token（兼容 chat 与 responses）—— 保留旧签名
	function my_ai_core_usage_tokens($json) {
		$d = my_ai_core_usage_detail($json, 'chat');
		return array($d['in'], $d['out']);
	}

	// 估算成本（元）。kind：chat/vision/image/tts
	function my_ai_core_usage_cost($kind, $tokens_in, $tokens_out, $chars, $setting, $tokens_cached = 0) {
		$setting = is_array($setting) ? $setting : my_ai_core_setting();
		$cost = 0.0;
		if($kind == 'image') {
			$cost = floatval($setting['price_image']);
		} elseif($kind == 'tts') {
			$cost = floatval($setting['price_tts']) * (max(0, intval($chars)) / 1000);
		} else {
			$in = max(0, intval($tokens_in));
			$cached = max(0, min($in, intval($tokens_cached)));
			$price_cache = isset($setting['price_cache']) ? floatval($setting['price_cache']) : 0;
			if($price_cache <= 0) $price_cache = floatval($setting['price_in']);
			$cost = $price_cache * ($cached / 1000)
			      + floatval($setting['price_in']) * (($in - $cached) / 1000)
			      + floatval($setting['price_out']) * (max(0, intval($tokens_out)) / 1000);
		}
		return round(max(0, $cost), 6);
	}

	// 写入一条调用记录；失败静默（绝不影响业务）
	function my_ai_core_usage_add($data) {
		global $db;
		if(empty($db) || !function_exists('db_insert')) return FALSE;
		$setting = my_ai_core_setting();
		if(empty($setting['meter_on'])) return FALSE;
		my_ai_core_db_init();
		$kind = isset($data['kind']) ? (string)$data['kind'] : 'chat';
		$tin  = intval(isset($data['tokens_in']) ? $data['tokens_in'] : 0);
		$tout = intval(isset($data['tokens_out']) ? $data['tokens_out'] : 0);
		$tcache = intval(isset($data['tokens_cached']) ? $data['tokens_cached'] : 0);
		$treason = intval(isset($data['tokens_reasoning']) ? $data['tokens_reasoning'] : 0);
		$in_len  = intval(isset($data['in_len']) ? $data['in_len'] : 0);
		$out_len = intval(isset($data['out_len']) ? $data['out_len'] : 0);
		$cost = (isset($data['cost']) && $data['cost'] !== NULL)
			? floatval($data['cost'])
			: my_ai_core_usage_cost($kind, $tin, $tout, ($kind == 'tts' ? $in_len : 0), $setting, $tcache);
		$arr = array(
			'uid'              => intval(isset($data['uid']) ? $data['uid'] : (isset($GLOBALS['uid']) ? $GLOBALS['uid'] : 0)),
			'scene'            => mb_substr((string)(isset($data['scene']) ? $data['scene'] : ''), 0, 30),
			'kind'             => mb_substr($kind, 0, 16),
			'model'            => mb_substr((string)(isset($data['model']) ? $data['model'] : ''), 0, 90),
			'tokens_in'        => $tin,
			'tokens_out'       => $tout,
			'tokens_total'     => $tin + $tout,
			'tokens_cached'    => $tcache,
			'tokens_reasoning' => $treason,
			'in_len'           => $in_len,
			'out_len'          => $out_len,
			'cost'             => number_format($cost, 6, '.', ''),
			'status'           => intval(!empty($data['status']) ? 1 : 0),
			'http'             => intval(isset($data['http']) ? $data['http'] : 0),
			'duration_ms'      => intval(isset($data['duration_ms']) ? $data['duration_ms'] : 0),
			'error'            => mb_substr((string)(isset($data['error']) ? $data['error'] : ''), 0, 250),
			'ip'               => function_exists('ip') ? ip() : '',
			'create_date'      => isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time(),
		);
		return db_insert('my_ai_usage', $arr);
	}

	function my_ai_core_usage_summary($since = 0) {
		my_ai_core_db_init();
		global $db;
		if(empty($db)) return array('count'=>0,'ok'=>0,'fail'=>0,'tokens_in'=>0,'tokens_out'=>0,'tokens_cached'=>0,'tokens_reasoning'=>0,'cost'=>0.0);
		$tp = $db->tablepre;
		$since = intval($since);
		$where = $since > 0 ? "WHERE create_date >= $since" : "";
		$r = db_sql_find_one("SELECT COUNT(*) c, SUM(status) ok, SUM(tokens_in) tin, SUM(tokens_out) tout, SUM(tokens_cached) tc, SUM(tokens_reasoning) tr, SUM(cost) cost FROM `{$tp}my_ai_usage` $where");
		is_array($r) OR $r = array();
		$c = intval(isset($r['c']) ? $r['c'] : 0);
		$ok = intval(isset($r['ok']) ? $r['ok'] : 0);
		return array(
			'count'=>$c, 'ok'=>$ok, 'fail'=>max(0, $c - $ok),
			'tokens_in'=>intval(isset($r['tin']) ? $r['tin'] : 0),
			'tokens_out'=>intval(isset($r['tout']) ? $r['tout'] : 0),
			'tokens_cached'=>intval(isset($r['tc']) ? $r['tc'] : 0),
			'tokens_reasoning'=>intval(isset($r['tr']) ? $r['tr'] : 0),
			'cost'=>floatval(isset($r['cost']) ? $r['cost'] : 0),
		);
	}

	function my_ai_core_usage_by($field, $since = 0, $limit = 10) {
		my_ai_core_db_init();
		global $db;
		if(empty($db)) return array();
		$tp = $db->tablepre;
		$field = in_array($field, array('scene','kind','model'), TRUE) ? $field : 'scene';
		$since = intval($since);
		$limit = max(1, min(50, intval($limit)));
		$where = $since > 0 ? "WHERE create_date >= $since" : "";
		$rows = db_sql_find("SELECT `$field` k, COUNT(*) c, SUM(tokens_in) tin, SUM(tokens_out) tout, SUM(cost) cost FROM `{$tp}my_ai_usage` $where GROUP BY `$field` ORDER BY c DESC LIMIT $limit");
		$out = array();
		foreach((array)$rows as $r) {
			$out[] = array(
				'key'=>(string)$r['k'], 'count'=>intval($r['c']),
				'tokens'=>intval($r['tin']) + intval($r['tout']),
				'cost'=>floatval($r['cost']),
			);
		}
		return $out;
	}

	function my_ai_core_usage_trend($days = 14) {
		my_ai_core_db_init();
		global $db;
		if(empty($db)) return array();
		$tp = $db->tablepre;
		$days = max(1, min(90, intval($days)));
		$rows = db_sql_find("SELECT FROM_UNIXTIME(create_date, '%Y-%m-%d') d, COUNT(*) c, SUM(cost) cost FROM `{$tp}my_ai_usage` WHERE create_date >= (UNIX_TIMESTAMP() - {$days}*86400) GROUP BY d ORDER BY d ASC");
		$map = array();
		foreach((array)$rows as $r) { $map[$r['d']] = array('count'=>intval($r['c']), 'cost'=>floatval($r['cost'])); }
		$out = array();
		for($i = $days - 1; $i >= 0; $i--) {
			$d = date('Y-m-d', time() - $i * 86400);
			$out[] = array('date'=>$d, 'count'=>isset($map[$d]) ? $map[$d]['count'] : 0, 'cost'=>isset($map[$d]) ? $map[$d]['cost'] : 0);
		}
		return $out;
	}

	function my_ai_core_usage_top_users($since = 0, $limit = 10) {
		my_ai_core_db_init();
		global $db;
		if(empty($db)) return array();
		$tp = $db->tablepre;
		$since = intval($since);
		$limit = max(1, min(50, intval($limit)));
		$where = $since > 0 ? "WHERE a.create_date >= $since" : "";
		$rows = db_sql_find("SELECT a.uid, COUNT(*) c, SUM(a.tokens_total) tk, SUM(a.cost) cost FROM `{$tp}my_ai_usage` a $where GROUP BY a.uid ORDER BY c DESC LIMIT $limit");
		$out = array();
		foreach((array)$rows as $r) {
			$uid = intval($r['uid']);
			$name = '';
			if($uid > 0 && function_exists('user_read_cache')) {
				$u = user_read_cache($uid);
				if(!empty($u)) $name = isset($u['username']) ? $u['username'] : '';
			}
			$out[] = array('uid'=>$uid, 'username'=>($name !== '' ? $name : ($uid > 0 ? ('uid#'.$uid) : '访客')),
				'count'=>intval($r['c']), 'tokens'=>intval($r['tk']), 'cost'=>floatval($r['cost']));
		}
		return $out;
	}

	function my_ai_core_usage_recent($page = 1, $pagesize = 30) {
		my_ai_core_db_init();
		$page = max(1, intval($page));
		$pagesize = max(1, min(100, intval($pagesize)));
		return db_find('my_ai_usage', array(), array('id'=>-1), $page, $pagesize);
	}

	function my_ai_core_usage_count() {
		my_ai_core_db_init();
		return intval(db_count('my_ai_usage', array()));
	}

	function my_ai_core_usage_clean($days = 0) {
		my_ai_core_db_init();
		global $db;
		if(empty($db)) return 0;
		$days = intval($days);
		if($days <= 0) return 0;
		$before = (isset($GLOBALS['time']) ? intval($GLOBALS['time']) : time()) - $days * 86400;
		$tp = $db->tablepre;
		return db_exec("DELETE FROM `{$tp}my_ai_usage` WHERE create_date < {$before}");
	}

	/* ============================================================
	 * 图片理解 / 文生图 / 语音合成（#29）
	 * ============================================================ */

	/**
	 * 多模态图片理解。$image 支持公网 URL 或 data URI。
	 * 返回：array(ok, content, error, model, style, raw)
	 */
	function my_ai_vision($prompt, $image, $opts = array()) {
		$setting = my_ai_core_setting();
		$res = array('ok'=>FALSE, 'content'=>'', 'error'=>'', 'model'=>'', 'style'=>'', 'raw'=>'');
		if(empty($setting['enable'])) { $res['error'] = 'AI 核心网关未开启'; return $res; }
		$vopts = $opts;
		if(empty($vopts['model']) && !empty($setting['vision_model'])) $vopts['model'] = $setting['vision_model'];
		$ctx = my_ai_core_context($vopts);
		$res['model'] = $ctx['model'];
		$res['style'] = $ctx['style'];
		if($ctx['api_key'] === '') { $res['error'] = 'AI API Key 未配置'; return $res; }
		$image = trim((string)$image);
		$prompt = (string)$prompt;
		if($image === '') { $res['error'] = '缺少图片'; return $res; }
		$scene = isset($vopts['scene']) ? (string)$vopts['scene'] : '';

		$messages = array(array('role'=>'user', 'content'=>array(
			array('type'=>'text', 'text'=>$prompt),
			array('type'=>'image_url', 'image_url'=>array('url'=>$image)),
		)));
		$data = my_ai_core_build_request($ctx, $messages, $vopts, FALSE);
		$session_id = my_ai_core_session_id($messages, $vopts);
		$t0 = microtime(TRUE);
		$http = my_ai_core_http($ctx['endpoint'], $ctx['api_key'], $data, $ctx['timeout'], array('style'=>$ctx['style'], 'provider'=>$ctx['provider'], 'session_id'=>$session_id));
		$dur = intval((microtime(TRUE) - $t0) * 1000);
		$res['raw'] = $http['body'];
		if(empty($http['ok'])) {
			$res['error'] = $http['error'];
			my_ai_core_usage_add(array('kind'=>'vision','model'=>$ctx['model'],'scene'=>$scene,'status'=>0,'http'=>$http['http'],'duration_ms'=>$dur,'error'=>$res['error']));
			return $res;
		}
		$p = my_ai_core_parse_response($http['json'], $ctx['style']);
		$d = my_ai_core_usage_detail($http['json'], $ctx['style']);
		$res['content'] = $p['content'];
		$res['ok'] = ($p['content'] !== '');
		if(!$res['ok']) $res['error'] = 'AI 未返回内容';
		my_ai_core_usage_add(array(
			'kind'=>'vision','model'=>$ctx['model'],'scene'=>$scene,
			'tokens_in'=>$d['in'],'tokens_out'=>$d['out'],'tokens_cached'=>$d['cached'],'tokens_reasoning'=>$d['reasoning'],
			'out_len'=>mb_strlen($p['content']),'status'=>($res['ok']?1:0),'http'=>$http['http'],'duration_ms'=>$dur,'error'=>$res['error'],
		));
		return $res;
	}

	/**
	 * 文生图。返回 array(ok, urls, items, error, model, raw)
	 * items[i] = array(url, b64_json, revised_prompt)
	 */
	function my_ai_image($prompt, $opts = array()) {
		$setting = my_ai_core_setting();
		$res = array('ok'=>FALSE, 'urls'=>array(), 'items'=>array(), 'error'=>'', 'model'=>'', 'raw'=>'');
		if(empty($setting['enable'])) { $res['error'] = 'AI 核心网关未开启'; return $res; }
		if(empty($setting['image_enable'])) { $res['error'] = '文生图未开启，请在「AI 核心网关」中启用'; return $res; }
		$api_key = !empty($opts['api_key']) ? (string)$opts['api_key'] : (string)$setting['api_key'];
		if($api_key === '') { $res['error'] = 'AI API Key 未配置'; return $res; }
		$prompt = trim((string)$prompt);
		if($prompt === '') { $res['error'] = '提示词为空'; return $res; }
		$url = !empty($opts['image_url']) ? (string)$opts['image_url'] : my_ai_core_image_url($setting);
		$model = !empty($opts['model']) ? (string)$opts['model'] : (string)$setting['image_model'];
		$size = !empty($opts['size']) ? (string)$opts['size'] : (string)$setting['image_size'];
		$n = isset($opts['n']) ? max(1, min(4, intval($opts['n']))) : 1;
		$data = array('prompt'=>$prompt, 'n'=>$n, 'size'=>$size);
		if(stripos($model, 'gpt-image') !== 0) $data['response_format'] = 'url';
		if($model !== '') $data['model'] = $model;
		if(!empty($opts['quality'])) $data['quality'] = (string)$opts['quality'];
		if(!empty($opts['watermark'])) $data['watermark'] = TRUE;
		$timeout = !empty($opts['timeout']) ? intval($opts['timeout']) : max(60, intval($setting['timeout']));
		$scene = isset($opts['scene']) ? (string)$opts['scene'] : '';
		$provider = my_ai_core_provider($setting);

		$t0 = microtime(TRUE);
		$http = my_ai_core_http($url, $api_key, $data, $timeout, array('style'=>'chat', 'provider'=>$provider));
		$dur = intval((microtime(TRUE) - $t0) * 1000);
		$res['model'] = $model;
		$res['raw'] = $http['body'];
		if(empty($http['ok'])) {
			$res['error'] = $http['error'];
			my_ai_core_usage_add(array('kind'=>'image','model'=>$model,'scene'=>$scene,'status'=>0,'http'=>$http['http'],'duration_ms'=>$dur,'error'=>$res['error']));
			return $res;
		}
		$json = $http['json'];
		$items = array();
		if(isset($json['data']) && is_array($json['data'])) {
			foreach($json['data'] as $it) {
				if(!is_array($it)) continue;
				$items[] = array(
					'url'=>(isset($it['url']) ? (string)$it['url'] : ''),
					'b64_json'=>(isset($it['b64_json']) ? (string)$it['b64_json'] : ''),
					'revised_prompt'=>(isset($it['revised_prompt']) ? (string)$it['revised_prompt'] : ''),
				);
			}
		}
		if(!$items) {
			$res['error'] = 'AI 未返回图片';
			my_ai_core_usage_add(array('kind'=>'image','model'=>$model,'scene'=>$scene,'status'=>0,'http'=>$http['http'],'duration_ms'=>$dur,'error'=>$res['error']));
			return $res;
		}
		$res['items'] = $items;
		foreach($items as $it) { if($it['url'] !== '') $res['urls'][] = $it['url']; }
		$res['ok'] = TRUE;
		my_ai_core_usage_add(array('kind'=>'image','model'=>$model,'scene'=>$scene,'status'=>1,'http'=>$http['http'],'duration_ms'=>$dur));
		return $res;
	}

	/**
	 * 文本转语音，保存到 upload/ai_tts/。
	 * 返回 array(ok, path, url, bytes, error, model)
	 */
	function my_ai_tts($text, $opts = array()) {
		$setting = my_ai_core_setting();
		$res = array('ok'=>FALSE, 'path'=>'', 'url'=>'', 'bytes'=>0, 'error'=>'', 'model'=>'');
		if(empty($setting['enable'])) { $res['error'] = 'AI 核心网关未开启'; return $res; }
		if(empty($setting['tts_enable'])) { $res['error'] = '语音合成未开启，请在「AI 核心网关」中启用'; return $res; }
		if(!function_exists('curl_init')) { $res['error'] = '服务器未安装 cURL 扩展'; return $res; }
		$api_key = !empty($opts['api_key']) ? (string)$opts['api_key'] : (string)$setting['api_key'];
		if($api_key === '') { $res['error'] = 'AI API Key 未配置'; return $res; }
		$text = (string)$text;
		if(trim($text) === '') { $res['error'] = '文本为空'; return $res; }
		$url = !empty($opts['tts_url']) ? (string)$opts['tts_url'] : my_ai_core_tts_url($setting);
		$model = !empty($opts['model']) ? (string)$opts['model'] : (string)$setting['tts_model'];
		$voice = !empty($opts['voice']) ? (string)$opts['voice'] : (string)$setting['tts_voice'];
		$format = !empty($opts['format']) ? (string)$opts['format'] : (string)$setting['tts_format'];
		$format = preg_replace('/[^a-z0-9]/i', '', strtolower($format));
		$format === '' AND $format = 'mp3';
		$data = array('model'=>$model, 'input'=>$text, 'voice'=>$voice, 'response_format'=>$format);
		$timeout = !empty($opts['timeout']) ? intval($opts['timeout']) : max(30, intval($setting['timeout']));
		$scene = isset($opts['scene']) ? (string)$opts['scene'] : '';
		$in_len = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);

		$t0 = microtime(TRUE);
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_CUSTOMREQUEST  => 'POST',
			CURLOPT_POSTFIELDS     => function_exists('xn_json_encode') ? xn_json_encode($data) : json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_HTTPHEADER     => my_ai_core_headers($api_key, 'chat', $url),
			CURLOPT_TIMEOUT        => max(10, $timeout),
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_SSL_VERIFYPEER => TRUE,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_FOLLOWLOCATION => FALSE,
		));
		$body = curl_exec($ch);
		$errno = curl_errno($ch);
		$errstr = curl_error($ch);
		$http = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
		PHP_VERSION_ID < 80000 AND curl_close($ch);
		$dur = intval((microtime(TRUE) - $t0) * 1000);
		$res['model'] = $model;

		if($errno) {
			$res['error'] = '网络错误：'.$errstr;
			my_ai_core_usage_add(array('kind'=>'tts','model'=>$model,'scene'=>$scene,'in_len'=>$in_len,'status'=>0,'http'=>$http,'duration_ms'=>$dur,'error'=>$res['error']));
			return $res;
		}
		if($http < 200 || $http >= 300 || $body === FALSE || $body === '') {
			$j = json_decode((string)$body, TRUE);
			$msg = my_ai_core_error_text(is_array($j) ? $j : NULL, '', 0);
			$res['error'] = '语音合成失败（HTTP '.$http.'）'.($msg !== '' ? '：'.$msg : '');
			my_ai_core_usage_add(array('kind'=>'tts','model'=>$model,'scene'=>$scene,'in_len'=>$in_len,'status'=>0,'http'=>$http,'duration_ms'=>$dur,'error'=>$res['error']));
			return $res;
		}
		$dir = rtrim(APP_PATH, '/').'/upload/ai_tts/';
		if(!is_dir($dir)) @mkdir($dir, 0777, TRUE);
		$fname = 'tts_'.date('Ymd').'_'.substr(md5(uniqid('', TRUE)), 0, 12).'.'.$format;
		$path = $dir.$fname;
		if(@file_put_contents($path, $body) === FALSE) {
			$res['error'] = '音频写入失败，请检查 upload 目录权限';
			my_ai_core_usage_add(array('kind'=>'tts','model'=>$model,'scene'=>$scene,'in_len'=>$in_len,'status'=>0,'http'=>$http,'duration_ms'=>$dur,'error'=>$res['error']));
			return $res;
		}
		$res['ok'] = TRUE;
		$res['path'] = $path;
		$res['url'] = 'upload/ai_tts/'.$fname;
		$res['bytes'] = strlen($body);
		my_ai_core_usage_add(array('kind'=>'tts','model'=>$model,'scene'=>$scene,'in_len'=>$in_len,'status'=>1,'http'=>$http,'duration_ms'=>$dur));
		return $res;
	}

	/* ============================================================
	 * 对话 / JSON 便捷接口
	 * ============================================================ */

	/**
	 * 统一对话调用
	 * $opts 可覆写：api_url / api_key / model / temperature / max_tokens / timeout / api_style / thinking / reasoning_effort / json_mode / scene
	 */
	function my_ai_chat($messages, $opts = array()) {
		$setting = my_ai_core_setting();
		$res = array('ok'=>FALSE, 'content'=>'', 'reasoning'=>'', 'tool_calls'=>array(), 'error'=>'', 'usage'=>array(), 'style'=>'', 'model'=>'', 'status'=>'', 'raw'=>NULL, 'http'=>0);

		if(empty($setting['enable'])) { $res['error'] = 'AI 核心网关未开启'; return $res; }
		$ctx = my_ai_core_context($opts);
		if($ctx['api_key'] === '') { $res['error'] = 'AI API Key 未配置，请在「AI 核心网关」中设置'; return $res; }
		if($ctx['endpoint'] === '') { $res['error'] = 'API 地址不能为空'; return $res; }

		$data = my_ai_core_build_request($ctx, $messages, $opts, FALSE);
		$session_id = my_ai_core_session_id($messages, $opts);
		$retry = $ctx['retry'];
		$scene = isset($opts['scene']) ? (string)$opts['scene'] : '';
		$t0 = microtime(TRUE);
		$http = NULL;
		for($i = 0; $i <= $retry; $i++) {
			$http = my_ai_core_http($ctx['endpoint'], $ctx['api_key'], $data, $ctx['timeout'], array('style'=>$ctx['style'], 'provider'=>$ctx['provider'], 'session_id'=>$session_id));
			if($http['ok'] || empty($http['retryable'])) break;
			usleep(300000 * ($i + 1));
		}
		$duration_ms = intval((microtime(TRUE) - $t0) * 1000);

		$res['raw'] = $http['body'];
		$res['style'] = $ctx['style'];
		$res['model'] = $ctx['model'];
		$res['http'] = $http['http'];
		if(empty($http['ok'])) {
			$res['error'] = $http['error'];
			my_ai_core_usage_add(array('kind'=>'chat','model'=>$ctx['model'],'scene'=>$scene,'status'=>0,'http'=>$http['http'],'duration_ms'=>$duration_ms,'error'=>$res['error']));
			return $res;
		}

		$p = my_ai_core_parse_response($http['json'], $ctx['style']);
		$res['content'] = $p['content'];
		$res['reasoning'] = $p['reasoning'];
		$res['tool_calls'] = $p['tool_calls'];
		$res['usage'] = $p['usage'];
		$res['status'] = $p['status'];
		$res['ok'] = ($res['content'] !== '' || !empty($res['tool_calls']));
		if(!$res['ok']) {
			if(my_ai_core_status_incomplete($res['status'])) {
				$res['error'] = (strtolower((string)$res['status']) === 'content_filter')
					? 'AI 内容被安全策略过滤'
					: 'AI 输出被截断（token 不足），请调大「最大输出 token」或在网关中关闭思考模式';
			} else {
				$res['error'] = 'AI 未返回内容';
			}
		}
		$d = my_ai_core_usage_detail($http['json'], $ctx['style']);
		my_ai_core_usage_add(array(
			'kind'=>'chat', 'model'=>$ctx['model'], 'scene'=>$scene,
			'tokens_in'=>$d['in'], 'tokens_out'=>$d['out'], 'tokens_cached'=>$d['cached'], 'tokens_reasoning'=>$d['reasoning'],
			'out_len'=>mb_strlen($res['content']), 'status'=>($res['ok'] ? 1 : 0),
			'http'=>$http['http'], 'duration_ms'=>$duration_ms, 'error'=>$res['error'],
		));
		return $res;
	}

	// 只要文本内容
	function my_ai_text($messages, $opts = array()) {
		$r = my_ai_chat($messages, $opts);
		return $r['ok'] ? $r['content'] : FALSE;
	}

	// 便捷：返回 JSON（默认按设置启用 JSON 输出模式，失败自动回退）
	function my_ai_json($messages, $opts = array()) {
		$setting = my_ai_core_setting();
		if(!isset($opts['thinking'])) $opts['thinking'] = 'disabled';
		$explicit = array_key_exists('json_mode', $opts);
		$use_json = $explicit ? !empty($opts['json_mode']) : !empty($setting['json_mode']);
		$opts['json_mode'] = $use_json;
		$r = my_ai_chat($messages, $opts);
		if(empty($r['ok']) && $use_json && !$explicit) {
			// 某些第三方网关不支持 response_format，自动回退纯提示词 JSON
			$opts['json_mode'] = FALSE;
			$r = my_ai_chat($messages, $opts);
		}
		if(empty($r['ok'])) return array('ok'=>FALSE, 'data'=>NULL, 'error'=>$r['error'], 'raw'=>$r);
		$data = my_ai_extract_json($r['content']);
		if($data === NULL) {
			if($use_json && !$explicit) {
				$opts['json_mode'] = FALSE;
				$r2 = my_ai_chat($messages, $opts);
				if(!empty($r2['ok'])) {
					$data = my_ai_extract_json($r2['content']);
					if($data !== NULL) return array('ok'=>TRUE, 'data'=>$data, 'error'=>'', 'raw'=>$r2);
				}
			}
			return array('ok'=>FALSE, 'data'=>NULL, 'error'=>'AI 未返回合法 JSON', 'raw'=>$r);
		}
		return array('ok'=>TRUE, 'data'=>$data, 'error'=>'', 'raw'=>$r);
	}

	// 从文本中提取 JSON（兼容 ```json 代码块 / 前后废话 / 嵌套括号）
	function my_ai_extract_json($text) {
		$text = trim((string)$text);
		if($text === '') return NULL;
		$text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
		if(preg_match('/```(?:json)?\s*(.*?)\s*```/is', $text, $m)) {
			$cand = trim($m[1]);
			$d = json_decode($cand, TRUE);
			if(json_last_error() === JSON_ERROR_NONE && is_array($d)) return $d;
			$text = $cand;
		}
		$d = json_decode($text, TRUE);
		if(json_last_error() === JSON_ERROR_NONE && is_array($d)) return $d;
		// 扫描平衡的 {...} / [...] 片段，逐个尝试
		$len = strlen($text);
		$len = min($len, 2000000);
		for($i = 0; $i < $len; $i++) {
			$ch = $text[$i];
			if($ch !== '{' && $ch !== '[') continue;
			$depth = 0; $in_str = FALSE; $esc = FALSE;
			for($j = $i; $j < $len; $j++) {
				$c = $text[$j];
				if($in_str) {
					if($esc) { $esc = FALSE; continue; }
					if($c === '\\') { $esc = TRUE; continue; }
					if($c === '"') $in_str = FALSE;
					continue;
				}
				if($c === '"') { $in_str = TRUE; continue; }
				if($c === '{' || $c === '[') $depth++;
				elseif($c === '}' || $c === ']') {
					$depth--;
					if($depth === 0) {
						$cand = substr($text, $i, $j - $i + 1);
						$d = json_decode($cand, TRUE);
						if(json_last_error() === JSON_ERROR_NONE && is_array($d)) return $d;
						break;
					}
					if($depth < 0) break;
				}
			}
		}
		return NULL;
	}

	/* ============================================================
	 * 流式对话（SSE）：兼容 Chat / Responses / Anthropic
	 * ============================================================ */

	function my_ai_core_stream_event(&$state, $ev, $style, $on_delta = NULL) {
		if(!is_array($ev)) return;
		if(isset($ev['error']) && $ev['error'] !== NULL && $ev['error'] !== '') {
			$err = my_ai_core_error_text($ev, '', 0);
			if($err !== '') $state['error'] = $err;
			return;
		}
		if(isset($ev['usage']) && is_array($ev['usage'])) {
			$state['usage'] = array_merge($state['usage'], $ev['usage']);
		}
		$emit = function($text) use (&$state, $on_delta) {
			if($text === '') return;
			$state['content'] .= $text;
			if($on_delta !== NULL && is_callable($on_delta)) call_user_func($on_delta, $text);
		};

		// 1) Chat Completions 增量
		if(isset($ev['choices']) && is_array($ev['choices']) && isset($ev['choices'][0]) && is_array($ev['choices'][0])) {
			$choice = $ev['choices'][0];
			$delta = (isset($choice['delta']) && is_array($choice['delta'])) ? $choice['delta'] : ((isset($choice['message']) && is_array($choice['message'])) ? $choice['message'] : array());
			if(isset($delta['content'])) $emit(my_ai_core_content_text($delta['content']));
			$rtxt = '';
			if(isset($delta['reasoning_content'])) $rtxt = my_ai_core_content_text($delta['reasoning_content']);
			elseif(isset($delta['reasoning'])) $rtxt = my_ai_core_content_text($delta['reasoning']);
			if($rtxt !== '') $state['reasoning'] .= $rtxt;
			if(!empty($delta['tool_calls']) && is_array($delta['tool_calls'])) {
				foreach($delta['tool_calls'] as $tc) {
					if(!is_array($tc)) continue;
					$idx = isset($tc['index']) ? intval($tc['index']) : 0;
					$key = 'c'.$idx;
					if(!isset($state['tc_temp'][$key])) $state['tc_temp'][$key] = array('id'=>'', 'name'=>'', 'arguments'=>'');
					if(isset($tc['id']) && $tc['id'] !== '') $state['tc_temp'][$key]['id'] = (string)$tc['id'];
					if(isset($tc['function']) && is_array($tc['function'])) {
						if(isset($tc['function']['name']) && $tc['function']['name'] !== '') $state['tc_temp'][$key]['name'] .= (string)$tc['function']['name'];
						if(isset($tc['function']['arguments'])) $state['tc_temp'][$key]['arguments'] .= (string)$tc['function']['arguments'];
					}
				}
			}
			if(!empty($choice['finish_reason'])) $state['status'] = (string)$choice['finish_reason'];
			return;
		}

		$type = isset($ev['type']) ? (string)$ev['type'] : '';

		// 2) Anthropic Messages 增量
		if($type === 'message_start') {
			$msg = (isset($ev['message']) && is_array($ev['message'])) ? $ev['message'] : array();
			if(isset($msg['usage']) && is_array($msg['usage'])) $state['usage'] = array_merge($state['usage'], $msg['usage']);
			return;
		}
		if($type === 'content_block_start') {
			$idx = isset($ev['index']) ? intval($ev['index']) : 0;
			$block = (isset($ev['content_block']) && is_array($ev['content_block'])) ? $ev['content_block'] : array();
			$bt = isset($block['type']) ? (string)$block['type'] : '';
			if($bt === 'tool_use') {
				$args = '';
				if(!empty($block['input']) && is_array($block['input'])) {
					$args = function_exists('xn_json_encode') ? xn_json_encode($block['input']) : json_encode($block['input'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
				}
				$state['tc_temp']['a'.$idx] = array(
					'id' => (string)(isset($block['id']) ? $block['id'] : ''),
					'name' => (string)(isset($block['name']) ? $block['name'] : ''),
					'arguments' => $args,
				);
			} elseif($bt === 'text' && isset($block['text']) && is_string($block['text']) && $block['text'] !== '') {
				$emit($block['text']);
			} elseif($bt === 'thinking' && isset($block['thinking']) && is_string($block['thinking'])) {
				$state['reasoning'] .= $block['thinking'];
			}
			return;
		}
		if($type === 'content_block_delta') {
			$idx = isset($ev['index']) ? intval($ev['index']) : 0;
			$d = (isset($ev['delta']) && is_array($ev['delta'])) ? $ev['delta'] : array();
			$dt = isset($d['type']) ? (string)$d['type'] : '';
			if($dt === 'thinking_delta') {
				$state['reasoning'] .= isset($d['thinking']) ? (string)$d['thinking'] : (isset($d['text']) ? (string)$d['text'] : '');
			} elseif($dt === 'input_json_delta') {
				if(isset($state['tc_temp']['a'.$idx]) && isset($d['partial_json'])) $state['tc_temp']['a'.$idx]['arguments'] .= (string)$d['partial_json'];
			} else {
				$txt = isset($d['text']) ? (string)$d['text'] : '';
				if($txt !== '') $emit($txt);
			}
			return;
		}
		if($type === 'content_block_stop') return;
		if($type === 'message_delta') {
			if(isset($ev['delta']['stop_reason']) && $ev['delta']['stop_reason'] !== '') $state['status'] = (string)$ev['delta']['stop_reason'];
			if(isset($ev['usage']) && is_array($ev['usage'])) $state['usage'] = array_merge($state['usage'], $ev['usage']);
			return;
		}
		if($type === 'message_stop') return;

		// 3) Responses API 增量事件
		if($type === 'response.output_text.delta') {
			$emit(isset($ev['delta']) ? my_ai_core_content_text($ev['delta']) : '');
			return;
		}
		if($type === 'response.reasoning_text.delta' || $type === 'response.reasoning_summary_text.delta' || $type === 'response.reasoning.delta') {
			$r = isset($ev['delta']) ? my_ai_core_content_text($ev['delta']) : '';
			if($r !== '') $state['reasoning'] .= $r;
			return;
		}
		if($type === 'response.output_text.done') {
			$txt = isset($ev['text']) ? (string)$ev['text'] : '';
			if($state['content'] === '' && $txt !== '') $state['content'] = $txt;
			return;
		}
		if($type === 'response.reasoning_text.done') {
			$txt = isset($ev['text']) ? (string)$ev['text'] : '';
			if($state['reasoning'] === '' && $txt !== '') $state['reasoning'] = $txt;
			return;
		}
		if($type === 'response.output_item.done' || $type === 'response.output_item.added') {
			$item = (isset($ev['item']) && is_array($ev['item'])) ? $ev['item'] : array();
			$it = isset($item['type']) ? (string)$item['type'] : '';
			if($type === 'response.output_item.done' && ($it === 'function_call' || $it === 'custom_tool_call' || $it === 'tool_call')) {
				$args = isset($item['arguments']) ? $item['arguments'] : (isset($item['input']) ? $item['input'] : '');
				if(is_array($args)) $args = function_exists('xn_json_encode') ? xn_json_encode($args) : json_encode($args, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
				$id = (string)(isset($item['call_id']) ? $item['call_id'] : (isset($item['id']) ? $item['id'] : ''));
				$key = 'r'.preg_replace('/[^a-zA-Z0-9_]/', '', $id);
				$state['tc_temp'][$key] = array('id'=>$id, 'name'=>(string)(isset($item['name']) ? $item['name'] : ''), 'arguments'=>(string)$args);
			} elseif($type === 'response.output_item.done' && $it === 'message') {
				$txt = isset($item['content']) ? my_ai_core_content_text($item['content']) : '';
				if($state['content'] === '' && $txt !== '') $state['content'] = $txt;
			} elseif($type === 'response.output_item.done' && $it === 'reasoning') {
				$txt = '';
				if(isset($item['summary'])) $txt = my_ai_core_content_text($item['summary']);
				if($txt === '' && isset($item['content'])) $txt = my_ai_core_content_text($item['content']);
				if($state['reasoning'] === '' && $txt !== '') $state['reasoning'] = $txt;
			}
			return;
		}
		if($type === 'response.completed' || $type === 'response.incomplete' || $type === 'response.failed') {
			$resp = (isset($ev['response']) && is_array($ev['response'])) ? $ev['response'] : array();
			if(!empty($resp['usage']) && is_array($resp['usage'])) $state['usage'] = $resp['usage'];
			if(isset($resp['status']) && $resp['status'] !== '') $state['status'] = (string)$resp['status'];
			if($type === 'response.incomplete' && $state['status'] === '') $state['status'] = 'incomplete';
			$p = my_ai_core_parse_response($resp, 'responses');
			if($state['content'] === '' && $p['content'] !== '') $state['content'] = $p['content'];
			if($state['reasoning'] === '' && $p['reasoning'] !== '') $state['reasoning'] = $p['reasoning'];
			if(!empty($p['tool_calls'])) {
				foreach($p['tool_calls'] as $tc) {
					$id = isset($tc['id']) ? (string)$tc['id'] : '';
					$key = 'r'.preg_replace('/[^a-zA-Z0-9_]/', '', $id);
					if(!isset($state['tc_temp'][$key])) {
						$state['tc_temp'][$key] = array('id'=>$id, 'name'=>(string)$tc['function']['name'], 'arguments'=>(string)$tc['function']['arguments']);
					}
				}
			}
			if($type === 'response.failed') {
				$err = isset($resp['error']) ? $resp['error'] : (isset($ev['error']) ? $ev['error'] : '');
				$em = is_array($err) ? my_ai_core_error_text(array('error'=>$err)) : (string)$err;
				$state['error'] = $em !== '' ? $em : 'AI 响应失败';
			}
			return;
		}
		if($type === 'error') {
			$err = isset($ev['error']) ? $ev['error'] : $ev;
			$em = is_array($err) ? my_ai_core_error_text(array('error'=>$err)) : (string)$err;
			$state['error'] = $em !== '' ? $em : 'AI 流式响应错误';
			return;
		}
	}

	/**
	 * 流式对话调用：逐块通过 $on_delta($text) 回调输出。
	 * 兼容 Chat Completions / Responses / Anthropic Messages 的 SSE 事件。
	 * 返回结构与 my_ai_chat 相同（content 为完整文本）。
	 */
	function my_ai_chat_stream($messages, $opts = array(), $on_delta = NULL) {
		$setting = my_ai_core_setting();
		$res = array('ok'=>FALSE, 'content'=>'', 'reasoning'=>'', 'tool_calls'=>array(), 'error'=>'', 'usage'=>array(), 'style'=>'', 'model'=>'', 'status'=>'', 'raw'=>'', 'http'=>0);
		if(empty($setting['enable'])) { $res['error'] = 'AI 核心网关未开启'; return $res; }
		$ctx = my_ai_core_context($opts);
		if($ctx['api_key'] === '') { $res['error'] = 'AI API Key 未配置，请在「AI 核心网关」中设置'; return $res; }
		if(!function_exists('curl_init')) { $res['error'] = '服务器未安装 cURL 扩展'; return $res; }
		if($ctx['endpoint'] === '') { $res['error'] = 'API 地址不能为空'; return $res; }

		$data = my_ai_core_build_request($ctx, $messages, $opts, TRUE);
		$state = array(
			'content'=>'', 'reasoning'=>'', 'tool_calls'=>array(), 'tc_temp'=>array(),
			'usage'=>array(), 'status'=>'', 'error'=>'', 'raw'=>'', 'http'=>0,
		);
		$session_id = my_ai_core_session_id($messages, $opts);
		$buffer = '';
		$scene = isset($opts['scene']) ? (string)$opts['scene'] : '';
		$t0 = microtime(TRUE);

		$ch = curl_init($ctx['endpoint']);
		$payload = function_exists('xn_json_encode') ? xn_json_encode($data) : json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
		curl_setopt_array($ch, array(
			CURLOPT_CUSTOMREQUEST  => 'POST',
			CURLOPT_POSTFIELDS     => $payload,
			CURLOPT_HTTPHEADER     => my_ai_core_headers($ctx['api_key'], $ctx['style'], $ctx['endpoint'], $session_id),
			CURLOPT_TIMEOUT        => max(5, intval($ctx['timeout'])),
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_SSL_VERIFYPEER => TRUE,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_FOLLOWLOCATION => FALSE,
			CURLOPT_WRITEFUNCTION  => function($ch, $chunk) use (&$buffer, &$state, $ctx, $on_delta) {
				if(strlen($state['raw']) < 4000) $state['raw'] .= substr($chunk, 0, 4000 - strlen($state['raw']));
				$buffer .= $chunk;
				while(($pos = strpos($buffer, "\n")) !== FALSE) {
					$line = rtrim(substr($buffer, 0, $pos), "\r");
					$buffer = substr($buffer, $pos + 1);
					$line = ltrim($line);
					if($line === '' || $line[0] === ':') continue;
					if(strncasecmp($line, 'event:', 6) === 0) continue;
					if(strncasecmp($line, 'data:', 5) !== 0) continue;
					$payload = ltrim(substr($line, 5));
					if($payload === '' || $payload === '[DONE]') continue;
					$ev = json_decode($payload, TRUE);
					if(!is_array($ev)) continue;
					my_ai_core_stream_event($state, $ev, $ctx['style'], $on_delta);
				}
				return strlen($chunk);
			},
		));
		curl_exec($ch);
		$errno = curl_errno($ch);
		$errstr = curl_error($ch);
		$http = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
		PHP_VERSION_ID < 80000 AND curl_close($ch);
		$duration_ms = intval((microtime(TRUE) - $t0) * 1000);

		$res['http'] = $http;
		$res['style'] = $ctx['style'];
		$res['model'] = $ctx['model'];
		$res['raw'] = $state['raw'];

		if($errno) {
			$res['error'] = '网络错误：'.$errstr;
			my_ai_core_usage_add(array('kind'=>'chat','model'=>$ctx['model'],'scene'=>$scene,'status'=>0,'http'=>$http,'duration_ms'=>$duration_ms,'error'=>$res['error']));
			return $res;
		}
		if($http < 200 || $http >= 300) {
			$j = json_decode(trim($state['raw']), TRUE);
			$msg = $state['error'] !== '' ? $state['error'] : my_ai_core_error_text(is_array($j) ? $j : NULL, $state['raw'], $http);
			$res['error'] = '请求失败（HTTP '.$http.'）'.($msg !== '' ? '：'.mb_substr($msg, 0, 160) : '');
			my_ai_core_usage_add(array('kind'=>'chat','model'=>$ctx['model'],'scene'=>$scene,'out_len'=>mb_strlen($state['content']),'status'=>0,'http'=>$http,'duration_ms'=>$duration_ms,'error'=>$res['error']));
			return $res;
		}

		$tool_calls = array();
		foreach((array)$state['tc_temp'] as $tc) {
			$nm = isset($tc['name']) ? (string)$tc['name'] : '';
			$id = isset($tc['id']) ? (string)$tc['id'] : '';
			if($nm === '' && $id === '') continue;
			$tool_calls[] = array('id'=>$id, 'type'=>'function', 'function'=>array(
				'name'=>$nm,
				'arguments'=>(string)(isset($tc['arguments']) ? $tc['arguments'] : ''),
			));
		}
		$res['content'] = $state['content'];
		$res['reasoning'] = $state['reasoning'];
		$res['tool_calls'] = $tool_calls;
		$res['usage'] = $state['usage'];
		$res['status'] = $state['status'];
		$res['ok'] = ($res['content'] !== '' || !empty($tool_calls));
		if(!$res['ok']) {
			if($state['error'] !== '') $res['error'] = $state['error'];
			elseif(my_ai_core_status_incomplete($res['status'])) $res['error'] = 'AI 输出被截断（token 不足），请调大「最大输出 token」或在网关中关闭思考模式';
			else $res['error'] = 'AI 未返回内容';
		}
		$d = my_ai_core_usage_detail(array('usage'=>$state['usage']), $ctx['style']);
		my_ai_core_usage_add(array(
			'kind'=>'chat', 'model'=>$ctx['model'], 'scene'=>$scene,
			'tokens_in'=>$d['in'], 'tokens_out'=>$d['out'], 'tokens_cached'=>$d['cached'], 'tokens_reasoning'=>$d['reasoning'],
			'out_len'=>mb_strlen($res['content']), 'status'=>($res['ok'] ? 1 : 0),
			'http'=>$http, 'duration_ms'=>$duration_ms, 'error'=>$res['error'],
		));
		return $res;
	}

	// 连通性自检（后台使用）
	function my_ai_core_ping($opts = array()) {
		$o = $opts;
		$o['max_tokens'] = isset($o['max_tokens']) ? intval($o['max_tokens']) : 256;
		$o['thinking'] = 'disabled';
		$o['reasoning_effort'] = 'none';
		if(!isset($o['scene'])) $o['scene'] = 'ping';
		return my_ai_chat(array(array('role'=>'user', 'content'=>'回复两个字：正常')), $o);
	}

	/* ============================================================
	 * 模型列表拉取（第三方服务商模型适配）
	 * ============================================================ */

	function my_ai_core_models_urls($api_url, $style = 'chat') {
		$api_url = trim((string)$api_url);
		$urls = array();
		if($api_url === '') return $urls;
		$host = strtolower((string)parse_url($api_url, PHP_URL_HOST));
		$path = (string)parse_url($api_url, PHP_URL_PATH);
		$pl = strtolower($path);
		if(strpos($host, 'opencode.ai') !== FALSE) {
			if(strpos($pl, '/inference/go/') !== FALSE) $urls[] = 'https://opencode.ai/inference/go/v1/models';
			elseif(strpos($pl, '/inference/') !== FALSE) $urls[] = 'https://opencode.ai/inference/v1/models';
			elseif(strpos($pl, '/zen/go/') !== FALSE) { $urls[] = 'https://opencode.ai/zen/v1/models'; $urls[] = 'https://opencode.ai/zen/go/v1/models'; }
			else $urls[] = 'https://opencode.ai/zen/v1/models';
		}
		if(strpos($host, 'api.deepseek.com') !== FALSE) {
			$urls[] = 'https://api.deepseek.com/models';
			$urls[] = 'https://api.deepseek.com/v1/models';
		}
		$base = my_ai_core_base_url($api_url);
		$base_path = strtolower((string)parse_url($base, PHP_URL_PATH));
		if($style === 'anthropic') {
			if(preg_match('#/v1$#i', $base_path)) $urls[] = $base.'/models';
			else $urls[] = $base.'/v1/models';
		} else {
			$urls[] = $base.'/models';
			if(!preg_match('#/v\d+$#i', $base_path)) $urls[] = $base.'/v1/models';
		}
		$out = array();
		foreach($urls as $u) { if($u !== '' && !in_array($u, $out, TRUE)) $out[] = $u; }
		return $out;
	}

	function my_ai_core_parse_models($json) {
		$models = array();
		$push = function($id) use (&$models) {
			$id = trim((string)$id);
			if($id !== '') $models[$id] = TRUE;
		};
		$lists = array();
		if(is_array($json)) {
			if(isset($json['data']) && is_array($json['data'])) $lists[] = $json['data'];
			if(isset($json['models']) && is_array($json['models'])) $lists[] = $json['models'];
			$keys = array_keys($json);
			if($keys && $keys === range(0, count($json) - 1)) $lists[] = $json;
		}
		foreach($lists as $list) {
			foreach($list as $it) {
				if(is_string($it)) { $push($it); continue; }
				if(!is_array($it)) continue;
				if(isset($it['id'])) $push($it['id']);
				elseif(isset($it['model'])) $push($it['model']);
				elseif(isset($it['slug'])) $push($it['slug']);
				elseif(isset($it['name'])) $push($it['name']);
			}
		}
		$out = array_keys($models);
		sort($out, SORT_NATURAL | SORT_FLAG_CASE);
		if(count($out) > 500) $out = array_slice($out, 0, 500);
		return array_map('strval', $out);
	}

	function my_ai_core_fetch_models($opts = array()) {
		$setting = my_ai_core_setting();
		$api_key = !empty($opts['api_key']) ? (string)$opts['api_key'] : (string)$setting['api_key'];
		$api_key = str_replace(array("\r", "\n"), '', $api_key);
		if($api_key === '') return array('ok'=>FALSE, 'models'=>array(), 'error'=>'请先填写并保存 API Key', 'url'=>'');
		$api_url = !empty($opts['api_url']) ? (string)$opts['api_url'] : (string)$setting['api_url'];
		$style_raw = isset($opts['api_style']) ? $opts['api_style'] : (isset($setting['api_style']) ? $setting['api_style'] : 'auto');
		$style = my_ai_core_style($api_url, $style_raw, isset($setting['model']) ? $setting['model'] : '');
		$cands = my_ai_core_models_urls($api_url, $style);
		if(!$cands) return array('ok'=>FALSE, 'models'=>array(), 'error'=>'API 地址为空', 'url'=>'');
		$cache_key = 'my_ai_mdl_'.substr(md5(implode('|', $cands)), 0, 16);
		if(empty($opts['refresh']) && function_exists('kv_get')) {
			$c = kv_get($cache_key);
			if(is_array($c) && !empty($c['models']) && isset($c['t']) && (time() - intval($c['t'])) < 3600) {
				return array('ok'=>TRUE, 'models'=>$c['models'], 'error'=>'', 'url'=>isset($c['url']) ? $c['url'] : '', 'cached'=>TRUE);
			}
		}
		if(!function_exists('curl_init')) return array('ok'=>FALSE, 'models'=>array(), 'error'=>'服务器未安装 cURL 扩展', 'url'=>'');
		$last_err = '';
		foreach($cands as $u) {
			$ch = curl_init($u);
			curl_setopt_array($ch, array(
				CURLOPT_RETURNTRANSFER => TRUE,
				CURLOPT_HTTPHEADER     => my_ai_core_headers($api_key, $style, $u),
				CURLOPT_TIMEOUT        => 15,
				CURLOPT_CONNECTTIMEOUT => 8,
				CURLOPT_SSL_VERIFYPEER => TRUE,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_FOLLOWLOCATION => FALSE,
			));
			$body = curl_exec($ch);
			$errno = curl_errno($ch);
			$errstr = curl_error($ch);
			$http = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
			PHP_VERSION_ID < 80000 AND curl_close($ch);
			if($errno) { $last_err = '网络错误：'.$errstr; continue; }
			$json = json_decode((string)$body, TRUE);
			if($http < 200 || $http >= 300) {
				$last_err = my_ai_core_error_text(is_array($json) ? $json : NULL, (string)$body, $http);
				continue;
			}
			$models = my_ai_core_parse_models($json);
			if(!$models) { $last_err = '模型列表为空'; continue; }
			if(function_exists('kv_set')) kv_set($cache_key, array('t'=>time(), 'models'=>$models, 'url'=>$u));
			return array('ok'=>TRUE, 'models'=>$models, 'error'=>'', 'url'=>$u, 'cached'=>FALSE);
		}
		return array('ok'=>FALSE, 'models'=>array(), 'error'=>($last_err !== '' ? $last_err : '无法获取模型列表'), 'url'=>'');
	}
}
