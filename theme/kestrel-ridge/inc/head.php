<?php
/**
 * What the theme prints into <head>: the page title, the description,
 * Open Graph tags and schema.org data.
 *
 * The title and the description of a page are stored in its post meta by the
 * site build script (site/pages.tsv in the repository). WordPress itself prints
 * the canonical link of a page.
 *
 * @package Kestrel_Ridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads a value the build script stored for the page being shown.
 *
 * @param string $name "meta_title", "meta_description" or "schema".
 * @return string
 */
function kestrel_ridge_page_value( $name ) {
	if ( ! is_singular( 'page' ) ) {
		return '';
	}
	return trim( (string) get_post_meta( get_queried_object_id(), '_kestrel_ridge_' . $name, true ) );
}

/**
 * Uses the stored title as the whole document title.
 *
 * @param array $parts Title parts.
 * @return array
 */
function kestrel_ridge_document_title( $parts ) {
	$title = kestrel_ridge_page_value( 'meta_title' );
	return $title ? array( 'title' => $title ) : $parts;
}
add_filter( 'document_title_parts', 'kestrel_ridge_document_title' );

/**
 * Prints the description and the Open Graph tags of a page.
 */
function kestrel_ridge_head_meta() {
	if ( ! is_singular( 'page' ) ) {
		return;
	}

	$title       = kestrel_ridge_page_value( 'meta_title' );
	$description = kestrel_ridge_page_value( 'meta_description' );
	$url         = wp_get_canonical_url();
	$photo       = kestrel_ridge_photo( 'shingle-roof-gable.webp' );

	if ( $description ) {
		printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
	}
	printf( '<meta property="og:type" content="website" />' . "\n" );
	printf( '<meta property="og:title" content="%s" />' . "\n", esc_attr( $title ? $title : wp_get_document_title() ) );
	if ( $description ) {
		printf( '<meta property="og:description" content="%s" />' . "\n", esc_attr( $description ) );
	}
	if ( $url ) {
		printf( '<meta property="og:url" content="%s" />' . "\n", esc_url( $url ) );
	}
	printf( '<meta property="og:image" content="%s" />' . "\n", esc_url( $photo['url'] ) );
}
add_action( 'wp_head', 'kestrel_ridge_head_meta', 1 );

/**
 * The company as schema.org data. Only what the site itself states: the name,
 * the phone number, the email address, the city and the state, the working
 * hours and the five cities served.
 *
 * @return array
 */
function kestrel_ridge_business_schema() {
	$cities = array( 'Fort Collins', 'Loveland', 'Timnath', 'Wellington', 'Laporte' );

	return array(
		'@context'                  => 'https://schema.org',
		'@type'                     => 'RoofingContractor',
		'@id'                       => home_url( '/#business' ),
		'name'                      => 'Kestrel Ridge Roofing',
		'url'                       => home_url( '/' ),
		'telephone'                 => '+1-970-555-0100',
		'email'                     => 'office@kestrelridge.example',
		'address'                   => array(
			'@type'           => 'PostalAddress',
			'addressLocality' => 'Fort Collins',
			'addressRegion'   => 'CO',
		),
		'openingHoursSpecification' => array(
			array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday' ),
				'opens'     => '08:00',
				'closes'    => '17:00',
			),
		),
		'areaServed'                => array_map(
			static function ( $city ) {
				return array(
					'@type' => 'City',
					'name'  => $city,
				);
			},
			$cities
		),
	);
}

/**
 * Turns a piece of page markup into the plain text a visitor reads.
 *
 * @param string $html Markup.
 * @return string
 */
function kestrel_ridge_plain_text( $html ) {
	$text = wptexturize( wp_strip_all_tags( $html ) );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return trim( preg_replace( '/\s+/u', ' ', $text ) );
}

/**
 * Builds FAQPage data from the page itself: every H2 is a question, the
 * paragraphs up to the next H2 are its answer. The text is the page text.
 *
 * @param WP_Post $post The page.
 * @return array|null
 */
function kestrel_ridge_faq_schema( $post ) {
	$parts = preg_split( '#<h2\b[^>]*>(.*?)</h2>#s', $post->post_content, -1, PREG_SPLIT_DELIM_CAPTURE );
	$items = array();
	$count = count( $parts );

	for ( $i = 1; $i + 1 < $count; $i += 2 ) {
		preg_match_all( '#<p\b[^>]*>(.*?)</p>#s', $parts[ $i + 1 ], $paragraphs );
		$question = kestrel_ridge_plain_text( $parts[ $i ] );
		$answer   = kestrel_ridge_plain_text( implode( ' ', $paragraphs[1] ) );
		if ( '' === $question || '' === $answer ) {
			continue;
		}
		$items[] = array(
			'@type'          => 'Question',
			'name'           => $question,
			'acceptedAnswer' => array(
				'@type' => 'Answer',
				'text'  => $answer,
			),
		);
	}

	if ( ! $items ) {
		return null;
	}

	return array(
		'@context'   => 'https://schema.org',
		'@type'      => 'FAQPage',
		'@id'        => get_permalink( $post ) . '#faq',
		'url'        => get_permalink( $post ),
		'mainEntity' => $items,
	);
}

/**
 * Prints the schema.org data: the company on every page, FAQPage on the page
 * the build script marked with it.
 */
function kestrel_ridge_head_schema() {
	$blocks = array( kestrel_ridge_business_schema() );

	if ( 'FAQPage' === kestrel_ridge_page_value( 'schema' ) ) {
		$faq = kestrel_ridge_faq_schema( get_queried_object() );
		if ( $faq ) {
			$blocks[] = $faq;
		}
	}

	foreach ( $blocks as $data ) {
		echo '<script type="application/ld+json">'
			. wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG )
			. '</script>' . "\n";
	}
}
add_action( 'wp_head', 'kestrel_ridge_head_schema', 20 );

/**
 * Removes what WordPress prints on every page and this site does not use: the script
 * and styles that swap emoji for pictures, the addresses of the blog feeds and of the
 * old remote editor, the embed addresses, and the version of WordPress (from the feeds too).
 */
function kestrel_ridge_head_cleanup() {
	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
	remove_action( 'wp_print_styles', 'print_emoji_styles' );
	remove_action( 'wp_head', 'feed_links', 2 );
	remove_action( 'wp_head', 'feed_links_extra', 3 );
	remove_action( 'wp_head', 'rsd_link' );
	remove_action( 'wp_head', 'wp_oembed_add_discovery_links', 4 );
	remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
	remove_action( 'wp_head', 'wp_generator' );
	add_filter( 'the_generator', '__return_empty_string' );
}
add_action( 'init', 'kestrel_ridge_head_cleanup' );

/**
 * Geom is asked for together with the stylesheets, not after them: in most visits it is
 * there before the first text is drawn, so the fallback fonts are not seen at all.
 */
function kestrel_ridge_font_preload() {
	echo '<link rel="preload" href="' . esc_url( get_theme_file_uri( 'assets/fonts/geom-latin-wght.woff2' ) ) . '" as="font" type="font/woff2" crossorigin>' . "\n";
}
add_action( 'wp_head', 'kestrel_ridge_font_preload', 2 );
