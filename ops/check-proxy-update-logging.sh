#!/usr/bin/env bash
set -euo pipefail

LOG_FILE="${1:-/var/log/nginx/access.log}"

# Never print matching lines. They may contain real client passwords.
if grep -E '/update/?\?' -- "$LOG_FILE" >/dev/null; then
  echo "Query strings for /update were found in access logs." >&2
  exit 1
else
  status=$?
  if [ "$status" -ne 1 ]; then
    exit "$status"
  fi
fi

echo "No query strings for /update found in $LOG_FILE."
