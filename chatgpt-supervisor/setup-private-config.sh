#!/usr/bin/env bash
set -euo pipefail
umask 077
owner_id="${1:-}"
[[ "$owner_id" =~ ^[1-9][0-9]*$ ]] || { echo 'Usage: setup-private-config.sh <owner-admin-id>' >&2; exit 2; }
root=/var/www/stoxla/shared
private="$root/chatgpt-supervisor-private"
[[ -f "$root/.env" ]] || { echo 'StoX shared .env is missing' >&2; exit 1; }
[[ ! -e "$private/chatgpt-companion.env" && ! -e "$private/chatgpt-laravel.env.snippet" ]] || { echo 'Private configuration already exists; inspect before changing owner or token' >&2; exit 1; }
if grep -Eq '^CHATGPT_SUPERVISOR_(OWNER_ID|COMPANION_URL|SERVICE_TOKEN)=' "$root/.env"; then
  echo 'StoX shared .env already has supervisor configuration; inspect before changing it' >&2
  exit 1
fi
command -v openssl >/dev/null || { echo 'openssl is required' >&2; exit 1; }
install -d -m 0700 "$private"
token="$(openssl rand -hex 32)"
companion_tmp="$(mktemp "$private/.chatgpt-companion.XXXXXX")"
snippet_tmp="$(mktemp "$private/.chatgpt-laravel.XXXXXX")"
cleanup() { rm -f "$companion_tmp" "$snippet_tmp"; }
trap cleanup EXIT
cat > "$companion_tmp" <<EOF
STOX_OWNER_ID=$owner_id
STOX_COMPANION_TOKEN=$token
STOX_CHROME_PATH=/home/nitty/.cache/ms-playwright/chromium-1260/chrome-linux64/chrome
STOX_CHATGPT_PROFILE=/var/www/stoxla/shared/chatgpt-supervisor-private/profile
STOX_INTERNAL_BASE_URL=https://stoxla.in
STOX_COMPANION_PORT=9298
EOF
cat > "$snippet_tmp" <<EOF
CHATGPT_SUPERVISOR_OWNER_ID=$owner_id
CHATGPT_SUPERVISOR_COMPANION_URL=http://127.0.0.1:9298
CHATGPT_SUPERVISOR_SERVICE_TOKEN=$token
EOF
chmod 0600 "$companion_tmp" "$snippet_tmp"
mv -n "$companion_tmp" "$private/chatgpt-companion.env"
mv -n "$snippet_tmp" "$private/chatgpt-laravel.env.snippet"
echo 'Private companion env and Laravel env snippet created in /var/www/stoxla/shared/chatgpt-supervisor-private (mode 0600).'
echo 'Append the snippet to shared .env without displaying it, then refresh cached config through the release procedure.'
