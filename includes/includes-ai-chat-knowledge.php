<?php
/* Battle Plan Web Design — AI Chat: knowledge read from the website itself

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Config
# Page Text
# Store + Assembled Block
# Queue + Triggers
# Runner
# Conflict Check (nightly email)
# Claude Call
--------------------------------------------------------------*/

/*
 * The hand-written knowledge file (ai-chat-knowledge.md) says how the assistant
 * should behave and what isn't on the website. This module adds what the website
 * itself says: each published page/post is condensed into a short fact sheet
 * (Haiku), all of them are joined into ONE stored block, and that block is added
 * to the chat prompt after the knowledge file (which wins on any conflict).
 *
 * Nothing is searched per question — the chat reads one option, same as the file.
 *
 * Refreshes:
 *   - on save: a changed page is re-summarized ~1 minute later (WP-Cron event);
 *   - nightly: Chron B schedules a pass that catches anything missed, seeds a
 *     first full build in batches, and emails Glendon possible conflicts between
 *     today's page changes and the knowledge file.
 * Only re-summarizes when a page's text actually changed (hash).
 *
 * Post types: page + post. A site adds more in its ai_chat option:
 *   'knowledge_types' => [ 'portfolio', 'events' ],
 * Never: jobsite_geo, elements, testimonials, galleries, universal, landing.
 *
 * ai_chat option keys: 'site_knowledge' => 'false' turns the whole thing off;
 * 'knowledge_conflicts' => 'false' stops the conflict emails.
 */

if ( ! defined( 'BP_CHAT_SUMMARY_MODEL' ) )  define( 'BP_CHAT_SUMMARY_MODEL', 'claude-haiku-5-5' );
if ( ! defined( 'BP_CHAT_CONFLICT_MODEL' ) ) define( 'BP_CHAT_CONFLICT_MODEL', 'claude-opus-5-5' );

/*--------------------------------------------------------------
# Config
--------------------------------------------------------------*/

function bp_chat_site_knowledge_on( array $o = [] ): bool {
	if ( ! $o ) $o = bp_chat_config();
	return strtolower( trim( (string) ( $o['site_knowledge'] ?? '' ) ) ) !== 'false';
}

function bp_chat_knowledge_post_types(): array {
	$extra = bp_chat_config()['knowledge_types'] ?? [];
	if ( is_string( $extra ) ) $extra = explode( ',', $extra ); // 'portfolio, events' works too
	$types = array_merge( [ 'page', 'post' ], array_filter( array_map( 'trim', (array) $extra ) ) );
	$never = [ 'jobsite_geo', 'elements', 'testimonials', 'galleries', 'universal', 'landing', 'attachment' ];
	return array_values( array_diff( array_unique( array_map( 'strval', $types ) ), $never ) );
}

/** Is this post something the assistant should read? Published, public, not noindexed. */
function bp_chat_knowledge_eligible( $post ): bool {
	$post = get_post( $post );
	if ( ! $post || $post->post_status !== 'publish' || $post->post_password !== '' ) return false;
	if ( ! in_array( $post->post_type, bp_chat_knowledge_post_types(), true ) ) return false;
	// Noindexed in the SEO module (checkout results, data-deletion, app how-tos…) = not for visitors.
	$noindex_key = defined( 'BP_SEO_NOINDEX' ) ? BP_SEO_NOINDEX : '_bp_seo_robots_noindex';
	if ( get_post_meta( $post->ID, $noindex_key, true ) === '1' ) return false;
	// Old blog posts are old news (a 2022 storm update, COVID notices) — skip them.
	// Pages and other types never age out. ai_chat 'knowledge_post_years' (default 2, 0 = keep all).
	if ( $post->post_type === 'post' ) {
		$years = (int) ( bp_chat_config()['knowledge_post_years'] ?? 2 );
		if ( $years > 0 && strtotime( $post->post_date_gmt . ' UTC' ) < strtotime( "-{$years} years" ) ) return false;
	}
	return true;
}


/*--------------------------------------------------------------
# Page Text
--------------------------------------------------------------*/

/**
 * The words on a page: body + Page Top + Page Bottom, with shortcode TAGS removed
 * but the text inside them kept ([txt]…[/txt] is where most copy lives), and
 * markup stripped. Read from the source, never rendered — safe in cron.
 */
function bp_chat_page_text( WP_Post $post ): string {
	$raw = $post->post_content . "\n" . get_post_meta( $post->ID, 'page-top_text', true ) . "\n" . get_post_meta( $post->ID, 'page-bottom_text', true );
	// Value shortcodes print real facts (phone, address, years in business) — render those
	// before every other shortcode tag is stripped, or "call us at [get-biz…]" loses the number.
	$raw = preg_replace_callback( '/\[(get-biz|get-years)\b[^\]]*\]/', function ( $m ) {
		return shortcode_exists( $m[1] ) ? ' ' . do_shortcode( $m[0] ) . ' ' : ' ';
	}, $raw );
	$raw = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $raw );
	$raw = preg_replace( '#<!--.*?-->#s', ' ', $raw );
	$raw = preg_replace( '/\[\/?[a-zA-Z][\w\-]*(?:\s[^\]]*)?\/?\]/', ' ', $raw ); // shortcode tags only
	$raw = preg_replace( '#<(br|/p|/div|/li|/h[1-6]|/tr)\b[^>]*>#i', "\n", $raw );
	$txt = html_entity_decode( wp_strip_all_tags( $raw ), ENT_QUOTES, 'UTF-8' );
	$txt = preg_replace( "/[ \t\x{00A0}]+/u", ' ', $txt );
	$txt = trim( preg_replace( "/\s*\n\s*/", "\n", $txt ) );
	return mb_substr( $txt, 0, 15000 );
}


/*--------------------------------------------------------------
# Store + Assembled Block
--------------------------------------------------------------*/

/** post_id => [ title, path, type, date, hash, summary ] */
function bp_chat_knowledge_store(): array {
	$s = get_option( 'bp_chat_site_pages', [] );
	return is_array( $s ) ? $s : [];
}

function bp_chat_knowledge_save_store( array $store ): void {
	update_option( 'bp_chat_site_pages', $store, false );
	bp_chat_knowledge_assemble( $store );
}

/**
 * Join every summary into the one block the chat prompt reads. Pages first
 * (alphabetical), then posts and other types newest first; capped so a big blog
 * can't bloat the prompt (oldest posts drop first).
 */
function bp_chat_knowledge_assemble( array $store ): void {
	$pages = $others = [];
	foreach ( $store as $id => $row ) {
		if ( trim( (string) ( $row['summary'] ?? '' ) ) === '' ) continue;
		if ( ( $row['type'] ?? '' ) === 'page' ) $pages[ $id ] = $row; else $others[ $id ] = $row;
	}
	uasort( $pages,  fn( $a, $b ) => strcasecmp( $a['title'], $b['title'] ) );
	uasort( $others, fn( $a, $b ) => strcmp( (string) $b['date'], (string) $a['date'] ) );

	$out = '';
	foreach ( $pages + $others as $row ) {
		$chunk = "### {$row['title']} ({$row['path']})\n" . trim( $row['summary'] ) . "\n\n";
		if ( mb_strlen( $out ) + mb_strlen( $chunk ) > 40000 ) break;
		$out .= $chunk;
	}
	update_option( 'bp_chat_site_knowledge', trim( $out ), false );
}

/** The block as it goes into the chat prompt ('' when off or empty). */
function bp_chat_site_knowledge_block(): string {
	if ( ! bp_chat_site_knowledge_on() ) return '';
	$k = trim( (string) get_option( 'bp_chat_site_knowledge', '' ) );
	if ( $k === '' ) return '';
	return "## From the website (refreshed automatically from the site's pages and posts)\n"
		. "These are condensed from the live website. If anything here conflicts with the information above, go with the information above. "
		. "When you point someone to one of these pages, use the path shown in its heading as the link.\n\n" . $k;
}


/*--------------------------------------------------------------
# Queue + Triggers
--------------------------------------------------------------*/

function bp_chat_knowledge_queue_add( array $ids ): void {
	$q = (array) get_option( 'bp_chat_site_queue', [] );
	$q = array_values( array_unique( array_merge( $q, array_map( 'intval', $ids ) ) ) );
	update_option( 'bp_chat_site_queue', $q, false );
}

function bp_chat_knowledge_schedule( int $delay = 60 ): void {
	if ( ! wp_next_scheduled( 'bp_chat_knowledge_run' ) ) wp_schedule_single_event( time() + $delay, 'bp_chat_knowledge_run' );
}

/** Drop a post from the store (unpublished, trashed, deleted, password-protected). */
function bp_chat_knowledge_forget( int $id ): void {
	$store = bp_chat_knowledge_store();
	if ( ! isset( $store[ $id ] ) ) return;
	unset( $store[ $id ] );
	bp_chat_knowledge_save_store( $store );
}

// On save: queue it and refresh in a minute (or drop it if it's no longer public).
add_action( 'save_post', function ( $id, $post ) {
	if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) || ! bp_chat_site_knowledge_on() ) return;
	if ( ! in_array( $post->post_type, bp_chat_knowledge_post_types(), true ) ) return;
	if ( bp_chat_knowledge_eligible( $post ) ) {
		bp_chat_knowledge_queue_add( [ $id ] );
		bp_chat_knowledge_schedule( 60 );
	} else {
		bp_chat_knowledge_forget( (int) $id );
	}
}, 20, 2 );

add_action( 'before_delete_post', function ( $id ) { bp_chat_knowledge_forget( (int) $id ); } );
add_action( 'wp_trash_post',      function ( $id ) { bp_chat_knowledge_forget( (int) $id ); } );

// Page Top / Page Bottom are meta — saving only those still fires save_post on
// the editor, but a meta-only update elsewhere (e.g. `wp bp` CLI) wouldn't.
add_action( 'updated_post_meta', function ( $mid, $id, $key ) {
	if ( ! in_array( $key, [ 'page-top_text', 'page-bottom_text' ], true ) || ! bp_chat_site_knowledge_on() ) return;
	if ( bp_chat_knowledge_eligible( $id ) ) { bp_chat_knowledge_queue_add( [ $id ] ); bp_chat_knowledge_schedule( 60 ); }
}, 10, 3 );

/**
 * Called from Chron B. Chron B runs before init (custom post types aren't
 * registered yet, permalinks can be wrong), so it only queues + schedules;
 * the real work runs a minute later in its own cron request.
 */
function bp_chat_knowledge_nightly(): void {
	if ( ! bp_chat_site_knowledge_on() ) return;
	update_option( 'bp_chat_site_seeded', 1, false );
	update_option( 'bp_chat_site_nightly_due', 1, false );
	bp_chat_knowledge_schedule( 60 );
}


/*--------------------------------------------------------------
# Runner
--------------------------------------------------------------*/

add_action( 'bp_chat_knowledge_run', 'bp_chat_knowledge_run' );

/**
 * Work the queue for up to ~30s (WP Engine kills long requests), then chain
 * another run if anything is left. The nightly pass first adds every eligible
 * post whose text changed (or that's new), and prunes ones that went away.
 */
function bp_chat_knowledge_run(): void {
	if ( ! bp_chat_site_knowledge_on() || get_transient( 'bp_chat_knowledge_lock' ) ) return;
	set_transient( 'bp_chat_knowledge_lock', 1, 90 );
	@set_time_limit( 90 );
	$start = microtime( true );

	$store = bp_chat_knowledge_store();

	// Nightly sweep: find new/changed posts by content hash, prune the gone.
	if ( get_option( 'bp_chat_site_nightly_due' ) ) {
		delete_option( 'bp_chat_site_nightly_due' );
		$first_build = ! $store;
		$ids = get_posts( [
			'post_type'      => bp_chat_knowledge_post_types(),
			'post_status'    => 'publish',
			'posts_per_page' => 400,
			'has_password'   => false,
			'fields'         => 'ids',
			'orderby'        => 'modified',
		] );
		$ids  = array_values( array_filter( $ids, 'bp_chat_knowledge_eligible' ) ); // drops noindexed (pruned below)
		$todo = [];
		foreach ( $ids as $id ) {
			$hash = md5( bp_chat_page_text( get_post( $id ) ) );
			if ( ( $store[ $id ]['hash'] ?? '' ) !== $hash ) $todo[] = $id;
		}
		foreach ( array_keys( $store ) as $id ) {
			if ( ! in_array( (int) $id, $ids, true ) ) unset( $store[ $id ] );
		}
		bp_chat_knowledge_save_store( $store );
		if ( $todo ) bp_chat_knowledge_queue_add( $todo );
		// Conflict email covers the day's changes — not the very first build of every page.
		if ( $first_build ) delete_option( 'bp_chat_site_changed_today' );
		else update_option( 'bp_chat_site_conflict_due', 1, false );
	}

	$queue   = (array) get_option( 'bp_chat_site_queue', [] );
	$changed = empty( $first_build ) ? (array) get_option( 'bp_chat_site_changed_today', [] ) : [];

	while ( $queue && microtime( true ) - $start < 30 ) {
		$id   = (int) array_shift( $queue );
		$post = get_post( $id );
		if ( ! $post || ! bp_chat_knowledge_eligible( $post ) ) { unset( $store[ $id ] ); continue; }

		$text = bp_chat_page_text( $post );
		$hash = md5( $text );
		if ( ( $store[ $id ]['hash'] ?? '' ) === $hash && isset( $store[ $id ]['summary'] ) ) continue; // nothing new

		$summary = mb_strlen( $text ) < 80 ? '' : bp_chat_knowledge_summarize( $post, $text );
		if ( is_wp_error( $summary ) ) { array_unshift( $queue, $id ); break; } // API trouble: retry next run

		$store[ $id ] = [
			'title'   => bp_decode_text( get_the_title( $post ) ),
			'path'    => (string) ( wp_parse_url( get_permalink( $post ), PHP_URL_PATH ) ?: '/' ),
			'type'    => $post->post_type,
			'date'    => $post->post_date,
			'hash'    => $hash,
			'summary' => $summary,
		];
		$changed[] = $id;
	}

	update_option( 'bp_chat_site_queue', array_values( $queue ), false );
	update_option( 'bp_chat_site_changed_today', array_values( array_unique( $changed ) ), false );
	bp_chat_knowledge_save_store( $store );
	update_option( 'bp_chat_site_last_run', time(), false );
	delete_transient( 'bp_chat_knowledge_lock' );

	if ( $queue ) { bp_chat_knowledge_schedule( 120 ); return; }

	// Queue drained after a nightly pass → check today's changes against the knowledge file.
	if ( get_option( 'bp_chat_site_conflict_due' ) ) {
		delete_option( 'bp_chat_site_conflict_due' );
		bp_chat_knowledge_conflicts( $store, $changed );
		delete_option( 'bp_chat_site_changed_today' );
	}
}

/**
 * Backstop for WP-Cron not firing on a quiet WP Engine site: when someone loads
 * wp-admin and work is waiting (and nothing ran in 30 min), do a batch AFTER the
 * page has been sent, so the admin never waits on it.
 */
add_action( 'admin_init', function () {
	if ( wp_doing_ajax() || ! bp_chat_site_knowledge_on() ) return;
	// First time on a site: build everything (in batches) without waiting for tonight.
	if ( ! get_option( 'bp_chat_site_seeded' ) ) {
		update_option( 'bp_chat_site_seeded', 1, false );
		update_option( 'bp_chat_site_nightly_due', 1, false );
		bp_chat_knowledge_schedule( 30 );
	}
	$waiting = get_option( 'bp_chat_site_queue' ) || get_option( 'bp_chat_site_nightly_due' );
	if ( ! $waiting || time() - (int) get_option( 'bp_chat_site_last_run', 0 ) < 30 * MINUTE_IN_SECONDS ) return;
	add_action( 'shutdown', function () {
		if ( function_exists( 'fastcgi_finish_request' ) ) { fastcgi_finish_request(); bp_chat_knowledge_run(); }
	} );
} );

/** One page → short fact sheet. '' when the page has nothing worth knowing. */
function bp_chat_knowledge_summarize( WP_Post $post, string $text ) {
	$customer = function_exists( 'customer_info' ) ? customer_info() : [];
	$company  = bp_decode_text( $customer['name'] ?? get_bloginfo( 'name' ) );

	$system = "You condense pages from {$company}'s website into fact sheets for the website's question-answering assistant. "
		. "Keep only concrete facts a visitor might ask about: services and what's included, how the process works, service areas, "
		. "prices or financing, hours, contact details, guarantees, policies, offers (with their dates), credentials, products, people's names and roles. "
		. "Drop marketing fluff, calls to action, navigation text and anything repeated site-wide. "
		. "Write short lines starting with \"- \", at most about 150 words, in plain text. Never add anything the page doesn't say. "
		. "If the page has no useful facts, reply with exactly: NONE";
	$user = "Page title: " . get_the_title( $post ) . "\n\nPage text:\n" . $text;

	$out = bp_chat_knowledge_claude( BP_CHAT_SUMMARY_MODEL, $system, $user, 2000, 'low', 'AI chat page summary' );
	if ( is_wp_error( $out ) ) return $out;
	$out = trim( $out );
	return ( $out === '' || strtoupper( $out ) === 'NONE' ) ? '' : bp_fix_entities( $out );
}


/*--------------------------------------------------------------
# Conflict Check (nightly email)
--------------------------------------------------------------*/

/**
 * Compare the fact sheets of pages that changed today against the hand-written
 * knowledge file; email Glendon any real contradictions so the file gets fixed.
 */
function bp_chat_knowledge_conflicts( array $store, array $changed ): void {
	$o = bp_chat_config();
	if ( strtolower( trim( (string) ( $o['knowledge_conflicts'] ?? '' ) ) ) === 'false' || ! $changed ) return;

	$file = bp_chat_company_knowledge( $o );
	if ( trim( $file ) === '' ) return;

	$sheets = '';
	foreach ( array_unique( $changed ) as $id ) {
		$row = $store[ $id ] ?? null;
		if ( $row && trim( (string) $row['summary'] ) !== '' ) $sheets .= "### {$row['title']} ({$row['path']})\n{$row['summary']}\n\n";
	}
	if ( $sheets === '' ) return;

	$system = "You check a business's chat-assistant knowledge file against pages on its website that just changed. "
		. "List only real, concrete contradictions: a phone number, address, hours, price, service offered or dropped, service area, person, date or policy "
		. "where the knowledge file and a page now say different things. Ignore differences in wording, emphasis or detail, and anything only one side mentions. "
		. "For each contradiction write three short lines: \"Page: <page heading>\", \"Knowledge file says: …\", \"Page now says: …\", then a blank line. "
		. "If there are none, reply with exactly: NONE";
	$user = "KNOWLEDGE FILE:\n{$file}\n\nPAGES THAT CHANGED TODAY:\n{$sheets}";

	$out = bp_chat_knowledge_claude( BP_CHAT_CONFLICT_MODEL, $system, $user, 4000, 'medium', 'AI chat knowledge conflicts', true );
	if ( is_wp_error( $out ) ) return;
	$out = trim( $out );
	if ( $out === '' || strtoupper( $out ) === 'NONE' ) return;

	emailMe(
		'AI chat knowledge may be out of date · ' . bp_business_name(),
		'<p>Pages changed on the website today say something different from the AI chat knowledge file '
		. '(<code>ai-chat-knowledge.md</code> in the child theme). The chat trusts the file over the pages, so update the file:</p>'
		. '<pre style="white-space:pre-wrap; font-family:Arial,sans-serif; font-size:14px;">' . esc_html( $out ) . '</pre>'
	);
}


/*--------------------------------------------------------------
# Claude Call
--------------------------------------------------------------*/

/**
 * One Messages API call, returning the text (thinking blocks skipped) or WP_Error.
 * Thinking is on by default on these models; effort sets how much. $fallback adds
 * the server-side refusal fallback (Opus 5.5 supports it; Haiku 5.5 doesn't).
 */
function bp_chat_knowledge_claude( string $model, string $system, string $user, int $max_tokens, string $effort, string $context, bool $fallback = false ) {
	$body = [
		'model'         => $model,
		'max_tokens'    => $max_tokens,
		'system'        => $system,
		'messages'      => [ [ 'role' => 'user', 'content' => $user ] ],
		'output_config' => [ 'effort' => $effort ],
	];
	$headers = [
		'Content-Type'      => 'application/json',
		'x-api-key'         => bp_chat_api_key(),
		'anthropic-version' => '2023-06-01',
	];
	if ( $fallback ) {
		$body['fallbacks']          = 'default';
		$headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
	}

	$res = wp_remote_post( 'https://api.anthropic.com/v1/messages', [ 'timeout' => 60, 'headers' => $headers, 'body' => wp_json_encode( $body ) ] );
	if ( is_wp_error( $res ) ) return $res;

	$status  = (int) wp_remote_retrieve_response_code( $res );
	$decoded = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( $status !== 200 || ! is_array( $decoded ) ) {
		if ( function_exists( 'bp_ai_model_alert' ) ) bp_ai_model_alert( $status, $decoded, $model, $context );
		error_log( "BP CHAT {$context}: HTTP {$status} " . ( $decoded['error']['message'] ?? '' ) );
		return new WP_Error( 'api_error', "HTTP {$status}" );
	}
	if ( ( $decoded['stop_reason'] ?? '' ) === 'refusal' ) return '';

	$text = '';
	foreach ( (array) ( $decoded['content'] ?? [] ) as $block ) {
		if ( ( $block['type'] ?? '' ) === 'text' ) $text .= $block['text'];
	}
	return $text;
}
