#!/bin/bash
# Runs a question set of the chat on the server and copies the CSV here.
#
#   KESTREL_SSH=user@host scripts/run-question-set.sh <local-folder> [run-set|search-set] [--set=a|dialogs] [--groups=1,7]
#
# run-set     every question goes through search, model and reply check
# search-set  search only, the model is not called
#
# --set=a        data/question-set-a.json: single questions (the default)
# --set=dialogs  data/question-set-dialogs.json: questions inside a conversation
#
# The questions come from the deployed plugin and do not pass the chat address,
# so visitor limits do not apply. Every request is counted in the usage table of
# the plugin. The CSV is written to a temporary file on the server, copied to
# <local-folder> and removed from the server.

set -euo pipefail

: "${KESTREL_SSH:?Set KESTREL_SSH to user@host}"

usage="usage: $0 <local-folder> [run-set|search-set] [--set=a|dialogs] [--groups=1,7]"
out_dir="${1:?$usage}"
mode="${2:-run-set}"
set=a
groups=""
for option in "${@:3}"; do
  case "$option" in
    --set=a|--set=dialogs) set="${option#--set=}" ;;
    --groups=*[!0-9,]*|--groups=) echo "$usage" >&2; exit 2 ;;
    --groups=*) groups="$option" ;;
    *) echo "$usage" >&2; exit 2 ;;
  esac
done

case "$mode" in run-set|search-set) ;; *) echo "mode is run-set or search-set" >&2; exit 2 ;; esac

stamp="$(date -u +%Y-%m-%d-%H%M%S)"
name="set-$set-$mode-$stamp.csv"
remote="/tmp/kestrel-assistant-$stamp-$$.csv"
plugin=/var/www/kestrel/public/wp-content/plugins/kestrel-assistant
mkdir -p "$out_dir"

status=0
# shellcheck disable=SC2029 # The variables are expanded on this side on purpose.
ssh -o ServerAliveInterval=15 "$KESTREL_SSH" "cd /tmp && sudo -u kestrel env WP_CLI_CACHE_DIR=/tmp/wp-cli-kestrel wp --path=/var/www/kestrel/public kestrel-assistant $mode --file='$plugin/data/question-set-$set.json' --out='$remote' $groups" || status=$?
# shellcheck disable=SC2029
ssh "$KESTREL_SSH" "sudo cat '$remote'" > "$out_dir/$name" || true
# shellcheck disable=SC2029
ssh "$KESTREL_SSH" "sudo rm -f '$remote'"
echo "CSV: $out_dir/$name"
exit "$status"
