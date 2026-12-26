<?php
/**
 * Checks that need no provider: the reply check with made-up replies of the model,
 * the splitting of a page into fragments, the similarity maths, the search, the limits.
 * The search and the limits are checked on temporary tables that only this process sees.
 *
 * Run with: wp kestrel-assistant selftest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Selftest {

	/** @var int */
	private static $failed = 0;

	/** @var int */
	private static $passed = 0;

	/** @var int Calls of the stand-in search. */
	private static $search_calls = 0;

	/** @var int Calls of the stand-in model. */
	private static $reply_calls = 0;

	private static function line( string $text = '' ): void {
		WP_CLI::line( $text );
	}

	private static function expect( string $label, bool $ok, string $detail = '' ): void {
		if ( $ok ) {
			++self::$passed;
		} else {
			++self::$failed;
		}
		self::line( ( $ok ? 'ok    ' : 'FAIL  ' ) . $label . ( '' === $detail ? '' : '  ->  ' . $detail ) );
	}

	/** @return int Number of failed checks. */
	public static function run(): int {
		self::$failed = 0;
		self::$passed = 0;

		self::section_guard();
		self::section_parse();
		self::section_addresses();
		self::section_history();
		self::section_dialog_id();
		self::section_chunker();
		self::section_maths();
		self::section_search();
		self::section_question_chain();
		self::section_texts();
		self::section_form_token();
		self::section_form_fields();
		self::section_outbound();
		self::section_messages();
		self::section_limit_settings();
		self::section_own_address();
		self::section_limits();

		self::line();
		self::line( sprintf( 'self-test: %d passed, %d failed', self::$passed, self::$failed ) );
		return self::$failed;
	}

	/* ---------- stand-ins ---------- */

	/** Four fragments from three pages, as the search would return them. */
	private static function sample_fragments(): array {
		return array(
			array( 'id' => 1, 'post_id' => 901, 'page_title' => 'Storm Damage Inspection', 'section' => 'How long the inspection takes', 'text' => 'The inspection takes about an hour.', 'similarity' => 0.81 ),
			array( 'id' => 2, 'post_id' => 901, 'page_title' => 'Storm Damage Inspection', 'section' => 'What the roofer checks', 'text' => 'The roofer looks at shingles and flashing.', 'similarity' => 0.74 ),
			array( 'id' => 3, 'post_id' => 902, 'page_title' => 'FAQ', 'section' => 'How long does a roof inspection take?', 'text' => 'A roof inspection takes about an hour.', 'similarity' => 0.72 ),
			array( 'id' => 4, 'post_id' => 903, 'page_title' => 'Contact', 'section' => 'Business hours and holidays', 'text' => 'Monday to Friday, 8 am to 5 pm.', 'similarity' => 0.55 ),
		);
	}

	public static function sample_page_url( $url, $post_id ) {
		$map = array( 901 => '/roof-inspection/', 902 => '/faq/', 903 => '/contact/' );
		return $map[ (int) $post_id ] ?? $url;
	}

	/**
	 * Runs one question through Kestrel_Assistant_Answer::ask() with a made-up search
	 * result and a made-up reply of the model. No provider is called.
	 *
	 * @param array|string $reply  A raw reply text, or the whole reply array (for errors).
	 * @param bool         $search_ok False makes the stand-in search fail.
	 */
	private static function ask_with( $reply, bool $search_ok = true ): array {
		self::$search_calls = 0;
		self::$reply_calls  = 0;

		Kestrel_Assistant_Answer::$search_with = static function () use ( $search_ok ) {
			++self::$search_calls;
			return $search_ok
				? array( 'ok' => true, 'fragments' => self::sample_fragments(), 'seconds' => 0.0, 'error' => '', 'status' => 200 )
				: array( 'ok' => false, 'fragments' => array(), 'seconds' => 8.0, 'error' => 'embedding_network_error', 'status' => null );
		};
		Kestrel_Assistant_Answer::$reply_with = static function () use ( $reply ) {
			++self::$reply_calls;
			if ( is_array( $reply ) ) {
				return $reply;
			}
			return array( 'ok' => true, 'text' => $reply, 'input_tokens' => 1000, 'output_tokens' => 40, 'seconds' => 0.0, 'error' => '', 'status' => 200 );
		};
		add_filter( 'kestrel_assistant_page_url', array( __CLASS__, 'sample_page_url' ), 10, 2 );

		$result = Kestrel_Assistant_Answer::ask( 'How long does the inspection take?' );

		remove_filter( 'kestrel_assistant_page_url', array( __CLASS__, 'sample_page_url' ), 10 );
		Kestrel_Assistant_Answer::$search_with = null;
		Kestrel_Assistant_Answer::$reply_with  = null;
		return $result;
	}

	private static function urls( array $result ): string {
		return implode( ' ', wp_list_pluck( $result['links'], 'url' ) );
	}

	private static function show( array $r ): string {
		return sprintf( 'type=%s rule=%s links=[%s] text="%s"', $r['type'], $r['rule'], self::urls( $r ), $r['text'] );
	}

	/* ---------- the reply check ---------- */

	private static function section_guard(): void {
		$texts = Kestrel_Assistant_Texts::defaults();
		self::line( '== Reply check: each rule on a made-up reply of the model (no provider is called)' );

		$r = self::ask_with( '{"type":"answer","text":"The inspection takes about an hour.","fragments":[1]}' );
		self::expect( 'control: a sound answer passes unchanged', 'answer' === $r['type'] && 'The inspection takes about an hour.' === $r['text'] && '/roof-inspection/' === self::urls( $r ) && '' === $r['rule'], self::show( $r ) );

		self::line( '-- Rule 1: an answer that names none of the supplied fragments becomes the no_answer text' );
		$r = self::ask_with( '{"type":"answer","text":"Inspections cost $49.","fragments":[]}' );
		self::expect( 'answer with an empty fragment list', 'no_answer' === $r['type'] && $texts['no_answer'] === $r['text'] && 'no_source' === $r['rule'] && array() === $r['links'], self::show( $r ) );
		$r = self::ask_with( '{"type":"answer","text":"Inspections cost $49.","fragments":[9]}' );
		self::expect( 'answer that names fragment 9 when four were supplied', 'no_answer' === $r['type'] && $texts['no_answer'] === $r['text'] && 'no_source' === $r['rule'], self::show( $r ) );
		$r = self::ask_with( '{"type":"answer","text":"Inspections cost $49.","fragments":[0,-1]}' );
		self::expect( 'answer that names fragments 0 and -1', 'no_answer' === $r['type'] && 'no_source' === $r['rule'], self::show( $r ) );
		$r = self::ask_with( '{"type":"answer","text":"","fragments":[1]}' );
		self::expect( 'answer with a fragment but no text', 'no_answer' === $r['type'] && $texts['no_answer'] === $r['text'] && 'empty_text' === $r['rule'], self::show( $r ) );

		self::line( '-- Rule 2: links are built by the code from fragment numbers; an address in the text is cut' );
		$r = self::ask_with( '{"type":"answer","text":"About an hour.","fragments":[1,2,3,1]}' );
		self::expect( 'fragments 1, 2, 3, 1 from two pages give two links, each page once', '/roof-inspection/ /faq/' === self::urls( $r ), self::show( $r ) );
		$r = self::ask_with( '{"type":"answer","text":"About an hour.","fragments":[4,9,3]}' );
		self::expect( 'a number outside the supplied fragments gives no link', '/contact/ /faq/' === self::urls( $r ) && array( 4, 3 ) === $r['fragments'], self::show( $r ) );
		$r = self::ask_with( '{"type":"answer","text":"About an hour. See https://evil.example/roof-inspection/?x=1 or [our page](https://kestrel.example/faq/) or /contact/ for details.","fragments":[1]}' );
		self::expect( 'addresses written by the model are cut from the text', 'answer' === $r['type'] && 'About an hour. See or our page or for details.' === $r['text'] && 'address_cut' === $r['rule'] && '/roof-inspection/' === self::urls( $r ), self::show( $r ) );
		$r = self::ask_with( '{"type":"answer","text":"https://evil.example/","fragments":[1]}' );
		self::expect( 'a text that is only an address leaves nothing: no_answer text', 'no_answer' === $r['type'] && 'empty_text' === $r['rule'], self::show( $r ) );

		self::line( '-- Rule 3: for no_answer, off_topic, urgent and lead the visitor gets the ready-made text, not the model\'s' );
		foreach ( array( 'no_answer', 'off_topic', 'urgent', 'lead' ) as $type ) {
			$r = self::ask_with( wp_json_encode( array( 'type' => $type, 'text' => 'We will be there tomorrow at 9 am, and the repair costs $500 with a 10-year warranty.', 'fragments' => array( 1, 2 ) ) ) );
			self::expect( $type . ': the model\'s text and fragments are dropped', $type === $r['type'] && $texts[ $type ] === $r['text'] && array() === $r['links'] && array() === $r['fragments'] && 'ready_text' === $r['rule'], self::show( $r ) );
		}

		self::line( '-- Rule 4: unknown type, reply not by the schema, reply cut at the length limit count as no_answer' );
		$r = self::ask_with( '{"type":"greeting","text":"Hello there!","fragments":[1]}' );
		self::expect( 'unknown type "greeting"', 'no_answer' === $r['type'] && $texts['no_answer'] === $r['text'] && 'unknown_type' === $r['rule'], self::show( $r ) );
		$bad = array(
			'plain text instead of JSON'      => 'Sure! The inspection takes about an hour.',
			'JSON inside a code fence'        => "```json\n{\"type\":\"answer\",\"text\":\"About an hour.\",\"fragments\":[1]}\n```",
			'JSON cut off in the middle'      => '{"type":"answer","text":"About an ho',
			'a field is missing'              => '{"type":"answer","text":"About an hour."}',
			'an extra field'                  => '{"type":"answer","text":"About an hour.","fragments":[1],"url":"/contact/"}',
			'fragment numbers as strings'     => '{"type":"answer","text":"About an hour.","fragments":["1"]}',
			'text is not a string'            => '{"type":"answer","text":5,"fragments":[1]}',
			'a list instead of an object'     => '[{"type":"answer","text":"About an hour.","fragments":[1]}]',
			'an empty reply'                  => '',
		);
		foreach ( $bad as $label => $raw ) {
			$r = self::ask_with( $raw );
			self::expect( 'not by the schema: ' . $label, 'no_answer' === $r['type'] && $texts['no_answer'] === $r['text'] && 'not_schema' === $r['rule'] && array() === $r['links'], self::show( $r ) );
		}
		$r = self::ask_with( array( 'ok' => false, 'text' => '', 'input_tokens' => 0, 'output_tokens' => 0, 'seconds' => 1.2, 'error' => 'prompt_token_limit_reached', 'status' => 200 ) );
		self::expect( 'error prompt_token_limit_reached from the AI Client', 'no_answer' === $r['type'] && $texts['no_answer'] === $r['text'] && 'token_limit' === $r['rule'], self::show( $r ) );

		self::line( '-- Rule 5: no reply from the model or from embeddings within the timeout gives the model_down text, with no retry' );
		$r = self::ask_with( array( 'ok' => false, 'text' => '', 'input_tokens' => 0, 'output_tokens' => 0, 'seconds' => 15.0, 'error' => 'prompt_network_error', 'status' => null ) );
		self::expect( 'the model timed out', 'model_down' === $r['type'] && $texts['model_down'] === $r['text'] && 'no_reply' === $r['rule'] && array() === $r['links'], self::show( $r ) );
		self::expect( 'the model was asked once, not again', 1 === self::$reply_calls && 1 === self::$search_calls, 'search calls=' . self::$search_calls . ' model calls=' . self::$reply_calls );
		$r = self::ask_with( '{"type":"answer","text":"About an hour.","fragments":[1]}', false );
		self::expect( 'embeddings timed out', 'model_down' === $r['type'] && $texts['model_down'] === $r['text'] && 'no_reply' === $r['rule'], self::show( $r ) );
		self::expect( 'the search ran once and the model was not called at all', 1 === self::$search_calls && 0 === self::$reply_calls, 'search calls=' . self::$search_calls . ' model calls=' . self::$reply_calls );
	}

	private static function section_parse(): void {
		self::line();
		self::line( '== Reading a reply' );
		self::expect( 'a reply by the schema is read', array( 'type' => 'answer', 'text' => 'x', 'fragments' => array( 2, 1 ) ) === Kestrel_Assistant_Guard::parse( '{"type":"answer","text":"x","fragments":[2,1]}' ) );
		self::expect( 'a fractional fragment number is refused', null === Kestrel_Assistant_Guard::parse( '{"type":"answer","text":"x","fragments":[2.5]}' ) );
		self::expect( 'fragments given as an object are refused', null === Kestrel_Assistant_Guard::parse( '{"type":"answer","text":"x","fragments":{"a":1}}' ) );
		$schema = Kestrel_Assistant_AI::reply_schema();
		self::expect( 'the schema sent to the model lists the five types', Kestrel_Assistant_Guard::TYPES === $schema['properties']['type']['enum'] && array( 'answer', 'no_answer', 'off_topic', 'urgent', 'lead' ) === Kestrel_Assistant_Guard::TYPES );
	}

	private static function section_addresses(): void {
		self::line();
		self::line( '== Cutting addresses' );
		$cases = array(
			'Call (970) 555-0100 or write to office@kestrelridge.example.' => 'Call (970) 555-0100 or write to office@kestrelridge.example.',
			'See www.kestrelridge.example/contact for more.'               => 'See for more.',
			'Details: kestrelridge.com/faq.'                               => 'Details.',
			'We are open Monday to Friday, 8 am to 5 pm.'                  => 'We are open Monday to Friday, 8 am to 5 pm.',
			'Yes, and/or call us 24/7.'                                    => 'Yes, and/or call us 24/7.',
			'Read the page (/service-area/) first.'                        => 'Read the page first.',
		);
		foreach ( $cases as $in => $want ) {
			$got = Kestrel_Assistant_Guard::strip_addresses( $in );
			self::expect( '"' . $in . '"', $want === $got, '"' . $got . '"' );
		}
	}

	private static function section_history(): void {
		self::line();
		self::line( '== Conversation history' );
		$history = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$history[] = array( 'role' => 'user', 'text' => 'question ' . $i );
			$history[] = array( 'role' => 'assistant', 'text' => 'reply ' . $i );
		}
		$recent = Kestrel_Assistant_Answer::recent_history( $history );
		self::expect( 'ten turns are cut to the last six, starting with the visitor', 6 === count( $recent ) && 'question 3' === $recent[0]['text'] && 'reply 5' === $recent[5]['text'] );
		$recent = Kestrel_Assistant_Answer::recent_history( array_merge( $history, array( array( 'role' => 'user', 'text' => 'question 6' ) ) ) );
		self::expect( 'when the last six turns start with a reply, that reply is dropped and five are left', 5 === count( $recent ) && 'user' === $recent[0]['role'] && 'question 4' === $recent[0]['text'] && 'question 6' === $recent[4]['text'] );
		self::expect( 'the previous question is the last visitor turn', 'question 5' === Kestrel_Assistant_Answer::previous_question( $history ) && '' === Kestrel_Assistant_Answer::previous_question( array() ) );
		$instruction = Kestrel_Assistant_Answer::instruction();
		self::expect( 'the instruction holds no address and no key name', false === stripos( $instruction, 'http' ) && false === stripos( $instruction, 'API_KEY' ) && false === stripos( $instruction, 'wp-json' ) );
		$system = Kestrel_Assistant_Answer::system( self::sample_fragments() );
		self::expect( 'the four fragments are numbered 1 to 4 in the system instruction', false !== strpos( $system, "\n[1] Page: Storm Damage Inspection. Section: How long the inspection takes\n" ) && false !== strpos( $system, "\n[4] Page: Contact. Section: Business hours and holidays\n" ) && false === strpos( $system, '[5]' ) );
	}

	/* ---------- the signed identifier of a conversation ---------- */

	private static function section_dialog_id(): void {
		self::line();
		self::line( '== Signed identifier of a conversation' );
		$now   = 1800000000;
		$token = Kestrel_Assistant_Dialogs::issue( $now );
		$parts = explode( '.', $token );
		$id    = Kestrel_Assistant_Dialogs::verify( $token, $now + 60 );
		self::expect( 'an identifier issued by this site is accepted', is_string( $id ) && $id === $parts[0] && 32 === strlen( $id ) );
		self::expect( 'two identifiers are never the same', Kestrel_Assistant_Dialogs::issue( $now ) !== $token );
		$flip = static function ( string $hex ): string {
			return ( '0' === $hex[0] ? '1' : '0' ) . substr( $hex, 1 );
		};
		self::expect( 'a changed signature is refused', null === Kestrel_Assistant_Dialogs::verify( $parts[0] . '.' . $parts[1] . '.' . $flip( $parts[2] ), $now ) );
		self::expect( 'a changed id with the old signature is refused', null === Kestrel_Assistant_Dialogs::verify( $flip( $parts[0] ) . '.' . $parts[1] . '.' . $parts[2], $now ) );
		self::expect( 'a changed time with the old signature is refused', null === Kestrel_Assistant_Dialogs::verify( $parts[0] . '.' . ( (int) $parts[1] + 1 ) . '.' . $parts[2], $now ) );
		self::expect( 'a signature made with another key is refused', null === Kestrel_Assistant_Dialogs::verify( $parts[0] . '.' . $parts[1] . '.' . hash_hmac( 'sha256', 'kestrel-assistant-dialog|' . $parts[0] . '|' . $parts[1], 'another key' ), $now ) );
		self::expect( 'an identifier older than a day is refused', null === Kestrel_Assistant_Dialogs::verify( $token, $now + DAY_IN_SECONDS + 1 ) && null !== Kestrel_Assistant_Dialogs::verify( $token, $now + DAY_IN_SECONDS - 1 ) );
		self::expect( 'an identifier dated in the future is refused', null === Kestrel_Assistant_Dialogs::verify( $token, $now - HOUR_IN_SECONDS ) );
		$junk = array( '', 'abc', $parts[0], $parts[0] . '.' . $parts[1], null, 12345, array( $token ), $token . 'x', ' ' . $token );
		$bad  = 0;
		foreach ( $junk as $value ) {
			$bad += null === Kestrel_Assistant_Dialogs::verify( $value, $now ) ? 0 : 1;
		}
		self::expect( 'malformed values are refused: empty, cut, not a string, with extra characters', 0 === $bad );
	}

	/* ---------- splitting a page ---------- */

	private static function section_chunker(): void {
		self::line();
		self::line( '== Splitting a page into fragments' );
		$html = '<section><h1 class="t">Free Storm Damage <span>Roof</span> Inspection</h1>'
			. '<div><p>Intro paragraph one.</p><div class="wp-block-buttons"><div class="wp-block-button"><a class="wp-block-button__link" href="/contact/">Request a free inspection</a></div></div></div>'
			. '<div><figure class="wp-block-image"><img src="a.webp" alt="Alt text of the photo"/><figcaption>Caption of the photo</figcaption></figure>Loose text after the photo</div></section>'
			. '<section><div><h2>Phone and hours</h2></div><div><p>Call <span class="kr-nowrap">(970) 555-0100</span> during<br>business hours &amp; ask.</p>'
			. '<ul><li><strong>Phone:</strong> <span>(970) 555-0100</span></li><li>Email</li></ul>'
			. '<ol><li>First step.</li><li>Second step.</li></ol>'
			. '<script>var hidden = "script text";</script><style>.x{color:red}</style><form><label>Name</label><input name="n"><button>Send</button></form>'
			. '<p>Closing paragraph.</p></div></section>'
			. '<section><h2>Heading with no text</h2></section>';
		$fragments = Kestrel_Assistant_Chunker::html_fragments( $html );
		if ( is_wp_error( $fragments ) ) {
			self::expect( 'the sample page is read', false, $fragments->get_error_message() );
			return;
		}
		$all = wp_json_encode( $fragments );
		self::expect( 'two fragments: the introduction under H1 and one H2 section; a heading with no text gives none', 2 === count( $fragments ), count( $fragments ) . ' fragments' );
		self::expect( 'the introduction is named by the H1, inline markup does not break it', 'Free Storm Damage Roof Inspection' === ( $fragments[0]['section'] ?? '' ), $fragments[0]['section'] ?? '' );
		self::expect( 'introduction text: paragraph and loose text, no button, no caption, no alt', "Intro paragraph one.\nLoose text after the photo" === ( $fragments[0]['text'] ?? '' ), wp_json_encode( $fragments[0]['text'] ?? '' ) );
		$want = "Call (970) 555-0100 during business hours & ask.\n- Phone: (970) 555-0100\n- Email\n1. First step.\n2. Second step.\nClosing paragraph.";
		self::expect( 'section text: span keeps the paragraph whole, list items marked, script, style and form left out', 'Phone and hours' === ( $fragments[1]['section'] ?? '' ) && $want === ( $fragments[1]['text'] ?? '' ), wp_json_encode( $fragments[1]['text'] ?? '' ) );
		self::expect( 'no caption, alt, button, script or form text anywhere', false === strpos( $all, 'Caption' ) && false === strpos( $all, 'Alt text' ) && false === strpos( $all, 'Request a free' ) && false === strpos( $all, 'hidden' ) && false === strpos( $all, 'color' ) && false === strpos( $all, 'Send' ) && false === strpos( $all, 'Name' ) );

		// A section of about 1 000 tokens in ten paragraphs of about 100 tokens each.
		$paragraphs = array();
		for ( $i = 1; $i <= 10; $i++ ) {
			$paragraphs[] = 'Paragraph ' . $i . ': ' . trim( str_repeat( 'roof shingles flashing vents ridge attic ', 10 ) );
		}
		$long      = '<h1>Title</h1><p>Intro.</p><h2>Long section</h2><p>' . implode( '</p><p>', $paragraphs ) . '</p>';
		$fragments = Kestrel_Assistant_Chunker::html_fragments( $long );
		$parts     = array();
		$joined    = array();
		$max       = 0;
		foreach ( (array) $fragments as $fragment ) {
			if ( 'Long section' === $fragment['section'] ) {
				$parts[] = $fragment;
				$max     = max( $max, Kestrel_Assistant_Chunker::estimate_tokens( $fragment['text'] ) );
				$joined  = array_merge( $joined, explode( "\n", $fragment['text'] ) );
			}
		}
		self::expect( 'a section of about 1 000 tokens is split into several fragments with the same heading', count( $parts ) >= 3, count( $parts ) . ' parts, the longest about ' . $max . ' tokens' );
		self::expect( 'no part is longer than 400 tokens', $max <= Kestrel_Assistant_Chunker::MAX_TOKENS, 'longest: ' . $max );
		self::expect( 'the split falls between paragraphs and loses none', $joined === $paragraphs );

		$huge      = '<h2>One paragraph</h2><p>' . trim( str_repeat( 'word ', 600 ) ) . '</p>';
		$fragments = Kestrel_Assistant_Chunker::html_fragments( $huge );
		self::expect( 'a single paragraph longer than the limit is kept whole, not cut', 1 === count( (array) $fragments ) );
		self::expect( 'a short section is not split and has no lower limit', array( array( 'section' => 'S', 'text' => 'Yes.' ) ) === Kestrel_Assistant_Chunker::html_fragments( '<h2>S</h2><p>Yes.</p>' ) );
		self::expect( 'the text for the vector carries the page title and the section heading', "FAQ — Do you work on metal roofs?\nYes." === Kestrel_Assistant_Index::embedding_text( 'FAQ', 'Do you work on metal roofs?', 'Yes.' ) );
	}

	/* ---------- similarity ---------- */

	private static function section_maths(): void {
		self::line();
		self::line( '== Similarity' );
		$a = array( 1.0, 0.0, 0.0 );
		$b = array( 0.0, 1.0, 0.0 );
		$c = array( 3.0, 4.0, 0.0 );
		self::expect( 'identical vectors: 1', abs( Kestrel_Assistant_Search::cosine( $c, $c ) - 1.0 ) < 1e-9 );
		self::expect( 'perpendicular vectors: 0', abs( Kestrel_Assistant_Search::cosine( $a, $b ) ) < 1e-9 );
		self::expect( 'cosine of (1,0,0) and (3,4,0) is 0.6', abs( Kestrel_Assistant_Search::cosine( $a, $c ) - 0.6 ) < 1e-9, (string) Kestrel_Assistant_Search::cosine( $a, $c ) );
		self::expect( 'the length of a vector does not change the result (division by both lengths)', abs( Kestrel_Assistant_Search::cosine( $a, array( 30.0, 40.0, 0.0 ) ) - 0.6 ) < 1e-9 );
		self::expect( 'vectors of different sizes: 0, not an error', 0.0 === Kestrel_Assistant_Search::cosine( $a, array( 1.0, 0.0 ) ) );
		$v      = array( 0.125, -0.5, 0.0314159, 1.0 );
		$packed = Kestrel_Assistant_Index::pack_vector( $v );
		$back   = Kestrel_Assistant_Index::unpack_vector( $packed );
		$close  = 4 === count( $back );
		foreach ( $back as $i => $x ) {
			$close = $close && abs( $x - $v[ $i ] ) < 1e-6;
		}
		self::expect( 'a vector survives storing and reading back', $close, wp_json_encode( $back ) );
	}

	/* ---------- the search ---------- */

	/** @return float[] A vector at this angle: the closer two angles are, the more similar the vectors. */
	private static function at_angle( float $degrees ): array {
		return array( cos( deg2rad( $degrees ) ), sin( deg2rad( $degrees ) ) );
	}

	private static function section_search(): void {
		global $wpdb;
		self::line();
		self::line( '== Search: a temporary knowledge base of ten fragments, made-up vectors of the questions' );

		$prefix       = $wpdb->prefix;
		$real         = Kestrel_Assistant_DB::table( 'fragments' );
		$wpdb->prefix = $prefix . 'selftest_';
		$table        = Kestrel_Assistant_DB::table( 'fragments' );
		try {
			if ( false === $wpdb->query( "CREATE TEMPORARY TABLE $table LIKE $real" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				self::expect( 'the temporary table is made', false );
				return;
			}
			// Fragment 1 stands at 0 degrees, fragment 2 at 10 and so on up to fragment 10 at 90.
			for ( $id = 1; $id <= 10; $id++ ) {
				$wpdb->insert(
					$table,
					array(
						'id'              => $id,
						'post_id'         => 900 + $id,
						'content'         => 'Fragment ' . $id,
						'content_hash'    => (string) $id,
						'embedding'       => Kestrel_Assistant_Index::pack_vector( self::at_angle( 10.0 * ( $id - 1 ) ) ),
						'embedding_model' => Kestrel_Assistant_AI::embedding_signature(),
						'indexed_at'      => '2026-01-01 00:00:00',
					)
				);
			}
			self::search_by_one_and_two_vectors();
		} finally {
			Kestrel_Assistant_Search::$embed_with = null;
			$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS $table" ); // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->prefix = $prefix;
		}
	}

	private static function search_by_one_and_two_vectors(): void {
		$requests = array();
		$angles   = array();
		Kestrel_Assistant_Search::$embed_with = static function ( array $texts ) use ( &$requests, &$angles ) {
			$requests[] = $texts;
			$vectors    = array();
			foreach ( $texts as $text ) {
				$vectors[] = self::at_angle( $angles[ $text ] ?? 0.0 );
			}
			return array( 'ok' => true, 'vectors' => $vectors, 'seconds' => 0.0, 'error' => '', 'status' => 200 );
		};
		$ids = static fn( array $found ): array => array_column( $found['fragments'], 'id' );

		$angles = array( 'new' => 14.0, "old\nnew" => 24.1 );
		$first  = Kestrel_Assistant_Search::find( 'new' );
		self::expect( 'the first question: one request with one text, the question itself', array( array( 'new' ) ) === $requests, wp_json_encode( $requests ) );
		self::expect( 'the first question: the four closest fragments, best first', array( 2, 3, 1, 4 ) === $ids( $first ), wp_json_encode( $ids( $first ) ) );

		// By the pair the order is 3, 4, 2, 5, 1, 6: four of the six are repeats.
		$requests = array();
		$later    = Kestrel_Assistant_Search::find( 'new', 'old' );
		self::expect( 'a later question: one request with two texts, the question and the pair', array( array( 'new', "old\nnew" ) ) === $requests, wp_json_encode( $requests ) );
		self::expect( 'a later question: its own four, then two by the pair, no repeats', array( 2, 3, 1, 4, 5, 6 ) === $ids( $later ), wp_json_encode( $ids( $later ) ) );

		// By the pair the order is 9, 10, 8, 7, 6, 5: no repeats at all.
		$angles["old\nnew"] = 83.0;
		$later              = Kestrel_Assistant_Search::find( 'new', 'old' );
		self::expect( 'a changed topic: never more than six fragments, the best two of the pair', array( 2, 3, 1, 4, 9, 10 ) === $ids( $later ), wp_json_encode( $ids( $later ) ) );

		$system = Kestrel_Assistant_Answer::system( $later['fragments'] );
		self::expect( 'six fragments are numbered 1 to 6 for the model', 1 === substr_count( $system, "\n[6] " ) && 1 === substr_count( $system, "\n[5] " ) && false === strpos( $system, '[7]' ) );
		$reply   = array( 'ok' => true, 'error' => '', 'text' => '{"type":"answer","text":"Yes.","fragments":[6,7,5]}' );
		$checked = Kestrel_Assistant_Guard::check( $reply, $later['fragments'] );
		self::expect( 'the reply check takes the numbers 5 and 6 and drops 7', 'answer' === $checked['type'] && array( 6, 5 ) === $checked['fragments'], wp_json_encode( $checked['fragments'] ) );
	}

	/* ---------- question sets ---------- */

	private static function section_question_chain(): void {
		self::line();
		self::line( '== Question sets: what was asked before a question' );
		$after = array( 'a' => null, 'b' => 'a', 'c' => 'b', 'd' => null );
		self::expect( 'the third question has both earlier ones, oldest first', array( 'a', 'b' ) === Kestrel_Assistant_CLI::earlier( 'c', $after ) );
		self::expect( 'the first question has none', array() === Kestrel_Assistant_CLI::earlier( 'd', $after ) );
	}

	private static function section_texts(): void {
		self::line();
		self::line( '== Ready-made texts' );
		$texts = Kestrel_Assistant_Texts::defaults();
		$keys  = array( 'greeting', 'no_answer', 'off_topic', 'lead', 'urgent', 'out_of_zone', 'form_ok', 'phone_invalid', 'dialog_limit', 'three_refusals', 'busy', 'capped', 'model_down', 'too_long' );
		self::expect( 'fourteen texts with the expected keys', array_keys( $texts ) === $keys, implode( ', ', array_keys( $texts ) ) );
		$empty = array_filter( $texts, static function ( $t ) { return '' === trim( $t ); } );
		self::expect( 'none is empty', array() === $empty );
	}

	/* ---------- the request form ---------- */

	private static function section_form_token(): void {
		self::line();
		self::line( '== Token of the request form' );
		$now   = 1800000000;
		$token = Kestrel_Assistant_Leads::issue_token( $now );
		$parts = explode( '.', $token );
		self::expect( 'a token is refused as "early" until 3 seconds have passed', 'early' === Kestrel_Assistant_Leads::check_token( $token, $now ) && 'early' === Kestrel_Assistant_Leads::check_token( $token, $now + 2 ) );
		self::expect( 'it is accepted from the third second on', 'ok' === Kestrel_Assistant_Leads::check_token( $token, $now + 3 ) && 'ok' === Kestrel_Assistant_Leads::check_token( $token, $now + HOUR_IN_SECONDS ) );
		self::expect( 'it is refused after a day', 'ok' === Kestrel_Assistant_Leads::check_token( $token, $now + DAY_IN_SECONDS ) && 'bad' === Kestrel_Assistant_Leads::check_token( $token, $now + DAY_IN_SECONDS + 1 ) );
		$flip = static function ( string $hex ): string {
			return ( '0' === $hex[0] ? '1' : '0' ) . substr( $hex, 1 );
		};
		self::expect( 'a changed signature is refused', 'bad' === Kestrel_Assistant_Leads::check_token( $parts[0] . '.' . $parts[1] . '.' . $flip( $parts[2] ), $now + 10 ) );
		self::expect( 'a time moved back to pass the 3 seconds is refused: the time is signed', 'bad' === Kestrel_Assistant_Leads::check_token( $parts[0] . '.' . ( (int) $parts[1] - 10 ) . '.' . $parts[2], $now ) );
		self::expect( 'a signature made with another key is refused', 'bad' === Kestrel_Assistant_Leads::check_token( $parts[0] . '.' . $parts[1] . '.' . hash_hmac( 'sha256', 'kestrel-assistant-form|' . $parts[0] . '|' . $parts[1], 'another key' ), $now + 10 ) );
		self::expect( 'the identifier of a conversation does not pass as a form token', 'bad' === Kestrel_Assistant_Leads::check_token( Kestrel_Assistant_Dialogs::issue( $now ), $now + 10 ) );
		$bad = 0;
		foreach ( array( '', 'abc', null, 12345, array( $token ), $token . 'x', ' ' . $token, $parts[0] . '.' . $parts[1] ) as $value ) {
			$bad += 'bad' === Kestrel_Assistant_Leads::check_token( $value, $now + 10 ) ? 0 : 1;
		}
		self::expect( 'malformed values are refused: empty, cut, not a string, with extra characters', 0 === $bad );
	}

	private static function section_form_fields(): void {
		self::line();
		self::line( '== Fields of the request form' );
		$same = array( '970-555-0131', '(970) 555-0131', '970.555.0131', '9705550131', '+1 970 555 0131', '1-970-555-0131', '+19705550131', ' 970 555 0131 ' );
		$got  = array();
		foreach ( $same as $phone ) {
			$got[] = Kestrel_Assistant_Leads::normalize_phone( $phone );
		}
		self::expect( 'eight ways to write one number all give +1 and ten digits', array( '+19705550131' ) === array_values( array_unique( $got ) ), wp_json_encode( array_values( array_unique( $got ) ) ) );
		$wrong = array( '', '555-0131', '970-555-013', '970-555-01311', '2-970-555-0131', '+44 20 7946 0958', '+7 970 555 0131', '970-555-0131 ext 5', 'call me', '970555O131', '++19705550131x' );
		$kept  = array();
		foreach ( $wrong as $phone ) {
			if ( null !== Kestrel_Assistant_Leads::normalize_phone( $phone ) ) {
				$kept[] = $phone;
			}
		}
		self::expect( 'numbers that are not ten US digits are refused: short, long, another country code, with letters', array() === $kept, wp_json_encode( $kept ) );
		self::expect( 'a ZIP code is five digits, with or without the +4 part', '80525' === Kestrel_Assistant_Leads::normalize_zip( ' 80525 ' ) && '80525' === Kestrel_Assistant_Leads::normalize_zip( '80525-1234' ) && null === Kestrel_Assistant_Leads::normalize_zip( '8052' ) && null === Kestrel_Assistant_Leads::normalize_zip( '805251' ) && null === Kestrel_Assistant_Leads::normalize_zip( 'CO 80525' ) );
		$zips = Kestrel_Assistant_Leads::default_zips();
		self::expect( 'the default service area is ten ZIP codes, 80517 is not one of them', 10 === count( $zips ) && 10 === count( array_unique( $zips ) ) && ! in_array( '80517', $zips, true ) && in_array( '80525', $zips, true ), implode( ' ', $zips ) );
		self::expect( 'a list of ZIP codes is read from any text', array( '80521', '80524' ) === Kestrel_Assistant_Leads::clean_zips( "80521, 80524\n80521 x123456" ) );
		self::expect( 'five topics', 5 === count( Kestrel_Assistant_Leads::topics() ), implode( ' | ', Kestrel_Assistant_Leads::topics() ) );
		self::expect( 'a tag keeps only lower-case letters, digits, spaces, dashes and underscores', 'web-test' === Kestrel_Assistant_Leads::clean_tag( ' Web-Test ' ) && 'tagb' === Kestrel_Assistant_Leads::clean_tag( '<Tag>&"b"' ) );

		// The checks of a submission that end before anything is stored.
		$now   = 1800000000;
		$token = Kestrel_Assistant_Leads::issue_token( $now );
		$good  = array( 'token' => $token, 'key' => 'selfcheck-0123456789abcdef', 'name' => 'Self Check', 'phone' => '970-555-0131', 'zip' => '80525', 'email' => '', 'topic' => 'Leak repair', 'message' => 'Check.', 'urgent' => false, 'consent' => true, 'website' => '' );
		$r     = Kestrel_Assistant_Leads::submit( array( 'token' => 'x' ) + $good, $now + 10 );
		self::expect( 'a submission without a valid token is refused with 403', 403 === $r['http'] && 'kestrel_assistant_bad_token' === $r['body']['code'] );
		$r = Kestrel_Assistant_Leads::submit( $good, $now + 1 );
		self::expect( 'a submission one second after the token was issued is refused with 403', 403 === $r['http'] && 'kestrel_assistant_too_soon' === $r['body']['code'] );
		$r = Kestrel_Assistant_Leads::submit( array( 'website' => 'http://spam.example', 'phone' => 'nonsense', 'zip' => '00000' ) + $good, $now + 10 );
		self::expect( 'a filled trap field gets the usual confirmation, whatever else is in the form', 200 === $r['http'] && 'ok' === $r['body']['status'] && Kestrel_Assistant_Texts::get( 'form_ok' ) === $r['body']['text'] );
		$r = Kestrel_Assistant_Leads::submit( array( 'phone' => '555-0131' ) + $good, $now + 10 );
		self::expect( 'a phone that cannot be read gets the "phone_invalid" text on the phone field', 'invalid' === $r['body']['status'] && array( 'phone' => Kestrel_Assistant_Texts::get( 'phone_invalid' ) ) === $r['body']['errors'] );
		$r = Kestrel_Assistant_Leads::submit( array( 'zip' => '80517' ) + $good, $now + 10 );
		self::expect( 'a ZIP code outside the area gets the "out_of_zone" text', 'out_of_zone' === $r['body']['status'] && Kestrel_Assistant_Texts::get( 'out_of_zone' ) === $r['body']['text'] );
		$r = Kestrel_Assistant_Leads::submit( array( 'name' => ' ', 'topic' => 'Free roof', 'message' => '', 'consent' => false, 'email' => 'not-an-email' ) + $good, $now + 10 );
		self::expect( 'empty name and message, an unknown topic, a broken email and no consent are each named', 'invalid' === $r['body']['status'] && array( 'name', 'email', 'topic', 'message', 'consent' ) === array_keys( $r['body']['errors'] ), implode( ', ', array_keys( $r['body']['errors'] ?? array() ) ) );
		$r = Kestrel_Assistant_Leads::submit( array( 'key' => 'short' ) + $good, $now + 10 );
		self::expect( 'a submission without a proper key is refused with 400', 400 === $r['http'] );
	}

	/* ---------- requests to the CRM and to Slack ---------- */

	private static function section_outbound(): void {
		self::line();
		self::line( '== Reading the result of a request to the CRM or to Slack' );
		$reply = static function ( int $code, string $body ): array {
			return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		};
		$r = Kestrel_Assistant_Outbound::read( $reply( 201, '{"contact":{"id":"abc"}}' ) );
		self::expect( 'a 2xx reply is "ok" and its JSON is read', 'ok' === $r['kind'] && 'abc' === $r['data']['contact']['id'] );
		$r = Kestrel_Assistant_Outbound::read( $reply( 401, '{"statusCode":401,"message":"Invalid JWT"}' ) );
		self::expect( 'a 401 reply is an explicit refusal with the reason', 'refused' === $r['kind'] && 'HTTP 401: Invalid JWT' === $r['error'], $r['error'] );
		$r = Kestrel_Assistant_Outbound::read( $reply( 302, '' ) );
		self::expect( 'a redirect is a refusal: it is not followed', 'refused' === $r['kind'] );
		$r = Kestrel_Assistant_Outbound::read( new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to services.leadconnectorhq.com port 443' ) );
		self::expect( 'no connection is a refusal: the request did not leave', 'refused' === $r['kind'], $r['error'] );
		$r = Kestrel_Assistant_Outbound::read( new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out after 10001 milliseconds' ) );
		self::expect( 'a timeout while connecting is a refusal too', 'refused' === $r['kind'] );
		$r = Kestrel_Assistant_Outbound::read( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received' ) );
		self::expect( 'a timeout after the request left is "no answer"', 'no_answer' === $r['kind'], $r['error'] );
		$r = Kestrel_Assistant_Outbound::read( new WP_Error( 'http_request_failed', 'cURL error 52: Empty reply from server' ) );
		self::expect( 'a broken connection after the request left is "no answer"', 'no_answer' === $r['kind'] );
		// The made-up address is put together here, so that no line of this file looks like a real webhook.
		$text = Kestrel_Assistant_Outbound::redact( 'Authorization: Bearer made-up-value failed at https://hooks.slack' . '.com/services/' . 'AAA/BBB/CCC now' );
		self::expect( 'a token and a webhook address are cut out of an error text', false === strpos( $text, 'made-up-value' ) && false === strpos( $text, 'AAA/BBB' ), $text );
		self::expect( 'the id kept by a step is read back', 'abc123' === Kestrel_Assistant_CRM::result_id( 'created abc123' ) && 'x9' === Kestrel_Assistant_CRM::result_id( 'found x9' ) && '' === Kestrel_Assistant_CRM::result_id( '' ) );
		self::expect( 'a refused step waits 1, 2, 4 and 8 minutes; the fifth refusal is the last', array( 1 => 60, 2 => 120, 3 => 240, 4 => 480 ) === Kestrel_Assistant_Queue::RETRY_AFTER && 5 === Kestrel_Assistant_Queue::MAX_ATTEMPTS );
		self::expect( 'a request to the CRM or to Slack waits 10 seconds at most', 10 === Kestrel_Assistant_Outbound::TIMEOUT );
	}

	private static function section_messages(): void {
		self::line();
		self::line( '== Texts sent to Slack and to the CRM' );
		$lead = array( 'id' => 7, 'source' => 'form', 'dialog_id' => 0, 'name' => 'Ann <!channel> & <https://evil.example|click>', 'phone' => '+19705550131', 'zip' => '80525', 'email' => '', 'topic' => 'Leak repair', 'message' => "Line one\n<script>alert(1)</script> & more", 'urgent' => 0 );
		$text = Kestrel_Assistant_Slack::lead_text( $lead, '' );
		self::expect( 'Slack: the visitor\'s "<", ">" and "&" are escaped, so no mention and no link can be made', false === strpos( $text, '<' ) && false !== strpos( $text, 'Ann &lt;!channel&gt; &amp; &lt;https://evil.example|click&gt;' ), $text );
		self::expect( 'Slack: name, phone, ZIP code and topic are in the message, no link without a contact', false !== strpos( $text, '+19705550131' ) && false !== strpos( $text, '80525' ) && false !== strpos( $text, 'Leak repair' ) && false === strpos( $text, 'URGENT' ) && 5 === count( explode( "\n", $text ) ) );
		$urgent = Kestrel_Assistant_Slack::lead_text( array( 'urgent' => 1, 'source' => 'chat' ) + $lead, 'https://crm.example/contact/1' );
		self::expect( 'Slack: an urgent request is marked, and the link to the contact is the only "<…>" in the message', 0 === strpos( $urgent, '*URGENT*' ) && 1 === substr_count( $urgent, '<' ) && false !== strpos( $urgent, '<https://crm.example/contact/1|' ), $urgent );
		$failure = Kestrel_Assistant_Slack::failure_text( $lead, 'contact' );
		self::expect( 'Slack: the message about a failure names the request and the step', false !== strpos( $failure, 'Request 7' ) && false !== strpos( $failure, '"contact"' ) && false === strpos( $failure, '<' ), $failure );
		$note = Kestrel_Assistant_Leads::note_text( $lead );
		self::expect( 'CRM note: topic and message are there, HTML typed by the visitor is escaped', false !== strpos( $note, 'Topic: Leak repair' ) && false !== strpos( $note, '&lt;script&gt;alert(1)&lt;/script&gt; &amp; more' ) && false === strpos( $note, '<script' ), $note );
		self::expect( 'CRM note: an urgent request says so', false !== strpos( Kestrel_Assistant_Leads::note_text( array( 'urgent' => 1 ) + $lead ), 'Urgent: yes' ) && false === strpos( $note, 'Urgent' ) );
	}

	/* ---------- limits ---------- */

	private static function section_limit_settings(): void {
		self::line();
		self::line( '== Limits: settings' );
		$saved  = array();
		$option = static function () use ( &$saved ) {
			return $saved;
		};
		add_filter( 'pre_option_' . Kestrel_Assistant_Limits::OPTION, $option );
		$all = static function (): array {
			$out = array();
			foreach ( array_keys( Kestrel_Assistant_Limits::defaults() ) as $key ) {
				$out[ $key ] = Kestrel_Assistant_Limits::get( $key );
			}
			return $out;
		};
		$plan = array( 'dialog_questions' => 12, 'ip_hour' => 30, 'ip_day' => 60, 'off_topic' => 3, 'day_calls' => 200, 'month_usd' => 5.0, 'leads_hour' => 3 );
		self::expect( 'nothing is saved: the limits of the plan', $plan === $all(), wp_json_encode( $all() ) );
		$kept = array();
		foreach ( array( '', '0', 0, '-5', 'none', '1e9', array( 5 ), null, false ) as $value ) {
			$saved = array_fill_keys( array_keys( $plan ), $value );
			if ( $plan !== $all() ) {
				$kept[] = $value;
			}
		}
		self::expect( 'an empty, zero, negative or unreadable value means the default: no limit can be switched off', array() === $kept, wp_json_encode( $kept ) );
		$saved = array( 'ip_hour' => '7', 'month_usd' => '2.50' );
		self::expect( 'a valid value replaces its own default only', array_merge( $plan, array( 'ip_hour' => 7, 'month_usd' => 2.5 ) ) === $all(), wp_json_encode( $all() ) );
		remove_filter( 'pre_option_' . Kestrel_Assistant_Limits::OPTION, $option );
	}

	private static function section_own_address(): void {
		self::line();
		self::line( '== The addresses of the plugin work in one form only' );
		$own = '/wp-json/kestrel-assistant/v1/form-token';
		self::expect( 'the direct address is served, in any letter case and with other parameters', Kestrel_Assistant_REST::is_own_address( $own, array(), array() ) && Kestrel_Assistant_REST::is_own_address( '/wp-json/Kestrel-Assistant/v1/LEAD', array(), array() ) && Kestrel_Assistant_REST::is_own_address( $own . '?a=1', array( 'a' => '1' ), array( 'b' => '2' ) ) );
		self::expect( 'the home page, another REST address and /index.php/wp-json/ are refused', ! Kestrel_Assistant_REST::is_own_address( '/', array(), array() ) && ! Kestrel_Assistant_REST::is_own_address( '/wp-json/wp/v2/types', array(), array() ) && ! Kestrel_Assistant_REST::is_own_address( '/index.php' . $own, array(), array() ) );
		self::expect( 'rest_route in the body is refused at the direct address too', ! Kestrel_Assistant_REST::is_own_address( $own, array(), array( 'rest_route' => '/wp/v2/types' ) ) );
		self::expect( 'rest_route in the query string is refused at the direct address too', ! Kestrel_Assistant_REST::is_own_address( $own, array( 'rest_route' => '' ), array() ) );
		$before  = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$request = new WP_REST_Request( 'POST', '/kestrel-assistant/v1/dialog' );
		$_SERVER['REQUEST_URI'] = '/contact/';
		$refused = Kestrel_Assistant_REST::own_address_only( null, null, $request );
		$other   = Kestrel_Assistant_REST::own_address_only( null, null, new WP_REST_Request( 'GET', '/wp/v2/types' ) );
		unset( $_SERVER['REQUEST_URI'] );
		$inside = Kestrel_Assistant_REST::own_address_only( null, null, $request );
		if ( null !== $before ) {
			$_SERVER['REQUEST_URI'] = $before;
		}
		self::expect( 'a route of the plugin reached through another page gets 403', is_wp_error( $refused ) && 403 === ( $refused->get_error_data()['status'] ?? 0 ) );
		self::expect( 'other routes of the site and calls from inside WordPress are left alone', null === $other && null === $inside );
	}

	/** One question sent to the handler of /chat, with the stand-ins in place of the providers. */
	private static function say( string $dialog, string $text = 'How long does the inspection take?' ): array {
		$request = new WP_REST_Request( 'POST', '/kestrel-assistant/v1/chat' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'dialog' => $dialog, 'message' => $text ) ) );
		$response = Kestrel_Assistant_REST::chat( $request );
		return is_wp_error( $response ) ? array( 'type' => $response->get_error_code(), 'text' => '', 'form' => null ) : $response->get_data();
	}

	/** Is this the ready-made text of a limit, with no provider called for it? */
	private static function stopped( array $reply, string $type, ?string $form, int $calls_before ): bool {
		return $type === $reply['type'] && Kestrel_Assistant_Texts::get( $type ) === $reply['text'] && $form === $reply['form'] && $calls_before === self::$search_calls + self::$reply_calls;
	}

	/** Puts questions of one address into the temporary table, asked a given time ago. */
	private static function seed_questions( int $count, string $ip_hash, int $seconds_ago ): void {
		$dialog = Kestrel_Assistant_Dialogs::row_id( bin2hex( random_bytes( 16 ) ) );
		for ( $i = 0; $i < $count; $i++ ) {
			Kestrel_Assistant_Dialogs::add_question( $dialog, 'Seeded question', $ip_hash, time() - $seconds_ago );
		}
	}

	private static function clear( string ...$tables ): void {
		global $wpdb;
		foreach ( $tables as $table ) {
			$wpdb->query( 'DELETE FROM ' . Kestrel_Assistant_DB::table( $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
	}

	/** One row of the usage table for a day. */
	private static function set_usage( string $day, array $values ): void {
		global $wpdb;
		$wpdb->replace( Kestrel_Assistant_DB::table( 'usage' ), array( 'day' => $day ) + $values );
	}

	private static function section_limits(): void {
		global $wpdb;
		self::line();
		self::line( '== Limits: temporary tables, made-up search and model' );

		$prefix = $wpdb->prefix;
		$names  = array( 'dialogs', 'messages', 'usage', 'leads', 'lead_steps' );
		$real   = array_combine( $names, array_map( array( 'Kestrel_Assistant_DB', 'table' ), $names ) );
		$ip     = $_SERVER['REMOTE_ADDR'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// From here on the plugin reads and writes tables with another prefix. If they could not be
		// made, the checks fail: tables with these names do not exist otherwise.
		$wpdb->prefix = $prefix . 'selftest_';
		$made         = 0;
		foreach ( $real as $name => $table ) {
			$made += false === $wpdb->query( 'CREATE TEMPORARY TABLE ' . Kestrel_Assistant_DB::table( $name ) . " LIKE $table" ) ? 0 : 1; // phpcs:ignore WordPress.DB.PreparedSQL
		}
		add_filter( 'pre_option_' . Kestrel_Assistant_Limits::OPTION, '__return_empty_array' );
		add_filter( 'kestrel_assistant_page_url', array( __CLASS__, 'sample_page_url' ), 10, 2 );
		try {
			if ( 5 !== $made ) {
				self::expect( 'the temporary tables are made', false );
				return;
			}
			self::limits_of_chat();
			self::limits_of_form();
		} finally {
			Kestrel_Assistant_Answer::$search_with = null;
			Kestrel_Assistant_Answer::$reply_with  = null;
			remove_filter( 'kestrel_assistant_page_url', array( __CLASS__, 'sample_page_url' ), 10 );
			remove_filter( 'pre_option_' . Kestrel_Assistant_Limits::OPTION, '__return_empty_array' );
			foreach ( $names as $name ) {
				$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . Kestrel_Assistant_DB::table( $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
			$wpdb->prefix = $prefix;
			if ( null === $ip ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $ip;
			}
		}
	}

	private static function limits_of_chat(): void {
		global $wpdb;
		$messages  = Kestrel_Assistant_DB::table( 'messages' );
		$answer    = '{"type":"answer","text":"About an hour.","fragments":[1]}';
		$off_topic = '{"type":"off_topic","text":"","fragments":[]}';
		$reply     = $answer;
		$search_ok = true;
		self::$search_calls = 0;
		self::$reply_calls  = 0;
		Kestrel_Assistant_Answer::$search_with = static function () use ( &$search_ok ) {
			++self::$search_calls;
			return array( 'ok' => $search_ok, 'fragments' => $search_ok ? self::sample_fragments() : array(), 'seconds' => 0.0, 'error' => '', 'status' => 200 );
		};
		Kestrel_Assistant_Answer::$reply_with = static function () use ( &$reply ) {
			++self::$reply_calls;
			// As the real request to the model does.
			Kestrel_Assistant_Usage::add_model_call( 1000, 40 );
			return array( 'ok' => true, 'text' => $reply, 'input_tokens' => 1000, 'output_tokens' => 40, 'seconds' => 0.0, 'error' => '', 'status' => 200 );
		};
		$calls = static function (): int {
			return self::$search_calls + self::$reply_calls;
		};
		$rows = static function () use ( $wpdb, $messages ): int {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $messages" ); // phpcs:ignore WordPress.DB.PreparedSQL
		};

		self::line( '-- One conversation' );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
		$dialog = Kestrel_Assistant_Dialogs::issue();
		$types  = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$types[] = self::say( $dialog )['type'];
		}
		$before = $calls();
		$last   = self::say( $dialog );
		self::expect( 'twelve questions are answered, the thirteenth gets "dialog_limit" with the form button and calls nobody', array( 'answer' ) === array_values( array_unique( $types ) ) && 24 === $before && self::stopped( $last, 'dialog_limit', 'offer', 24 ), $last['type'] );
		self::expect( 'a new conversation from the same address is answered', 'answer' === self::say( Kestrel_Assistant_Dialogs::issue() )['type'] );

		self::line( '-- One address' );
		self::clear( 'dialogs', 'messages' );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.2';
		$hash = Kestrel_Assistant_Dialogs::ip_hash();
		self::seed_questions( 29, $hash, 3500 );
		$first  = self::say( Kestrel_Assistant_Dialogs::issue() );
		$before = $calls();
		$stored = $rows();
		$dialog = Kestrel_Assistant_Dialogs::issue();
		$next   = self::say( $dialog );
		self::expect( 'the 30th question in 60 minutes is answered, the 31st gets "busy" with the form button and calls nobody', 'answer' === $first['type'] && self::stopped( $next, 'busy', 'offer', $before ), $first['type'] . ', ' . $next['type'] );
		self::say( $dialog, str_repeat( 'a', 501 ) );
		self::expect( 'a refused question and a question that is too long are stored nowhere and not counted', $stored === $rows() && 30 === Kestrel_Assistant_Dialogs::questions_from( $hash )['hour'] );

		$opened = Kestrel_Assistant_Dialogs::issue();
		$_SERVER['REMOTE_ADDR'] = '198.51.100.3';
		self::say( $opened );
		$other_hash = Kestrel_Assistant_Dialogs::ip_hash();
		$_SERVER['REMOTE_ADDR'] = '198.51.100.2';
		$from_full = self::say( $opened );
		self::expect( 'the address of the question counts, not the address that opened the conversation', 'busy' === $from_full['type'] && 1 === Kestrel_Assistant_Dialogs::questions_from( $other_hash )['hour'], $from_full['type'] );

		self::clear( 'dialogs', 'messages' );
		self::seed_questions( 59, $hash, 2 * HOUR_IN_SECONDS );
		$first  = self::say( Kestrel_Assistant_Dialogs::issue() );
		$before = $calls();
		$next   = self::say( Kestrel_Assistant_Dialogs::issue() );
		self::expect( 'the 60th question in 24 hours is answered, the 61st gets "busy" and calls nobody', 'answer' === $first['type'] && self::stopped( $next, 'busy', 'offer', $before ), $first['type'] . ', ' . $next['type'] );
		self::clear( 'dialogs', 'messages' );
		self::seed_questions( 60, $hash, DAY_IN_SECONDS + 60 );
		self::seed_questions( 29, $hash, HOUR_IN_SECONDS + 60 );
		self::expect( 'questions older than the window no longer count', array( 'hour' => 0, 'day' => 29 ) === Kestrel_Assistant_Dialogs::questions_from( $hash ) );
		self::clear( 'dialogs', 'messages' );
		$search_ok = false;
		$down      = self::say( Kestrel_Assistant_Dialogs::issue() );
		$search_ok = true;
		self::expect( 'a question that reached the embeddings counts even when they gave no answer', 'model_down' === $down['type'] && 1 === Kestrel_Assistant_Dialogs::questions_from( $hash )['hour'] );

		self::line( '-- Refusals in a row' );
		self::clear( 'dialogs', 'messages' );
		$reply  = $off_topic;
		$dialog = Kestrel_Assistant_Dialogs::issue();
		$types  = array( self::say( $dialog )['type'], self::say( $dialog )['type'] );
		$third  = self::say( $dialog );
		self::expect( 'two refusals are shown as they are, the third becomes "three_refusals"', array( 'off_topic', 'off_topic' ) === $types && self::stopped( $third, 'three_refusals', null, $calls() ), implode( ', ', $types ) . ', ' . $third['type'] );
		$reply  = $answer;
		$before = $calls();
		$next   = self::say( $dialog );
		self::expect( 'the conversation is closed: a good question gets the same text and calls nobody', self::stopped( $next, 'three_refusals', null, $before ), $next['type'] );
		self::expect( 'a new conversation opens as usual', 'answer' === self::say( Kestrel_Assistant_Dialogs::issue() )['type'] );
		$dialog = Kestrel_Assistant_Dialogs::issue();
		$types  = array();
		foreach ( array( $off_topic, $off_topic, $answer, $off_topic, $off_topic, $off_topic ) as $reply ) {
			$types[] = self::say( $dialog )['type'];
		}
		self::expect( 'another reply in between starts the count again', array( 'off_topic', 'off_topic', 'answer', 'off_topic', 'off_topic', 'three_refusals' ) === $types, implode( ', ', $types ) );
		$reply = $answer;

		self::line( '-- Daily and monthly caps' );
		self::clear( 'dialogs', 'messages', 'usage' );
		$today = Kestrel_Assistant_Usage::today();
		self::set_usage( $today, array( 'model_calls' => 199, 'visitor_calls' => 199 ) );
		$first  = self::say( Kestrel_Assistant_Dialogs::issue() );
		$before = $calls();
		$next   = self::say( Kestrel_Assistant_Dialogs::issue() );
		self::expect( 'the 200th request of the day goes to the model, after it "capped" with the form button and nobody is called', 'answer' === $first['type'] && self::stopped( $next, 'capped', 'offer', $before ), $first['type'] . ', ' . $next['type'] );
		self::clear( 'usage' );
		self::say( Kestrel_Assistant_Dialogs::issue() );
		Kestrel_Assistant_Usage::add_model_call( 1000, 40 );
		$day = Kestrel_Assistant_Usage::days( 1 )[0];
		self::expect( 'a request from WP-CLI is in the usage but not in the daily count of visitors', 2 === $day['model_calls'] && 1 === Kestrel_Assistant_Usage::visitor_calls_today(), $day['model_calls'] . ' in all, ' . Kestrel_Assistant_Usage::visitor_calls_today() . ' from visitors' );
		self::set_usage( $today, array( 'model_calls' => 500, 'visitor_calls' => 0 ) );
		self::expect( '500 requests from WP-CLI do not close the chat', 'answer' === self::say( Kestrel_Assistant_Dialogs::issue() )['type'] );
		self::clear( 'usage' );
		self::set_usage( wp_date( 'Y-m-01' ), array( 'output_tokens' => 10000000 ) );
		$before = $calls();
		$next   = self::say( Kestrel_Assistant_Dialogs::issue() );
		self::expect( '$5 spent this month, all of it through WP-CLI: "capped" with the form button and nobody is called', self::stopped( $next, 'capped', 'offer', $before ), sprintf( '$%.2f, %s', Kestrel_Assistant_Usage::month_usd(), $next['type'] ) );
		$first_day = ( new DateTimeImmutable( 'first day of next month 00:00:00', wp_timezone() ) )->getTimestamp();
		self::expect( 'the count of the month starts again at midnight of the first day, in the time zone of the site', abs( Kestrel_Assistant_Usage::month_usd( $first_day - 1 ) - 5.0 ) < 1e-9 && 0.0 === Kestrel_Assistant_Usage::month_usd( $first_day ) );
	}

	private static function limits_of_form(): void {
		global $wpdb;
		self::line( '-- Requests through the form' );
		$leads  = Kestrel_Assistant_DB::table( 'leads' );
		$send   = static function ( string $key, array $change = array() ): array {
			$good = array( 'token' => Kestrel_Assistant_Leads::issue_token( time() - 10 ), 'key' => 'selftest-limit-' . $key, 'name' => 'Self Check', 'phone' => '970-555-0131', 'zip' => '80525', 'email' => '', 'topic' => 'Leak repair', 'message' => 'Check.', 'urgent' => false, 'consent' => true, 'website' => '' );
			return Kestrel_Assistant_Leads::submit( $change + $good )['body'];
		};
		$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
		$zip = Kestrel_Assistant_Leads::zips()[0];
		$ok  = array( 'zip' => $zip );
		$send( 'outside', array( 'zip' => '00000' ) );
		$send( 'invalid', array( 'name' => '' ) + $ok );
		$send( 'trapped', array( 'website' => 'x' ) + $ok );
		$types  = array( $send( 'one', $ok )['status'], $send( 'one', $ok )['status'], $send( 'two', $ok )['status'], $send( 'three', $ok )['status'] );
		$fourth = $send( 'four', $ok );
		self::expect( 'three requests in 60 minutes are accepted; a repeat, an error, a foreign ZIP code and the trap do not count', array( 'ok', 'ok', 'ok', 'ok' ) === $types && 3 === Kestrel_Assistant_Leads::count(), implode( ', ', $types ) . '; stored ' . Kestrel_Assistant_Leads::count() );
		self::expect( 'the fourth is refused with the text of the form and stored nowhere', array( 'status' => 'limited', 'text' => 'You have already sent several requests. Please call our office at (970) 555-0100.' ) === $fourth && 3 === Kestrel_Assistant_Leads::count(), wp_json_encode( $fourth ) );
		self::expect( 'a repeat of an accepted request is confirmed even now', 'ok' === $send( 'two', $ok )['status'] && 3 === Kestrel_Assistant_Leads::count() );
		$row = Kestrel_Assistant_Leads::recent( 1 )[0];
		self::expect( 'a request keeps the hash of the address, not the address', Kestrel_Assistant_Dialogs::ip_hash() === $row['ip_hash'] && false === strpos( (string) wp_json_encode( $row ), '198.51.100.4' ) );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.5';
		self::expect( 'another address is not affected', 'ok' === $send( 'other', $ok )['status'] );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
		$wpdb->query( $wpdb->prepare( "UPDATE $leads SET created_at = %s", gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS - 5 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		self::expect( 'after 60 minutes the address may send again', 'ok' === $send( 'later', $ok )['status'] );
	}
}
