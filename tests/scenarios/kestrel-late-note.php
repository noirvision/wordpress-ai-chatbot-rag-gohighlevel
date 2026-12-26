<?php
/**
 * Not a part of the plugin. Put into wp-content/mu-plugins for one scenario: the CRM
 * gets the note, but its answer comes after the timeout.
 *
 * The real request is sent from this same PHP process straight to the CRM over TLS,
 * as the plugin would send it: the token passes through no other program and is not
 * written anywhere. The answer is held back until the timeout of the plugin has
 * passed, and the plugin gets the error cURL gives in that case. The status and the
 * id of the note go to /tmp/kestrel-run/late-note.json, for the count and the clean-up.
 */
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		static $inside = false;
		if ( $inside || 'POST' !== strtoupper( (string) ( $args['method'] ?? '' ) ) || 'https://services.leadconnectorhq.com/notes/' !== $url ) {
			return $pre;
		}
		$started  = microtime( true );
		$timeout  = (float) $args['timeout'];
		$inside   = true;
		$response = wp_remote_request( $url, $args );
		$inside   = false;
		$data     = is_wp_error( $response ) ? array() : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$record   = array(
			'code'     => is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ),
			'id'       => (string) ( $data['id'] ?? ( $data['note']['id'] ?? '' ) ),
			'answered' => round( microtime( true ) - $started, 2 ),
		);
		$left = $timeout + 1 - ( microtime( true ) - $started );
		if ( $left > 0 ) {
			usleep( (int) ( 1000000 * $left ) );
		}
		$record['returned'] = round( microtime( true ) - $started, 2 );
		file_put_contents( '/tmp/kestrel-run/late-note.json', (string) wp_json_encode( $record ) . "\n", FILE_APPEND | LOCK_EX );
		return new WP_Error( 'http_request_failed', sprintf( 'cURL error 28: Operation timed out after %d milliseconds with 0 bytes received', 1000 * $timeout + 1 ) );
	},
	10,
	3
);
