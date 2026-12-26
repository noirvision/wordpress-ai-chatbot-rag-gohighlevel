<?php
/**
 * Plugin Name: Kestrel Page Cache
 * Description: Tells Nginx which pages it may keep, and empties the page cache when something on the pages changes.
 *
 * Nginx keeps a page only when the answer carries X-Accel-Expires, and only this file
 * sends that header: whatever it does not know is not kept.
 *
 * The cache is emptied by deleting its files. The site makes no request to itself, so
 * a purge takes no PHP worker, and there is no address a stranger could call. The site
 * has ten pages: all of them go at once and come back with the next visit.
 *
 * /var/cache/kestrel          kestrel:kestrel  755
 * /var/cache/kestrel/pages    www-data:kestrel 770  written by Nginx, emptied from here
 * /var/cache/kestrel/editors  kestrel:kestrel  711  one empty file per signed-in browser
 */

defined( 'ABSPATH' ) || exit;

final class Kestrel_Page_Cache {

	const DIR    = '/var/cache/kestrel';
	const TTL    = DAY_IN_SECONDS;
	const COOKIE = 'kestrel_editor';

	/** Options that show on the pages. Others change on their own and must not empty the cache. */
	const OPTIONS = array(
		'home', 'siteurl', 'blogname', 'blogdescription', 'blog_public', 'show_on_front', 'page_on_front', 'page_for_posts',
		'permalink_structure', 'template', 'stylesheet', 'active_plugins', 'site_icon', 'site_logo', 'sidebars_widgets',
		'WPLANG', 'timezone_string', 'gmt_offset', 'date_format', 'time_format', 'kestrel_assistant_texts',
	);

	private static bool $changed = false;
	private static bool $kept    = false;

	public static function hook(): void {
		// Pages, templates, template parts, menus and global styles are all posts.
		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_post' ), 1, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_post' ), 1, 2 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $action ) {
			add_action( $action, array( __CLASS__, 'on_meta' ), 10, 3 );
		}
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $action ) {
			add_action( $action, array( __CLASS__, 'on_option' ) );
		}
		foreach ( array( 'wp_update_nav_menu', 'created_term', 'edited_term', 'delete_term', 'switch_theme', 'upgrader_process_complete', '_core_updated_successfully' ) as $action ) {
			add_action( $action, array( __CLASS__, 'purge' ), 1, 0 );
		}

		add_action( 'template_redirect', array( __CLASS__, 'headers' ), PHP_INT_MAX );
		add_action( 'shutdown', array( __CLASS__, 'finish' ), PHP_INT_MAX );

		add_action( 'set_logged_in_cookie', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'clear_auth_cookie', array( __CLASS__, 'on_logout' ) );
		add_action( 'admin_init', array( __CLASS__, 'on_console' ) );
	}

	/* ---------- what may be kept ---------- */

	public static function headers(): void {
		if ( is_user_logged_in() || headers_sent() ) {
			return;
		}
		// The browser asks again every time: a purge here cannot reach its copy.
		header( 'Cache-Control: no-cache' );
		if ( self::may_be_kept() ) {
			header( 'X-Accel-Expires: ' . self::TTL );
			self::$kept = true;
		}
	}

	private static function may_be_kept(): bool {
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || $_GET || 200 !== http_response_code() ) {
			return false;
		}
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( preg_match( '/^(wordpress|wp-|comment_author)/', (string) $name ) ) {
				return false;
			}
		}
		$post = get_queried_object();
		if ( ! is_page() || ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return false;
		}
		// One address per page: no other spelling of it takes room in the cache.
		$address = (string) get_permalink( $post );
		return 'https://' . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '' ) === $address;
	}

	/* ---------- what empties the cache ---------- */

	public static function on_post( $post_id, $post ): void {
		if ( ! $post instanceof WP_Post || 'auto-draft' === $post->post_status || in_array( $post->post_type, array( 'revision', 'customize_changeset', 'oembed_cache' ), true ) ) {
			return;
		}
		self::purge();
	}

	public static function on_meta( $meta_id, $post_id, $key ): void {
		// _edit_lock and _edit_last change while a page is only open in the editor.
		if ( 0 === strpos( (string) $key, '_edit_' ) || 'revision' === get_post_type( $post_id ) ) {
			return;
		}
		self::purge();
	}

	public static function on_option( $name ): void {
		$name = (string) $name;
		if ( in_array( $name, self::OPTIONS, true ) || 0 === strpos( $name, 'theme_mods_' ) || 0 === strpos( $name, 'widget_' ) ) {
			self::purge();
		}
	}

	/** Empties the cache now, and once more when this request is over. */
	public static function purge(): void {
		self::$changed = true;
		self::sweep();
	}

	private static function sweep(): void {
		// Pages being built right now read this time when they are done; see finish().
		@file_put_contents( self::DIR . '/purged', sprintf( '%.6F', microtime( true ) ), LOCK_EX );
		self::delete_pages();
	}

	private static function delete_pages(): void {
		foreach ( (array) @scandir( self::DIR . '/pages' ) as $file ) {
			// Only finished pages: Nginx is still writing the files with a longer name.
			if ( preg_match( '/^[0-9a-f]{32}$/', (string) $file ) ) {
				@unlink( self::DIR . '/pages/' . $file );
			}
		}
	}

	/**
	 * A page built from the old content can reach the cache just after a purge. Two things
	 * take it out: the request that made the change purges again at its end, and a page
	 * that finds a purge newer than its own start removes itself.
	 */
	public static function finish(): void {
		$overtaken = self::$kept && (float) @file_get_contents( self::DIR . '/purged' ) >= (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? 0 );
		if ( ! self::$changed && ! $overtaken ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
			usleep( 300000 );
		} elseif ( 'cli' === PHP_SAPI ) {
			// PHP-FPM looks for changed PHP files every 2 seconds (opcache.revalidate_freq).
			sleep( 3 );
		}
		self::$changed ? self::sweep() : self::delete_pages();
	}

	/* ---------- signed-in browsers ---------- */

	/*
	 * Nginx cannot tell a real login cookie from an invented one. A signed-in browser gets
	 * a cookie with a random name of a file; Nginx goes past the cache when the file exists.
	 * The file opens nothing else.
	 */

	private static function editor_file(): string {
		$value = $_COOKIE[ self::COOKIE ] ?? '';
		return is_string( $value ) && preg_match( '/^[0-9a-f]{64}$/', $value ) ? self::DIR . '/editors/' . $value : '';
	}

	public static function on_login( $cookie, $expire ): void {
		foreach ( (array) glob( self::DIR . '/editors/*' ) as $file ) {
			if ( filemtime( $file ) < time() - 15 * DAY_IN_SECONDS ) {
				@unlink( $file );
			}
		}
		$value = bin2hex( random_bytes( 32 ) );
		if ( headers_sent() || ! @touch( self::DIR . '/editors/' . $value ) ) {
			return;
		}
		setcookie( self::COOKIE, $value, array( 'expires' => (int) $expire, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax' ) );
		$_COOKIE[ self::COOKIE ] = $value;
	}

	public static function on_logout(): void {
		$file = self::editor_file();
		if ( $file ) {
			@unlink( $file );
		}
		if ( ! headers_sent() ) {
			setcookie( self::COOKIE, '', array( 'expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax' ) );
		}
	}

	/** A browser that signed in before this file existed gets its cookie on the first console page. */
	public static function on_console(): void {
		if ( 'cli' !== PHP_SAPI && is_user_logged_in() && ! wp_doing_ajax() && ! is_file( self::editor_file() ) ) {
			self::on_login( '', 0 );
		}
	}
}

Kestrel_Page_Cache::hook();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command(
		'kestrel-cache purge',
		function () {
			Kestrel_Page_Cache::purge();
			WP_CLI::success( 'Page cache emptied; once more in 3 seconds.' );
		},
		array( 'shortdesc' => 'Empties the page cache of Nginx.' )
	);
}
