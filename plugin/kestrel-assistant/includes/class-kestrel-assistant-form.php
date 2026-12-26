<?php
/**
 * The request form on the pages of the site.
 *
 * The same form is shown in two places: on the Contact page and in the chat
 * window. In both it is built in the browser by assets/form.js from the labels
 * given here, so there is one form, not two.
 *
 * On the Contact page the form stands in the empty group the theme left for it
 * (class "kr-form-slot"). The group is filled when the page is put out, by a
 * filter on the group block: the content of the page is not changed, and neither
 * is the theme. The filter is added only for a page view, so the knowledge base,
 * which is built from the content of the pages in other requests, never sees it.
 *
 * What is put on the page is the same for every visitor: no token, no time, no
 * key. The token of the form is fetched by the script in a request of its own.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Form {

	/** The class of the group block that marks the place of the form. */
	const SLOT_CLASS = 'kr-form-slot';

	/** The class of the element the script builds the form in. */
	const MOUNT_CLASS = 'kestrel-assistant-form';

	public static function hook(): void {
		add_action( 'template_redirect', array( __CLASS__, 'on_page_view' ) );
	}

	public static function on_page_view(): void {
		add_filter( 'render_block_core/group', array( __CLASS__, 'fill_slot' ), 10, 2 );
	}

	/**
	 * Puts the place of the form into the group the theme left for it.
	 *
	 * @param string $html  The group as WordPress rendered it.
	 * @param array  $block The parsed block.
	 */
	public static function fill_slot( $html, $block ) {
		$class = isset( $block['attrs']['className'] ) && is_string( $block['attrs']['className'] ) ? $block['attrs']['className'] : '';
		if ( ! is_string( $html ) || ! in_array( self::SLOT_CLASS, preg_split( '/\s+/', $class ), true ) ) {
			return $html;
		}
		$end = strrpos( $html, '</div>' );
		if ( false === $end ) {
			return $html;
		}
		wp_enqueue_script(
			'kestrel-assistant-form',
			plugins_url( 'assets/form.js', KESTREL_ASSISTANT_FILE ),
			array(),
			(string) filemtime( KESTREL_ASSISTANT_DIR . '/assets/form.js' ),
			array( 'in_footer' => true, 'strategy' => 'defer' )
		);
		$mount = '<div class="' . esc_attr( self::MOUNT_CLASS ) . '" data-kestrel-form><noscript><p>' . esc_html__( 'Please turn on JavaScript to use this form.', 'kestrel-assistant' ) . '</p></noscript></div>';
		return substr( $html, 0, $end ) . $mount . substr( $html, $end );
	}

	/** The address of the privacy page, without the host. */
	private static function privacy_url(): string {
		$page = get_page_by_path( 'privacy' );
		if ( $page instanceof WP_Post && 'publish' === $page->post_status ) {
			return Kestrel_Assistant_Guard::page_url( (int) $page->ID );
		}
		return '';
	}

	/**
	 * What the visitor reads when a field is not accepted. The same texts are used
	 * by the check in the browser and by the check on the server.
	 *
	 * @return array<string,string>
	 */
	public static function messages(): array {
		return array(
			'required' => __( 'Please fill in this field.', 'kestrel-assistant' ),
			'too_long' => __( 'Please make this shorter.', 'kestrel-assistant' ),
			'zip'      => __( 'Please enter a 5-digit ZIP code.', 'kestrel-assistant' ),
			'email'    => __( 'Please enter a valid email address or leave this field empty.', 'kestrel-assistant' ),
			'topic'    => __( 'Please choose a topic.', 'kestrel-assistant' ),
			'consent'  => __( 'Please tick this box so we can handle your request.', 'kestrel-assistant' ),
			'several'  => __( 'Please check the marked fields.', 'kestrel-assistant' ),
			'failed'   => __( 'We could not send your request. Please try again.', 'kestrel-assistant' ),
			'limited'  => __( 'You have already sent several requests. Please call our office at (970) 555-0100.', 'kestrel-assistant' ),
			'too_many' => __( 'Too many requests right now. Please try again in a minute or call (970) 555-0100.', 'kestrel-assistant' ),
		);
	}

	/**
	 * Everything the script needs to build the form. The same for every visitor.
	 *
	 * @return array<string,mixed>
	 */
	public static function config(): array {
		return array(
			'labels'   => array(
				'form'      => __( 'Request form', 'kestrel-assistant' ),
				'name'      => __( 'Your name', 'kestrel-assistant' ),
				'phone'     => __( 'Phone number', 'kestrel-assistant' ),
				'zip'       => __( 'ZIP code', 'kestrel-assistant' ),
				'email'     => __( 'Email (optional)', 'kestrel-assistant' ),
				'topic'     => __( 'Topic', 'kestrel-assistant' ),
				'choose'    => __( 'Choose a topic', 'kestrel-assistant' ),
				'message'   => __( 'Message', 'kestrel-assistant' ),
				'urgent'    => __( 'This is urgent', 'kestrel-assistant' ),
				'consent'   => __( 'I agree that Kestrel Ridge Roofing may use these details to answer my request.', 'kestrel-assistant' ),
				'privacy'   => __( 'Privacy page', 'kestrel-assistant' ),
				'trap'      => __( 'Leave this field empty', 'kestrel-assistant' ),
				'send'      => __( 'Send request', 'kestrel-assistant' ),
				'sending'   => __( 'Sending…', 'kestrel-assistant' ),
				'offer'     => __( 'Leave your details', 'kestrel-assistant' ),
			),
			'topics'   => Kestrel_Assistant_Leads::topics(),
			'messages' => self::messages() + array( 'phone' => Kestrel_Assistant_Texts::get( 'phone_invalid' ) ),
			'limits'   => array(
				'name'    => Kestrel_Assistant_Leads::MAX_NAME,
				'message' => Kestrel_Assistant_Leads::MAX_MESSAGE,
				'email'   => Kestrel_Assistant_Leads::MAX_EMAIL,
			),
			'privacy'  => self::privacy_url(),
			'wait'     => Kestrel_Assistant_Leads::MIN_SECONDS,
		);
	}
}
