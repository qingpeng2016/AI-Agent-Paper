# shellcheck shell=bash
# 本机只做 SSH 跳板；git / build / 启停均在服务器 MALL_APP_DIR 执行。
# SSH：优先 sshpass，否则 expect（与 box 项目 remote-deploy.sh 相同）

deploy_common_init() {
  SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  ENV_FILE="${SCRIPT_DIR}/.deploy.env"
  REMOTE_LIB_FILE="${SCRIPT_DIR}/remote-lib.sh"

  [[ -f "$ENV_FILE" ]] || {
    echo "缺少 ${ENV_FILE}，请先: cp .deploy.env.example .deploy.env" >&2
    exit 1
  }
  [[ -f "$REMOTE_LIB_FILE" ]] || {
    echo "缺少 ${REMOTE_LIB_FILE}" >&2
    exit 1
  }

  # shellcheck source=/dev/null
  source "$ENV_FILE"

  : "${SSH_HOST:?请在 .deploy.env 设置 SSH_HOST}"
  : "${SSH_USER:?请在 .deploy.env 设置 SSH_USER}"
  : "${SSH_PASS:?请在 .deploy.env 设置 SSH_PASS}"

  SSH_PORT="${SSH_PORT:-22}"
  MALL_APP_DIR="${MALL_APP_DIR:-/www/wwwroot/fizzpay}"
  MALL_USER_RUN_CONF="${MALL_USER_RUN_CONF:-prod}"
  MALL_BOT_RUN_CONF="${MALL_BOT_RUN_CONF:-local}"
  MALL_USER_PORT="${MALL_USER_PORT:-8886}"
  # 1=服务器 go run main.go；0=服务器 go build 后跑 bin（deploy-service.sh 会强制为 1）
  PAPER_USE_GO_RUN="${PAPER_USE_GO_RUN:-1}"
  PAPER_GO_ROOT="${PAPER_GO_ROOT:-}"
  PAPER_GO_VERSION="${PAPER_GO_VERSION:-1.22.5}"
  MALL_WEB_ROOT="${MALL_WEB_ROOT:-front/web-pc}"
  MALL_WEB_DIST="${MALL_WEB_DIST:-front/web-pc/dist}"
  WEB_BUILD_CMD="${WEB_BUILD_CMD:-pnpm install && pnpm build}"
  # 生产打包写入 web-pc/.env.production（路径含 /api/v1，base 不要末尾斜杠）
  VITE_API_BASE_URL="${VITE_API_BASE_URL:-}"
  MALL_BIN_NAME="${MALL_BIN_NAME:-fizzpay}"
  GIT_FETCH_TIMEOUT="${GIT_FETCH_TIMEOUT:-120}"
  LOCAL_REPO_DIR="${LOCAL_REPO_DIR:-$(cd "$SCRIPT_DIR/.." && pwd)}"
  FRONTEND_DIST_COMMIT_MSG="${FRONTEND_DIST_COMMIT_MSG:-chore(deploy): web-pc dist}"
  GIT_REPO_URL="${GIT_REPO_URL:-git@github.com:qingpeng2016/fizzpay.git}"

  APP_DIR="$MALL_APP_DIR"
  SSH_TARGET="${SSH_USER}@${SSH_HOST}"

  SSH_OPTS=(
    -o StrictHostKeyChecking=accept-new
    -o PreferredAuthentications=password
    -o PubkeyAuthentication=no
    -o IdentitiesOnly=yes
    -o IdentityFile=/dev/null
    -o GSSAPIAuthentication=no
    -p "$SSH_PORT"
  )
  # scp 端口是大写 -P；勿把 SSH_OPTS 直接传给 scp（-p 会被当成「保留时间」+ 本地路径 22）
  SCP_OPTS=(
    -o StrictHostKeyChecking=accept-new
    -o PreferredAuthentications=password
    -o PubkeyAuthentication=no
    -o IdentitiesOnly=yes
    -o IdentityFile=/dev/null
    -o GSSAPIAuthentication=no
    -P "$SSH_PORT"
  )
}

deploy_remote_lib() {
  cat "${SCRIPT_DIR}/remote-lib.sh"
}

# 远程执行一条 shell 命令（已拼好、由调用方转义）
_deploy_ssh_run() {
  local remote_cmd="$1"
  local rc=0

  if command -v sshpass >/dev/null 2>&1; then
    sshpass -p "$SSH_PASS" ssh "${SSH_OPTS[@]}" "$SSH_TARGET" "$remote_cmd"
    rc=$?
  elif command -v expect >/dev/null 2>&1; then
    # shellcheck disable=SC2016
    expect <<EOF
set timeout 3600
log_user 1
spawn ssh -o StrictHostKeyChecking=accept-new -o PreferredAuthentications=password -o PubkeyAuthentication=no -p ${SSH_PORT} ${SSH_TARGET} "${remote_cmd}"
expect {
  -re "(?i)password:" {
    send "${SSH_PASS}\r"
    exp_continue
  }
  eof
}
set wait_result [wait]
set exit_code [lindex \$wait_result 3]
if {\$exit_code eq ""} { set exit_code 0 }
exit \$exit_code
EOF
    rc=$?
  else
    echo "未找到 sshpass 或 expect。Mac 一般自带 expect；或: brew install hudochenkov/sshpass/sshpass" >&2
    return 1
  fi
  return "$rc"
}

run_ssh() {
  local remote_cmd="$*"
  _deploy_ssh_run "$remote_cmd"
}

run_remote_bash() {
  local script_body="$1"
  echo ">>> SSH ${SSH_TARGET} — 以下在服务器 ${APP_DIR} 执行"
  local b64 one_liner
  b64=$(printf '%s' "$script_body" | base64 | tr -d '\n')
  one_liner="echo ${b64} | base64 -d | bash"
  _deploy_ssh_run "$one_liner"
}

resolve_backend_mode() {
  local mode="$1"
  case "$mode" in
    user|api) echo "user" ;;
    bot|robot) echo "bot" ;;
    *)
      echo "ERROR: 模式只能是 user/api 或 bot/robot，当前: ${mode}" >&2
      exit 1
      ;;
  esac
}

backend_run_vars() {
  local mode="$1"
  case "$mode" in
    user|api)
      RUN_CONF="$MALL_USER_RUN_CONF"
      RUN_BOT="false"
      LISTEN_PORT="$MALL_USER_PORT"
      ;;
    bot|robot)
      RUN_CONF="$MALL_BOT_RUN_CONF"
      RUN_BOT="true"
      LISTEN_PORT=""
      ;;
  esac
}

parse_action_mode_args() {
  ACTION="${1:-deploy}"
  MODE="${2:-user}"
  case "$ACTION" in
    user|api|bot|robot)
      MODE="$ACTION"
      ACTION="deploy"
      ;;
  esac
}

ensure_local_node_pnpm() {
  if ! command -v node >/dev/null 2>&1; then
    echo "ERROR: 本机未安装 node（Mac: brew install node）" >&2
    exit 1
  fi
  echo ">>> [本机] node $(node -v)"
  if command -v pnpm >/dev/null 2>&1; then
    echo ">>> [本机] pnpm $(pnpm -v)"
    return 0
  fi
  if command -v corepack >/dev/null 2>&1; then
    corepack enable 2>/dev/null || true
  fi
  if command -v pnpm >/dev/null 2>&1; then
    echo ">>> [本机] pnpm $(pnpm -v)"
    return 0
  fi
  npm install -g pnpm@9
  echo ">>> [本机] pnpm $(pnpm -v)"
}

# local.conf.yaml 不入库；run_conf=local 时从本机上传到服务器
deploy_sync_run_conf() {
  local run_conf="${1:-}"
  [[ -n "$run_conf" ]] || return 0
  local src="${LOCAL_REPO_DIR}/conf/${run_conf}.conf.yaml"
  [[ -f "$src" ]] || {
    echo "ERROR: 缺少 ${src}" >&2
    exit 1
  }
  echo ">>> [本机] 上传 ${run_conf}.conf.yaml → ${APP_DIR}/conf/"
  run_ssh "mkdir -p '${APP_DIR}/conf'"
  local b64
  b64=$(base64 <"$src" | tr -d '\n')
  if [[ ${#b64} -gt 500000 ]]; then
    echo "ERROR: conf 文件过大" >&2
    exit 1
  fi
  run_ssh "echo '${b64}' | base64 -d > '${APP_DIR}/conf/${run_conf}.conf.yaml'"
}

deploy_sync_local_conf() {
  local run_conf="${1:-}"
  [[ "$run_conf" == "local" ]] || return 0
  local src="${LOCAL_REPO_DIR}/conf/local.conf.yaml"
  [[ -f "$src" ]] || {
    echo "ERROR: 缺少 ${src}（run_conf=local 需要本机 conf/local.conf.yaml）" >&2
    exit 1
  }
  echo ">>> [本机] 上传 local.conf.yaml → ${APP_DIR}/conf/（经 SSH，与 deploy 同一套登录）"
  run_ssh "mkdir -p '${APP_DIR}/conf'"
  local b64
  b64=$(base64 <"$src" | tr -d '\n')
  if [[ ${#b64} -gt 120000 ]]; then
    echo "ERROR: local.conf.yaml 过大，请改用 scp 手动上传" >&2
    exit 1
  fi
  run_ssh "echo '${b64}' | base64 -d > '${APP_DIR}/conf/local.conf.yaml'"
}

deploy_rsync_app() {
  echo ">>> [本机] 打包上传 → ${SSH_TARGET}:${APP_DIR}/"
  run_ssh "mkdir -p '${APP_DIR}'"
  local tgz
  tgz="$(mktemp /tmp/fizzpay-deploy.XXXXXX).tgz"
  trap 'rm -f "$tgz"' RETURN
  # 避免 macOS xattr 打进包；远端 GNU tar 解压更干净
  COPYFILE_DISABLE=1 tar -czf "$tgz" \
    --exclude '.git' \
    --exclude 'node_modules' \
    --exclude 'front/web-pc/vendor' \
    --exclude 'front/web-pc/runtime/cache' \
    --exclude 'front/web-pc/runtime/log' \
    --exclude 'front/web-pc/runtime/team' \
    --exclude 'deploy/.deploy.env' \
    --exclude '.cursor' \
    --exclude 'docs' \
    --exclude 'agent-tools' \
    --exclude 'agent-transcripts' \
    --exclude '*.pdf' \
    -C "${LOCAL_REPO_DIR}" .
  local remote_tgz="/tmp/fizzpay-deploy.tgz"
  local tgz_size
  tgz_size=$(stat -f%z "$tgz" 2>/dev/null || stat -c%s "$tgz")
  gzip -t "$tgz" || {
    echo "ERROR: 本机打包损坏，请重试" >&2
    return 1
  }
  local extract_body
  extract_body=$(cat <<EXTRACT
set -euo pipefail
remote_tgz='${remote_tgz}'
tgz_size='${tgz_size}'
app_dir='${APP_DIR}'
sz=\$(stat -c%s "\$remote_tgz" 2>/dev/null || wc -c <"\$remote_tgz")
if [[ "\$sz" != "\$tgz_size" ]]; then
  echo "ERROR: 上传大小不匹配 local=\$tgz_size remote=\$sz" >&2
  exit 1
fi
gzip -t "\$remote_tgz" || { echo "ERROR: 远端包损坏" >&2; exit 1; }
mkdir -p "\$app_dir"
tar xzf "\$remote_tgz" -C "\$app_dir"
rm -f "\$remote_tgz"
echo ">>> 代码已解压到 \$app_dir"
EXTRACT
)
  if command -v sshpass >/dev/null 2>&1; then
    sshpass -p "$SSH_PASS" scp "${SCP_OPTS[@]}" "$tgz" "${SSH_TARGET}:${remote_tgz}"
    run_remote_bash "$extract_body"
    return $?
  fi
  if command -v expect >/dev/null 2>&1; then
    expect <<EOF
set timeout 7200
log_user 1
spawn scp -o StrictHostKeyChecking=accept-new -o PreferredAuthentications=password -o PubkeyAuthentication=no -P ${SSH_PORT} {$tgz} ${SSH_TARGET}:${remote_tgz}
expect {
  -re "(?i)password:" { send "${SSH_PASS}\r"; exp_continue }
  eof
}
set scp_wait [wait]
set scp_ec [lindex \$scp_wait 3]
if {\$scp_ec ne "" && \$scp_ec != 0} { exit \$scp_ec }
EOF
    run_remote_bash "$extract_body"
    return $?
  fi
  echo "ERROR: 需要 sshpass 或 expect" >&2
  return 1
}

local_git_sync() {
  local repo="$1"
  local branch="$2"
  cd "$repo"
  if ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    echo "ERROR: 不是 git 仓库: $repo" >&2
    exit 1
  fi
  echo ">>> [本机] git sync ($branch) @ $repo"
  export GIT_TERMINAL_PROMPT=0
  git fetch origin --prune
  if git show-ref --verify --quiet "refs/heads/${branch}"; then
    git checkout "$branch"
  else
    git checkout -B "$branch" "origin/${branch}"
  fi
  git pull --ff-only origin "$branch" || {
    echo "ERROR: 本机 git pull 失败，请先处理本地分支" >&2
    exit 1
  }
  git log -1 --oneline
}
