#!/usr/bin/env bash
# 在服务器上编译并后台启动 OpenAPI（避免 go run 首次拉 toolchain 超过 deploy 等待时间）
set -euo pipefail
APP_DIR="${APP_DIR:-/www/wwwroot/fizzpay}"
RUN_CONF="${RUN_CONF:-test}"
LISTEN_PORT="${LISTEN_PORT:-8886}"
export PATH="/usr/local/go/bin:/usr/bin:$PATH"
export GO111MODULE=on
export GOPROXY="${GOPROXY:-https://goproxy.cn,direct}"
cd "$APP_DIR"
mkdir -p bin logs
if [[ -z "${TEAM_MFA_KEY:-}" && -s "${APP_DIR}/conf/team-mfa-key.b64" ]]; then
  TEAM_MFA_KEY="$(tr -d '\n\r' < "${APP_DIR}/conf/team-mfa-key.b64")"
  export TEAM_MFA_KEY
fi
if [[ -n "${TEAM_MFA_KEY:-}" ]]; then
  mkdir -p front/web-pc/runtime/team
  printf '%s' "$TEAM_MFA_KEY" | base64 -d > front/web-pc/runtime/team/mfa.key
  chmod 600 front/web-pc/runtime/team/mfa.key
fi
if [[ ! -x bin/fizzpay ]] || find . -name '*.go' -newer bin/fizzpay -print -quit | grep -q .; then
  echo ">>> go build ..."
  go build -o bin/fizzpay main.go
fi
pkill -f "bin/fizzpay.*run_conf=${RUN_CONF}" 2>/dev/null || true
pkill -f "main.go.*run_conf=${RUN_CONF}" 2>/dev/null || true
sleep 1
: >"logs/fizzpay-user-nohup.log"
nohup ./bin/fizzpay -run_conf="$RUN_CONF" -run_bot=false >>logs/fizzpay-user-nohup.log 2>&1 &
echo $! >logs/fizzpay-user.pid
for i in $(seq 1 60); do
  if ss -lntp | grep -q ":${LISTEN_PORT} "; then
    echo ">>> listening :${LISTEN_PORT}"
    exit 0
  fi
  sleep 1
done
echo "ERROR: port ${LISTEN_PORT} not up" >&2
tail -30 logs/fizzpay-user-nohup.log >&2 || true
exit 1