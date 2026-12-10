#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=deploy-common.sh
source "${SCRIPT_DIR}/../deploy-common.sh"
deploy_common_init

REMOTE_BODY=$(cat <<'REMOTE'
cd '__MALL_PHP_ROOT__/public'
php <<'PHP'
<?php
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/fizzpayadmin/index/index.html?panel=1';
$_GET = ['s' => '/fizzpayadmin/index/index.html', 'panel' => '1'];
session_start();
$_SESSION['user'] = [
    'id' => 1,
    'username' => 'admin',
    'nickname' => 'smoke',
    'status' => 1,
    'authorize' => '1',
    'nodes' => ['fizzpayadmin/index/index'],
];
ob_start();
require 'index.php';
$html = ob_get_clean();
$ok = str_contains($html, 'profit-chart-panel') && str_contains($html, 'profit-period-grid');
echo $ok ? "workbench_ok=yes bytes=" . strlen($html) . "\n" : "workbench_ok=no\n";
if (!$ok) {
    echo substr($html, 0, 400) . "\n";
    exit(1);
}
exit(0);
PHP
REMOTE
)

body=${REMOTE_BODY//__MALL_PHP_ROOT__/$MALL_APP_DIR/$MALL_WEB_ROOT}
run_remote_bash "$body"