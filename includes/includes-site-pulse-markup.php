<?php
/* Battle Plan Web Design — Site Pulse: clean post markup on save

/*--------------------------------------------------------------
Site Pulse's description editors (Events, Store products, Website pages & posts) are visual editors,
and browsers fill what they produce with junk: <span style>, <font color>, <div> per line, empty
<p><br></p>. Everything saved from them goes through sp_markup_clean_for_save() so that, opened in
wp-admin, the text reads cleanly:

  1. sp_markup_basic_clean()  a built-in pass: junk tags and attributes out, paragraphs written as
                              plain text with a blank line between them (wpautop adds the <p> on
                              display), headings / lists / shortcodes / images each on their own lines.
  2. sp_markup_ai_clean()     Claude sets the heading levels for SEO (<h2> for sections, <h3> only for
                              a true sub-section) and fixes obvious typos. Its answer is used only if
                              every shortcode and image survived and the text is about the same
                              length; otherwise the built-in result from step 1 is saved.

The editors get the content back through sp_markup_for_editor(), which restores the paragraphs
(wpautop) so a visual editor shows them.
--------------------------------------------------------------*/

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! defined( 'BP_AI_CLEAN_MODEL' ) ) define( 'BP_AI_CLEAN_MODEL', 'claude-opus-5-5' );

/** Saved content → what a visual editor should load (paragraphs back as <p>). */
function sp_markup_for_editor( string $content ): string {
	$content = trim( $content );
	if ( $content === '' ) return '';
	return preg_match( '#<p[\s>]#i', $content ) ? $content : wpautop( $content );
}

/**
 * The whole pipeline. Always returns something safe to save.
 * $old = what's saved now: when the edit changed nothing (the editor reopened and saved as is), the
 * saved text is kept and no AI call is made.
 */
function sp_markup_clean_for_save( string $html, string $old = '' ): string {
	$html = trim( (string) $html );
	if ( $html === '' ) return '';
	// Block-editor content (<!-- wp:… --> comments) is laid out in WordPress; never rewritten here.
	if ( strpos( $html, '<!-- wp:' ) !== false ) return wp_kses_post( $html );
	$basic = sp_markup_basic_clean( $html );
	$squash = static fn( string $s ): string => preg_replace( '/\s+/u', ' ', trim( $s ) );
	if ( $old !== '' && $squash( $basic ) === $squash( sp_markup_basic_clean( $old ) ) ) return $old;
	$ai    = sp_markup_ai_clean( $basic );
	$out   = ( ! is_wp_error( $ai ) && sp_markup_ai_ok( $basic, $ai ) ) ? $ai : sp_markup_promote_lone_h3( $basic );
	return trim( wp_kses_post( $out ) );
}


/*--------------------------------------------------------------
# Built-in clean
--------------------------------------------------------------*/

/**
 * Junk out, structure kept, written the way the WordPress classic editor stores text:
 * paragraphs as plain text separated by a blank line (a <br> becomes a single newline), and
 * headings, lists, shortcodes and images on their own lines.
 */
function sp_markup_basic_clean( string $html ): string {
	// Text already in this format (bare paragraphs, no <p>) gets its paragraphs back first, or the
	// parser below would read its blank lines as plain spaces and run the paragraphs together.
	$html = sp_markup_for_editor( $html );

	// Shortcodes travel as private-use placeholders so nothing below can touch their text.
	$codes = [];
	$html  = preg_replace_callback( '/\[(\[?)([a-z0-9_-]+)\b[^\]]*\](?:(.*?)\[\/\2\])?(\]?)/is', static function ( $m ) use ( &$codes ) {
		$codes[] = $m[0];
		return "\u{E000}" . ( count( $codes ) - 1 ) . "\u{E001}";
	}, $html );

	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><div id="sp-markup-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	$root = $doc->getElementById( 'sp-markup-root' );
	if ( ! $root ) return trim( wp_kses_post( $html ) );

	$blocks = [];
	$buf    = '';
	$flush  = static function () use ( &$buf, &$blocks ) {
		// A shortcode or image alone on a line is its own paragraph, never glued to text around it.
		foreach ( preg_split( "/\n/", $buf ) as $line ) {
			$t = trim( $line );
			if ( $t === '' ) { $blocks[] = [ 'p', '' ]; continue; }
			$blocks[] = [ 'line', $t ];
		}
		$buf = '';
	};
	sp_markup_walk( $root, $blocks, $buf, $flush );
	$flush();

	// Lines → paragraphs: consecutive text lines belong together; an empty marker ends a paragraph.
	$out  = [];
	$para = [];
	$end  = static function () use ( &$para, &$out ) {
		$p = trim( implode( "\n", $para ) );
		if ( $p !== '' ) $out[] = $p;
		$para = [];
	};
	foreach ( $blocks as [ $kind, $val ] ) {
		if ( $kind === 'line' ) {
			$alone = preg_match( "/^(\u{E000}\d+\u{E001}|<img\b[^>]*>)$/u", $val );
			if ( $alone ) { $end(); $out[] = $val; continue; }
			$para[] = $val;
		} elseif ( $kind === 'p' ) {
			$end();
		} else {
			$end();
			$out[] = $val;
		}
	}
	$end();

	$text = implode( "\n\n", $out );
	return trim( preg_replace_callback( "/\u{E000}(\d+)\u{E001}/u", static fn( $m ) => $codes[ (int) $m[1] ] ?? '', $text ) );
}

/** Walk the tree: block elements end the paragraph being built; inline ones are serialised clean. */
function sp_markup_walk( DOMNode $node, array &$blocks, string &$buf, callable $flush ): void {
	static $block_tags = [ 'p', 'div', 'section', 'article', 'header', 'footer', 'blockquote', 'figure', 'table', 'pre', 'hr', 'address' ];
	foreach ( iterator_to_array( $node->childNodes ) as $child ) {
		if ( $child instanceof DOMText ) { $buf .= sp_markup_text( $child->nodeValue ); continue; }
		if ( ! $child instanceof DOMElement ) continue;
		$tag = strtolower( $child->tagName );

		if ( $tag === 'br' ) { $buf .= "\n"; continue; }

		if ( preg_match( '/^h[1-6]$/', $tag ) ) {
			$flush(); $blocks[] = [ 'p', '' ];
			$inner = trim( sp_markup_inline_children( $child ) );
			$level = in_array( $tag, [ 'h1', 'h2' ], true ) ? 'h2' : 'h3';
			if ( $inner !== '' ) $blocks[] = [ 'block', "<$level>$inner</$level>" ];
			continue;
		}

		if ( $tag === 'ul' || $tag === 'ol' ) {
			$flush(); $blocks[] = [ 'p', '' ];
			$items = [];
			foreach ( $child->childNodes as $li ) {
				if ( ! $li instanceof DOMElement || strtolower( $li->tagName ) !== 'li' ) continue;
				$t = trim( preg_replace( '/\s*\n\s*/', ' ', sp_markup_inline_children( $li ) ) );
				if ( $t !== '' ) $items[] = "<li>$t</li>";
			}
			if ( $items ) $blocks[] = [ 'block', "<$tag>\n" . implode( "\n", $items ) . "\n</$tag>" ];
			continue;
		}

		if ( $tag === 'table' || $tag === 'blockquote' || $tag === 'pre' ) {
			// Rare in these editors; kept whole, only stripped of junk attributes.
			$flush(); $blocks[] = [ 'p', '' ];
			$blocks[] = [ 'block', trim( wp_kses_post( sp_markup_strip_attrs( $child->ownerDocument->saveHTML( $child ) ) ) ) ];
			continue;
		}

		if ( in_array( $tag, $block_tags, true ) ) {
			$flush(); $blocks[] = [ 'p', '' ];
			if ( $tag !== 'hr' ) sp_markup_walk( $child, $blocks, $buf, $flush );
			$flush(); $blocks[] = [ 'p', '' ];
			continue;
		}

		$buf .= sp_markup_inline( $child );
	}
}

/** Text as HTML: entities only where needed (quotes and apostrophes stay as typed), spaces collapsed. */
function sp_markup_text( string $t ): string {
	$t = str_replace( "\u{00A0}", ' ', $t );
	$t = preg_replace( '/[ \t\r\n]+/', ' ', $t );
	return htmlspecialchars( $t, ENT_NOQUOTES | ENT_HTML5, 'UTF-8', false );
}

/** One inline element, clean: kept formatting tags and attributes only; anything else unwrapped. */
function sp_markup_inline( DOMElement $el ): string {
	$tag = strtolower( $el->tagName );
	if ( $tag === 'br' ) return "\n";
	if ( $tag === 'img' ) {
		$src = trim( $el->getAttribute( 'src' ) );
		if ( $src === '' ) return '';
		$a = ' src="' . esc_url( $src ) . '"';
		foreach ( [ 'alt', 'width', 'height', 'class' ] as $k ) {
			if ( $el->hasAttribute( $k ) ) $a .= ' ' . $k . '="' . esc_attr( $el->getAttribute( $k ) ) . '"';
		}
		return "\n<img$a>\n";
	}
	$inner = sp_markup_inline_children( $el );
	$keep  = [ 'b' => 'b', 'strong' => 'strong', 'i' => 'i', 'em' => 'em', 'u' => 'u', 's' => 's', 'sup' => 'sup', 'sub' => 'sub', 'code' => 'code', 'a' => 'a' ];
	if ( ! isset( $keep[ $tag ] ) ) return $inner;           // span, font, mark, … : unwrapped
	if ( trim( wp_strip_all_tags( $inner ) ) === '' && strpos( $inner, '<img' ) === false && strpos( $inner, "\u{E000}" ) === false ) return $inner;   // empty formatting
	$attrs = '';
	if ( $tag === 'a' ) {
		$href = trim( $el->getAttribute( 'href' ) );
		if ( $href === '' ) return $inner;
		$attrs = ' href="' . esc_url( $href ) . '"';
		if ( $el->getAttribute( 'target' ) === '_blank' ) $attrs .= ' target="_blank" rel="noopener"';
	}
	// Spaces belong outside the tag: "<b>Hello </b>world" → "<b>Hello</b> world".
	preg_match( '/^(\s*)(.*?)(\s*)$/s', $inner, $m );
	return $m[1] . "<$tag$attrs>" . $m[2] . "</$tag>" . $m[3];
}

function sp_markup_inline_children( DOMNode $node ): string {
	$out = '';
	foreach ( $node->childNodes as $c ) {
		if ( $c instanceof DOMText ) $out .= sp_markup_text( $c->nodeValue );
		elseif ( $c instanceof DOMElement ) {
			$tag = strtolower( $c->tagName );
			// A stray block inside inline content (a <div> in a list item) is just a line break.
			$out .= in_array( $tag, [ 'div', 'p' ], true ) ? "\n" . sp_markup_inline_children( $c ) . "\n" : sp_markup_inline( $c );
		}
	}
	return $out;
}

/** style / class / id / data-* off everything except images. */
function sp_markup_strip_attrs( string $html ): string {
	return preg_replace_callback( '/<(?!img\b)([a-z0-9]+)\b([^>]*)>/i', static function ( $m ) {
		$attrs = preg_replace( '/\s(?:style|class|id|dir|lang|data-[a-z0-9-]+)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $m[2] );
		return '<' . $m[1] . $attrs . '>';
	}, $html );
}

/** No <h2> at all but some <h3>: they are the sections, so they become <h2> (the built-in rule). */
function sp_markup_promote_lone_h3( string $text ): string {
	if ( stripos( $text, '<h2' ) !== false || stripos( $text, '<h3' ) === false ) return $text;
	return preg_replace( [ '#<h3(\s|>)#i', '#</h3>#i' ], [ '<h2$1', '</h2>' ], $text );
}


/*--------------------------------------------------------------
# AI pass
--------------------------------------------------------------*/

function sp_markup_ai_key(): string {
	if ( function_exists( 'bp_ai_alt_api_key' ) ) return (string) bp_ai_alt_api_key();
	if ( defined( 'BP_ANTHROPIC_API_KEY' ) && BP_ANTHROPIC_API_KEY ) return BP_ANTHROPIC_API_KEY;
	return defined( 'ANTHROPIC_API_KEY' ) ? (string) ANTHROPIC_API_KEY : '';
}

/** Heading levels + obvious typos, on already-clean text. Returns the new text or a WP_Error. */
function sp_markup_ai_clean( string $text ) {
	$key = sp_markup_ai_key();
	if ( $key === '' ) return new WP_Error( 'no_key', 'No Anthropic API key.' );
	if ( ! apply_filters( 'sp_markup_ai_enabled', true ) ) return new WP_Error( 'off', 'AI cleanup is switched off.' );

	$system = "You tidy the body of a WordPress post so it reads cleanly in the WordPress classic (text) editor. "
		. "The input has already been cleaned of most junk. Return the same content with these rules applied:\n"
		. "- Paragraphs are plain text with no <p> tags, separated by exactly one blank line. A line break inside a paragraph is a single newline, never <br>.\n"
		. "- Headings: use <h2> for each section heading. Use <h3> only for a heading that is clearly a sub-section of the <h2> before it. Never <h1>, <h4>, <h5> or <h6>. Each heading on its own line with a blank line before and after.\n"
		. "- Lists: <ul> or <ol> on its own line, one <li>…</li> per line, then the closing tag on its own line.\n"
		. "- Keep inline formatting as it is: <b>, <strong>, <i>, <em>, <u>, <a …>.\n"
		. "- Copy every shortcode in square brackets (for example [side-by-side img=\"7615,7612\" size=\"half-f\"]) and every <img …> tag exactly, character for character, each on its own line as its own paragraph.\n"
		. "- Remove anything left over that is junk: <span>, <font>, <div>, style or class attributes on anything but <img>, empty tags, &nbsp;.\n"
		. "- Fix obvious spelling and punctuation typos only. Do not reword, summarise, add, remove or reorder content. Keep emoji and the writer's voice.\n"
		. "Reply with the cleaned content only: no code fences, no explanation.";

	$res = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
		'timeout' => 45,   // WP Engine ends a request at 60s; the built-in result is saved if this runs out
		'headers' => [
			'Content-Type'      => 'application/json',
			'x-api-key'         => $key,
			'anthropic-version' => '2023-06-01',
			'anthropic-beta'    => 'server-side-fallback-2026-07-01',
		],
		'body'    => wp_json_encode( [
			'model'         => BP_AI_CLEAN_MODEL,
			'max_tokens'    => 16000,
			'output_config' => [ 'effort' => 'low' ],
			'fallbacks'     => 'default',
			'system'        => $system,
			'messages'      => [ [ 'role' => 'user', 'content' => $text ] ],
		] ),
	] );
	if ( is_wp_error( $res ) ) return $res;

	$code = (int) wp_remote_retrieve_response_code( $res );
	$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( $code !== 200 ) {
		if ( function_exists( 'bp_ai_model_alert' ) ) bp_ai_model_alert( $code, $body, BP_AI_CLEAN_MODEL, 'Site Pulse markup cleanup' );
		return new WP_Error( 'api', 'Anthropic API error ' . $code );
	}
	if ( ( $body['stop_reason'] ?? '' ) !== 'end_turn' ) return new WP_Error( 'stop', 'Stopped: ' . ( $body['stop_reason'] ?? 'unknown' ) );

	// Thinking blocks come first on this model; the answer is the text block(s).
	$out = '';
	foreach ( (array) ( $body['content'] ?? [] ) as $block ) {
		if ( ( $block['type'] ?? '' ) === 'text' ) $out .= (string) $block['text'];
	}
	$out = trim( preg_replace( '/^```[a-z]*\s*|\s*```$/i', '', trim( $out ) ) );
	return $out !== '' ? $out : new WP_Error( 'empty', 'Empty answer.' );
}

/** Is the AI's version safe to save? Same shortcodes, same images, about the same amount of text. */
function sp_markup_ai_ok( string $before, string $after ): bool {
	$codes = static function ( string $s ): array {
		preg_match_all( '/\[[a-z0-9_-]+\b[^\]]*\]/i', $s, $m );
		sort( $m[0] );
		return $m[0];
	};
	$imgs = static function ( string $s ): array {
		preg_match_all( '/<img\b[^>]*\bsrc="([^"]+)"/i', $s, $m );
		sort( $m[1] );
		return $m[1];
	};
	if ( $codes( $before ) !== $codes( $after ) || $imgs( $before ) !== $imgs( $after ) ) return false;
	if ( preg_match( '/<(?:span|font|div|h1|h4|h5|h6)\b/i', $after ) ) return false;
	$len = static function ( string $s ): int {
		$t = preg_replace( '/\s+/u', '', wp_strip_all_tags( $s ) );
		return function_exists( 'mb_strlen' ) ? mb_strlen( $t ) : strlen( $t );
	};
	$a = $len( $before );
	$b = $len( $after );
	return $a === 0 ? $b === 0 : ( $b / $a > 0.92 && $b / $a < 1.08 );
}
