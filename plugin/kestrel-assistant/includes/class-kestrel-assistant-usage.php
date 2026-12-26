<?php
/**
 * Requests and tokens per day. A day is a day of the site's time zone.
 *
 * Every request the plugin sends is counted here, whoever asked for it: a visitor,
 * the indexing of a page or a WP-CLI command.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Usage {

	/** US dollars per million tokens. */
	const PRICE_MODEL_INPUT  = 0.10;
	const PRICE_MODEL_OUTPUT = 0.50;
	const PRICE_EMBEDDING    = 0.15;

	/** The provider does not report embedding tokens, so they are estimated from the length. */
	const CHARS_PER_TOKEN = 4;

	/**
	 * True while a question from the chat on the site is being answered. Only these
	 * requests to the model count towards the daily cap; WP-CLI leaves it false.
	 *
	 * @var bool
	 */
	public static $visitor = false;

	public static function today( ?int $now = null ): string {
		return wp_date( 'Y-m-d', $now );
	}

	/** Requests to the model made for visitors since midnight of the site's time zone. */
	public static function visitor_calls_today( ?int $now = null ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT visitor_calls FROM ' . Kestrel_Assistant_DB::table( 'usage' ) . ' WHERE day = %s', self::today( $now ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Estimated spend of the current month of the site's time zone, whoever asked. */
	public static function month_usd( ?int $now = null ): float {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, SUM(embedding_chars) AS embedding_chars FROM ' . Kestrel_Assistant_DB::table( 'usage' ) . ' WHERE day BETWEEN %s AND %s', wp_date( 'Y-m-01', $now ), wp_date( 'Y-m-t', $now ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return (float) self::with_cost( (array) $row )['usd'];
	}

	public static function add_model_call( int $input_tokens, int $output_tokens ): void {
		self::add(
			array(
				'model_calls'   => 1,
				'visitor_calls' => self::$visitor ? 1 : 0,
				'input_tokens'  => max( 0, $input_tokens ),
				'output_tokens' => max( 0, $output_tokens ),
			)
		);
	}

	/** @param string[] $texts */
	public static function add_embedding_call( array $texts ): void {
		$chars = 0;
		foreach ( $texts as $text ) {
			$chars += mb_strlen( (string) $text );
		}
		self::add(
			array(
				'embedding_calls' => 1,
				'embedding_texts' => count( $texts ),
				'embedding_chars' => $chars,
			)
		);
	}

	/** @param array<string,int> $counts */
	private static function add( array $counts ): void {
		global $wpdb;
		$table   = Kestrel_Assistant_DB::table( 'usage' );
		$columns = array( 'model_calls', 'input_tokens', 'output_tokens', 'embedding_calls', 'embedding_texts', 'embedding_chars', 'visitor_calls' );
		$values  = array();
		$updates = array();
		foreach ( $columns as $column ) {
			$n         = (int) ( $counts[ $column ] ?? 0 );
			$values[]  = $n;
			$updates[] = "$column = $column + $n";
		}
		// One statement, so two requests at the same moment cannot lose a count.
		$wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prepare(
				"INSERT INTO $table (day, " . implode( ', ', $columns ) . ') VALUES (%s, ' . implode( ', ', $values ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', $updates ), // phpcs:ignore WordPress.DB.PreparedSQL
				self::today()
			)
		);
	}

	/**
	 * @return array<int,array<string,mixed>> Newest day first, with the estimated cost of each day.
	 */
	public static function days( int $limit = 30 ): array {
		global $wpdb;
		$table = Kestrel_Assistant_DB::table( 'usage' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table ORDER BY day DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::with_cost( $row );
		}
		return $out;
	}

	/** @return array<string,mixed> */
	public static function totals(): array {
		global $wpdb;
		$table = Kestrel_Assistant_DB::table( 'usage' );
		$row   = $wpdb->get_row( "SELECT COALESCE(SUM(model_calls),0) AS model_calls, COALESCE(SUM(input_tokens),0) AS input_tokens, COALESCE(SUM(output_tokens),0) AS output_tokens, COALESCE(SUM(embedding_calls),0) AS embedding_calls, COALESCE(SUM(embedding_texts),0) AS embedding_texts, COALESCE(SUM(embedding_chars),0) AS embedding_chars FROM $table", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return self::with_cost( (array) $row );
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public static function with_cost( array $row ): array {
		foreach ( array( 'model_calls', 'input_tokens', 'output_tokens', 'embedding_calls', 'embedding_texts', 'embedding_chars', 'visitor_calls' ) as $column ) {
			$row[ $column ] = (int) ( $row[ $column ] ?? 0 );
		}
		$row['embedding_tokens'] = (int) ceil( $row['embedding_chars'] / self::CHARS_PER_TOKEN );
		$row['model_usd']        = ( $row['input_tokens'] * self::PRICE_MODEL_INPUT + $row['output_tokens'] * self::PRICE_MODEL_OUTPUT ) / 1000000;
		$row['embedding_usd']    = $row['embedding_tokens'] * self::PRICE_EMBEDDING / 1000000;
		$row['usd']              = $row['model_usd'] + $row['embedding_usd'];
		return $row;
	}
}
