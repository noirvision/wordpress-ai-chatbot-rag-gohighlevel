<?php
/**
 * One request to an outside service (the CRM or Slack) and the reading of its result.
 *
 * A result is one of three kinds, and the queue treats them differently:
 *
 * ok         a reply with a 2xx status;
 * refused    an explicit refusal: a reply with any other status, or no connection
 *            at all (the name did not resolve, the connection or the TLS handshake
 *            failed). The request was not carried out, so it can be repeated;
 * no_answer  the request left, and no reply came within the timeout or the
 *            connection broke. Whether it was carried out is not known.
 *
 * Secrets never leave this class in a message: the token and the webhook address
 * are cut out of every error text.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Outbound {

	/** Seconds. The default of WordPress is 5, so it is set on every request. */
	const TIMEOUT = 10;

	/** cURL errors that mean the request never reached the service. */
	const NOT_SENT = array( 3, 5, 6, 7, 35, 58, 59, 60, 77 );

	/**
	 * @param array<string,string>     $headers
	 * @param array<string,mixed>|null $json    The body, sent as JSON.
	 * @return array{kind:string,code:int,data:mixed,raw:string,error:string}
	 */
	public static function request( string $method, string $url, array $headers, ?array $json ): array {
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers,
		);
		if ( null !== $json ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $json );
		}
		return self::read( wp_remote_request( $url, $args ) );
	}

	/**
	 * @param array|WP_Error $response What wp_remote_request() returned.
	 * @return array{kind:string,code:int,data:mixed,raw:string,error:string}
	 */
	public static function read( $response ): array {
		$out = array( 'kind' => 'no_answer', 'code' => 0, 'data' => null, 'raw' => '', 'error' => '' );
		if ( is_wp_error( $response ) ) {
			$message = (string) $response->get_error_message();
			$number  = preg_match( '/cURL error (\d+)/', $message, $m ) ? (int) $m[1] : 0;
			$early   = 28 === $number && preg_match( '/(Connection|Resolving) timed out/i', $message );
			if ( in_array( $number, self::NOT_SENT, true ) || $early ) {
				$out['kind']  = 'refused';
				$out['error'] = self::redact( 'No connection: ' . $message );
			} else {
				$out['error'] = self::redact( 'No answer: ' . $message );
			}
			return $out;
		}

		$out['code'] = (int) wp_remote_retrieve_response_code( $response );
		$out['raw']  = (string) wp_remote_retrieve_body( $response );
		$data        = json_decode( $out['raw'], true );
		$out['data'] = is_array( $data ) ? $data : null;

		if ( $out['code'] >= 200 && $out['code'] < 300 ) {
			$out['kind'] = 'ok';
			return $out;
		}
		$out['kind']  = 'refused';
		$out['error'] = self::redact( trim( 'HTTP ' . $out['code'] . ': ' . self::summary( $out['data'], $out['raw'] ) ) );
		return $out;
	}

	/** A short reason from the body of a refusal. */
	private static function summary( $data, string $raw ): string {
		$text = '';
		if ( is_array( $data ) ) {
			$message = $data['message'] ?? ( $data['error'] ?? '' );
			$text    = is_string( $message ) ? $message : (string) wp_json_encode( $message );
		} else {
			$text = wp_strip_all_tags( $raw );
		}
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
		return mb_substr( $text, 0, 200 );
	}

	/** Cuts the token and the webhook address out of a text. */
	public static function redact( string $text ): string {
		foreach ( array( 'KESTREL_GHL_TOKEN', 'KESTREL_SLACK_WEBHOOK_URL' ) as $name ) {
			$secret = defined( $name ) ? (string) constant( $name ) : '';
			if ( '' === $secret ) {
				continue;
			}
			$text = str_replace( $secret, '[secret]', $text );
			$path = (string) wp_parse_url( $secret, PHP_URL_PATH );
			if ( strlen( $path ) > 8 ) {
				$text = str_replace( $path, '[secret]', $text );
			}
		}
		$text = (string) preg_replace( '~Bearer\s+\S+~i', 'Bearer [secret]', $text );
		$text = (string) preg_replace( '~hooks\.slack\.com/\S+~i', 'hooks.slack.com/[secret]', $text );
		return $text;
	}

	/** @return array{kind:string,result:string,error:string} */
	public static function outcome( string $kind, string $result = '', string $error = '' ): array {
		return array( 'kind' => $kind, 'result' => $result, 'error' => self::redact( $error ) );
	}
}
