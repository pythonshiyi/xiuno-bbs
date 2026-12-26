#!/usr/bin/env bash
#
# Xiuno BBS CI —— 依赖校验 + 安全审计 + PHP 语法检查
# 本地运行：  bash tools/ci.sh
# CI 环境：   见 .github/workflows/ci.yml
#
set -euo pipefail
cd "$(dirname "$0")/.."

echo "== composer validate =="
composer validate --strict --no-check-publish

echo "== composer audit（已知漏洞）=="
composer audit --no-interaction

echo "== php -l（全站源码语法检查）=="
fail=0
while IFS= read -r -d '' f; do
	if ! php -l "$f" >/dev/null 2>&1; then
		echo "LINT FAIL: $f"
		php -l "$f" 2>&1 | head -3
		fail=1
	fi
done < <(find . -type f -name '*.php' \
	-not -path './vendor/*' \
	-not -path './tmp/*' \
	-not -path './log/*' \
	-not -path './upload/*' \
	-not -path './plugin/xn_tinymce/tinymce/*' \
	-not -path './conf/conf.php' \
	-not -path './conf/smtp.conf.php' \
	-print0)

if [ "$fail" -ne 0 ]; then
	echo "PHP 语法检查未通过"
	exit 1
fi

if [ -x vendor/bin/phpstan ]; then
	echo "== phpstan（静态分析，level 0）=="
	# 用独立临时目录，避免多用户共享 /tmp/phpstan 的属主冲突
	PHPSTAN_TMP="$(mktemp -d)"
	TMPDIR="$PHPSTAN_TMP" php vendor/bin/phpstan analyse --no-progress --configuration=phpstan.neon --memory-limit=512M
	rm -rf "$PHPSTAN_TMP"
else
	echo "== phpstan 跳过（未安装，composer install 后可用）=="
fi

echo "ALL CHECKS PASSED"
