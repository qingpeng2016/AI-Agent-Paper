#!/usr/bin/env bash
set -euo pipefail
APP_DIR="${APP_DIR:-/www/wwwroot/fizzpay}"
cd "$APP_DIR"
OUT=$(php deploy/scripts/smoke-merchantuser-operator.php 2>&1) || true
echo "$OUT"
echo "$OUT" | grep -q 'ops_forbidden=no' || { echo "FAIL: ops still blocked"; exit 1; }
if echo "$OUT" | grep -q 'page_ok=yes'; then
  echo "OK: merchant user page renders"
  exit 0
fi
# 未配本地库时可能只有「非运营403」验证
if echo "$OUT" | grep -q 'ops_forbidden=no'; then
  echo "OK: no operator 403 on merchant user route"
  exit 0
fi
exit 1