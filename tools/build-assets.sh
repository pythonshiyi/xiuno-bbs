#!/usr/bin/env bash
#
# 前端资源构建：用 esbuild 从源码生成 .min 产物。
# 前置：bash tools/install-esbuild.sh（或系统已装 esbuild / npx）。
#
set -euo pipefail
cd "$(dirname "$0")/.."

if [ -x tools/bin/esbuild ]; then
	ESB="tools/bin/esbuild"
elif command -v esbuild >/dev/null 2>&1; then
	ESB="esbuild"
else
	echo "未找到 esbuild，请先运行: bash tools/install-esbuild.sh"
	exit 1
fi

echo "==> 使用 $($ESB --version) 构建"

echo "== JS =="
"$ESB" view/js/xiuno.js           --minify --charset=utf8 --outfile=view/js/xiuno.min.js
"$ESB" view/js/bootstrap-plugin.js --minify --charset=utf8 --outfile=view/js/bootstrap-plugin.min.js

echo "== CSS =="
"$ESB" view/css/bootstrap-bbs.css --minify --charset=utf8 --outfile=view/css/bootstrap-bbs.min.css

# 主题（Resonance）使用自带的构建器（分层 CSS/JS + 内容哈希 assets.json）
if [ -f plugin/theme_resonance/build.php ]; then
	echo "== Theme (Resonance) =="
	php plugin/theme_resonance/build.php
fi

# 以 root 运行时还原属主为 www，避免 PHP-FPM 后续无法覆盖
if [ "$(id -u)" = "0" ]; then
	chown www:www view/js/xiuno.min.js view/js/bootstrap-plugin.min.js view/css/bootstrap-bbs.min.css 2>/dev/null || true
	[ -d plugin/theme_resonance/view ] && chown -R www:www plugin/theme_resonance/view 2>/dev/null || true
fi

echo "构建完成"
