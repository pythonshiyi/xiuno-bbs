#!/usr/bin/env bash
#
# Xiuno BBS 恢复工具
#   tools/restore.sh db   /path/to/backup/db/xiuno4_YYYYmmdd_HHMMSS.sql.gz
#   tools/restore.sh site /path/to/backup/site/site_YYYYmmdd_HHMMSS.tar.gz
#
# 注意：恢复会覆盖现有数据库/站点文件，操作前请再次确认。
#
set -euo pipefail
APP="${APP_PATH:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
MYCNF="${MYCNF:-$APP/../backup/$(basename "$APP")/.my.cnf}"
DB="${DB_NAME:-xiuno4}"

type="${1:-}"; file="${2:-}"
if [ -z "$type" ] || [ -z "$file" ] || [ ! -f "$file" ]; then
	echo "用法: $0 <db|site> <archive>"; exit 1
fi
gzip -t "$file"

case "$type" in
	db)
		echo "即将把 [$file] 导入数据库 [$DB]（现有数据将被覆盖）。"
		read -r -p "输入 yes 继续: " ans
		[ "$ans" = "yes" ] || { echo "已取消"; exit 1; }
		gunzip -c "$file" | mysql --defaults-extra-file="$MYCNF" "$DB"
		echo "数据库恢复完成"
		;;
	site)
		echo "即将把 [$file] 解压覆盖到 [$(dirname "$APP")]（含代码与 conf）。"
		read -r -p "输入 yes 继续: " ans
		[ "$ans" = "yes" ] || { echo "已取消"; exit 1; }
		tar xzf "$file" -C "$(dirname "$APP")"
		chown -R www:www "$APP" 2>/dev/null || true
		echo "站点文件恢复完成（请清理 tmp/ 并 chown www:www）"
		;;
	*)
		echo "用法: $0 <db|site> <archive>"; exit 1;;
esac
