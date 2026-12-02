<?php
/* Battle Plan Web Design — Site Pulse: Store Products & Inventory

/*--------------------------------------------------------------
Store → Products and Store → Inventory: the client edits their own catalogue
from their Site Pulse login, without ever seeing wp-admin.

SAME RECORDS, SAME SAVE. A product is still a bp_product post with its variants
in the variants table. This file writes the post with wp_insert_post() /
wp_update_post() and hands everything else to sp_store_save_product_data() —
the one function the wp-admin metaboxes also end in. Edit a product in either
place and it lands identically: permalink, sitemap, schema, revisions, SEO.

PERMISSIONS ARE SITE PULSE'S, DELIBERATELY. A store manager is often a
Subscriber in WordPress terms, with no edit_posts at all. Every endpoint here
gates on the Site Pulse `manage_products` permission and then writes in a
trusted context — it does NOT defer to WordPress capabilities. That is the
design, not an oversight: Site Pulse's permission model is the one the client
actually manages. (wp_insert_post() checks no capability itself; kses still
runs on content for a user without unfiltered_html, which is the right outcome.)

PHOTOS ARE REAL ATTACHMENTS — wp_handle_upload() + wp_insert_attachment(), the
Jobsite GEO route — so media-replace, alt-sync and the framework's WebP and
rename filters work on product images exactly as on uploads made in wp-admin.

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Reading & Formatting
# Saving
# Inventory
# AJAX — Products
# AJAX — Categories
# AJAX — Tags
# AJAX — Inventory
--------------------------------------------------------------*/

if ( ! defined( 'ABSPATH' ) ) exit;


/*--------------------------------------------------------------
# Reading & Formatting
--------------------------------------------------------------*/

/** The post statuses the editor offers, in the words a shop owner uses. */
function sp_store_product_statuses(): array {
	return [
		'publish' => 'For sale',
		'draft'   => 'Hidden (draft)',
	];
}

/**
 * How a product's stock reads at a glance, across every variant:
 * "Not tracked", "24 in stock", "2 left", "Sold out", "1 of 3 sold out".
 */
function sp_store_stock_summary( int $product_id ): array {
	$tracked = 0;
	$units   = 0;
	$out     = 0;
	$low     = 0;
	$active  = sp_store_get_variants( $product_id, true );

	foreach ( $active as $v ) {
		if ( ! (int) $v['track_stock'] ) continue;
		$tracked++;
		$avail = (int) sp_store_available( $v );
		$units += max( 0, $avail );
		if ( $avail <= 0 && ! (int) $v['allow_backorder'] ) $out++;
		elseif ( $avail > 0 && $avail <= sp_store_low_threshold( $v ) ) $low++;
	}

	if ( ! $tracked )                return [ 'label' => 'Not tracked', 'tone' => 'muted' ];
	if ( $out && $out === $tracked ) return [ 'label' => 'Sold out', 'tone' => 'danger' ];
	if ( $out )                      return [ 'label' => $out . ' of ' . count( $active ) . ' sold out', 'tone' => 'warning' ];
	if ( $low )                      return [ 'label' => $units . ' left', 'tone' => 'warning' ];
	return [ 'label' => $units . ' in stock', 'tone' => 'success' ];
}

/**
 * When a variant counts as "running low". Its own setting when one is saved,
 * otherwise 3 — a warning nobody configured is still better than none.
 */
function sp_store_low_threshold( array $variant ): int {
	$set = (int) ( $variant['low_stock_at'] ?? 0 );
	return $set > 0 ? $set : 3;
}

/** One line in the products list. */
function sp_store_product_row( WP_Post $post ): array {
	$id    = (int) $post->ID;
	$terms = get_the_terms( $id, 'bp_product_cat' );
	$tags  = get_the_terms( $id, 'bp_product_tag' );
	$thumb = 0;
	$gallery = sp_store_gallery( $id );
	if ( $gallery ) $thumb = (int) $gallery[0]['id'];
	elseif ( has_post_thumbnail( $id ) ) $thumb = (int) get_post_thumbnail_id( $id );

	return [
		'id'         => $id,
		'title'      => get_the_title( $post ) ?: '(no name)',
		'status'     => (string) $post->post_status,
		'for_sale'   => $post->post_status === 'publish',
		'thumb'      => $thumb ? (string) wp_get_attachment_image_url( $thumb, 'thumbnail' ) : '',
		'price'      => html_entity_decode( wp_strip_all_tags( sp_store_price_range_label( $id ) ), ENT_QUOTES, 'UTF-8' ),
		'on_sale'    => ! empty( sp_store_price_range( $id )['on_sale'] ),
		'stock'      => sp_store_stock_summary( $id ),
		'variants'   => count( sp_store_get_variants( $id, true ) ),
		'categories' => ( $terms && ! is_wp_error( $terms ) ) ? wp_list_pluck( $terms, 'name' ) : [],
		'tags'       => ( $tags && ! is_wp_error( $tags ) ) ? wp_list_pluck( $tags, 'name' ) : [],
		'url'        => (string) get_permalink( $id ),
	];
}

/** A page of products for the list. */
function sp_store_query_products( array $args ): array {
	$per_page = 25;
	$status   = (string) ( $args['status'] ?? '' );

	$q = [
		'post_type'      => SITE_PULSE_STORE_CPT,
		'post_status'    => isset( sp_store_product_statuses()[ $status ] ) ? $status : [ 'publish', 'draft', 'pending', 'private', 'future' ],
		'posts_per_page' => $per_page,
		'paged'          => max( 1, (int) ( $args['page'] ?? 1 ) ),
		'orderby'        => [ 'menu_order' => 'ASC', 'title' => 'ASC' ],
		'no_found_rows'  => false,
	];

	$search = trim( (string) ( $args['search'] ?? '' ) );
	if ( $search !== '' ) $q['s'] = $search;

	$tax = [];
	$cat = (int) ( $args['category'] ?? 0 );
	if ( $cat ) $tax[] = [ 'taxonomy' => 'bp_product_cat', 'field' => 'term_id', 'terms' => $cat ];
	$tag = (int) ( $args['tag'] ?? 0 );
	if ( $tag ) $tax[] = [ 'taxonomy' => 'bp_product_tag', 'field' => 'term_id', 'terms' => $tag ];
	if ( $tax ) $q['tax_query'] = array_merge( [ 'relation' => 'AND' ], $tax );

	switch ( (string) ( $args['sort'] ?? '' ) ) {
		case 'az':         $q['orderby'] = [ 'title' => 'ASC', 'ID' => 'ASC' ]; break;
		case 'za':         $q['orderby'] = [ 'title' => 'DESC', 'ID' => 'DESC' ]; break;
		case 'newest':     $q['orderby'] = [ 'date' => 'DESC', 'ID' => 'DESC' ]; break;
		case 'price-low':  $q['meta_key'] = '_sp_store_sort_price'; $q['orderby'] = [ 'meta_value_num' => 'ASC', 'title' => 'ASC', 'ID' => 'ASC' ]; break;
		case 'price-high': $q['meta_key'] = '_sp_store_sort_price'; $q['orderby'] = [ 'meta_value_num' => 'DESC', 'title' => 'ASC', 'ID' => 'ASC' ]; break;
	}

	$query = new WP_Query( $q );
	return [
		'products' => array_map( 'sp_store_product_row', $query->posts ),
		'page'     => (int) $q['paged'],
		'pages'    => max( 1, (int) $query->max_num_pages ),
		'total'    => (int) $query->found_posts,
	];
}

/**
 * term_id => number of products carrying it, hidden (draft) ones included. One query
 * for every count rather than one per term; the term's own `count` is published-only.
 */
function sp_store_term_counts( string $taxonomy ): array {
	global $wpdb;
	$counts = [];
	$rows   = $wpdb->get_results( $wpdb->prepare(
		"SELECT tt.term_id AS term_id, COUNT( DISTINCT p.ID ) AS n
		   FROM {$wpdb->term_taxonomy} tt
		   INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
		   INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
		  WHERE tt.taxonomy = %s
		    AND p.post_type = %s
		    AND p.post_status IN ( 'publish', 'draft', 'pending', 'private' )
		  GROUP BY tt.term_id",
		$taxonomy,
		SITE_PULSE_STORE_CPT
	) );
	foreach ( (array) $rows as $r ) $counts[ (int) $r->term_id ] = (int) $r->n;
	return $counts;
}

/**
 * Every category with the number of products in it, for Store → Categories.
 *
 * The count is worked out here rather than read from the term's own `count`, which
 * WordPress maintains for PUBLISHED posts only. A shop owner reading this screen
 * wants hidden (draft) products counted too, or the number will not agree with the
 * one the Products screen shows them two clicks away.
 */
function sp_store_category_rows(): array {
	$terms = get_terms( [ 'taxonomy' => 'bp_product_cat', 'hide_empty' => false, 'orderby' => 'name' ] );
	if ( is_wp_error( $terms ) || ! $terms ) return [];

	$counts = sp_store_term_counts( 'bp_product_cat' );

	$by_parent = [];
	foreach ( $terms as $t ) $by_parent[ (int) $t->parent ][] = $t;

	$out  = [];
	$walk = static function ( int $parent, int $depth ) use ( &$walk, &$out, $by_parent, $counts ) {
		foreach ( $by_parent[ $parent ] ?? [] as $t ) {
			$id   = (int) $t->term_id;
			$link = get_term_link( $t );
			$out[] = [
				'id'       => $id,
				'name'     => (string) $t->name,
				'parent'   => (int) $t->parent,
				'depth'    => $depth,
				'count'    => (int) ( $counts[ $id ] ?? 0 ),
				'children' => count( $by_parent[ $id ] ?? [] ),
				'link'     => is_wp_error( $link ) ? '' : (string) $link,
			];
			$walk( $id, $depth + 1 );
		}
	};
	$walk( 0, 0 );
	return $out;
}

/**
 * Create ($id = 0) or rename a category. Returns the term id, or WP_Error.
 *
 * The SLUG is deliberately left alone on a rename. It is the category's public web
 * address, and rewriting it would 404 every link already pointing there — from the
 * site's own menus to anything Google has indexed. A shop owner fixing a typo in a
 * name is not asking for that, so the screen says so in as many words.
 */
function sp_store_category_write( int $id, string $name, int $parent ) {
	$name   = trim( sanitize_text_field( $name ) );
	$parent = max( 0, $parent );
	if ( $name === '' ) return new WP_Error( 'name', 'Type a name for the category.' );

	if ( $id <= 0 ) return wp_insert_term( $name, 'bp_product_cat', [ 'parent' => $parent ] );

	if ( ! term_exists( $id, 'bp_product_cat' ) ) return new WP_Error( 'gone', 'That category no longer exists.' );

	// A category cannot sit inside itself or inside one of its own descendants —
	// wp_update_term() does not check, and the loop would orphan the whole branch.
	$kids = array_map( 'intval', (array) get_term_children( $id, 'bp_product_cat' ) );
	if ( $parent === $id || in_array( $parent, $kids, true ) ) {
		return new WP_Error( 'parent', 'A category cannot go inside itself.' );
	}

	return wp_update_term( $id, 'bp_product_cat', [ 'name' => $name, 'parent' => $parent ] );
}

/** Every category, for the picker. Flat, with depth for indenting. */
function sp_store_category_choices(): array {
	$terms = get_terms( [ 'taxonomy' => 'bp_product_cat', 'hide_empty' => false, 'orderby' => 'name' ] );
	if ( is_wp_error( $terms ) ) return [];

	$by_parent = [];
	foreach ( $terms as $t ) $by_parent[ (int) $t->parent ][] = $t;

	$out  = [];
	$walk = static function ( int $parent, int $depth ) use ( &$walk, &$out, $by_parent ) {
		foreach ( $by_parent[ $parent ] ?? [] as $t ) {
			$out[] = [ 'id' => (int) $t->term_id, 'name' => (string) $t->name, 'depth' => $depth ];
			$walk( (int) $t->term_id, $depth + 1 );
		}
	};
	$walk( 0, 0 );
	return $out;
}

/**
 * Every tag with the number of products carrying it, for Store → Tags. Flat — tags
 * have no parents — and counted the same way as categories (hidden products included).
 */
function sp_store_tag_rows(): array {
	$terms = get_terms( [ 'taxonomy' => 'bp_product_tag', 'hide_empty' => false, 'orderby' => 'name' ] );
	if ( is_wp_error( $terms ) || ! $terms ) return [];

	$counts = sp_store_term_counts( 'bp_product_tag' );
	$out    = [];
	foreach ( $terms as $t ) {
		$link  = get_term_link( $t );
		$out[] = [
			'id'    => (int) $t->term_id,
			'name'  => (string) $t->name,
			'count' => (int) ( $counts[ (int) $t->term_id ] ?? 0 ),
			'link'  => is_wp_error( $link ) ? '' : (string) $link,
		];
	}
	return $out;
}

/** Create ($id = 0) or rename a tag. Slug left alone on rename, as with categories. */
function sp_store_tag_write( int $id, string $name ) {
	$name = trim( sanitize_text_field( $name ) );
	if ( $name === '' ) return new WP_Error( 'name', 'Type a name for the tag.' );
	if ( $id <= 0 ) return wp_insert_term( $name, 'bp_product_tag' );
	if ( ! term_exists( $id, 'bp_product_tag' ) ) return new WP_Error( 'gone', 'That tag no longer exists.' );
	return wp_update_term( $id, 'bp_product_tag', [ 'name' => $name ] );
}

/** Every tag, for the picker. Same shape as the category choices (depth always 0). */
function sp_store_tag_choices(): array {
	$terms = get_terms( [ 'taxonomy' => 'bp_product_tag', 'hide_empty' => false, 'orderby' => 'name' ] );
	if ( is_wp_error( $terms ) ) return [];
	return array_map( static fn( $t ) => [ 'id' => (int) $t->term_id, 'name' => (string) $t->name, 'depth' => 0 ], $terms );
}

/**
 * Everything the editor needs for one product. $id 0 is a blank new product, so the
 * editor has one shape to render whether it is creating or editing.
 */
function sp_store_product_for_editor( int $id ): array {
	$post = $id ? get_post( $id ) : null;
	if ( $id && ( ! $post || $post->post_type !== SITE_PULSE_STORE_CPT ) ) return [];

	$variants = [];
	foreach ( $id ? sp_store_get_variants( $id ) : [] as $v ) {
		$variants[] = [
			'id'              => (int) $v['id'],
			'option1'         => (string) $v['option1'],
			'option2'         => (string) $v['option2'],
			'option3'         => (string) $v['option3'],
			'sku'             => (string) $v['sku'],
			'price'           => sp_store_price_input( (int) $v['price_cents'] ),
			'sale_price'      => sp_store_price_input( (int) $v['sale_price_cents'] ),
			'stock'           => (int) $v['stock'],
			'committed'       => (int) $v['stock_committed'],
			'track_stock'     => (int) $v['track_stock'] === 1,
			'show_stock'      => (int) ( $v['show_stock'] ?? 1 ) === 1,
			'allow_backorder' => (int) $v['allow_backorder'] === 1,
			'weight_grams'    => (int) $v['weight_grams'],
			'archived'        => $v['status'] === 'archived',
		];
	}

	$gallery = [];
	foreach ( $id ? sp_store_gallery( $id ) : [] as $item ) {
		$gallery[] = [
			'id'  => (int) $item['id'],
			'tag' => (string) $item['tag'],
			'url' => (string) wp_get_attachment_image_url( (int) $item['id'], 'medium' ),
		];
	}
	// An older product with only a Featured Image: show it as the first photo, so
	// saving from here does not appear to have thrown the picture away.
	if ( ! $gallery && $id && has_post_thumbnail( $id ) ) {
		$tid = (int) get_post_thumbnail_id( $id );
		$gallery[] = [ 'id' => $tid, 'tag' => '', 'url' => (string) wp_get_attachment_image_url( $tid, 'medium' ) ];
	}

	$terms = $id ? wp_get_object_terms( $id, 'bp_product_cat', [ 'fields' => 'ids' ] ) : [];
	$tags  = $id ? wp_get_object_terms( $id, 'bp_product_tag', [ 'fields' => 'ids' ] ) : [];

	return [
		'id'          => $id,
		'title'       => $post ? (string) $post->post_title : '',
		'status'      => $post ? ( $post->post_status === 'publish' ? 'publish' : 'draft' ) : 'publish',   // a new product starts For Sale (was Hidden until 2026-11-21)
		// Paragraphs back for the visual editor; block-editor content is passed through untouched.
		'content'     => $post ? ( has_blocks( $post->post_content ) ? (string) $post->post_content : sp_markup_for_editor( (string) $post->post_content ) ) : '',
		'menu_order'  => $post ? (int) $post->menu_order : 0,
		'categories'  => is_wp_error( $terms ) ? [] : array_map( 'intval', $terms ),
		'tags'        => is_wp_error( $tags ) ? [] : array_map( 'intval', $tags ),
		'options'     => $id ? sp_store_options( $id ) : [],
		'variants'    => $variants,
		'gallery'     => $gallery,
		'ships'       => $id ? sp_store_product_ships( $id ) : true,
		'kind'        => sp_store_product_kind( $id ),
		'waitlist'    => $id && function_exists( 'sp_waitlist_product_on' ) ? sp_waitlist_product_on( $id ) : false,
		'seo_title'   => $id && defined( 'BP_SEO_TITLE' ) ? (string) get_post_meta( $id, BP_SEO_TITLE, true ) : '',
		'seo_desc'    => $id && defined( 'BP_SEO_DESC' ) ? (string) get_post_meta( $id, BP_SEO_DESC, true ) : '',
		'url'         => $id ? (string) get_permalink( $id ) : '',
		// The block editor is still there for the rare product that needs more than
		// this screen offers; staff who can use wp-admin get a way in.
		'wp_edit_url' => $id && current_user_can( 'edit_post', $id ) ? (string) get_edit_post_link( $id, 'raw' ) : '',
		// Content written in the block editor carries block markup this editor would
		// flatten. Say so instead of quietly stripping it on the next save.
		'has_blocks'  => $post ? has_blocks( $post->post_content ) : false,
		'currency'    => sp_store_currency(),
		// Extras, each present only while its feature is on — the editor draws an Extras
		// section only when something is here.
		'extras'      => sp_store_product_extras( $id ),
		// This site's own layout and product fields (sp_store_product_setup filter).
		'setup'       => sp_store_setup_for_editor( $id ),
	];
}

/*--------------------------------------------------------------
# Per-site customization (sp_store_product_setup)
--------------------------------------------------------------*/

/**
 * One store's own editor layout and product fields, set from the SITE's code, never here.
 * Every shop sells something different (an art gallery wants Artist / Size / Date and no
 * description box; a T-shirt shop wants none of that), so the framework only provides the
 * hook. In the child theme's functions-site.php:
 *
 *   add_filter( 'sp_store_product_setup', function ( $setup ) {
 *       $setup['hide']   = [ 'description' ];   // description | categories | tags | seo
 *       $setup['fields'] = [
 *           'artist' => [ 'label' => 'Artist', 'card' => true ],
 *           'size'   => [ 'label' => 'Size', 'placeholder' => '24 x 36 in' ],
 *           'year'   => [ 'label' => 'Date' ],
 *       ];
 *       return $setup;
 *   } );
 *
 * Field keys: label (required), type text|textarea|number|date|select, options (select:
 * value => label, or a plain list), placeholder, hint, page (show on the product page,
 * default true), card (show under the title on shop cards, default false).
 * Values live in post meta _sp_store_field_{key}. Hiding a section never deletes what is
 * in it: a hidden description keeps its saved text.
 *
 * $setup['terms'] = [ 'tags' => 'Media' ] (or 'categories' => '...') moves that list off
 * the bottom of the product page and into the details list, under that label, after the
 * fields. Links still go to the tag/category archive.
 */
function sp_store_product_setup(): array {
	static $setup = null;
	if ( $setup !== null ) return $setup;

	$raw   = (array) apply_filters( 'sp_store_product_setup', [ 'hide' => [], 'fields' => [] ] );
	$hide  = array_values( array_intersect( array_map( 'strval', (array) ( $raw['hide'] ?? [] ) ), [ 'description', 'categories', 'tags', 'seo' ] ) );
	$types = [ 'text', 'textarea', 'number', 'date', 'select' ];

	$fields = [];
	foreach ( (array) ( $raw['fields'] ?? [] ) as $key => $f ) {
		$key = sanitize_key( (string) $key );
		if ( $key === '' || ! is_array( $f ) || trim( (string) ( $f['label'] ?? '' ) ) === '' ) continue;
		$type    = (string) ( $f['type'] ?? 'text' );
		if ( ! in_array( $type, $types, true ) ) $type = 'text';
		// A plain list ['Oil','Acrylic'] stores the text; a map [ 12 => 'Name' ] stores the key.
		$raw_opts = (array) ( $f['options'] ?? [] );
		$is_list  = array_values( $raw_opts ) === $raw_opts;
		$options  = [];
		foreach ( $raw_opts as $k => $v ) {
			$options[ $is_list ? (string) $v : (string) $k ] = (string) $v;
		}
		$fields[ $key ] = [
			'key'         => $key,
			'label'       => (string) $f['label'],
			'type'        => $type,
			'options'     => $options,
			'placeholder' => (string) ( $f['placeholder'] ?? '' ),
			'hint'        => (string) ( $f['hint'] ?? '' ),
			'page'        => ! array_key_exists( 'page', $f ) || ! empty( $f['page'] ),
			'card'        => ! empty( $f['card'] ),
		];
	}
	$terms = [];
	foreach ( (array) ( $raw['terms'] ?? [] ) as $which => $label ) {
		$tax = [ 'tags' => 'bp_product_tag', 'categories' => 'bp_product_cat' ][ $which ] ?? '';
		if ( $tax !== '' && trim( (string) $label ) !== '' ) $terms[ $tax ] = (string) $label;
	}

	return $setup = [ 'hide' => $hide, 'fields' => $fields, 'terms' => $terms ];
}

/** Has the site moved this taxonomy's list into the product details (so the page skips its usual line)? */
function sp_store_terms_moved( string $taxonomy ): bool {
	return isset( sp_store_product_setup()['terms'][ $taxonomy ] );
}

/** A product's stored value for one custom field (raw, as saved). */
function sp_store_field_value( int $product_id, string $key ): string {
	return (string) get_post_meta( $product_id, '_sp_store_field_' . $key, true );
}

/** A value made fit for display: dates in the site's format, select values as their label. */
function sp_store_field_display( array $field, string $value ): string {
	if ( $value === '' ) return '';
	if ( $field['type'] === 'date' ) {
		$ts = strtotime( $value );
		return $ts ? date_i18n( get_option( 'date_format' ), $ts ) : $value;
	}
	if ( $field['type'] === 'select' ) return $field['options'][ $value ] ?? $value;
	return $value;
}

/** Clean one submitted value by its field type. */
function sp_store_field_clean( array $field, $value ): string {
	$value = wp_unslash( (string) $value );
	switch ( $field['type'] ) {
		case 'textarea': return sanitize_textarea_field( $value );
		case 'number':   return is_numeric( trim( $value ) ) ? (string) ( trim( $value ) + 0 ) : '';
		case 'date':     return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
		case 'select':   return array_key_exists( $value, $field['options'] ) ? $value : '';
		default:         return sanitize_text_field( $value );
	}
}

/** The editor's copy: what to hide, and each field with this product's value. */
function sp_store_setup_for_editor( int $id ): array {
	$setup  = sp_store_product_setup();
	$fields = [];
	foreach ( $setup['fields'] as $key => $f ) {
		$fields[] = [
			'key'         => $key,
			'label'       => $f['label'],
			'type'        => $f['type'],
			'options'     => array_map( static fn( $v, $l ) => [ 'value' => (string) $v, 'label' => $l ], array_keys( $f['options'] ), $f['options'] ),
			'placeholder' => $f['placeholder'],
			'hint'        => $f['hint'],
			'value'       => $id ? sp_store_field_value( $id, $key ) : '',
		];
	}
	return [ 'hide' => $setup['hide'], 'fields' => $fields ];
}

/**
 * What sort of thing a product is: product (tangible) | membership | download.
 *
 * Only a label for the editor's radio. Shipping is still the `ships` flag on its own, so
 * a tangible product that is picked up in store (unticked Ships) stays a product. Products
 * saved before the radio existed are read from what they already have.
 */
function sp_store_product_kind( int $id ): string {
	if ( ! $id ) return 'product';
	$kind = (string) get_post_meta( $id, '_sp_store_kind', true );
	if ( in_array( $kind, [ 'product', 'membership', 'download' ], true ) ) return $kind;
	if ( sp_store_product_ships( $id ) ) return 'product';
	if ( function_exists( 'sp_member_product_plan' ) && sp_member_product_plan( $id ) ) return 'membership';
	if ( function_exists( 'sp_store_downloads_for_editor' ) && sp_store_downloads_for_editor( $id ) ) return 'download';
	return 'product';
}

/** The Extras the editor should offer for this product, keyed by feature. Empty = no Extras section. */
function sp_store_product_extras( int $id ): array {
	$out = [];
	if ( function_exists( 'sp_store_members_on' ) && sp_store_members_on() ) {
		$out['membership'] = [
			'plan'  => $id ? sp_member_product_plan( $id ) : 0,
			'plans' => array_map( static fn( $p ) => [ 'id' => (int) $p['id'], 'name' => $p['name'] . ' (' . sp_member_plan_length_label( $p ) . ')' ], sp_member_plans( true ) ),
		];
	}
	if ( function_exists( 'sp_store_downloads_on' ) && sp_store_downloads_on() ) {
		$out['downloads'] = [
			'files' => $id ? sp_store_downloads_for_editor( $id ) : [],
			'types' => '.' . implode( ',.', sp_store_download_types() ),
			'max'   => size_format( wp_max_upload_size() ),
		];
	}
	if ( function_exists( 'sp_store_agreements_on' ) && sp_store_agreements_on() ) {
		$out['agreements'] = [
			'chosen' => $id ? sp_store_product_agreements( $id ) : [],
			'all'    => array_values( array_map( static fn( $a ) => [ 'id' => $a['id'], 'title' => $a['title'], 'signature' => $a['signature'] ], sp_store_agreements() ) ),
		];
	}
	return $out;
}


/*--------------------------------------------------------------
# Saving
--------------------------------------------------------------*/

/**
 * Create or update a product from the Site Pulse editor.
 *
 * The post fields are written here; everything commercial goes to
 * sp_store_save_product_data(), the same function wp-admin's metaboxes call.
 *
 * @param array $data id, title, status, content, menu_order, categories[], tags[], seo_title,
 *                    seo_desc, ships, options[], variants[], gallery[]
 * @return array|WP_Error [ 'id' => int, 'warnings' => string[] ]
 */
function sp_store_save_product_from_site_pulse( array $data, int $user_id ) {
	$id    = (int) ( $data['id'] ?? 0 );
	$title = trim( sanitize_text_field( (string) ( $data['title'] ?? '' ) ) );
	if ( $title === '' ) return new WP_Error( 'sp_store_product', 'Give the product a name.' );

	if ( $id ) {
		$post = get_post( $id );
		if ( ! $post || $post->post_type !== SITE_PULSE_STORE_CPT ) return new WP_Error( 'sp_store_product', 'That product no longer exists.' );
	}

	$status = ( $data['status'] ?? '' ) === 'publish' ? 'publish' : 'draft';
	$fields = [
		'post_type'    => SITE_PULSE_STORE_CPT,
		'post_title'   => $title,
		'post_content' => wp_kses_post( (string) ( $data['content'] ?? '' ) ),
		'post_status'  => $status,
		'menu_order'   => (int) ( $data['menu_order'] ?? 0 ),
	];

	if ( $id ) {
		$fields['ID'] = $id;
		$result = wp_update_post( wp_slash( $fields ), true );
	} else {
		$fields['post_author'] = $user_id;
		$result = wp_insert_post( wp_slash( $fields ), true );
	}
	if ( is_wp_error( $result ) ) return $result;
	$id = (int) $result;

	// ---- Categories
	$cats = array_values( array_filter( array_map( 'intval', (array) ( $data['categories'] ?? [] ) ) ) );
	wp_set_object_terms( $id, $cats, 'bp_product_cat', false );

	// ---- Tags. Only touched when the editor sent them, so an older cached editor
	// (no Tags section yet) saving a product cannot wipe its tags.
	if ( array_key_exists( 'tags', $data ) && $data['tags'] !== null ) {
		$tags = array_values( array_filter( array_map( 'intval', (array) $data['tags'] ) ) );
		wp_set_object_terms( $id, $tags, 'bp_product_tag', false );
	}

	// ---- This site's custom fields. Only touched when the editor sent them, and only the
	// keys the site defines, so a field removed from the setup keeps its old meta untouched.
	if ( isset( $data['fields'] ) && is_array( $data['fields'] ) ) {
		foreach ( sp_store_product_setup()['fields'] as $key => $f ) {
			if ( ! array_key_exists( $key, $data['fields'] ) ) continue;
			$value = sp_store_field_clean( $f, $data['fields'][ $key ] );
			if ( $value === '' ) delete_post_meta( $id, '_sp_store_field_' . $key );
			else                 update_post_meta( $id, '_sp_store_field_' . $key, wp_slash( $value ) );
		}
	}

	// ---- SEO: a product made here must not ship with default meta, which would undo
	// the whole reason products are a post type.
	if ( defined( 'BP_SEO_TITLE' ) && defined( 'BP_SEO_DESC' ) ) {
		foreach ( [ BP_SEO_TITLE => 'seo_title', BP_SEO_DESC => 'seo_desc' ] as $meta => $key ) {
			$value = trim( sanitize_text_field( (string) ( $data[ $key ] ?? '' ) ) );
			if ( $value === '' ) delete_post_meta( $id, $meta );
			else                 update_post_meta( $id, $meta, $value );
		}
	}

	// ---- Photos. Only ones this product already had, or that this person just uploaded
	// and nobody has attached anywhere yet — never an arbitrary attachment id from the
	// browser, which could otherwise pull another post's image into this product.
	$had     = array_column( sp_store_gallery( $id ), 'id' );
	if ( has_post_thumbnail( $id ) ) $had[] = (int) get_post_thumbnail_id( $id );
	$gallery = [];
	foreach ( (array) ( $data['gallery'] ?? [] ) as $item ) {
		$aid = (int) ( $item['id'] ?? 0 );
		if ( ! $aid || get_post_type( $aid ) !== 'attachment' ) continue;
		$mine_new = (int) get_post_field( 'post_parent', $aid ) === 0 && (int) get_post_field( 'post_author', $aid ) === $user_id;
		if ( ! in_array( $aid, $had, true ) && ! $mine_new && (int) get_post_field( 'post_parent', $aid ) !== $id ) continue;

		if ( (int) get_post_field( 'post_parent', $aid ) === 0 ) {
			wp_update_post( [ 'ID' => $aid, 'post_parent' => $id ] );
		}
		$gallery[] = [ 'id' => $aid, 'tag' => (string) ( $item['tag'] ?? '' ) ];
	}

	$commerce = [
		'options'  => (array) ( $data['options'] ?? [] ),
		'gallery'  => $gallery,
		'variants' => (array) ( $data['variants'] ?? [] ),
		'ships'    => ! empty( $data['ships'] ),
	];
	if ( array_key_exists( 'grants_plan', $data ) ) $commerce['grants_plan'] = (int) $data['grants_plan'];
	if ( array_key_exists( 'agreements', $data ) )  $commerce['agreements']  = (array) $data['agreements'];
	$warnings = sp_store_save_product_data( $id, $commerce );

	if ( in_array( $data['kind'] ?? '', [ 'product', 'membership', 'download' ], true ) ) {
		update_post_meta( $id, '_sp_store_kind', $data['kind'] );
	}

	// "Offer a waitlist when sold out" (includes-site-pulse-waitlist.php).
	if ( array_key_exists( 'waitlist', $data ) ) {
		if ( $data['waitlist'] ) update_post_meta( $id, '_sp_store_waitlist', '1' );
		else                     delete_post_meta( $id, '_sp_store_waitlist' );
	}

	// The first photo doubles as the Featured Image, so cards, search results and
	// social shares all show the same picture as the product page.
	if ( $gallery ) set_post_thumbnail( $id, (int) $gallery[0]['id'] );
	else            delete_post_thumbnail( $id );

	if ( function_exists( 'site_pulse_log' ) ) {
		site_pulse_log( 'store_product', ( (int) ( $data['id'] ?? 0 ) ? 'Updated' : 'Added' ) . ' product "' . $title . '".', [ 'product_id' => $id, 'user_id' => $user_id ] );
	}

	return [ 'id' => $id, 'warnings' => $warnings ];
}


/*--------------------------------------------------------------
# Inventory
--------------------------------------------------------------*/

/** Tracked variants across the catalogue, lowest stock first. */
function sp_store_query_inventory( array $args ): array {
	global $wpdb;
	$v = sp_store_table( 'variants' );

	$where  = [ "v.track_stock = 1", "v.status = 'active'", "p.post_status NOT IN ('trash','auto-draft')" ];
	$params = [];

	$search = trim( (string) ( $args['search'] ?? '' ) );
	if ( $search !== '' ) {
		$like     = '%' . $wpdb->esc_like( $search ) . '%';
		$where[]  = '( p.post_title LIKE %s OR v.sku LIKE %s OR v.option1 LIKE %s OR v.option2 LIKE %s )';
		array_push( $params, $like, $like, $like, $like );
	}

	$avail  = '( v.stock - v.stock_committed )';
	$filter = (string) ( $args['filter'] ?? '' );
	if ( $filter === 'out' ) $where[] = "$avail <= 0";
	if ( $filter === 'low' ) $where[] = "$avail > 0 AND $avail <= ( CASE WHEN v.low_stock_at > 0 THEN v.low_stock_at ELSE 3 END )";

	$sql = "SELECT v.*, p.post_title FROM $v v JOIN {$wpdb->posts} p ON p.ID = v.product_id
	         WHERE " . implode( ' AND ', $where ) . " ORDER BY $avail ASC, p.post_title ASC, v.position ASC LIMIT 300";
	$rows = $wpdb->get_results( $params ? $wpdb->prepare( $sql, $params ) : $sql, ARRAY_A ) ?: [];

	return array_map( 'sp_store_inventory_row', $rows );
}

function sp_store_inventory_row( array $v ): array {
	$avail = (int) $v['stock'] - (int) $v['stock_committed'];
	if ( $avail <= 0 && ! (int) $v['allow_backorder'] ) $tone = [ 'Sold out', 'danger' ];
	elseif ( $avail <= 0 )                               $tone = [ 'Backordered', 'warning' ];
	elseif ( $avail <= sp_store_low_threshold( $v ) )    $tone = [ 'Running low', 'warning' ];
	else                                                 $tone = [ 'In stock', 'success' ];

	$label = sp_store_variant_label( $v );
	return [
		'variant_id'   => (int) $v['id'],
		'product_id'   => (int) $v['product_id'],
		'product'      => (string) ( $v['post_title'] ?? get_the_title( (int) $v['product_id'] ) ),
		'variant'      => $label === 'Default' ? '' : $label,
		'sku'          => (string) $v['sku'],
		'stock'        => (int) $v['stock'],
		'committed'    => (int) $v['stock_committed'],
		'available'    => $avail,
		'low_stock_at' => (int) $v['low_stock_at'],
		'state'        => [ 'label' => $tone[0], 'tone' => $tone[1] ],
	];
}

/**
 * Change one variant's stock the way staff think about it:
 *   received  N more arrived            (+N, "Restocked")
 *   counted   there are N on the shelf  (set to N, "Manual adjustment")
 *   lost      N damaged, lost or stolen (-N, "Damaged or lost")
 * Every one is a ledger row, through the same two functions the rest of the store uses.
 */
function sp_store_inventory_adjust( int $variant_id, string $mode, int $qty, string $note ) {
	$variant = sp_store_get_variant( $variant_id );
	if ( ! $variant ) return new WP_Error( 'sp_store_inventory', 'That item no longer exists.' );
	if ( $qty < 0 )   return new WP_Error( 'sp_store_inventory', 'Use a number of zero or more.' );

	switch ( $mode ) {
		case 'received':
			if ( ! $qty ) return new WP_Error( 'sp_store_inventory', 'Enter how many arrived.' );
			$ok = sp_store_adjust_stock( $variant_id, $qty, 'restock', 0, $note ?: 'Stock received' );
			break;
		case 'lost':
			if ( ! $qty ) return new WP_Error( 'sp_store_inventory', 'Enter how many were lost or damaged.' );
			$ok = sp_store_adjust_stock( $variant_id, -$qty, 'shrink', 0, $note ?: 'Damaged or lost' );
			break;
		case 'counted':
			$ok = sp_store_set_stock( $variant_id, $qty, 'manual', $note ?: 'Stock count' );
			break;
		default:
			return new WP_Error( 'sp_store_inventory', 'Choose what happened.' );
	}

	if ( ! $ok ) return new WP_Error( 'sp_store_inventory', 'Could not update the stock. Please try again.' );
	sp_store_flush_variant_cache( (int) $variant['product_id'] );
	sp_store_refresh_sort_meta( (int) $variant['product_id'] );
	return true;
}


/*--------------------------------------------------------------
# AJAX — Products
--------------------------------------------------------------*/

/** Nonce, module, then manage_products. Returns the acting (possibly impersonated) user. */
function sp_store_products_gate(): int {
	return sp_store_orders_gate( 'sp_store_can_manage_products', 'Editing products needs the "Manage products" permission.' );
}

add_action( 'wp_ajax_site_pulse_store_products', 'sp_store_ajax_products' );
function sp_store_ajax_products(): void {
	sp_store_products_gate();
	$out = sp_store_query_products( [
		'search'   => sanitize_text_field( wp_unslash( (string) ( $_POST['search'] ?? '' ) ) ),
		'status'   => sanitize_key( (string) ( $_POST['status'] ?? '' ) ),
		'category' => (int) ( $_POST['category'] ?? 0 ),
		'tag'      => (int) ( $_POST['tag'] ?? 0 ),
		'sort'     => sanitize_key( (string) ( $_POST['sort'] ?? '' ) ),
		'page'     => (int) ( $_POST['page'] ?? 1 ),
	] );
	$out['categories'] = sp_store_category_choices();
	$out['tags']       = sp_store_tag_choices();
	$out['shop_url']   = sp_store_shop_url();
	wp_send_json_success( $out );
}

add_action( 'wp_ajax_site_pulse_store_product_get', 'sp_store_ajax_product_get' );
function sp_store_ajax_product_get(): void {
	sp_store_products_gate();
	$product = sp_store_product_for_editor( (int) ( $_POST['id'] ?? 0 ) );
	if ( ! $product ) wp_send_json_error( [ 'message' => 'That product no longer exists.' ] );
	wp_send_json_success( [
		'product'    => $product,
		'categories' => sp_store_category_choices(),
		'tags'       => sp_store_tag_choices(),
		'statuses'   => sp_store_product_statuses(),
	] );
}

add_action( 'wp_ajax_site_pulse_store_product_save', 'sp_store_ajax_product_save' );
function sp_store_ajax_product_save(): void {
	$me = sp_store_products_gate();

	// The editor posts its structured parts as JSON strings — nested rows survive that
	// intact, where form-encoding three levels deep is where values go missing.
	$json = static function ( string $key ): array {
		$v = json_decode( wp_unslash( (string) ( $_POST[ $key ] ?? '' ) ), true );
		return is_array( $v ) ? $v : [];
	};

	$extras = [];
	if ( isset( $_POST['grants_plan'] ) && function_exists( 'sp_store_members_on' ) && sp_store_members_on() ) {
		$extras['grants_plan'] = (int) $_POST['grants_plan'];
	}
	if ( isset( $_POST['agreements'] ) && function_exists( 'sp_store_agreements_on' ) && sp_store_agreements_on() ) {
		$extras['agreements'] = array_map( 'intval', (array) ( json_decode( wp_unslash( (string) $_POST['agreements'] ), true ) ?: [] ) );
	}

	$result = sp_store_save_product_from_site_pulse( $extras + [
		'id'         => (int) ( $_POST['id'] ?? 0 ),
		'title'      => wp_unslash( (string) ( $_POST['title'] ?? '' ) ),
		'status'     => sanitize_key( (string) ( $_POST['status'] ?? 'draft' ) ),
		// Tidy markup + SEO headings (includes-site-pulse-markup.php); unchanged text is kept as saved.
		'content'    => sp_markup_clean_for_save( wp_unslash( (string) ( $_POST['content'] ?? '' ) ), ! empty( $_POST['id'] ) ? (string) get_post_field( 'post_content', (int) $_POST['id'] ) : '' ),
		'menu_order' => (int) ( $_POST['menu_order'] ?? 0 ),
		'categories' => $json( 'categories' ),
		'tags'       => isset( $_POST['tags'] ) ? $json( 'tags' ) : null,
		'seo_title'  => wp_unslash( (string) ( $_POST['seo_title'] ?? '' ) ),
		'seo_desc'   => wp_unslash( (string) ( $_POST['seo_desc'] ?? '' ) ),
		'ships'      => ! empty( $_POST['ships'] ),
		'waitlist'   => ! empty( $_POST['waitlist'] ),
		'kind'       => sanitize_key( (string) ( $_POST['kind'] ?? '' ) ),
		'options'    => $json( 'options' ),
		'variants'   => $json( 'variants' ),
		'gallery'    => $json( 'gallery' ),
		'fields'     => isset( $_POST['fields'] ) ? $json( 'fields' ) : null,
	], $me );

	if ( is_wp_error( $result ) ) wp_send_json_error( [ 'message' => $result->get_error_message() ] );

	wp_send_json_success( [
		'message'  => $result['warnings'] ? 'Saved, with something to check.' : 'Product saved.',
		'warnings' => $result['warnings'],
		'product'  => sp_store_product_for_editor( (int) $result['id'] ),
	] );
}

add_action( 'wp_ajax_site_pulse_store_product_trash', 'sp_store_ajax_product_trash' );
function sp_store_ajax_product_trash(): void {
	$me   = sp_store_products_gate();
	$id   = (int) ( $_POST['id'] ?? 0 );
	$post = get_post( $id );
	if ( ! $post || $post->post_type !== SITE_PULSE_STORE_CPT ) wp_send_json_error( [ 'message' => 'That product no longer exists.' ] );

	// Trash, never delete: a product removed by mistake comes back from wp-admin's
	// Trash, and its variants (which past orders point at) are never touched.
	wp_trash_post( $id );
	if ( function_exists( 'site_pulse_log' ) ) site_pulse_log( 'store_product', 'Removed product "' . $post->post_title . '".', [ 'product_id' => $id, 'user_id' => $me ] );
	wp_send_json_success( [ 'message' => 'Product removed. It can be brought back from the Trash in WordPress.' ] );
}

// Product photos go in the "Products" image category. A site adds more names with
// add_filter( 'sp_store_image_categories', fn( $c ) => array_merge( $c, [ 'Artwork' ] ) );
function sp_store_tag_product_image( int $aid ): void {
	if ( ! taxonomy_exists( 'image-categories' ) ) return;
	foreach ( (array) apply_filters( 'sp_store_image_categories', [ 'Products' ] ) as $term ) {
		$term = trim( (string) $term );
		if ( $term === '' ) continue;
		if ( ! term_exists( $term, 'image-categories' ) ) wp_insert_term( $term, 'image-categories' );
		wp_set_object_terms( $aid, $term, 'image-categories', true );
	}
}

add_action( 'wp_ajax_site_pulse_store_product_upload', 'sp_store_ajax_product_upload' );
function sp_store_ajax_product_upload(): void {
	$me = sp_store_products_gate();

	if ( empty( $_FILES['file'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ?? '' ) ) {
		wp_send_json_error( [ 'message' => 'No file received.' ] );
	}
	$file = $_FILES['file'];
	if ( (int) $file['size'] > 25 * 1024 * 1024 ) wp_send_json_error( [ 'message' => 'Photo is too large (max 25 MB).' ] );

	$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
	if ( ! in_array( $ext, [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif' ], true ) ) {
		wp_send_json_error( [ 'message' => 'Please upload a photo (jpg, png, webp or heic).' ] );
	}
	$check = wp_check_filetype_and_ext( $file['tmp_name'], (string) $file['name'] );
	if ( empty( $check['type'] ) || strpos( (string) $check['type'], 'image/' ) !== 0 ) {
		wp_send_json_error( [ 'message' => 'That file is not a valid image.' ] );
	}

	// The framework's rename filter reads $_REQUEST['post_id']; only a real product counts.
	$post_id = (int) ( $_POST['post_id'] ?? 0 );
	if ( $post_id && get_post_type( $post_id ) !== SITE_PULSE_STORE_CPT ) $_REQUEST['post_id'] = 0;

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	$moved = wp_handle_upload( $file, [ 'test_form' => false ] );
	if ( empty( $moved['file'] ) || ! empty( $moved['error'] ) ) {
		wp_send_json_error( [ 'message' => $moved['error'] ?? 'Upload failed.' ] );
	}

	// Left unattached until the product is saved, which parents it.
	$aid = wp_insert_attachment( [
		'post_mime_type' => $moved['type'],
		'post_title'     => sanitize_text_field( pathinfo( (string) $file['name'], PATHINFO_FILENAME ) ),
		'post_content'   => '',
		'post_status'    => 'inherit',
		'post_author'    => $me,
	], $moved['file'] );
	if ( is_wp_error( $aid ) || ! $aid ) wp_send_json_error( [ 'message' => 'Could not save the photo.' ] );
	wp_update_attachment_metadata( $aid, wp_generate_attachment_metadata( $aid, $moved['file'] ) );

	sp_store_tag_product_image( (int) $aid );

	wp_send_json_success( [ 'id' => (int) $aid, 'url' => (string) ( wp_get_attachment_image_url( $aid, 'medium' ) ?: $moved['url'] ) ] );
}

/*--------------------------------------------------------------
# AJAX — Categories
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_store_category_add', 'sp_store_ajax_category_add' );
function sp_store_ajax_category_add(): void {
	sp_store_products_gate();
	$name = trim( sanitize_text_field( wp_unslash( (string) ( $_POST['name'] ?? '' ) ) ) );
	if ( $name === '' ) wp_send_json_error( [ 'message' => 'Type a name for the category.' ] );

	$existing = term_exists( $name, 'bp_product_cat' );
	$term     = $existing ?: wp_insert_term( $name, 'bp_product_cat', [ 'parent' => (int) ( $_POST['parent'] ?? 0 ) ] );
	if ( is_wp_error( $term ) ) wp_send_json_error( [ 'message' => $term->get_error_message() ] );

	wp_send_json_success( [
		'id'         => (int) ( is_array( $term ) ? $term['term_id'] : $term ),
		'categories' => sp_store_category_choices(),
	] );
}

add_action( 'wp_ajax_site_pulse_store_categories', 'sp_store_ajax_categories' );
function sp_store_ajax_categories(): void {
	sp_store_products_gate();
	wp_send_json_success( [ 'rows' => sp_store_category_rows() ] );
}

/** Add or rename, from Store → Categories. Replies with the whole list, so the
 *  screen redraws from the server's truth rather than patching its own copy. */
add_action( 'wp_ajax_site_pulse_store_category_save', 'sp_store_ajax_category_save' );
function sp_store_ajax_category_save(): void {
	sp_store_products_gate();

	$res = sp_store_category_write(
		(int) ( $_POST['id'] ?? 0 ),
		(string) wp_unslash( $_POST['name'] ?? '' ),
		(int) ( $_POST['parent'] ?? 0 )
	);
	if ( is_wp_error( $res ) ) {
		// "A term with the name provided already exists…" is WordPress talking to a
		// developer. Say it the way the person in front of the screen would.
		$msg = 'term_exists' === $res->get_error_code()
			? 'There is already a category with that name in the same place.'
			: $res->get_error_message();
		wp_send_json_error( [ 'message' => $msg ] );
	}

	wp_send_json_success( [
		'id'         => (int) ( is_array( $res ) ? $res['term_id'] : $res ),
		'rows'       => sp_store_category_rows(),
		'categories' => sp_store_category_choices(),
	] );
}

/** Delete a category. Products are NEVER deleted with it — WordPress unassigns them,
 *  and any sub-categories move up to this one's parent. */
add_action( 'wp_ajax_site_pulse_store_category_delete', 'sp_store_ajax_category_delete' );
function sp_store_ajax_category_delete(): void {
	sp_store_products_gate();

	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id || ! term_exists( $id, 'bp_product_cat' ) ) {
		wp_send_json_error( [ 'message' => 'That category no longer exists.' ] );
	}

	$res = wp_delete_term( $id, 'bp_product_cat' );
	if ( is_wp_error( $res ) ) wp_send_json_error( [ 'message' => $res->get_error_message() ] );

	wp_send_json_success( [
		'rows'       => sp_store_category_rows(),
		'categories' => sp_store_category_choices(),
	] );
}


/*--------------------------------------------------------------
# AJAX — Tags
--------------------------------------------------------------*/

/** From the product editor: add (or reuse, by name) a tag and return the picker list. */
add_action( 'wp_ajax_site_pulse_store_tag_add', 'sp_store_ajax_tag_add' );
function sp_store_ajax_tag_add(): void {
	sp_store_products_gate();
	$name = trim( sanitize_text_field( wp_unslash( (string) ( $_POST['name'] ?? '' ) ) ) );
	if ( $name === '' ) wp_send_json_error( [ 'message' => 'Type a name for the tag.' ] );

	$term = term_exists( $name, 'bp_product_tag' ) ?: wp_insert_term( $name, 'bp_product_tag' );
	if ( is_wp_error( $term ) ) wp_send_json_error( [ 'message' => $term->get_error_message() ] );

	wp_send_json_success( [
		'id'   => (int) ( is_array( $term ) ? $term['term_id'] : $term ),
		'tags' => sp_store_tag_choices(),
	] );
}

add_action( 'wp_ajax_site_pulse_store_tags', 'sp_store_ajax_tags' );
function sp_store_ajax_tags(): void {
	sp_store_products_gate();
	wp_send_json_success( [ 'rows' => sp_store_tag_rows() ] );
}

/** Add or rename, from Store → Tags. Replies with the whole list. */
add_action( 'wp_ajax_site_pulse_store_tag_save', 'sp_store_ajax_tag_save' );
function sp_store_ajax_tag_save(): void {
	sp_store_products_gate();

	$res = sp_store_tag_write( (int) ( $_POST['id'] ?? 0 ), (string) wp_unslash( $_POST['name'] ?? '' ) );
	if ( is_wp_error( $res ) ) {
		$msg = 'term_exists' === $res->get_error_code() ? 'There is already a tag with that name.' : $res->get_error_message();
		wp_send_json_error( [ 'message' => $msg ] );
	}

	wp_send_json_success( [
		'id'   => (int) ( is_array( $res ) ? $res['term_id'] : $res ),
		'rows' => sp_store_tag_rows(),
		'tags' => sp_store_tag_choices(),
	] );
}

/** Delete a tag. Products are never deleted with it; they just lose the tag. */
add_action( 'wp_ajax_site_pulse_store_tag_delete', 'sp_store_ajax_tag_delete' );
function sp_store_ajax_tag_delete(): void {
	sp_store_products_gate();

	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id || ! term_exists( $id, 'bp_product_tag' ) ) wp_send_json_error( [ 'message' => 'That tag no longer exists.' ] );

	$res = wp_delete_term( $id, 'bp_product_tag' );
	if ( is_wp_error( $res ) ) wp_send_json_error( [ 'message' => $res->get_error_message() ] );

	wp_send_json_success( [ 'rows' => sp_store_tag_rows(), 'tags' => sp_store_tag_choices() ] );
}


/*--------------------------------------------------------------
# AJAX — Inventory
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_store_inventory', 'sp_store_ajax_inventory' );
function sp_store_ajax_inventory(): void {
	sp_store_products_gate();
	wp_send_json_success( [ 'rows' => sp_store_query_inventory( [
		'search' => sanitize_text_field( wp_unslash( (string) ( $_POST['search'] ?? '' ) ) ),
		'filter' => sanitize_key( (string) ( $_POST['filter'] ?? '' ) ),
	] ) ] );
}

add_action( 'wp_ajax_site_pulse_store_inventory_adjust', 'sp_store_ajax_inventory_adjust' );
function sp_store_ajax_inventory_adjust(): void {
	$me  = sp_store_products_gate();
	$vid = (int) ( $_POST['variant_id'] ?? 0 );

	// The warning level rides along with any adjustment, and can be saved on its own.
	if ( isset( $_POST['low_stock_at'] ) && $_POST['low_stock_at'] !== '' ) {
		global $wpdb;
		$wpdb->update( sp_store_table( 'variants' ), [ 'low_stock_at' => max( 0, (int) $_POST['low_stock_at'] ) ], [ 'id' => $vid ] );
		sp_store_flush_variant_cache();
	}

	$mode = sanitize_key( (string) ( $_POST['mode'] ?? '' ) );
	if ( $mode !== '' ) {
		$res = sp_store_inventory_adjust( $vid, $mode, (int) ( $_POST['qty'] ?? 0 ), sanitize_text_field( wp_unslash( (string) ( $_POST['note'] ?? '' ) ) ) );
		if ( is_wp_error( $res ) ) wp_send_json_error( [ 'message' => $res->get_error_message() ] );
	}

	$variant = sp_store_get_variant( $vid );
	if ( ! $variant ) wp_send_json_error( [ 'message' => 'That item no longer exists.' ] );
	$variant['post_title'] = get_the_title( (int) $variant['product_id'] );

	if ( function_exists( 'site_pulse_log' ) && $mode !== '' ) {
		site_pulse_log( 'store_inventory', 'Stock ' . $mode . ': ' . $variant['post_title'] . ' (' . sp_store_variant_label( $variant ) . ')', [ 'variant_id' => $vid, 'user_id' => $me ] );
	}
	wp_send_json_success( [ 'message' => 'Stock updated.', 'row' => sp_store_inventory_row( $variant ) ] );
}
