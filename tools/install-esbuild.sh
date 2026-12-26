#!/usr/bin/env bash
#
# 安装 esbuild（单文件二进制，免 npm）。默认版本 0.28.2，可用 ESBUILD_VERSION 覆盖。
# 产物：tools/bin/esbuild（已加入 .gitignore，不入库）。
#
set -euo pipefail
VER="${ESBUILD_VERSION:-0.28.2}"
ARCH="$(uname -m)"
case "$ARCH" in
	x86_64|amd64) PKG="linux-x64" ;;
	aarch64|arm64) PKG="linux-arm64" ;;
	*) echo "不支持的架构: $ARCH"; exit 1 ;;
esac

DIR="$(cd "$(dirname "$0")" && pwd)/bin"
mkdir -p "$DIR"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT

URL="https://registry.npmjs.org/@esbuild/${PKG}/-/${PKG}-${VER}.tgz"
echo "下载 esbuild $VER ($PKG) ..."
curl -fsSL "$URL" -o "$TMP/e.tgz"
tar xzf "$TMP/e.tgz" -C "$TMP"
cp "$TMP/package/bin/esbuild" "$DIR/esbuild"
chmod +x "$DIR/esbuild"
echo -n "已安装: "
"$DIR/esbuild" --version
