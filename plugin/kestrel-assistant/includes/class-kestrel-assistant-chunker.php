<?php
/**
 * Splits the rendered content of a page into the fragments of the knowledge base.
 *
 * A fragment is one section under an H2. The text under the H1 is a fragment of its own.
 * A section longer than MAX_TOKENS is split between paragraphs. There is no lower limit.
 *
 * Left out, because it is not the company's text: photo captions and whole figures,
 * buttons, forms, scripts and styles.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Kestrel_Assistant_Chunker {

	const MAX_TOKENS = 400;

	/** Elements whose text is one paragraph of the fragment. */
	const BLOCKS = array( 'P', 'LI', 'H3', 'H4', 'H5', 'H6', 'TD', 'TH', 'DT', 'DD', 'PRE', 'BLOCKQUOTE', 'ADDRESS' );

	/** Elements that are skipped with everything inside them. */
	const SKIP_TAGS = array( 'FIGURE', 'FIGCAPTION', 'FORM', 'BUTTON', 'SELECT', 'TEXTAREA', 'NAV', 'SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE', 'SVG', 'IFRAME' );

	/** Classes of the core button blocks, and the place of the plugin's request form. */
	const SKIP_CLASSES = array( 'wp-block-buttons', 'wp-block-button', 'wp-block-button__link', 'kestrel-assistant-form' );

	/**
	 * The fragments of one page.
	 *
	 * @return array<int,array{section:string,text:string}>|WP_Error
	 */
	public static function post_fragments( WP_Post $post ) {
		// do_blocks() also renders the blocks that are built on output. No wptexturize here:
		// the text stays as it was typed.
		$html = do_blocks( $post->post_content );
		return self::html_fragments( $html );
	}

	/**
	 * @return array<int,array{section:string,text:string}>|WP_Error
	 */
	public static function html_fragments( string $html ) {
		$sections = self::html_sections( $html );
		if ( is_wp_error( $sections ) ) {
			return $sections;
		}
		$out = array();
		foreach ( $sections as $section ) {
			foreach ( self::split( $section['units'] ) as $units ) {
				$out[] = array(
					'section' => $section['heading'],
					'text'    => implode( "\n", $units ),
				);
			}
		}
		return $out;
	}

	/**
	 * Walks the HTML and collects the paragraphs of every section.
	 *
	 * @return array<int,array{heading:string,units:string[]}>|WP_Error
	 */
	public static function html_sections( string $html ) {
		$p = WP_HTML_Processor::create_fragment( $html );
		if ( null === $p ) {
			return new WP_Error( 'kestrel_assistant_html', 'The HTML parser could not be created.' );
		}

		$sections   = array();
		$current    = null;   // Index of the open section in $sections.
		$buffer     = '';     // Text of the paragraph being read.
		$heading    = null;   // 'H1' or 'H2' while a section heading is being read.
		$skip_tag   = null;   // Tag of the skipped element while inside one.
		$skip_open  = 0;      // How many elements with that tag are open inside it.
		$lists      = array(); // Open lists: array( tag, counter ).
		$prefix     = '';

		$flush = static function () use ( &$sections, &$current, &$buffer, &$prefix ) {
			$text   = self::clean( $buffer );
			$buffer = '';
			if ( '' === $text ) {
				return;
			}
			if ( null === $current ) {
				// Text above the first heading belongs to the introduction.
				$sections[] = array( 'heading' => '', 'units' => array() );
				$current    = count( $sections ) - 1;
			}
			$sections[ $current ]['units'][] = $prefix . $text;
			$prefix                          = '';
		};

		while ( $p->next_token() ) {
			$type = $p->get_token_type();

			if ( null !== $skip_tag ) {
				if ( '#tag' === $type && $p->get_tag() === $skip_tag ) {
					if ( $p->is_tag_closer() ) {
						--$skip_open;
						if ( 0 === $skip_open ) {
							$skip_tag = null;
						}
					} elseif ( $p->expects_closer() ) {
						++$skip_open;
					}
				}
				continue;
			}

			if ( '#text' === $type ) {
				$buffer .= $p->get_modifiable_text();
				continue;
			}
			if ( '#tag' !== $type ) {
				continue; // Comments and the like.
			}

			$tag    = $p->get_tag();
			$closer = $p->is_tag_closer();

			if ( ! $closer && self::is_skipped( $p, $tag ) ) {
				// Void elements and those the parser reads whole (script, style) have no closing tag to wait for.
				if ( $p->expects_closer() ) {
					$skip_tag  = $tag;
					$skip_open = 1;
				}
				continue;
			}

			if ( 'BR' === $tag ) {
				$buffer .= ' ';
				continue;
			}

			if ( 'H1' === $tag || 'H2' === $tag ) {
				if ( ! $closer ) {
					$flush();
					$heading = $tag;
				} elseif ( null !== $heading ) {
					$title   = self::clean( $buffer );
					$buffer  = '';
					$heading = null;
					if ( 'H1' === $tag && null !== $current && '' === $sections[ $current ]['heading'] && 0 === $current ) {
						// Text stood above the H1: it stays in the introduction, which now gets its name.
						$sections[0]['heading'] = $title;
					} else {
						$sections[] = array( 'heading' => $title, 'units' => array() );
						$current    = count( $sections ) - 1;
					}
				}
				continue;
			}

			if ( 'UL' === $tag || 'OL' === $tag ) {
				$flush();
				if ( $closer ) {
					array_pop( $lists );
				} else {
					$lists[] = array( $tag, 0 );
				}
				continue;
			}

			if ( in_array( $tag, self::BLOCKS, true ) ) {
				$flush();
				if ( 'LI' === $tag ) {
					$prefix = '';
					if ( ! $closer ) {
						$prefix = '- ';
						$last   = count( $lists ) - 1;
						if ( $last >= 0 && 'OL' === $lists[ $last ][0] ) {
							++$lists[ $last ][1];
							$prefix = $lists[ $last ][1] . '. ';
						}
					}
				}
				continue;
			}

			if ( in_array( $tag, array( 'DIV', 'SECTION', 'ARTICLE', 'ASIDE', 'MAIN', 'HEADER', 'FOOTER', 'TABLE', 'TR', 'DL', 'HR', 'DETAILS', 'SUMMARY' ), true ) ) {
				$flush();
			}
			// Inline elements (span, a, strong, em and the rest) do not break the paragraph.
		}

		if ( null !== $p->get_last_error() ) {
			return new WP_Error( 'kestrel_assistant_html', 'The page markup could not be read to the end: ' . $p->get_last_error() );
		}
		$flush();

		// A section with a heading and no text carries nothing to answer from.
		$out = array();
		foreach ( $sections as $section ) {
			if ( $section['units'] ) {
				$out[] = $section;
			}
		}
		return $out;
	}

	private static function is_skipped( WP_HTML_Processor $p, string $tag ): bool {
		if ( in_array( $tag, self::SKIP_TAGS, true ) || 'IMG' === $tag || 'INPUT' === $tag ) {
			return true;
		}
		foreach ( self::SKIP_CLASSES as $class ) {
			if ( $p->has_class( $class ) ) {
				return true;
			}
		}
		return false;
	}

	/** One line, single spaces, no-break spaces turned into plain ones. */
	public static function clean( string $text ): string {
		$text = str_replace( "\u{00A0}", ' ', $text );
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return trim( $text );
	}

	/** The provider's tokenizer is not available here: four characters count as one token. */
	public static function estimate_tokens( string $text ): int {
		return (int) ceil( mb_strlen( $text ) / 4 );
	}

	/**
	 * Packs paragraphs into parts of at most MAX_TOKENS. A paragraph is never cut:
	 * one that is longer than the limit becomes a part of its own.
	 *
	 * @param string[] $units
	 * @return array<int,string[]>
	 */
	public static function split( array $units ): array {
		if ( self::estimate_tokens( implode( "\n", $units ) ) <= self::MAX_TOKENS ) {
			return array( $units );
		}
		$parts  = array();
		$part   = array();
		$tokens = 0;
		foreach ( $units as $unit ) {
			$t = self::estimate_tokens( $unit );
			if ( $part && $tokens + $t > self::MAX_TOKENS ) {
				$parts[] = $part;
				$part    = array();
				$tokens  = 0;
			}
			$part[]  = $unit;
			$tokens += $t;
		}
		if ( $part ) {
			$parts[] = $part;
		}
		return $parts;
	}
}
