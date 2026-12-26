#!/bin/bash
# Runs on the server. See ../run-on-server.sh.
#
# Two runs of the queue at the same moment, and two processes taking the same step.
# The stand-in answers every request after a pause, so the runs really overlap.
set -euo pipefail
tests="$1"
source "$tests/on-server/lock.sh" tworuns-
dir="$(mktemp -d /tmp/kestrel-stand-in.XXXXXX)"
work_dir="$dir"
export KESTREL_STAND_IN_DIR="$dir"
wp=(wp --path=/var/www/kestrel/public --require="$tests/stand-in/http-stand-in.php")
slow='[{"on":"crm","sleep":0.4},{"on":"slack","sleep":0.4}]'
fail=0
check() { if [ "$2" = "$3" ]; then echo "ok    $1  ->  $2"; else echo "FAIL  $1  ->  got $2, expected $3"; fail=1; fi; }
count() { grep -c -- "$1" "$dir/requests.log" || true; }

"${wp[@]}" eval-file "$tests/two-runs-setup.php" 3

echo
echo "== A. Two runs started together, without flock: the conditional UPDATE alone"
KESTREL_STAND_IN_RULES="$slow" "${wp[@]}" kestrel-assistant queue > "$dir/run-a1.txt" 2>&1 &
p1=$!
KESTREL_STAND_IN_RULES="$slow" "${wp[@]}" kestrel-assistant queue > "$dir/run-a2.txt" 2>&1 &
p2=$!
s1=0; wait "$p1" || s1=$?
s2=0; wait "$p2" || s2=$?
echo "    run 1 (exit $s1): $(cat "$dir/run-a1.txt")"
echo "    run 2 (exit $s2): $(cat "$dir/run-a2.txt")"
echo "    processes that sent requests: $(sed -E 's/^[^ ]+ (pid [0-9]+).*/\1/' "$dir/requests.log" | sort | uniq -c | tr '\n' ' ')"
check "both runs really worked at the same time (each sent requests)" "$(sed -E 's/^[^ ]+ (pid [0-9]+).*/\1/' "$dir/requests.log" | sort -u | wc -l | tr -d ' ')" 2
check "contacts created" "$(count 'POST /contacts ')" 3
check "deals created" "$(count 'POST /opportunities/ ')" 3
check "notes created" "$(count 'POST /notes/ ')" 3
check "Slack messages sent" "$(count ' slack ')" 3
"${wp[@]}" eval-file "$tests/two-runs-state.php" 3

echo
echo "== B. The same under flock, as the system cron starts it: the second run does not start"
"${wp[@]}" eval-file "$tests/two-runs-setup.php" 3
lock="$dir/queue.lock"
KESTREL_STAND_IN_RULES="$slow" flock -n "$lock" "${wp[@]}" kestrel-assistant queue > "$dir/run-b1.txt" 2>&1 &
p1=$!
sleep 1.5
s2=0
KESTREL_STAND_IN_RULES="$slow" flock -n "$lock" "${wp[@]}" kestrel-assistant queue > "$dir/run-b2.txt" 2>&1 || s2=$?
s1=0; wait "$p1" || s1=$?
echo "    run 1 (exit $s1): $(cat "$dir/run-b1.txt")"
echo "    run 2 (exit $s2): $(cat "$dir/run-b2.txt" | head -c 300)"
check "the second run was turned away by flock (exit code 1, no output)" "$s2:$(wc -c < "$dir/run-b2.txt" | tr -d ' ')" "1:0"
check "only one process sent requests" "$(sed -E 's/^[^ ]+ (pid [0-9]+).*/\1/' "$dir/requests.log" | sort -u | wc -l | tr -d ' ')" 1
check "contacts created" "$(count 'POST /contacts ')" 3
check "notes created" "$(count 'POST /notes/ ')" 3
check "Slack messages sent" "$(count ' slack ')" 3
"${wp[@]}" eval-file "$tests/two-runs-state.php" 3

echo
echo "== C. Two processes take the same step at the same moment, 20 steps one after another"
"${wp[@]}" eval-file "$tests/two-runs-setup.php" 5
start=$(( $(date +%s) + 4 ))
KESTREL_RACE_START="$start" "${wp[@]}" eval-file "$tests/claim-race.php" > "$dir/race-1.txt" 2>&1 &
p1=$!
KESTREL_RACE_START="$start" "${wp[@]}" eval-file "$tests/claim-race.php" > "$dir/race-2.txt" 2>&1 &
p2=$!
wait "$p1" || true
wait "$p2" || true
echo "    process 1: $(cat "$dir/race-1.txt")"
echo "    process 2: $(cat "$dir/race-2.txt")"
won1=$(grep -o 'took [0-9]*' "$dir/race-1.txt" | grep -o '[0-9]*')
won2=$(grep -o 'took [0-9]*' "$dir/race-2.txt" | grep -o '[0-9]*')
check "every one of the 20 steps was taken by exactly one process" "$(( won1 + won2 ))" 20
both=$(cat "$dir/race-1.txt" "$dir/race-2.txt" | grep -o 'ids: [0-9 ]*' | sed 's/ids: //' | tr ' ' '\n' | grep -v '^$' | sort | uniq -d | wc -l | tr -d ' ')
check "steps taken by both processes" "$both" 0
"${wp[@]}" eval-file "$tests/two-runs-state.php" clean

echo
[ "$fail" = 0 ] && echo "two runs: all checks passed" || { echo "two runs: SOME CHECKS FAILED"; exit 1; }
