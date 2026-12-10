#!/usr/bin/env bash
# 为市场汇率同步注册每 10 分钟一次的 cron（幂等）
set -euo pipefail

MALL_PHP_ROOT="${1:?用法: setup-market-rate-cron.sh <MALL_PHP_ROOT> <PHP_BIN> <DB_DATABASE>}"
PHP_BIN="${2:?}"
DB_DATABASE="${3:?}"

LOG_DIR="${MALL_PHP_ROOT}/runtime/fizzpay"
mkdir -p "$LOG_DIR"
MARKER="# fizzpay-market-rates-sync"
CRON_LINE="*/10 * * * * cd ${MALL_PHP_ROOT} && ${PHP_BIN} app/fizzpay/database/sync-market-rates.php ${DB_DATABASE} >> ${LOG_DIR}/market-rates.log 2>&1 ${MARKER}"

TMP=$(mktemp)
crontab -l 2>/dev/null | grep -v 'fizzpay-market-rates-sync' | grep -v 'sync-market-rates.php' >"$TMP" || true
echo "$CRON_LINE" >>"$TMP"
crontab "$TMP"
rm -f "$TMP"
echo ">>> 已注册 market-rates cron（每 10 分钟）"