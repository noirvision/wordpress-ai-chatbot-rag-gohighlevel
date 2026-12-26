# Sourced by the checks of this folder, before they store anything.
#
# The cron of the site sends every stored request to the real CRM and to Slack, under
# this lock. While a check holds it, no run of that cron can start. The lock is kept
# until the check has removed its own requests: it goes with the last process of the
# check. The ids of the CRM found by the site are put back as they were.
#
#   source lock.sh <beginning of the keys of this check>
own_keys="$1"
export KESTREL_OWN_KEYS="$own_keys"
queue_lock=/tmp/kestrel-assistant-queue.lock
exec 9>>"$queue_lock"
if ! flock -w "${KESTREL_LOCK_WAIT:-20}" 9; then
	echo "The lock of the request queue ($queue_lock) is taken by another process. Nothing was stored, nothing was run. Try again in a minute."
	exit 75
fi
site=(wp --path=/var/www/kestrel/public)
crm_before="$("${site[@]}" option get kestrel_assistant_crm --format=json 2>/dev/null)" || crm_before=""
work_dir=""

finish() {
	local status=$?
	trap - EXIT
	"${site[@]}" eval 'global $wpdb; $l = Kestrel_Assistant_DB::table( "leads" ); $s = Kestrel_Assistant_DB::table( "lead_steps" ); $own = $wpdb->esc_like( getenv( "KESTREL_OWN_KEYS" ) ) . "%"; $wpdb->query( $wpdb->prepare( "DELETE s FROM $s s INNER JOIN $l l ON l.id = s.lead_id WHERE l.request_key LIKE %s", $own ) ); $wpdb->query( $wpdb->prepare( "DELETE FROM $l WHERE request_key LIKE %s", $own ) ); $left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $l WHERE request_key LIKE %s", $own ) ); echo "requests of this check left: $left\n"; exit( $left ? 1 : 0 );' || status=1
	if [ -n "$crm_before" ]; then
		printf '%s' "$crm_before" | "${site[@]}" option update kestrel_assistant_crm --format=json --autoload=no > /dev/null || status=1
	else
		"${site[@]}" option delete kestrel_assistant_crm > /dev/null 2>&1 || true
	fi
	[ -z "$work_dir" ] || rm -rf "$work_dir"
	exit "$status"
}
trap finish EXIT
trap 'exit 143' TERM INT HUP
