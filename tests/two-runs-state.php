<?php
/**
 * Part of tests/on-server/queue-two-runs.sh: shows what the two runs left, or
 * ("clean") removes the requests of the check.
 */

if ( ! class_exists( 'Kestrel_Stand_In' ) ) {
	WP_CLI::error( 'The stand-in is not loaded. Nothing was run.' );
}
global $wpdb;
if ( 'clean' === ( $args[0] ?? '' ) ) {
	Kestrel_Stand_In::remove_own();
	delete_option( Kestrel_Assistant_CRM::OPTION );
	WP_CLI::line( '    requests of the check removed; requests left in the table: ' . Kestrel_Assistant_Leads::count() );
	return;
}
$want   = (int) ( $args[0] ?? 3 );
$state  = Kestrel_Stand_In::state();
$counts = Kestrel_Assistant_Queue::counts();
$most   = (int) $wpdb->get_var( 'SELECT MAX(attempts) FROM ' . Kestrel_Assistant_DB::table( 'lead_steps' ) ); // phpcs:ignore
$ok     = $want === count( $state['contacts'] ) && $want === count( $state['deals'] ) && $want === count( $state['notes'] ) && $want === count( $state['slack'] ) && 4 * $want === $counts['done'] && 1 === $most;
WP_CLI::line( sprintf( '%s  in the played CRM: %d contacts, %d deals, %d notes; Slack messages: %d; steps done: %d of %d; most attempts on one step: %d', $ok ? 'ok   ' : 'FAIL ', count( $state['contacts'] ), count( $state['deals'] ), count( $state['notes'] ), count( $state['slack'] ), $counts['done'], 4 * $want, $most ) );
if ( ! $ok ) {
	WP_CLI::halt( 1 );
}
