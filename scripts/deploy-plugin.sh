#!/bin/bash
# Copies the kestrel-assistant plugin to the server.
#
#   KESTREL_SSH=user@host scripts/deploy-plugin.sh
#
# The files land in a temporary folder first and are then moved into
# wp-content/plugins/kestrel-assistant as the site's system user. The script
# does not activate the plugin and does not touch the knowledge base:
#
#   wp plugin activate kestrel-assistant
#   wp kestrel-assistant reindex

set -euo pipefail

: "${KESTREL_SSH:?Set KESTREL_SSH to user@host}"

src="$(cd "$(dirname "$0")/.." && pwd)/plugin/kestrel-assistant/"
dest=/var/www/kestrel/public/wp-content/plugins/kestrel-assistant/
tmp="/tmp/kestrel-assistant-plugin.$$"

rsync -a --delete --exclude '.DS_Store' "$src" "$KESTREL_SSH:$tmp/"
# shellcheck disable=SC2029 # The variables are expanded on this side on purpose.
ssh "$KESTREL_SSH" "sudo rsync -a --delete --chown=kestrel:kestrel --chmod=D755,F644 '$tmp/' '$dest' && rm -rf '$tmp'"
# The pages Nginx keeps were made with the old files.
ssh "$KESTREL_SSH" "cd /tmp && sudo -u kestrel env WP_CLI_CACHE_DIR=/tmp/wp-cli-kestrel wp --path=/var/www/kestrel/public kestrel-cache purge"
echo "Plugin deployed to $dest"
