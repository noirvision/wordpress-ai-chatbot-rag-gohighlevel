#!/bin/bash
# Builds the pages of the site on the server from the theme's patterns.
#
#   KESTREL_SSH=user@host scripts/build-site.sh [--prune]
#
# Copies site/build-site.sh and site/pages.tsv to a temporary folder on the
# server and runs the script there as the site's system user. Deploy the theme
# first (scripts/deploy-theme.sh): the patterns are read from the deployed theme.

set -euo pipefail

: "${KESTREL_SSH:?Set KESTREL_SSH to user@host}"

case "${1:-}" in ''|--prune) ;; *) echo "usage: $0 [--prune]" >&2; exit 2 ;; esac

root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="/tmp/kestrel-site.$$"

rsync -a "$root/site/build-site.sh" "$root/site/pages.tsv" "$KESTREL_SSH:$tmp/"
# shellcheck disable=SC2029 # The variables are expanded on this side on purpose.
ssh "$KESTREL_SSH" "chmod -R a+rX '$tmp' && cd /tmp && sudo -u kestrel bash '$tmp/build-site.sh' --pages='$tmp/pages.tsv' ${1:-}; status=\$?; rm -rf '$tmp'; exit \$status"
