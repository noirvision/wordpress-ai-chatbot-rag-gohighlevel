<?php
/**
 * The queue that sends stored requests: contact, deal and note in the CRM, and a
 * message in Slack.
 *
 * One run is started by the "wp kestrel-assistant queue" command, which the system
 * cron calls once a minute under flock. The rules of a run:
 *
 * - A step is taken with one conditional UPDATE (waiting -> working). When the
 *   UPDATE changed nothing, another run has the step, and it is skipped. This holds
 *   without flock as well.
 * - "deal" and "note" wait for the contact. "slack" waits for nothing: when the CRM
 *   is down the owner still hears about the request, without a link to the contact.
 * - An explicit refusal is repeated, up to MAX_ATTEMPTS times, with a growing pause.
 *   After the last one the step is "failed", and one message about it goes to Slack
 *   (unless the failed step is a Slack message itself).
 * - No answer within the timeout, or a run that died and left the step "working"
 *   for more than STALE_AFTER seconds: "contact" and "deal" are repeated, because
 *   both begin with a search. "note" and "slack" become "unknown" and are never
 *   repeated by the queue: a person decides in the dashboard.
 *
 * The message about a failure is kept as a fifth row, "alert", which exists only
 * for a request with a failed step. It goes through the same rules as "slack".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Queue {

	const MAX_ATTEMPTS = 5;

	/** Seconds to wait after a refused attempt, by the number of that attempt. */
	const RETRY_AFTER = array( 1 => 60, 2 => 120, 3 => 240, 4 => 480 );

	/** A step left "working" for longer than this belongs to a run that died. */
	const STALE_AFTER = 300;

	/** A run takes no new step after this many seconds, so that the next minute's run can start. */
	const RUN_SECONDS = 45;

	const ALERT = 'alert';

	/** Steps that may be sent again after no answer: each begins with a search. */
	const REPEATABLE = array( 'contact', 'deal' );

	/** The error text of "deal" and "note" when they were not sent because the contact failed. */
	const BLOCKED = 'Not sent: the contact step failed.';

	private static function table(): string {
		return Kestrel_Assistant_DB::table( 'lead_steps' );
	}

	private static function stamp( int $time ): string {
		return gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * One run of the queue.
	 *
	 * @param int|null $now The time of the run. Null means the clock of the server.
	 * @return array{taken:int,done:int,again:int,failed:int,unknown:int,skipped:int,recovered:int}
	 */
	public static function run( ?int $now = null ): array {
		$started = time();
		$clock   = static function () use ( $now ): int {
			return null === $now ? time() : $now;
		};
		$sum     = array( 'taken' => 0, 'done' => 0, 'again' => 0, 'failed' => 0, 'unknown' => 0, 'skipped' => 0, 'recovered' => 0 );

		$sum['recovered'] = self::recover( $clock() );

		// A second pass sends the message about a failure that happened in the first.
		for ( $pass = 0; $pass < 2; $pass++ ) {
			$taken = 0;
			foreach ( self::due( $clock() ) as $row ) {
				if ( time() - $started > self::RUN_SECONDS ) {
					break 2;
				}
				if ( ! self::ready( $row ) ) {
					continue;
				}
				if ( ! self::claim( (int) $row['id'], $clock() ) ) {
					++$sum['skipped'];
					continue;
				}
				++$taken;
				++$sum['taken'];
				try {
					$outcome = self::send( $row );
				} catch ( Throwable $e ) {
					$outcome = Kestrel_Assistant_Outbound::outcome( 'refused', '', 'Error in the code of the step: ' . $e->getMessage() );
				}
				++$sum[ self::record( $row, $outcome, $clock() ) ];
			}
			if ( 0 === $taken ) {
				break;
			}
		}
		return $sum;
	}

	/** @return array<int,array<string,mixed>> Waiting steps whose time has come, in the order they are taken. */
	private static function due( int $now ): array {
		global $wpdb;
		$table = self::table();
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				"SELECT * FROM $table WHERE status = 'waiting' AND next_at <= %s ORDER BY lead_id ASC, FIELD(step, 'contact', 'deal', 'note', 'slack', 'alert'), id ASC LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL
				self::stamp( $now )
			),
			ARRAY_A
		);
	}

	/** The row of one step of a request, read now. */
	private static function step( int $lead_id, string $step ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE lead_id = %d AND step = %s', $lead_id, $step ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ? $row : null;
	}

	/** "deal" and "note" need the contact; the other steps need nothing. */
	private static function ready( array $row ): bool {
		if ( 'deal' !== $row['step'] && 'note' !== $row['step'] ) {
			return true;
		}
		$contact = self::step( (int) $row['lead_id'], 'contact' );
		return null !== $contact && 'done' === $contact['status'];
	}

	/** The id of the contact of a request in the CRM, '' while the contact step is not done. */
	private static function contact_id( int $lead_id ): string {
		$contact = self::step( $lead_id, 'contact' );
		if ( null === $contact || 'done' !== $contact['status'] ) {
			return '';
		}
		return Kestrel_Assistant_CRM::result_id( (string) $contact['result'] );
	}

	/**
	 * Takes a step: waiting -> working, in one UPDATE with a condition.
	 *
	 * @return bool False when the step was not waiting any more: another run took it.
	 */
	public static function claim( int $step_id, ?int $now = null ): bool {
		global $wpdb;
		$time    = self::stamp( null === $now ? time() : $now );
		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'working', taken_at = %s, attempts = attempts + 1, updated_at = %s WHERE id = %d AND status = 'waiting'", // phpcs:ignore WordPress.DB.PreparedSQL
				$time,
				$time,
				$step_id
			)
		);
		return 1 === $changed;
	}

	/**
	 * Sends one step.
	 *
	 * @return array{kind:string,result:string,error:string}
	 */
	private static function send( array $row ): array {
		$lead_id = (int) $row['lead_id'];
		$lead    = Kestrel_Assistant_Leads::get( $lead_id );
		if ( null === $lead ) {
			return Kestrel_Assistant_Outbound::outcome( 'refused', '', 'The request of this step does not exist any more.' );
		}
		switch ( $row['step'] ) {
			case 'contact':
				return Kestrel_Assistant_CRM::contact( $lead );
			case 'deal':
				return Kestrel_Assistant_CRM::deal( $lead, self::contact_id( $lead_id ) );
			case 'note':
				return Kestrel_Assistant_CRM::note( self::contact_id( $lead_id ), Kestrel_Assistant_Leads::note_text( $lead ) );
			case 'slack':
				return Kestrel_Assistant_Slack::send( Kestrel_Assistant_Slack::lead_text( $lead, Kestrel_Assistant_CRM::contact_url( self::contact_id( $lead_id ) ) ) );
			case self::ALERT:
				return Kestrel_Assistant_Slack::send( Kestrel_Assistant_Slack::failure_text( $lead, (string) $row['result'] ) );
		}
		return Kestrel_Assistant_Outbound::outcome( 'refused', '', 'Unknown step.' );
	}

	/**
	 * Writes down what came of a step that this run took.
	 *
	 * @param array $row     The row as it was before it was taken.
	 * @param array $outcome What the step returned.
	 * @return string "done", "again", "failed" or "unknown".
	 */
	private static function record( array $row, array $outcome, int $now ): string {
		$id       = (int) $row['id'];
		$attempts = (int) $row['attempts'] + 1;

		if ( 'ok' === $outcome['kind'] ) {
			$result = '' !== $outcome['result'] ? $outcome['result'] : (string) $row['result'];
			self::finish( $id, 'done', '', $now, $result );
			return 'done';
		}
		if ( 'no_answer' === $outcome['kind'] && ! in_array( $row['step'], self::REPEATABLE, true ) ) {
			self::finish( $id, 'unknown', rtrim( $outcome['error'], '. ' ) . '. Whether it was delivered is not known, so it is not repeated.', $now );
			return 'unknown';
		}
		return self::again_or_failed( $row, $attempts, $outcome['error'], $now );
	}

	/** Back to waiting with a pause, or "failed" after the last attempt. */
	private static function again_or_failed( array $row, int $attempts, string $error, int $now, int $pause = -1 ): string {
		global $wpdb;
		$id = (int) $row['id'];
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			self::finish( $id, 'failed', $error, $now );
			self::after_failure( (int) $row['lead_id'], (string) $row['step'], $now );
			return 'failed';
		}
		$pause = $pause >= 0 ? $pause : ( self::RETRY_AFTER[ $attempts ] ?? 480 );
		$wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'waiting', next_at = %s, error = %s, updated_at = %s WHERE id = %d AND status = 'working'", // phpcs:ignore WordPress.DB.PreparedSQL
				self::stamp( $now + $pause ),
				$error,
				self::stamp( $now ),
				$id
			)
		);
		return 'again';
	}

	private static function finish( int $step_id, string $status, string $error, int $now, ?string $result = null ): void {
		global $wpdb;
		$table = self::table();
		if ( null === $result ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, error = %s, updated_at = %s WHERE id = %d AND status = 'working'", $status, $error, self::stamp( $now ), $step_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		} else {
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, error = %s, result = %s, updated_at = %s WHERE id = %d AND status = 'working'", $status, $error, $result, self::stamp( $now ), $step_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
	}

	/**
	 * A step failed for good. Without a contact the deal and the note cannot be
	 * sent, so they fail with it. One message about the failure goes to Slack,
	 * unless the failed step is a Slack message itself.
	 */
	private static function after_failure( int $lead_id, string $step, int $now ): void {
		global $wpdb;
		$table = self::table();
		$time  = self::stamp( $now );
		if ( 'contact' === $step ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'failed', error = %s, updated_at = %s WHERE lead_id = %d AND step IN ('deal', 'note') AND status = 'waiting'", self::BLOCKED, $time, $lead_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		if ( 'slack' === $step || self::ALERT === $step ) {
			return;
		}
		// One "alert" row per request. A later failure of another step sends it again;
		// "attempts" is set before "status", because the second assignment reads the first.
		$wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				"INSERT INTO $table (lead_id, step, status, attempts, taken_at, next_at, error, result, updated_at) VALUES (%d, %s, 'waiting', 0, NULL, %s, '', %s, %s)
				ON DUPLICATE KEY UPDATE attempts = IF(status = 'working', attempts, 0), next_at = IF(status = 'working', next_at, VALUES(next_at)), error = IF(status = 'working', error, ''), result = VALUES(result), updated_at = VALUES(updated_at), status = IF(status = 'working', status, 'waiting')", // phpcs:ignore WordPress.DB.PreparedSQL
				$lead_id,
				self::ALERT,
				$time,
				$step,
				$time
			)
		);
	}

	/**
	 * Steps left "working" by a run that died.
	 *
	 * @return int How many were found and settled.
	 */
	private static function recover( int $now ): int {
		global $wpdb;
		$table = self::table();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status = 'working' AND taken_at <= %s ORDER BY id ASC", self::stamp( $now - self::STALE_AFTER ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$count = 0;
		foreach ( $rows as $row ) {
			$error = 'The run that took this step stopped before an answer came.';
			if ( in_array( $row['step'], self::REPEATABLE, true ) ) {
				// Due at once: the step begins with a search, so nothing is created twice.
				self::again_or_failed( $row, (int) $row['attempts'], $error, $now, 0 );
			} else {
				self::finish( (int) $row['id'], 'unknown', $error . ' Whether it was delivered is not known, so it is not repeated.', $now );
			}
			++$count;
		}
		return $count;
	}

	/**
	 * The "Retry" button of the dashboard: a failed or unknown step waits again,
	 * with its attempts counted from zero. With the contact come back the deal and
	 * the note that were not sent because of it. Those two cannot be retried on
	 * their own while the contact is failed: they would wait for it for ever.
	 */
	public static function retry( int $step_id, ?int $now = null ): bool {
		global $wpdb;
		$table = self::table();
		$time  = self::stamp( null === $now ? time() : $now );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $step_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row || self::is_blocked( $row ) ) {
			return false;
		}
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'waiting', attempts = 0, next_at = %s, error = '', taken_at = NULL, updated_at = %s WHERE id = %d AND status IN ('failed', 'unknown')", $time, $time, $step_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( 1 !== $changed ) {
			return false;
		}
		if ( 'contact' === $row['step'] ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'waiting', attempts = 0, next_at = %s, error = '', taken_at = NULL, updated_at = %s WHERE lead_id = %d AND step IN ('deal', 'note') AND status = 'failed' AND error = %s", $time, $time, (int) $row['lead_id'], self::BLOCKED ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return true;
	}

	/** True for a deal or a note that failed only because the contact did. */
	public static function is_blocked( array $step ): bool {
		return 'failed' === $step['status'] && self::BLOCKED === $step['error'] && in_array( $step['step'], array( 'deal', 'note' ), true );
	}

	/** @return array<string,int> How many steps are in each state. */
	public static function counts(): array {
		global $wpdb;
		$out = array( 'waiting' => 0, 'working' => 0, 'done' => 0, 'failed' => 0, 'unknown' => 0 );
		foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . self::table() . ' GROUP BY status', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}
}
