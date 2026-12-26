<?php
/**
 * Limits of the public chat and of the request form, and the check a question passes
 * before anything is sent to a provider.
 *
 * All counts are database queries. A question is counted at the moment it is let
 * through to the embeddings; a question refused by a limit is stored nowhere and
 * does not count.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Limits {

	const OPTION = 'kestrel_assistant_limits';

	/** How long a request waits for its turn to be counted, in seconds. */
	const LOCK_WAIT = 3;

	/* ---------- settings ---------- */

	/** @return array<string,int|float> */
	public static function defaults(): array {
		return array(
			'dialog_questions' => 12,
			'ip_hour'          => 30,
			'ip_day'           => 60,
			'off_topic'        => 3,
			'day_calls'        => 200,
			'month_usd'        => 5.0,
			'leads_hour'       => 3,
		);
	}

	/**
	 * A saved or typed value as a number, or null when it cannot be a limit: empty,
	 * zero, negative, not a number. A limit cannot be switched off this way.
	 *
	 * @param mixed $value
	 * @return int|float|null
	 */
	public static function clean( string $key, $value ) {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( 'month_usd' === $key ) {
			return preg_match( '/^\d{1,4}(\.\d{1,2})?$/D', $value ) && (float) $value > 0 ? (float) $value : null;
		}
		return preg_match( '/^[1-9]\d{0,5}$/D', $value ) ? (int) $value : null;
	}

	/** @return int|float The saved limit if it is a valid one, else the default. */
	public static function get( string $key ) {
		$saved = get_option( self::OPTION, array() );
		$value = is_array( $saved ) && isset( $saved[ $key ] ) ? self::clean( $key, $saved[ $key ] ) : null;
		return null === $value ? self::defaults()[ $key ] : $value;
	}

	/* ---------- one at a time ---------- */

	private static function lock_name( string $name ): string {
		return 'kestrel_' . md5( DB_NAME . '|' . Kestrel_Assistant_DB::table( $name ) );
	}

	/**
	 * Takes a named lock of the database, so that counting and storing are one step
	 * for requests that come at the same moment. It ends with the connection at the latest.
	 */
	public static function lock( string $name ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $name ), self::LOCK_WAIT ) );
	}

	public static function unlock( string $name ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $name ) ) );
	}

	/* ---------- a question of the chat ---------- */

	/**
	 * Decides whether a question may go to the embeddings and to the model. If it may,
	 * the question is stored and counted at once, before any provider is called.
	 *
	 * @param string $token The verified id of the conversation.
	 * @return array{stop:string,dialog_id:int,history:array<int,array{role:string,text:string}>}
	 *         "stop" is the key of the ready-made text to show instead of an answer, '' to go on.
	 */
	public static function admit( string $token, string $question, ?int $now = null ): array {
		$now = null === $now ? time() : $now;
		$out = array( 'stop' => '', 'dialog_id' => 0, 'history' => array() );
		if ( ! self::lock( 'questions' ) ) {
			$out['stop'] = 'busy';
			return $out;
		}
		try {
			$ip_hash     = Kestrel_Assistant_Dialogs::ip_hash();
			$dialog_id   = Kestrel_Assistant_Dialogs::find_row( $token );
			$out['stop'] = self::refusal( $dialog_id, $ip_hash, $now );
			if ( '' !== $out['stop'] ) {
				return $out;
			}
			$dialog_id = $dialog_id ? $dialog_id : Kestrel_Assistant_Dialogs::row_id( $token );
			if ( $dialog_id ) {
				$out['history'] = Kestrel_Assistant_Dialogs::history( $dialog_id, Kestrel_Assistant_Answer::HISTORY_TURNS );
			}
			// A question that could not be counted is not answered.
			if ( ! $dialog_id || ! Kestrel_Assistant_Dialogs::add_question( $dialog_id, $question, $ip_hash, $now ) ) {
				$out['stop'] = 'model_down';
				return $out;
			}
			$out['dialog_id'] = $dialog_id;
			return $out;
		} finally {
			self::unlock( 'questions' );
		}
	}

	/** The key of the text for the first limit that is reached, '' when none is. */
	private static function refusal( int $dialog_id, string $ip_hash, int $now ): string {
		if ( $dialog_id && Kestrel_Assistant_Dialogs::is_closed( $dialog_id ) ) {
			return 'three_refusals';
		}
		if ( $dialog_id && Kestrel_Assistant_Dialogs::questions( $dialog_id ) >= self::get( 'dialog_questions' ) ) {
			return 'dialog_limit';
		}
		if ( Kestrel_Assistant_Usage::visitor_calls_today( $now ) >= self::get( 'day_calls' ) || Kestrel_Assistant_Usage::month_usd( $now ) >= self::get( 'month_usd' ) ) {
			return 'capped';
		}
		$asked = Kestrel_Assistant_Dialogs::questions_from( $ip_hash, $now );
		if ( $asked['hour'] >= self::get( 'ip_hour' ) || $asked['day'] >= self::get( 'ip_day' ) ) {
			return 'busy';
		}
		return '';
	}
}
