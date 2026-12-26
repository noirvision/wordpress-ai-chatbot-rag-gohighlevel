<?php
/**
 * Plugin Name: Kestrel Hardening
 * Description: Keeps user names away from visitors who are not logged in.
 */

defined( 'ABSPATH' ) || exit;

/**
 * The REST user list (/wp/v2/users and everything under it) answers 401
 * unless the visitor is logged in.
 */
add_filter(
	'rest_pre_dispatch',
	function ( $result, $server, $request ) {
		if ( null !== $result || is_user_logged_in() ) {
			return $result;
		}
		if ( 0 === strpos( $request->get_route(), '/wp/v2/users' ) ) {
			return new WP_Error(
				'rest_forbidden',
				'Sorry, you are not allowed to list users.',
				array( 'status' => 401 )
			);
		}
		return $result;
	},
	10,
	3
);

/**
 * ?author=N normally redirects to /author/<login>/ and gives the login away.
 * Visitors get a plain 404 instead.
 */
add_action(
	'template_redirect',
	function () {
		if ( ! isset( $_GET['author'] ) || is_user_logged_in() ) {
			return;
		}
		add_filter( 'redirect_canonical', '__return_false' );
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	},
	1
);

/**
 * The oEmbed answer names the author of a page and links to /author/<login>/.
 * The site itself is named instead.
 */
add_filter(
	'oembed_response_data',
	function ( $data ) {
		$data['author_name'] = get_bloginfo( 'name' );
		$data['author_url']  = home_url();
		return $data;
	},
	20
);

/**
 * A failed login gives one answer, whether the user name exists or not. The code is
 * the same too: wp-login.php fills in the form and moves the focus by the code.
 */
add_filter(
	'authenticate',
	function ( $user ) {
		if ( ! is_wp_error( $user ) || ! in_array( $user->get_error_code(), array( 'invalid_username', 'invalid_email', 'incorrect_password' ), true ) ) {
			return $user;
		}
		return new WP_Error(
			'incorrect_password',
			'<strong>Error:</strong> The user name or the password is incorrect. <a href="' . esc_url( wp_lostpassword_url() ) . '">Lost your password?</a>'
		);
	},
	100
);

/**
 * The form "Lost your password?" gives one answer, whether the account exists or not,
 * and in the same time: the answer leaves first, the letter is made after it. An empty
 * field is left to WordPress. The visitor is not told that a letter could not be sent:
 * that would give the account away, so it is written to the system log of the server.
 */
function kestrel_lost_password() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_string( $_POST['user_login'] ?? null ) || '' === trim( $_POST['user_login'] ) ) {
		return;
	}
	$to = $_REQUEST['redirect_to'] ?? '';
	wp_safe_redirect( is_string( $to ) && '' !== $to ? $to : 'wp-login.php?checkemail=confirm' );
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	}
	$sent = retrieve_password();
	if ( is_wp_error( $sent ) && in_array( 'retrieve_password_email_failure', $sent->get_error_codes(), true ) ) {
		syslog( LOG_WARNING, 'Kestrel: a password reset letter could not be sent.' );
	}
	exit;
}
add_action( 'login_form_lostpassword', 'kestrel_lost_password' );
add_action( 'login_form_retrievepassword', 'kestrel_lost_password' );
