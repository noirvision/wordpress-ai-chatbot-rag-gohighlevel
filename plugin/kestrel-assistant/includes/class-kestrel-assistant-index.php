<?php
/**
 * Keeps the knowledge base in step with the published pages.
 *
 * When a page is saved, only the fragments whose text changed get a new vector.
 * Fragments that are no longer on the page are removed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Index {

	const OPTION_INDEXED_AT = 'kestrel_assistant_indexed_at';
	const OPTION_PENDING    = 'kestrel_assistant_index_pending';
	const RETRY_HOOK        = 'kestrel_assistant_retry_index';
	const RETRY_DELAY       = 300;
	const RETRY_LIMIT       = 3;

	public static function hook(): void {
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_save' ), 10, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_delete' ), 10, 1 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry_pending' ) );
	}

	public static function on_save( $post_id, $post ): void {
		if ( ! $post instanceof WP_Post || 'page' !== $post->post_type ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		self::index_post( (int) $post_id );
	}

	public static function on_delete( $post_id ): void {
		self::remove_post( (int) $post_id );
	}

	/** A page is in the knowledge base when it is published and open to everyone. */
	public static function is_indexable( $post ): bool {
		return $post instanceof WP_Post && 'page' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password;
	}

	/** @return WP_Post[] */
	public static function indexable_posts(): array {
		$posts = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		return array_values( array_filter( $posts, array( __CLASS__, 'is_indexable' ) ) );
	}

	/** The text that is turned into a vector: page title, section heading, text of the section. */
	public static function embedding_text( string $page_title, string $section, string $text ): string {
		$head = '' === $section || $section === $page_title ? $page_title : $page_title . ' — ' . $section;
		return $head . "\n" . $text;
	}

	/**
	 * Brings the fragments of one page up to date.
	 *
	 * @param bool $force Make new vectors for every fragment, changed or not.
	 * @return array{ok:bool,post_id:int,fragments:int,embedded:int,kept:int,removed:int,error:string,status:?int}
	 */
	public static function index_post( int $post_id, bool $force = false, ?float $timeout = null ): array {
		global $wpdb;
		$table = Kestrel_Assistant_DB::table( 'fragments' );
		$out   = array( 'ok' => true, 'post_id' => $post_id, 'fragments' => 0, 'embedded' => 0, 'kept' => 0, 'removed' => 0, 'error' => '', 'status' => null );
		$post  = get_post( $post_id );

		if ( ! self::is_indexable( $post ) ) {
			$out['removed'] = self::remove_post( $post_id );
			self::clear_pending( $post_id );
			return $out;
		}

		$fragments = Kestrel_Assistant_Chunker::post_fragments( $post );
		if ( is_wp_error( $fragments ) ) {
			$out['ok']    = false;
			$out['error'] = $fragments->get_error_code();
			return $out;
		}

		$title     = html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$signature = Kestrel_Assistant_AI::embedding_signature();

		// Rows already stored for this page, by hash. Rows made by another embedding model are not reused.
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id, position, page_title, section, content_hash, embedding_model FROM $table WHERE post_id = %d ORDER BY position ASC, id ASC", $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$reusable = array();
		$all_ids  = array();
		foreach ( (array) $rows as $row ) {
			$all_ids[] = (int) $row['id'];
			if ( ! $force && $row['embedding_model'] === $signature ) {
				$reusable[ $row['content_hash'] ][] = $row;
			}
		}

		$keep_ids = array();
		$new      = array();
		foreach ( $fragments as $position => $fragment ) {
			$input = self::embedding_text( $title, $fragment['section'], $fragment['text'] );
			$hash  = hash( 'sha256', $input );
			if ( ! empty( $reusable[ $hash ] ) ) {
				$row        = array_shift( $reusable[ $hash ] );
				$keep_ids[] = (int) $row['id'];
				if ( (int) $row['position'] !== $position || $row['section'] !== $fragment['section'] || $row['page_title'] !== $title ) {
					$wpdb->update(
						$table,
						array( 'position' => $position, 'section' => $fragment['section'], 'page_title' => $title ),
						array( 'id' => (int) $row['id'] ),
						array( '%d', '%s', '%s' ),
						array( '%d' )
					);
				}
				continue;
			}
			$new[] = array( 'position' => $position, 'section' => $fragment['section'], 'text' => $fragment['text'], 'input' => $input, 'hash' => $hash );
		}

		// Fragments that are gone from the page leave the base before anything else, so the chat
		// cannot answer from a text that is no longer published, even if the provider fails below.
		$gone = array_diff( $all_ids, $keep_ids );
		if ( $gone ) {
			$wpdb->query( "DELETE FROM $table WHERE id IN (" . implode( ',', array_map( 'intval', $gone ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$out['removed']   = count( $gone );
		$out['kept']      = count( $keep_ids );
		$out['fragments'] = count( $keep_ids );

		if ( $new ) {
			$embedded      = Kestrel_Assistant_AI::embed( wp_list_pluck( $new, 'input' ), 'document', $timeout );
			$out['status'] = $embedded['status'];
			if ( ! $embedded['ok'] ) {
				$out['ok']    = false;
				$out['error'] = $embedded['error'];
				self::mark_pending( $post_id );
				self::touch();
				return $out;
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			foreach ( $new as $i => $fragment ) {
				$wpdb->insert(
					$table,
					array(
						'post_id'         => $post_id,
						'position'        => $fragment['position'],
						'page_title'      => $title,
						'section'         => $fragment['section'],
						'content'         => $fragment['text'],
						'content_hash'    => $fragment['hash'],
						'embedding'       => self::pack_vector( $embedded['vectors'][ $i ] ),
						'embedding_model' => $signature,
						'indexed_at'      => $now,
					),
					array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
				);
			}
			$out['embedded']   = count( $new );
			$out['fragments'] += count( $new );
		}

		self::clear_pending( $post_id );
		if ( $new || $gone ) {
			self::touch();
		}
		return $out;
	}

	/**
	 * Re-reads every published page. Rows of pages that are no longer published are removed.
	 *
	 * @param bool $force Make new vectors for every fragment.
	 * @return array<int,array<string,mixed>> One result per page, as index_post() returns it.
	 */
	public static function reindex_all( bool $force = true ): array {
		global $wpdb;
		$table   = Kestrel_Assistant_DB::table( 'fragments' );
		$results = array();
		$ids     = array();
		foreach ( self::indexable_posts() as $post ) {
			$ids[]     = (int) $post->ID;
			$results[] = self::index_post( (int) $post->ID, $force, Kestrel_Assistant_AI::EMBEDDING_INDEX_TIMEOUT );
		}
		$where = $ids ? 'WHERE post_id NOT IN (' . implode( ',', $ids ) . ')' : '';
		$wpdb->query( "DELETE FROM $table $where" ); // phpcs:ignore WordPress.DB.PreparedSQL
		self::touch();
		return $results;
	}

	public static function remove_post( int $post_id ): int {
		global $wpdb;
		$removed = (int) $wpdb->delete( Kestrel_Assistant_DB::table( 'fragments' ), array( 'post_id' => $post_id ), array( '%d' ) );
		if ( $removed ) {
			self::touch();
		}
		return $removed;
	}

	/** Records the moment the knowledge base last changed. */
	private static function touch(): void {
		update_option( self::OPTION_INDEXED_AT, time(), false );
	}

	/* ---------- retry after a provider failure ---------- */

	private static function mark_pending( int $post_id ): void {
		$pending             = (array) get_option( self::OPTION_PENDING, array() );
		$pending[ $post_id ] = (int) ( $pending[ $post_id ] ?? 0 ) + 1;
		update_option( self::OPTION_PENDING, $pending, false );
		if ( $pending[ $post_id ] <= self::RETRY_LIMIT && ! wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAY, self::RETRY_HOOK );
		}
	}

	private static function clear_pending( int $post_id ): void {
		$pending = (array) get_option( self::OPTION_PENDING, array() );
		if ( isset( $pending[ $post_id ] ) ) {
			unset( $pending[ $post_id ] );
			update_option( self::OPTION_PENDING, $pending, false );
		}
	}

	/** @return array<int,int> Page ID => failed attempts. */
	public static function pending(): array {
		return array_map( 'intval', (array) get_option( self::OPTION_PENDING, array() ) );
	}

	public static function retry_pending(): void {
		foreach ( self::pending() as $post_id => $attempts ) {
			if ( $attempts <= self::RETRY_LIMIT ) {
				self::index_post( (int) $post_id );
			}
		}
	}

	/* ---------- vectors ---------- */

	/** @param float[] $vector */
	public static function pack_vector( array $vector ): string {
		return base64_encode( pack( 'g*', ...array_values( $vector ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** @return float[] */
	public static function unpack_vector( string $packed ): array {
		$binary = base64_decode( $packed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $binary || '' === $binary ) {
			return array();
		}
		return array_values( (array) unpack( 'g*', $binary ) );
	}

	/**
	 * @return array{fragments:int,pages:int,indexed_at:int,models:string[]}
	 */
	public static function stats(): array {
		global $wpdb;
		$table = Kestrel_Assistant_DB::table( 'fragments' );
		return array(
			'fragments'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ), // phpcs:ignore WordPress.DB.PreparedSQL
			'pages'      => (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM $table" ), // phpcs:ignore WordPress.DB.PreparedSQL
			'indexed_at' => (int) get_option( self::OPTION_INDEXED_AT, 0 ),
			'models'     => array_map( 'strval', (array) $wpdb->get_col( "SELECT DISTINCT embedding_model FROM $table" ) ), // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}
}
