#!/usr/bin/env bash
# FizzPay Go OpenAPI（测试/生产均由 .deploy.env 的 MALL_USER_RUN_CONF 决定，如 test / prod）
#
# 用法:
#   ./deploy-go.sh <分支> [deploy|restart|stop|status]
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
BRANCH="${1:-}"
ACTION="${2:-deploy}"

if [[ -z "$BRANCH" ]]; then
  echo "用法: $0 <分支> [deploy|restart|stop|status]" >&2
  exit 1
fi

case "$ACTION" in
  deploy|restart|stop|status) ;;
  *)
    echo "未知动作: $ACTION" >&2
    exit 1
    ;;
esac

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=deploy-common.sh
source "${SCRIPT_DIR}/deploy-common.sh"
deploy_common_init

export PAPER_USE_GO_RUN="${PAPER_USE_GO_RUN:-1}"

export DEPLOY_SKIP_GIT="${DEPLOY_SKIP_GIT:-1}"

if [[ "${DEPLOY_RSYNC_BEFORE_GO:-1}" == "1" && "$ACTION" == "deploy" ]]; then
  deploy_rsync_app
fi

# 测试机优先 go build 二进制启动（快、不卡在 toolchain 下载）
if [[ "${DEPLOY_GO_USE_BIN:-1}" == "1" && "$ACTION" =~ ^(deploy|restart)$ ]]; then
  if [[ -f "${SCRIPT_DIR}/scripts/server-start-go-api.sh" ]]; then
    if [[ "$ACTION" == "deploy" ]]; then
      deploy_sync_run_conf "${MALL_USER_RUN_CONF:-test}"
    fi
    body=$(cat "${SCRIPT_DIR}/scripts/server-start-go-api.sh")
    run_remote_bash "$body"
    exit $?
  fi
fi

exec "${SCRIPT_DIR}/deploy-backend.sh" "$BRANCH" "$ACTION" user