#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=deploy-common.sh
source "${SCRIPT_DIR}/deploy-common.sh"
deploy_common_init
body=$(cat "${SCRIPT_DIR}/scripts/remote-verify-merchant-user.sh")
run_remote_bash "$body"