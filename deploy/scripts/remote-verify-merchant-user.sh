#!/usr/bin/env bash
set -euo pipefail
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST http://127.0.0.1:8886/v1/merchant_users/batch \
  -H 'Content-Type: application/json' -d '{"users":[{"merchantUserId":"smoke"}]}')
echo "batch_local_http=${code}"
if [[ "$code" == "404" ]]; then
  echo "ERROR: Go 未注册 merchant_users/batch（需重新 deploy-go 且 DEPLOY_RSYNC_BEFORE_GO=1）" >&2
  exit 1
fi
ss -lntp 2>/dev/null | grep ':8886' || true
strings /www/wwwroot/fizzpay/bin/fizzpay 2>/dev/null | grep -m1 'merchant_users/batch' && echo "binary_has_merchant_users=1" || echo "binary_has_merchant_users=0"