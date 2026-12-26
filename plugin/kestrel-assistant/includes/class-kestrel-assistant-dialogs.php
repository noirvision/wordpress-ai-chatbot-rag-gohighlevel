<?php
/**
 * Conversations of the chat: the signed identifier a browser gets when the chat
 * opens, and the stored turns.
 *
 * No cookie is set. The browser keeps the identifier in memory and sends it with
 * every question. The visitor's IP address is never stored, only a salted hash.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Dialogs {

	/** An identifier is accepted for this long after it was issued. */
	const TOKEN_TTL = DAY_IN_SECONDS;

	/** Conversations are removed after this many days. */
	const KEEP_DAYS = 30;

	const CLEANUP_HOOK = 'kestrel_assistant_cleanup';

	/* ---------- signed identifier ---------- */

	/** A new identifier: random id, time of issue, signature. */
	public static function issue( ?int $now = null ): string {
		$id   = bin2hex( random_bytes( 16 ) );
		$time = null === $now ? time() : $now;
		return $id . '.' . $time . '.' . self::sign( $id, $time );
	}

	private static function sign( string $id, int $time ): string {
		return hash_hmac( 'sha256', 'kestrel-assistant-dialog|' . $id . '|' . $time, wp_salt( 'auth' ) );
	}

	/**
	 * Checks an identifier. Returns its id (32 hex characters) or null when the
	 * identifier is malformed, was not signed by this site or is too old.
	 */
	public static function verify( $token, ?int $now = null ): ?string {
		if ( ! is_string( $token ) || ! preg_match( '/^([0-9a-f]{32})\.([0-9]{9,11})\.([0-9a-f]{64})$/', $token, $m ) ) {
			return null;
		}
		$time = (int) $m[2];
		$now  = null === $now ? time() : $now;
		if ( ! hash_equals( self::sign( $m[1], $time ), $m[3] ) ) {
			return null;
		}
		if ( $time > $now + MINUTE_IN_SECONDS || $now - $time > self::TOKEN_TTL ) {
			return null;
		}
		return $m[1];
	}

	/** Salted hash of the visitor's address. The address itself is not kept anywhere. */
	public static function ip_hash(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return '' === $ip ? '' : hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
	}

	/* ---------- storage ---------- */

	/** The row of a conversation, created on its first question. */
	public static function row_id( string $id ): int {
		global $wpdb;
		$table = Kestrel_Assistant_DB::table( 'dialogs' );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE token = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $found ) {
			return (int) $found;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				"INSERT IGNORE INTO $table (token, created_at, updated_at, questions, ip_hash) VALUES (%s, %s, %s, 0, %s)", // phpcs:ignore WordPress.DB.PreparedSQL
				$id,
				$now,
				$now,
				self::ip_hash()
			)
		);
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE token = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** The row of a conversation that already has one, 0 otherwise. Creates nothing. */
	public static function find_row( string $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Kestrel_Assistant_DB::table( 'dialogs' ) . ' WHERE token = %s', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * The last turns of a conversation, oldest first.
	 *
	 * @return array<int,array{role:string,text:string}>
	 */
	public static function history( int $dialog_id, int $limit ): array {
		global $wpdb;
		$table = Kestrel_Assistant_DB::table( 'messages' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT role, content FROM $table WHERE dialog_id = %d ORDER BY id DESC LIMIT %d", $dialog_id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out   = array();
		foreach ( array_reverse( (array) $rows ) as $row ) {
			$out[] = array(
				'role' => 'user' === $row['role'] ? 'user' : 'assistant',
				'text' => (string) $row['content'],
			);
		}
		return $out;
	}

	/** Stores a question and counts it, before it is answered. False when the database refused. */
	public static function add_question( int $dialog_id, string $question, string $ip_hash, ?int $now = null ): bool {
		global $wpdb;
		$dialogs = Kestrel_Assistant_DB::table( 'dialogs' );
		$time    = gmdate( 'Y-m-d H:i:s', null === $now ? time() : $now );
		$stored  = $wpdb->insert(
			Kestrel_Assistant_DB::table( 'messages' ),
			array( 'dialog_id' => $dialog_id, 'role' => 'user', 'content' => $question, 'reply_type' => '', 'fragments' => '', 'response_ms' => 0, 'created_at' => $time, 'ip_hash' => $ip_hash ),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( ! $stored ) {
			return false;
		}
		return false !== $wpdb->query( $wpdb->prepare( "UPDATE $dialogs SET questions = questions + 1, updated_at = %s WHERE id = %d", $time, $dialog_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Stores the reply the visitor saw.
	 *
	 * @param int[] $fragment_ids Rows of the knowledge base the answer is based on.
	 */
	public static function add_reply( int $dialog_id, string $reply, string $type, array $fragment_ids, int $response_ms, ?int $now = null ): void {
		global $wpdb;
		$dialogs = Kestrel_Assistant_DB::table( 'dialogs' );
		$now     = gmdate( 'Y-m-d H:i:s', null === $now ? time() : $now );
		$wpdb->insert(
			Kestrel_Assistant_DB::table( 'messages' ),
			array( 'dialog_id' => $dialog_id, 'role' => 'assistant', 'content' => $reply, 'reply_type' => $type, 'fragments' => implode( ',', array_map( 'intval', $fragment_ids ) ), 'response_ms' => max( 0, $response_ms ), 'created_at' => $now ),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		$wpdb->query( $wpdb->prepare( "UPDATE $dialogs SET updated_at = %s WHERE id = %d", $now, $dialog_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Stores a question together with its reply.
	 *
	 * @param int[] $fragment_ids Rows of the knowledge base the answer is based on.
	 */
	public static function add_exchange( int $dialog_id, string $question, string $reply, string $type, array $fragment_ids, int $response_ms ): void {
		self::add_question( $dialog_id, $question, self::ip_hash() );
		self::add_reply( $dialog_id, $reply, $type, $fragment_ids, $response_ms );
	}

	/* ---------- counts for the limits ---------- */

	/** Questions of a conversation that reached the embeddings. */
	public static function questions( int $dialog_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT questions FROM ' . Kestrel_Assistant_DB::table( 'dialogs' ) . ' WHERE id = %d', $dialog_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** True once the "three_refusals" text was shown in a conversation: it takes no more questions. */
	public static function is_closed( int $dialog_id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Kestrel_Assistant_DB::table( 'messages' ) . " WHERE dialog_id = %d AND reply_type = 'three_refusals' LIMIT 1", $dialog_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** True when the last $count replies of a conversation were all "off_topic". */
	public static function last_replies_off_topic( int $dialog_id, int $count ): bool {
		global $wpdb;
		if ( $count < 1 ) {
			return true;
		}
		$types = $wpdb->get_col( $wpdb->prepare( 'SELECT reply_type FROM ' . Kestrel_Assistant_DB::table( 'messages' ) . " WHERE dialog_id = %d AND role = 'assistant' ORDER BY id DESC LIMIT %d", $dialog_id, $count ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return count( $types ) === $count && array( 'off_topic' ) === array_values( array_unique( $types ) );
	}

	/**
	 * Questions asked from one address in the last 60 minutes and in the last 24 hours,
	 * in all conversations together.
	 *
	 * @return array{hour:int,day:int}
	 */
	public static function questions_from( string $ip_hash, ?int $now = null ): array {
		global $wpdb;
		if ( '' === $ip_hash ) {
			return array( 'hour' => 0, 'day' => 0 );
		}
		$now = null === $now ? time() : $now;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS in_day, SUM(created_at > %s) AS in_hour FROM ' . Kestrel_Assistant_DB::table( 'messages' ) . " WHERE ip_hash = %s AND role = 'user' AND created_at > %s", gmdate( 'Y-m-d H:i:s', $now - HOUR_IN_SECONDS ), $ip_hash, gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array( 'hour' => (int) ( $row['in_hour'] ?? 0 ), 'day' => (int) ( $row['in_day'] ?? 0 ) );
	}

	/* ---------- reading, for the admin page ---------- */

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Kestrel_Assistant_DB::table( 'dialogs' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** @return array<int,array<string,mixed>> Newest first, with the first question of each. */
	public static function recent( int $limit, int $offset = 0 ): array {
		global $wpdb;
		$dialogs  = Kestrel_Assistant_DB::table( 'dialogs' );
		$messages = Kestrel_Assistant_DB::table( 'messages' );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				"SELECT d.id, d.created_at, d.updated_at, d.questions,
					(SELECT m.content FROM $messages m WHERE m.dialog_id = d.id AND m.role = 'user' ORDER BY m.id ASC LIMIT 1) AS first_question
				FROM $dialogs d ORDER BY d.id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL
				$limit,
				$offset
			),
			ARRAY_A
		);
	}

	/** @return array<string,mixed>|null */
	public static function get( int $dialog_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, created_at, updated_at, questions FROM ' . Kestrel_Assistant_DB::table( 'dialogs' ) . ' WHERE id = %d', $dialog_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ? $row : null;
	}

	/** @return array<int,array<string,mixed>> */
	public static function messages( int $dialog_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT role, content, reply_type, fragments, response_ms, created_at FROM ' . Kestrel_Assistant_DB::table( 'messages' ) . ' WHERE dialog_id = %d ORDER BY id ASC', $dialog_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Questions asked in the chat since midnight of the site's time zone. */
	public static function questions_today(): int {
		global $wpdb;
		$start = ( new DateTimeImmutable( 'today', wp_timezone() ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Kestrel_Assistant_DB::table( 'messages' ) . " WHERE role = 'user' AND created_at >= %s", $start ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ---------- removal after 30 days ---------- */

	public static function hook(): void {
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'cleanup' ) );
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/**
	 * Removes conversations started more than KEEP_DAYS ago, with their turns.
	 *
	 * @return array{dialogs:int,messages:int}
	 */
	public static function cleanup( ?int $now = null ): array {
		global $wpdb;
		$dialogs  = Kestrel_Assistant_DB::table( 'dialogs' );
		$messages = Kestrel_Assistant_DB::table( 'messages' );
		$now      = is_int( $now ) ? $now : time();
		$before   = gmdate( 'Y-m-d H:i:s', $now - self::KEEP_DAYS * DAY_IN_SECONDS );
		$m        = (int) $wpdb->query( $wpdb->prepare( "DELETE m FROM $messages m INNER JOIN $dialogs d ON d.id = m.dialog_id WHERE d.created_at < %s", $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$m       += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM $messages WHERE created_at < %s", $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$d        = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM $dialogs WHERE created_at < %s", $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array( 'dialogs' => $d, 'messages' => $m );
	}
}
