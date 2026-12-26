<?php
/**
 * The addresses of the plugin in the REST API.
 *
 * POST /wp-json/kestrel-assistant/v1/dialog      a signed identifier for a new conversation
 * POST /wp-json/kestrel-assistant/v1/chat        one question, one reply
 * POST /wp-json/kestrel-assistant/v1/form-token  a signed token for the request form
 * POST /wp-json/kestrel-assistant/v1/lead        a filled request form
 *
 * The web server sends /chat to a PHP-FPM pool of its own and marks the request
 * with the KESTREL_POOL parameter. Without that mark the question is refused, so
 * no other form of the address can reach the model or take a worker of the main pool.
 *
 * All four are served at the addresses above only. WordPress would also take the route
 * from a rest_route parameter or from /index.php/wp-json/..., past the rate limit the
 * web server sets on these addresses.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_REST {

	const NAMESPACE_V1 = 'kestrel-assistant/v1';

	/** Longest question, in characters. */
	const MAX_LENGTH = 500;

	/** Reply types under which the chat opens the request form at once. */
	const FORM_OPEN_TYPES = array( 'lead', 'urgent' );

	/** Reply types under which the chat shows a button that opens the request form. */
	const FORM_OFFER_TYPES = array( 'no_answer', 'model_down', 'busy', 'capped', 'dialog_limit' );

	public static function hook(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		// Before a route is chosen: a foreign rest_route sent to our address would otherwise go elsewhere.
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'own_address_only' ), 5, 3 );
	}

	/**
	 * True when a request to the plugin came to its own address and names no other route.
	 *
	 * @param string $uri   REQUEST_URI as the web server passed it.
	 * @param array  $query The parameters of the query string. PHP writes "rest.route" as "rest_route" here.
	 * @param array  $body  The parameters of the POST body.
	 */
	public static function is_own_address( string $uri, array $query, array $body ): bool {
		return 0 === stripos( $uri, '/' . rest_get_url_prefix() . '/kestrel-assistant/' )
			&& ! array_key_exists( 'rest_route', $query )
			&& ! array_key_exists( 'rest_route', $body );
	}

	/**
	 * Refuses a request that reached the plugin, or was sent to its address, in another form.
	 *
	 * @param mixed           $result  Null unless another filter has answered.
	 * @param WP_REST_Server  $server  The server.
	 * @param WP_REST_Request $request The request.
	 * @return mixed
	 */
	public static function own_address_only( $result, $server, $request ) {
		// phpcs:disable WordPress.Security
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		if ( '' === $uri ) {
			return $result; // A call from inside WordPress or from WP-CLI.
		}
		$for_us = 0 === stripos( $request->get_route() . '/', '/kestrel-assistant/' ) || 0 === stripos( $uri, '/' . rest_get_url_prefix() . '/kestrel-assistant/' );
		if ( ! $for_us || self::is_own_address( $uri, $_GET, $_POST ) ) {
			return $result;
		}
		// phpcs:enable
		return new WP_Error( 'kestrel_assistant_wrong_address', 'This form of the address is not served.', array( 'status' => 403 ) );
	}

	public static function routes(): void {
		register_rest_route(
			self::NAMESPACE_V1,
			'/dialog',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'open_dialog' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/chat',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'chat' ),
				'permission_callback' => array( __CLASS__, 'in_chat_pool' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/form-token',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'form_token' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/lead',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'lead' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * True only when the web server routed the request to the chat pool. A request
	 * header cannot set this value: headers arrive as HTTP_* entries.
	 *
	 * @return true|WP_Error
	 */
	public static function in_chat_pool() {
		if ( 'chat' === ( $_SERVER['KESTREL_POOL'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return true;
		}
		return new WP_Error( 'kestrel_assistant_wrong_pool', 'This address does not accept questions.', array( 'status' => 403 ) );
	}

	private static function respond( array $data, int $status = 200 ): WP_REST_Response {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public static function open_dialog(): WP_REST_Response {
		return self::respond( array( 'dialog' => Kestrel_Assistant_Dialogs::issue() ) );
	}

	/** The token of the request form: it carries the time it was issued and a signature. */
	public static function form_token(): WP_REST_Response {
		return self::respond( array( 'token' => Kestrel_Assistant_Leads::issue_token() ) );
	}

	/** A filled request form. The checks and the answers are in Kestrel_Assistant_Leads::submit(). */
	public static function lead( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_json_params();
		$result = Kestrel_Assistant_Leads::submit( is_array( $params ) ? $params : array() );
		return self::respond( $result['body'], $result['http'] );
	}

	/** The address of the contact page, without the host. */
	public static function contact_url(): string {
		$page = get_page_by_path( 'contact' );
		if ( $page instanceof WP_Post && 'publish' === $page->post_status ) {
			return Kestrel_Assistant_Guard::page_url( (int) $page->ID );
		}
		return '/contact/';
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function chat( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : array();

		$id = Kestrel_Assistant_Dialogs::verify( $params['dialog'] ?? null );
		if ( null === $id ) {
			return new WP_Error( 'kestrel_assistant_bad_dialog', 'The conversation identifier is not valid.', array( 'status' => 403 ) );
		}

		$message = $params['message'] ?? null;
		if ( ! is_string( $message ) ) {
			return new WP_Error( 'kestrel_assistant_no_message', 'The question is missing.', array( 'status' => 400 ) );
		}
		$message = wp_check_invalid_utf8( $message );
		$message = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $message ) );
		if ( '' === $message ) {
			return new WP_Error( 'kestrel_assistant_no_message', 'The question is missing.', array( 'status' => 400 ) );
		}
		if ( mb_strlen( $message ) > self::MAX_LENGTH ) {
			return self::respond( self::public_reply( 'too_long', Kestrel_Assistant_Texts::get( 'too_long' ), array() ) );
		}

		// The limits stand before the embeddings and the model. A question let through is stored and counted here.
		$admitted = Kestrel_Assistant_Limits::admit( $id, $message );
		if ( '' !== $admitted['stop'] ) {
			return self::respond( self::public_reply( $admitted['stop'], Kestrel_Assistant_Texts::get( $admitted['stop'] ), array() ) );
		}
		$dialog_id = $admitted['dialog_id'];

		Kestrel_Assistant_Usage::$visitor = true;
		try {
			$result = Kestrel_Assistant_Answer::ask( $message, $admitted['history'] );
		} finally {
			Kestrel_Assistant_Usage::$visitor = false;
		}

		// The last allowed refusal in a row closes the conversation: its text replaces the refusal.
		if ( 'off_topic' === $result['type'] && Kestrel_Assistant_Dialogs::last_replies_off_topic( $dialog_id, Kestrel_Assistant_Limits::get( 'off_topic' ) - 1 ) ) {
			$result['type'] = 'three_refusals';
			$result['text'] = Kestrel_Assistant_Texts::get( 'three_refusals' );
		}

		$fragment_ids = array();
		foreach ( $result['fragments'] as $number ) {
			if ( isset( $result['found'][ $number - 1 ]['id'] ) ) {
				$fragment_ids[] = (int) $result['found'][ $number - 1 ]['id'];
			}
		}
		Kestrel_Assistant_Dialogs::add_reply( $dialog_id, $result['text'], $result['type'], $fragment_ids, (int) round( $result['seconds'] * 1000 ) );

		return self::respond( self::public_reply( $result['type'], $result['text'], $result['links'] ) );
	}

	/**
	 * What the browser gets: the type, the text, the links and what to do with the
	 * request form ("open" it, "offer" it with a button, or nothing). Nothing of the
	 * model's own reply, of the search or of the token counts leaves the server.
	 *
	 * @param array<int,array{url:string,title:string}> $links
	 */
	private static function public_reply( string $type, string $text, array $links ): array {
		return array(
			'type'    => $type,
			'text'    => $text,
			'links'   => array_values( $links ),
			'form'    => in_array( $type, self::FORM_OPEN_TYPES, true ) ? 'open' : ( in_array( $type, self::FORM_OFFER_TYPES, true ) ? 'offer' : null ),
			'urgent'  => 'urgent' === $type,
		);
	}
}
