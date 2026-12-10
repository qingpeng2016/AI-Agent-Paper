#!/usr/bin/env bash
# 在宝塔服务器后台安装 PHP 8.4（SSH 短连接触发，安装日志 /tmp/php84-install.log）
set -euo pipefail
if [[ -x /www/server/php/84/bin/php ]]; then
  echo "PHP 8.4 already installed: $(/www/server/php/84/bin/php -v | head -1)"
  exit 0
fi
if [[ -f /tmp/php84-install.pid ]] && kill -0 "$(cat /tmp/php84-install.pid)" 2>/dev/null; then
  echo "PHP 8.4 install already running pid=$(cat /tmp/php84-install.pid)"
  tail -5 /tmp/php84-install.log 2>/dev/null || true
  exit 0
fi
cd /www/server/panel/install
nohup bash install_soft.sh 0 install php 84 > /tmp/php84-install.log 2>&1 &
echo $! >/tmp/php84-install.pid
echo "started pid=$(cat /tmp/php84-install.pid)"