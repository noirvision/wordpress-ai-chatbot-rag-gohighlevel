<?php
/**
 * Finds the fragments closest to a question.
 *
 * Every stored vector is compared with the vector of the question in PHP. That is
 * fine for a few thousand fragments; a larger site needs a vector index in the database.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Search {

	/** How many fragments are taken for the question itself. */
	const LIMIT = 4;

	/** How many fragments a later question of a conversation gets at most. */
	const LIMIT_WITH_PREVIOUS = 6;

	/**
	 * Stand-in for the embedding request, used by the self-test so that no provider is
	 * called. Null means the real thing.
	 *
	 * @var callable|null
	 */
	public static $embed_with = null;

	/**
	 * The first question of a conversation is searched by its own words. A later one is
	 * searched twice, with both vectors made in one request: by its own words, because the
	 * visitor may have changed the topic, and together with the previous question, because
	 * a follow-up ("and until what time?") has no subject without it.
	 *
	 * @param string $question The visitor's current question.
	 * @param string $previous The visitor's previous question in the same conversation, if any.
	 * @return array{ok:bool,fragments:array<int,array<string,mixed>>,seconds:float,error:string,status:?int}
	 */
	public static function find( string $question, string $previous = '', ?bool $task_types = null ): array {
		$texts    = '' === $previous ? array( $question ) : array( $question, $previous . "\n" . $question );
		$embedded = call_user_func( self::$embed_with ?? array( 'Kestrel_Assistant_AI', 'embed' ), $texts, 'query', Kestrel_Assistant_AI::EMBEDDING_TIMEOUT, $task_types );
		$out      = array(
			'ok'        => $embedded['ok'],
			'fragments' => array(),
			'seconds'   => $embedded['seconds'],
			'error'     => $embedded['error'],
			'status'    => $embedded['status'],
		);
		if ( $embedded['ok'] ) {
			$signature        = Kestrel_Assistant_AI::embedding_signature( $task_types );
			$out['fragments'] = self::rank( $embedded['vectors'][0], self::LIMIT, $signature );
			if ( isset( $embedded['vectors'][1] ) ) {
				$out['fragments'] = self::merge( $out['fragments'], self::rank( $embedded['vectors'][1], self::LIMIT_WITH_PREVIOUS, $signature ), self::LIMIT_WITH_PREVIOUS );
			}
		}
		return $out;
	}

	/**
	 * The first list as it is, then the fragments of the second one that are not in it yet,
	 * best first, up to the limit.
	 *
	 * @param array<int,array{id:int}> $first
	 * @param array<int,array{id:int}> $second
	 * @return array<int,array<string,mixed>>
	 */
	public static function merge( array $first, array $second, int $limit ): array {
		$ids = array_column( $first, 'id' );
		foreach ( $second as $fragment ) {
			if ( ! in_array( $fragment['id'], $ids, true ) ) {
				$first[] = $fragment;
				$ids[]   = $fragment['id'];
			}
		}
		return array_slice( $first, 0, $limit );
	}

	/**
	 * The stored fragments ordered by similarity to a vector, best first.
	 *
	 * @param float[] $vector
	 * @return array<int,array{id:int,post_id:int,page_title:string,section:string,text:string,similarity:float}>
	 */
	public static function rank( array $vector, int $limit, string $signature ): array {
		global $wpdb;
		$table = Kestrel_Assistant_DB::table( 'fragments' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, post_id, page_title, section, content, embedding FROM $table WHERE embedding_model = %s", $signature ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$norm  = self::norm( $vector );
		$found = array();
		foreach ( (array) $rows as $row ) {
			$found[] = array(
				'id'         => (int) $row['id'],
				'post_id'    => (int) $row['post_id'],
				'page_title' => (string) $row['page_title'],
				'section'    => (string) $row['section'],
				'text'       => (string) $row['content'],
				'similarity' => self::cosine( $vector, Kestrel_Assistant_Index::unpack_vector( (string) $row['embedding'] ), $norm ),
			);
		}
		usort(
			$found,
			static function ( $a, $b ) {
				return $b['similarity'] <=> $a['similarity'] ?: $a['id'] <=> $b['id'];
			}
		);
		return array_slice( $found, 0, $limit );
	}

	/** @param float[] $v */
	public static function norm( array $v ): float {
		$sum = 0.0;
		foreach ( $v as $x ) {
			$sum += $x * $x;
		}
		return sqrt( $sum );
	}

	/**
	 * Cosine similarity: the dot product divided by both vector lengths. The division is
	 * not skipped, because not every embedding model returns vectors of length 1.
	 *
	 * @param float[]    $a
	 * @param float[]    $b
	 * @param float|null $norm_a Length of $a when the caller already has it.
	 */
	public static function cosine( array $a, array $b, ?float $norm_a = null ): float {
		$count = count( $a );
		if ( 0 === $count || count( $b ) !== $count ) {
			return 0.0;
		}
		$dot = 0.0;
		$sum = 0.0;
		for ( $i = 0; $i < $count; $i++ ) {
			$dot += $a[ $i ] * $b[ $i ];
			$sum += $b[ $i ] * $b[ $i ];
		}
		$norm_a = null === $norm_a ? self::norm( $a ) : $norm_a;
		$norm_b = sqrt( $sum );
		return $norm_a > 0 && $norm_b > 0 ? $dot / ( $norm_a * $norm_b ) : 0.0;
	}
}
