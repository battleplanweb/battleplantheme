<?php
/* Battle Plan Web Design — Site Pulse: Booking Price Options

/*--------------------------------------------------------------
One class or event, several things to buy: a retreat sold as a king bed, a sofa
bed or a bunk, each at its own price. The service keeps ONE base price; an
option ADDS to it.

  services.meta.options = [
    { id, name, limit, prices: [ { people, add, note }, … ] }, …
  ]

  limit    how many of the option exist on each date (one king bed). 0 = no limit
           of its own; only the service's seats hold it back.
  people   how many guests that price covers. It takes that many seats, and all of
           an option's prices share its limit: the king bed sold to one guest is
           not there to be sold to two.
  add      cents added ONCE to the base price (after the per-day multiplication an
           event may have), for the whole choice, however many people share it.

A CHOICE is one option at one price, keyed "optionid:people" — that key is what
the cart line, the order line and the booking store (option_key), next to a
snapshot of its wording (bookings.option_label), so renaming or removing an
option never rewrites what someone already bought.

A quantity is how many of the choice; seats = quantity × people.

Session-mode services only (Class, Event): nothing else is sold on the website.
--------------------------------------------------------------*/

if ( ! defined( 'ABSPATH' ) ) exit;


/*--------------------------------------------------------------
# Saving
--------------------------------------------------------------*/

/** The options the form sent, cleaned — or a WP_Error saying what needs fixing. */
function sp_book_options_from_json( string $json ) {
	$raw  = json_decode( $json, true );
	$out  = [];
	$used = [];
	foreach ( array_slice( is_array( $raw ) ? $raw : [], 0, 40 ) as $o ) {
		if ( ! is_array( $o ) ) continue;
		$name   = mb_substr( sanitize_text_field( (string) ( $o['name'] ?? '' ) ), 0, 120 );
		$prices = [];
		$typed  = false;
		foreach ( array_slice( (array) ( $o['prices'] ?? [] ), 0, 20 ) as $p ) {
			$people = max( 1, min( 20, (int) ( $p['people'] ?? 1 ) ) );
			$add    = trim( (string) ( $p['add'] ?? '' ) );
			$note   = mb_substr( sanitize_text_field( (string) ( $p['note'] ?? '' ) ), 0, 160 );
			if ( $add !== '' || $note !== '' ) $typed = true;
			if ( isset( $prices[ $people ] ) ) {
				return new WP_Error( 'options', sprintf( 'The price option “%s” has two prices for %s. Change one of them.', $name, $people === 1 ? '1 person' : $people . ' people' ) );
			}
			$prices[ $people ] = [ 'people' => $people, 'add' => max( 0, sp_book_cents( $add ) ), 'note' => $note ];
		}
		if ( $name === '' ) {
			if ( ! $typed ) continue;   // an empty card left on the form
			return new WP_Error( 'options', 'Give every price option a name.' );
		}
		if ( ! $prices ) $prices[1] = [ 'people' => 1, 'add' => 0, 'note' => '' ];
		ksort( $prices );

		$id = substr( preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $o['id'] ?? '' ) ) ), 0, 12 );
		while ( $id === '' || isset( $used[ $id ] ) ) $id = strtolower( wp_generate_password( 8, false ) );
		$used[ $id ] = true;

		$out[] = [ 'id' => $id, 'name' => $name, 'limit' => max( 0, (int) ( $o['limit'] ?? 0 ) ), 'prices' => array_values( $prices ) ];
	}
	return $out;
}


/*--------------------------------------------------------------
# Reading
--------------------------------------------------------------*/

/** A service's options ([] = one price for everyone, the usual case). */
function sp_book_options( array $service ): array {
	if ( isset( $service['mode'] ) && $service['mode'] !== 'session' ) return [];
	return sp_book_service_opts( $service )['options'];
}

/** How many people a choice key covers. Read from the key itself, so it works for a removed option. */
function sp_book_option_people( string $key ): int {
	return $key === '' ? 1 : max( 1, (int) ( explode( ':', $key )[1] ?? 1 ) );
}

/**
 * Every choice a service sells, priced, in form order:
 * key · option_id · name · people · who · label · note · limit · full_cents · cents · checkout.
 * `cents` is what is paid now (a deposit is per person); `full_cents` is the whole price.
 */
function sp_book_option_list( array $service ): array {
	$options = sp_book_options( $service );
	if ( ! $options ) return [];
	$base    = sp_book_service_price_cents( $service );
	$pay     = (string) ( $service['requires_payment'] ?? 'none' );
	$out     = [];
	foreach ( $options as $o ) {
		$several = count( $o['prices'] ) > 1;
		foreach ( $o['prices'] as $p ) {
			$people = (int) $p['people'];
			$full   = $base + (int) $p['add'];
			$cents  = $pay === 'deposit' ? (int) ( $service['deposit_cents'] ?? 0 ) * $people : $full;
			$who    = $several || $people > 1 ? ( $people === 1 ? '1 person' : $people . ' people' ) : '';
			$key    = $o['id'] . ':' . $people;
			$out[ $key ] = [
				'key'        => $key,
				'option_id'  => (string) $o['id'],
				'name'       => (string) $o['name'],
				'people'     => $people,
				'who'        => $who,
				'label'      => $o['name'] . ( $who !== '' ? ' (' . $who . ')' : '' ),
				'note'       => (string) $p['note'],
				'limit'      => (int) $o['limit'],
				'full_cents' => $full,
				'cents'      => max( 0, $cents ),
				'checkout'   => $pay !== 'none' && $cents > 0,
			];
		}
	}
	return $out;
}

/** One choice by key, or null. */
function sp_book_option( array $service, string $key ): ?array {
	return $key === '' ? null : ( sp_book_option_list( $service )[ $key ] ?? null );
}

/** A booking's option as read back: "King bed (2 people)", with "× 2" when more than one was booked. */
function sp_book_option_qty_label( array $booking ): string {
	$n = intdiv( max( 1, (int) $booking['party_size'] ), sp_book_option_people( (string) $booking['option_key'] ) );
	return $booking['option_label'] . ( $n > 1 ? ' × ' . $n : '' );
}

/** The lowest full price a service is sold at: its base price, or its cheapest option. */
function sp_book_price_from( array $service ): int {
	$list = sp_book_option_list( $service );
	return $list ? min( array_column( $list, 'full_cents' ) ) : sp_book_service_price_cents( $service );
}


/*--------------------------------------------------------------
# What's left
--------------------------------------------------------------*/

/** How many of each option are taken on a date: [ option id => count ]. Live holds count. */
function sp_book_options_taken( int $session_id ): array {
	global $wpdb;
	[ $active_sql, $params ] = sp_book_active_sql();
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT option_key, SUM(party_size) AS people FROM " . sp_book_table( 'bookings' ) . "
		 WHERE session_id = %d AND option_key <> '' AND $active_sql GROUP BY option_key",
		array_merge( [ $session_id ], $params )
	), ARRAY_A ) ?: [];
	$out = [];
	foreach ( $rows as $r ) {
		$id = explode( ':', (string) $r['option_key'] )[0];
		$out[ $id ] = ( $out[ $id ] ?? 0 ) + (int) ceil( (int) $r['people'] / sp_book_option_people( (string) $r['option_key'] ) );
	}
	return $out;
}

/**
 * sp_book_option_list() with `max`: how many of each choice can still be booked. $sessions is the one
 * date, or every upcoming date of a series (the tightest decides); $left is the seats left there.
 */
function sp_book_option_choices( array $service, array $sessions, int $left ): array {
	$list = sp_book_option_list( $service );
	if ( ! $list ) return [];
	$taken = [];
	if ( array_filter( array_column( $list, 'limit' ) ) ) foreach ( $sessions as $s ) {
		foreach ( sp_book_options_taken( (int) $s['id'] ) as $id => $n ) $taken[ $id ] = max( $taken[ $id ] ?? 0, $n );
	}
	foreach ( $list as &$c ) {
		$max = intdiv( max( 0, $left ), $c['people'] );
		if ( $c['limit'] ) $max = min( $max, max( 0, $c['limit'] - ( $taken[ $c['option_id'] ] ?? 0 ) ) );
		$c['max'] = min( 10, $max );
	}
	unset( $c );
	return $list;
}

/**
 * Seats left as a customer sees them: 0 once no choice can be booked, even if seats remain (every bed
 * is sold). A service without options keeps its plain seat count.
 */
function sp_book_left_with_options( array $service, array $sessions, int $left ): int {
	if ( $left <= 0 || ! sp_book_options( $service ) ) return max( 0, $left );
	return array_filter( array_column( sp_book_option_choices( $service, $sessions, $left ), 'max' ) ) ? $left : 0;
}


/*--------------------------------------------------------------
# The limit, enforced while claiming
--------------------------------------------------------------*/

/**
 * Hold a date's options still while one claim counts and inserts, so two people can't both get the
 * last king bed. Returns the lock name for sp_book_option_unlock(), or a WP_Error.
 * Only an option with a limit needs it; seats have their own atomic UPDATE.
 */
function sp_book_option_lock( array $choice, int $session_id, int $seats ) {
	global $wpdb;
	// Lock names are server-wide, so this one carries the site's own database and table.
	$name = 'sp_book_opt_' . substr( md5( DB_NAME . sp_book_table( 'sessions' ) ), 0, 12 ) . '_' . $session_id;
	// '0' = someone else held it for the whole wait.
	if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) ) === '0' ) {
		return new WP_Error( 'slot_taken', 'That booking could not be saved. Please try again.' );
	}
	$want = (int) ceil( $seats / $choice['people'] );
	$left = max( 0, $choice['limit'] - ( sp_book_options_taken( $session_id )[ $choice['option_id'] ] ?? 0 ) );
	if ( $want > $left ) {
		sp_book_option_unlock( $name );
		return new WP_Error( 'option_full', $left
			? sprintf( 'Sorry, only %d left of “%s”.', $left, $choice['name'] )
			: sprintf( 'Sorry, “%s” is sold out.', $choice['name'] ) );
	}
	return $name;
}

function sp_book_option_unlock( string $name ): void {
	global $wpdb;
	if ( $name !== '' ) $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
}


/*--------------------------------------------------------------
# Website
--------------------------------------------------------------*/

/** The options as the booking window (and the staff New Booking form) read them. */
function sp_book_option_public( array $choices ): array {
	$money = static fn( int $c ): string => $c ? '$' . number_format( $c / 100, 2 ) : 'Free';
	return array_values( array_map( static fn( $c ) => [
		'key'      => $c['key'],
		'name'     => $c['name'],
		'who'      => $c['who'],
		'label'    => $c['label'],
		'note'     => $c['note'],
		'cents'    => $c['cents'],
		'price'    => $money( $c['checkout'] ? $c['cents'] : $c['full_cents'] ),
		'full'     => $money( $c['full_cents'] ),
		'checkout' => $c['checkout'],
		'max'      => (int) ( $c['max'] ?? 0 ),
	], $choices ) );
}

/** An event page's price list, or '' when the service has one price. */
function sp_book_option_prices_html( array $service ): string {
	$list = sp_book_option_list( $service );
	if ( ! $list ) return '';
	$out = '<ul class="event-booking-list event-booking-options">';
	foreach ( $list as $c ) {
		$out .= '<li class="event-booking-row"><div class="event-booking-when">' . esc_html( $c['label'] )
			. ( $c['note'] !== '' ? '<div class="event-booking-note">' . esc_html( $c['note'] ) . '</div>' : '' ) . '</div>'
			. '<strong>' . ( $c['full_cents'] ? '$' . esc_html( number_format( $c['full_cents'] / 100, 2 ) ) : 'Free' ) . '</strong></li>';
	}
	return $out . '</ul>';
}
