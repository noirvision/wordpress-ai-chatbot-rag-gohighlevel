<?php
/**
 * Requests left through the form: the signed token of the form, the checks of a
 * submission and the stored request with its four steps.
 *
 * A request that passed the checks is written to the database and the visitor sees
 * the confirmation at once. Sending it to the CRM and to Slack is the job of the
 * queue (class-kestrel-assistant-queue.php), which runs in the background.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Leads {

	/** A form token is accepted for this long after it was issued. */
	const TOKEN_TTL = DAY_IN_SECONDS;

	/** A submission is refused when it comes sooner than this after the token was issued. */
	const MIN_SECONDS = 3;

	const OPTION_ZIPS = 'kestrel_assistant_zips';
	const OPTION_TAG  = 'kestrel_assistant_contact_tag';

	/** The tag a contact gets when no other is set. */
	const DEFAULT_TAG = 'website';

	/** The steps every request goes through, in the order they are taken. */
	const STEPS = array( 'contact', 'deal', 'note', 'slack' );

	/** A request whose steps are all done is removed this many days after it came. */
	const KEEP_DAYS = 30;

	const MAX_NAME    = 100;
	const MAX_MESSAGE = 2000;
	const MAX_EMAIL   = 190;

	/** @return string[] */
	public static function topics(): array {
		return array(
			'Storm damage inspection',
			'Leak repair',
			'Shingle and flashing repair',
			'Roof replacement',
			'Other question',
		);
	}

	/* ---------- settings ---------- */

	/** @return string[] The ZIP codes of the service area. */
	public static function default_zips(): array {
		return array( '80521', '80524', '80525', '80526', '80528', '80535', '80537', '80538', '80547', '80549' );
	}

	/** @return string[] */
	public static function zips(): array {
		$saved = get_option( self::OPTION_ZIPS, null );
		if ( is_array( $saved ) ) {
			$clean = self::clean_zips( implode( ' ', array_map( 'strval', $saved ) ) );
			if ( $clean ) {
				return $clean;
			}
		}
		return self::default_zips();
	}

	/** @return string[] Five-digit codes found in a text, each once. */
	public static function clean_zips( string $text ): array {
		preg_match_all( '/(?<!\d)\d{5}(?!\d)/', $text, $m );
		return array_values( array_unique( $m[0] ) );
	}

	/** The tag given to a contact the site creates. */
	public static function tag(): string {
		$saved = get_option( self::OPTION_TAG, '' );
		$tag   = is_string( $saved ) ? self::clean_tag( $saved ) : '';
		return '' === $tag ? self::DEFAULT_TAG : $tag;
	}

	public static function clean_tag( string $tag ): string {
		return substr( trim( (string) preg_replace( '/[^a-z0-9 _\-]/', '', strtolower( $tag ) ) ), 0, 40 );
	}

	/* ---------- the token of the form ---------- */

	/** A new token: random part, time of issue, signature. */
	public static function issue_token( ?int $now = null ): string {
		$id   = bin2hex( random_bytes( 8 ) );
		$time = null === $now ? time() : $now;
		return $id . '.' . $time . '.' . self::sign( $id, $time );
	}

	private static function sign( string $id, int $time ): string {
		return hash_hmac( 'sha256', 'kestrel-assistant-form|' . $id . '|' . $time, wp_salt( 'auth' ) );
	}

	/**
	 * Checks a token.
	 *
	 * @return string "ok", "early" (less than MIN_SECONDS since it was issued) or
	 *                "bad" (malformed, not signed by this site, or too old).
	 */
	public static function check_token( $token, ?int $now = null ): string {
		if ( ! is_string( $token ) || ! preg_match( '/^([0-9a-f]{16})\.([0-9]{9,11})\.([0-9a-f]{64})$/', $token, $m ) ) {
			return 'bad';
		}
		$time = (int) $m[2];
		$now  = null === $now ? time() : $now;
		if ( ! hash_equals( self::sign( $m[1], $time ), $m[3] ) ) {
			return 'bad';
		}
		if ( $time > $now + MINUTE_IN_SECONDS || $now - $time > self::TOKEN_TTL ) {
			return 'bad';
		}
		return $now - $time < self::MIN_SECONDS ? 'early' : 'ok';
	}

	/* ---------- the fields ---------- */

	/**
	 * A phone number as "+1" and ten digits, or null when it cannot be read as one.
	 * Spaces, brackets, dots and dashes are allowed; letters are not.
	 */
	public static function normalize_phone( string $phone ): ?string {
		$phone = trim( $phone );
		if ( '' === $phone || ! preg_match( '/^\+?[0-9 ().\-]+$/', $phone ) ) {
			return null;
		}
		$digits = (string) preg_replace( '/\D/', '', $phone );
		if ( 11 === strlen( $digits ) && '1' === $digits[0] ) {
			$digits = substr( $digits, 1 );
		} elseif ( '+' === $phone[0] ) {
			return null; // A country code other than +1.
		}
		return 10 === strlen( $digits ) ? '+1' . $digits : null;
	}

	/** The five digits of a ZIP code ("80525" or "80525-1234"), or null. */
	public static function normalize_zip( string $zip ): ?string {
		return preg_match( '/^\s*(\d{5})(?:-\d{4})?\s*$/', $zip, $m ) ? $m[1] : null;
	}

	/** One line of text from the visitor: no control characters, no line breaks. */
	private static function line( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = wp_check_invalid_utf8( $value );
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[\x00-\x1F\x7F]/', ' ', $value ) ) );
	}

	/** Several lines of text from the visitor: no control characters except line breaks. */
	private static function text( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = wp_check_invalid_utf8( $value );
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		return trim( (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/', '', $value ) );
	}

	private static function flag( $value ): bool {
		return true === $value || 1 === $value || '1' === $value || 'true' === $value || 'on' === $value;
	}

	/* ---------- a submission ---------- */

	/**
	 * Checks a submission and stores the request.
	 *
	 * The order of the checks is fixed: token, trap field, fields, phone, ZIP code,
	 * repeated key, number of requests from this address. Nothing is sent anywhere from here.
	 *
	 * @param array<string,mixed> $params The JSON body of the request.
	 * @return array{http:int,body:array<string,mixed>}
	 */
	public static function submit( array $params, ?int $now = null ): array {
		$token = self::check_token( $params['token'] ?? null, $now );
		if ( 'ok' !== $token ) {
			return array(
				'http' => 403,
				'body' => array(
					'code'    => 'early' === $token ? 'kestrel_assistant_too_soon' : 'kestrel_assistant_bad_token',
					'message' => 'early' === $token ? 'The form was sent too soon after it was opened.' : 'The form token is not valid.',
				),
			);
		}

		$accepted = array(
			'http' => 200,
			'body' => array( 'status' => 'ok', 'text' => Kestrel_Assistant_Texts::get( 'form_ok' ) ),
		);

		// The trap field is hidden from people. Whoever filled it gets the usual confirmation and no request.
		if ( '' !== self::line( $params['website'] ?? '' ) ) {
			return $accepted;
		}

		$key = $params['key'] ?? null;
		if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9_\-]{16,64}$/', $key ) ) {
			return array(
				'http' => 400,
				'body' => array( 'code' => 'kestrel_assistant_bad_key', 'message' => 'The key of the submission is missing or malformed.' ),
			);
		}

		$messages = Kestrel_Assistant_Form::messages();
		$errors   = array();

		$name = self::line( $params['name'] ?? '' );
		if ( '' === $name ) {
			$errors['name'] = $messages['required'];
		} elseif ( mb_strlen( $name ) > self::MAX_NAME ) {
			$errors['name'] = $messages['too_long'];
		}

		$email = self::line( $params['email'] ?? '' );
		if ( '' !== $email && ( mb_strlen( $email ) > self::MAX_EMAIL || ! is_email( $email ) ) ) {
			$errors['email'] = $messages['email'];
		}

		$topic = self::line( $params['topic'] ?? '' );
		if ( ! in_array( $topic, self::topics(), true ) ) {
			$errors['topic'] = $messages['topic'];
		}

		$message = self::text( $params['message'] ?? '' );
		if ( '' === $message ) {
			$errors['message'] = $messages['required'];
		} elseif ( mb_strlen( $message ) > self::MAX_MESSAGE ) {
			$errors['message'] = $messages['too_long'];
		}

		if ( ! self::flag( $params['consent'] ?? false ) ) {
			$errors['consent'] = $messages['consent'];
		}

		$phone = self::normalize_phone( is_string( $params['phone'] ?? null ) ? $params['phone'] : '' );
		if ( null === $phone ) {
			$errors['phone'] = Kestrel_Assistant_Texts::get( 'phone_invalid' );
		}

		$zip = self::normalize_zip( is_string( $params['zip'] ?? null ) ? $params['zip'] : '' );
		if ( null === $zip ) {
			$errors['zip'] = $messages['zip'];
		}

		if ( $errors ) {
			// Fields in the order of the form, so the first one named is the first one on the page.
			$ordered = array();
			foreach ( array( 'name', 'phone', 'zip', 'email', 'topic', 'message', 'consent' ) as $field ) {
				if ( isset( $errors[ $field ] ) ) {
					$ordered[ $field ] = $errors[ $field ];
				}
			}
			return array(
				'http' => 200,
				'body' => array( 'status' => 'invalid', 'errors' => $ordered ),
			);
		}

		if ( ! in_array( $zip, self::zips(), true ) ) {
			return array(
				'http' => 200,
				'body' => array( 'status' => 'out_of_zone', 'text' => Kestrel_Assistant_Texts::get( 'out_of_zone' ) ),
			);
		}

		// A request from the chat carries the signed identifier of its conversation.
		$dialog_id = 0;
		$dialog    = Kestrel_Assistant_Dialogs::verify( $params['dialog'] ?? null, $now );
		if ( null !== $dialog ) {
			$dialog_id = Kestrel_Assistant_Dialogs::find_row( $dialog );
		}

		$ip_hash = Kestrel_Assistant_Dialogs::ip_hash();
		$failed  = array(
			'http' => 500,
			'body' => array( 'code' => 'kestrel_assistant_not_stored', 'message' => 'The request could not be stored.' ),
		);
		// Counting and storing are one step: requests sent at the same moment take turns.
		if ( ! Kestrel_Assistant_Limits::lock( 'leads' ) ) {
			return $failed;
		}
		if ( self::key_exists( $key ) ) {
			// Already accepted: the same confirmation, even when the limit is used up.
			Kestrel_Assistant_Limits::unlock( 'leads' );
			return $accepted;
		}
		if ( self::accepted_from( $ip_hash, $now ) >= Kestrel_Assistant_Limits::get( 'leads_hour' ) ) {
			Kestrel_Assistant_Limits::unlock( 'leads' );
			return array(
				'http' => 200,
				'body' => array( 'status' => 'limited', 'text' => $messages['limited'] ),
			);
		}

		$stored = self::create(
			array(
				'source'    => null !== $dialog ? 'chat' : 'form',
				'dialog_id' => $dialog_id,
				'name'      => $name,
				'phone'     => $phone,
				'zip'       => $zip,
				'email'     => $email,
				'topic'     => $topic,
				'message'   => $message,
				'urgent'    => self::flag( $params['urgent'] ?? false ) ? 1 : 0,
				'key'       => $key,
				'ip_hash'   => $ip_hash,
			),
			$now
		);
		Kestrel_Assistant_Limits::unlock( 'leads' );
		if ( null === $stored ) {
			return $failed;
		}
		// A second submission with the same key stored nothing and gets the same confirmation.
		return $accepted;
	}

	private static function key_exists( string $key ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Kestrel_Assistant_DB::table( 'leads' ) . ' WHERE request_key = %s', $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Requests stored from one address in the last 60 minutes. */
	public static function accepted_from( string $ip_hash, ?int $now = null ): int {
		global $wpdb;
		if ( '' === $ip_hash ) {
			return 0;
		}
		$since = gmdate( 'Y-m-d H:i:s', ( null === $now ? time() : $now ) - HOUR_IN_SECONDS );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Kestrel_Assistant_DB::table( 'leads' ) . ' WHERE ip_hash = %s AND created_at > %s', $ip_hash, $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Stores a request with its four steps, all waiting.
	 *
	 * @param array<string,mixed> $values
	 * @return int|null The row of the new request, 0 when a request with this key
	 *                  already exists, null when the database refused.
	 */
	public static function create( array $values, ?int $now = null ): ?int {
		global $wpdb;
		$leads = Kestrel_Assistant_DB::table( 'leads' );
		$steps = Kestrel_Assistant_DB::table( 'lead_steps' );
		$time  = gmdate( 'Y-m-d H:i:s', null === $now ? time() : $now );

		$wpdb->query( 'START TRANSACTION' );
		$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				"INSERT IGNORE INTO $leads (created_at, source, dialog_id, name, phone, zip, email, topic, message, urgent, request_key, ip_hash) VALUES (%s, %s, %d, %s, %s, %s, %s, %s, %s, %d, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL
				$time,
				(string) $values['source'],
				(int) $values['dialog_id'],
				(string) $values['name'],
				(string) $values['phone'],
				(string) $values['zip'],
				(string) $values['email'],
				(string) $values['topic'],
				(string) $values['message'],
				(int) $values['urgent'],
				(string) $values['key'],
				(string) ( $values['ip_hash'] ?? '' )
			)
		);
		if ( false === $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return null;
		}
		if ( 0 === (int) $inserted ) {
			$wpdb->query( 'ROLLBACK' );
			return 0;
		}
		$lead_id = (int) $wpdb->insert_id;
		foreach ( self::STEPS as $step ) {
			$ok = $wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
				$wpdb->prepare(
					"INSERT INTO $steps (lead_id, step, status, attempts, taken_at, next_at, error, result, updated_at) VALUES (%d, %s, 'waiting', 0, NULL, %s, '', '', %s)", // phpcs:ignore WordPress.DB.PreparedSQL
					$lead_id,
					$step,
					$time,
					$time
				)
			);
			if ( ! $ok ) {
				$wpdb->query( 'ROLLBACK' );
				return null;
			}
		}
		$wpdb->query( 'COMMIT' );
		return $lead_id;
	}

	/* ---------- reading ---------- */

	/** @return array<string,mixed>|null */
	public static function get( int $lead_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Kestrel_Assistant_DB::table( 'leads' ) . ' WHERE id = %d', $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ? $row : null;
	}

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Kestrel_Assistant_DB::table( 'leads' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** @return array<int,array<string,mixed>> Newest first. */
	public static function recent( int $limit, int $offset = 0 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Kestrel_Assistant_DB::table( 'leads' ) . ' ORDER BY id DESC LIMIT %d OFFSET %d', $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * The steps of the given requests.
	 *
	 * @param int[] $lead_ids
	 * @return array<int,array<int,array<string,mixed>>> Request row => its steps in the order they are taken.
	 */
	public static function steps( array $lead_ids ): array {
		global $wpdb;
		$lead_ids = array_values( array_filter( array_map( 'intval', $lead_ids ) ) );
		if ( ! $lead_ids ) {
			return array();
		}
		$table = Kestrel_Assistant_DB::table( 'lead_steps' );
		$in    = implode( ',', $lead_ids );
		$rows  = (array) $wpdb->get_results( "SELECT * FROM $table WHERE lead_id IN ($in) ORDER BY lead_id ASC, FIELD(step, 'contact', 'deal', 'note', 'slack', 'alert'), id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['lead_id'] ][] = $row;
		}
		return $out;
	}

	/**
	 * One word for the whole request, from the states of its steps.
	 *
	 * @param array<int,array<string,mixed>> $steps
	 */
	public static function state( array $steps ): string {
		$states = array_column( $steps, 'status' );
		if ( in_array( 'failed', $states, true ) ) {
			return 'failed';
		}
		if ( in_array( 'unknown', $states, true ) ) {
			return 'unknown';
		}
		if ( $states && array( 'done' ) === array_values( array_unique( $states ) ) ) {
			return 'done';
		}
		return 'waiting';
	}

	/* ---------- removal after 30 days ---------- */

	public static function hook(): void {
		// The same daily event that removes old conversations.
		add_action( Kestrel_Assistant_Dialogs::CLEANUP_HOOK, array( __CLASS__, 'cleanup' ) );
	}

	/**
	 * Removes requests that came more than KEEP_DAYS ago and whose steps are all done.
	 * A request with any other step (failed, unknown, still waiting) stays: a person
	 * has to see it.
	 *
	 * @return int How many requests were removed.
	 */
	public static function cleanup( $now = null ): int {
		global $wpdb;
		$leads  = Kestrel_Assistant_DB::table( 'leads' );
		$steps  = Kestrel_Assistant_DB::table( 'lead_steps' );
		$before = gmdate( 'Y-m-d H:i:s', ( is_int( $now ) ? $now : time() ) - self::KEEP_DAYS * DAY_IN_SECONDS );
		$ids    = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT l.id FROM $leads l INNER JOIN $steps s ON s.lead_id = l.id WHERE l.created_at < %s GROUP BY l.id HAVING SUM(s.status <> 'done') = 0", $before ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', $ids );
		$wpdb->query( "DELETE FROM $steps WHERE lead_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		return (int) $wpdb->query( "DELETE FROM $leads WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ---------- the note for the CRM ---------- */

	/** Longest note sent to the CRM, in characters. */
	const MAX_NOTE = 5000;

	/**
	 * Escapes a text for the note: "&", "<" and ">" become entities, so no tag typed
	 * by a visitor can work there. Quotes stay as they are: in a text they are harmless,
	 * and "can't" should not arrive as "can&#039;t".
	 */
	public static function note_escape( string $text ): string {
		return htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * The text of the note: topic, message and, for a request from the chat, the
	 * conversation. Everything the visitor or the model wrote is escaped.
	 *
	 * @param array<string,mixed> $lead
	 */
	public static function note_text( array $lead ): string {
		$head = array(
			'Website request (' . ( 'chat' === $lead['source'] ? 'chat' : 'contact form' ) . ')',
			'Topic: ' . self::note_escape( (string) $lead['topic'] ),
		);
		if ( (int) $lead['urgent'] ) {
			$head[] = 'Urgent: yes';
		}
		$head[] = 'ZIP code: ' . self::note_escape( (string) $lead['zip'] );
		$head[] = 'Message:';
		$head[] = self::note_escape( (string) $lead['message'] );
		$text   = implode( "\n", $head );

		if ( 'chat' !== $lead['source'] || ! (int) $lead['dialog_id'] ) {
			return mb_substr( $text, 0, self::MAX_NOTE );
		}
		$turns = array();
		foreach ( Kestrel_Assistant_Dialogs::messages( (int) $lead['dialog_id'] ) as $message ) {
			$turns[] = ( 'user' === $message['role'] ? 'Visitor: ' : 'Nora: ' ) . self::note_escape( (string) $message['content'] );
		}
		if ( ! $turns ) {
			return mb_substr( $text, 0, self::MAX_NOTE );
		}
		$text .= "\n\nConversation in the chat:\n";
		// When the conversation does not fit, its oldest turns are left out.
		$room = self::MAX_NOTE - mb_strlen( $text );
		$kept = array();
		foreach ( array_reverse( $turns ) as $turn ) {
			$room -= mb_strlen( $turn ) + 1;
			if ( $room < 0 ) {
				array_unshift( $kept, '[earlier turns are left out]' );
				break;
			}
			array_unshift( $kept, $turn );
		}
		return mb_substr( $text . implode( "\n", $kept ), 0, self::MAX_NOTE + 40 );
	}
}
