#!/usr/bin/env bash
# 在服务器上执行（已存在代码于 /www/wwwroot/fizzpay 时）
set -euo pipefail
APP_DIR="${APP_DIR:-/www/wwwroot/fizzpay}"
MALL_PHP_ROOT="${MALL_PHP_ROOT:-$APP_DIR/front/web-pc}"
export APP_ENV=test
export DB_HOST="${DB_HOST:-127.0.0.1}"
export DB_PORT="${DB_PORT:-3306}"
export DB_DATABASE="${DB_DATABASE:-fizzpay}"
export DB_USERNAME="${DB_USERNAME:-fizzpay}"
export DB_PASSWORD="${DB_PASSWORD:?set DB_PASSWORD}"
export DB_DATABASE_FIZZPAY="$DB_DATABASE"
export DB_USERNAME_FIZZPAY="$DB_USERNAME"
export DB_PASSWORD_FIZZPAY="$DB_PASSWORD"
export TEAM_PUBLIC_URL="${TEAM_PUBLIC_URL:-http://127.0.0.1/team.php}"
export FIZZPAY_SANDBOX_API_BASE="${FIZZPAY_SANDBOX_API_BASE:-http://127.0.0.1}"
PHP_BIN="${PHP_BIN:-}"
if [[ -z "$PHP_BIN" || ! -x "$PHP_BIN" ]]; then
  for v in 84 83 82 81; do
    if [[ -x "/www/server/php/${v}/bin/php" ]]; then PHP_BIN="/www/server/php/${v}/bin/php"; break; fi
  done
fi
PHP_BIN="${PHP_BIN:-php}"
export COMPOSER_ALLOW_SUPERUSER=1
cd "$MALL_PHP_ROOT"
if [[ ! -f vendor/autoload.php ]]; then
  if [[ ! -f composer.phar ]]; then
    curl -sS https://getcomposer.org/installer | "$PHP_BIN" --
  fi
  "$PHP_BIN" composer.phar install --no-dev --optimize-autoloader --no-interaction
fi
mkdir -p runtime/fizzpay runtime/team
[[ -f runtime/fizzpay/platform-signing.pem ]] || openssl genrsa -out runtime/fizzpay/platform-signing.pem 2048
"$PHP_BIN" think migrate:run -n
"$PHP_BIN" scripts/team/install.php "$DB_DATABASE" --apply
"$PHP_BIN" app/fizzpay/database/install.php "$DB_DATABASE" --demo
"$PHP_BIN" think clear
echo "PHP bootstrap done."