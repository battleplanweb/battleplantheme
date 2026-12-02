<?php
/* Battle Plan Web Design — Site Pulse: Waitlists (Store + Booking)

/*--------------------------------------------------------------
One waitlist for everything that can run out:

  product   a Store product option (a variant: "Medium / Red") that is sold out
  session   one date of a class or event that is full
  series    a class or event sold for all its dates together, when it is full

Each is switched on per item: the product editor ("Offer a waitlist when sold out", post meta
_sp_store_waitlist) and the booking offering editor ("Offer a waitlist when full", the offering's
waitlist option, which a booking template can preset).

People join from the website with a name and an email. When stock or seats free up (a restock, a
cancelled order or booking, an expired checkout hold, more seats added), EVERYONE waiting on that
item is emailed once, at the end of the request, after the item is checked to really be available
again. First to buy or book gets it. Each person is emailed once; they're kept on the list marked
"notified" so staff can see who was told, and can join again if it sells out again.

The join endpoint is logged-out-callable and nonce-free like the cart and booking dialog (cached
pages can't carry a valid nonce): it only accepts items that have a waitlist and are really
unavailable, and it is throttled per IP and carries a honeypot.

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Table
# Items: on / available / describe
# Joining
# Notifying
# Site Pulse: list / remove
--------------------------------------------------------------*/

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'SP_WAITLIST_DB_VERSION', '1.0' );

function sp_waitlist_table(): string {
	return $GLOBALS['wpdb']->prefix . 'site_pulse_waitlist';
}


/*--------------------------------------------------------------
# Table
--------------------------------------------------------------*/

add_action( 'init', 'sp_waitlist_install', 5 );
function sp_waitlist_install(): void {
	if ( get_option( 'sp_waitlist_db_version' ) === SP_WAITLIST_DB_VERSION ) return;
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	// kind: product | session | series. object_id: the variant / session / service. parent_id: the
	// product / service, so an editor can list everything for itself. status: waiting | notified.
	dbDelta( "CREATE TABLE " . sp_waitlist_table() . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		kind varchar(20) NOT NULL,
		object_id bigint(20) unsigned NOT NULL,
		parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
		name varchar(150) NOT NULL DEFAULT '',
		email varchar(190) NOT NULL DEFAULT '',
		status varchar(20) NOT NULL DEFAULT 'waiting',
		created_at datetime NOT NULL,
		notified_at datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		KEY item (kind, object_id, status),
		KEY parent (kind, parent_id)
	) " . $wpdb->get_charset_collate() . ";" );
	update_option( 'sp_waitlist_db_version', SP_WAITLIST_DB_VERSION, false );
}


/*--------------------------------------------------------------
# Items: on / available / describe
--------------------------------------------------------------*/

/** Does this Store product offer a waitlist? */
function sp_waitlist_product_on( int $product_id ): bool {
	return get_post_meta( $product_id, '_sp_store_waitlist', true ) === '1';
}

/** Does this booking offering offer a waitlist? */
function sp_waitlist_service_on( array $service ): bool {
	return function_exists( 'sp_book_service_opts' ) && ! empty( sp_book_service_opts( $service )['waitlist'] );
}

/**
 * Everything the waitlist needs about one item, or null if it doesn't exist / has no waitlist:
 * [ kind, object_id, parent_id, title, available, url ].
 */
function sp_waitlist_item( string $kind, int $object_id ): ?array {
	if ( $kind === 'product' && function_exists( 'sp_store_get_variant' ) ) {
		$v = sp_store_get_variant( $object_id );
		if ( ! $v || ( $v['status'] ?? 'active' ) !== 'active' ) return null;
		$pid = (int) $v['product_id'];
		if ( ! sp_waitlist_product_on( $pid ) || get_post_status( $pid ) !== 'publish' ) return null;
		$label = function_exists( 'sp_store_variant_label' ) ? trim( sp_store_variant_label( $v ) ) : '';
		$title = html_entity_decode( get_the_title( $pid ), ENT_QUOTES );
		return [
			'kind'      => 'product',
			'object_id' => $object_id,
			'parent_id' => $pid,
			'title'     => $title . ( $label !== '' && $label !== 'Default' ? ' (' . $label . ')' : '' ),
			'available' => function_exists( 'sp_store_in_stock' ) && sp_store_in_stock( $v ),
			'url'       => (string) get_permalink( $pid ),
		];
	}

	if ( ( $kind === 'session' || $kind === 'series' ) && function_exists( 'sp_book_get_service' ) ) {
		if ( $kind === 'session' ) {
			$s   = sp_book_get_session( $object_id );
			$svc = $s ? sp_book_get_service( (int) $s['service_id'] ) : null;
			$sid = $object_id;
		} else {
			$svc = sp_book_get_service( $object_id );
			$st  = $svc ? sp_book_series_state( $svc ) : null;
			$sid = $st && $st['lead'] ? (int) $st['lead']['id'] : 0;
		}
		if ( ! $svc || ! sp_waitlist_service_on( $svc ) ) return null;
		$info = $sid ? sp_book_public_session( $sid ) : new WP_Error( 'gone', '' );
		if ( is_wp_error( $info ) ) return null;
		$event = function_exists( 'sp_book_session_event_id' ) ? sp_book_session_event_id( $svc ) : 0;
		return [
			'kind'      => $kind,
			'object_id' => $object_id,
			'parent_id' => (int) $svc['id'],
			'title'     => $info['title'] . ( $kind === 'session' && $info['when'] !== '' ? ' — ' . $info['when'] : '' ),
			'available' => $info['open'] && $info['left'] > 0,
			'open'      => (bool) $info['open'],
			'url'       => $event ? (string) get_permalink( $event ) : ( function_exists( 'bp_calendar_page_url' ) && bp_calendar_page_url() ? bp_calendar_page_url() : home_url( '/' ) ),
		];
	}
	return null;
}


/*--------------------------------------------------------------
# Joining
--------------------------------------------------------------*/

/** Add someone to an item's waitlist. Returns true, or a WP_Error to show them. */
function sp_waitlist_join( string $kind, int $object_id, string $name, string $email ) {
	$item = sp_waitlist_item( $kind, $object_id );
	if ( ! $item ) return new WP_Error( 'gone', 'The waitlist for this isn\'t available.' );
	if ( $item['available'] ) return new WP_Error( 'available', 'Good news: it\'s available right now. Please refresh the page to get it.' );
	if ( $kind !== 'product' && empty( $item['open'] ) ) return new WP_Error( 'closed', 'This can no longer be booked online.' );

	global $wpdb;
	$t = sp_waitlist_table();
	$already = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM $t WHERE kind = %s AND object_id = %d AND email = %s AND status = 'waiting'", $kind, $object_id, $email
	) );
	if ( $already ) return true;   // joining twice is not an error, just not a second row

	$wpdb->insert( $t, [
		'kind' => $kind, 'object_id' => $object_id, 'parent_id' => $item['parent_id'],
		'name' => $name, 'email' => $email, 'status' => 'waiting', 'created_at' => current_time( 'mysql', true ),
	] );
	if ( ! $wpdb->insert_id ) return new WP_Error( 'failed', 'Something went wrong. Please try again.' );
	if ( function_exists( 'site_pulse_log' ) ) site_pulse_log( 'waitlist_join', sprintf( 'Waitlist: %s joined for %s', $name, $item['title'] ) );
	return true;
}

add_action( 'wp_ajax_sp_waitlist_join', 'sp_waitlist_ajax_join' );
add_action( 'wp_ajax_nopriv_sp_waitlist_join', 'sp_waitlist_ajax_join' );
function sp_waitlist_ajax_join(): void {
	nocache_headers();
	// Bots fill every field; people never see this one.
	if ( trim( (string) ( $_POST['website'] ?? '' ) ) !== '' ) wp_send_json_error( [ 'message' => 'Something went wrong. Please try again.' ] );

	$ip  = preg_replace( '/[^0-9a-f:.]/i', '', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	$key = 'sp_waitlist_' . md5( $ip );
	$n   = (int) get_transient( $key );
	if ( $n >= 10 ) wp_send_json_error( [ 'message' => 'Too many sign-ups from this connection. Please try again in an hour.' ] );

	$kind  = sanitize_key( (string) ( $_POST['kind'] ?? '' ) );
	$id    = (int) ( $_POST['id'] ?? 0 );
	$name  = mb_substr( sanitize_text_field( wp_unslash( (string) ( $_POST['name'] ?? '' ) ) ), 0, 150 );
	$email = sanitize_email( wp_unslash( (string) ( $_POST['email'] ?? '' ) ) );
	if ( ! in_array( $kind, [ 'product', 'session', 'series' ], true ) || ! $id ) wp_send_json_error( [ 'message' => 'Something went wrong. Please try again.' ] );
	if ( $name === '' || ! is_email( $email ) ) wp_send_json_error( [ 'message' => 'Please enter your name and a valid email address.' ] );

	$res = sp_waitlist_join( $kind, $id, $name, $email );
	if ( is_wp_error( $res ) ) wp_send_json_error( [ 'message' => $res->get_error_message() ] );
	set_transient( $key, $n + 1, HOUR_IN_SECONDS );
	wp_send_json_success( [ 'message' => sprintf( 'You\'re on the waitlist. We\'ll email %s as soon as it\'s available.', $email ) ] );
}


/*--------------------------------------------------------------
# Notifying
--------------------------------------------------------------*/

/**
 * Something may have freed up: queue the item to be checked once this request is done. Called from
 * the Store's stock changes and Booking's seat releases; cheap, and safe to call many times.
 */
function sp_waitlist_check( string $kind, int $object_id ): void {
	if ( ! $object_id ) return;
	static $hooked = false;
	$GLOBALS['sp_waitlist_pending'][ $kind . ':' . $object_id ] = [ $kind, $object_id ];
	if ( ! $hooked ) {
		$hooked = true;
		add_action( 'shutdown', 'sp_waitlist_process', 5 );
	}
}

/** A booking date freed seats: check that date, or its series when it is sold as one. */
function sp_waitlist_check_session( int $session_id ): void {
	if ( ! function_exists( 'sp_book_get_session' ) ) return;
	$s = sp_book_get_session( $session_id );
	if ( ! $s ) return;
	$svc = sp_book_get_service( (int) $s['service_id'] );
	if ( ! $svc || ! sp_waitlist_service_on( $svc ) ) return;
	if ( sp_book_service_opts( $svc )['series'] ) sp_waitlist_check( 'series', (int) $svc['id'] );
	else sp_waitlist_check( 'session', $session_id );
}

/** At the end of the request: email everyone waiting on each queued item that is available now. */
function sp_waitlist_process(): void {
	$pending = (array) ( $GLOBALS['sp_waitlist_pending'] ?? [] );
	$GLOBALS['sp_waitlist_pending'] = [];
	if ( ! $pending ) return;

	global $wpdb;
	$t = sp_waitlist_table();
	foreach ( $pending as [ $kind, $object_id ] ) {
		// Nobody waiting = no lookups at all (the common case on every stock change).
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM $t WHERE kind = %s AND object_id = %d AND status = 'waiting' ORDER BY id", $kind, $object_id
		), ARRAY_A ) ?: [];
		if ( ! $rows ) continue;
		$item = sp_waitlist_item( $kind, $object_id );
		if ( ! $item || ! $item['available'] ) continue;

		foreach ( $rows as $r ) {
			// Marked first: a slow mail server must never let a second request email them again.
			$claimed = $wpdb->update( $t, [ 'status' => 'notified', 'notified_at' => current_time( 'mysql', true ) ], [ 'id' => (int) $r['id'], 'status' => 'waiting' ] );
			if ( $claimed ) sp_waitlist_email( $r, $item );
		}
		if ( function_exists( 'site_pulse_log' ) ) site_pulse_log( 'waitlist_notified', sprintf( 'Waitlist: emailed %d for %s', count( $rows ), $item['title'] ) );
	}
}

/** The "it's available" email. */
function sp_waitlist_email( array $row, array $item ): bool {
	$biz     = function_exists( 'bp_business_name' ) ? bp_business_name() : get_bloginfo( 'name' );
	$subject = sprintf( 'Available again: %s', $item['title'] );
	$what    = $item['kind'] === 'product' ? 'It\'s back in stock' : 'A spot has opened up';
	$html    = '<p>Hi ' . esc_html( $row['name'] ) . ',</p>'
		. '<p>' . esc_html( $what ) . ': <strong>' . esc_html( $item['title'] ) . '</strong>.</p>'
		. '<p>Everyone on the waitlist is getting this email at the same time, so it\'s first come, first served.</p>'
		. '<p><a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['kind'] === 'product' ? 'Get it now' : 'Book now' ) . '</a></p>'
		. '<p>' . esc_html( $biz ) . '</p>';

	$headers = [ 'Content-Type: text/html; charset=UTF-8' ];
	$reply   = function_exists( 'sp_store_get_setting' ) ? sp_store_get_setting( 'reply_to', '' ) : '';
	if ( is_email( $reply ) ) $headers[] = 'Reply-To: ' . $reply;
	return (bool) wp_mail( $row['email'], $subject, $html, $headers );
}


/*--------------------------------------------------------------
# Site Pulse: list / remove
--------------------------------------------------------------*/

/** Who may see and manage a parent's waitlist: the people who manage that product or offering. */
function sp_waitlist_can_manage( string $parent ): bool {
	$me  = site_pulse_effective_user_id();
	$cap = $parent === 'product' ? 'manage_products' : 'manage_booking_services';
	return site_pulse_user_can( $me, $cap ) || site_pulse_god_can_override();
}

/** Everyone on a product's or offering's waitlists, newest first, with what they're waiting for. */
add_action( 'wp_ajax_site_pulse_waitlist_list', 'sp_waitlist_ajax_list' );
function sp_waitlist_ajax_list(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$parent = sanitize_key( (string) ( $_POST['parent'] ?? '' ) );   // product | service
	$id     = (int) ( $_POST['id'] ?? 0 );
	if ( ! in_array( $parent, [ 'product', 'service' ], true ) || ! $id ) wp_send_json_error( [ 'message' => 'Bad request.' ] );
	if ( ! sp_waitlist_can_manage( $parent ) ) wp_send_json_error( [ 'message' => 'You do not have permission to see this waitlist.' ] );

	global $wpdb;
	$kinds = $parent === 'product' ? "'product'" : "'session','series'";
	$rows  = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM " . sp_waitlist_table() . " WHERE kind IN ($kinds) AND parent_id = %d ORDER BY status = 'waiting' DESC, id DESC LIMIT 500", $id
	), ARRAY_A ) ?: [];

	$labels = [];
	$out    = [];
	foreach ( $rows as $r ) {
		$k = $r['kind'] . ':' . $r['object_id'];
		if ( ! isset( $labels[ $k ] ) ) {
			if ( $r['kind'] === 'product' ) {
				$v = function_exists( 'sp_store_get_variant' ) ? sp_store_get_variant( (int) $r['object_id'] ) : null;
				$l = $v ? trim( sp_store_variant_label( $v ) ) : '';
				$labels[ $k ] = $l === '' || $l === 'Default' ? '' : $l;
			} elseif ( $r['kind'] === 'session' ) {
				$s = sp_book_get_session( (int) $r['object_id'] );
				$labels[ $k ] = $s ? sp_book_session_when( $s ) : 'A date no longer on the schedule';
			} else {
				$labels[ $k ] = 'All dates';
			}
		}
		$out[] = [
			'id'       => (int) $r['id'],
			'what'     => $labels[ $k ],
			'name'     => (string) $r['name'],
			'email'    => (string) $r['email'],
			'status'   => (string) $r['status'],
			'joined'   => wp_date( 'M j, Y', strtotime( $r['created_at'] . ' UTC' ) ),
			'notified' => $r['notified_at'] ? wp_date( 'M j, Y', strtotime( $r['notified_at'] . ' UTC' ) ) : '',
		];
	}
	wp_send_json_success( [ 'rows' => $out ] );
}

add_action( 'wp_ajax_site_pulse_waitlist_remove', 'sp_waitlist_ajax_remove' );
function sp_waitlist_ajax_remove(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . sp_waitlist_table() . " WHERE id = %d", (int) ( $_POST['id'] ?? 0 ) ), ARRAY_A );
	if ( ! $row ) wp_send_json_error( [ 'message' => 'That person is no longer on the waitlist.' ] );
	if ( ! sp_waitlist_can_manage( $row['kind'] === 'product' ? 'product' : 'service' ) ) wp_send_json_error( [ 'message' => 'You do not have permission to change this waitlist.' ] );
	$wpdb->delete( sp_waitlist_table(), [ 'id' => (int) $row['id'] ] );
	wp_send_json_success( [ 'message' => 'Removed from the waitlist.' ] );
}
