<?php
/**
 * Part of tests/on-server/queue-two-runs.sh: empties the played CRM and the table of
 * requests, and stores the given number of new requests.
 */

if ( ! class_exists( 'Kestrel_Stand_In' ) ) {
	WP_CLI::error( 'The stand-in is not loaded. Nothing was run.' );
}
global $wpdb;
$mine  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Kestrel_Assistant_DB::table( 'leads' ) . " WHERE request_key LIKE 'tworuns-%'" ); // phpcs:ignore
if ( Kestrel_Assistant_Leads::count() !== $mine ) {
	WP_CLI::error( 'The table of requests holds requests that are not of this check. Nothing was run.' );
}
Kestrel_Stand_In::remove_own();
delete_option( Kestrel_Assistant_CRM::OPTION );
Kestrel_Stand_In::reset();
// The ids of the pipeline are found once here, so both runs start from the same state.
Kestrel_Assistant_CRM::setup();
Kestrel_Stand_In::reset();

$count = max( 1, (int) ( $args[0] ?? 3 ) );
for ( $i = 1; $i <= $count; $i++ ) {
	Kestrel_Assistant_Leads::create(
		array(
			'source'    => 'form',
			'dialog_id' => 0,
			'name'      => 'Two Runs ' . $i,
			'phone'     => '+1970555' . sprintf( '%04d', 9100 + $i ),
			'zip'       => '80525',
			'email'     => '',
			'topic'     => 'Other question',
			'message'   => 'Two runs at once, request ' . $i,
			'urgent'    => 0,
			'key'       => 'tworuns-' . $i . '-' . bin2hex( random_bytes( 6 ) ),
		)
	);
}
WP_CLI::line( "    stored $count requests, " . ( 4 * $count ) . ' steps waiting' );
