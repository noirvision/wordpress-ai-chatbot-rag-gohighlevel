<?php
/**
 * Not a part of the plugin. Put into wp-content/mu-plugins for one scenario: the CRM
 * refuses the site. Every request to the CRM leaves with a made-up token instead of
 * the real one, so the CRM itself answers with its refusal.
 */
add_filter(
	'http_request_args',
	static function ( $args, $url ) {
		if ( 'services.leadconnectorhq.com' === wp_parse_url( $url, PHP_URL_HOST ) ) {
			$args['headers']['Authorization'] = 'Bearer not-a-valid-token';
		}
		return $args;
	},
	10,
	2
);
