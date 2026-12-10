#!/usr/bin/env bash
set -euo pipefail
PHP_ROOT=/www/server/php/84
export PATH="${PHP_ROOT}/bin:$PATH"

for ini in "${PHP_ROOT}/etc/php.ini" "${PHP_ROOT}/etc/php-cli.ini" "${PHP_ROOT}/etc/php-fpm.conf"; do
  [[ -f "$ini" ]] && sed -i '/^extension=fileinfo$/d' "$ini" || true
done

if "${PHP_ROOT}/bin/php" -m 2>/dev/null | grep -qi '^fileinfo$'; then
  echo "fileinfo already loaded"
  exit 0
fi

cd "${PHP_ROOT}/src/ext/fileinfo"
"${PHP_ROOT}/bin/phpize" -f
./configure --with-php-config="${PHP_ROOT}/bin/php-config"
make -j"$(nproc 2>/dev/null || echo 2)"
make install

so_dir=$("${PHP_ROOT}/bin/php-config" --extension-dir)
ini_line="extension=${so_dir}/fileinfo.so"
for ini in "${PHP_ROOT}/etc/php.ini" "${PHP_ROOT}/etc/php-cli.ini"; do
  [[ -f "$ini" ]] || touch "$ini"
  grep -qF 'fileinfo.so' "$ini" || echo "$ini_line" >>"$ini"
done

"${PHP_ROOT}/bin/php" -m | grep -i fileinfo
/etc/init.d/php-fpm-84 restart 2>/dev/null || systemctl restart php-fpm-84 2>/dev/null || true
echo "fileinfo enabled for PHP 8.4"