#!/bin/sh
# Raise the nginx/FPM timeouts used by the long-running ABUSO exports.
# Run as root on the aaPanel host: sudo sh scripts/abuso-timeouts.sh
#
# Applied 2026-12-12 to demo.belajarcerdas.id / lms.belajarcerdas.id:
# - nginx lms vhost: fastcgi_read_timeout/send_timeout 180s
# - php-fpm 8.3: request_terminate_timeout 100 -> 180s
# - demo already proxies Octane with proxy_read_timeout 300s.
set -e

TS=$(date +%Y%m%d-%H%M%S)
NG=/www/server/panel/vhost/nginx/lms.belajarcerdas.id.conf
FPM=/www/server/php/83/etc/php-fpm.conf

cp -a "$NG" "/tmp/nginx-lms-$TS.conf"
cp -a "$FPM" "/tmp/php-fpm-$TS.conf"

if ! grep -q "fastcgi_read_timeout 180s;" "$NG"; then
  sed -i '/server_name lms.belajarcerdas.id;/a\    fastcgi_read_timeout 180s;' "$NG"
fi

if ! grep -q "fastcgi_send_timeout 180s;" "$NG"; then
  sed -i '/server_name lms.belajarcerdas.id;/a\    fastcgi_send_timeout 180s;' "$NG"
fi

if grep -q "^request_terminate_timeout = 100$" "$FPM"; then
  sed -i 's/^request_terminate_timeout = 100$/request_terminate_timeout = 180/' "$FPM"
fi

grep -nE "fastcgi_(read|send)_timeout" "$NG"
grep -n "request_terminate_timeout" "$FPM"

nginx -t
nginx -s reload
/etc/init.d/php-fpm-83 reload

echo "ABUSO timeouts applied. Backups: /tmp/nginx-lms-$TS.conf /tmp/php-fpm-$TS.conf"
