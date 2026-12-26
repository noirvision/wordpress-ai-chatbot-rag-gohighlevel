<?php
/**
 * Not a part of the plugin. Put into wp-content/mu-plugins for the time of a run.
 *
 * Writes one line per request to the CRM or to Slack: time, method, path, status.
 * Ids in a path are cut. No header, no body, no query and no webhook address is written.
 */
add_action(
	'http_api_debug',
	static function ( $response, $context, $class, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$dir  = '/tmp/kestrel-run';
		if ( ! in_array( $host, array( 'services.leadconnectorhq.com', 'hooks.slack.com' ), true ) || ! is_dir( $dir ) ) {
			return;
		}
		$path = 'hooks.slack.com' === $host ? 'slack-webhook' : (string) preg_replace( '~/[A-Za-z0-9]{16,}~', '/{id}', (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$code = is_wp_error( $response ) ? 'error' : (string) wp_remote_retrieve_response_code( $response );
		file_put_contents( $dir . '/requests.log', gmdate( 'H:i:s' ) . ' pid ' . getmypid() . ' ' . strtoupper( (string) ( $args['method'] ?? 'GET' ) ) . " $path $code\n", FILE_APPEND | LOCK_EX );
	},
	10,
	5
);
