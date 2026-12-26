<?php
/**
 * Kestrel Ridge theme functions.
 *
 * @package Kestrel_Ridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require get_theme_file_path( 'inc/head.php' );

/**
 * Loads style.css on the front end and in the editors.
 */
function kestrel_ridge_styles() {
	wp_enqueue_style(
		'kestrel-ridge-style',
		get_theme_file_uri( 'style.css' ),
		array(),
		(string) filemtime( get_theme_file_path( 'style.css' ) )
	);
}
add_action( 'wp_enqueue_scripts', 'kestrel_ridge_styles' );

/**
 * Makes the editors use the same stylesheet as the front end.
 */
function kestrel_ridge_editor_styles() {
	add_editor_style( 'style.css' );
}
add_action( 'after_setup_theme', 'kestrel_ridge_editor_styles' );

/**
 * Registers the pattern category for the site's own patterns.
 */
function kestrel_ridge_pattern_categories() {
	register_block_pattern_category(
		'kestrel-ridge',
		array( 'label' => __( 'Kestrel Ridge', 'kestrel-ridge' ) )
	);
}
add_action( 'init', 'kestrel_ridge_pattern_categories' );

/**
 * WebP sizes generated from the theme photos are saved at quality 72, so the file a phone gets stays under 200 KB.
 *
 * @param int    $quality   Default quality.
 * @param string $mime_type Image mime type.
 * @return int
 */
function kestrel_ridge_webp_quality( $quality, $mime_type = '' ) {
	return 'image/webp' === $mime_type ? 72 : $quality;
}
add_filter( 'wp_editor_set_quality', 'kestrel_ridge_webp_quality', 10, 2 );

/**
 * Finds a theme photo in the media library.
 *
 * The site build script imports files from assets/photos/ and marks each
 * attachment with the "_kestrel_ridge_source" meta key. Patterns ask for a photo
 * by file name, so no attachment ID or uploads path is written into the theme.
 * Until the photo is imported, the copy inside the theme is used.
 *
 * @param string $file File name inside assets/photos/.
 * @return array{id:int,url:string}
 */
function kestrel_ridge_photo( $file ) {
	$ids = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'meta_key'       => '_kestrel_ridge_source',
			'meta_value'     => $file,
			'fields'         => 'ids',
			'posts_per_page' => 1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		)
	);

	if ( $ids ) {
		return array(
			'id'  => (int) $ids[0],
			'url' => (string) wp_get_attachment_url( $ids[0] ),
		);
	}

	return array(
		'id'  => 0,
		'url' => get_theme_file_uri( 'assets/photos/' . $file ),
	);
}

/**
 * The width a photo is drawn at, so that the browser takes the nearest file. All
 * photos stand in the wide column: 66% of the row less its share of the gap, up to
 * the row's 100rem; below 782px the columns are stacked. The numbers follow from the
 * spacing presets of theme.json (gutter: clamp(1.5rem, 0.9rem + 2.4vw, 3rem)).
 *
 * @param string $sizes The attribute as WordPress would print it: the whole window.
 * @return string
 */
function kestrel_ridge_photo_sizes( $sizes ) {
	return is_admin() ? $sizes : '(max-width: 781px) 100vw, (max-width: 1400px) calc(61.3vw - 28px), (max-width: 1695px) calc(66vw - 95px), 1024px';
}
add_filter( 'wp_calculate_image_sizes', 'kestrel_ridge_photo_sizes' );

/*
 * WordPress puts "auto" in front of the sizes of a lazy image. Until the stylesheet is
 * there the browser takes the 2400px of the width attribute for it and starts loading
 * the full file. The sizes above are exact, so "auto" is not needed.
 */
add_filter( 'wp_img_tag_add_auto_sizes', '__return_false' );

/**
 * The photo of the home page is on the first screen: it is loaded at once and first.
 * The photos of the other pages are loaded when the visitor gets near them. WordPress
 * itself takes the first images of every page for visible ones.
 *
 * @param string $html Markup of the block.
 * @return string
 */
function kestrel_ridge_photo_loading( $html ) {
	$tags = new WP_HTML_Tag_Processor( $html );
	if ( $tags->next_tag( 'img' ) ) {
		if ( is_front_page() ) {
			$tags->set_attribute( 'loading', 'eager' );
			$tags->set_attribute( 'fetchpriority', 'high' );
		} else {
			$tags->set_attribute( 'loading', 'lazy' );
		}
	}
	return $tags->get_updated_html();
}
add_filter( 'render_block_core/image', 'kestrel_ridge_photo_loading' );

/**
 * Returns the markup of a core/image block for a theme photo.
 *
 * @param string $file       File name inside assets/photos/.
 * @param string $alt        Alternative text.
 * @param string $caption    Optional caption. It describes the photo only.
 * @param string $class_name Optional extra class.
 * @return string
 */
function kestrel_ridge_image_block( $file, $alt, $caption = '', $class_name = '' ) {
	$photo = kestrel_ridge_photo( $file );
	$attrs = array();

	if ( $photo['id'] ) {
		$attrs['id'] = $photo['id'];
	}
	$attrs['sizeSlug']        = 'full';
	$attrs['linkDestination'] = 'none';
	if ( $class_name ) {
		$attrs['className'] = $class_name;
	}

	$figure_class = 'wp-block-image size-full' . ( $class_name ? ' ' . $class_name : '' );
	$img_class    = $photo['id'] ? ' class="wp-image-' . $photo['id'] . '"' : '';
	$figcaption   = $caption ? '<figcaption class="wp-element-caption">' . esc_html( $caption ) . '</figcaption>' : '';

	return '<!-- wp:image ' . wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES ) . ' -->' . "\n"
		. '<figure class="' . esc_attr( $figure_class ) . '"><img src="' . esc_url( $photo['url'] ) . '" alt="' . esc_attr( $alt ) . '"' . $img_class . '/>' . $figcaption . '</figure>' . "\n"
		. '<!-- /wp:image -->';
}
