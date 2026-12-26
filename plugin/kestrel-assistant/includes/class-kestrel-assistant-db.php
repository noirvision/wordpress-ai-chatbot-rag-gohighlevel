<?php
/**
 * Tables of the plugin.
 *
 * fragments   the knowledge base: one row per section of a published page
 * dialogs     one row per chat conversation
 * messages    the turns of a conversation
 * usage       requests and tokens per day
 * leads       requests left through the form, on the Contact page or in the chat
 * lead_steps  the steps of a request: contact, deal, note, slack
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_DB {

	const SCHEMA_VERSION = '3';
	const OPTION_VERSION = 'kestrel_assistant_schema';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'kestrel_assistant_' . $name;
	}

	/** Runs on activation. */
	public static function install(): void {
		self::create_tables();
		update_option( self::OPTION_VERSION, self::SCHEMA_VERSION, false );
	}

	/** Creates missing tables and columns after an update of the plugin files. */
	public static function maybe_upgrade(): void {
		if ( self::SCHEMA_VERSION !== get_option( self::OPTION_VERSION ) ) {
			self::install();
		}
	}

	private static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();

		$fragments = self::table( 'fragments' );
		$dialogs   = self::table( 'dialogs' );
		$messages  = self::table( 'messages' );
		$usage     = self::table( 'usage' );
		$leads     = self::table( 'leads' );
		$steps     = self::table( 'lead_steps' );

		// The vector is stored as base64 of 32-bit floats: about 16 KB for 3072 numbers.
		dbDelta(
			"CREATE TABLE $fragments (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				post_id bigint(20) unsigned NOT NULL,
				position smallint(5) unsigned NOT NULL DEFAULT 0,
				page_title varchar(255) NOT NULL DEFAULT '',
				section varchar(255) NOT NULL DEFAULT '',
				content longtext NOT NULL,
				content_hash char(64) NOT NULL,
				embedding mediumtext NOT NULL,
				embedding_model varchar(100) NOT NULL DEFAULT '',
				indexed_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY post_id (post_id)
			) $collate;"
		);

		dbDelta(
			"CREATE TABLE $dialogs (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token char(32) NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				questions smallint(5) unsigned NOT NULL DEFAULT 0,
				ip_hash char(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY token (token),
				KEY created_at (created_at)
			) $collate;"
		);

		// ip_hash is set on the visitor's turns: the limits per address are counted by it.
		dbDelta(
			"CREATE TABLE $messages (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				dialog_id bigint(20) unsigned NOT NULL,
				role varchar(10) NOT NULL,
				content text NOT NULL,
				reply_type varchar(20) NOT NULL DEFAULT '',
				fragments varchar(255) NOT NULL DEFAULT '',
				response_ms int(10) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				ip_hash char(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY dialog_id (dialog_id),
				KEY created_at (created_at),
				KEY ip_created (ip_hash,created_at)
			) $collate;"
		);

		// visitor_calls is the part of model_calls that came from the chat on the site, not from WP-CLI.
		dbDelta(
			"CREATE TABLE $usage (
				day date NOT NULL,
				model_calls int(10) unsigned NOT NULL DEFAULT 0,
				input_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
				output_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
				embedding_calls int(10) unsigned NOT NULL DEFAULT 0,
				embedding_texts int(10) unsigned NOT NULL DEFAULT 0,
				embedding_chars bigint(20) unsigned NOT NULL DEFAULT 0,
				visitor_calls int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day)
			) $collate;"
		);

		// request_key is made by the browser: a second submission of the same form finds it taken.
		dbDelta(
			"CREATE TABLE $leads (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				source varchar(10) NOT NULL DEFAULT 'form',
				dialog_id bigint(20) unsigned NOT NULL DEFAULT 0,
				name varchar(100) NOT NULL DEFAULT '',
				phone varchar(20) NOT NULL DEFAULT '',
				zip varchar(10) NOT NULL DEFAULT '',
				email varchar(190) NOT NULL DEFAULT '',
				topic varchar(100) NOT NULL DEFAULT '',
				message text NOT NULL,
				urgent tinyint(1) unsigned NOT NULL DEFAULT 0,
				request_key varchar(64) NOT NULL,
				ip_hash char(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				UNIQUE KEY request_key (request_key),
				KEY created_at (created_at),
				KEY ip_created (ip_hash,created_at)
			) $collate;"
		);

		// status: waiting, working, done, failed, unknown. result: what the step created or found.
		dbDelta(
			"CREATE TABLE $steps (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				lead_id bigint(20) unsigned NOT NULL,
				step varchar(10) NOT NULL,
				status varchar(10) NOT NULL DEFAULT 'waiting',
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				taken_at datetime DEFAULT NULL,
				next_at datetime NOT NULL,
				error text NOT NULL,
				result varchar(190) NOT NULL DEFAULT '',
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY lead_step (lead_id,step),
				KEY status_next (status,next_at)
			) $collate;"
		);
	}

	/** Removes everything the plugin stored. Called from uninstall.php. */
	public static function uninstall(): void {
		global $wpdb;
		foreach ( array( 'fragments', 'dialogs', 'messages', 'usage', 'leads', 'lead_steps' ) as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		foreach ( array( self::OPTION_VERSION, 'kestrel_assistant_texts', 'kestrel_assistant_task_types', 'kestrel_assistant_indexed_at', 'kestrel_assistant_index_pending', 'kestrel_assistant_zips', 'kestrel_assistant_contact_tag', 'kestrel_assistant_crm', 'kestrel_assistant_limits' ) as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( 'kestrel_assistant_cleanup' );
		wp_clear_scheduled_hook( 'kestrel_assistant_retry_index' );
	}
}
