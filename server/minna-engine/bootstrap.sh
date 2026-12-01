#!/bin/sh
set -eu
umask 077
ROOT="$HOME/minna-system"
mkdir -p "$ROOT/deploy" "$ROOT/releases" "$ROOT/logs"
PHP_BIN="$(command -v php)"
command -v curl >/dev/null
command -v crontab >/dev/null
test -s "$ROOT/config/github.token" || { echo 'Missing GitHub token'; exit 1; }
TMP="$(mktemp "$ROOT/deploy/update.XXXXXXXX")"
trap 'rm -f "$TMP"' EXIT HUP INT TERM
curl -fsSL --connect-timeout 10 --max-time 40 'https://raw.githubusercontent.com/kattun8969/slot-intelligence-demo/8cddbe3ef4dee184d6bad228b6bfa2887091cd4f/server/minna-engine/deploy.php' -o "$TMP"
"$PHP_BIN" -l "$TMP" >/dev/null
mv "$TMP" "$ROOT/deploy/deploy.php"
chmod 600 "$ROOT/deploy/deploy.php"
"$PHP_BIN" "$ROOT/deploy/deploy.php" --test
"$PHP_BIN" "$ROOT/deploy/deploy.php" --once
test -L "$ROOT/current" || { echo 'Release not activated: cron not installed'; exit 1; }
( crontab -l 2>/dev/null | grep -v '# MINNA_ENGINE_AUTO$' || :; printf '*/15 * * * * %s %s/deploy/deploy.php --once >> %s/logs/cron.log 2>&1 # MINNA_ENGINE_AUTO\n' "$PHP_BIN" "$ROOT" "$ROOT" ) | crontab -
echo 'Automatic development updater installed; every 15 minutes. No AI or WP cron enabled.'
