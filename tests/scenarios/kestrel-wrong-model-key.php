<?php
/**
 * Not a part of the plugin. Put into wp-content/mu-plugins for one check: the model
 * is not available. Every request to Anthropic leaves with a made-up key instead of
 * the real one, so Anthropic itself answers with its refusal. The embeddings work.
 */
add_filter(
	'http_request_args',
	static function ( $args, $url ) {
		if ( 'api.anthropic.com' === wp_parse_url( $url, PHP_URL_HOST ) ) {
			$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ), CASE_LOWER );
			unset( $headers['authorization'] );
			$headers['x-api-key'] = 'not-a-valid-key';
			$args['headers']      = $headers;
		}
		return $args;
	},
	PHP_INT_MAX,
	2
);
