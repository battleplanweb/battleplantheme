<?php
/* Battle Plan Web Design — Site Pulse: Store Checkout

/*--------------------------------------------------------------
The money path: cart -> Stripe Checkout Session -> webhook -> paid order.

NO STRIPE SDK, NO COMPOSER. Everything here is wp_remote_post() against Stripe's
REST API and one hash_hmac() for the webhook signature — the same approach the
Web Push module takes with payload-less VAPID. A payment library is the single
most consequential thing that could rot on a site nobody is watching, so there
isn't one.

WE ARE NOT THE MERCHANT. Each client's own standalone Stripe account takes the
money directly (not Connect), so there is no platform balance, no KYC and no
liability here. Card data never touches this server: Checkout is a redirect to
Stripe, which keeps every site in the fleet at SAQ-A.

THE ORDER EXISTS BEFORE THE PAYMENT. A `pending` order is written and its stock
reserved BEFORE the customer is sent to Stripe. That ordering is deliberate:
  - stock is reserved at the only moment worth reserving it, when somebody is
    actually paying, and for minutes rather than days
  - the webhook has a row to find, so it only ever flips a status — it never has
    to invent an order out of a payload, which is where duplicates come from
  - an abandoned checkout is visible as a pending order rather than as nothing

THE WEBHOOK IS AUTHORITATIVE, THE RETURN PAGE IS A SAFETY NET. A customer can
close the tab before the redirect, and Stripe's delivery can be slow or out of
order, so the return page also verifies the session directly and settles the
order if the webhook has not arrived. Both routes run through the same function
and the same idempotency guard, so whichever gets there first wins and the other
is a no-op.

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Settings & Keys
# Stripe API
# Totals, Shipping & Tax
# Starting a Checkout
# Settling an Order
# Refunds
# Webhook
# Return Page
# Sweeper
--------------------------------------------------------------*/

if ( ! defined( 'ABSPATH' ) ) exit;


/*--------------------------------------------------------------
# Settings & Keys
--------------------------------------------------------------*/

/**
 * Live or test — DERIVED from the key, never stored separately.
 *
 * Stripe keys announce their own mode (sk_test_ / sk_live_, rk_test_ / rk_live_), so a
 * mode setting alongside them could only ever be a second source of truth that
 * disagrees with the first. Nobody has to remember to flip a switch, and "test keys
 * running in live mode" is not a state this can get into.
 */
function sp_store_stripe_mode(): string {
	return strpos( sp_store_stripe_secret(), '_live_' ) !== false ? 'live' : 'test';
}

/**
 * The secret key for the current mode.
 *
 * Normally the AES-256-GCM encrypted setting. A wp-config constant overrides it, which
 * is there for two real cases: testing before the settings screen exists, and a client
 * whose policy keeps payment credentials out of the database entirely. A constant is
 * also the only form of this secret that survives a database dump going somewhere it
 * should not.
 */
function sp_store_stripe_secret(): string {
	if ( defined( 'BP_STORE_STRIPE_SECRET' ) && BP_STORE_STRIPE_SECRET ) {
		return (string) BP_STORE_STRIPE_SECRET;
	}
	return sp_store_get_secret( 'stripe_secret' );
}

function sp_store_stripe_webhook_secret(): string {
	if ( defined( 'BP_STORE_STRIPE_WEBHOOK_SECRET' ) && BP_STORE_STRIPE_WEBHOOK_SECRET ) {
		return (string) BP_STORE_STRIPE_WEBHOOK_SECRET;
	}
	return sp_store_get_secret( 'stripe_webhook' );
}

/** Is checkout actually usable? Everything customer-facing gates on this. */
function sp_store_stripe_ready(): bool {
	return sp_store_stripe_secret() !== '';
}

/**
 * The publishable key. Only the on-site (embedded) checkout uses it — the hosted
 * redirect runs nothing of Stripe's in the browser. Not a secret, so a plain setting.
 */
function sp_store_stripe_publishable(): string {
	$key = defined( 'BP_STORE_STRIPE_PUBLISHABLE' ) && BP_STORE_STRIPE_PUBLISHABLE
		? (string) BP_STORE_STRIPE_PUBLISHABLE
		: trim( sp_store_get_setting( 'stripe_publishable', '' ) );
	return strpos( $key, 'pk_' ) === 0 ? $key : '';
}

/**
 * Does the shopper pay inside our checkout page rather than on Stripe's?
 *
 * Fails back to the hosted redirect, never to a broken page: no publishable key, or
 * one whose mode disagrees with the secret key (pk_test_ beside rk_live_), means the
 * redirect — which needs only the secret key and is known to work.
 */
function sp_store_stripe_embedded(): bool {
	if ( sp_store_get_setting( 'stripe_checkout_style', 'embedded' ) !== 'embedded' ) return false;
	$pk = sp_store_stripe_publishable();
	if ( $pk === '' ) return false;
	return ( strpos( $pk, 'pk_live_' ) === 0 ) === ( sp_store_stripe_mode() === 'live' );
}

/**
 * How tax is worked out. Left as a per-install setting rather than a build-time
 * decision because the honest answer differs per client:
 *   none    no tax added (a client under their state's threshold, or tax-inclusive pricing)
 *   flat    one percentage, the right answer for a single-state seller — free, and no dependency
 *   stripe  Stripe Tax: real nexus and rate handling, billed per transaction. The only
 *           sane answer once a client sells across state lines, and not worth its cost
 *           before that.
 */
function sp_store_tax_mode(): string {
	$mode = sp_store_get_setting( 'tax_mode', 'none' );
	// 'stripe' was the old name for this, from when Stripe was the only processor.
	// Any site that saved it keeps working rather than silently dropping to no tax.
	if ( $mode === 'stripe' ) $mode = 'provider';
	return in_array( $mode, [ 'none', 'flat', 'provider' ], true ) ? $mode : 'none';
}

/** Flat tax rate as a percentage, e.g. 8.25. Only consulted in 'flat' mode. */
function sp_store_flat_tax_rate(): float {
	return max( 0, min( 100, (float) sp_store_get_setting( 'tax_flat_rate', '0' ) ) );
}

/** The URL that starts a checkout. Its existence is what enables the cart's button. */
/**
 * Where the cart's checkout button goes: OUR page, not the processor.
 *
 * It used to post straight to an endpoint that redirected to Stripe. The store
 * now collects the address, offers the postage and works out the tax itself, so
 * there is a page in between — and it is the only thing that makes an embedded
 * processor possible at all, since an iframe needs somewhere to mount.
 */
function sp_store_checkout_url(): string {
	if ( ! sp_store_provider_ready() ) return '';
	return sp_store_checkout_page_url();
}


/*--------------------------------------------------------------
# Stripe API
--------------------------------------------------------------*/

/**
 * One call to Stripe. Form-encoded, as its API expects.
 *
 * $idempotency is passed on anything that CREATES something. Stripe then guarantees a
 * retried request returns the original object instead of making a second one, which is
 * what stops a customer who double-clicks paying twice.
 */
function sp_store_stripe( string $method, string $path, array $params = [], string $idempotency = '' ) {
	$secret = sp_store_stripe_secret();
	if ( $secret === '' ) {
		return new WP_Error( 'sp_store_no_key', 'Stripe is not configured for this site yet.' );
	}

	$args = [
		'method'  => strtoupper( $method ),
		'timeout' => 20,
		'headers' => [
			'Authorization'  => 'Bearer ' . $secret,
			'Content-Type'   => 'application/x-www-form-urlencoded',
			// Pinning the API version means Stripe changing a default cannot alter this
			// site's behaviour on a random Tuesday.
			'Stripe-Version' => '2024-06-20',
		],
	];
	if ( $idempotency !== '' ) $args['headers']['Idempotency-Key'] = $idempotency;
	if ( $params ) $args['body'] = http_build_query( $params, '', '&' );

	$res = wp_remote_request( 'https://api.stripe.com/v1/' . ltrim( $path, '/' ), $args );
	if ( is_wp_error( $res ) ) return $res;

	$code = (int) wp_remote_retrieve_response_code( $res );
	$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );

	if ( $code >= 200 && $code < 300 ) return is_array( $body ) ? $body : [];

	$message = (string) ( $body['error']['message'] ?? 'Stripe returned an unexpected error.' );
	error_log( 'sp_store stripe ' . $path . ' ' . $code . ': ' . $message );
	return new WP_Error( 'sp_store_stripe', $message, [ 'status' => $code ] );
}


/*--------------------------------------------------------------
# Totals, Shipping & Tax
--------------------------------------------------------------*/

/**
 * The shipping options offered at checkout, from the client's own rate table.
 *
 * Returned in Stripe's shipping_options shape so Checkout can present them and collect
 * the choice — which also means the address form, its validation and the rate picker
 * are all Stripe's problem rather than three more things to maintain here.
 */
/**
 * The shared shipping rates, in the shape Stripe Checkout wants.
 *
 * The MATCHING lives in sp_store_shipping_rates_for(); this only translates. When
 * the two were one function, the rates existed solely as a Stripe payload and
 * nothing else in the store could find out what postage cost.
 */
function sp_store_shipping_options( array $lines ): array {
	$options = [];

	foreach ( sp_store_shipping_rates_for( $lines ) as $rate ) {
		$options[] = [
			'shipping_rate_data' => [
				'type'         => 'fixed_amount',
				'display_name' => $rate['name'],
				'fixed_amount' => [
					'amount'   => $rate['amount_cents'],
					'currency' => strtolower( sp_store_currency() ),
				],
			],
		];

		// Stripe accepts at most five.
		if ( count( $options ) === 5 ) break;
	}

	return $options;
}


/** Build Stripe line_items straight from the cart. Prices are ad-hoc, so no Stripe catalog to sync. */
function sp_store_line_items( array $lines ): array {
	$items    = [];
	$currency = strtolower( sp_store_currency() );

	foreach ( $lines as $line ) {
		$name = $line['title'];
		if ( $line['variant'] !== '' && $line['variant'] !== 'Default' ) {
			$name .= ' — ' . $line['variant'];
		}

		$product_data = [ 'name' => mb_substr( $name, 0, 250 ) ];
		if ( ( $line['note'] ?? '' ) !== '' ) $product_data['description'] = mb_substr( $line['note'], 0, 250 );
		if ( $line['image'] !== '' ) $product_data['images'] = [ $line['image'] ];

		$item = [
			'quantity'   => (int) $line['qty'],
			'price_data' => [
				'currency'     => $currency,
				'unit_amount'  => (int) $line['unit_cents'],
				'product_data' => $product_data,
			],
		];

		if ( sp_store_tax_mode() === 'provider' ) {
			$item['price_data']['tax_behavior'] = 'exclusive';
		}

		$items[] = $item;
	}

	return $items;
}


/*--------------------------------------------------------------
# Starting a Checkout
--------------------------------------------------------------*/

add_action( 'wp_ajax_sp_store_checkout', 'sp_store_start_checkout' );
add_action( 'wp_ajax_nopriv_sp_store_checkout', 'sp_store_start_checkout' );

/**
 * Turn the cart into a pending order, reserve its stock, and send the customer to
 * Stripe. A GET that redirects, because it is reached by clicking a link in the cart
 * drawer and its whole job is to hand off to another origin.
 */
/**
 * Begin checkout: reserve stock, open a pending order, hand off to the provider.
 *
 * Deliberately knows NOTHING about Stripe. Everything above the handoff is the
 * same whoever takes the money; everything below it is the provider's business.
 */
function sp_store_start_checkout(): void {
	if ( ! sp_commerce_active() || ! sp_store_provider_ready() ) {
		wp_die( 'Checkout is not available on this site yet.', 'Checkout', [ 'response' => 503 ] );
	}

	// An embedded processor needs our checkout page to mount in, so an old link to
	// this endpoint goes there instead — before any stock is reserved.
	if ( sp_store_provider_shape() === 'embedded' ) {
		wp_safe_redirect( sp_store_checkout_page_url() );
		exit;
	}

	$cart = sp_store_current_cart();
	if ( ! $cart ) sp_store_checkout_bail( 'Your cart has expired.' );

	$lines = sp_store_cart_lines( (int) $cart['id'] );
	if ( ! $lines ) sp_store_checkout_bail( 'Your cart is empty.' );

	// ---- Reserve the stock FIRST. If the last shirt has gone since it was added to the
	// cart, the customer is told here rather than after paying for it.
	$reserved = [];
	foreach ( $lines as $line ) {
		if ( ( $line['kind'] ?? 'product' ) !== 'product' ) continue;     // seats are held once the order exists
		if ( sp_store_commit_stock( (int) $line['variant_id'], (int) $line['qty'] ) ) {
			$reserved[ (int) $line['variant_id'] ] = (int) $line['qty'];
			continue;
		}
		// Give back whatever this attempt already took before bailing out. A partial
		// reservation left behind would take real stock off sale for nothing.
		foreach ( $reserved as $variant_id => $qty ) {
			sp_store_release_stock( $variant_id, $qty );
		}
		sp_store_checkout_bail( sprintf(
			'Sorry — "%s" sold out while it was in your cart. Please remove it and try again.',
			$line['title']
		) );
	}

	// ---- The order, pending, before the payment exists.
	$order_id = sp_store_create_pending_order( $cart, $lines );
	if ( ! $order_id ) {
		foreach ( $reserved as $variant_id => $qty ) sp_store_release_stock( $variant_id, $qty );
		sp_store_checkout_bail( 'We could not start your order. Please try again.' );
	}
	if ( function_exists( 'sp_store_bookings_hold' ) ) {
		$held = sp_store_bookings_hold( $order_id, (string) $cart['email'], '' );
		if ( is_wp_error( $held ) ) {
			sp_store_cancel_pending_order( $order_id, $held->get_error_message() );
			sp_store_checkout_bail( $held->get_error_message() );
		}
	}

	// ---- Hand off.
	$payment = sp_store_begin_payment( $order_id );
	if ( is_wp_error( $payment ) ) {
		sp_store_cancel_pending_order( $order_id, $payment->get_error_message() );
		sp_store_checkout_bail( $payment->get_error_message() );
	}

	// An embedded provider has no URL to send anyone to — its fields mount into a
	// page of ours. Until the on-site checkout exists there is nowhere to put them,
	// so say so plainly rather than redirecting to nothing.
	if ( ( $payment['shape'] ?? 'redirect' ) !== 'redirect' ) {
		sp_store_cancel_pending_order( $order_id, 'No on-site checkout page for an embedded provider yet.' );
		sp_store_checkout_bail( 'This store is mid-setup and cannot take payment yet.' );
	}

	wp_redirect( (string) $payment['url'] );
	exit;
}

/**
 * Stripe's handoff: a Checkout Session, returned as a URL to send the shopper to.
 *
 * Everything Stripe-shaped lives here. Note what it still delegates to Stripe —
 * shipping choices and, optionally, tax. Once the on-site checkout lands, those
 * move to the store side and this will be handed a total that is already final.
 */
function sp_store_stripe_begin( int $order_id ) {
	$order = sp_store_get_order( $order_id );
	if ( ! $order ) return new WP_Error( 'sp_store_stripe', 'That order no longer exists.' );

	$cart  = sp_store_current_cart();
	$lines = $cart ? sp_store_cart_lines( (int) $cart['id'] ) : [];
	if ( ! $lines ) return new WP_Error( 'sp_store_stripe', 'Your cart is empty.' );

	$params = [
		'mode'                 => 'payment',
		'line_items'           => sp_store_line_items( $lines ),
		'client_reference_id'  => $order['number'],
		'metadata'             => [ 'order_id' => $order_id, 'order_number' => $order['number'] ],
		'payment_intent_data'  => [ 'metadata' => [ 'order_id' => $order_id, 'order_number' => $order['number'] ] ],
		'success_url'          => add_query_arg(
			[ 'session_id' => '{CHECKOUT_SESSION_ID}' ],
			sp_store_thanks_url( (string) $order['number'] )
		),
		'cancel_url'           => home_url( '/' ),
		// Expire the hold in about half an hour: long enough to go and find a card, short
		// enough that an abandoned checkout is not sitting on stock all afternoon.
		// 35 rather than 30 because Stripe REJECTS anything less than 30 minutes ahead,
		// and a few seconds of clock skew between here and Stripe would make exactly 30 fail.
		'expires_at'           => time() + 35 * MINUTE_IN_SECONDS,
		'allow_promotion_codes' => sp_store_get_setting( 'allow_promo_codes', '' ) === '1' ? 'true' : 'false',
	];

	if ( $cart['email'] !== '' ) $params['customer_email'] = $cart['email'];

	// Shipping and tax are what OUR checkout already worked out and stored on the order,
	// not a second round of choices at Stripe. Re-offering every rate there made the
	// customer pick postage twice (and could charge a different one), and a flat tax
	// shown on our page was never sent at all. The address is already on the order, so
	// Stripe is not asked to collect it again.
	if ( (int) $order['shipping_cents'] > 0 || $order['ship_address1'] !== '' ) {
		$params['shipping_options'] = [ [
			'shipping_rate_data' => [
				'type'         => 'fixed_amount',
				'display_name' => mb_substr( (string) ( $order['shipping_method'] ?: 'Shipping' ), 0, 100 ),
				'fixed_amount' => [ 'amount' => (int) $order['shipping_cents'], 'currency' => strtolower( sp_store_currency() ) ],
			],
		] ];
	} elseif ( ! $order['ship_address1'] && sp_store_lines_need_shipping( $lines ) ) {
		// An older path that reached here without our checkout page: let Stripe ask.
		$shipping = sp_store_shipping_options( $lines );
		if ( $shipping ) {
			$params['shipping_options']            = $shipping;
			$params['shipping_address_collection'] = [ 'allowed_countries' => [ 'US' ] ];
		}
	}

	if ( sp_store_tax_mode() === 'flat' && (int) $order['tax_cents'] > 0 ) {
		$params['line_items'][] = [
			'quantity'   => 1,
			'price_data' => [
				'currency'     => strtolower( sp_store_currency() ),
				'unit_amount'  => (int) $order['tax_cents'],
				'product_data' => [ 'name' => 'Sales tax' ],
			],
		];
	}

	// The service fee, worked out with the rest of the quote and stored on the order.
	// Marked non-taxable for Stripe Tax: it is charged on the goods, and the flat-rate
	// tax above was already computed without it. A renewing membership's share is split
	// off below into a recurring line of its own, so every renewal carries it too.
	$fee       = (int) $order['fee_card_cents'] + (int) $order['fee_platform_cents'];
	$fee_renew = (int) $order['fee_renew_card_cents'] + (int) $order['fee_renew_platform_cents'];
	$fee_line  = static function ( int $cents ): array {
		$product = [ 'name' => 'Service fee' ];
		if ( sp_store_tax_mode() === 'provider' ) $product['tax_code'] = 'txcd_00000000';
		return [
			'quantity'   => 1,
			'price_data' => [
				'currency'     => strtolower( sp_store_currency() ),
				'unit_amount'  => $cents,
				'product_data' => $product,
			],
		];
	};
	$fee_index = null;
	if ( $fee > 0 ) {
		$params['line_items'][] = $fee_line( $fee );
		$fee_index = array_key_last( $params['line_items'] );
	}

	if ( sp_store_tax_mode() === 'provider' ) {
		$params['automatic_tax'] = [ 'enabled' => 'true' ];
	}

	// ---- A renewing membership in the cart makes this a SUBSCRIPTION checkout. Its line
	// becomes a recurring price; anything else rides along as a one-off on the first
	// invoice. sp_member_checkout_problem() has already refused carts this cannot carry
	// (posted items — a subscription checkout cannot offer shipping — or two renewals).
	// payment_intent_data is a payment-mode parameter and Stripe rejects it here, so the
	// order ids travel on the subscription instead, where the renewals can find them.
	if ( function_exists( 'sp_member_product_interval' ) ) {
		$renews = false;
		foreach ( $lines as $i => $line ) {
			$interval = sp_member_product_interval( (int) $line['product_id'] );
			if ( $interval === '' || ! isset( $params['line_items'][ $i ] ) ) continue;
			$params['line_items'][ $i ]['price_data']['recurring'] = [ 'interval' => $interval ];
			$params['line_items'][ $i ]['quantity'] = 1;
			$renews = true;
			$interval_used = $interval;
		}
		if ( $renews && $fee_renew > 0 && $fee_index !== null ) {
			// The membership's share of the fee renews with it; whatever is left (the fee on
			// anything else in the cart) stays a one-off on the first invoice.
			$once = $fee - $fee_renew;
			if ( $once > 0 ) $params['line_items'][ $fee_index ]['price_data']['unit_amount'] = $once;
			else unset( $params['line_items'][ $fee_index ] );
			$recurring = $fee_line( $fee_renew );
			$recurring['price_data']['recurring'] = [ 'interval' => $interval_used ];
			$params['line_items'][] = $recurring;
			$params['line_items'] = array_values( $params['line_items'] );
		}
		if ( $renews ) {
			$params['mode'] = 'subscription';
			unset( $params['payment_intent_data'], $params['shipping_options'], $params['shipping_address_collection'] );
			$params['subscription_data'] = [ 'metadata' => [ 'order_id' => $order_id, 'order_number' => $order['number'] ] ];
		}
	}

	// Embedded Checkout: the same session, mounted in our page. Stripe takes one
	// return_url in place of success/cancel, and sends the top window there once paid,
	// so the return page's session_id safety net works exactly as it does for the redirect.
	$embedded = sp_store_stripe_embedded();
	if ( $embedded ) {
		$params['ui_mode']    = 'embedded';
		$params['return_url'] = $params['success_url'];
		unset( $params['success_url'], $params['cancel_url'] );
	}

	// The order number as the idempotency key: a double-click makes one session, not two.
	$session = sp_store_stripe( 'POST', 'checkout/sessions', $params, 'order-' . $order['number'] );
	if ( is_wp_error( $session ) ) return $session;

	if ( $embedded && empty( $session['client_secret'] ) ) {
		return new WP_Error( 'sp_store_stripe', 'Stripe did not return a payment form for this order.' );
	}

	global $wpdb;
	$wpdb->update( sp_store_table( 'orders' ), [
		'provider'          => 'stripe',
		'provider_checkout' => sp_store_checkout_guard( (string) ( $session['id'] ?? '' ) ),
		'updated_at'        => current_time( 'mysql', true ),
	], [ 'id' => $order_id ] );

	if ( $embedded ) {
		return [ 'config' => [
			'provider'      => 'stripe',
			'key'           => sp_store_stripe_publishable(),
			'client_secret' => (string) $session['client_secret'],
		] ];
	}

	return [ 'url' => (string) $session['url'] ];
}


/** Send the customer back to the shop with something readable. */
function sp_store_checkout_bail( string $message ): void {
	wp_safe_redirect( add_query_arg(
		'sp_store_error', rawurlencode( $message ),
		sp_store_shop_url()
	) );
	exit;
}

/** Read one order. */
function sp_store_get_order( int $order_id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . sp_store_table( 'orders' ) . " WHERE id = %d", $order_id
	), ARRAY_A );
	return $row ?: null;
}

function sp_store_get_order_by_number( string $number ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . sp_store_table( 'orders' ) . " WHERE number = %s", $number
	), ARRAY_A );
	return $row ?: null;
}

/**
 * Write the pending order and its line snapshots.
 *
 * Every line copies the name, variant, SKU and price as they are NOW. Renaming or
 * deleting a product next year must not rewrite what somebody bought today.
 */
/**
 * Open a pending order.
 *
 * @param array $quote   A sp_store_quote() result. The order stores THESE amounts,
 *                       and the processor is later told to collect exactly the
 *                       stored total — so what is charged is what was computed
 *                       here, server-side, and never a figure from the browser.
 * @param array $address Validated shipping address, or [] when nothing ships.
 */
function sp_store_create_pending_order( array $cart, array $lines, array $quote = [], array $address = [] ): int {
	global $wpdb;

	$now   = current_time( 'mysql', true );
	$count = 0;
	foreach ( $lines as $line ) $count += $line['qty'];

	// No quote passed means an older call path that let the processor total the
	// order up. Price it here instead, so an order row is never written without
	// knowing what it is worth.
	if ( ! $quote ) $quote = sp_store_quote( $lines );

	$ship = [
		'ship_name'     => (string) ( $address['name'] ?? '' ),
		'ship_address1' => (string) ( $address['address1'] ?? '' ),
		'ship_address2' => (string) ( $address['address2'] ?? '' ),
		'ship_city'     => (string) ( $address['city'] ?? '' ),
		'ship_state'    => (string) ( $address['state'] ?? '' ),
	];
	// ship_zip, not ship_postcode. An unknown column makes wpdb::insert return false,
	// which here would exhaust the collide-and-retry loop and report "we could not
	// start your order" for every single checkout.
	$ship['ship_zip']     = (string) ( $address['zip'] ?? '' );
	$ship['ship_country'] = (string) ( $address['country'] ?? 'US' );

	// Collide-and-retry rather than assume: the number is random, and UNIQUE means a
	// clash is a failed insert rather than a shared order.
	for ( $attempt = 0; $attempt < 5; $attempt++ ) {
		$ok = $wpdb->insert( sp_store_table( 'orders' ), [
			'number'         => sp_store_generate_number(),
			'cart_id'        => (int) $cart['id'],
			'user_id'        => (int) $cart['user_id'],
			'customer_email' => (string) $cart['email'],
			'status'         => 'pending',
			'payment_status' => 'unpaid',
			'item_count'     => $count,
			'subtotal_cents' => (int) $quote['subtotal_cents'],
			'discount_cents' => (int) $quote['discount_cents'],
			'shipping_cents' => (int) $quote['shipping_cents'],
			'shipping_rate_id' => (int) ( $quote['shipping_rate_id'] ?? 0 ),
			'shipping_method'  => mb_substr( (string) ( $quote['shipping_name'] ?? '' ), 0, 120 ),
			'tax_cents'      => (int) $quote['tax_cents'],
			'fee_card_cents'     => (int) ( $quote['fee_card_cents'] ?? 0 ),
			'fee_platform_cents' => (int) ( $quote['fee_platform_cents'] ?? 0 ),
			'fee_card_rate'      => (float) ( $quote['fee_card_rate'] ?? 0 ),
			'fee_platform_rate'  => (float) ( $quote['fee_platform_rate'] ?? 0 ),
			'fee_renew_card_cents'     => (int) ( $quote['fee_renew_card_cents'] ?? 0 ),
			'fee_renew_platform_cents' => (int) ( $quote['fee_renew_platform_cents'] ?? 0 ),
			'total_cents'    => (int) $quote['total_cents'],
			'currency'       => sp_store_currency(),
			'source'         => 'web',
			'created_at'     => $now,
			'updated_at'     => $now,
		] + array_filter( $ship, static fn( $v ) => $v !== '' ) );
		if ( $ok ) break;
	}

	$order_id = (int) $wpdb->insert_id;
	if ( ! $order_id ) return 0;

	foreach ( $lines as $line ) {
		$is_booking = ( $line['kind'] ?? 'product' ) === 'booking';
		$variant    = $is_booking ? null : sp_store_get_variant( (int) $line['variant_id'] );
		$wpdb->insert( sp_store_table( 'order_items' ), [
			'order_id'          => $order_id,
			'variant_id'        => (int) $line['variant_id'],
			'product_id'        => (int) $line['product_id'],
			'sku'               => (string) $line['sku'],
			'name'              => (string) $line['title'],
			'variant_title'     => (string) $line['variant'],
			'qty'               => (int) $line['qty'],
			'unit_price_cents'  => (int) $line['unit_cents'],
			'subtotal_cents'    => (int) $line['line_cents'],
			'total_cents'       => (int) $line['line_cents'],
			'taxable'           => $is_booking ? (int) ! empty( $line['taxable'] ) : ( $variant ? (int) $variant['taxable'] : 1 ),
			'requires_shipping' => $is_booking ? 0 : ( $variant ? (int) $variant['requires_shipping'] : 1 ),
			'weight_grams'      => $variant ? (int) $variant['weight_grams'] * (int) $line['qty'] : 0,
			'kind'              => $is_booking ? 'booking' : 'product',
			'session_id'        => $is_booking ? (int) $line['session_id'] : 0,
			'option_key'        => $is_booking ? (string) ( $line['option_key'] ?? '' ) : '',
			'option_label'      => $is_booking ? mb_substr( (string) ( $line['option_label'] ?? '' ), 0, 190 ) : '',
			'meta'              => ( $line['note'] ?? '' ) !== '' ? wp_json_encode( [ 'note' => (string) $line['note'] ] ) : null,
			'created_at'        => $now,
		] );
	}

	return $order_id;
}

/** Cancel a pending order and give its stock back. Safe to call twice. */
function sp_store_cancel_pending_order( int $order_id, string $reason = '' ): void {
	global $wpdb;

	$order = sp_store_get_order( $order_id );
	if ( ! $order || $order['status'] !== 'pending' ) return;

	foreach ( sp_store_order_items( $order_id ) as $item ) {
		if ( ! (int) $item['variant_id'] ) continue;             // a booking line — released by the hook below
		sp_store_release_stock( (int) $item['variant_id'], (int) $item['qty'] );
	}

	$wpdb->update( sp_store_table( 'orders' ), [
		'status'        => 'cancelled',
		'cancelled_at'  => current_time( 'mysql', true ),
		'cancel_reason' => mb_substr( $reason, 0, 255 ),
		'updated_at'    => current_time( 'mysql', true ),
	], [ 'id' => $order_id ] );

	/** A pending order that will never be paid: anything else it was holding (booking seats) lets go. */
	do_action( 'sp_store_order_cancelled', $order_id, $reason );
}

/** The note under an order line, as it read when it was bought. '' for most lines. */
function sp_store_item_note( array $item ): string {
	$meta = json_decode( (string) ( $item['meta'] ?? '' ), true );
	return is_array( $meta ) ? trim( (string) ( $meta['note'] ?? '' ) ) : '';
}

function sp_store_order_items( int $order_id ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM " . sp_store_table( 'order_items' ) . " WHERE order_id = %d ORDER BY id ASC",
		$order_id
	), ARRAY_A ) ?: [];
}


/*--------------------------------------------------------------
# Settling an Order
--------------------------------------------------------------*/

/**
 * Mark an order paid from a completed Stripe session. THE ONE PLACE this happens.
 *
 * Reached from two directions — the webhook and the return page — and from Stripe
 * retrying the webhook, possibly out of order. So it is written to be safely callable
 * any number of times: an order that is already open is left exactly as it is, and the
 * conditional UPDATE means two concurrent callers cannot both do the work.
 *
 * Reserved stock becomes SOLD here: the reservation is converted into an actual
 * decrement, then released, so stock and stock_committed both land correctly and the
 * inventory ledger gains a row explaining it.
 */
function sp_store_settle_order( int $order_id, array $session ): bool {
	global $wpdb;

	$order = sp_store_get_order( $order_id );
	if ( ! $order ) return false;
	if ( $order['payment_status'] === 'paid' ) return true;   // already done

	// Only settle a session Stripe actually considers paid.
	if ( ( $session['payment_status'] ?? '' ) !== 'paid' ) return false;

	$now = current_time( 'mysql', true );

	// A SUBSCRIPTION checkout carries no payment_intent of its own — the money is on its
	// first invoice. Refunds work off the payment_intent, so fetch it from there now.
	$subscription = (string) ( $session['subscription'] ?? '' );
	if ( empty( $session['payment_intent'] ) && ! empty( $session['invoice'] ) ) {
		$invoice = sp_store_stripe( 'GET', 'invoices/' . rawurlencode( (string) $session['invoice'] ) );
		if ( ! is_wp_error( $invoice ) && ! empty( $invoice['payment_intent'] ) ) {
			$session['payment_intent'] = is_array( $invoice['payment_intent'] ) ? (string) ( $invoice['payment_intent']['id'] ?? '' ) : (string) $invoice['payment_intent'];
		}
	}

	// The conditional UPDATE is the lock: whoever flips it away from unpaid owns the
	// rest of this function, and the loser's affected-row count is zero.
	$claimed = $wpdb->query( $wpdb->prepare(
		"UPDATE " . sp_store_table( 'orders' ) . "
		    SET status = 'open', payment_status = 'paid',
		        paid_cents = %d, total_cents = %d, tax_cents = %d, shipping_cents = %d,
		        discount_cents = %d, provider_payment = %s, provider_customer = %s,
		        customer_email = %s, customer_name = IF( customer_name = '', %s, customer_name ),
		        placed_at = %s, updated_at = %s
		  WHERE id = %d AND payment_status = 'unpaid'",
		(int) ( $session['amount_total'] ?? 0 ),
		(int) ( $session['amount_total'] ?? 0 ),
		// Stripe's tax figure only when Stripe worked the tax out. A flat tax is sent as
		// its own line item, so Stripe reports 0 tax and would wipe the real figure.
		sp_store_tax_mode() === 'provider' ? (int) ( $session['total_details']['amount_tax'] ?? 0 ) : (int) $order['tax_cents'],
		(int) ( $session['total_details']['amount_shipping'] ?? 0 ),
		(int) ( $session['total_details']['amount_discount'] ?? 0 ),
		(string) ( $session['payment_intent'] ?? '' ),
		(string) ( $session['customer'] ?? '' ),
		(string) ( $session['customer_details']['email'] ?? $order['customer_email'] ),
		(string) ( $session['customer_details']['name'] ?? '' ),
		$now, $now,
		$order_id
	) );

	if ( $claimed !== 1 ) return true;   // somebody else settled it first; nothing to do

	// Recorded before sp_store_order_paid fires, because the membership grant reads it.
	if ( $subscription !== '' ) {
		$wpdb->update( sp_store_table( 'orders' ), [ 'provider_subscription' => $subscription ], [ 'id' => $order_id ] );
	}

	// ---- Addresses, where Stripe collected them. Only when our checkout didn't: an order that
	// already has its delivery address must not have it replaced by the card's billing address,
	// and the name / phone typed at checkout beat the payment page's.
	$ship = $order['ship_address1'] === '' ? ( $session['shipping_details']['address'] ?? ( $session['customer_details']['address'] ?? [] ) ) : [];
	if ( $ship ) {
		$wpdb->update( sp_store_table( 'orders' ), [
			'ship_name'     => (string) ( $order['customer_name'] ?: ( $session['shipping_details']['name'] ?? $session['customer_details']['name'] ?? '' ) ),
			'ship_address1' => (string) ( $ship['line1'] ?? '' ),
			'ship_address2' => (string) ( $ship['line2'] ?? '' ),
			'ship_city'     => (string) ( $ship['city'] ?? '' ),
			'ship_state'    => (string) ( $ship['state'] ?? '' ),
			'ship_zip'      => (string) ( $ship['postal_code'] ?? '' ),
			'ship_country'  => substr( (string) ( $ship['country'] ?? 'US' ), 0, 2 ),
		], [ 'id' => $order_id ] );
	}
	if ( $order['customer_phone'] === '' && ! empty( $session['customer_details']['phone'] ) ) {
		$wpdb->update( sp_store_table( 'orders' ), [ 'customer_phone' => (string) $session['customer_details']['phone'] ], [ 'id' => $order_id ] );
	}

	// ---- Reservation becomes a sale.
	foreach ( sp_store_order_items( $order_id ) as $item ) {
		$variant_id = (int) $item['variant_id'];
		$qty        = (int) $item['qty'];
		if ( ! $variant_id ) continue;                          // a booking line: confirmed on sp_store_order_paid
		sp_store_adjust_stock( $variant_id, -$qty, 'sale', $order_id, 'Order ' . $order['number'] );
		sp_store_release_stock( $variant_id, $qty );
	}

	// ---- The payment record. UNIQUE (provider, provider_object) is the guard that makes
	// a redelivered webhook a duplicate-key no-op rather than a second payment.
	$wpdb->insert( sp_store_table( 'payments' ), [
		'order_id'          => $order_id,
		'provider'          => 'stripe',
		'kind'              => 'payment',
		'amount_cents'      => (int) ( $session['amount_total'] ?? 0 ),
		'currency'          => strtoupper( (string) ( $session['currency'] ?? sp_store_currency() ) ),
		'status'            => 'succeeded',
		'provider_object'   => (string) ( $session['payment_intent'] ?? $session['id'] ?? '' ),
		'provider_customer' => (string) ( $session['customer'] ?? '' ),
		'description'       => 'Order ' . $order['number'],
		'created_at'        => $now,
		'updated_at'        => $now,
	] );

	// ---- Retire the cart.
	if ( (int) $order['cart_id'] ) {
		$wpdb->update( sp_store_table( 'carts' ),
			[ 'status' => 'converted', 'order_id' => $order_id, 'updated_at' => $now ],
			[ 'id' => (int) $order['cart_id'] ]
		);
		$wpdb->delete( sp_store_table( 'cart_items' ), [ 'cart_id' => (int) $order['cart_id'] ] );
	}

	// Receipts and staff alerts hang off this in phase 4. Firing it here means the
	// notification layer never has to know which route settled the order.
	do_action( 'sp_store_order_paid', $order_id );

	return true;
}


/*--------------------------------------------------------------
# Refunds
--------------------------------------------------------------*/

/**
 * Stripe's refund: the provider registry's `refund` callable.
 *
 * The idempotency key folds in how much was ALREADY refunded, so a double-click is
 * one refund — the second request repeats the first exactly and Stripe hands back
 * the same object — while a genuine second partial refund (a different starting
 * total) is a new one.
 *
 * Stripe's own `reason` field only takes three fixed words, so staff's note rides
 * in metadata, where it shows on the refund in the Stripe dashboard.
 */
function sp_store_stripe_refund( array $order, int $cents, string $note = '' ) {
	$pi = (string) $order['provider_payment'];
	if ( strpos( $pi, 'pi_' ) !== 0 ) {
		return new WP_Error( 'sp_store_stripe', 'This order has no Stripe payment on record, so it has to be refunded in the Stripe dashboard.' );
	}

	$refund = sp_store_stripe( 'POST', 'refunds', [
		'payment_intent' => $pi,
		'amount'         => $cents,
		'metadata'       => [
			'order_id'     => (int) $order['id'],
			'order_number' => (string) $order['number'],
			'note'         => mb_substr( $note, 0, 400 ),
		],
	], 'refund-' . $order['number'] . '-' . (int) $order['refunded_cents'] . '-' . $cents );

	if ( is_wp_error( $refund ) ) return $refund;
	if ( ( $refund['status'] ?? '' ) === 'failed' ) {
		return new WP_Error( 'sp_store_stripe', 'Stripe could not send that refund back to the card.' );
	}

	return [
		'id'     => (string) ( $refund['id'] ?? '' ),
		'amount' => (int) ( $refund['amount'] ?? $cents ),
		'status' => (string) ( $refund['status'] ?? 'succeeded' ),
	];
}

/**
 * Bring every refund Stripe holds for a payment into the ledger.
 *
 * Asked for by LISTING the payment's refunds rather than reading them off the event:
 * since API 2022-11-15 a charge no longer carries its refunds inline, and a list is
 * also the only way a missed or out-of-order event cannot leave a refund unrecorded.
 * sp_store_record_refund() makes every one we already have a no-op.
 */
function sp_store_stripe_sync_refunds( string $payment_intent ): void {
	global $wpdb;
	$order_id = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM " . sp_store_table( 'orders' ) . " WHERE provider = 'stripe' AND provider_payment = %s LIMIT 1",
		$payment_intent
	) );
	if ( ! $order_id ) return;

	$list = sp_store_stripe( 'GET', 'refunds?payment_intent=' . rawurlencode( $payment_intent ) . '&limit=100' );
	if ( is_wp_error( $list ) ) return;

	foreach ( (array) ( $list['data'] ?? [] ) as $refund ) {
		$new = sp_store_record_refund( $order_id, [
			'id'     => (string) ( $refund['id'] ?? '' ),
			'amount' => (int) ( $refund['amount'] ?? 0 ),
			'status' => (string) ( $refund['status'] ?? 'succeeded' ),
		], (string) ( $refund['metadata']['note'] ?? 'Refunded in the Stripe dashboard' ) );

		// A refund we had never seen was made outside Site Pulse — the customer is
		// owed the same notice they would have had from here.
		if ( $new && empty( $refund['metadata']['order_id'] ) && function_exists( 'sp_store_queue' ) ) {
			$order = sp_store_get_order( $order_id );
			if ( $order ) sp_store_queue( $order_id, 'refunded', (string) $order['customer_email'], [ 'amount_cents' => (int) ( $refund['amount'] ?? 0 ) ], true );
		}
	}
}


/*--------------------------------------------------------------
# Webhook
--------------------------------------------------------------*/

add_action( 'init', 'sp_store_webhook_route' );
function sp_store_webhook_route(): void {
	// A plain query-var endpoint, not a rewrite rule: it must keep working even if
	// permalinks are ever flushed badly, because a webhook that 404s loses orders.
	if ( ! isset( $_GET['sp_store_webhook'] ) ) return;

	if ( ! sp_commerce_active() || sp_store_webhook_provider() === '' ) {
		status_header( 404 );
		exit;
	}

	sp_store_dispatch_webhook();
	exit;
}


/** The URL to paste into Stripe. Shown on the settings screen. */
/** Back-compat shim: the active provider's webhook URL. */
function sp_store_webhook_url(): string {
	return sp_store_provider_webhook_url();
}


/**
 * Verify Stripe's signature over the RAW body.
 *
 * Header shape: t=1690000000,v1=<hex>,v1=<hex>. The signed payload is "{t}.{body}".
 * hash_equals() so the comparison cannot be timed, and a five-minute tolerance so a
 * captured request cannot be replayed indefinitely.
 */
function sp_store_verify_webhook( string $payload, string $header, string $secret ): bool {
	if ( $secret === '' || $header === '' ) return false;

	$timestamp = 0;
	$signatures = [];
	foreach ( explode( ',', $header ) as $part ) {
		$bits = explode( '=', trim( $part ), 2 );
		if ( count( $bits ) !== 2 ) continue;
		if ( $bits[0] === 't' )  $timestamp = (int) $bits[1];
		if ( $bits[0] === 'v1' ) $signatures[] = $bits[1];
	}
	if ( ! $timestamp || ! $signatures ) return false;
	if ( abs( time() - $timestamp ) > 5 * MINUTE_IN_SECONDS ) return false;

	$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
	foreach ( $signatures as $signature ) {
		if ( hash_equals( $expected, $signature ) ) return true;
	}
	return false;
}

function sp_store_handle_webhook(): void {
	$payload = (string) file_get_contents( 'php://input' );
	$header  = (string) ( $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '' );

	if ( ! sp_store_verify_webhook( $payload, $header, sp_store_stripe_webhook_secret() ) ) {
		status_header( 400 );
		echo 'invalid signature';
		return;
	}

	$event = json_decode( $payload, true );
	if ( ! is_array( $event ) || empty( $event['id'] ) ) {
		status_header( 400 );
		echo 'bad payload';
		return;
	}

	global $wpdb;
	$now = current_time( 'mysql', true );

	// Record the event BEFORE processing. UNIQUE (provider, event_id) makes a redelivery
	// a failed insert, which is how we know to stop — Stripe guarantees at-least-once, so
	// this WILL happen in production, not just in theory.
	$fresh = $wpdb->insert( sp_store_table( 'webhook_events' ), [
		'provider'    => 'stripe',
		'event_id'    => (string) $event['id'],
		'event_type'  => (string) ( $event['type'] ?? '' ),
		'status'      => 'received',
		'payload'     => wp_json_encode( $event ),
		'received_at' => $now,
	] );

	// Always 200 on a duplicate. Anything else makes Stripe retry forever.
	if ( ! $fresh ) {
		status_header( 200 );
		echo 'duplicate';
		return;
	}

	$row_id = (int) $wpdb->insert_id;
	$type   = (string) ( $event['type'] ?? '' );
	$object = (array) ( $event['data']['object'] ?? [] );

	if ( $type === 'checkout.session.completed' || $type === 'checkout.session.async_payment_succeeded' ) {
		$order_id = (int) ( $object['metadata']['order_id'] ?? 0 );
		if ( $order_id ) sp_store_settle_order( $order_id, $object );

	} elseif ( $type === 'checkout.session.expired' || $type === 'checkout.session.async_payment_failed' ) {
		$order_id = (int) ( $object['metadata']['order_id'] ?? 0 );
		if ( $order_id ) sp_store_cancel_pending_order( $order_id, 'Checkout expired or failed.' );

	} elseif ( $type === 'charge.refunded' || $type === 'charge.refund.updated' ) {
		// Refunds issued from the Stripe dashboard, plus status changes on any refund
		// (a card refund that later fails). Ours arrive here too and are no-ops.
		// Both objects (a charge, a refund) carry the payment_intent the order is keyed on.
		$pi = (string) ( $object['payment_intent'] ?? '' );
		if ( $pi !== '' ) sp_store_stripe_sync_refunds( $pi );

	} elseif ( in_array( $type, [ 'invoice.paid', 'customer.subscription.updated', 'customer.subscription.deleted' ], true ) ) {
		// Renewing memberships: Stripe charges each period; this moves the paid-up date.
		if ( function_exists( 'sp_member_handle_stripe_event' ) ) sp_member_handle_stripe_event( $type, $object );
	}

	$wpdb->update( sp_store_table( 'webhook_events' ),
		[ 'status' => 'processed', 'processed_at' => current_time( 'mysql', true ) ],
		[ 'id' => $row_id ]
	);

	status_header( 200 );
	echo 'ok';
}


/*--------------------------------------------------------------
# Return Page
--------------------------------------------------------------*/

add_action( 'template_redirect', 'sp_store_thanks_page', 5 );
function sp_store_thanks_page(): void {
	if ( ! sp_commerce_active() || sp_store_route_value( 'sp_store_thanks' ) === '' ) return;

	$number = sp_store_route_value( 'sp_store_thanks' );
	$order  = sp_store_get_order_by_number( $number );

	// THE SAFETY NET. The customer is standing here, so if the webhook has not landed
	// yet we ask Stripe directly rather than showing them an unpaid order. Both routes
	// end in sp_store_settle_order(), whose guard makes the second one a no-op.
	$session_id = isset( $_GET['session_id'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['session_id'] ) ) : '';
	if ( $order && $order['payment_status'] === 'unpaid' && $session_id !== '' && strpos( $session_id, 'cs_' ) === 0 ) {
		$session = sp_store_stripe( 'GET', 'checkout/sessions/' . $session_id );
		if ( ! is_wp_error( $session ) && (int) ( $session['metadata']['order_id'] ?? 0 ) === (int) $order['id'] ) {
			sp_store_settle_order( (int) $order['id'], $session );
			$order = sp_store_get_order( (int) $order['id'] );
		}
	}

	status_header( 200 );
	nocache_headers();
	sp_store_virtual_page( 'store-thanks-page' );
	get_header();
	?>
	<div id="primary" class="site-main" role="main" aria-label="main content">
		<?php bp_before_site_main_inner(); ?>
		<div class="site-main-inner">
			<?php bp_before_the_content(); ?>
			<div class="store-thanks">
			<?php if ( $order && $order['payment_status'] === 'paid' ) : ?>
				<h1>Thank you &mdash; your order is confirmed</h1>
				<p>Your order number is <strong><?php echo esc_html( $order['number'] ); ?></strong>.
					<?php if ( sp_store_notify_on( 'receipt' ) && is_email( (string) $order['customer_email'] ) ) : ?>
						A receipt is on its way to <strong><?php echo esc_html( $order['customer_email'] ); ?></strong>.
					<?php endif; ?></p>
				<p class="store-thanks-total">Total paid: <strong><?php echo sp_store_money( (int) $order['total_cents'], (string) $order['currency'] ); ?></strong></p>
				<?php if ( function_exists( 'sp_store_downloads_html' ) ) echo sp_store_downloads_html( $order ); ?>
			<?php elseif ( $order ) : ?>
				<h1>Thank you &mdash; we are confirming your payment</h1>
				<p>Your order number is <strong><?php echo esc_html( $order['number'] ); ?></strong>. Payment is still being
					confirmed; this usually takes a few seconds. You will get an email as soon as it clears, and
					there is no need to pay again.</p>
			<?php else : ?>
				<h1>Thank you</h1>
				<p>We could not find that order. If you were charged, please get in touch and quote
					<strong><?php echo esc_html( $number ); ?></strong>.</p>
			<?php endif; ?>
				<p><a href="<?php echo esc_url( sp_store_shop_url() ); ?>">Continue shopping</a></p>
			</div>
			<?php bp_after_the_content(); ?>
		</div>
		<?php bp_after_site_main_inner(); ?>
	</div>
	<?php
	get_footer();
	exit;
}


/*--------------------------------------------------------------
# Sweeper
--------------------------------------------------------------*/

/**
 * Release stock from checkouts that were started and never finished.
 *
 * Stripe sends checkout.session.expired and that is the normal path — this is the
 * backstop for the case where the webhook is misconfigured, which is exactly when
 * stock would otherwise stay reserved forever and nobody would know why the shop says
 * sold out. The grace period is generous (the session expires at 30 minutes) so this
 * can never race a customer who is slowly typing in their card.
 */
function sp_store_checkout_sweep(): void {
	if ( get_transient( 'sp_store_checkout_swept' ) ) return;
	set_transient( 'sp_store_checkout_swept', 1, 10 * MINUTE_IN_SECONDS );

	global $wpdb;
	$cutoff = gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS );

	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT id FROM " . sp_store_table( 'orders' ) . "
		  WHERE status = 'pending' AND payment_status = 'unpaid' AND created_at < %s
		  LIMIT 50",
		$cutoff
	) ) ?: [];

	foreach ( $ids as $id ) {
		sp_store_cancel_pending_order( (int) $id, 'Checkout was never completed.' );
	}
}
add_action( 'init', 'sp_store_checkout_sweep_hook', 21 );
function sp_store_checkout_sweep_hook(): void {
	if ( ! sp_commerce_active() || is_admin() ) return;
	sp_store_checkout_sweep();
}
