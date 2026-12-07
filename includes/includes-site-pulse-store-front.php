<?php
/* Battle Plan Web Design — Site Pulse: Storefront

/*--------------------------------------------------------------
The customer-facing half of the store: the product grid shortcode, the single
product page, and the variant picker that drives both.

Everything here renders from the variants table, which is why a product grid
can show a real price range and a real in-stock state without a single
postmeta query — the thing Woo needs a lookup table and a cron job to fake.

THE ADD-TO-CART BUTTON IS SELF-GATING. It renders only once the cart API from
phase 3 exists (sp_store_cart_add). Until then a customer sees the product,
the price and the stock, and no button that would do nothing when pressed.
Staff see a note saying why. Nothing needs to be turned on when phase 3 lands.

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Assets
# Product Card & Grid
# Catalog Sorting
# Single Product
# Templates
--------------------------------------------------------------*/

if ( ! defined( 'ABSPATH' ) ) exit;


/*--------------------------------------------------------------
# Assets
--------------------------------------------------------------*/

/**
 * Storefront CSS/JS, loaded only on pages that actually show products: the
 * archive, a single product, or a page whose content uses the shortcode.
 * A merch shortcode on one page must not cost the other forty pages anything.
 */
function sp_store_enqueue_front(): void {
	static $done = false;
	if ( $done ) return;
	$done = true;

	// CSS is emitted by sp_store_inline_css() on wp_head, NOT through
	// bp_inline_minified_css(). See that function for why.
	$GLOBALS['sp_store_needs_css'] = true;

	if ( function_exists( 'bp_enqueue_script' ) ) {
		bp_enqueue_script( 'battleplan-script-store', 'script-store', [], [ 'strategy' => 'defer' ] );
	} else {
		wp_enqueue_script( 'battleplan-script-store', get_template_directory_uri() . '/js/script-store.js', [], null, true );
	}

	wp_localize_script( 'battleplan-script-store', 'BPStore', [
		'ajax' => admin_url( 'admin-ajax.php' ),
	] );
}

/**
 * The storefront assets load on EVERY front-end page while the store is on, not only
 * on product pages.
 *
 * That is a deliberate cost. The header cart count and the cart drawer have to work
 * wherever a customer happens to be when they open the cart, and both are drawn by
 * JavaScript because the pages are edge-cached. Loading the script only on product
 * pages would mean the cart silently does nothing everywhere else.
 *
 * It is ~2KB of script plus the inlined CSS. If that ever shows up in LCP on a site
 * with one shop page and forty others, the fix is to split the cart out of
 * script-store.js rather than to make this conditional and reintroduce the bug.
 */
/**
 * Emit the storefront CSS in <head>, AHEAD of the inlined site CSS.
 *
 * Deliberately not bp_inline_minified_css(). That helper buffers and flushes on
 * wp_footer priority 20 — the very bottom of the page — while style-site.css is
 * inlined in the head at wp_head priority 11. So anything loaded through it lands
 * AFTER the site's own CSS and wins the cascade at equal specificity, which makes a
 * client's colour override silently do nothing. (That is the framework-wide behaviour
 * for every component stylesheet, and it contradicts the stated intent of the site
 * inline, whose own comment says it is placed at 11 so that "site rules still win the
 * cascade over the deferred component styles". Worth fixing framework-side; fixed here
 * for the store because a shop a client cannot recolour is not shippable.)
 *
 * Priority 10 puts this before the site CSS at 11, so style-site.css overrides the
 * storefront with no !important needed. Being in the head also removes the flash of
 * unstyled product grid that a footer stylesheet guarantees.
 */
add_action( 'wp_head', 'sp_store_inline_css', 10 );
function sp_store_inline_css(): void {
	if ( is_admin() || empty( $GLOBALS['sp_store_needs_css'] ) ) return;

	// A screen that opts out of the site's branding doesn't want the storefront's
	// either — Site Pulse is the case, being staff tooling served from the front end.
	if ( ! apply_filters( 'bp_inline_site_css', true ) ) return;

	$path = get_template_directory() . '/style-store.css';
	if ( ! file_exists( $path ) ) return;

	$raw = (string) file_get_contents( $path );
	$css = ( defined( '_USER_LOGIN' ) && _USER_LOGIN === 'battleplanweb' ) || ! function_exists( 'bp_minify_css' )
		? $raw
		: bp_minify_css( $raw );

	// Colour overrides from Settings → Store, appended AFTER the stylesheet so they beat
	// its :root defaults (same specificity, so order decides). They are still inside
	// this priority-10 block, which keeps the intended order intact:
	// stylesheet defaults < Site Pulse colours < style-site.css.
	$css .= sp_store_color_overrides();

	echo '<style id="bp-store-inline">' . $css . '</style>' . "\n";
}

/** The :root block for whichever storefront colours have been set. Empty when none are. */
function sp_store_color_overrides(): string {
	if ( ! function_exists( 'sp_store_color_roles' ) ) return '';

	$vars = '';
	foreach ( sp_store_color_roles() as $var => $role ) {
		$value = sp_store_get_setting( 'color_' . $var, '' );
		// Re-validated on the way out, not trusted from storage: a hex that somehow got
		// into the database by another route must never reach a style attribute.
		if ( $value === '' || ! preg_match( '/^#[0-9a-f]{6}$/i', $value ) ) continue;
		$vars .= '--' . $var . ':' . $value . ';';
	}

	return $vars === '' ? '' : ':root{' . $vars . '}';
}

add_action( 'wp_enqueue_scripts', 'sp_store_maybe_enqueue_front' );
function sp_store_maybe_enqueue_front(): void {
	if ( ! sp_commerce_active() ) return;   // the cart and checkout script, needed for paid bookings too
	sp_store_enqueue_front();
}


/*--------------------------------------------------------------
# Product Card & Grid
--------------------------------------------------------------*/

/** Is the cart layer from phase 3 loaded yet? Gates every buy control on the site. */
function sp_store_cart_ready(): bool {
	return function_exists( 'sp_store_cart_add' );
}

/** One product card. Used by the grid, the archive, and anything else listing products. */
function sp_store_product_card( int $product_id ): string {
	$range   = sp_store_price_range( $product_id );
	$link    = get_permalink( $product_id );
	$title   = get_the_title( $product_id );
	$variants = sp_store_get_variants( $product_id, true );

	// "Sold out" on a card means EVERY variant is unavailable. A shirt that has run out
	// of smalls is still a shirt you can buy.
	$any_in_stock = false;
	foreach ( $variants as $variant ) {
		if ( sp_store_in_stock( $variant ) ) { $any_in_stock = true; break; }
	}

	$out  = '<article class="store-card' . ( $variants && ! $any_in_stock ? ' store-card-soldout' : '' ) . '">';
	$out .= '<a class="store-card-link" href="' . esc_url( $link ) . '">';

	$out .= '<div class="store-card-media">';
	if ( has_post_thumbnail( $product_id ) ) {
		$out .= get_the_post_thumbnail( $product_id, 'medium_large', [ 'class' => 'store-card-img', 'loading' => 'lazy' ] );
	} else {
		$out .= '<div class="store-card-noimg" aria-hidden="true"></div>';
	}
	if ( $variants && ! $any_in_stock ) {
		$out .= '<span class="store-card-badge">Sold out</span>';
	}
	$out .= '</div>';

	// Title and price share a wrapper, as the image does. It gives the text block one
	// padding box instead of per-element side margins, and it lets the card be a flex
	// column — which is what pins the price to the bottom edge so a row of cards lines
	// up whether their titles run to one line or three.
	$out .= '<div class="store-card-body">';
	$out .= '<h3 class="store-card-title">' . esc_html( $title ) . '</h3>';
	$out .= sp_store_fields_html( $product_id, 'card' );

	if ( $range['count'] ) {
		$out .= '<p class="store-card-price">' . sp_store_price_range_label( $product_id ) . '</p>';
	}
	$out .= '</div>';

	$out .= '</a></article>';

	return $out;
}

/**
 * [store-products] — a grid of products.
 *
 * Attributes: category (slug), tag (slug), limit, columns, orderby, order, ids (comma list),
 * field + value (a site-defined product field from sp_store_product_setup, e.g.
 * field="artist" value="123"). category and tag together = products in that category AND
 * carrying that tag; field/value narrows any of them further.
 * Deliberately few: a shortcode with thirty attributes is a template engine
 * nobody can remember, and this framework already has one of those.
 */
add_shortcode( 'store-products', 'sp_store_products_shortcode' );
function sp_store_products_shortcode( $atts ): string {
	if ( ! sp_store_active() ) return '';

	$atts = bp_orderby_atts( $atts, 'orderby' );
	$atts = shortcode_atts( [
		'category' => '',
		'tag'      => '',
		'limit'    => 12,
		'columns'  => 3,
		'orderby'  => 'menu_order',
		'order'    => 'ASC',
		'ids'      => '',
		'field'    => '',
		'value'    => '',
	], $atts, 'store-products' );

	$query = [
		'post_type'           => SITE_PULSE_STORE_CPT,
		'post_status'         => 'publish',
		'posts_per_page'      => (int) $atts['limit'],
		'orderby'             => sanitize_key( $atts['orderby'] ) ?: 'menu_order',
		'order'               => strtoupper( $atts['order'] ) === 'DESC' ? 'DESC' : 'ASC',
		'ignore_sticky_posts' => true,
		'no_found_rows'       => true,
	];

	if ( $atts['orderby'] === 'menu_order' ) $query['orderby'] = 'menu_order title';

	if ( trim( (string) $atts['ids'] ) !== '' ) {
		$ids = array_filter( array_map( 'absint', explode( ',', (string) $atts['ids'] ) ) );
		if ( $ids ) {
			$query['post__in'] = $ids;
			$query['orderby']  = 'post__in';
		}
	}

	$tax = [];
	foreach ( [ 'category' => 'bp_product_cat', 'tag' => 'bp_product_tag' ] as $att => $taxonomy ) {
		if ( trim( (string) $atts[ $att ] ) === '' ) continue;
		$tax[] = [
			'taxonomy' => $taxonomy,
			'field'    => 'slug',
			'terms'    => array_map( 'sanitize_title', array_map( 'trim', explode( ',', (string) $atts[ $att ] ) ) ),
		];
	}
	if ( $tax ) $query['tax_query'] = array_merge( [ 'relation' => 'AND' ], $tax );

	// A site-defined field. Only keys the site actually defines, so the shortcode can't be
	// used to query arbitrary post meta. An unknown field or blank value shows nothing,
	// never the whole catalog.
	$field = sanitize_key( (string) $atts['field'] );
	if ( $field !== '' ) {
		if ( ! isset( sp_store_product_setup()['fields'][ $field ] ) || trim( (string) $atts['value'] ) === '' ) return '';
		$query['meta_query'] = [ [ 'key' => '_sp_store_field_' . $field, 'value' => trim( (string) $atts['value'] ) ] ];
	}

	$products = new WP_Query( $query );
	if ( ! $products->have_posts() ) return '';

	sp_store_enqueue_front();

	$columns = max( 1, min( 6, (int) $atts['columns'] ) );
	$out     = '<div class="store-grid" style="--store-cols:' . $columns . '">';
	foreach ( $products->posts as $product ) {
		$out .= sp_store_product_card( (int) $product->ID );
	}
	$out .= '</div>';

	wp_reset_postdata();
	return $out;
}


/*--------------------------------------------------------------
# Catalog Sorting
--------------------------------------------------------------*/

/**
 * Every sort the shop offers, in the order they appear in the drop-down.
 *
 * `meta` sorts go through meta_value_num and always carry a title tie-break. Without
 * one, products sharing a price come back in whatever order MySQL fancies, and that
 * order is free to differ between page 1 and page 2 — which quietly shows one product
 * twice and hides another entirely.
 */
function sp_store_sort_options(): array {
	$flags = sp_store_sort_flags();

	$options = [
		'featured'   => [ 'label' => 'Featured',          'orderby' => 'menu_order title', 'order' => 'ASC' ],
		'newest'     => [ 'label' => 'New Products',      'orderby' => 'date',             'order' => 'DESC' ],
		'name'       => [ 'label' => 'Name (A–Z)',        'orderby' => 'title',            'order' => 'ASC' ],
		'price-low'  => [ 'label' => 'Price Low to High', 'meta'    => '_sp_store_sort_price', 'order' => 'ASC' ],
		'price-high' => [ 'label' => 'Price High to Low', 'meta'    => '_sp_store_sort_price', 'order' => 'DESC' ],
	];

	if ( $flags['sold'] ) {
		$options['best-sellers'] = [ 'label' => 'Top Sellers', 'meta' => '_sp_store_sold', 'order' => 'DESC' ];
	}
	if ( $flags['savings'] ) {
		$options['savings'] = [ 'label' => 'Savings High to Low', 'meta' => '_sp_store_sort_savings', 'order' => 'DESC' ];
	}
	if ( $flags['brand'] ) {
		$options['brand'] = [ 'label' => 'Brand (A–Z)', 'meta' => '_sp_store_brand', 'numeric' => false, 'order' => 'ASC' ];
	}

	return apply_filters( 'sp_store_sort_options', $options );
}

/** How many products a page shows. Customers may pick from a fixed list; nothing else. */
function sp_store_per_page_choices(): array {
	return apply_filters( 'sp_store_per_page_choices', [ 12, 24, 48, 96 ] );
}

function sp_store_products_per_page(): int {
	$default = max( 1, (int) sp_store_setting_value( 'products_per_page' ) );
	$chosen  = isset( $_GET['per_page'] ) ? (int) $_GET['per_page'] : 0;

	return in_array( $chosen, sp_store_per_page_choices(), true ) ? $chosen : $default;
}

/** The sort in force: the customer's pick if it is one we offer, else the shop default. */
function sp_store_current_sort(): string {
	$options = sp_store_sort_options();

	$default = (string) sp_store_setting_value( 'default_sort' );
	if ( ! isset( $options[ $default ] ) ) $default = 'featured';

	$chosen = isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( (string) $_GET['sort'] ) ) : '';

	return isset( $options[ $chosen ] ) ? $chosen : $default;
}

/** True on the shop archive or a product category / tag page. */
function sp_store_is_catalog_query( WP_Query $query ): bool {
	return $query->is_post_type_archive( SITE_PULSE_STORE_CPT ) || $query->is_tax( [ 'bp_product_cat', 'bp_product_tag' ] );
}

/**
 * The archive runs on the main query, so per-page and ordering belong here rather than
 * in the template. Set in the template they would arrive after the posts had already
 * been fetched, and pagination would be counting against the wrong total.
 */
add_action( 'pre_get_posts', 'sp_store_catalog_query' );
function sp_store_catalog_query( $query ): void {
	if ( is_admin() || ! $query instanceof WP_Query || ! $query->is_main_query() ) return;
	if ( ! sp_store_active() || ! sp_store_is_catalog_query( $query ) ) return;

	$query->set( 'posts_per_page', sp_store_products_per_page() );

	$options = sp_store_sort_options();
	$def     = $options[ sp_store_current_sort() ];

	if ( ! empty( $def['meta'] ) ) {
		$by = ( $def['numeric'] ?? true ) ? 'meta_value_num' : 'meta_value';
		$query->set( 'meta_key', $def['meta'] );
		$query->set( 'orderby', [ $by => $def['order'], 'title' => 'ASC' ] );
		return;
	}

	$query->set( 'orderby', $def['orderby'] );
	$query->set( 'order', $def['order'] );
}

/**
 * The sort and per-page controls above the grid.
 *
 * A plain GET form, so it works with JavaScript off and every result is a real URL a
 * customer can bookmark or send to someone. Changing either control drops `paged`:
 * re-sorting and landing on page 4 of the new order is never what was meant.
 */
function sp_store_catalog_toolbar(): string {
	global $wp_query;

	$total = (int) $wp_query->found_posts;
	if ( $total < 1 ) return '';

	$base = is_tax( [ 'bp_product_cat', 'bp_product_tag' ] )
		? get_term_link( get_queried_object() )
		: get_post_type_archive_link( SITE_PULSE_STORE_CPT );
	if ( is_wp_error( $base ) || ! $base ) $base = sp_store_shop_url();

	$per_page = sp_store_products_per_page();
	$paged    = max( 1, (int) $wp_query->get( 'paged' ) );
	$first    = ( ( $paged - 1 ) * $per_page ) + 1;
	$last     = min( $total, $paged * $per_page );

	$out = '<form class="store-toolbar" method="get" action="' . esc_url( $base ) . '">';

	// Anything else already in the URL — a search term, a filter added later — has to
	// survive the round trip, or sorting a search would silently drop the search.
	foreach ( $_GET as $key => $value ) {
		if ( in_array( $key, [ 'sort', 'per_page', 'paged' ], true ) || ! is_scalar( $value ) ) continue;
		$out .= sprintf( '<input type="hidden" name="%s" value="%s">',
			esc_attr( sanitize_key( $key ) ),
			esc_attr( sanitize_text_field( wp_unslash( (string) $value ) ) )
		);
	}

	$out .= '<p class="store-toolbar-count">Showing <strong>' . esc_html( (string) $first ) . '–' . esc_html( (string) $last )
		. '</strong> of <strong>' . esc_html( (string) $total ) . '</strong></p>';

	$out .= '<div class="store-toolbar-controls">';

	$out .= '<label class="store-toolbar-field"><span>Show</span><select name="per_page">';
	foreach ( sp_store_per_page_choices() as $choice ) {
		$out .= sprintf( '<option value="%d"%s>%d</option>', $choice, selected( $per_page, $choice, false ), $choice );
	}
	$out .= '</select></label>';

	$out .= '<label class="store-toolbar-field"><span>Sort by</span><select name="sort">';
	$current = sp_store_current_sort();
	foreach ( sp_store_sort_options() as $key => $def ) {
		$out .= sprintf( '<option value="%s"%s>%s</option>',
			esc_attr( $key ), selected( $current, $key, false ), esc_html( $def['label'] ) );
	}
	$out .= '</select></label>';

	// Submits on change where there is JS, and stays a working button where there is not.
	$out .= '<button type="submit" class="store-toolbar-go">Go</button>';

	$out .= '</div></form>';

	return $out;
}


/*--------------------------------------------------------------
# Single Product
--------------------------------------------------------------*/

/**
 * The variant data the picker needs, as a JS-ready array.
 *
 * Only what the page legitimately shows: price, availability, label, SKU. Cost
 * price and committed stock are business data and never reach the browser —
 * a detail Woo gets wrong by dumping whole objects into the page.
 */
function sp_store_variant_payload( int $product_id ): array {
	$payload = [];
	foreach ( sp_store_get_variants( $product_id, true ) as $variant ) {
		$available = sp_store_available( $variant );
		$payload[] = [
			'id'       => (int) $variant['id'],
			'options'  => [
				(string) $variant['option1'],
				(string) $variant['option2'],
				(string) $variant['option3'],
			],
			'label'    => sp_store_variant_label( $variant ),
			'sku'      => (string) $variant['sku'],
			// The option-value tags this variant matches, so the picker knows which
			// gallery thumbnails belong to it.
			'tags'     => sp_store_variant_tags( $variant ),
			// `price` is what is charged, `was` is the struck-through regular price shown
			// only while the variant is genuinely discounted.
			'price'    => sp_store_money( sp_store_variant_price( $variant ), (string) $variant['currency'] ),
			'was'      => sp_store_variant_on_sale( $variant )
				? sp_store_money( (int) $variant['price_cents'], (string) $variant['currency'] )
				: '',
			'inStock'  => sp_store_in_stock( $variant ),
			// null for an untracked variant, so the page can stay quiet about quantity
			// instead of announcing a number that means nothing. Also null when Show Stock
			// is off: a one-of-a-kind piece still sells out, but never says "Only 1 left".
			'left'     => ( $available !== null && $available <= 10 && (int) ( $variant['show_stock'] ?? 1 ) === 1 ) ? max( 0, $available ) : null,
			// false = say nothing about stock (no "In stock" either); only "Sold out" still shows.
			'showStock' => ! ( (int) $variant['track_stock'] === 1 && (int) ( $variant['show_stock'] ?? 1 ) === 0 ),
			// The most one shopper can pick: the quantity control offers 1..max and hides
			// itself at 1. null = no limit (stock not counted, or backorders allowed).
			'max'      => sp_store_qty_max( $variant ),
		];
	}
	return $payload;
}

/**
 * The largest quantity the buy control offers for a variant, or null for no limit.
 * Only a convenience for the shopper — the cart still clamps to live stock, since a
 * cached page can be behind.
 */
function sp_store_qty_max( array $variant ): ?int {
	$available = sp_store_available( $variant );
	if ( $available === null || ! empty( $variant['allow_backorder'] ) ) return null;
	return max( 0, $available );
}

/**
 * The product gallery: one main image plus a thumbnail strip.
 *
 * EVERY gallery image is rendered, each carrying its tag in data-tag; the picker then
 * shows and hides thumbnails client-side as the selection changes. Rendering the whole
 * set once and filtering in the browser means switching colour is instant and needs no
 * request — and it means the images are all in the HTML for a crawler, rather than
 * appearing only after a script runs.
 *
 * The server still opens on the right image for $variant, so the page is correct
 * before any JS has executed. With no gallery set, this falls back to the featured
 * image exactly as before.
 */
function sp_store_gallery_html( int $product_id, array $variant ): string {
	$gallery = sp_store_gallery( $product_id );

	if ( ! $gallery ) {
		$out = '<div class="store-single-media">';
		$out .= has_post_thumbnail( $product_id )
			? get_the_post_thumbnail( $product_id, 'large', [ 'class' => 'store-single-img' ] )
			: '<div class="store-card-noimg" aria-hidden="true"></div>';
		return $out . '</div>';
	}

	// Which image the page opens on: the first one this variant actually matches.
	$initial = sp_store_variant_images( $product_id, $variant );
	$lead    = $initial ? (int) $initial[0]['id'] : (int) $gallery[0]['id'];

	// ONE set of markup for both layouts, because the server must not know whether this
	// is a phone: pages are edge-cached with no Vary on user agent, so anything
	// is_mobile() changed would be served to everyone. Every image is rendered as a
	// slide; CSS decides whether that is a desktop stack (one visible, thumbnails
	// below) or a phone carousel (all of them, swipeable). See style-store.css.
	$out  = '<div class="store-single-media" data-store-gallery>';
	$out .= '<div class="store-gallery-track" data-store-track>';

	foreach ( $gallery as $item ) {
		$src = wp_get_attachment_image_url( $item['id'], 'large' );
		if ( ! $src ) continue;

		// The zoom source is the FULL file, not the display size — the point of zooming
		// is to see detail the page is not already showing. Falls back to the display
		// image when there is no larger original.
		$zoom = wp_get_attachment_image_url( $item['id'], 'full' ) ?: $src;

		$out .= sprintf(
			'<div class="store-slide%s" data-tag="%s" data-id="%d">',
			(int) $item['id'] === $lead ? ' is-active' : '',
			esc_attr( $item['tag'] ),
			(int) $item['id']
		);
		$out .= wp_get_attachment_image( $item['id'], 'large', false, [
			'class'     => 'store-single-img',
			'data-zoom' => esc_url( $zoom ),
		] );
		$out .= '</div>';
	}

	$out .= '</div>';

	if ( count( $gallery ) > 1 ) {
		// Dots for the phone carousel, thumbnails for the desktop stack. Both are in the
		// DOM always; CSS shows whichever belongs.
		$out .= '<div class="store-gallery-dots" data-store-dots aria-hidden="true"></div>';

		$out .= '<div class="store-gallery-thumbs">';
		foreach ( $gallery as $item ) {
			$thumb = wp_get_attachment_image( $item['id'], 'thumbnail' );
			if ( ! $thumb ) continue;
			$out .= sprintf(
				'<button type="button" class="unique store-gallery-thumb%s" data-tag="%s" data-id="%d" aria-label="%s">%s</button>',
				(int) $item['id'] === $lead ? ' is-active' : '',
				esc_attr( $item['tag'] ),
				(int) $item['id'],
				esc_attr( trim( (string) get_post_meta( $item['id'], '_wp_attachment_image_alt', true ) ) ?: 'View image' ),
				$thumb
			);
		}
		$out .= '</div>';
	}

	return $out . '</div>';
}

/**
 * How a product's options are chosen: 'dropdown' or 'tiles'.
 *
 * A store-wide setting, because a shop where half the products use tiles and half use
 * selects reads as unfinished rather than as flexible. The filter is there for the one
 * product that genuinely needs the other treatment.
 */
function sp_store_picker_style( int $product_id = 0 ): string {
	$style = sp_store_get_setting( 'variant_picker', 'dropdown' ) === 'tiles' ? 'tiles' : 'dropdown';
	$style = (string) apply_filters( 'sp_store_picker_style', $style, $product_id );
	return $style === 'tiles' ? 'tiles' : 'dropdown';
}

/**
 * The gallery image tagged to one option value, if there is one.
 *
 * This is where the image tagging earns a second keep: a photo tagged "Color: Red"
 * already exists for the gallery, so a Red tile can show it without anyone uploading
 * or assigning anything twice.
 */
function sp_store_option_value_image( int $product_id, int $index, string $value ): int {
	$tag = ( $index + 1 ) . ':' . $value;
	foreach ( sp_store_gallery( $product_id ) as $item ) {
		if ( $item['tag'] === $tag ) return (int) $item['id'];
	}
	return 0;
}

/** The distinct values for one option position, in the order the variants define them. */
function sp_store_option_values( array $variants, int $index ): array {
	$values = [];
	foreach ( $variants as $variant ) {
		$value = trim( (string) ( $variant[ 'option' . ( $index + 1 ) ] ?? '' ) );
		if ( $value !== '' && ! in_array( $value, $values, true ) ) $values[] = $value;
	}
	return $values;
}

/**
 * Render the option pickers.
 *
 * Both styles carry the SAME data attributes (data-index on the group, data-value on
 * the choice), so the picker script reads a selection the same way whichever is on and
 * nothing downstream has to branch.
 */
function sp_store_option_pickers( int $product_id, array $names, array $variants ): string {
	$tiles = sp_store_picker_style( $product_id ) === 'tiles';

	$out = '<div class="store-options' . ( $tiles ? ' store-options-tiles' : '' ) . '">';

	foreach ( $names as $index => $name ) {
		$values = sp_store_option_values( $variants, $index );
		if ( ! $values ) continue;

		if ( ! $tiles ) {
			$id   = 'store-opt-' . $product_id . '-' . $index;
			$out .= '<p class="store-option">';
			$out .= '<label for="' . esc_attr( $id ) . '">' . esc_html( $name ) . '</label>';
			$out .= '<select id="' . esc_attr( $id ) . '" class="store-option-select" data-index="' . (int) $index . '">';
			foreach ( $values as $value ) {
				$out .= '<option value="' . esc_attr( $value ) . '">' . esc_html( $value ) . '</option>';
			}
			$out .= '</select></p>';
			continue;
		}

		$out .= '<div class="store-option-group" data-index="' . (int) $index . '">';
		$out .= '<span class="store-option-label">' . esc_html( $name ) . '</span>';
		$out .= '<div class="store-tiles" role="radiogroup" aria-label="' . esc_attr( $name ) . '">';

		foreach ( $values as $position => $value ) {
			$image = sp_store_option_value_image( $product_id, $index, $value );
			// Real buttons in a radiogroup, not divs: keyboard and screen-reader support
			// comes free, and class="unique" keeps style-forms.css from giving every one
			// of them the site's pill treatment.
			$out .= sprintf(
				'<button type="button" class="unique store-tile%s" role="radio" aria-checked="%s" data-index="%d" data-value="%s">',
				$position === 0 ? ' is-active' : '',
				$position === 0 ? 'true' : 'false',
				(int) $index,
				esc_attr( $value )
			);
			if ( $image ) {
				$out .= '<span class="store-tile-img">' . wp_get_attachment_image( $image, 'thumbnail', false, [ 'alt' => '' ] ) . '</span>';
			}
			$out .= '<span class="store-tile-label">' . esc_html( $value ) . '</span>';
			$out .= '</button>';
		}

		$out .= '</div></div>';
	}

	return $out . '</div>';
}

/**
 * The quantity + Add to Cart control, in whichever style the store is set to.
 *
 *   standard  a small quantity box with its label above it, the button beside it
 *   joined    quantity and button fused into one pill, with an optional second line
 *
 * Both render a control carrying `.store-qty` whose `.value` is the quantity — a
 * number input in one, a select in the other — so the picker script reads it the same
 * way and needs no branch.
 *
 * $max is the opening variant's limit (sp_store_qty_max): the choices stop there, and at
 * 1 the quantity part is hidden altogether. The picker script redoes this per variant.
 */
function sp_store_buy_control( int $product_id, ?int $max = null ): string {
	$joined = sp_store_get_setting( 'buy_style', 'standard' ) === 'joined';
	$label  = sp_store_get_setting( 'buy_label', 'Add to Cart' ) ?: 'Add to Cart';
	$note   = trim( (string) sp_store_get_setting( 'buy_note', '' ) );
	$qty_id = 'store-qty-' . $product_id;
	$hide   = $max !== null && $max <= 1 ? ' hidden' : '';

	// class="unique" on every button here: style-forms.css styles EVERY bare <button>
	// with the site's pill and shadow, which fights both of these layouts.
	if ( ! $joined ) {
		$out  = '<div class="store-buy store-buy-standard">';
		$out .= '<span class="store-qty-wrap"' . $hide . '>';
		$out .= '<label class="store-qty-label" for="' . esc_attr( $qty_id ) . '">Qty</label>';
		$out .= '<input id="' . esc_attr( $qty_id ) . '" class="store-qty" type="number" value="1" min="1"' . ( $max ? ' max="' . $max . '"' : '' ) . ' step="1" inputmode="numeric">';
		$out .= '</span>';
		$out .= '<button type="button" class="store-add" data-store-add>' . esc_html( $label ) . '</button>';
		return $out . '</div>';
	}

	$out  = '<div class="store-buy store-buy-joined">';
	$out .= '<div class="store-buy-pill">';

	// A select rather than a number box: it is narrower, it cannot be typed into
	// nonsensically, and a stepper looks wrong fused against a button. It runs to the
	// stock on hand, or to ten when stock isn't counted.
	// Wrapped so the caret can be drawn as a pseudo-element on the wrapper. A native
	// select's arrow sits wherever the browser puts it — usually hard against the right
	// edge, leaving a gap between it and the number — and no amount of padding moves it.
	$out .= '<span class="store-qty-pick"' . $hide . '>';
	$out .= '<select id="' . esc_attr( $qty_id ) . '" class="store-qty" aria-label="Quantity">';
	for ( $n = 1, $top = $max ?: 10; $n <= $top; $n++ ) {
		$out .= '<option value="' . $n . '">' . $n . '</option>';
	}
	$out .= '</select>';
	$out .= '</span>';

	$out .= '<button type="button" class="store-add" data-store-add>';
	$out .= '<span class="store-add-label">' . esc_html( $label ) . '</span>';
	if ( $note !== '' ) $out .= '<span class="store-add-note">' . esc_html( $note ) . '</span>';
	$out .= '</button>';

	return $out . '</div></div>';
}

/**
 * This site's custom product fields (sp_store_product_setup): a label/value list on the
 * product page, or plain lines under the title on a card. Empty values are skipped, and a
 * site with no fields prints nothing. Each item carries its key as a class for site CSS.
 */
function sp_store_fields_html( int $product_id, string $where ): string {
	$items = '';
	foreach ( sp_store_product_setup()['fields'] as $key => $f ) {
		if ( empty( $f[ $where ] ) ) continue;
		$value = sp_store_field_display( $f, sp_store_field_value( $product_id, $key ) );
		if ( $value === '' ) continue;
		$items .= $where === 'card'
			? '<p class="store-card-field store-field-' . esc_attr( $key ) . '">' . esc_html( $value ) . '</p>'
			: '<div class="store-field store-field-' . esc_attr( $key ) . '"><dt>' . esc_html( $f['label'] ) . '</dt><dd>' . nl2br( esc_html( $value ) ) . '</dd></div>';
	}
	// Tags / categories the site moved up here ($setup['terms']), as archive links.
	if ( $where === 'page' ) {
		foreach ( sp_store_product_setup()['terms'] as $taxonomy => $label ) {
			$list = get_the_term_list( $product_id, $taxonomy, '', ', ', '' );
			if ( ! $list || is_wp_error( $list ) ) continue;
			$items .= '<div class="store-field store-field-' . esc_attr( $taxonomy === 'bp_product_tag' ? 'tags' : 'categories' ) . '"><dt>' . esc_html( $label ) . '</dt><dd>' . $list . '</dd></div>';
		}
	}
	if ( $items === '' ) return '';
	return $where === 'card' ? $items : '<dl class="store-single-fields">' . $items . '</dl>';
}

/** The whole single-product block: gallery, price, picker, buy control. */
function sp_store_single_product( int $product_id ): string {
	$variants = sp_store_get_variants( $product_id, true );
	if ( ! $variants ) {
		return '<p class="store-empty">This product is not available.</p>';
	}

	$names   = sp_store_option_names( $product_id );
	$payload = sp_store_variant_payload( $product_id );
	$first   = $variants[0];

	$out = '<div class="store-single" data-product="' . (int) $product_id . '">';

	// ---- Gallery
	$out .= sp_store_gallery_html( $product_id, $first );

	// ---- Detail
	$out .= '<div class="store-single-detail">';
	$out .= '<h1 class="store-single-title">' . esc_html( get_the_title( $product_id ) ) . '</h1>';
	$out .= sp_store_fields_html( $product_id, 'page' );

	// Rendered server-side for the first variant, not left to JS, so the right price is
	// on the page even if the script never runs.
	$was = sp_store_variant_on_sale( $first ) ? sp_store_money( (int) $first['price_cents'], (string) $first['currency'] ) : '';
	$out .= '<p class="store-single-price' . ( $was !== '' ? ' is-sale' : '' ) . '" data-store-price>'
		. sp_store_money( sp_store_variant_price( $first ), (string) $first['currency'] ) . '</p>';
	$out .= '<p class="store-single-was" data-store-was' . ( $was === '' ? ' hidden' : '' ) . '>' . $was . '</p>';

	// ---- Option pickers, in whichever style the store is set to
	if ( $names ) {
		$out .= sp_store_option_pickers( $product_id, $names, $variants );
	}

	$out .= '<p class="store-stock" data-store-stock></p>';

	// ---- Buy control, self-gating on the phase 3 cart API.
	if ( sp_store_cart_ready() ) {
		$out .= sp_store_buy_control( $product_id, sp_store_qty_max( $first ) );
	} elseif ( current_user_can( 'edit_posts' ) ) {
		$out .= '<p class="store-notice">Checkout is not wired up on this site yet, so the Add to Cart button is hidden from customers. Only logged-in staff see this message.</p>';
	}

	// Waitlist (product editor: "Offer a waitlist when sold out"). Hidden until the chosen option is
	// sold out; script-store.js shows it and joins for THAT option. The message is a div, not a p:
	// script-pages.js deletes empty paragraphs.
	if ( function_exists( 'sp_waitlist_product_on' ) && sp_waitlist_product_on( $product_id ) ) {
		$out .= '<div class="store-waitlist" data-store-waitlist hidden>'
			. '<p class="store-waitlist-note">Sold out. Join the waitlist and we&rsquo;ll email you as soon as it&rsquo;s back in stock.</p>'
			. '<form class="store-waitlist-form" novalidate>'
			. '<div class="store-field"><input type="text" name="name" placeholder="Name" autocomplete="name" aria-label="Name"></div>'
			. '<div class="store-field"><input type="email" name="email" placeholder="Email" autocomplete="email" aria-label="Email"></div>'
			. '<input type="text" name="website" class="store-waitlist-hp" tabindex="-1" autocomplete="off" aria-hidden="true">'
			. '<button type="submit">Join Waitlist</button>'
			. '</form>'
			. '<div class="store-waitlist-msg" data-store-waitlist-msg role="status" hidden></div>'
			. '</div>';
	}

	// The short description beside the buy button — only when the client actually WROTE
	// one. Read the raw post_excerpt field, never get_the_excerpt(): that manufactures an
	// excerpt by truncating the content when none is set, so on every product without a
	// hand-written one the full description would print below and a chopped copy of the
	// same text would print here. Which is exactly what it did.
	//
	// Allowed HTML (wp_kses_post), not escaped: a short description is often a bulleted
	// list, and every shop migrated from WooCommerce arrives with HTML in it. Escaping it
	// printed the tags themselves as text beside the buy button.
	$excerpt = trim( (string) get_post_field( 'post_excerpt', $product_id ) );
	if ( $excerpt !== '' ) {
		$out .= '<div class="store-single-excerpt">' . wpautop( wp_kses_post( $excerpt ) ) . '</div>';
	}

	$out .= '</div></div>';

	// The picker's data. wp_json_encode escapes for safe embedding in a script block.
	$out .= '<script type="application/json" id="store-variants-' . (int) $product_id . '">'
		. wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		. '</script>';

	return $out;
}

/** [store-product id="123"] — drop one product's buy block into any page. */
add_shortcode( 'store-product', 'sp_store_product_shortcode' );
function sp_store_product_shortcode( $atts ): string {
	if ( ! sp_store_active() ) return '';

	$atts       = shortcode_atts( [ 'id' => 0 ], $atts, 'store-product' );
	$product_id = (int) $atts['id'];
	if ( ! $product_id || get_post_type( $product_id ) !== SITE_PULSE_STORE_CPT ) return '';

	sp_store_enqueue_front();
	return sp_store_single_product( $product_id );
}


/*--------------------------------------------------------------
# Templates
--------------------------------------------------------------*/

/**
 * Serve the store's own templates from the parent theme.
 *
 * WordPress already looks for single-bp_product.php and archive-bp_product.php in
 * the theme, so this only matters for a CHILD theme: without it, a child theme
 * that has neither file falls back to its own single.php and the product renders
 * as a blog post. A child theme that DOES define one still wins, because
 * locate_template() is checked first.
 */
add_filter( 'template_include', 'sp_store_template_include', 20 );
function sp_store_template_include( $template ) {
	if ( ! sp_store_active() ) return $template;

	$wanted = '';
	if ( is_singular( SITE_PULSE_STORE_CPT ) ) {
		$wanted = 'single-' . SITE_PULSE_STORE_CPT . '.php';
	} elseif ( is_post_type_archive( SITE_PULSE_STORE_CPT ) || is_tax( [ 'bp_product_cat', 'bp_product_tag' ] ) ) {
		$wanted = 'archive-' . SITE_PULSE_STORE_CPT . '.php';
	}
	if ( $wanted === '' ) return $template;

	$child = locate_template( [ $wanted ] );
	if ( $child ) return $child;

	$parent = get_template_directory() . '/' . $wanted;
	return file_exists( $parent ) ? $parent : $template;
}


/*--------------------------------------------------------------
# Catalog as the Home Page
--------------------------------------------------------------*/

/**
 * A shop-only site (the store on its own subdomain, the business's real site elsewhere)
 * has no home page of its own: the catalog IS the home page. Opt in from the child theme:
 *   add_filter( 'sp_store_catalog_is_home', '__return_true' );
 * The site root then renders the product archive (sorting, paging and categories all
 * work), every link to the archive points at the root, and /{slug}/ 301s there so the
 * catalog has one address. Products stay at /{slug}/{product}.
 */
function sp_store_catalog_is_home(): bool {
	return sp_store_active() && (bool) apply_filters( 'sp_store_catalog_is_home', false );
}

add_filter( 'request', 'sp_store_catalog_home_request' );
function sp_store_catalog_home_request( array $vars ): array {
	if ( is_admin() || ! sp_store_catalog_is_home() ) return $vars;

	// Only the bare root, or its /page/N/ — anything else (search, feeds, previews) is left alone.
	if ( $vars && array_keys( $vars ) !== [ 'paged' ] ) return $vars;

	$GLOBALS['sp_store_catalog_at_root'] = true;
	return $vars + [ 'post_type' => SITE_PULSE_STORE_CPT ];
}

add_filter( 'post_type_archive_link', 'sp_store_catalog_home_link', 10, 2 );
function sp_store_catalog_home_link( $link, $post_type ) {
	return $post_type === SITE_PULSE_STORE_CPT && sp_store_catalog_is_home() ? home_url( '/' ) : $link;
}

add_action( 'template_redirect', 'sp_store_catalog_home_redirect', 1 );
function sp_store_catalog_home_redirect(): void {
	if ( ! sp_store_catalog_is_home() || ! empty( $GLOBALS['sp_store_catalog_at_root'] ) ) return;
	if ( ! is_post_type_archive( SITE_PULSE_STORE_CPT ) || is_tax() ) return;

	$paged = (int) get_query_var( 'paged' );
	$url   = $paged > 1 ? home_url( user_trailingslashit( 'page/' . $paged, 'paged' ) ) : home_url( '/' );
	if ( ! empty( $_SERVER['QUERY_STRING'] ) ) $url .= '?' . $_SERVER['QUERY_STRING'];

	wp_safe_redirect( $url, 301 );
	exit;
}

// The root is the catalog, not a page, so WordPress's own canonical redirect must not
// "correct" it to /{slug}/ or to the old static front page.
add_filter( 'redirect_canonical', 'sp_store_catalog_home_canonical' );
function sp_store_catalog_home_canonical( $redirect ) {
	return empty( $GLOBALS['sp_store_catalog_at_root'] ) ? $redirect : false;
}
