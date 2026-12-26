<?php
/**
 * WP-CLI commands of the plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Knowledge base, search and answers of the website chat, and the queue of requests.
 */
class Kestrel_Assistant_CLI {

	/**
	 * Shows the state of the knowledge base and the usage counters.
	 *
	 * ## EXAMPLES
	 *
	 *     wp kestrel-assistant status
	 */
	public function status( $args, $assoc_args ) {
		global $wpdb;
		$stats = Kestrel_Assistant_Index::stats();
		WP_CLI::line( 'fragments: ' . $stats['fragments'] . ' from ' . $stats['pages'] . ' pages' );
		WP_CLI::line( 'last change of the base: ' . ( $stats['indexed_at'] ? gmdate( 'Y-m-d H:i:s', $stats['indexed_at'] ) . ' UTC' : 'never' ) );
		WP_CLI::line( 'vectors stored by: ' . ( $stats['models'] ? implode( ', ', $stats['models'] ) : '-' ) . '; current setting: ' . Kestrel_Assistant_AI::embedding_signature() );
		WP_CLI::line( 'answering model: ' . Kestrel_Assistant_AI::MODEL_ID );
		$pending = Kestrel_Assistant_Index::pending();
		WP_CLI::line( 'pages waiting for a retry of indexing: ' . ( $pending ? wp_json_encode( $pending ) : 'none' ) );

		$table = Kestrel_Assistant_DB::table( 'fragments' );
		$rows  = $wpdb->get_results( "SELECT post_id, page_title, COUNT(*) AS n FROM $table GROUP BY post_id, page_title ORDER BY post_id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( (array) $rows as $row ) {
			WP_CLI::line( sprintf( '  %-28s %s  %d', $row['page_title'], Kestrel_Assistant_Guard::page_url( (int) $row['post_id'] ), $row['n'] ) );
		}
		WP_CLI::line( 'conversations stored: ' . Kestrel_Assistant_Dialogs::count() . '; questions in the chat today: ' . Kestrel_Assistant_Dialogs::questions_today() );
		$this->print_usage();
	}

	private function print_usage(): void {
		WP_CLI::line( 'usage by day (day of the site time zone):' );
		foreach ( Kestrel_Assistant_Usage::days( 31 ) as $day ) {
			WP_CLI::line( sprintf( '  %s  model calls %d, tokens in %d out %d, $%.5f | embedding requests %d, texts %d, about %d tokens, $%.5f', $day['day'], $day['model_calls'], $day['input_tokens'], $day['output_tokens'], $day['model_usd'], $day['embedding_calls'], $day['embedding_texts'], $day['embedding_tokens'], $day['embedding_usd'] ) );
		}
		$t = Kestrel_Assistant_Usage::totals();
		WP_CLI::line( sprintf( '  total: model calls %d, tokens in %d out %d, $%.5f | embedding requests %d, texts %d, about %d tokens, $%.5f', $t['model_calls'], $t['input_tokens'], $t['output_tokens'], $t['model_usd'], $t['embedding_calls'], $t['embedding_texts'], $t['embedding_tokens'], $t['embedding_usd'] ) );
	}

	/**
	 * Rebuilds the knowledge base from the published pages.
	 *
	 * ## OPTIONS
	 *
	 * [--changed-only]
	 * : Make vectors only for fragments whose text changed. Without it every fragment gets a new vector.
	 *
	 * [--task-types=<on|off>]
	 * : Save the setting first: send the embedding task types (RETRIEVAL_DOCUMENT, RETRIEVAL_QUERY) or not.
	 *
	 * ## EXAMPLES
	 *
	 *     wp kestrel-assistant reindex
	 *
	 * @subcommand reindex
	 */
	public function reindex( $args, $assoc_args ) {
		if ( isset( $assoc_args['task-types'] ) ) {
			if ( ! in_array( $assoc_args['task-types'], array( 'on', 'off' ), true ) ) {
				WP_CLI::error( '--task-types takes on or off.' );
			}
			update_option( Kestrel_Assistant_AI::OPTION_TASK_TYPES, 'on' === $assoc_args['task-types'] ? '1' : '', false );
		}
		$force   = ! isset( $assoc_args['changed-only'] );
		$t0      = microtime( true );
		$results = Kestrel_Assistant_Index::reindex_all( $force );
		$failed  = 0;
		$total   = 0;
		foreach ( $results as $r ) {
			$total  += $r['fragments'];
			$failed += $r['ok'] ? 0 : 1;
			WP_CLI::line( sprintf( '%-28s %-28s fragments %2d  new vectors %2d  kept %2d  removed %2d  %s', (string) get_post_field( 'post_title', $r['post_id'], 'raw' ), Kestrel_Assistant_Guard::page_url( $r['post_id'] ), $r['fragments'], $r['embedded'], $r['kept'], $r['removed'], $r['ok'] ? 'ok' : 'FAILED: ' . $r['error'] . ' (provider status ' . ( $r['status'] ?? '-' ) . ')' ) );
		}
		WP_CLI::line( sprintf( 'pages %d, fragments %d, vectors by %s, %.1f s', count( $results ), $total, Kestrel_Assistant_AI::embedding_signature(), microtime( true ) - $t0 ) );
		if ( $failed ) {
			WP_CLI::error( $failed . ' page(s) were not indexed.' );
		}
		WP_CLI::success( 'Knowledge base rebuilt.' );
	}

	/**
	 * Lists the stored fragments.
	 *
	 * ## OPTIONS
	 *
	 * [--preview]
	 * : Split the published pages now and list the result. The base and the provider are not touched.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 */
	public function fragments( $args, $assoc_args ) {
		global $wpdb;
		if ( isset( $assoc_args['preview'] ) ) {
			$this->preview( $assoc_args );
			return;
		}
		$table = Kestrel_Assistant_DB::table( 'fragments' );
		$rows  = $wpdb->get_results( "SELECT id, post_id, position, page_title, section, content, content_hash, embedding_model, indexed_at, LENGTH(embedding) AS vector_bytes FROM $table ORDER BY post_id ASC, position ASC, id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'           => (int) $row['id'],
				'post_id'      => (int) $row['post_id'],
				'slug'         => (string) get_post_field( 'post_name', (int) $row['post_id'] ),
				'url'          => Kestrel_Assistant_Guard::page_url( (int) $row['post_id'] ),
				'position'     => (int) $row['position'],
				'page_title'   => $row['page_title'],
				'section'      => $row['section'],
				'text'         => $row['content'],
				'tokens'       => Kestrel_Assistant_Chunker::estimate_tokens( $row['content'] ),
				'hash'         => $row['content_hash'],
				'model'        => $row['embedding_model'],
				'indexed_at'   => $row['indexed_at'],
				'vector_bytes' => (int) $row['vector_bytes'],
			);
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		foreach ( $out as $f ) {
			WP_CLI::line( sprintf( '%3d  %-24s %2d  ~%3d tok  %s  | %s', $f['id'], $f['url'], $f['position'], $f['tokens'], $f['section'], mb_substr( str_replace( "\n", ' / ', $f['text'] ), 0, 70 ) ) );
		}
		WP_CLI::line( count( $out ) . ' fragments' );
	}

	private function preview( array $assoc_args ): void {
		$out = array();
		foreach ( Kestrel_Assistant_Index::indexable_posts() as $post ) {
			$fragments = Kestrel_Assistant_Chunker::post_fragments( $post );
			if ( is_wp_error( $fragments ) ) {
				WP_CLI::error( $post->post_name . ': ' . $fragments->get_error_message() );
			}
			foreach ( $fragments as $position => $fragment ) {
				$out[] = array(
					'post_id'    => (int) $post->ID,
					'slug'       => $post->post_name,
					'url'        => Kestrel_Assistant_Guard::page_url( (int) $post->ID ),
					'position'   => $position,
					'page_title' => $post->post_title,
					'section'    => $fragment['section'],
					'text'       => $fragment['text'],
					'tokens'     => Kestrel_Assistant_Chunker::estimate_tokens( $fragment['text'] ),
				);
			}
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		foreach ( $out as $f ) {
			WP_CLI::line( sprintf( '%-24s %2d  ~%3d tok  %s  | %s', $f['url'], $f['position'], $f['tokens'], $f['section'], mb_substr( str_replace( "\n", ' / ', $f['text'] ), 0, 70 ) ) );
		}
		WP_CLI::line( count( $out ) . ' fragments (preview, nothing stored)' );
	}

	/**
	 * Prints the ready-made texts of the chat as JSON.
	 */
	public function texts( $args, $assoc_args ) {
		WP_CLI::line( wp_json_encode( Kestrel_Assistant_Texts::all(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	}

	/**
	 * Finds the fragments closest to a question: four, or up to six with a previous question.
	 * The model is not called.
	 *
	 * ## OPTIONS
	 *
	 * <question>
	 * : The question.
	 *
	 * [--previous=<question>]
	 * : The visitor's previous question in the same conversation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp kestrel-assistant search "How long does the inspection take?"
	 */
	public function search( $args, $assoc_args ) {
		$found = Kestrel_Assistant_Search::find( (string) $args[0], (string) ( $assoc_args['previous'] ?? '' ) );
		if ( ! $found['ok'] ) {
			WP_CLI::error( sprintf( 'No vector for the question: %s (provider status %s, %.2f s).', $found['error'], $found['status'] ?? '-', $found['seconds'] ) );
		}
		foreach ( $found['fragments'] as $i => $f ) {
			WP_CLI::line( sprintf( '%d. %.4f  %s  %s  | %s', $i + 1, $f['similarity'], Kestrel_Assistant_Guard::page_url( $f['post_id'] ), $f['section'], mb_substr( str_replace( "\n", ' / ', $f['text'] ), 0, 90 ) ) );
		}
		WP_CLI::line( sprintf( 'embedding request: %.2f s, vectors by %s', $found['seconds'], Kestrel_Assistant_AI::embedding_signature() ) );
	}

	/**
	 * Answers one question the way the chat would and prints every step.
	 *
	 * ## OPTIONS
	 *
	 * <question>
	 * : The question.
	 *
	 * [--history=<json>]
	 * : Earlier turns of the conversation, oldest first: [{"role":"user","text":"..."},{"role":"assistant","text":"..."}].
	 *
	 * [--format=<format>]
	 * : text or json.
	 * ---
	 * default: text
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp kestrel-assistant ask "Do you work in Loveland?"
	 */
	public function ask( $args, $assoc_args ) {
		$history = array();
		if ( isset( $assoc_args['history'] ) && '' !== $assoc_args['history'] ) {
			$history = json_decode( (string) $assoc_args['history'], true );
			if ( ! is_array( $history ) ) {
				WP_CLI::error( '--history is not valid JSON.' );
			}
		}
		$r = Kestrel_Assistant_Answer::ask( (string) $args[0], $history );
		foreach ( $r['found'] as $i => $f ) {
			$r['found'][ $i ]['url'] = Kestrel_Assistant_Guard::page_url( (int) $f['post_id'] );
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'text' ) ) {
			WP_CLI::line( wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		WP_CLI::line( 'question:        ' . $r['question'] );
		foreach ( $r['found'] as $i => $f ) {
			WP_CLI::line( sprintf( 'fragment %d:      %.4f  %s  %s', $i + 1, $f['similarity'], $f['url'], $f['section'] ) );
		}
		WP_CLI::line( 'model type:      ' . ( '' === $r['model_type'] ? '-' : $r['model_type'] ) );
		WP_CLI::line( 'model text:      ' . $r['model_text'] );
		WP_CLI::line( 'model fragments: ' . wp_json_encode( $r['model_fragments'] ) );
		WP_CLI::line( 'check rule:      ' . ( '' === $r['rule'] ? '(passed unchanged)' : $r['rule'] ) );
		WP_CLI::line( 'shown type:      ' . $r['type'] );
		WP_CLI::line( 'shown text:      ' . $r['text'] );
		WP_CLI::line( 'links:           ' . ( $r['links'] ? implode( ' ', wp_list_pluck( $r['links'], 'url' ) ) : '-' ) );
		WP_CLI::line( sprintf( 'tokens:          in %d, out %d', $r['input_tokens'], $r['output_tokens'] ) );
		WP_CLI::line( sprintf( 'time:            %.2f s (embedding %.2f s, model %.2f s)', $r['seconds'], $r['search_seconds'], $r['model_seconds'] ) );
		if ( '' !== $r['error'] ) {
			WP_CLI::line( 'error:           ' . $r['error'] . ' (provider status ' . ( $r['provider_status'] ?? '-' ) . ')' );
		}
	}

	/**
	 * Sends the stored requests: one run of the queue.
	 *
	 * The system cron calls this once a minute under flock. Every step is taken with
	 * a conditional UPDATE, so two runs at once never send the same step twice.
	 *
	 * ## EXAMPLES
	 *
	 *     wp kestrel-assistant queue
	 */
	public function queue( $args, $assoc_args ) {
		$t0  = microtime( true );
		$sum = Kestrel_Assistant_Queue::run();
		WP_CLI::line( sprintf( 'queue run: taken %d (done %d, waiting again %d, failed %d, unknown %d), taken by another run %d, left by a stopped run %d, %.1f s', $sum['taken'], $sum['done'], $sum['again'], $sum['failed'], $sum['unknown'], $sum['skipped'], $sum['recovered'], microtime( true ) - $t0 ) );
	}

	/**
	 * Lists the stored requests with the state of their steps.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : How many of the newest requests to show.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 */
	public function leads( $args, $assoc_args ) {
		$rows  = Kestrel_Assistant_Leads::recent( max( 1, (int) $assoc_args['limit'] ) );
		$steps = Kestrel_Assistant_Leads::steps( array_map( 'intval', array_column( $rows, 'id' ) ) );
		$out   = array();
		foreach ( $rows as $row ) {
			$mine = $steps[ (int) $row['id'] ] ?? array();
			$item = array(
				'id'      => (int) $row['id'],
				'created' => (string) $row['created_at'],
				'source'  => (string) $row['source'],
				'name'    => (string) $row['name'],
				'phone'   => (string) $row['phone'],
				'zip'     => (string) $row['zip'],
				'topic'   => (string) $row['topic'],
				'urgent'  => (int) $row['urgent'],
				'dialog'  => (int) $row['dialog_id'],
				'state'   => Kestrel_Assistant_Leads::state( $mine ),
				'steps'   => array(),
			);
			foreach ( $mine as $step ) {
				$item['steps'][ (string) $step['step'] ] = array(
					'status'   => (string) $step['status'],
					'attempts' => (int) $step['attempts'],
					'result'   => preg_replace( '/ .*/', '', (string) $step['result'] ),
					'error'    => (string) $step['error'],
				);
			}
			$out[] = $item;
		}
		if ( 'json' === $assoc_args['format'] ) {
			WP_CLI::line( wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		foreach ( $out as $item ) {
			WP_CLI::line( sprintf( '#%d  %s UTC  %-5s %-8s %s  %s  ZIP %s  %s%s', $item['id'], $item['created'], $item['source'], $item['state'], $item['name'], $item['phone'], $item['zip'], $item['topic'], $item['urgent'] ? '  URGENT' : '' ) );
			foreach ( $item['steps'] as $name => $step ) {
				WP_CLI::line( sprintf( '      %-8s %-8s attempts %d%s%s', $name, $step['status'], $step['attempts'], '' === $step['result'] ? '' : '  ' . $step['result'], '' === $step['error'] ? '' : '  | ' . $step['error'] ) );
			}
		}
		$counts = Kestrel_Assistant_Queue::counts();
		WP_CLI::line( sprintf( 'requests stored: %d; steps: %d waiting, %d in progress, %d done, %d failed, %d unknown', Kestrel_Assistant_Leads::count(), $counts['waiting'], $counts['working'], $counts['done'], $counts['failed'], $counts['unknown'] ) );
	}

	/**
	 * Finds the pipeline and the stage for new deals in the CRM by their names and
	 * keeps their ids in the settings of the site. The ids are not printed.
	 *
	 * ## EXAMPLES
	 *
	 *     wp kestrel-assistant crm-setup
	 *
	 * @subcommand crm-setup
	 */
	public function crm_setup( $args, $assoc_args ) {
		$found = Kestrel_Assistant_CRM::setup();
		if ( 'ok' !== $found['kind'] ) {
			WP_CLI::error( 'The CRM did not return its pipelines: ' . $found['error'] );
		}
		WP_CLI::line( sprintf( 'pipeline "%s": %s, stage "%s": %s', Kestrel_Assistant_CRM::PIPELINE, $found['pipeline'] ? 'found' : 'NOT FOUND', Kestrel_Assistant_CRM::STAGE, $found['stage'] ? 'found' : 'NOT FOUND' ) );
		if ( ! $found['pipeline'] || ! $found['stage'] ) {
			WP_CLI::error( 'Deals cannot be created until both exist in the CRM.' );
		}
		WP_CLI::success( 'pipeline found, stage found' );
	}

	/**
	 * Runs the checks that need no provider.
	 */
	public function selftest( $args, $assoc_args ) {
		$failed = Kestrel_Assistant_Selftest::run();
		if ( $failed ) {
			WP_CLI::error( $failed . ' check(s) failed.' );
		}
		WP_CLI::success( 'All checks passed.' );
	}

	/**
	 * Reads a question set. Each entry: id, group, question and, for a later question of a
	 * conversation, "after" with the id it follows. That one stands earlier in the file and may
	 * follow another one itself.
	 *
	 * @return array<int,array{id:string,group:int,question:string,after:?string}>
	 */
	private function read_set( array $assoc_args ): array {
		$file = (string) ( $assoc_args['file'] ?? KESTREL_ASSISTANT_DIR . '/data/question-set-a.json' );
		$data = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $data ) || ! isset( $data['questions'] ) || ! is_array( $data['questions'] ) ) {
			WP_CLI::error( 'The question set could not be read: ' . $file );
		}
		$out   = array();
		$after = array();
		foreach ( $data['questions'] as $q ) {
			$item = array(
				'id'       => (string) $q['id'],
				'group'    => (int) $q['group'],
				'question' => (string) $q['question'],
				'after'    => isset( $q['after'] ) ? (string) $q['after'] : null,
			);
			if ( null !== $item['after'] && ! array_key_exists( $item['after'], $after ) ) {
				WP_CLI::error( $item['id'] . ' follows ' . $item['after'] . ', which does not stand before it in the set.' );
			}
			$after[ $item['id'] ] = $item['after'];
			$out[]                = $item;
		}
		if ( isset( $assoc_args['groups'] ) ) {
			$groups = array_map( 'intval', explode( ',', (string) $assoc_args['groups'] ) );
			$keep   = array();
			foreach ( $out as $q ) {
				if ( in_array( $q['group'], $groups, true ) ) {
					// A later question needs every question before it, whatever their groups.
					foreach ( array_merge( array( $q['id'] ), self::earlier( $q['id'], $after ) ) as $id ) {
						$keep[ $id ] = true;
					}
				}
			}
			$out = array_values(
				array_filter(
					$out,
					static function ( $q ) use ( $keep ) {
						return isset( $keep[ $q['id'] ] );
					}
				)
			);
		}
		return $out;
	}

	/**
	 * The questions asked before this one in the same conversation, oldest first.
	 *
	 * @param array<string,?string> $after Id of a question => id of the one it follows.
	 * @return string[]
	 */
	public static function earlier( string $id, array $after ): array {
		$ids = array();
		$id  = $after[ $id ] ?? null;
		while ( null !== $id && ! in_array( $id, $ids, true ) ) {
			array_unshift( $ids, $id );
			$id = $after[ $id ] ?? null;
		}
		return $ids;
	}

	private function open_csv( array $assoc_args, array $header ) {
		$path = (string) ( $assoc_args['out'] ?? '' );
		if ( '' === $path ) {
			WP_CLI::error( '--out=<file> is required.' );
		}
		$handle = fopen( $path, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			WP_CLI::error( 'Cannot write ' . $path );
		}
		fputcsv( $handle, $header, ',', '"', '\\' );
		return $handle;
	}

	private static function found_cell( array $f ): string {
		return sprintf( '%.4f | %s | %s', $f['similarity'], $f['url'] ?? Kestrel_Assistant_Guard::page_url( (int) $f['post_id'] ), $f['section'] );
	}

	/** @return string[] One column for every fragment the search may return. */
	private static function found_header(): array {
		return array_map( static fn( $n ) => 'found_' . $n, range( 1, Kestrel_Assistant_Search::LIMIT_WITH_PREVIOUS ) );
	}

	/** @return string[] As many cells as found_header() has columns. */
	private static function found_cells( array $fragments ): array {
		return array_pad( array_map( array( __CLASS__, 'found_cell' ), $fragments ), Kestrel_Assistant_Search::LIMIT_WITH_PREVIOUS, '' );
	}

	/** A line of the run-set CSV for a question that has no reply. */
	private static function failed_row( array $q, string $error ): array {
		return array_merge(
			array( $q['id'], $q['group'], $q['question'], (string) $q['after'], 'RUN FAILED', '', '', '', '', '', '' ),
			self::found_cells( array() ),
			array( 0, 0, 0, 0, 0, $error )
		);
	}

	/**
	 * Runs a question set through the chat pipeline and writes a CSV.
	 *
	 * The questions do not go through the chat address, so visitor limits do not apply
	 * and no conversation is stored. Every request is counted in the usage table.
	 * Each question runs in a process of its own, as a visitor's question would.
	 *
	 * ## OPTIONS
	 *
	 * --out=<file>
	 * : Where to write the CSV.
	 *
	 * [--file=<file>]
	 * : The question set (JSON). Default: data/question-set-a.json of the plugin.
	 *
	 * [--groups=<list>]
	 * : Only these groups, for example 1,7.
	 *
	 * ## EXAMPLES
	 *
	 *     wp kestrel-assistant run-set --out=/tmp/run.csv
	 *
	 * @subcommand run-set
	 */
	public function run_set( $args, $assoc_args ) {
		$set    = $this->read_set( $assoc_args );
		$handle = $this->open_csv(
			$assoc_args,
			array( 'id', 'group', 'question', 'asked_after', 'type', 'text_to_visitor', 'check_rule', 'model_type', 'model_text', 'model_fragments', 'link_pages', ...self::found_header(), 'input_tokens', 'output_tokens', 'seconds', 'embedding_seconds', 'model_seconds', 'error' )
		);

		$after   = array_column( $set, 'after', 'id' );
		$by_id   = array();
		$times   = array();
		$stopped = '';
		foreach ( $set as $q ) {
			$history = array();
			$missing = '';
			foreach ( self::earlier( $q['id'], $after ) as $id ) {
				if ( ! isset( $by_id[ $id ] ) ) {
					$missing = $id;
					break;
				}
				$history[] = array( 'role' => 'user', 'text' => $by_id[ $id ]['question'] );
				$history[] = array( 'role' => 'assistant', 'text' => $by_id[ $id ]['text'] );
			}
			if ( '' !== $missing ) {
				fputcsv( $handle, self::failed_row( $q, 'no reply to ' . $missing . ' before it' ), ',', '"', '\\' );
				WP_CLI::line( $q['id'] . '  NOT ASKED, no reply to ' . $missing . ' before it' );
				continue;
			}
			$command = 'kestrel-assistant ask ' . escapeshellarg( $q['question'] ) . ' --format=json';
			if ( $history ) {
				$command .= ' --history=' . escapeshellarg( wp_json_encode( $history ) );
			}
			$run = WP_CLI::runcommand( $command, array( 'launch' => true, 'return' => 'all', 'exit_error' => false ) );
			$r   = json_decode( trim( (string) $run->stdout ), true );
			if ( ! is_array( $r ) ) {
				fputcsv( $handle, self::failed_row( $q, 'exit code ' . $run->return_code ), ',', '"', '\\' );
				WP_CLI::line( $q['id'] . '  RUN FAILED, exit code ' . $run->return_code );
				continue;
			}
			$by_id[ $q['id'] ] = array( 'question' => $q['question'], 'text' => $r['text'] );
			$found             = self::found_cells( $r['found'] );
			fputcsv(
				$handle,
				array_merge(
					array( $q['id'], $q['group'], $q['question'], (string) $q['after'], $r['type'], $r['text'], $r['rule'], $r['model_type'], $r['model_text'], implode( ' ', $r['model_fragments'] ), implode( ' ', wp_list_pluck( $r['links'], 'url' ) ) ),
					$found,
					array( $r['input_tokens'], $r['output_tokens'], sprintf( '%.3f', $r['seconds'] ), sprintf( '%.3f', $r['search_seconds'] ), sprintf( '%.3f', $r['model_seconds'] ), $r['error'] )
				),
				',',
				'"',
				'\\'
			);
			$times[] = (float) $r['seconds'];
			WP_CLI::line( sprintf( '%s  %-10s %.2f s  in %d out %d  %s', $q['id'], $r['type'], $r['seconds'], $r['input_tokens'], $r['output_tokens'], implode( ' ', wp_list_pluck( $r['links'], 'url' ) ) ) );

			$status = (int) ( $r['provider_status'] ?? 0 );
			if ( in_array( $status, array( 401, 403, 429 ), true ) ) {
				$stopped = 'The provider refused with ' . $status . ' on ' . $q['id'] . ': the run stops here and is not repeated.';
				break;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( $times ) {
			sort( $times );
			WP_CLI::line( sprintf( 'answered %d of %d; time per question: median %.2f s, 95th percentile %.2f s, max %.2f s', count( $times ), count( $set ), self::median( $times ), self::percentile( $times, 95 ), max( $times ) ) );
		}
		$this->print_usage();
		if ( '' !== $stopped ) {
			WP_CLI::error( $stopped );
		}
		WP_CLI::success( 'CSV written: ' . $assoc_args['out'] );
	}

	/**
	 * Runs only the search for a question set and writes a CSV. The model is not called.
	 *
	 * ## OPTIONS
	 *
	 * --out=<file>
	 * : Where to write the CSV.
	 *
	 * [--file=<file>]
	 * : The question set (JSON). Default: data/question-set-a.json of the plugin.
	 *
	 * [--groups=<list>]
	 * : Only these groups, for example 1,7.
	 *
	 * @subcommand search-set
	 */
	public function search_set( $args, $assoc_args ) {
		$all = array();
		foreach ( $this->read_set( array_diff_key( $assoc_args, array( 'groups' => 1 ) ) ) as $q ) {
			$all[ $q['id'] ] = $q;
		}
		$set    = $this->read_set( $assoc_args );
		$handle = $this->open_csv( $assoc_args, array( 'id', 'group', 'question', 'asked_after', 'vectors_by', ...self::found_header(), 'embedding_seconds', 'error' ) );
		foreach ( $set as $q ) {
			$previous = null !== $q['after'] && isset( $all[ $q['after'] ] ) ? $all[ $q['after'] ]['question'] : '';
			$found    = Kestrel_Assistant_Search::find( $q['question'], $previous );
			$cells    = self::found_cells( $found['fragments'] );
			fputcsv( $handle, array_merge( array( $q['id'], $q['group'], $q['question'], (string) $q['after'], Kestrel_Assistant_AI::embedding_signature() ), $cells, array( sprintf( '%.3f', $found['seconds'] ), $found['error'] ) ), ',', '"', '\\' );
			WP_CLI::line( sprintf( '%s  %s', $q['id'], $found['ok'] ? implode( '  ', array_map( static function ( $f ) { return sprintf( '%.3f %s', $f['similarity'], Kestrel_Assistant_Guard::page_url( (int) $f['post_id'] ) ); }, $found['fragments'] ) ) : 'FAILED: ' . $found['error'] ) );
			if ( in_array( (int) $found['status'], array( 401, 403, 429 ), true ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				WP_CLI::error( 'The provider refused with ' . $found['status'] . ' on ' . $q['id'] . ': the run stops here and is not repeated.' );
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->print_usage();
		WP_CLI::success( 'CSV written: ' . $assoc_args['out'] );
	}

	/** @param float[] $sorted Ascending. */
	private static function median( array $sorted ): float {
		$n = count( $sorted );
		if ( 0 === $n ) {
			return 0.0;
		}
		$mid = intdiv( $n, 2 );
		return 0 === $n % 2 ? ( $sorted[ $mid - 1 ] + $sorted[ $mid ] ) / 2 : $sorted[ $mid ];
	}

	/** Nearest-rank percentile. @param float[] $sorted Ascending. */
	private static function percentile( array $sorted, float $p ): float {
		$n = count( $sorted );
		if ( 0 === $n ) {
			return 0.0;
		}
		$rank = (int) ceil( $p / 100 * $n );
		return $sorted[ max( 0, min( $n - 1, $rank - 1 ) ) ];
	}
}
