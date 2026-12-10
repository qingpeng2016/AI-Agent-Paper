#!/usr/bin/env bash
# 本机 fizzpay 库 → 测试服务器（整库替换，含 runtime 密钥与本地一致）
# 用法: ./deploy-db.sh push
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=deploy-common.sh
source "${SCRIPT_DIR}/deploy-common.sh"
deploy_common_init

ACTION="${1:-push}"
LOCAL_DB_HOST="${LOCAL_DB_HOST:-127.0.0.1}"
LOCAL_DB_USER="${LOCAL_DB_USER:-root}"
LOCAL_DB_NAME="${LOCAL_DB_NAME:-fizzpay}"

repo_root="$(cd "${SCRIPT_DIR}/.." && pwd)"
MFA_KEY="${repo_root}/front/web-pc/runtime/team/mfa.key"
SIGN_PEM="${repo_root}/front/web-pc/runtime/fizzpay/platform-signing.pem"

push_db() {
  local dump_gz remote_gz="/tmp/fizzpay-full.sql.gz"
  dump_gz=$(mktemp /tmp/fizzpay-full.XXXXXX.sql.gz)
  trap 'rm -f "$dump_gz"' RETURN
  echo ">>> [本机] mysqldump ${LOCAL_DB_NAME} @ ${LOCAL_DB_HOST}"
  # 测试机 MySQL 可能低于 8.0.29，需去掉 0900 collation
  mysqldump -h"$LOCAL_DB_HOST" -u"$LOCAL_DB_USER" "$LOCAL_DB_NAME" \
    --single-transaction --routines --triggers --set-gtid-purged=OFF \
    | sed -e 's/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g' \
        -e 's/utf8mb4_0900_as_ci/utf8mb4_unicode_ci/g' \
        -e 's/utf8mb4_0900_as_cs/utf8mb4_unicode_ci/g' \
    | gzip -c >"$dump_gz"
  ls -lh "$dump_gz"
  local sz
  sz=$(stat -f%z "$dump_gz" 2>/dev/null || stat -c%s "$dump_gz")

  echo ">>> [上传] SQL → ${SSH_TARGET}:${remote_gz}"
  if command -v sshpass >/dev/null 2>&1; then
    sshpass -p "$SSH_PASS" scp "${SCP_OPTS[@]}" "$dump_gz" "${SSH_TARGET}:${remote_gz}"
  else
    expect <<EOF
set timeout 3600
log_user 1
spawn scp -o StrictHostKeyChecking=accept-new -o PreferredAuthentications=password -o PubkeyAuthentication=no -P ${SSH_PORT} {$dump_gz} ${SSH_TARGET}:${remote_gz}
expect {
  -re "(?i)password:" { send "${SSH_PASS}\r"; exp_continue }
  eof
}
set scp_wait [wait]
set scp_ec [lindex \$scp_wait 3]
if {\$scp_ec ne "" && \$scp_ec != 0} { exit \$scp_ec }
EOF
  fi

  local import_body
  import_body=$(cat <<IMPORT
set -euo pipefail
remote_gz='${remote_gz}'
expected='${sz}'
act=\$(stat -c%s "\$remote_gz" 2>/dev/null || wc -c <"\$remote_gz")
[[ "\$act" == "\$expected" ]] || { echo "size mismatch \$act != \$expected"; exit 1; }
echo ">>> [服务器] 重建库 ${DB_DATABASE} 并导入"
mysql -h"${DB_HOST}" -P"${DB_PORT}" -u"${DB_USERNAME}" -p"${DB_PASSWORD}" -e "DROP DATABASE IF EXISTS ${DB_DATABASE}; CREATE DATABASE ${DB_DATABASE} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c "\$remote_gz" | mysql -h"${DB_HOST}" -P"${DB_PORT}" -u"${DB_USERNAME}" -p"${DB_PASSWORD}" --init-command="SET SESSION FOREIGN_KEY_CHECKS=0;" "${DB_DATABASE}"
rm -f "\$remote_gz"
mysql -h"${DB_HOST}" -P"${DB_PORT}" -u"${DB_USERNAME}" -p"${DB_PASSWORD}" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_DATABASE}'" "${DB_DATABASE}"
IMPORT
)
  run_remote_bash "$import_body"

  if [[ -f "$MFA_KEY" ]]; then
    echo ">>> [服务器] 同步 mfa.key"
    b64=$(base64 <"$MFA_KEY" | tr -d '\n')
    run_ssh "mkdir -p '${APP_DIR}/front/web-pc/runtime/team' && echo '${b64}' | base64 -d > '${APP_DIR}/front/web-pc/runtime/team/mfa.key' && chmod 600 '${APP_DIR}/front/web-pc/runtime/team/mfa.key' && chown www:www '${APP_DIR}/front/web-pc/runtime/team/mfa.key' 2>/dev/null || true"
  fi
  if [[ -f "$SIGN_PEM" ]]; then
    echo ">>> [服务器] 同步 platform-signing.pem"
    b64=$(base64 <"$SIGN_PEM" | tr -d '\n')
    run_ssh "mkdir -p '${APP_DIR}/front/web-pc/runtime/fizzpay' && echo '${b64}' | base64 -d > '${APP_DIR}/front/web-pc/runtime/fizzpay/platform-signing.pem' && chmod 600 '${APP_DIR}/front/web-pc/runtime/fizzpay/platform-signing.pem'"
  fi
  echo ">>> deploy-db push 完成"
}

case "$ACTION" in
  push) push_db ;;
  *)
    echo "用法: $0 push" >&2
    exit 1
    ;;
esac