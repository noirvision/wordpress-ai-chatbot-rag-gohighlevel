#!/bin/bash
# Copies this folder to the server and runs one of its checks there as the site's
# system user, with the stand-in for the CRM and Slack loaded.
#
#   KESTREL_SSH=user@host tests/run-on-server.sh queue-branches
#   KESTREL_SSH=user@host tests/run-on-server.sh queue-two-runs
#   KESTREL_SSH=user@host tests/run-on-server.sh form-rules
#
# The check holds the lock of the request queue, so the cron of the site cannot send
# its requests to the real CRM; see on-server/lock.sh. It is stopped after 4.5 minutes.
# Everything is removed from the server when the check ends.

set -euo pipefail

: "${KESTREL_SSH:?Set KESTREL_SSH to user@host}"
check="${1:?usage: $0 queue-branches|queue-two-runs|form-rules}"
case "$check" in queue-branches|queue-two-runs|form-rules) ;; *) echo "unknown check: $check" >&2; exit 2 ;; esac

here="$(cd "$(dirname "$0")" && pwd)"
tmp="/tmp/kestrel-tests.$$"

rsync -a --delete --exclude '.DS_Store' "$here/" "$KESTREL_SSH:$tmp/"
# shellcheck disable=SC2029 # The variables are expanded on this side on purpose.
ssh -o BatchMode=yes -o ConnectTimeout=15 -o ServerAliveInterval=10 "$KESTREL_SSH" "chmod -R a+rX '$tmp' && cd /tmp && sudo -u kestrel env WP_CLI_CACHE_DIR=/tmp/wp-cli-kestrel KESTREL_LOCK_WAIT='${KESTREL_LOCK_WAIT:-20}' timeout -k 25 270 bash '$tmp/on-server/$check.sh' '$tmp'; status=\$?; rm -rf '$tmp'; exit \$status"
