#!/usr/bin/env bash
# FizzPay PHP（ThinkAdmin + 商户/运营后台）：本机 rsync 代码 → 服务器 composer / 迁移 / install → Nginx
#
# 用法:
#   ./deploy-php.sh [deploy|bootstrap|status|nginx-only]
#   bootstrap = 不上传代码，仅在服务器 composer / 迁移 / install
#
# 依赖 deploy/.deploy.env（见 .deploy.env.example）
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=deploy-common.sh
source "${SCRIPT_DIR}/deploy-common.sh"
deploy_common_init

ACTION="${1:-deploy}"
case "$ACTION" in
  deploy|bootstrap|status|nginx-only) ;;
  *)
    echo "用法: $0 [deploy|bootstrap|status|nginx-only]" >&2
    exit 1
    ;;
esac

: "${DB_DATABASE:?请在 .deploy.env 设置 DB_DATABASE}"
: "${DB_USERNAME:?请在 .deploy.env 设置 DB_USERNAME}"
: "${DB_PASSWORD:?请在 .deploy.env 设置 DB_PASSWORD}"

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
MALL_PHP_ROOT="${MALL_PHP_ROOT:-${APP_DIR}/front/web-pc}"
DEPLOY_SITE_NAME="${DEPLOY_SITE_NAME:-fizzpay-test}"
TEAM_PUBLIC_URL="${TEAM_PUBLIC_URL:-http://${SSH_HOST}/team.php}"
FIZZPAY_SANDBOX_API_BASE="${FIZZPAY_SANDBOX_API_BASE:-http://${SSH_HOST}}"
# composer.lock 需 PHP ≥8.4；宝塔请安装 PHP 8.4 并启用 fileinfo
PHP_VERSION="${PHP_VERSION:-84}"
NGINX_TEMPLATE="${SCRIPT_DIR}/templates/nginx-fizzpay-test.conf"

ensure_team_mfa_key_b64() {
  local conf="${APP_DIR}/conf/team-mfa-key.b64"
  local mfa_file="${MALL_PHP_ROOT}/runtime/team/mfa.key"
  if [[ -z "${TEAM_MFA_KEY:-}" ]]; then
    TEAM_MFA_KEY=$(
      run_ssh "set -euo pipefail
conf='${conf}'
mfa='${mfa_file}'
if [[ -s \"\${conf}\" ]]; then tr -d '\n\r' <\"\${conf}\"
elif [[ -f \"\${mfa}\" ]] && [[ \$(wc -c <\"\${mfa}\") -eq 32 ]]; then base64 <\"\${mfa}\" | tr -d '\n'
else openssl rand -base64 32 | tr -d '\n'
fi"
    )
    TEAM_MFA_KEY=$(printf '%s' "$TEAM_MFA_KEY" | tr -d '\n\r')
    local key_b64
    key_b64=$(printf '%s' "$TEAM_MFA_KEY" | base64 | tr -d '\n')
    run_ssh "mkdir -p '${APP_DIR}/conf' && echo '${key_b64}' | base64 -d > '${conf}' && chmod 600 '${conf}'"
  fi
}

upload_nginx_conf() {
  ensure_team_mfa_key_b64
  [[ -f "$NGINX_TEMPLATE" ]] || {
    echo "ERROR: 缺少 ${NGINX_TEMPLATE}" >&2
    exit 1
  }
  local tmp
  tmp=$(mktemp)
  sed -e "s|__SERVER_NAME__|${SSH_HOST}|g" \
      -e "s|__APP_DIR__|${APP_DIR}|g" \
      -e "s|__PHP_SOCK__|/tmp/php-cgi-${PHP_VERSION}.sock|g" \
      -e "s|__APP_ENV__|test|g" \
      -e "s|__DB_HOST__|${DB_HOST}|g" \
      -e "s|__DB_PORT__|${DB_PORT}|g" \
      -e "s|__DB_DATABASE__|${DB_DATABASE}|g" \
      -e "s|__DB_USERNAME__|${DB_USERNAME}|g" \
      -e "s|__DB_PASSWORD__|${DB_PASSWORD}|g" \
      -e "s|__DB_DATABASE_FIZZPAY__|${DB_DATABASE}|g" \
      -e "s|__DB_USERNAME_FIZZPAY__|${DB_USERNAME}|g" \
      -e "s|__DB_PASSWORD_FIZZPAY__|${DB_PASSWORD}|g" \
      -e "s|__TEAM_MFA_KEY__|${TEAM_MFA_KEY}|g" \
      "$NGINX_TEMPLATE" >"$tmp"
  local b64
  b64=$(base64 <"$tmp" | tr -d '\n')
  rm -f "$tmp"
  run_ssh "echo '${b64}' | base64 -d > /www/server/panel/vhost/nginx/${DEPLOY_SITE_NAME}.conf"
  run_ssh "nginx -t && nginx -s reload || (/etc/init.d/nginx reload 2>/dev/null || true)"
}

REMOTE_PHP_BODY=$(cat <<'REMOTE'
set -euo pipefail
APP_DIR="__APP_DIR__"
MALL_PHP_ROOT="__MALL_PHP_ROOT__"
DB_HOST="__DB_HOST__"
DB_PORT="__DB_PORT__"
DB_DATABASE="__DB_DATABASE__"
DB_USERNAME="__DB_USERNAME__"
DB_PASSWORD="__DB_PASSWORD__"
TEAM_PUBLIC_URL="__TEAM_PUBLIC_URL__"
FIZZPAY_SANDBOX_API_BASE="__FIZZPAY_SANDBOX_API_BASE__"
ACTION="__ACTION__"
PHP_VERSION="__PHP_VERSION__"

export APP_ENV=test
export DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
export DB_DATABASE_FIZZPAY="$DB_DATABASE"
export DB_USERNAME_FIZZPAY="$DB_USERNAME"
export DB_PASSWORD_FIZZPAY="$DB_PASSWORD"
export TEAM_PUBLIC_URL FIZZPAY_SANDBOX_API_BASE
php_bin() {
  local v try
  if [[ -n "${PHP_VERSION:-}" && -x "/www/server/php/${PHP_VERSION}/bin/php" ]]; then
    echo "/www/server/php/${PHP_VERSION}/bin/php"
    return
  fi
  for v in 84 83 82 81; do
    try="/www/server/php/${v}/bin/php"
    if [[ -x "$try" ]]; then
      echo "$try"
      return
    fi
  done
  command -v php
}

ensure_php_ext_fileinfo() {
  local php="$1" ini ver
  if "$php" -m 2>/dev/null | grep -qi fileinfo; then
    return 0
  fi
  ver="$(basename "$(dirname "$(dirname "$php")")")"
  for ini in "/www/server/php/${ver}/etc/php.ini" \
    "/www/server/php/${ver}/etc/php-cli.ini"; do
  [[ -f "$ini" ]] || continue
    if grep -qE '^;?extension=fileinfo' "$ini" 2>/dev/null; then
      sed -i 's/^;extension=fileinfo/extension=fileinfo/' "$ini" || true
    elif ! grep -qE '^extension=fileinfo' "$ini" 2>/dev/null; then
      echo 'extension=fileinfo' >>"$ini"
    fi
  done
  if ! "$php" -m 2>/dev/null | grep -qi fileinfo; then
  if "$php" -i 2>/dev/null | grep -q disable-fileinfo; then
    echo "ERROR: 当前 PHP 编译时禁用了 fileinfo（--disable-fileinfo）。请在宝塔安装带 fileinfo 的 PHP 8.4，并设 PHP_VERSION=84" >&2
  else
    echo "ERROR: 请在宝塔为 PHP 启用 fileinfo 后重试" >&2
  fi
    exit 1
  fi
}

composer_install() {
  local php
  php="$(php_bin)"
  ensure_php_ext_fileinfo "$php"
  export COMPOSER_ALLOW_SUPERUSER=1
  if [[ ! -f composer.phar ]]; then
    curl -sS https://getcomposer.org/installer | "$php" --
  fi
  local extra=()
  local ver_line
  ver_line="$("$php" -r 'echo PHP_VERSION;' 2>/dev/null || true)"
  if [[ "$ver_line" < "8.4.0" ]]; then
    echo ">>> 警告: 当前 ${ver_line}，lock 建议 8.4+；使用 COMPOSER_IGNORE_PLATFORM_REQS=1（建议在宝塔安装 PHP 8.4）"
    extra+=(--ignore-platform-reqs)
  fi
  "$php" composer.phar install --no-dev --optimize-autoloader --no-interaction "${extra[@]}" \
    || "$php" composer.phar install --no-dev --optimize-autoloader --no-interaction --no-scripts "${extra[@]}"
}

export PATH="/usr/bin:/usr/local/bin:/www/server/php/${PHP_VERSION}/bin:$PATH"

status_php() {
  echo "=== PHP ==="
  "$(php_bin)" -v | head -1
  echo "=== DB tables (count) ==="
  mysql -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USERNAME" -p"$DB_PASSWORD" "$DB_DATABASE" -e "SHOW TABLES" 2>/dev/null | wc -l || echo "mysql cli failed"
  echo "=== Nginx site ==="
  ls -la "/www/server/panel/vhost/nginx/"*fizzpay* 2>/dev/null || true
}

[[ "$ACTION" == "status" ]] && { status_php; exit 0; }

cd "$MALL_PHP_ROOT"
if [[ ! -f vendor/autoload.php ]]; then
  composer_install
fi

mkdir -p runtime/fizzpay runtime/team
chmod -R ugo+rwX runtime 2>/dev/null || chmod -R 777 runtime 2>/dev/null || true

mkdir -p public/static/dispute-evidence
chmod 2775 public/static/dispute-evidence 2>/dev/null || chmod 777 public/static/dispute-evidence 2>/dev/null || true
chown -R www:www public/static/dispute-evidence 2>/dev/null || true
if [[ ! -f runtime/team/mfa.key ]]; then
  if [[ -s "${APP_DIR}/conf/team-mfa-key.b64" ]]; then
    base64 -d <"${APP_DIR}/conf/team-mfa-key.b64" > runtime/team/mfa.key
  else
    openssl rand -out runtime/team/mfa.key 32
  fi
  chmod 600 runtime/team/mfa.key
fi

if [[ ! -f runtime/fizzpay/platform-signing.pem ]]; then
  openssl genrsa -out runtime/fizzpay/platform-signing.pem 2048
fi

TABLE_COUNT=$(mysql -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USERNAME" -p"$DB_PASSWORD" -N -e \
  "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_DATABASE}'" 2>/dev/null || echo 0)

if [[ "${TABLE_COUNT:-0}" -lt 5 ]]; then
  echo ">>> 空库：执行 think migrate + 团队 + FizzPay install"
  "$(php_bin)" think migrate:run -n
  "$(php_bin)" scripts/team/install.php "$DB_DATABASE" --apply
  "$(php_bin)" app/fizzpay/database/install.php "$DB_DATABASE" --demo
else
  echo ">>> 已有表：仅跑 FizzPay install 迁移"
  "$(php_bin)" app/fizzpay/database/install.php "$DB_DATABASE" || true
fi

echo ">>> 市场汇率：cron + 首次同步"
if [[ -f "${APP_DIR}/deploy/scripts/setup-market-rate-cron.sh" ]]; then
  bash "${APP_DIR}/deploy/scripts/setup-market-rate-cron.sh" "$MALL_PHP_ROOT" "$(php_bin)" "$DB_DATABASE"
fi
"$(php_bin)" app/fizzpay/database/sync-market-rates.php "$DB_DATABASE" || true

echo ">>> smoke: 商户概览换算"
"$(php_bin)" "${APP_DIR}/deploy/scripts/smoke-merchant-overview.php" || echo ">>> 警告: smoke-merchant-overview 未通过（无余额或汇率）"
echo ">>> smoke: 商户概览 Tab UI"
"$(php_bin)" "${APP_DIR}/deploy/scripts/smoke-merchant-overview-ui.php" || echo ">>> 警告: smoke-merchant-overview-ui 未通过"
"$(php_bin)" "${APP_DIR}/deploy/scripts/smoke-bank-account-table-ui.php" || echo ">>> 警告: smoke-bank-account-table-ui 未通过"
"$(php_bin)" "${APP_DIR}/deploy/scripts/write-overview-selftest.php" || echo ">>> 警告: overview-tab-selftest 未生成"

"$(php_bin)" think clear
echo ">>> PHP 部署完成"
REMOTE
)

run_php_remote() {
  local body="$1"
  body=${body//__APP_DIR__/$APP_DIR}
  body=${body//__MALL_PHP_ROOT__/$MALL_PHP_ROOT}
  body=${body//__DB_HOST__/$DB_HOST}
  body=${body//__DB_PORT__/$DB_PORT}
  body=${body//__DB_DATABASE__/$DB_DATABASE}
  body=${body//__DB_USERNAME__/$DB_USERNAME}
  body=${body//__DB_PASSWORD__/$DB_PASSWORD}
  body=${body//__TEAM_PUBLIC_URL__/$TEAM_PUBLIC_URL}
  body=${body//__FIZZPAY_SANDBOX_API_BASE__/$FIZZPAY_SANDBOX_API_BASE}
  body=${body//__ACTION__/$ACTION}
  body=${body//__PHP_VERSION__/$PHP_VERSION}
  run_remote_bash "$body"
}

echo ">>> PHP 部署 动作=${ACTION} 目标=${SSH_TARGET}"
run_ssh "mkdir -p '${APP_DIR}'"

if [[ "$ACTION" == "deploy" ]]; then
  if [[ "${DEPLOY_SOURCE:-tar}" == "git" ]]; then
    echo ">>> [服务器] git 拉取 ${GIT_REPO_URL}"
    run_ssh "mkdir -p '${APP_DIR}' && cd '${APP_DIR}' && if [[ ! -d .git ]]; then git clone '${GIT_REPO_URL}' .; else git fetch origin && git reset --hard origin/${DEPLOY_GIT_BRANCH:-v1}; fi"
  else
    deploy_rsync_app
  fi
fi

if [[ "$ACTION" == "nginx-only" || "$ACTION" == "deploy" ]]; then
  upload_nginx_conf
fi

if [[ "$ACTION" != "nginx-only" ]]; then
  run_php_remote "$REMOTE_PHP_BODY"
fi

echo ">>> PHP 完成。商户入口: ${TEAM_PUBLIC_URL}"
echo ">>> 运营后台: http://${SSH_HOST}/fizzpayadmin/login.html"
echo ">>> 系统管理: http://${SSH_HOST}/admin/login.html （超级管理员 admin / admin，请尽快修改）"