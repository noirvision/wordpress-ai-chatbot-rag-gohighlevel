<?php
/**
 * Every branch of the queue, on stand-in answers. Nothing leaves the server.
 *
 *   tests/run-on-server.sh queue-branches   (it holds the lock of the queue; not to be started by hand)
 *
 * The clock is a number the script moves forward itself, so the pauses between
 * attempts take no real time. The requests it creates are removed at the end.
 */

if ( ! class_exists( 'Kestrel_Stand_In' ) ) {
	WP_CLI::error( 'The stand-in is not loaded. Without it the queue would call the CRM and Slack. Nothing was run.' );
}
if ( Kestrel_Assistant_Leads::count() > 0 ) {
	WP_CLI::error( 'The table of requests is not empty. This check runs the queue, so it needs an empty table. Nothing was run.' );
}

$failed = 0;
$passed = 0;
$expect = static function ( string $label, bool $ok, string $detail = '' ) use ( &$failed, &$passed ) {
	$ok ? ++$passed : ++$failed;
	WP_CLI::line( ( $ok ? 'ok    ' : 'FAIL  ' ) . $label . ( '' === $detail ? '' : '  ->  ' . $detail ) );
};
$now  = 1900000000;
$n    = 0;
$lead = static function ( array $fields = array() ) use ( &$now, &$n ): int {
	++$n;
	$id = Kestrel_Assistant_Leads::create(
		$fields + array(
			'source'    => 'form',
			'dialog_id' => 0,
			'name'      => 'Branch Check ' . $n,
			'phone'     => '+1970555' . sprintf( '%04d', 9000 + $n ),
			'zip'       => '80525',
			'email'     => '',
			'topic'     => 'Leak repair',
			'message'   => 'Queue check ' . $n,
			'urgent'    => 0,
			'key'       => 'branchcheck-' . $n . '-' . bin2hex( random_bytes( 6 ) ),
		),
		$now
	);
	return (int) $id;
};
$steps = static function ( int $lead_id ): array {
	$out = array();
	foreach ( Kestrel_Assistant_Leads::steps( array( $lead_id ) )[ $lead_id ] ?? array() as $row ) {
		$out[ $row['step'] ] = $row;
	}
	return $out;
};
$show = static function ( int $lead_id ) use ( $steps ): string {
	$parts = array();
	foreach ( $steps( $lead_id ) as $name => $row ) {
		$parts[] = $name . '=' . $row['status'] . '(' . $row['attempts'] . ')';
	}
	return implode( ' ', $parts );
};
$states = static function ( int $lead_id ) use ( $steps ): array {
	return array_map( static function ( $row ) { return $row['status']; }, $steps( $lead_id ) );
};
$run = static function () use ( &$now ): array {
	return Kestrel_Assistant_Queue::run( $now );
};
$log = static function () {
	foreach ( Kestrel_Stand_In::log_lines() as $line ) {
		WP_CLI::line( '        ' . preg_replace( '/^\S+ pid \d+  /', '', $line ) );
	}
};
$begin = static function ( string $title ) use ( &$now ) {
	// Each branch starts without the requests of the one before and with an empty played CRM.
	Kestrel_Stand_In::remove_own();
	delete_option( Kestrel_Assistant_CRM::OPTION );
	Kestrel_Stand_In::reset();
	$now += 100000;
	WP_CLI::line();
	WP_CLI::line( '== ' . $title );
};
$all_done = array( 'contact' => 'done', 'deal' => 'done', 'note' => 'done', 'slack' => 'done' );

/* ---------- 1. success ---------- */
$begin( '1. Success: four steps, each sent once' );
$a   = $lead( array( 'email' => 'branch@mail.example' ) );
$sum = $run();
$log();
$s   = Kestrel_Stand_In::state();
$expect( 'all four steps are done after one run', $all_done === $states( $a ), $show( $a ) . ' | ' . wp_json_encode( $sum ) );
$expect( 'one contact, one deal in the stage "Website Lead", one note, one Slack message', 1 === count( $s['contacts'] ) && 1 === count( $s['deals'] ) && 'stand-in-stage-5' === $s['deals'][0]['pipelineStageId'] && 1 === count( $s['notes'] ) && 1 === count( $s['slack'] ) );
$contact = array_values( $s['contacts'] )[0];
$expect( 'the contact has the source "Website", the tag from the settings and the email', 'Website' === $contact['source'] && array( Kestrel_Assistant_Leads::tag() ) === $contact['tags'] && 'branch@mail.example' === $contact['email'] && 'Branch' === $contact['firstName'], wp_json_encode( array( $contact['source'], $contact['tags'], $contact['firstName'], $contact['lastName'] ) ) );
$expect( 'the Slack message has the link to the contact, because the contact was created first', false !== strpos( $s['slack'][0], '/contacts/detail/' . $contact['id'] . '|' ) );
$expect( 'every request had the timeout of 10 seconds set', count( Kestrel_Stand_In::log_lines() ) === Kestrel_Stand_In::count( 'timeout=10 ' ) );
$expect( 'the ids of the pipeline and of the stage were found by name and kept', 'stand-in-pipeline' === Kestrel_Assistant_CRM::config()['pipeline_id'] && 'stand-in-stage-5' === Kestrel_Assistant_CRM::config()['stage_id'] );
$sum = $run();
$expect( 'a second run finds nothing to do', 0 === $sum['taken'] && 7 === count( Kestrel_Stand_In::log_lines() ), wp_json_encode( $sum ) );

/* ---------- 2. refusal, five attempts, failure, retry ---------- */
$begin( '2. The CRM refuses: five attempts with a growing pause, then "failed", one message about it, then Retry' );
Kestrel_Stand_In::$rules = array( array( 'on' => 'crm', 'reply' => 'refuse' ) );
$b      = $lead();
$pauses = array();
for ( $i = 1; $i <= 5; $i++ ) {
	$sum  = $run();
	$st   = $steps( $b );
	$wait = 'waiting' === $st['contact']['status'] ? strtotime( $st['contact']['next_at'] . ' UTC' ) - $now : null;
	WP_CLI::line( sprintf( '    run %d at +%d s: %s | next attempt in %s | alert %s', $i, $now - 1900200000, $show( $b ), null === $wait ? '-' : $wait . ' s', isset( $st['alert'] ) ? $st['alert']['status'] : 'none' ) );
	if ( null !== $wait ) {
		$pauses[] = $wait;
		// One second before the pause ends nothing is taken.
		$now += $wait - 1;
		$early = $run();
		if ( 0 !== $early['taken'] ) {
			$pauses[] = 'taken early';
		}
		++$now;
	}
}
$log();
$st = $steps( $b );
$s  = Kestrel_Stand_In::state();
$expect( 'the pauses between attempts were 60, 120, 240 and 480 seconds, and nothing was taken before a pause ended', array( 60, 120, 240, 480 ) === $pauses, wp_json_encode( $pauses ) );
$expect( 'the contact failed after exactly five requests to the CRM', 'failed' === $st['contact']['status'] && 5 === (int) $st['contact']['attempts'] && 5 === Kestrel_Stand_In::count( 'GET /contacts/search/duplicate' ), 'error kept: ' . $st['contact']['error'] );
$expect( 'the deal and the note were never sent and failed with the contact', 'failed' === $st['deal']['status'] && 'failed' === $st['note']['status'] && 0 === (int) $st['deal']['attempts'] && 0 === Kestrel_Stand_In::count( '/opportunities' ) && 0 === Kestrel_Stand_In::count( '/notes' ), $st['deal']['error'] );
$expect( 'the Slack message about the request left in the first run, without a link to a contact', 'done' === $st['slack']['status'] && 1 === (int) $st['slack']['attempts'] && false === strpos( $s['slack'][0], '<' ) );
$expect( 'exactly one message about the failure went to Slack, and it names the step', 2 === count( $s['slack'] ) && isset( $st['alert'] ) && 'done' === $st['alert']['status'] && false !== strpos( $s['slack'][1], '"contact" failed after 5 attempts' ), $s['slack'][1] ?? '' );
$now += 3600;
$sum  = $run();
$expect( 'an hour later the queue still does not touch the failed steps', 0 === $sum['taken'] );
Kestrel_Stand_In::$rules = array();
$expect( 'Retry is refused for a step that is done', false === Kestrel_Assistant_Queue::retry( (int) $st['slack']['id'], $now ) );
$expect( 'Retry is refused for the deal alone while the contact is failed: it would wait for ever', false === Kestrel_Assistant_Queue::retry( (int) $st['deal']['id'], $now ) && 'failed' === $steps( $b )['deal']['status'] );
$expect( 'Retry on the contact brings back the contact, the deal and the note', true === Kestrel_Assistant_Queue::retry( (int) $st['contact']['id'], $now ) && array( 'contact' => 'waiting', 'deal' => 'waiting', 'note' => 'waiting', 'slack' => 'done', 'alert' => 'done' ) === $states( $b ), $show( $b ) );
$sum = $run();
$s   = Kestrel_Stand_In::state();
$expect( 'with the CRM back, one run finishes the request; no second Slack message about the request', $all_done + array( 'alert' => 'done' ) === $states( $b ) && 1 === count( $s['contacts'] ) && 1 === count( $s['deals'] ) && 1 === count( $s['notes'] ) && 2 === count( $s['slack'] ), $show( $b ) );

/* ---------- 3. no answer to the note ---------- */
$begin( '3. The note reaches the CRM, but no answer comes in time: "unknown", never repeated by the queue' );
Kestrel_Stand_In::$rules = array( array( 'on' => 'POST /notes/', 'reply' => 'timeout' ) );
$c   = $lead();
$sum = $run();
$log();
$st = $steps( $c );
$expect( 'contact, deal and Slack are done, the note is "unknown"', array( 'contact' => 'done', 'deal' => 'done', 'note' => 'unknown', 'slack' => 'done' ) === $states( $c ), $show( $c ) . ' | ' . $st['note']['error'] );
$expect( 'the note is in the CRM once (the request did arrive)', 1 === count( Kestrel_Stand_In::state()['notes'] ) );
Kestrel_Stand_In::$rules = array();
$taken = 0;
foreach ( array( 60, 600, 86400 ) as $later ) {
	$now   += $later;
	$taken += $run()['taken'];
}
$expect( 'three later runs (a minute, ten minutes, a day) do not send the note again', 0 === $taken && 1 === count( Kestrel_Stand_In::state()['notes'] ) && 1 === Kestrel_Stand_In::count( 'POST /notes/' ) );
$expect( 'no message about a failure was sent: "unknown" is not "failed"', 1 === count( Kestrel_Stand_In::state()['slack'] ) && ! isset( $st['alert'] ) );
$expect( 'Retry, pressed by a person, sends it again', true === Kestrel_Assistant_Queue::retry( (int) $st['note']['id'], $now ) && 1 === $run()['done'] && 'done' === $steps( $c )['note']['status'] && 2 === count( Kestrel_Stand_In::state()['notes'] ) );

/* ---------- 4. no answer to Slack ---------- */
$begin( '4. Slack gives no answer in time: "unknown", not repeated' );
Kestrel_Stand_In::$rules = array( array( 'on' => 'slack', 'reply' => 'timeout' ) );
$d = $lead();
$run();
$now += 86400;
$again = $run();
$expect( 'the Slack step is "unknown" and a later run leaves it alone', 'unknown' === $steps( $d )['slack']['status'] && 0 === $again['taken'] && 1 === Kestrel_Stand_In::count( 'slack' ), $show( $d ) );

/* ---------- 5. Slack refuses ---------- */
$begin( '5. Slack refuses five times: "failed", and no message about the failure (the failure is in Slack itself)' );
Kestrel_Stand_In::$rules = array( array( 'on' => 'slack', 'reply' => 'http 500' ) );
$e = $lead();
for ( $i = 1; $i <= 5; $i++ ) {
	$run();
	$now += 500;
}
$st = $steps( $e );
$expect( 'Slack failed after five attempts; the CRM steps are done; there is no "alert" row', 'failed' === $st['slack']['status'] && 5 === (int) $st['slack']['attempts'] && 5 === Kestrel_Stand_In::count( 'slack' ) && 'done' === $st['note']['status'] && ! isset( $st['alert'] ), $show( $e ) . ' | ' . $st['slack']['error'] );

/* ---------- 6. no answer to the contact and to the deal ---------- */
$begin( '6. No answer when the contact and the deal are created: both are repeated, and the search keeps them single' );
Kestrel_Stand_In::$rules = array(
	array( 'on' => 'POST /contacts', 'reply' => 'timeout', 'times' => 1 ),
	array( 'on' => 'POST /opportunities/', 'reply' => 'timeout', 'times' => 1 ),
);
$f = $lead();
$run();
$first = $show( $f );
$now  += 61;
$run();
$second = $show( $f );
$now   += 61;
$run();
$log();
$s = Kestrel_Stand_In::state();
$expect( 'run 1: the contact waits again (not "unknown"), the Slack message is sent without waiting', 0 === strpos( $first, 'contact=waiting(1) deal=waiting(0) note=waiting(0) slack=done(1)' ), $first );
$expect( 'run 2: the contact is found by the search, the deal waits again', 0 === strpos( $second, 'contact=done(2) deal=waiting(1) note=done(1)' ), $second );
$expect( 'run 3: everything is done; one contact and one deal exist', $all_done === $states( $f ) && 1 === count( $s['contacts'] ) && 1 === count( $s['deals'] ), $show( $f ) );

/* ---------- 7. a run that died ---------- */
$begin( '7. A run died and left steps "working": after five minutes contact and deal are repeated, note and Slack become "unknown"' );
$g = $lead();
$h = $lead();
global $wpdb;
$table = Kestrel_Assistant_DB::table( 'lead_steps' );
$expect( 'the steps are taken (as a run would take them) and then left', Kestrel_Assistant_Queue::claim( (int) $steps( $g )['contact']['id'], $now ) && Kestrel_Assistant_Queue::claim( (int) $steps( $g )['slack']['id'], $now ) );
// Request h: contact and deal done, the note left "working".
$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'done', result = 'found seed-x' WHERE lead_id = %d AND step IN ('contact', 'deal')", $h ) ); // phpcs:ignore
$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'done' WHERE lead_id = %d AND step = 'slack'", $h ) ); // phpcs:ignore
Kestrel_Assistant_Queue::claim( (int) $steps( $h )['note']['id'], $now );
$now += 299;
$sum  = $run();
$expect( 'after 4 min 59 s the left steps are not touched', 0 === $sum['recovered'] && 'working' === $steps( $g )['contact']['status'] && 'working' === $steps( $h )['note']['status'], $show( $g ) . ' / ' . $show( $h ) );
$now += 2;
$sum  = $run();
$st   = $steps( $g );
$expect( 'after 5 min: three left steps are found', 3 === $sum['recovered'], wp_json_encode( $sum ) );
$expect( 'the contact was repeated in the same run and is done, with the deal and the note after it', 'done' === $st['contact']['status'] && 2 === (int) $st['contact']['attempts'] && 'done' === $st['deal']['status'] && 'done' === $st['note']['status'], $show( $g ) );
$expect( 'the Slack message is "unknown" and was not sent', 'unknown' === $st['slack']['status'] && 0 === Kestrel_Stand_In::count( 'slack' ), $st['slack']['error'] );
$expect( 'the note of the other request is "unknown" and was not sent', 'unknown' === $steps( $h )['note']['status'] && 1 === Kestrel_Stand_In::count( 'POST /notes/' ) );

/* ---------- 8. existing contact with a deal ---------- */
$begin( '8. The contact is already in the CRM and has a deal: nothing of it is changed, no second deal, one note' );
$seed   = Kestrel_Stand_In::seed_contact( '+19705559999', array( 'firstName' => 'Ellen', 'lastName' => 'Hartley', 'email' => 'ellen@mail.example', 'tags' => array( 'voice-agent', 'inspection' ) ), 1 );
$before = Kestrel_Stand_In::state()['contacts']['+19705559999'];
$k      = $lead( array( 'name' => 'Ellen H.', 'phone' => '+19705559999', 'urgent' => 1 ) );
$run();
$log();
$s  = Kestrel_Stand_In::state();
$st = $steps( $k );
$expect( 'all four steps are done', $all_done === $states( $k ), $show( $k ) );
$expect( 'the contact was found, not created; its name, email and tags are as before', 'found ' . $seed === $st['contact']['result'] && $before === $s['contacts']['+19705559999'] && 1 === count( $s['contacts'] ) && 0 === Kestrel_Stand_In::count( 'POST /contacts' ) );
$expect( 'no second deal: the existing one was found', 1 === count( $s['deals'] ) && 0 === strpos( $st['deal']['result'], 'found seed-deal-' ) && 0 === Kestrel_Stand_In::count( 'POST /opportunities' ) );
$expect( 'one note on that contact; the Slack message is marked urgent and links to it', 1 === count( $s['notes'] ) && $seed === $s['notes'][0]['contactId'] && 0 === strpos( $s['slack'][0], '*URGENT*' ) && false !== strpos( $s['slack'][0], $seed . '|' ) );
$expect( 'no PUT, no PATCH and no upsert was sent in any branch so far', array() === $s['forbidden'] && 0 === Kestrel_Stand_In::count( 'PUT ' ) + Kestrel_Stand_In::count( 'PATCH ' ) + Kestrel_Stand_In::count( 'upsert' ) );

/* ---------- 9. duplicate refusal on creation ---------- */
$begin( '9. The search misses the contact, the creation is refused with 400 "already exists": the id from the refusal is taken' );
$seed = Kestrel_Stand_In::seed_contact( '+19705558888', array( 'firstName' => 'Old', 'lastName' => 'Client', 'tags' => array( 'old' ) ) );
// The search answers "not found" once, as if its index were behind.
Kestrel_Stand_In::$rules = array( array( 'on' => 'GET /contacts/search/duplicate', 'reply' => 'http 200', 'times' => 1 ) );
$m = $lead( array( 'phone' => '+19705558888' ) );
$run();
$log();
$st = $steps( $m );
$expect( 'the contact step is done on the first attempt with the id of the existing contact', 'done' === $st['contact']['status'] && 1 === (int) $st['contact']['attempts'] && 'found ' . $seed === $st['contact']['result'] && 1 === Kestrel_Stand_In::count( 'duplicate' . "\n" ) + Kestrel_Stand_In::count( '->  400  duplicate' ), $show( $m ) );
$expect( 'the deal and the note went to that contact', $all_done === $states( $m ) && $seed === Kestrel_Stand_In::state()['notes'][0]['contactId'] );

/* ---------- 10. urgent, chat, the missing stage ---------- */
$begin( '10. An urgent request gets the "urgent" tag; a request from the chat carries the conversation in its note' );
$dialog_token = bin2hex( random_bytes( 16 ) );
$dialog_id    = Kestrel_Assistant_Dialogs::row_id( $dialog_token );
Kestrel_Assistant_Dialogs::add_exchange( $dialog_id, 'Water is coming through my <b>ceiling</b>', Kestrel_Assistant_Texts::get( 'urgent' ), 'urgent', array(), 900 );
$u = $lead( array( 'urgent' => 1, 'source' => 'chat', 'dialog_id' => $dialog_id ) );
$run();
$s       = Kestrel_Stand_In::state();
$contact = array_values( $s['contacts'] )[0];
$expect( 'the new contact has the tag from the settings and "urgent"', array( Kestrel_Assistant_Leads::tag(), 'urgent' ) === $contact['tags'], wp_json_encode( $contact['tags'] ) );
$expect( 'the note has the conversation, with the HTML of the visitor escaped', false !== strpos( $s['notes'][0]['body'], 'Visitor: Water is coming through my &lt;b&gt;ceiling&lt;/b&gt;' ) && false !== strpos( $s['notes'][0]['body'], 'Nora: Please stay away' ) && false !== strpos( $s['notes'][0]['body'], 'Urgent: yes' ) );
WP_CLI::line( '        note as sent: ' . str_replace( "\n", ' / ', $s['notes'][0]['body'] ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Kestrel_Assistant_DB::table( 'messages' ) . ' WHERE dialog_id = %d', $dialog_id ) ); // phpcs:ignore
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Kestrel_Assistant_DB::table( 'dialogs' ) . ' WHERE id = %d', $dialog_id ) ); // phpcs:ignore

/* ---------- 11. the deal fails after the contact is done ---------- */
$begin( '11. The contact is done, the deal is refused five times: the note still goes, one message about the failure' );
Kestrel_Stand_In::$rules = array( array( 'on' => 'GET /opportunities/search', 'reply' => 'http 503' ) );
$v = $lead();
for ( $i = 1; $i <= 5; $i++ ) {
	$run();
	$now += 500;
}
$st = $steps( $v );
$s  = Kestrel_Stand_In::state();
$expect( 'the deal failed, the note and the contact are done', 'failed' === $st['deal']['status'] && 'done' === $st['note']['status'] && 'done' === $st['contact']['status'], $show( $v ) . ' | ' . $st['deal']['error'] );
$expect( 'one message about the failure, naming the deal', 2 === count( $s['slack'] ) && false !== strpos( $s['slack'][1], '"deal" failed' ) );

/* ---------- 12. removal after 30 days ---------- */
$begin( '12. A request whose steps are all done is removed 30 days after it came; failed, unknown and waiting ones stay' );
$made = array();
foreach ( array( 'done', 'failed', 'unknown', 'waiting' ) as $kind ) {
	$made[ $kind ] = $lead( array( 'name' => 'Keep Check' ) );
	$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'done' WHERE lead_id = %d", $made[ $kind ] ) ); // phpcs:ignore
	$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s WHERE lead_id = %d AND step = 'note'", $kind, $made[ $kind ] ) ); // phpcs:ignore
}
$expect( 'on day 30 to the second nothing is removed', 0 === Kestrel_Assistant_Leads::cleanup( $now + 30 * DAY_IN_SECONDS ) && 4 === Kestrel_Assistant_Leads::count() );
$expect( 'a second later the finished request goes with its four steps, the other three stay', 1 === Kestrel_Assistant_Leads::cleanup( $now + 30 * DAY_IN_SECONDS + 1 ) && null === Kestrel_Assistant_Leads::get( $made['done'] ) && array() === $steps( $made['done'] ) && 3 === Kestrel_Assistant_Leads::count() && 4 === count( $steps( $made['failed'] ) ) );
$expect( 'the removal hangs on the daily event of the plugin, which is scheduled', false !== has_action( Kestrel_Assistant_Dialogs::CLEANUP_HOOK, array( 'Kestrel_Assistant_Leads', 'cleanup' ) ) && false !== wp_next_scheduled( Kestrel_Assistant_Dialogs::CLEANUP_HOOK ) );

/* ---------- clean up ---------- */
Kestrel_Stand_In::remove_own();
delete_option( Kestrel_Assistant_CRM::OPTION );
WP_CLI::line();
WP_CLI::line( sprintf( 'queue branches: %d passed, %d failed; requests left in the table: %d', $passed, $failed, Kestrel_Assistant_Leads::count() ) );
if ( $failed ) {
	WP_CLI::halt( 1 );
}
