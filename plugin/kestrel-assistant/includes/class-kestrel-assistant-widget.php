<?php
/**
 * The chat on the pages of the site.
 *
 * A page gets only a button: HTML and a small stylesheet. The script of the chat
 * is loaded after the first click on the button, or when the browser is idle after
 * the page has loaded. The markup is the same for every visitor: it holds no
 * identifier, no time stamp and no key, so a page can be cached.
 *
 * The button also carries the labels of the request form (data-form): the form in
 * the chat window and the form on the Contact page are built from them.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Widget {

	public static function hook(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'wp_footer', array( __CLASS__, 'button' ), 20 );
	}

	private static function asset( string $file ): string {
		$path = KESTREL_ASSISTANT_DIR . '/assets/' . $file;
		return add_query_arg( 'ver', (string) filemtime( $path ), plugins_url( 'assets/' . $file, KESTREL_ASSISTANT_FILE ) );
	}

	public static function styles(): void {
		wp_enqueue_style( 'kestrel-assistant', plugins_url( 'assets/chat.css', KESTREL_ASSISTANT_FILE ), array(), (string) filemtime( KESTREL_ASSISTANT_DIR . '/assets/chat.css' ) );
	}

	public static function button(): void {
		$texts = array();
		foreach ( array( 'greeting', 'busy', 'model_down', 'too_long' ) as $key ) {
			$texts[ $key ] = Kestrel_Assistant_Texts::get( $key );
		}
		?>
<div class="kestrel-assistant" id="kestrel-assistant"
	data-rest="<?php echo esc_url( rest_url( Kestrel_Assistant_REST::NAMESPACE_V1 . '/' ) ); ?>"
	data-script="<?php echo esc_url( self::asset( 'chat.js' ) ); ?>"
	data-form-script="<?php echo esc_url( self::asset( 'form.js' ) ); ?>"
	data-contact="<?php echo esc_url( Kestrel_Assistant_REST::contact_url() ); ?>"
	data-max-length="<?php echo (int) Kestrel_Assistant_REST::MAX_LENGTH; ?>"
	data-texts="<?php echo esc_attr( wp_json_encode( $texts ) ); ?>"
	data-form="<?php echo esc_attr( wp_json_encode( Kestrel_Assistant_Form::config() ) ); ?>">
	<button type="button" class="kestrel-assistant__launcher" aria-haspopup="dialog" aria-expanded="false" aria-controls="kestrel-assistant-panel"><?php esc_html_e( 'Chat with Nora', 'kestrel-assistant' ); ?></button>
</div>
<script>
(function () {
	var root = document.getElementById('kestrel-assistant');
	if (!root) { return; }
	var button = root.querySelector('button');
	var state = 0; // 0: not loaded, 1: loading, 2: loaded
	var open = false;
	function load() {
		if (state) { return; }
		state = 1;
		var s = document.createElement('script');
		s.src = root.getAttribute('data-script');
		s.async = true;
		s.onload = function () {
			state = 2;
			if (open && window.KestrelAssistant) { window.KestrelAssistant.open(); }
		};
		s.onerror = function () { state = 0; };
		document.head.appendChild(s);
	}
	button.addEventListener('click', function () {
		if (state === 2) { return; }
		open = true;
		load();
	});
	function whenIdle() {
		if ('requestIdleCallback' in window) {
			window.requestIdleCallback(load, { timeout: 5000 });
		} else {
			window.setTimeout(load, 2000);
		}
	}
	if (document.readyState === 'complete') {
		whenIdle();
	} else {
		window.addEventListener('load', whenIdle);
	}
})();
</script>
		<?php
	}
}
