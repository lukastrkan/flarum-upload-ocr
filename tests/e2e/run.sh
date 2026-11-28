#!/bin/sh
# End-to-end test: real Flarum + MariaDB + fof/upload + Manticore, fake Ollama.
# Usage: tests/e2e/run.sh [--keep]   (FLARUM_IMAGE=... to test another image)
set -eu
cd "$(dirname "$0")"

dc() { docker compose -p upload-ocr-e2e "$@"; }
flarum() { dc exec -T -u 991 flarum php /flarum/app/flarum "$@"; }
[ "${1:-}" = "--keep" ] || trap 'dc down -v >/dev/null 2>&1' EXIT

dc up -d --quiet-pull

echo "waiting for Flarum install..."
i=0
until dc exec -T flarum test -e /flarum/app/public/assets/._flarum-installed.lock 2>/dev/null; do
  i=$((i + 1)); [ $i -lt 120 ] || { dc logs flarum | tail -40; exit 1; }
  sleep 3
done

echo "installing extension..."
dc exec -T flarum apk add --no-cache -q poppler-utils
dc exec -T -w /flarum/app -e COMPOSER_ALLOW_SUPERUSER=1 flarum composer config repositories.upload-ocr '{"type":"path","url":"/ext","options":{"symlink":false}}'
dc exec -T -w /flarum/app -e COMPOSER_ALLOW_SUPERUSER=1 flarum composer require -q --no-interaction 'lukastrkan/flarum-upload-ocr:*@dev'
dc exec -T flarum chown -R 991:991 /flarum/app/vendor /flarum/app/composer.json /flarum/app/composer.lock
flarum extension:enable fof-upload
flarum extension:enable lukastrkan-upload-ocr

# Images built before docker-flarum passed MANTICORE_* / OCR_* through to FPM.
dc exec -T flarum grep -q OCR_OLLAMA_URL /etc/php85/php-fpm.d/www.conf \
  || { dc exec -T flarum sed -i -e '$a env[MANTICORE_HOST] = $MANTICORE_HOST' -e '$a env[OCR_OLLAMA_URL] = $OCR_OLLAMA_URL' /etc/php85/php-fpm.d/www.conf; dc restart flarum; sleep 8; }
flarum cache:clear

# The scenario drives the indexer itself; a scheduled run in between would make it racy.
dc exec -T -u 991 flarum s6-svc -d /etc/s6.d/scheduler

dc exec -T flarum php /ext/tests/e2e/scenario.php setup

dc stop manticore
dc exec -T flarum php /ext/tests/e2e/scenario.php fallback

dc start manticore
flarum cache:clear  # forget the "Manticore is down" back-off
dc exec -T flarum php /ext/tests/e2e/scenario.php changes
