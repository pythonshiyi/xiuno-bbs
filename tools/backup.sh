#!/usr/bin/env bash
#
# Xiuno BBS 自动备份
#   - MySQL：mysqldump（--single-transaction，含 routines/triggers/events）
#   - 站点：tar（排除 tmp/log/.git，含代码 + conf + upload）
#   - 保留策略：每日 7 份，每周（周日）另存 4 份
#   - 完整性：gzip -t 校验
#   - 可选异地：设置 BACKUP_REMOTE（rclone 远端名:路径）后自动异地同步
#
# 由 root 通过 cron 运行。数据库凭据默认在 $BACKUP_DIR/.my.cnf（600），可用 MYCNF 覆盖。
# 恢复：见 tools/restore.sh
#
set -uo pipefail

APP="${APP_PATH:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
DEST="${BACKUP_DIR:-$APP/../backup/$(basename "$APP")}"
MYCNF="${MYCNF:-$DEST/.my.cnf}"
DB="${DB_NAME:-xiuno4}"
KEEP_DAILY="${KEEP_DAILY:-7}"
KEEP_WEEKLY="${KEEP_WEEKLY:-4}"
TS="$(date +%Y%m%d_%H%M%S)"
DOW="$(date +%u)"            # 1..7，7=周日
LOG="$DEST/log/backup_$(date +%Y%m).log"

mkdir -p "$DEST/db" "$DEST/site" "$DEST/db/weekly" "$DEST/site/weekly" "$DEST/log"
chmod 700 "$DEST"

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG"; }
fail=0

# ---------- 1. 数据库 ----------
DBFILE="$DEST/db/${DB}_${TS}.sql.gz"
log "MySQL dump: $DB -> $DBFILE"
if mysqldump --defaults-extra-file="$MYCNF" \
	--single-transaction --quick --routines --triggers --events --no-tablespaces \
	--default-character-set=utf8mb4 --hex-blob "$DB" 2>>"$LOG" | gzip -c > "$DBFILE"; then
	if gzip -t "$DBFILE" 2>>"$LOG"; then
		chmod 600 "$DBFILE"
		log "  DB OK ($(du -h "$DBFILE" | cut -f1))"
	else
		log "  ERROR: DB dump gzip 校验失败"; fail=1
	fi
else
	log "  ERROR: mysqldump 失败"; fail=1
fi

# ---------- 2. 站点文件 ----------
SITEFILE="$DEST/site/site_${TS}.tar.gz"
log "Site tar: -> $SITEFILE"
if APPBASE="$(basename "$APP")"
tar czf "$SITEFILE" -C "$(dirname "$APP")" \
	--exclude="$APPBASE/tmp" \
	--exclude="$APPBASE/log" \
	--exclude="$APPBASE/.git" \
	--exclude="$APPBASE/.user.ini" \
	"$APPBASE" 2>>"$LOG"; then
	if gzip -t "$SITEFILE" 2>>"$LOG"; then
		chmod 600 "$SITEFILE"
		log "  Site OK ($(du -h "$SITEFILE" | cut -f1))"
	else
		log "  ERROR: 站点包 gzip 校验失败"; fail=1
	fi
else
	log "  ERROR: tar 打包失败"; fail=1
fi

# ---------- 3. 周日另存周备份 ----------
if [ "$DOW" = "7" ]; then
	cp -f "$DBFILE" "$DEST/db/weekly/" 2>/dev/null && log "weekly: DB copied"
	cp -f "$SITEFILE" "$DEST/site/weekly/" 2>/dev/null && log "weekly: Site copied"
fi

# ---------- 4. 保留策略 ----------
prune() {
	local dir="$1" keep="$2"
	# 按时间倒序删除多余文件
	ls -1t "$dir"/*.gz 2>/dev/null | tail -n "+$((keep + 1))" | while read -r f; do
		rm -f "$f" && log "prune: $(basename "$f")"
	done
}
prune "$DEST/db" "$KEEP_DAILY"
prune "$DEST/site" "$KEEP_DAILY"
prune "$DEST/db/weekly" "$KEEP_WEEKLY"
prune "$DEST/site/weekly" "$KEEP_WEEKLY"

# ---------- 5. 可选异地同步 ----------
if [ -n "${BACKUP_REMOTE:-}" ]; then
	if command -v rclone >/dev/null 2>&1; then
		log "offsite: rclone sync -> $BACKUP_REMOTE"
		rclone copy "$DEST/db" "$BACKUP_REMOTE/db" 2>>"$LOG" && \
		rclone copy "$DEST/site" "$BACKUP_REMOTE/site" 2>>"$LOG" && \
		log "  offsite OK" || { log "  ERROR: offsite 失败"; fail=1; }
	else
		log "offsite: 跳过（未安装 rclone）"
	fi
fi

# ---------- 6. 清理旧日志（保留 6 个月）----------
find "$DEST/log" -type f -name 'backup_*.log' -mtime +180 -delete 2>/dev/null

if [ "$fail" -eq 0 ]; then
	log "BACKUP SUCCESS"
else
	log "BACKUP FAILED"
fi
exit "$fail"
