/* Resonance · TinyMCE 8.9.x 配置（适配共鸣主题）
 * - 内核 8.x：需 license_key='gpl'
 * - 仅启用内置插件；外壳配色由 css/editor-theme.css 用主题令牌驱动
 * - 自定义图片上传插件 xiunoimgup + 粘贴/拖拽上传
 */
(function () {
	'use strict';

	function isDark() {
		return document.documentElement.getAttribute('data-theme') === 'dark';
	}

	// 粘贴 / 拖拽图片上传
	function uploadHandler(blobInfo, progress) {
		return new Promise(function (resolve, reject) {
			var toast = (window.XnMd && window.XnMd.toast) ? window.XnMd.toast : function (t, m) { if (t === 'error') alert(m); };
			xn.upload_file(blobInfo.blob(), xn.url('attach-create'), { is_image: 1 }, function (code, json) {
				if (code == 0 && json && json.url) {
					resolve(json.url);
				} else {
					toast('error', '图片上传失败：' + ((json && json.message) || json || '未知错误'));
					reject({ message: String(json) });
				}
			}, function (percent) { if (progress) progress(percent); });
		});
	}

	var extToolbar = (typeof t_external_toolbar !== 'undefined' && t_external_toolbar.length) ? ' | ' + t_external_toolbar.join(' ') : '';
	var extPlugins = (typeof t_external_plugins !== 'undefined') ? t_external_plugins : {};
	var narrow = !!(window.matchMedia && window.matchMedia('(max-width:768px)').matches);

	var toolbarFull = 'undo redo | blocks fontsize | bold italic underline strikethrough | forecolor | ' +
		'alignleft aligncenter alignright | bullist numlist outdent indent | ' +
		'blockquote codesample | link xiunoimgup image media table | charmap hr | removeformat | ' +
		'searchreplace code fullscreen | mdmode' + extToolbar;
	var toolbarNarrow = 'undo redo | blocks | bold italic | forecolor | bullist numlist | ' +
		'blockquote | link xiunoimgup image | removeformat | code fullscreen | mdmode' + extToolbar;

	tinymce.init({
		selector: 'textarea#message',
		license_key: 'gpl',
		skin: isDark() ? 'oxide-dark' : 'oxide',
		content_css: ['plugin/xn_tinymce/tinymce/style.css?v=' + (window.XN_TINYMCE_VER || '3')],
		language_url: 'plugin/xn_tinymce/tinymce/langs/zh-CN.js',
		language: 'zh-CN',

		menubar: false,
		statusbar: true,
		resize: true,
		branding: false,
		promotion: false,
		toolbar_mode: 'sliding',
		toolbar_sticky: true,
		min_height: 380,
		max_height: 900,
		draggable_modal: true,

		image_uploadtab: false,
		images_file_types: 'jpeg,jpg,png,gif,bmp,webp',
		paste_data_images: true,
		images_upload_handler: uploadHandler,

		plugins: 'advlist autolink autoresize charmap code codesample fullscreen image link lists media quickbars searchreplace table wordcount xiunoimgup',

		// 代码块高亮复用本站 Prism（post_js.htm 已本地加载），避免 codesample 从 CDN 拉取
		codesample_global_prismjs: true,
		codesample_languages: [
			{ text: 'PHP', value: 'php' },
			{ text: 'JavaScript', value: 'javascript' },
			{ text: 'HTML/XML', value: 'markup' },
			{ text: 'CSS', value: 'css' },
			{ text: 'Python', value: 'python' },
			{ text: 'Java', value: 'java' },
			{ text: 'C', value: 'c' },
			{ text: 'SQL', value: 'sql' },
			{ text: 'JSON', value: 'json' },
			{ text: 'Bash', value: 'bash' }
		],

		toolbar: narrow ? toolbarNarrow : toolbarFull,

		block_formats: '正文=p; 标题1=h1; 标题2=h2; 标题3=h3; 标题4=h4; 引用=blockquote; 代码块=pre',
		fontsize_formats: '12px 14px 16px 18px 20px 24px 30px 36px',
		font_family_formats: '系统默认=-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;' +
			'苹方黑体=PingFang SC,"Microsoft YaHei",sans-serif;黑体=SimHei,sans-serif;宋体=SimSun,serif;' +
			'等宽=ui-monospace,SFMono-Regular,Consolas,"Liberation Mono",monospace',

		quickbars_selection_toolbar: 'bold italic underline | link | h2 h3 blockquote',
		quickbars_insert_toolbar: false,
		media_live_embeds: true,
		indentation: '2em',
		extended_valid_elements: 'span[style|class],b,i,mark[class|style],del[class|style],s,ins,sup,sub,dl,dt,dd,abbr',
		external_plugins: extPlugins,

		setup: function (editor) {
			if (editor.ui && editor.ui.registry) {
				editor.ui.registry.addButton('mdmode', {
					icon: 'sourcecode',
					tooltip: 'Markdown 模式',
					onAction: function () { window.XnMd && window.XnMd.setMode('md'); }
				});
			}
			// 初始化后同步内容区主题
			editor.on('init', function () {
				if (window.XnMd && window.XnMd.syncEditorTheme) window.XnMd.syncEditorTheme();
			});
		}
	});
})();
