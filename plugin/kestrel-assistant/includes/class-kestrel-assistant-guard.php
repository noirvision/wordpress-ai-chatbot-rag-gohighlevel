<?php
/**
 * Checks a reply of the model before the visitor sees anything.
 *
 * The model only proposes: a type, a text and the numbers of the fragments it used.
 * This class decides what is shown.
 *
 * - An answer that names none of the supplied fragments is replaced by the "no_answer" text.
 * - Links under an answer are built here from the fragment numbers. The model writes no
 *   addresses, and an address in its text is cut out.
 * - For "no_answer", "off_topic", "urgent" and "lead" the visitor gets the ready-made text.
 * - An unknown type, a reply that does not match the schema and a reply cut at the length
 *   limit count as "no_answer".
 * - No reply within the timeout: the "model_down" text.
 *
 * Nothing here calls a provider, so every rule can be tested with a made-up reply.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Guard {

	const TYPES = array( 'answer', 'no_answer', 'off_topic', 'urgent', 'lead' );

	/** The error the AI Client returns when the reply reached max_tokens. */
	const ERROR_TOKEN_LIMIT = 'prompt_token_limit_reached';

	/**
	 * @param array{ok:bool,text:string,error:string}                  $reply     What Kestrel_Assistant_AI::reply() returned.
	 * @param array<int,array{post_id:int,page_title:string}>          $fragments The fragments given to the model, in their order: number 1 is index 0.
	 * @return array{type:string,text:string,rule:string,model_type:string,model_text:string,model_fragments:int[],fragments:int[],links:array<int,array{url:string,title:string}>}
	 */
	public static function check( array $reply, array $fragments ): array {
		$out = array(
			'type'            => 'no_answer',
			'text'            => '',
			'rule'            => '',
			'model_type'      => '',
			'model_text'      => '',
			'model_fragments' => array(),
			'fragments'       => array(),
			'links'           => array(),
		);

		if ( empty( $reply['ok'] ) ) {
			if ( self::ERROR_TOKEN_LIMIT === ( $reply['error'] ?? '' ) ) {
				return self::ready( $out, 'no_answer', 'token_limit' );
			}
			return self::ready( $out, 'model_down', 'no_reply' );
		}

		$data = self::parse( (string) ( $reply['text'] ?? '' ) );
		if ( null === $data ) {
			return self::ready( $out, 'no_answer', 'not_schema' );
		}
		$out['model_type']      = $data['type'];
		$out['model_text']      = $data['text'];
		$out['model_fragments'] = $data['fragments'];

		if ( ! in_array( $data['type'], self::TYPES, true ) ) {
			return self::ready( $out, 'no_answer', 'unknown_type' );
		}
		if ( 'answer' !== $data['type'] ) {
			return self::ready( $out, $data['type'], 'ready_text' );
		}

		// Only numbers of fragments that were really supplied count as a source.
		$used = array();
		foreach ( $data['fragments'] as $number ) {
			if ( $number >= 1 && $number <= count( $fragments ) && ! in_array( $number, $used, true ) ) {
				$used[] = $number;
			}
		}
		if ( ! $used ) {
			return self::ready( $out, 'no_answer', 'no_source' );
		}

		$text = self::strip_addresses( $data['text'] );
		if ( '' === $text ) {
			return self::ready( $out, 'no_answer', 'empty_text' );
		}

		$out['type']      = 'answer';
		$out['text']      = $text;
		$out['rule']      = $text === trim( $data['text'] ) ? '' : 'address_cut';
		$out['fragments'] = $used;
		$out['links']     = self::links( $used, $fragments );
		return $out;
	}

	/** Fills in the ready-made text for a type. */
	private static function ready( array $out, string $type, string $rule ): array {
		$out['type']      = $type;
		$out['text']      = Kestrel_Assistant_Texts::get( $type );
		$out['rule']      = $rule;
		$out['fragments'] = array();
		$out['links']     = array();
		return $out;
	}

	/**
	 * Reads a reply strictly: a JSON object with exactly the fields type (string),
	 * text (string) and fragments (list of integers). Anything else is null.
	 *
	 * The type itself is not checked here, so an unknown one can be told apart from
	 * a broken reply.
	 *
	 * @return array{type:string,text:string,fragments:int[]}|null
	 */
	public static function parse( string $raw ): ?array {
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || array() === $data || array_is_list( $data ) ) {
			return null;
		}
		$keys = array_keys( $data );
		sort( $keys );
		if ( array( 'fragments', 'text', 'type' ) !== $keys ) {
			return null;
		}
		if ( ! is_string( $data['type'] ) || ! is_string( $data['text'] ) ) {
			return null;
		}
		if ( ! is_array( $data['fragments'] ) || ! array_is_list( $data['fragments'] ) ) {
			return null;
		}
		foreach ( $data['fragments'] as $number ) {
			if ( ! is_int( $number ) ) {
				return null;
			}
		}
		return array(
			'type'      => $data['type'],
			'text'      => $data['text'],
			'fragments' => $data['fragments'],
		);
	}

	/**
	 * Cuts web addresses out of the model's text: Markdown links keep their label,
	 * full addresses, "www." addresses, bare domains and site paths like /contact/ go.
	 * Email addresses stay: an email can be the answer.
	 */
	public static function strip_addresses( string $text ): string {
		// [label](address) -> label
		$text = (string) preg_replace( '~\[([^\]]*)\]\((?:[^()\s]|\([^()\s]*\))*\)~u', '$1', $text );
		// A full stop or comma right after an address belongs to the sentence, not to the address.
		$cut = static function ( array $m ): string {
			return preg_match( '~[.,;:!?]+$~', $m[0], $tail ) ? $tail[0] : '';
		};
		// <https://...>, https://..., www....
		$text = (string) preg_replace_callback( '~<?\b(?:https?://|www\.)[^\s<>"\')\]]*>?~iu', $cut, $text );
		// Bare domains, not the part of an email after "@".
		$text = (string) preg_replace_callback( '~(?<![@\w.\-])(?:[a-z0-9\-]+\.)+(?:com|net|org|io|co|us|info|biz|dev|app|example)\b(?:/[^\s<>"\')\]]*)?~iu', $cut, $text );
		// Site paths: /contact/, /roof-inspection/
		$text = (string) preg_replace( '~(?<![\w/.])/(?:[a-z0-9\-]+/)+(?![\w])~iu', '', $text );

		// Tidy what the cuts left behind.
		$text = (string) preg_replace( '~\(\s*\)|\[\s*\]~u', '', $text );
		$text = (string) preg_replace( '~\s+~u', ' ', $text );
		$text = (string) preg_replace( '~\s+([.,;:!?])~u', '$1', $text );
		$text = (string) preg_replace( '~([:;,])\s*([.!?])~u', '$2', $text );
		return trim( $text );
	}

	/**
	 * The pages of the used fragments, each once, in the order the model named them.
	 *
	 * @param int[]                                           $used
	 * @param array<int,array{post_id:int,page_title:string}> $fragments
	 * @return array<int,array{url:string,title:string}>
	 */
	public static function links( array $used, array $fragments ): array {
		$links = array();
		$seen  = array();
		foreach ( $used as $number ) {
			$fragment = $fragments[ $number - 1 ] ?? null;
			if ( null === $fragment ) {
				continue;
			}
			$post_id = (int) $fragment['post_id'];
			if ( isset( $seen[ $post_id ] ) ) {
				continue;
			}
			$seen[ $post_id ] = true;
			$links[]          = array(
				'url'   => self::page_url( $post_id ),
				'title' => (string) $fragment['page_title'],
			);
		}
		return $links;
	}

	/** The address of a page on this site, without the host. */
	public static function page_url( int $post_id ): string {
		/** This filter lets a test name pages that do not exist. */
		$url = apply_filters( 'kestrel_assistant_page_url', null, $post_id );
		if ( is_string( $url ) ) {
			return $url;
		}
		$permalink = get_permalink( $post_id );
		return $permalink ? wp_make_link_relative( $permalink ) : '';
	}
}
