#!/usr/bin/env bash
#
# 安装 rclone（用于备份异地同步）。产物：tools/bin/rclone（已加入 .gitignore）。
# 安装后配置远端：  tools/bin/rclone config
# 启用异地备份：    在 crontab 中为 backup.sh 设置 BACKUP_REMOTE=远端名:路径
#
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)/bin"
mkdir -p "$DIR"
if [ -x "$DIR/rclone" ]; then
	echo -n "已安装: "; "$DIR/rclone" version | head -1
	exit 0
fi

if ! command -v unzip >/dev/null 2>&1; then
	echo "缺少 unzip，请先安装（apt-get install -y unzip）"; exit 1
fi

TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
echo "下载 rclone ..."
curl -fsSL "https://downloads.rclone.org/rclone-current-linux-amd64.zip" -o "$TMP/rclone.zip"
unzip -q "$TMP/rclone.zip" -d "$TMP"
cp "$TMP"/rclone-*/rclone "$DIR/rclone"
chmod +x "$DIR/rclone"
echo -n "已安装: "; "$DIR/rclone" version | head -1
echo "下一步：$_DIR/../tools/bin/rclone config 配置远端，并设置 BACKUP_REMOTE"
