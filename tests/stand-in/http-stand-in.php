<?php
/**
 * Stand-in for the CRM and for Slack. Not a part of the plugin.
 *
 * Loaded into one WP-CLI process:
 *
 *   wp --require=tests/stand-in/http-stand-in.php kestrel-assistant queue
 *
 * While it is loaded, no request of that process leaves the server: every outgoing
 * HTTP request is answered here. The CRM is played with a small state kept in a
 * JSON file (contacts by phone, deals, notes, Slack messages), so a search after a
 * creation finds what was created, also from another process.
 *
 * Environment:
 *   KESTREL_STAND_IN_DIR    folder for state.json and requests.log (required)
 *   KESTREL_STAND_IN_RULES  JSON list of rules, see Kestrel_Stand_In::$rules
 *   KESTREL_OWN_KEYS        beginning of the keys of the check's own requests (required, set by on-server/lock.sh)
 *
 * The log holds the method and the path of each request and what was answered.
 * Headers and the address of the Slack webhook are never written anywhere.
 */

class Kestrel_Stand_In {

	const CRM_HOST   = 'services.leadconnectorhq.com';
	const SLACK_HOST = 'hooks.slack.com';

	/**
	 * Rules, first match wins. Each rule:
	 *   on     "POST /notes/", "GET /contacts/search/duplicate", "slack", "crm" (any CRM request) ...
	 *   reply  "refuse"   HTTP 401
	 *          "http 500" any status
	 *          "down"     no connection (cURL error 7)
	 *          "timeout"  the request is carried out, then no answer comes (cURL error 28)
	 *          "lost"     the request is not carried out and no answer comes (cURL error 28)
	 *   times  how many requests the rule answers; absent means all
	 *   sleep  seconds to wait before answering
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public static $rules = array();

	/** @var string */
	private static $dir = '';

	/** @var string Beginning of the keys of the check's own requests. */
	private static $own = '';

	public static function boot(): void {
		self::$dir = (string) getenv( 'KESTREL_STAND_IN_DIR' );
		if ( '' === self::$dir || ! is_dir( self::$dir ) || ! is_writable( self::$dir ) ) {
			fwrite( STDERR, "stand-in: KESTREL_STAND_IN_DIR is not a writable folder\n" );
			exit( 2 );
		}
		self::$own = (string) getenv( 'KESTREL_OWN_KEYS' );
		if ( ! preg_match( '/^[a-z]+-$/', self::$own ) ) {
			fwrite( STDERR, "stand-in: KESTREL_OWN_KEYS is not set. Start the check with tests/run-on-server.sh\n" );
			exit( 2 );
		}
		$rules = json_decode( (string) getenv( 'KESTREL_STAND_IN_RULES' ), true );
		if ( is_array( $rules ) ) {
			self::$rules = $rules;
		}
		$hook = array( __CLASS__, 'answer' );
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'pre_http_request', $hook, 1, 3 );
		} else {
			WP_CLI::add_wp_hook( 'pre_http_request', $hook, 1, 3 );
		}
	}

	/* ---------- the requests of the check ---------- */

	/** Removes the requests of the check with their steps, and nothing else. */
	public static function remove_own(): void {
		global $wpdb;
		$own = $wpdb->esc_like( self::$own ) . '%';
		$wpdb->query( $wpdb->prepare( 'DELETE s FROM ' . Kestrel_Assistant_DB::table( 'lead_steps' ) . ' s INNER JOIN ' . Kestrel_Assistant_DB::table( 'leads' ) . ' l ON l.id = s.lead_id WHERE l.request_key LIKE %s', $own ) ); // phpcs:ignore
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Kestrel_Assistant_DB::table( 'leads' ) . ' WHERE request_key LIKE %s', $own ) ); // phpcs:ignore
	}

	/**
	 * A visitor may send a request while a check runs. The played CRM must not answer
	 * for it: the process stops at its first request, and the cron of the site takes
	 * the visitor's request when the check is over.
	 */
	private static function stop_at_foreign_request(): void {
		global $wpdb;
		$foreign = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Kestrel_Assistant_DB::table( 'leads' ) . ' WHERE request_key NOT LIKE %s', $wpdb->esc_like( self::$own ) . '%' ) ); // phpcs:ignore
		if ( $foreign > 0 ) {
			self::log( 'STOPPED: a request that is not of this check was stored' );
			fwrite( STDERR, "stand-in: a request that is not of this check is in the table. The check stops.\n" );
			exit( 3 );
		}
	}

	/* ---------- state and log ---------- */

	public static function reset(): void {
		file_put_contents( self::$dir . '/state.json', '{}' );
		file_put_contents( self::$dir . '/requests.log', '' );
		self::$rules = array();
	}

	/** Reads the state, lets the callback change it and writes it back, under a lock. */
	private static function with_state( callable $change ) {
		$handle = fopen( self::$dir . '/state.json', 'c+' );
		flock( $handle, LOCK_EX );
		$raw   = stream_get_contents( $handle );
		$state = json_decode( '' === $raw ? '{}' : $raw, true );
		$state = ( is_array( $state ) ? $state : array() ) + array( 'contacts' => array(), 'deals' => array(), 'notes' => array(), 'slack' => array(), 'forbidden' => array(), 'next' => 1 );
		$out   = $change( $state );
		ftruncate( $handle, 0 );
		rewind( $handle );
		fwrite( $handle, (string) json_encode( $state ) );
		fflush( $handle );
		flock( $handle, LOCK_UN );
		fclose( $handle );
		return $out;
	}

	public static function state(): array {
		return self::with_state( static function ( array &$state ) { return $state; } );
	}

	/** Puts a contact into the played CRM, as if it had been there before. */
	public static function seed_contact( string $phone, array $fields, int $deals = 0 ): string {
		return self::with_state(
			static function ( array &$state ) use ( $phone, $fields, $deals ) {
				$id                         = 'seed-contact-' . $state['next']++;
				$state['contacts'][ $phone ] = array( 'id' => $id, 'phone' => $phone, 'locationId' => 'stand-in-location' ) + $fields;
				for ( $i = 0; $i < $deals; $i++ ) {
					$state['deals'][] = array( 'id' => 'seed-deal-' . $state['next']++, 'contactId' => $id, 'pipelineId' => 'stand-in-pipeline', 'pipelineStageId' => 'stand-in-stage-2' );
				}
				return $id;
			}
		);
	}

	private static function log( string $line ): void {
		file_put_contents( self::$dir . '/requests.log', sprintf( "%s pid %d  %s\n", gmdate( 'H:i:s' ), getmypid(), $line ), FILE_APPEND | LOCK_EX );
	}

	/** @return string[] */
	public static function log_lines(): array {
		$raw = (string) file_get_contents( self::$dir . '/requests.log' );
		return '' === trim( $raw ) ? array() : explode( "\n", trim( $raw ) );
	}

	/** How many logged requests contain the text. */
	public static function count( string $needle ): int {
		$n = 0;
		foreach ( self::log_lines() as $line ) {
			$n += false !== strpos( $line, $needle ) ? 1 : 0;
		}
		return $n;
	}

	/* ---------- answering ---------- */

	private static function reply( int $code, $body ): array {
		return array(
			'headers'  => array(),
			'body'     => is_string( $body ) ? $body : (string) json_encode( $body ),
			'response' => array( 'code' => $code, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private static function rule_for( string $what, string $host ): ?array {
		foreach ( self::$rules as $i => $rule ) {
			$on = (string) ( $rule['on'] ?? '' );
			if ( ( 'crm' === $on && self::CRM_HOST === $host ) || ( 'slack' === $on && self::SLACK_HOST === $host ) || ( '' !== $on && 0 === strpos( $what, $on ) ) ) {
				if ( isset( $rule['times'] ) ) {
					if ( (int) $rule['times'] <= 0 ) {
						continue;
					}
					--self::$rules[ $i ]['times'];
				}
				return $rule;
			}
		}
		return null;
	}

	/**
	 * The pre_http_request filter: answers every request of this process.
	 *
	 * @return array|WP_Error
	 */
	public static function answer( $preempt, $args, $url ) {
		$host   = (string) parse_url( (string) $url, PHP_URL_HOST );
		$path   = (string) parse_url( (string) $url, PHP_URL_PATH );
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		parse_str( (string) parse_url( (string) $url, PHP_URL_QUERY ), $query );
		$body = json_decode( is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
		$body = is_array( $body ) ? $body : array();

		if ( self::CRM_HOST !== $host && self::SLACK_HOST !== $host ) {
			self::log( "BLOCKED $method $host: not the CRM and not Slack" );
			return new WP_Error( 'http_request_failed', 'stand-in: a request to another host was blocked' );
		}
		self::stop_at_foreign_request();
		$what  = self::SLACK_HOST === $host ? 'slack' : "$method $path";
		$shown = $what . ( isset( $query['number'] ) ? ' number=' . $query['number'] : '' ) . ( isset( $query['contactId'] ) ? ' contactId=' . $query['contactId'] : '' ) . ' timeout=' . ( $args['timeout'] ?? '?' );

		$rule = self::rule_for( $what, $host );
		if ( $rule && ! empty( $rule['sleep'] ) ) {
			usleep( (int) ( 1000000 * (float) $rule['sleep'] ) );
		}
		$kind = $rule ? (string) ( $rule['reply'] ?? '' ) : '';
		if ( 'refuse' === $kind ) {
			self::log( "$shown  ->  401 (rule)" );
			return self::reply( 401, array( 'statusCode' => 401, 'message' => 'Invalid JWT' ) );
		}
		if ( 0 === strpos( $kind, 'http ' ) ) {
			self::log( "$shown  ->  " . (int) substr( $kind, 5 ) . ' (rule)' );
			return self::reply( (int) substr( $kind, 5 ), array( 'message' => 'stand-in error' ) );
		}
		if ( 'down' === $kind ) {
			self::log( "$shown  ->  no connection (rule)" );
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to ' . $host . ' port 443 after 3 ms: Connection refused' );
		}
		if ( 'lost' === $kind ) {
			self::log( "$shown  ->  not carried out, no answer (rule)" );
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received' );
		}

		$answer = self::carry_out( $host, $method, $path, $query, $body );
		if ( 'timeout' === $kind ) {
			self::log( "$shown  ->  carried out (" . $answer['response']['code'] . '), but no answer (rule)' );
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received' );
		}
		self::log( "$shown  ->  " . $answer['response']['code'] . ( $answer['note'] ?? '' ) );
		unset( $answer['note'] );
		return $answer;
	}

	/** Plays the CRM and Slack: changes the state and builds the reply. */
	private static function carry_out( string $host, string $method, string $path, array $query, array $body ): array {
		return self::with_state(
			static function ( array &$state ) use ( $host, $method, $path, $query, $body ) {
				if ( self::SLACK_HOST === $host ) {
					$state['slack'][] = (string) ( $body['text'] ?? '' );
					return self::reply( 200, 'ok' );
				}
				// What the site must never call.
				if ( in_array( $method, array( 'PUT', 'PATCH' ), true ) || false !== strpos( $path, '/upsert' ) ) {
					$state['forbidden'][] = "$method $path";
					return self::reply( 405, array( 'message' => 'stand-in: this request is forbidden for the site' ) ) + array( 'note' => '  FORBIDDEN REQUEST' );
				}
				if ( 'GET' === $method && '/contacts/search/duplicate' === $path ) {
					$contact = $state['contacts'][ (string) ( $query['number'] ?? '' ) ] ?? null;
					return self::reply( 200, array( 'contact' => $contact ) ) + array( 'note' => $contact ? '  found ' . $contact['id'] : '  not found' );
				}
				if ( 'POST' === $method && '/contacts' === $path ) {
					$phone = (string) ( $body['phone'] ?? '' );
					if ( isset( $state['contacts'][ $phone ] ) ) {
						return self::reply( 400, array( 'statusCode' => 400, 'message' => 'This location does not allow duplicated contacts.', 'meta' => array( 'contactId' => $state['contacts'][ $phone ]['id'], 'matchingField' => 'phone' ) ) ) + array( 'note' => '  duplicate' );
					}
					$id                         = 'contact-' . $state['next']++;
					$state['contacts'][ $phone ] = array( 'id' => $id, 'locationId' => 'stand-in-location' ) + $body;
					return self::reply( 201, array( 'contact' => $state['contacts'][ $phone ] ) ) + array( 'note' => "  created $id tags=" . implode( ',', (array) ( $body['tags'] ?? array() ) ) );
				}
				if ( 'GET' === $method && '/opportunities/pipelines' === $path ) {
					$stages = array();
					foreach ( array( 'Callback Requested', 'Inspection Booked', 'Estimate Sent', 'Won', 'Website Lead' ) as $i => $name ) {
						$stages[] = array( 'id' => 'stand-in-stage-' . ( $i + 1 ), 'name' => $name );
					}
					return self::reply( 200, array( 'pipelines' => array( array( 'id' => 'stand-in-other', 'name' => 'Marketing Pipeline', 'stages' => array() ), array( 'id' => 'stand-in-pipeline', 'name' => 'Inspections', 'stages' => $stages ) ) ) );
				}
				if ( 'GET' === $method && '/opportunities/search' === $path ) {
					$found = array();
					foreach ( $state['deals'] as $deal ) {
						if ( $deal['contactId'] === ( $query['contactId'] ?? '' ) && $deal['pipelineId'] === ( $query['pipelineId'] ?? '' ) ) {
							$found[] = $deal;
						}
					}
					return self::reply( 200, array( 'opportunities' => $found, 'meta' => array( 'total' => count( $found ) ) ) ) + array( 'note' => '  found ' . count( $found ) );
				}
				if ( 'POST' === $method && '/opportunities/' === $path ) {
					$id               = 'deal-' . $state['next']++;
					$state['deals'][] = array( 'id' => $id ) + $body;
					return self::reply( 201, array( 'opportunity' => array( 'id' => $id ) + $body ) ) + array( 'note' => "  created $id stage=" . ( $body['pipelineStageId'] ?? '?' ) );
				}
				if ( 'POST' === $method && '/notes/' === $path ) {
					$id               = 'note-' . $state['next']++;
					$state['notes'][] = array( 'id' => $id, 'contactId' => $body['relations'][0]['recordId'] ?? '', 'body' => (string) ( $body['body'] ?? '' ) );
					return self::reply( 201, array( 'note' => array( 'id' => $id ) ) ) + array( 'note' => "  created $id" );
				}
				return self::reply( 404, array( 'message' => 'stand-in: no such address' ) );
			}
		);
	}
}

Kestrel_Stand_In::boot();
