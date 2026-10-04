#!/usr/bin/env bash
#
# AIHI.TOP CI —— 依赖校验 + 安全审计 + PHP 语法检查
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
	-print0)

if [ "$fail" -ne 0 ]; then
	echo "PHP 语法检查未通过"
	exit 1
fi

echo "ALL CHECKS PASSED"
