#!/usr/bin/env bash
set -euo pipefail
umask 077
export DISPLAY=:98
[[ -x "${STOX_CHROME_PATH:-}" ]] || { echo 'ChatGPT Chromium executable missing' >&2; exit 1; }
command -v Xvfb >/dev/null || { echo 'Xvfb is required for the private browser' >&2; exit 1; }
[[ -d "$(dirname "${STOX_CHATGPT_PROFILE:-/nonexistent}")" ]] || { echo 'Private profile parent missing' >&2; exit 1; }
Xvfb :98 -screen 0 1280x800x24 -nolisten tcp >/dev/null 2>&1 &
xvfb_pid=$!
cleanup() { kill "$xvfb_pid" 2>/dev/null || true; wait "$xvfb_pid" 2>/dev/null || true; }
trap cleanup EXIT
sleep 2
kill -0 "$xvfb_pid"
/usr/bin/node "$(dirname "$0")/server.mjs"
