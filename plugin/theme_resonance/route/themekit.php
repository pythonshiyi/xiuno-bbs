<?php
!defined('DEBUG') AND exit('Forbidden.');

// Resonance —— 组件总览（设计系统 Kitchen Sink），纯静态展示，无数据依赖
$setting = theme_resonance_setting();
$css = theme_resonance_asset_url('plugin/theme_resonance/view/css/resonance.css');
$js  = theme_resonance_asset_url('plugin/theme_resonance/view/js/resonance.js');
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="zh-cn" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Resonance · 组件总览</title>
<link rel="stylesheet" href="<?php echo xn_asset('view/css/bootstrap.min.css');?>">
<link rel="stylesheet" href="<?php echo xn_asset('view/css/bootstrap-bbs.min.css');?>">
<link rel="stylesheet" href="<?php echo $h($css); ?>">
<style>body{padding:24px 0}.kit-sec{margin:0 0 30px}.kit-sec>h2{font-size:1rem;font-weight:800;color:var(--text-strong);border-bottom:2px solid var(--accent-primary);padding-bottom:8px;margin-bottom:16px}.kit-row{display:flex;flex-wrap:wrap;gap:12px;align-items:center}</style>
</head>
<body>
<div class="container">
	<h1 style="font-weight:900;letter-spacing:-.02em">Resonance · 棱镜 <small class="text-muted" style="font-size:.8rem">组件总览 v<?php echo theme_resonance_version(); ?></small></h1>

	<section class="kit-sec">
		<h2>色彩令牌</h2>
		<div class="kit-row">
			<span class="badge text-bg-primary">Primary</span>
			<span class="badge text-bg-secondary">Secondary</span>
			<span class="badge text-bg-success">Success</span>
			<span class="badge text-bg-danger">Danger</span>
		</div>
	</section>

	<section class="kit-sec">
		<h2>按钮</h2>
		<div class="kit-row">
			<button class="btn btn-primary">主要按钮</button>
			<button class="btn btn-secondary">次要按钮</button>
			<button class="btn btn-outline-secondary">描边按钮</button>
			<a class="btn btn-link">链接按钮</a>
		</div>
	</section>

	<section class="kit-sec">
		<h2>提示 / 徽标</h2>
		<div class="alert alert-info">信息提示</div>
		<div class="alert alert-success">成功提示</div>
		<div class="alert alert-warning">警告提示</div>
		<div class="alert alert-danger">错误提示</div>
	</section>

	<section class="kit-sec">
		<h2>表单</h2>
		<input class="form-control mb-2" placeholder="文本输入">
		<select class="form-control custom-select mb-2"><option>下拉选择</option></select>
		<textarea class="form-control" rows="2" placeholder="多行文本"></textarea>
	</section>

	<section class="kit-sec">
		<h2>卡片 / 侧栏组件</h2>
		<div class="row">
			<div class="col-md-6">
				<div class="side-card mb-3">
					<div class="side-head"><i class="icon-home"></i><span class="side-head-title">侧栏卡片</span><a class="side-head-more" href="#">更多 ›</a></div>
					<div class="side-card-body"><div class="side-brief">这是侧栏卡片的示例内容，用于展示设计系统的排版与层级。</div></div>
					<div class="side-stats cols-3">
						<div class="side-stat"><span class="side-stat-num">128</span><span class="side-stat-label">主题</span></div>
						<div class="side-stat"><span class="side-stat-num is-accent">9</span><span class="side-stat-label">在线</span></div>
						<div class="side-stat"><span class="side-stat-num">42</span><span class="side-stat-label">用户</span></div>
					</div>
				</div>
				<a class="side-cta" href="#" role="button">
					<span class="side-cta-icon"><i class="icon icon-pencil"></i></span>
					<span class="side-cta-body"><span class="side-cta-title">创作卡片</span><span class="side-cta-sub">分享你的想法与作品</span></span>
					<i class="icon icon-angle-right side-cta-arrow"></i>
				</a>
			</div>
			<div class="col-md-6">
				<div class="card-threadlist" data-view="cards">
					<div class="card-header"><span class="side-head-title">卡片视图</span><div class="thread-view"><button class="thread-view-btn is-active"><i class="icon-th-large"></i><span>卡片</span></button></div></div>
					<div class="card-body">
						<ul class="list-unstyled threadlist mb-0" style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
							<li class="media thread" data-tid="101"><main class="media-body" style="padding:14px"><div class="subject"><a href="#">示例主题标题一</a></div><div class="d-flex justify-content-between small"><span class="text-muted">作者</span><span class="text-muted">回复 12</span></div></main></li>
							<li class="media thread" data-tid="205"><main class="media-body" style="padding:14px"><div class="subject"><a href="#">示例主题标题二</a></div><div class="d-flex justify-content-between small"><span class="text-muted">作者</span><span class="text-muted">回复 3</span></div></main></li>
						</ul>
					</div>
				</div>
			</div>
		</div>
	</section>

	<section class="kit-sec">
		<h2>分页 / 表格</h2>
		<nav><ul class="pagination"><li class="page-item"><a class="page-link" href="#">‹</a></li><li class="page-item active"><a class="page-link" href="#">1</a></li><li class="page-item"><a class="page-link" href="#">2</a></li><li class="page-item"><a class="page-link" href="#">›</a></li></ul></nav>
		<table class="table table-striped"><thead><tr><th>列 A</th><th>列 B</th></tr></thead><tbody><tr><td>数据</td><td>数据</td></tr></tbody></table>
	</section>

	<p class="text-muted small">这是 Resonance 设计系统的组件总览页，供插件作者与 QA 参考。返回 <a href="./">首页</a>。</p>
</div>
<script>window.RESONANCE = { viewModes: true, defaultView: 'cards', v6: true, covers: true };</script>
<script src="<?php echo $h($js); ?>" defer></script>
</body>
</html>
<?php exit;
