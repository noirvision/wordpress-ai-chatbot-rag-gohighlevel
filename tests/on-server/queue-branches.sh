#!/bin/bash
# Runs on the server. See ../run-on-server.sh.
set -euo pipefail
tests="$1"
source "$tests/on-server/lock.sh" branchcheck-
dir="$(mktemp -d /tmp/kestrel-stand-in.XXXXXX)"
work_dir="$dir"
export KESTREL_STAND_IN_DIR="$dir"
wp --path=/var/www/kestrel/public --require="$tests/stand-in/http-stand-in.php" eval-file "$tests/queue-branches.php"
