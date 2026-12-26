#!/bin/bash
# Runs on the server. See ../run-on-server.sh.
#
# Every rule of a submission, checked with a request that breaks it. The requests go
# to the REST API of the site through the web server, from 127.0.0.1, each with an
# address of its own in X-Forwarded-For: the limits count that address. The queue is
# not run, and its lock is held so that the cron of the site cannot run it either:
# nothing is sent to the CRM or to Slack. The requests stored by this check are
# removed before the lock goes.
set -euo pipefail
source "$1/on-server/lock.sh" formcheck-
wp=(wp --path=/var/www/kestrel/public)
home="$("${wp[@]}" option get home)"
host="${home#https://}"
api="https://$host/wp-json/kestrel-assistant/v1"
fail=0
run="formcheck-$(date +%s)"

call() { # call <path> <json>  ->  prints "<status> <body>"
	curl -sS -m 20 --resolve "$host:443:127.0.0.1" -H "X-Forwarded-For: 203.0.113.$(( RANDOM % 250 + 1 ))" -o /tmp/"$run".body -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data "$2" "$api/$1"
	printf ' %s\n' "$(cat /tmp/"$run".body)"
	rm -f /tmp/"$run".body
}
token() { call form-token '{}' | sed -E 's/.*"token":"([^"]+)".*/\1/'; }
stored() { "${wp[@]}" eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Kestrel_Assistant_DB::table( "leads" ) ) . "/" . (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Kestrel_Assistant_DB::table( "lead_steps" ) );'; }
body() { # body <token> <key> [field=value ...]  ->  JSON of a good submission with the given fields replaced
	python3 - "$@" <<'PY'
import json, sys
d = {"token": sys.argv[1], "key": sys.argv[2], "name": "Form Check", "phone": "970-555-0131", "zip": "80525", "email": "", "topic": "Leak repair", "message": "Checking the form rules.", "urgent": False, "consent": True, "website": ""}
for pair in sys.argv[3:]:
    k, v = pair.split("=", 1)
    d[k] = {"true": True, "false": False}.get(v, v)
print(json.dumps(d))
PY
}
check() { # check <label> <got> <expected substring>
	if printf '%s' "$2" | grep -qF -- "$3"; then echo "ok    $1"; else echo "FAIL  $1"; fail=1; fi
	echo "          $(printf '%s' "$2" | cut -c1-260)"
}
same() { if [ "$2" = "$3" ]; then echo "ok    $1  ->  $2"; else echo "FAIL  $1  ->  got $2, expected $3"; fail=1; fi; }

start="$(stored)"
echo "requests/steps stored before the check: $start"
[ "$start" = "0/0" ] || { echo "The table of requests is not empty. Nothing was run."; exit 1; }

echo
echo "== Token"
head="$(curl -sS -m 20 --resolve "$host:443:127.0.0.1" -o /dev/null -D - -X POST "$api/form-token" | tr -d '\r' | grep -iE '^(HTTP|cache-control|set-cookie)' | tr '\n' ' ')"
check "the token comes in a reply that is not cached and sets no cookie" "$head" "cache-control: no-store"
case "$head" in *set-cookie*) echo "FAIL  a cookie was set"; fail=1 ;; esac
t="$(token)"
check "no token: refused with 403" "$(call lead "$(body '' "$run-notoken-000000")")" '403 {"code":"kestrel_assistant_bad_token"'
forged="${t%.*}.$(printf '%064d' 0)"
check "a token with another signature: refused with 403" "$(call lead "$(body "$forged" "$run-forged-000000")")" '403 {"code":"kestrel_assistant_bad_token"'
moved="$(printf '%s' "$t" | awk -F. '{print $1 "." $2-60 "." $3}')"
check "a token with its time moved back a minute: refused with 403 (the time is signed)" "$(call lead "$(body "$moved" "$run-moved-0000000")")" '403 {"code":"kestrel_assistant_bad_token"'
dialog="$(call dialog '{}' | sed -E 's/.*"dialog":"([^"]+)".*/\1/')"
check "the identifier of a chat conversation used as a form token: refused with 403" "$(call lead "$(body "$dialog" "$run-dialog-000000")")" '403 {"code":"kestrel_assistant_bad_token"'
fresh="$(token)"
check "a good form sent at once, less than 3 seconds after the token: refused with 403" "$(call lead "$(body "$fresh" "$run-toosoon-00000")")" '403 {"code":"kestrel_assistant_too_soon"'
same "nothing was stored by the refused submissions" "$(stored)" "0/0"

sleep 3.5   # the tokens taken above are now older than 3 seconds

echo
echo "== Trap field"
check "the trap field is filled: the usual confirmation" "$(call lead "$(body "$t" "$run-trap-00000000" website=http://spam.example)")" '200 {"status":"ok","text":"Thanks'
same "and no request is stored" "$(stored)" "0/0"

echo
echo "== Phone"
for phone in '555-0131' '970-555-013' '+44 20 7946 0958' '970-555-0131 ext 5' 'call me'; do
	check "phone \"$phone\": the \"phone_invalid\" text, on the phone field" "$(call lead "$(body "$t" "$run-phone-0000000" "phone=$phone")")" '200 {"status":"invalid","errors":{"phone":"Please enter a 10-digit US phone number."}}'
done
same "no request is stored" "$(stored)" "0/0"

echo
echo "== ZIP code"
check "ZIP 80517 (Estes Park): the \"out_of_zone\" text" "$(call lead "$(body "$t" "$run-zone-00000000" zip=80517)")" '200 {"status":"out_of_zone","text":"Sorry, we don'
check "ZIP 8052: asked for five digits" "$(call lead "$(body "$t" "$run-zip-000000000" zip=8052)")" '200 {"status":"invalid","errors":{"zip":"Please enter a 5-digit ZIP code."}}'
same "no request is stored" "$(stored)" "0/0"

echo
echo "== Other fields"
check "no consent" "$(call lead "$(body "$t" "$run-consent-00000" consent=false)")" '"errors":{"consent":'
check "empty name and message, unknown topic, broken email" "$(call lead "$(body "$t" "$run-fields-000000" name= message= topic=Gutters email=nobody)")" '"errors":{"name":"Please fill in this field.","email":"Please enter a valid email address or leave this field empty.","topic":"Please choose a topic.","message":"Please fill in this field."}'
check "no key of the submission: refused with 400" "$(call lead "$(body "$t" "")")" '400 {"code":"kestrel_assistant_bad_key"'
check "a body that is not JSON: refused" "$(call lead 'name=x&phone=y')" '{"code":'
same "no request is stored" "$(stored)" "0/0"

echo
echo "== A good submission, and the same one again"
good="$(body "$t" "$run-good-00000000" 'phone=(970) 555-0131' 'name=Form <b>Check</b>' email=form.check@mail.example urgent=true)"
check "accepted: the \"form_ok\" text" "$(call lead "$good")" '200 {"status":"ok","text":"Thanks'
same "one request with four steps is stored" "$(stored)" "1/4"
check "the same key again: the same confirmation" "$(call lead "$good")" '200 {"status":"ok","text":"Thanks'
check "the same key with other fields: the same confirmation" "$(call lead "$(body "$t" "$run-good-00000000" name=Somebody zip=80521)")" '200 {"status":"ok","text":"Thanks'
same "still one request with four steps" "$(stored)" "1/4"
# Two at the same moment with one new key.
twin="$(body "$t" "$run-twin-00000000")"
call lead "$twin" > /tmp/"$run".a & pa=$!
call lead "$twin" > /tmp/"$run".b & pb=$!
wait "$pa" "$pb"
check "two submissions with one key at the same moment: both get the confirmation" "$(cat /tmp/"$run".a) | $(cat /tmp/"$run".b)" '"status":"ok"'
rm -f /tmp/"$run".a /tmp/"$run".b
same "and one more request is stored, not two" "$(stored)" "2/8"
echo "          stored as: $("${wp[@]}" eval 'global $wpdb; foreach ( $wpdb->get_results( "SELECT l.*, (SELECT GROUP_CONCAT(CONCAT(s.step, \"=\", s.status) ORDER BY s.id SEPARATOR \" \") FROM " . Kestrel_Assistant_DB::table( "lead_steps" ) . " s WHERE s.lead_id = l.id) AS steps FROM " . Kestrel_Assistant_DB::table( "leads" ) . " l ORDER BY l.id", ARRAY_A ) as $r ) { echo wp_json_encode( array( $r["source"], $r["name"], $r["phone"], $r["zip"], $r["email"], $r["topic"], (int) $r["urgent"], $r["steps"] ) ) . " "; }')"

echo
echo "== Other forms of the address"
check "?rest_route= is refused by the web server" "$(curl -sS -m 20 --resolve "$host:443:127.0.0.1" -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data "$good" "https://$host/?rest_route=/kestrel-assistant/v1/lead")" '403'
check "GET is not accepted" "$(curl -sS -m 20 --resolve "$host:443:127.0.0.1" -o /dev/null -w '%{http_code}' "$api/lead")" '404'

echo
"${wp[@]}" eval 'global $wpdb; $l = Kestrel_Assistant_DB::table( "leads" ); $s = Kestrel_Assistant_DB::table( "lead_steps" ); echo "          attempts to send the requests of this check: " . (int) $wpdb->get_var( "SELECT SUM(s.attempts) FROM $s s INNER JOIN $l l ON l.id = s.lead_id WHERE l.request_key LIKE \"formcheck-%\"" ) . "\n";'
"${wp[@]}" eval 'global $wpdb; $l = Kestrel_Assistant_DB::table( "leads" ); $s = Kestrel_Assistant_DB::table( "lead_steps" ); $wpdb->query( "DELETE s FROM $s s INNER JOIN $l l ON l.id = s.lead_id WHERE l.request_key LIKE \"formcheck-%\"" ); $wpdb->query( "DELETE FROM $l WHERE request_key LIKE \"formcheck-%\"" );'
same "the requests of this check are removed" "$(stored)" "0/0"
[ "$fail" = 0 ] && echo "form rules: all checks passed" || { echo "form rules: SOME CHECKS FAILED"; exit 1; }
