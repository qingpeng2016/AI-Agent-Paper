#!/usr/bin/env bash
# 本地一键：数据库迁移（服务器由 PHP deploy install）+ Go/PHP 部署 + 远端冒烟
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

echo ">>> local install.php"
php front/web-pc/app/fizzpay/database/install.php fizzpay

echo ">>> go unit tests (merchant user / payer)"
go test -timeout 120s -count=1 ./application/openapi/service/ -run 'TestParseMerchantUser|TestMerchantUser|TestValidatePayer'

export DEPLOY_RSYNC_BEFORE_GO=1
cd deploy
chmod +x verify-remote.sh
echo ">>> PHP deploy"
./deploy-php.sh deploy
echo ">>> Go deploy"
./deploy-go.sh v1 deploy
echo ">>> remote verify"
./verify-remote.sh