<?php
/* Battle Plan Web Design — Site Pulse: Media Library picker

/*--------------------------------------------------------------
The "+ Single Image" and "+ Side By Side Images" buttons on Site Pulse's description editors (Events,
Booking, Store products) open a picker over the site's WordPress Media Library: browse or search the
images already there, or upload new ones. A single image goes in as an aligncenter size-full-f <img>;
side by side (2 or 3) goes in as the [side-by-side img="…"] shortcode.

Site Pulse runs on the front end, so WordPress's own media modal (wp.media: jQuery, Backbone and a
stack of admin styles) isn't loaded here. This is a small list + upload pair the picker in
script-site-pulse.js (spMediaPick) talks to instead.

Who can use it: anyone who can edit one of those descriptions. The list is filterable
(site_pulse_media_caps) for a module that adds its own description editor later.
--------------------------------------------------------------*/

if ( ! defined( 'ABSPATH' ) ) exit;

/** Nonce + permission for the picker. Returns the effective user id, or sends an error. */
function site_pulse_media_gate(): int {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me   = site_pulse_effective_user_id();
	$caps = (array) apply_filters( 'site_pulse_media_caps', [ 'manage_events', 'manage_booking_services', 'manage_products' ] );
	foreach ( $caps as $cap ) {
		if ( site_pulse_user_can( $me, (string) $cap ) ) return $me;
	}
	wp_send_json_error( [ 'message' => 'You do not have permission to use the media library.' ] );
	return 0;
}

/** One image, the way the picker needs it. */
function site_pulse_media_item( int $id ): array {
	// full-f is the framework's full-width content size, what the single-image insert is classed as.
	$full = wp_get_attachment_image_src( $id, 'full-f' );
	return [
		'id'     => $id,
		'title'  => html_entity_decode( get_the_title( $id ), ENT_QUOTES ),
		'alt'    => trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
		'thumb'  => (string) ( wp_get_attachment_image_url( $id, 'medium' ) ?: '' ),
		'url'    => $full ? (string) $full[0] : (string) wp_get_attachment_url( $id ),
		'width'  => $full ? (int) $full[1] : 0,
		'height' => $full ? (int) $full[2] : 0,
	];
}

/** A page of the library's images, newest first, optionally searched. */
add_action( 'wp_ajax_site_pulse_media_list', 'site_pulse_ajax_media_list' );
function site_pulse_ajax_media_list(): void {
	site_pulse_media_gate();
	$q = new WP_Query( [
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_mime_type' => 'image',
		'posts_per_page' => 40,
		'paged'          => max( 1, (int) ( $_POST['page'] ?? 1 ) ),
		's'              => sanitize_text_field( wp_unslash( (string) ( $_POST['search'] ?? '' ) ) ),
		'orderby'        => 'date',
		'order'          => 'DESC',
		'fields'         => 'ids',
	] );
	wp_send_json_success( [
		'items' => array_map( 'site_pulse_media_item', array_map( 'intval', $q->posts ) ),
		'pages' => (int) $q->max_num_pages,
	] );
}

/** Specific images by id: the editor shows a saved [side-by-side] as thumbnails, and needs their urls. */
add_action( 'wp_ajax_site_pulse_media_items', 'site_pulse_ajax_media_items' );
function site_pulse_ajax_media_items(): void {
	site_pulse_media_gate();
	$ids = array_slice( array_unique( array_filter( array_map( 'intval', explode( ',', (string) ( $_POST['ids'] ?? '' ) ) ) ) ), 0, 60 );
	$ids = array_filter( $ids, 'wp_attachment_is_image' );
	wp_send_json_success( [ 'items' => array_values( array_map( 'site_pulse_media_item', $ids ) ) ] );
}

/** Upload one image into the library. */
add_action( 'wp_ajax_site_pulse_media_upload', 'site_pulse_ajax_media_upload' );
function site_pulse_ajax_media_upload(): void {
	$me = site_pulse_media_gate();

	if ( empty( $_FILES['file'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ?? '' ) ) {
		wp_send_json_error( [ 'message' => 'No file received.' ] );
	}
	$file = $_FILES['file'];
	if ( (int) $file['size'] > 25 * 1024 * 1024 ) wp_send_json_error( [ 'message' => 'That image is too large (max 25 MB).' ] );

	$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
	if ( ! in_array( $ext, [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif' ], true ) ) {
		wp_send_json_error( [ 'message' => 'Please upload an image (jpg, png, gif, webp or heic).' ] );
	}
	$check = wp_check_filetype_and_ext( $file['tmp_name'], (string) $file['name'] );
	if ( empty( $check['type'] ) || strpos( (string) $check['type'], 'image/' ) !== 0 ) {
		wp_send_json_error( [ 'message' => 'That file is not a valid image.' ] );
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	// The framework's rename filter reads $_REQUEST['post_id']; a description image isn't tied to one post.
	$_REQUEST['post_id'] = 0;
	$moved = wp_handle_upload( $file, [ 'test_form' => false ] );
	if ( empty( $moved['file'] ) || ! empty( $moved['error'] ) ) {
		wp_send_json_error( [ 'message' => $moved['error'] ?? 'Upload failed.' ] );
	}

	$aid = wp_insert_attachment( [
		'post_mime_type' => $moved['type'],
		'post_title'     => sanitize_text_field( pathinfo( (string) $file['name'], PATHINFO_FILENAME ) ),
		'post_content'   => '',
		'post_status'    => 'inherit',
		'post_author'    => $me,
	], $moved['file'] );
	if ( is_wp_error( $aid ) || ! $aid ) wp_send_json_error( [ 'message' => 'Could not save the image.' ] );
	wp_update_attachment_metadata( $aid, wp_generate_attachment_metadata( $aid, $moved['file'] ) );

	wp_send_json_success( site_pulse_media_item( (int) $aid ) );
}
