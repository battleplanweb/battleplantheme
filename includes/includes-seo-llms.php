<?php
/**
 * Battle Plan SEO — /llms.txt + a Markdown copy of every public page.
 * ---------------------------------------------------------------------------
 * Loaded from includes-seo.php §13. Fully automatic: nothing is stored on disk
 * and there is nothing to set up per site.
 *
 *   /llms.txt          The business (name, summary, phone, address, hours,
 *                      service area) and a list of every public page/post,
 *                      each linking to its .md copy. Built from customer_info()
 *                      + the same exclusion rules as the sitemap (§10), so a
 *                      noindexed or excluded page never appears. Cached for
 *                      12 hours, cleared whenever a post or customer_info changes.
 *
 *   /any-page.md       That page's content as Markdown (also /any-page/index.html.md,
 *   /index.md          the llmstxt.org form). Rendered live from the same content
 *                      the page shows (Page Top + body + Page Bottom), so it can
 *                      never go stale or say something the page doesn't.
 *                      Sent with X-Robots-Tag: noindex and a rel=canonical Link
 *                      header pointing at the real page, so search engines never
 *                      index it as a duplicate. Never listed in the sitemap.
 *
 *   <head>             Each eligible page gets <link rel="alternate" type="text/markdown">.
 *
 * Routing: a .md request has its ".md" stripped in do_parse_request, so WordPress
 * resolves the real page exactly as usual (queried object, shortcodes, CPTs), and
 * we answer at template_redirect priority 0, before any redirect or canonical logic.
 * Caveat: _PAGE_SLUG is defined before routing, so during a .md request it reads
 * e.g. "about.md" / "index.md".
 *
 * Off for one site:      add_filter( 'bp_llms_enabled', '__return_false' );
 * Change the post types: add_filter( 'bp_llms_post_types', fn( $types ) => … );
 * Defers with the rest of the SEO module (bp_seo_defer()) and needs pretty permalinks.
 */

if ( ! defined('ABSPATH') ) exit;

/*--------------------------------------------------------------
# Config
--------------------------------------------------------------*/

function bp_llms_on(): bool {
	static $on = null;
	if ( $on === null ) {
		$on = ! bp_seo_defer() && get_option('permalink_structure') && apply_filters('bp_llms_enabled', true);
	}
	return (bool) $on;
}

/** Post types that get a .md copy + an llms.txt entry: SEO content types minus the sitemap's exclusions. */
function bp_llms_post_types(): array {
	$types = array_diff( bp_seo_content_types(), bp_sitemap_excluded_post_types() );
	$types = array_values( array_filter( $types, 'is_post_type_viewable' ) );
	return apply_filters('bp_llms_post_types', $types);
}

/** Can this post be offered to AI tools? Same rules as the sitemap: published, public, not noindexed. */
function bp_llms_post_ok( $post ): bool {
	$post = get_post( $post );
	if ( ! $post || $post->post_status !== 'publish' || $post->post_password !== '' ) return false;
	if ( ! in_array( $post->post_type, bp_llms_post_types(), true ) ) return false;
	if ( get_post_meta( $post->ID, BP_SEO_NOINDEX, true ) === '1' ) return false;
	if ( in_array( $post->post_name, bp_seo_noindex_slugs(), true ) ) return false;
	if ( (int) $post->ID === (int) get_option('page_for_posts') ) return false; // blog index = a post list, not a page
	return true;
}

/** The .md URL for a post: /about/ → /about.md, the front page → /index.md. */
function bp_llms_md_url( $post ): string {
	$post = get_post( $post );
	if ( ! $post ) return '';
	if ( (int) $post->ID === (int) get_option('page_on_front') ) return home_url('/index.md');
	return untrailingslashit( get_permalink( $post ) ) . '.md';
}

/** The site's scheme + host, for making root-relative links absolute. */
function bp_llms_origin(): string {
	return (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url('/') );
}

/** A request path relative to the WordPress home (subfolder installs too), without query. */
function bp_llms_request_path(): string {
	$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	$base = untrailingslashit( (string) wp_parse_url( home_url('/'), PHP_URL_PATH ) );
	if ( $base !== '' && strpos( $path, $base ) === 0 ) $path = substr( $path, strlen( $base ) );
	return $path;
}

/*--------------------------------------------------------------
# Routing
--------------------------------------------------------------*/

/** What this request asked for: '' (normal page), 'md' or 'llms'. */
function bp_llms_request( ?string $set = null ): string {
	static $kind = '';
	if ( $set !== null ) $kind = $set;
	return $kind;
}

// Strip ".md" so WordPress resolves the real page; remember that Markdown was asked for.
add_filter('do_parse_request', function ( $parse ) {
	if ( ! $parse || is_admin() || ! bp_llms_on() ) return $parse;
	$path = bp_llms_request_path();

	if ( $path === '/llms.txt' ) { bp_llms_request('llms'); return $parse; }
	if ( ! preg_match( '#^/(.*?)(?:/index\.html)?\.md$#i', $path, $m ) ) return $parse;
	if ( strpos( $path, '/' . rest_get_url_prefix() . '/' ) === 0 ) return $parse;

	$slug = trim( $m[1], '/' );
	$real = ( $slug === '' || strtolower( $slug ) === 'index' ) ? '/' : user_trailingslashit( '/' . $slug );
	$base = untrailingslashit( (string) wp_parse_url( home_url('/'), PHP_URL_PATH ) );
	$qs   = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY );

	$_SERVER['REQUEST_URI'] = $base . $real . ( $qs !== '' ? '?' . $qs : '' );
	bp_llms_request('md');
	return $parse;
}, 1);

add_action('template_redirect', function () {
	$kind = bp_llms_request();
	if ( $kind === '' ) return;

	if ( $kind === 'llms' ) bp_llms_send( bp_llms_txt(), 'text/plain', home_url('/') );

	$post = is_singular() ? get_queried_object() : null;
	if ( ! $post instanceof WP_Post || ! bp_llms_post_ok( $post ) || bp_seo_is_noindex() ) {
		status_header(404);
		header('Content-Type: text/plain; charset=UTF-8');
		header('X-Robots-Tag: noindex');
		echo "Not found.\n";
		exit;
	}
	bp_llms_send( bp_llms_page_md( $post ), 'text/markdown', bp_seo_canonical() );
}, 0);

/** Send a plain-text/Markdown body: 200, noindex, canonical back to the real page. */
function bp_llms_send( string $body, string $type, string $canonical ): void {
	status_header(200);
	header( 'Content-Type: ' . $type . '; charset=UTF-8' );
	header( 'X-Robots-Tag: noindex' );
	if ( $canonical !== '' ) header( 'Link: <' . esc_url_raw( $canonical ) . '>; rel="canonical"' );
	echo $body;
	exit;
}

// Point agents at the Markdown copy from the page itself.
add_action('wp_head', function () {
	if ( ! bp_llms_on() || ! is_singular() || bp_seo_is_noindex() ) return;
	$post = get_queried_object();
	if ( ! $post instanceof WP_Post || ! bp_llms_post_ok( $post ) ) return;
	echo '<link rel="alternate" type="text/markdown" href="' . esc_url( bp_llms_md_url( $post ) ) . '">' . "\n";
}, 2);

/*--------------------------------------------------------------
# /llms.txt
--------------------------------------------------------------*/

const BP_LLMS_CACHE = 'bp_llms_txt';

function bp_llms_flush(): void { delete_transient( BP_LLMS_CACHE ); }
add_action( 'save_post',      'bp_llms_flush' );
add_action( 'deleted_post',   'bp_llms_flush' );
add_action( 'trashed_post',   'bp_llms_flush' );
add_action( 'untrashed_post', 'bp_llms_flush' );
add_action( 'update_option_customer_info', 'bp_llms_flush' );
add_action( 'update_option_blogdescription', 'bp_llms_flush' );
add_action( 'updated_post_meta', function ( $mid, $id, $key ) {
	if ( strpos( (string) $key, '_bp_seo_' ) === 0 ) bp_llms_flush();
}, 10, 3 );

function bp_llms_txt(): string {
	$cached = get_transient( BP_LLMS_CACHE );
	if ( is_string( $cached ) && $cached !== '' ) return $cached;

	$ci    = customer_info();
	$front = (int) get_option('page_on_front');
	$out   = '# ' . bp_llms_site_name() . "\n\n";

	$summary = $front ? bp_llms_post_desc( get_post( $front ) ) : '';
	if ( $summary === '' ) $summary = bp_llms_line( bp_decode_text( get_bloginfo('description') ) );
	if ( $summary !== '' ) $out .= '> ' . $summary . "\n\n";

	$facts = bp_llms_business_facts( $ci );
	if ( $facts ) $out .= implode( "\n", $facts ) . "\n\n";
	$out .= 'Each page below links to a Markdown copy of that page. The website itself is ' . home_url('/') . "\n";

	// Pages first (home on top), then each other post type, blog posts last (newest first).
	$types = bp_llms_post_types();
	usort( $types, fn( $a, $b ) => ( $a === 'post' ) <=> ( $b === 'post' ) ?: ( $b === 'page' ) <=> ( $a === 'page' ) );

	foreach ( $types as $pt ) {
		$is_post = $pt === 'post';
		$ids = get_posts([
			'post_type'        => $pt,
			'post_status'      => 'publish',
			'posts_per_page'   => $is_post ? 50 : 200,
			'orderby'          => $is_post ? 'date' : [ 'menu_order' => 'ASC', 'title' => 'ASC' ],
			'order'            => $is_post ? 'DESC' : 'ASC',
			'has_password'     => false,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => false,
		]);
		if ( $pt === 'page' && $front && in_array( $front, $ids, true ) ) {
			$ids = array_merge( [ $front ], array_values( array_diff( $ids, [ $front ] ) ) );
		}

		$lines = [];
		foreach ( $ids as $id ) {
			if ( ! bp_llms_post_ok( $id ) ) continue;
			$title = (int) $id === $front ? 'Home' : bp_llms_line( bp_decode_text( get_the_title( $id ) ) );
			if ( $title === '' ) continue;
			$desc    = bp_llms_post_desc( get_post( $id ) );
			$lines[] = '- [' . str_replace( [ '[', ']' ], [ '(', ')' ], $title ) . '](' . bp_llms_md_url( $id ) . ')' . ( $desc !== '' ? ': ' . $desc : '' );
		}
		if ( ! $lines ) continue;

		$obj     = get_post_type_object( $pt );
		$heading = $pt === 'page' ? 'Pages' : ( $is_post ? 'Blog Posts' : ( $obj ? $obj->labels->name : ucfirst( $pt ) ) );
		$out    .= "\n## " . bp_llms_line( bp_decode_text( $heading ) ) . "\n\n" . implode( "\n", $lines ) . "\n";
	}

	$out = apply_filters( 'bp_llms_txt', $out, $ci );
	set_transient( BP_LLMS_CACHE, $out, 12 * HOUR_IN_SECONDS );
	return $out;
}

/** Phone, address, hours and service area as "- Label: value" lines (only the ones we have). */
function bp_llms_business_facts( array $ci ): array {
	$facts = [];

	$digits = fn( $v ) => preg_replace( '/\D+/', '', (string) $v );
	$a = $digits( $ci['area'] ?? '' );
	$p = $digits( $ci['phone'] ?? '' );
	if ( $a === '' && strlen( $p ) === 10 ) { $a = substr( $p, 0, 3 ); $p = substr( $p, 3 ); }
	if ( strlen( $a ) === 3 && strlen( $p ) === 7 ) $facts[] = "- Phone: ($a) " . substr( $p, 0, 3 ) . '-' . substr( $p, 3 );

	$state = $ci['state-abbr'] ?? ( $ci['state-full'] ?? '' );
	$city  = trim( implode( ', ', array_filter( [ $ci['city'] ?? '', trim( $state . ' ' . ( $ci['zip'] ?? '' ) ) ] ) ) );
	$addr  = trim( implode( ', ', array_filter( [ $ci['street'] ?? '', $city ] ) ) );
	if ( $addr !== '' ) $facts[] = '- ' . ( ! empty( $ci['street'] ) ? 'Address' : 'Location' ) . ': ' . bp_llms_line( $addr );

	$hours = $ci['current-hours'] ?? [];
	if ( is_array( $hours ) && isset( $hours['weekdayDescriptions'] ) ) $hours = $hours['weekdayDescriptions'];
	$hours = array_filter( array_map( fn( $h ) => is_string( $h ) ? bp_llms_line( $h ) : '', (array) $hours ) );
	if ( $hours ) $facts[] = '- Hours: ' . implode( '; ', $hours );

	$areas = [];
	foreach ( (array) ( $ci['service-areas'] ?? [] ) as $c ) {
		if ( is_array( $c ) && ! empty( $c[0] ) ) $areas[] = bp_llms_line( trim( $c[0] . ( ! empty( $c[1] ) ? ', ' . $c[1] : '' ) ) );
	}
	$areas = array_slice( array_values( array_unique( array_filter( $areas ) ) ), 0, 40 );
	if ( $areas ) $facts[] = '- Service area: ' . implode( '; ', $areas );

	return apply_filters( 'bp_llms_business_facts', $facts, $ci );
}

/** A post's SEO meta description as one plain line ('' when it has none). */
function bp_llms_post_desc( ?WP_Post $post ): string {
	if ( ! $post ) return '';
	$raw = (string) get_post_meta( $post->ID, BP_SEO_DESC, true );
	if ( $raw === '' ) return '';
	return bp_llms_line( bp_decode_text( bp_seo_render_value( $raw, [ 'title' => get_the_title( $post ) ] ) ) );
}

/** The business name, else the site's host (blogname is synced from customer_info and can be blank). */
function bp_llms_site_name(): string {
	$name = bp_llms_line( bp_business_name() );
	return $name !== '' ? $name : (string) wp_parse_url( home_url('/'), PHP_URL_HOST );
}

/** Collapse to one tidy line. */
function bp_llms_line( string $s ): string {
	return trim( preg_replace( '/\s+/u', ' ', $s ) );
}

/*--------------------------------------------------------------
# One page as Markdown
--------------------------------------------------------------*/

function bp_llms_page_md( WP_Post $post ): string {
	$GLOBALS['post'] = $post;
	setup_postdata( $post );

	// Same pieces, same rendering as the page: Page Top (header.php hook), body, Page Bottom (footer.php).
	ob_start(); // shortcodes that echo instead of return must not leak into the Markdown
	$top    = (string) get_post_meta( $post->ID, 'page-top_text', true );
	$bottom = (string) get_post_meta( $post->ID, 'page-bottom_text', true );
	$html   = ( $top !== '' ? apply_filters( 'the_content', $top ) : '' )
	        . apply_filters( 'the_content', $post->post_content )
	        . ( $bottom !== '' ? bp_wpautop( $bottom ) : '' );
	ob_end_clean();
	wp_reset_postdata();

	$body  = bp_llms_html_to_md( $html );
	$title = bp_llms_line( bp_decode_text( get_the_title( $post ) ) );
	$desc  = bp_llms_post_desc( $post );

	$out = '';
	if ( ! preg_match( '/^# /m', $body ) && $title !== '' ) $out .= "# $title\n\n";
	if ( $desc !== '' ) $out .= "> $desc\n\n";
	$out .= $body . "\n\n---\n\n";
	$out .= ltrim( bp_llms_site_name() . ' · ' ) . get_permalink( $post ) . "\n";
	$out .= 'More pages: ' . home_url('/llms.txt') . "\n";

	return apply_filters( 'bp_llms_page_md', $out, $post );
}

/*--------------------------------------------------------------
# HTML → Markdown
# Small, dependency-free: headings, paragraphs, lists, links, images (with alt),
# emphasis, quotes, tables, code. Layout wrappers (section/div/col) just pass
# their content through. Forms, scripts, buttons, icons and hidden things drop.
--------------------------------------------------------------*/

function bp_llms_html_to_md( string $html ): string {
	if ( trim( $html ) === '' ) return '';
	$prev = libxml_use_internal_errors( true );
	$doc  = new DOMDocument();
	$doc->loadHTML( '<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $prev );

	$body = $doc->getElementsByTagName('body')->item(0);
	$md   = $body ? bp_llms_md_kids( $body ) : '';

	$md = preg_replace( "/[ \t]+\n/", "\n", $md );
	$md = preg_replace( "/\n[ \t]+(?=[^ \t\-\d>`|*])/", "\n", $md ); // stray indents from layout markup (not list nesting)
	$md = preg_replace( "/\n{3,}/", "\n\n", $md );
	return trim( $md );
}

function bp_llms_md_kids( DOMNode $node ): string {
	$out = '';
	foreach ( $node->childNodes as $child ) $out .= bp_llms_md_node( $child );
	return $out;
}

/** Wrap inline text in a marker, keeping its outer spaces outside: " a " → " **a** ". */
function bp_llms_md_wrap( string $s, string $mark ): string {
	if ( trim( $s ) === '' || strpos( $s, "\n" ) !== false ) return $s;
	preg_match( '/^(\s*)(.*?)(\s*)$/su', $s, $m );
	return $m[1] . $mark . $m[2] . $mark . $m[3];
}

/** Inline content on one line (table cells, headings, list items). */
function bp_llms_md_inline( DOMNode $n ): string {
	return bp_llms_line( bp_llms_md_kids( $n ) );
}

function bp_llms_md_block( string $s ): string {
	$s = trim( $s );
	return $s === '' ? '' : "\n\n$s\n\n";
}

function bp_llms_md_node( DOMNode $n ): string {
	if ( $n instanceof DOMText ) return preg_replace( '/\s+/u', ' ', $n->nodeValue );
	if ( ! $n instanceof DOMElement ) return '';

	$tag = strtolower( $n->tagName );
	static $skip = [ 'script', 'style', 'noscript', 'template', 'svg', 'canvas', 'form', 'iframe', 'object',
	                 'embed', 'video', 'audio', 'source', 'button', 'input', 'select', 'textarea', 'label',
	                 'nav', 'map', 'head', 'link', 'meta' ];
	if ( in_array( $tag, $skip, true ) ) return '';
	if ( $n->hasAttribute('hidden') || $n->getAttribute('aria-hidden') === 'true' ) return '';
	if ( preg_match( '/display\s*:\s*none|visibility\s*:\s*hidden/i', $n->getAttribute('style') ) ) return '';

	switch ( $tag ) {
		case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
			$t = bp_llms_md_inline( $n );
			return $t === '' ? '' : "\n\n" . str_repeat( '#', (int) $tag[1] ) . " $t\n\n";

		case 'p':
			return bp_llms_md_block( bp_llms_md_kids( $n ) );

		case 'br':
			return "\n";

		case 'hr':
			return "\n\n---\n\n";

		case 'strong': case 'b':
			return bp_llms_md_wrap( bp_llms_md_kids( $n ), '**' );

		case 'em': case 'i':
			if ( $n->childNodes->length === 0 ) return ''; // icon fonts: <i class="icon"></i>
			return bp_llms_md_wrap( bp_llms_md_kids( $n ), '*' );

		case 'code':
			$t = bp_llms_line( $n->textContent );
			return $t === '' ? '' : '`' . $t . '`';

		case 'pre':
			return "\n\n```\n" . rtrim( $n->textContent ) . "\n```\n\n";

		case 'a':
			$text = bp_llms_md_kids( $n );
			$href = trim( $n->getAttribute('href') );
			if ( $href === '' || $href[0] === '#' || stripos( $href, 'javascript:' ) === 0 ) return $text;
			if ( trim( $text ) === '' || strpos( trim( $text ), "\n" ) !== false ) return $text; // icon-only / card links
			if ( $href[0] === '/' && substr( $href, 0, 2 ) !== '//' ) $href = bp_llms_origin() . $href;
			preg_match( '/^(\s*).*?(\s*)$/su', $text, $m );
			$label = str_replace( [ '[', ']' ], [ '(', ')' ], bp_llms_line( $text ) );
			return $m[1] . '[' . $label . '](' . str_replace( [ ' ', ')' ], [ '%20', '%29' ], $href ) . ')' . $m[2];

		case 'img':
			$alt = bp_llms_line( $n->getAttribute('alt') );
			if ( $alt === '' ) return '';
			$src = $n->getAttribute('data-src') ?: $n->getAttribute('src');
			if ( $src === '' || stripos( $src, 'data:' ) === 0 ) return " $alt ";
			if ( $src[0] === '/' && substr( $src, 0, 2 ) !== '//' ) $src = bp_llms_origin() . $src;
			return ' ![' . str_replace( [ '[', ']' ], '', $alt ) . '](' . str_replace( ' ', '%20', $src ) . ') ';

		case 'ul': case 'ol':
			$lines = [];
			$i     = 1;
			foreach ( $n->childNodes as $li ) {
				if ( ! $li instanceof DOMElement || strtolower( $li->tagName ) !== 'li' ) continue;
				$c = trim( preg_replace( "/\n{2,}/", "\n", bp_llms_md_kids( $li ) ) );
				if ( $c === '' ) continue;
				$lines[] = ( $tag === 'ol' ? ( $i++ ) . '.' : '-' ) . ' ' . str_replace( "\n", "\n  ", $c );
			}
			return $lines ? "\n\n" . implode( "\n", $lines ) . "\n\n" : '';

		case 'blockquote':
			$c = trim( bp_llms_md_kids( $n ) );
			return $c === '' ? '' : "\n\n> " . str_replace( "\n", "\n> ", preg_replace( "/\n{2,}/", "\n\n", $c ) ) . "\n\n";

		case 'dt':
			return bp_llms_md_block( bp_llms_md_wrap( bp_llms_md_inline( $n ), '**' ) );

		case 'dd':
			return "\n" . bp_llms_md_inline( $n ) . "\n";

		case 'table':
			$rows = [];
			foreach ( $n->getElementsByTagName('tr') as $tr ) {
				$cells = [];
				foreach ( $tr->childNodes as $td ) {
					if ( $td instanceof DOMElement && in_array( strtolower( $td->tagName ), [ 'td', 'th' ], true ) ) {
						$cells[] = str_replace( '|', '\|', bp_llms_md_inline( $td ) );
					}
				}
				if ( array_filter( $cells, 'strlen' ) ) $rows[] = $cells;
			}
			if ( ! $rows ) return '';
			$cols = max( array_map( 'count', $rows ) );
			$fmt  = fn( $r ) => '| ' . implode( ' | ', array_pad( $r, $cols, '' ) ) . ' |';
			$out  = [ $fmt( $rows[0] ), '|' . str_repeat( ' --- |', $cols ) ];
			foreach ( array_slice( $rows, 1 ) as $r ) $out[] = $fmt( $r );
			return "\n\n" . implode( "\n", $out ) . "\n\n";

		case 'div': case 'section': case 'article': case 'main': case 'aside': case 'header':
		case 'footer': case 'figure': case 'figcaption': case 'details': case 'summary': case 'li':
		case 'address': case 'dl': case 'tr': case 'tbody': case 'thead':
			return bp_llms_md_block( bp_llms_md_kids( $n ) );

		default: // span, small, mark, abbr, time, sup … inline pass-through
			return bp_llms_md_kids( $n );
	}
}
