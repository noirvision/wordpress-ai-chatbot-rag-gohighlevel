<?php
/**
 * Part of tests/on-server/queue-two-runs.sh. Two processes run this file with the
 * same KESTREL_RACE_START. Each waits for the same moment and then tries to take
 * the same step; this is repeated for every waiting step. Nothing is sent.
 */

if ( ! class_exists( 'Kestrel_Stand_In' ) ) {
	WP_CLI::error( 'The stand-in is not loaded. Nothing was run.' );
}
global $wpdb;
$start = (float) getenv( 'KESTREL_RACE_START' );
$ids   = array_map( 'intval', $wpdb->get_col( 'SELECT id FROM ' . Kestrel_Assistant_DB::table( 'lead_steps' ) . " WHERE status = 'waiting' ORDER BY id ASC" ) ); // phpcs:ignore
$took  = array();
foreach ( $ids as $i => $id ) {
	$at = $start + 0.15 * $i;
	while ( microtime( true ) < $at ) {
		usleep( 200 );
	}
	if ( Kestrel_Assistant_Queue::claim( $id ) ) {
		$took[] = $id;
	}
}
WP_CLI::line( sprintf( 'pid %d tried %d steps, took %d, ids: %s', getmypid(), count( $ids ), count( $took ), implode( ' ', $took ) ) );
