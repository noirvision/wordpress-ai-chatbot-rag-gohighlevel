<?php
/**
 * The "Assistant" page of the dashboard: state, knowledge base, usage by day,
 * conversations, requests with the state of their steps, settings of the request
 * form, limits, ready-made texts. API keys are neither shown nor entered here.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Admin {

	const SLUG       = 'kestrel-assistant';
	const CAPABILITY = 'manage_options';
	const PER_PAGE   = 20;

	public static function hook(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_kestrel_assistant_reindex', array( __CLASS__, 'handle_reindex' ) );
		add_action( 'admin_post_kestrel_assistant_texts', array( __CLASS__, 'handle_texts' ) );
		add_action( 'admin_post_kestrel_assistant_retry_step', array( __CLASS__, 'handle_retry_step' ) );
		add_action( 'admin_post_kestrel_assistant_lead_settings', array( __CLASS__, 'handle_lead_settings' ) );
		add_action( 'admin_post_kestrel_assistant_limits', array( __CLASS__, 'handle_limits' ) );
	}

	public static function menu(): void {
		add_menu_page(
			__( 'Assistant', 'kestrel-assistant' ),
			__( 'Assistant', 'kestrel-assistant' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'page' ),
			'dashicons-format-chat',
			58
		);
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/* ---------- actions ---------- */

	public static function handle_reindex(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kestrel-assistant' ), 403 );
		}
		check_admin_referer( 'kestrel_assistant_reindex' );
		$failed = 0;
		$total  = 0;
		foreach ( Kestrel_Assistant_Index::reindex_all( true ) as $result ) {
			$total  += (int) $result['fragments'];
			$failed += $result['ok'] ? 0 : 1;
		}
		wp_safe_redirect( self::url( array( 'reindexed' => $total, 'failed' => $failed ) ) );
		exit;
	}

	public static function handle_texts(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kestrel-assistant' ), 403 );
		}
		check_admin_referer( 'kestrel_assistant_texts' );
		$defaults = Kestrel_Assistant_Texts::defaults();
		$posted   = isset( $_POST['kestrel_assistant_text'] ) && is_array( $_POST['kestrel_assistant_text'] ) ? wp_unslash( $_POST['kestrel_assistant_text'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$save     = array();
		foreach ( $defaults as $key => $default ) {
			$value = isset( $posted[ $key ] ) && is_string( $posted[ $key ] ) ? sanitize_textarea_field( $posted[ $key ] ) : '';
			// Only a text that differs from the default is stored; an empty field means the default.
			if ( '' !== $value && $value !== $default ) {
				$save[ $key ] = $value;
			}
		}
		update_option( Kestrel_Assistant_Texts::OPTION, $save, false );
		wp_safe_redirect( self::url( array( 'texts-saved' => 1 ) ) . '#kestrel-assistant-texts' );
		exit;
	}

	/** The "Retry" button of a failed or unknown step: the step waits for the queue again. */
	public static function handle_retry_step(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kestrel-assistant' ), 403 );
		}
		$step_id = isset( $_POST['step'] ) ? (int) $_POST['step'] : 0;
		check_admin_referer( 'kestrel_assistant_retry_step_' . $step_id );
		$ok    = Kestrel_Assistant_Queue::retry( $step_id );
		$paged = isset( $_POST['lpaged'] ) ? max( 1, (int) $_POST['lpaged'] ) : 1;
		wp_safe_redirect( self::url( array( 'step-retried' => $ok ? 1 : 0, 'lpaged' => $paged ) ) . '#kestrel-assistant-leads' );
		exit;
	}

	public static function handle_lead_settings(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kestrel-assistant' ), 403 );
		}
		check_admin_referer( 'kestrel_assistant_lead_settings' );
		$zips = Kestrel_Assistant_Leads::clean_zips( isset( $_POST['kestrel_assistant_zips'] ) && is_string( $_POST['kestrel_assistant_zips'] ) ? sanitize_textarea_field( wp_unslash( $_POST['kestrel_assistant_zips'] ) ) : '' );
		$tag  = Kestrel_Assistant_Leads::clean_tag( isset( $_POST['kestrel_assistant_contact_tag'] ) && is_string( $_POST['kestrel_assistant_contact_tag'] ) ? sanitize_text_field( wp_unslash( $_POST['kestrel_assistant_contact_tag'] ) ) : '' );
		// An empty field brings the default back, as with the ready-made texts.
		if ( $zips && $zips !== Kestrel_Assistant_Leads::default_zips() ) {
			update_option( Kestrel_Assistant_Leads::OPTION_ZIPS, $zips, false );
		} else {
			delete_option( Kestrel_Assistant_Leads::OPTION_ZIPS );
		}
		if ( '' !== $tag && Kestrel_Assistant_Leads::DEFAULT_TAG !== $tag ) {
			update_option( Kestrel_Assistant_Leads::OPTION_TAG, $tag, false );
		} else {
			delete_option( Kestrel_Assistant_Leads::OPTION_TAG );
		}
		wp_safe_redirect( self::url( array( 'lead-settings-saved' => 1 ) ) . '#kestrel-assistant-lead-settings' );
		exit;
	}

	public static function handle_limits(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kestrel-assistant' ), 403 );
		}
		check_admin_referer( 'kestrel_assistant_limits' );
		$posted = isset( $_POST['kestrel_assistant_limit'] ) && is_array( $_POST['kestrel_assistant_limit'] ) ? wp_unslash( $_POST['kestrel_assistant_limit'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$save   = array();
		foreach ( Kestrel_Assistant_Limits::defaults() as $key => $default ) {
			// Only a valid value that differs from the default is stored; anything else means the default.
			$value = Kestrel_Assistant_Limits::clean( $key, $posted[ $key ] ?? null );
			if ( null !== $value && $value !== $default ) {
				$save[ $key ] = $value;
			}
		}
		if ( $save ) {
			update_option( Kestrel_Assistant_Limits::OPTION, $save, false );
		} else {
			delete_option( Kestrel_Assistant_Limits::OPTION );
		}
		wp_safe_redirect( self::url( array( 'limits-saved' => 1 ) ) . '#kestrel-assistant-limits' );
		exit;
	}

	/* ---------- the page ---------- */

	private static function local_time( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		return $time ? wp_date( 'Y-m-d H:i', $time ) : $utc;
	}

	public static function page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Assistant', 'kestrel-assistant' ) . '</h1>';

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['dialog'] ) ) {
			self::dialog_view( (int) $_GET['dialog'] );
			echo '</div>';
			return;
		}
		if ( isset( $_GET['reindexed'] ) ) {
			$failed = isset( $_GET['failed'] ) ? (int) $_GET['failed'] : 0;
			printf(
				'<div class="notice %s"><p>%s</p></div>',
				$failed ? 'notice-error' : 'notice-success',
				esc_html( $failed
					/* translators: 1: number of pages, 2: number of fragments */
					? sprintf( __( 'The knowledge base was rebuilt, but %1$d page(s) could not be indexed. Fragments now: %2$d.', 'kestrel-assistant' ), $failed, (int) $_GET['reindexed'] )
					/* translators: %d: number of fragments */
					: sprintf( __( 'The knowledge base was rebuilt: %d fragments.', 'kestrel-assistant' ), (int) $_GET['reindexed'] ) )
			);
		}
		if ( isset( $_GET['texts-saved'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Texts saved.', 'kestrel-assistant' ) . '</p></div>';
		}
		if ( isset( $_GET['step-retried'] ) ) {
			$retried = 1 === (int) $_GET['step-retried'];
			printf(
				'<div class="notice %s"><p>%s</p></div>',
				$retried ? 'notice-success' : 'notice-warning',
				esc_html( $retried ? __( 'The step waits for the queue again.', 'kestrel-assistant' ) : __( 'The step was not changed: it is not failed or unknown any more.', 'kestrel-assistant' ) )
			);
		}
		if ( isset( $_GET['lead-settings-saved'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Request settings saved.', 'kestrel-assistant' ) . '</p></div>';
		}
		if ( isset( $_GET['limits-saved'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Limits saved.', 'kestrel-assistant' ) . '</p></div>';
		}
		$paged  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$lpaged = isset( $_GET['lpaged'] ) ? max( 1, (int) $_GET['lpaged'] ) : 1;
		// phpcs:enable

		self::section_state();
		self::section_base();
		self::section_usage();
		self::section_dialogs( $paged );
		self::section_leads( $lpaged );
		self::section_lead_settings();
		self::section_limits();
		self::section_texts();
		echo '</div>';
	}

	private static function section_state(): void {
		$today = Kestrel_Assistant_Usage::with_cost( array() );
		foreach ( Kestrel_Assistant_Usage::days( 1 ) as $day ) {
			if ( Kestrel_Assistant_Usage::today() === $day['day'] ) {
				$today = $day;
			}
		}
		echo '<h2>' . esc_html__( 'State', 'kestrel-assistant' ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:40rem" id="kestrel-assistant-state"><tbody>';
		printf( '<tr><th scope="row">%s</th><td>$%s</td></tr>', esc_html__( 'Estimated spend today', 'kestrel-assistant' ), esc_html( number_format( $today['usd'], 5 ) ) );
		printf( '<tr><th scope="row">%s</th><td>%d</td></tr>', esc_html__( 'Questions in the chat today', 'kestrel-assistant' ), (int) Kestrel_Assistant_Dialogs::questions_today() );
		printf( '<tr><th scope="row">%s</th><td>%d</td></tr>', esc_html__( 'Requests to the model today, with WP-CLI', 'kestrel-assistant' ), (int) $today['model_calls'] );
		$calls     = Kestrel_Assistant_Usage::visitor_calls_today();
		$calls_cap = Kestrel_Assistant_Limits::get( 'day_calls' );
		$month     = Kestrel_Assistant_Usage::month_usd();
		$month_cap = Kestrel_Assistant_Limits::get( 'month_usd' );
		printf(
			'<tr id="kestrel-assistant-day-cap"><th scope="row">%s</th><td>%s</td></tr>',
			esc_html__( 'Daily cap: requests to the model from the chat', 'kestrel-assistant' ),
			/* translators: 1: used, 2: cap, 3: left */
			esc_html( sprintf( __( '%1$d of %2$d, %3$d left', 'kestrel-assistant' ), $calls, $calls_cap, max( 0, $calls_cap - $calls ) ) )
		);
		printf(
			'<tr id="kestrel-assistant-month-cap"><th scope="row">%s</th><td>%s</td></tr>',
			esc_html__( 'Monthly cap: estimated spend this month', 'kestrel-assistant' ),
			/* translators: 1: spent, 2: cap, 3: left, in dollars */
			esc_html( sprintf( __( '$%1$s of $%2$s, $%3$s left', 'kestrel-assistant' ), number_format( $month, 4 ), number_format( $month_cap, 2 ), number_format( max( 0, $month_cap - $month ), 4 ) ) )
		);
		printf( '<tr><th scope="row">%s</th><td><code>%s</code></td></tr>', esc_html__( 'Answering model', 'kestrel-assistant' ), esc_html( Kestrel_Assistant_AI::MODEL_ID ) );
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: time zone name */ __( 'A day is a day of the site time zone (%s). Questions asked through WP-CLI are not counted as chat questions, but their requests are in the usage table.', 'kestrel-assistant' ), wp_timezone_string() ) ) . '</p>';
	}

	private static function section_base(): void {
		$stats   = Kestrel_Assistant_Index::stats();
		$pending = Kestrel_Assistant_Index::pending();
		echo '<h2>' . esc_html__( 'Knowledge base', 'kestrel-assistant' ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:40rem" id="kestrel-assistant-base"><tbody>';
		printf( '<tr><th scope="row">%s</th><td>%d</td></tr>', esc_html__( 'Fragments', 'kestrel-assistant' ), (int) $stats['fragments'] );
		printf( '<tr><th scope="row">%s</th><td>%d</td></tr>', esc_html__( 'Pages', 'kestrel-assistant' ), (int) $stats['pages'] );
		printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html__( 'Last indexed', 'kestrel-assistant' ), esc_html( $stats['indexed_at'] ? wp_date( 'Y-m-d H:i', $stats['indexed_at'] ) : __( 'never', 'kestrel-assistant' ) ) );
		printf( '<tr><th scope="row">%s</th><td><code>%s</code></td></tr>', esc_html__( 'Embedding model', 'kestrel-assistant' ), esc_html( Kestrel_Assistant_AI::embedding_signature() ) );
		if ( $pending ) {
			printf( '<tr><th scope="row">%s</th><td>%d</td></tr>', esc_html__( 'Pages waiting for a retry', 'kestrel-assistant' ), count( $pending ) );
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:1em">';
		echo '<input type="hidden" name="action" value="kestrel_assistant_reindex">';
		wp_nonce_field( 'kestrel_assistant_reindex' );
		submit_button( __( 'Reindex everything', 'kestrel-assistant' ), 'secondary', 'submit', false );
		echo ' <span class="description">' . esc_html__( 'Reads every published page again and makes new vectors for all fragments.', 'kestrel-assistant' ) . '</span>';
		echo '</form>';
	}

	private static function section_usage(): void {
		echo '<h2>' . esc_html__( 'Usage by day', 'kestrel-assistant' ) . '</h2>';
		echo '<table class="widefat striped" id="kestrel-assistant-usage"><thead><tr>';
		foreach ( array(
			__( 'Day', 'kestrel-assistant' ),
			__( 'Model requests', 'kestrel-assistant' ),
			__( 'Input tokens', 'kestrel-assistant' ),
			__( 'Output tokens', 'kestrel-assistant' ),
			__( 'Model, $', 'kestrel-assistant' ),
			__( 'Embedding requests', 'kestrel-assistant' ),
			__( 'Embedded texts', 'kestrel-assistant' ),
			__( 'Embedding tokens (estimate)', 'kestrel-assistant' ),
			__( 'Embeddings, $', 'kestrel-assistant' ),
			__( 'Total, $', 'kestrel-assistant' ),
		) as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$days = Kestrel_Assistant_Usage::days( 31 );
		foreach ( $days as $day ) {
			printf(
				'<tr><td>%s</td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				esc_html( $day['day'] ),
				(int) $day['model_calls'],
				(int) $day['input_tokens'],
				(int) $day['output_tokens'],
				esc_html( number_format( $day['model_usd'], 5 ) ),
				(int) $day['embedding_calls'],
				(int) $day['embedding_texts'],
				(int) $day['embedding_tokens'],
				esc_html( number_format( $day['embedding_usd'], 5 ) ),
				esc_html( number_format( $day['usd'], 5 ) )
			);
		}
		if ( ! $days ) {
			echo '<tr><td colspan="10">' . esc_html__( 'No requests yet.', 'kestrel-assistant' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html( sprintf( /* translators: 1-3: prices in dollars per million tokens */ __( 'Estimate at $%1$s per million input tokens and $%2$s per million output tokens for the model, $%3$s per million tokens for embeddings. The embedding provider reports no token count, so it is estimated from the length of the text.', 'kestrel-assistant' ), number_format( Kestrel_Assistant_Usage::PRICE_MODEL_INPUT, 2 ), number_format( Kestrel_Assistant_Usage::PRICE_MODEL_OUTPUT, 2 ), number_format( Kestrel_Assistant_Usage::PRICE_EMBEDDING, 2 ) ) ) . '</p>';
	}

	private static function section_dialogs( int $paged ): void {
		$total = Kestrel_Assistant_Dialogs::count();
		$rows  = Kestrel_Assistant_Dialogs::recent( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		echo '<h2 id="kestrel-assistant-dialogs">' . esc_html__( 'Conversations', 'kestrel-assistant' ) . ' <span class="count">(' . (int) $total . ')</span></h2>';
		echo '<table class="widefat striped" id="kestrel-assistant-dialog-list"><thead><tr>';
		foreach ( array( __( 'Started', 'kestrel-assistant' ), __( 'Questions', 'kestrel-assistant' ), __( 'First question', 'kestrel-assistant' ), '' ) as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			printf(
				'<tr><td>%s</td><td>%d</td><td>%s</td><td><a href="%s">%s</a></td></tr>',
				esc_html( self::local_time( (string) $row['created_at'] ) ),
				(int) $row['questions'],
				esc_html( self::cut( (string) $row['first_question'], 120 ) ),
				esc_url( self::url( array( 'dialog' => (int) $row['id'] ) ) ),
				esc_html__( 'Open', 'kestrel-assistant' )
			);
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No conversations yet.', 'kestrel-assistant' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<p>';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( self::url( array( 'paged' => $paged - 1 ) ) . '#kestrel-assistant-dialogs' ) . '">' . esc_html__( 'Newer', 'kestrel-assistant' ) . '</a> ';
			}
			echo esc_html( sprintf( /* translators: 1: current page, 2: number of pages */ __( 'Page %1$d of %2$d', 'kestrel-assistant' ), $paged, $pages ) );
			if ( $paged < $pages ) {
				echo ' <a class="button" href="' . esc_url( self::url( array( 'paged' => $paged + 1 ) ) . '#kestrel-assistant-dialogs' ) . '">' . esc_html__( 'Older', 'kestrel-assistant' ) . '</a>';
			}
			echo '</p>';
		}
		echo '<p class="description">' . esc_html( sprintf( /* translators: %d: number of days */ __( 'Conversations are removed after %d days. The visitor\'s IP address is not stored.', 'kestrel-assistant' ), Kestrel_Assistant_Dialogs::KEEP_DAYS ) ) . '</p>';
	}

	private static function dialog_view( int $dialog_id ): void {
		$dialog = Kestrel_Assistant_Dialogs::get( $dialog_id );
		echo '<p><a href="' . esc_url( self::url() . '#kestrel-assistant-dialogs' ) . '">&larr; ' . esc_html__( 'All conversations', 'kestrel-assistant' ) . '</a></p>';
		if ( ! $dialog ) {
			echo '<p>' . esc_html__( 'This conversation does not exist or was removed.', 'kestrel-assistant' ) . '</p>';
			return;
		}
		echo '<h2>' . esc_html( sprintf( /* translators: 1: date and time, 2: number of questions */ __( 'Conversation started %1$s, questions: %2$d', 'kestrel-assistant' ), self::local_time( (string) $dialog['created_at'] ), (int) $dialog['questions'] ) ) . '</h2>';
		echo '<table class="widefat striped" id="kestrel-assistant-dialog"><thead><tr>';
		foreach ( array( __( 'Time', 'kestrel-assistant' ), __( 'Who', 'kestrel-assistant' ), __( 'Text', 'kestrel-assistant' ), __( 'Reply type', 'kestrel-assistant' ), __( 'Fragments', 'kestrel-assistant' ), __( 'Response time', 'kestrel-assistant' ) ) as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( Kestrel_Assistant_Dialogs::messages( $dialog_id ) as $message ) {
			$visitor = 'user' === $message['role'];
			printf(
				'<tr><td>%s</td><td>%s</td><td style="white-space:pre-wrap">%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( self::local_time( (string) $message['created_at'] ) ),
				esc_html( $visitor ? __( 'Visitor', 'kestrel-assistant' ) : __( 'Assistant', 'kestrel-assistant' ) ),
				esc_html( (string) $message['content'] ),
				esc_html( (string) $message['reply_type'] ),
				esc_html( (string) $message['fragments'] ),
				$visitor ? '' : esc_html( number_format( (int) $message['response_ms'] / 1000, 2 ) . ' s' )
			);
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Fragments are the rows of the knowledge base the answer was based on.', 'kestrel-assistant' ) . '</p>';
	}

	/* ---------- requests ---------- */

	/** @return array<string,string> */
	private static function step_labels(): array {
		return array(
			'contact' => __( 'Contact', 'kestrel-assistant' ),
			'deal'    => __( 'Deal', 'kestrel-assistant' ),
			'note'    => __( 'Note', 'kestrel-assistant' ),
			'slack'   => __( 'Slack', 'kestrel-assistant' ),
			'alert'   => __( 'Failure message in Slack', 'kestrel-assistant' ),
		);
	}

	/** @return array<string,string> */
	private static function status_labels(): array {
		return array(
			'waiting' => __( 'waiting', 'kestrel-assistant' ),
			'working' => __( 'in progress', 'kestrel-assistant' ),
			'done'    => __( 'done', 'kestrel-assistant' ),
			'failed'  => __( 'failed', 'kestrel-assistant' ),
			'unknown' => __( 'unknown', 'kestrel-assistant' ),
		);
	}

	/** The start of a text exactly as it was typed: nothing is stripped, the caller escapes it. */
	private static function cut( string $text, int $length ): string {
		return mb_strlen( $text ) > $length ? mb_substr( $text, 0, $length ) . '…' : $text;
	}

	private static function section_leads( int $paged ): void {
		$total  = Kestrel_Assistant_Leads::count();
		$rows   = Kestrel_Assistant_Leads::recent( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		$steps  = Kestrel_Assistant_Leads::steps( array_map( 'intval', array_column( $rows, 'id' ) ) );
		$counts = Kestrel_Assistant_Queue::counts();
		echo '<h2 id="kestrel-assistant-leads">' . esc_html__( 'Requests', 'kestrel-assistant' ) . ' <span class="count">(' . (int) $total . ')</span></h2>';
		echo '<style>#kestrel-assistant-lead-list tr.kestrel-assistant-lead--failed > td{background:#fcf0f1}#kestrel-assistant-lead-list tr.kestrel-assistant-lead--failed > td:first-child{box-shadow:inset 4px 0 0 #d63638}#kestrel-assistant-lead-list tr.kestrel-assistant-lead--unknown > td:first-child{box-shadow:inset 4px 0 0 #dba617}#kestrel-assistant-lead-list .kestrel-assistant-steps{margin:0}#kestrel-assistant-lead-list .kestrel-assistant-steps li{margin:0 0 .5em}#kestrel-assistant-lead-list .kestrel-assistant-step--failed strong{color:#d63638}#kestrel-assistant-lead-list .kestrel-assistant-step--unknown strong{color:#996800}#kestrel-assistant-lead-list form{display:inline}</style>';
		echo '<table class="widefat" id="kestrel-assistant-lead-list"><thead><tr>';
		foreach ( array( __( 'Received', 'kestrel-assistant' ), __( 'Visitor', 'kestrel-assistant' ), __( 'Request', 'kestrel-assistant' ), __( 'Steps', 'kestrel-assistant' ) ) as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$step_labels   = self::step_labels();
		$status_labels = self::status_labels();
		foreach ( $rows as $row ) {
			$lead_steps = $steps[ (int) $row['id'] ] ?? array();
			$state      = Kestrel_Assistant_Leads::state( $lead_steps );
			echo '<tr class="kestrel-assistant-lead kestrel-assistant-lead--' . esc_attr( $state ) . '" data-lead="' . (int) $row['id'] . '">';
			printf(
				'<td>%s<br><span class="description">#%d, %s</span></td>',
				esc_html( self::local_time( (string) $row['created_at'] ) ),
				(int) $row['id'],
				esc_html( 'chat' === $row['source'] ? __( 'chat', 'kestrel-assistant' ) : __( 'contact form', 'kestrel-assistant' ) )
			);
			echo '<td><strong>' . esc_html( (string) $row['name'] ) . '</strong><br>' . esc_html( (string) $row['phone'] ) . '<br>' . esc_html( sprintf( /* translators: %s: ZIP code */ __( 'ZIP %s', 'kestrel-assistant' ), (string) $row['zip'] ) );
			if ( '' !== (string) $row['email'] ) {
				echo '<br>' . esc_html( (string) $row['email'] );
			}
			echo '</td>';
			echo '<td>';
			if ( (int) $row['urgent'] ) {
				echo '<strong>' . esc_html__( 'Urgent', 'kestrel-assistant' ) . '</strong> · ';
			}
			echo esc_html( (string) $row['topic'] ) . '<br><span style="white-space:pre-wrap">' . esc_html( self::cut( (string) $row['message'], 300 ) ) . '</span>';
			if ( (int) $row['dialog_id'] ) {
				echo '<br><a href="' . esc_url( self::url( array( 'dialog' => (int) $row['dialog_id'] ) ) ) . '">' . esc_html__( 'Open the conversation', 'kestrel-assistant' ) . '</a>';
			}
			echo '</td>';
			echo '<td><ul class="kestrel-assistant-steps">';
			foreach ( $lead_steps as $step ) {
				$status = (string) $step['status'];
				echo '<li class="kestrel-assistant-step kestrel-assistant-step--' . esc_attr( $status ) . '" data-step="' . esc_attr( (string) $step['step'] ) . '" data-status="' . esc_attr( $status ) . '">';
				echo esc_html( $step_labels[ $step['step'] ] ?? (string) $step['step'] ) . ': <strong>' . esc_html( $status_labels[ $status ] ?? $status ) . '</strong>';
				$details = array();
				if ( (int) $step['attempts'] > 0 && 'done' !== $status ) {
					/* translators: 1: attempts made, 2: attempts allowed */
					$details[] = sprintf( __( 'attempts: %1$d of %2$d', 'kestrel-assistant' ), (int) $step['attempts'], Kestrel_Assistant_Queue::MAX_ATTEMPTS );
				}
				if ( 'waiting' === $status && (int) $step['attempts'] > 0 ) {
					/* translators: %s: time */
					$details[] = sprintf( __( 'next attempt not before %s', 'kestrel-assistant' ), self::local_time( (string) $step['next_at'] ) );
				}
				if ( 'done' === $status && 0 === strpos( (string) $step['result'], 'found ' ) ) {
					$details[] = __( 'already in the CRM, not created again', 'kestrel-assistant' );
				}
				if ( $details ) {
					echo ' <span class="description">(' . esc_html( implode( '; ', $details ) ) . ')</span>';
				}
				// A deal or a note that waits for a failed contact comes back with the contact's own button.
				if ( in_array( $status, array( 'failed', 'unknown' ), true ) && ! Kestrel_Assistant_Queue::is_blocked( $step ) ) {
					echo ' <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					echo '<input type="hidden" name="action" value="kestrel_assistant_retry_step">';
					echo '<input type="hidden" name="step" value="' . (int) $step['id'] . '">';
					echo '<input type="hidden" name="lpaged" value="' . (int) $paged . '">';
					wp_nonce_field( 'kestrel_assistant_retry_step_' . (int) $step['id'], '_wpnonce', false );
					echo '<button type="submit" class="button button-small">' . esc_html__( 'Retry', 'kestrel-assistant' ) . '</button>';
					echo '</form>';
				}
				if ( '' !== (string) $step['error'] ) {
					echo '<br><span class="kestrel-assistant-step__error">' . esc_html( (string) $step['error'] ) . '</span>';
				}
				echo '</li>';
			}
			echo '</ul></td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No requests yet.', 'kestrel-assistant' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<p>';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( self::url( array( 'lpaged' => $paged - 1 ) ) . '#kestrel-assistant-leads' ) . '">' . esc_html__( 'Newer', 'kestrel-assistant' ) . '</a> ';
			}
			echo esc_html( sprintf( /* translators: 1: current page, 2: number of pages */ __( 'Page %1$d of %2$d', 'kestrel-assistant' ), $paged, $pages ) );
			if ( $paged < $pages ) {
				echo ' <a class="button" href="' . esc_url( self::url( array( 'lpaged' => $paged + 1 ) ) . '#kestrel-assistant-leads' ) . '">' . esc_html__( 'Older', 'kestrel-assistant' ) . '</a>';
			}
			echo '</p>';
		}
		echo '<p class="description" id="kestrel-assistant-lead-counts">' . esc_html( sprintf( /* translators: 1-5: numbers of steps */ __( 'Steps of all requests: %1$d waiting, %2$d in progress, %3$d done, %4$d failed, %5$d unknown.', 'kestrel-assistant' ), $counts['waiting'], $counts['working'], $counts['done'], $counts['failed'], $counts['unknown'] ) ) . '</p>';
		echo '<p class="description">' . esc_html( sprintf( /* translators: 1: number of attempts, 2: number of days */ __( 'A request is stored first and sent in the background, about once a minute. A refused step is repeated up to %1$d times with a growing pause and then fails. A note or a Slack message that got no answer in time is "unknown": it may have been delivered, so it is not repeated until you press Retry. A request whose steps are all done is removed from the site after %2$d days; one with a failed or unknown step stays.', 'kestrel-assistant' ), Kestrel_Assistant_Queue::MAX_ATTEMPTS, Kestrel_Assistant_Leads::KEEP_DAYS ) ) . '</p>';
	}

	private static function section_lead_settings(): void {
		echo '<h2 id="kestrel-assistant-lead-settings">' . esc_html__( 'Request settings', 'kestrel-assistant' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kestrel_assistant_lead_settings">';
		wp_nonce_field( 'kestrel_assistant_lead_settings' );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="kestrel-assistant-zips">%s</label></th><td><textarea class="large-text" rows="2" id="kestrel-assistant-zips" name="kestrel_assistant_zips">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'ZIP codes of the service area', 'kestrel-assistant' ),
			esc_textarea( implode( ' ', Kestrel_Assistant_Leads::zips() ) ),
			esc_html__( 'A request with another ZIP code is not stored and not sent anywhere: the visitor sees the "out_of_zone" text. An empty field brings the default list back.', 'kestrel-assistant' )
		);
		printf(
			'<tr><th scope="row"><label for="kestrel-assistant-contact-tag">%s</label></th><td><input type="text" class="regular-text" id="kestrel-assistant-contact-tag" name="kestrel_assistant_contact_tag" value="%s" maxlength="40"><p class="description">%s</p></td></tr>',
			esc_html__( 'Tag of a new contact', 'kestrel-assistant' ),
			esc_attr( Kestrel_Assistant_Leads::tag() ),
			esc_html__( 'Given only to a contact the site creates. A contact that is already in the CRM is not changed.', 'kestrel-assistant' )
		);
		echo '</tbody></table>';
		submit_button( __( 'Save request settings', 'kestrel-assistant' ) );
		echo '</form>';
	}

	private static function section_limits(): void {
		$labels = array(
			'dialog_questions' => __( 'Questions in one conversation', 'kestrel-assistant' ),
			'ip_hour'          => __( 'Questions from one address in 60 minutes', 'kestrel-assistant' ),
			'ip_day'           => __( 'Questions from one address in 24 hours', 'kestrel-assistant' ),
			'off_topic'        => __( 'Off-topic replies in a row that close a conversation', 'kestrel-assistant' ),
			'day_calls'        => __( 'Requests to the model from the chat per day', 'kestrel-assistant' ),
			'month_usd'        => __( 'Estimated spend per month, $', 'kestrel-assistant' ),
			'leads_hour'       => __( 'Requests through the form from one address in 60 minutes', 'kestrel-assistant' ),
		);
		echo '<h2 id="kestrel-assistant-limits">' . esc_html__( 'Limits', 'kestrel-assistant' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'An empty or wrong value, zero included, brings the default back: a limit cannot be switched off here. WP-CLI requests do not count towards the daily cap, but their cost is part of the monthly one.', 'kestrel-assistant' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kestrel_assistant_limits">';
		wp_nonce_field( 'kestrel_assistant_limits' );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( Kestrel_Assistant_Limits::defaults() as $key => $default ) {
			printf(
				'<tr><th scope="row"><label for="kestrel-assistant-limit-%1$s">%2$s</label></th><td><input type="text" inputmode="decimal" class="small-text" id="kestrel-assistant-limit-%1$s" name="kestrel_assistant_limit[%1$s]" value="%3$s"> <span class="description">%4$s</span></td></tr>',
				esc_attr( $key ),
				esc_html( $labels[ $key ] ),
				esc_attr( (string) Kestrel_Assistant_Limits::get( $key ) ),
				/* translators: %s: default value */
				esc_html( sprintf( __( 'Default: %s', 'kestrel-assistant' ), (string) $default ) )
			);
		}
		echo '</tbody></table>';
		submit_button( __( 'Save limits', 'kestrel-assistant' ) );
		echo '</form>';
	}

	private static function section_texts(): void {
		$defaults = Kestrel_Assistant_Texts::defaults();
		$labels   = array(
			'greeting'       => __( 'Greeting when the chat opens', 'kestrel-assistant' ),
			'no_answer'      => __( 'The site has no answer', 'kestrel-assistant' ),
			'off_topic'      => __( 'Off topic', 'kestrel-assistant' ),
			'lead'           => __( 'Request, booking, a person, topics for a person', 'kestrel-assistant' ),
			'urgent'         => __( 'Water coming in now, roof open', 'kestrel-assistant' ),
			'out_of_zone'    => __( 'ZIP code outside the service area (form)', 'kestrel-assistant' ),
			'form_ok'        => __( 'Request accepted (form)', 'kestrel-assistant' ),
			'phone_invalid'  => __( 'Phone number not accepted (form)', 'kestrel-assistant' ),
			'dialog_limit'   => __( 'Too many questions in one conversation', 'kestrel-assistant' ),
			'three_refusals' => __( 'Three refusals in a row', 'kestrel-assistant' ),
			'busy'           => __( 'Too many requests at once', 'kestrel-assistant' ),
			'capped'         => __( 'Daily or monthly cap reached', 'kestrel-assistant' ),
			'model_down'     => __( 'The model or the search did not answer', 'kestrel-assistant' ),
			'too_long'       => __( 'Question longer than the limit', 'kestrel-assistant' ),
		);
		echo '<h2 id="kestrel-assistant-texts">' . esc_html__( 'Ready-made texts', 'kestrel-assistant' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The visitor sees these texts instead of the model\'s words. An empty field brings the default back. API keys are not shown or entered on this page.', 'kestrel-assistant' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kestrel_assistant_texts">';
		wp_nonce_field( 'kestrel_assistant_texts' );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $defaults as $key => $default ) {
			printf(
				'<tr><th scope="row"><label for="kestrel-assistant-text-%1$s">%2$s</label><br><code>%1$s</code></th><td><textarea class="large-text" rows="2" id="kestrel-assistant-text-%1$s" name="kestrel_assistant_text[%1$s]">%3$s</textarea></td></tr>',
				esc_attr( $key ),
				esc_html( $labels[ $key ] ?? $key ),
				esc_textarea( Kestrel_Assistant_Texts::get( $key ) )
			);
		}
		echo '</tbody></table>';
		submit_button( __( 'Save texts', 'kestrel-assistant' ) );
		echo '</form>';
	}
}
