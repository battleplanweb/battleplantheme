<?php
/**
 * Site Pulse — Messages across sites (one inbox at the hub).
 *
 * Every chat that the battleplanweb user is part of on a client site also shows up in the hub's
 * (bp-webdev.com) Messages screen, and battleplanweb can read, answer, edit, delete and start chats
 * there as if they were on the client site.
 *
 * - The CLIENT SITE stays the source of truth. The hub keeps a mirror: a real local conversation
 *   tagged remote_site + remote_id, so the ordinary Messages screen, unread badge, push, email,
 *   search and "Seen" receipts all work on it without knowing it is remote.
 * - Client people are not hub users. On the hub they are NEGATIVE user ids that point at
 *   msg_remote_people rows (sp_msg_user() resolves them). The client's battleplanweb user maps to the
 *   hub's battleplanweb user.
 * - Client → hub: after any change to a battleplanweb conversation the client pushes, after its reply
 *   is sent: every message past that conversation's hub_synced_id, plus conversations marked dirty
 *   (seen pointers, members) and queued edits/deletes. The same push runs hourly from wp-cron, which
 *   catches up anything a failed push missed and backfills old history on first run.
 * - Hub → client: a message sent from the hub goes to the client FIRST. Only when the client has
 *   saved it does the hub save its copy (with the client's message id), so the two never disagree.
 *   Edits and deletes work the same way. "Seen" is sent after the hub's reply.
 * - Transport is the GBP pairing every site already has (bpgbp_site_key + secret, the registry on the
 *   hub), signed hash_hmac( sha256, timestamp . '.' . rawBody, secret ) as Fleet Pulse does. Hub →
 *   client calls also carry a one-time nonce so a replayed request can't post a message twice.
 * - On a client that relays successfully, battleplanweb's own push/email/text alerts there are
 *   switched off: the hub alerts once instead of every site alerting separately.
 *
 * Switch off on any install with define( 'BP_MSG_HUB', false ).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! defined( 'SP_MSGHUB_SKEW' ) ) define( 'SP_MSGHUB_SKEW', 300 ); // seconds of clock drift allowed
if ( ! defined( 'SP_MSGHUB_BATCH' ) ) define( 'SP_MSGHUB_BATCH', 200 ); // messages per conversation per push
if ( ! defined( 'SP_MSGHUB_HISTORIC' ) ) define( 'SP_MSGHUB_HISTORIC', 2 * HOUR_IN_SECONDS ); // older = backfill: no alert, arrives read


/*--------------------------------------------------------------
# Who is what
--------------------------------------------------------------*/

function sp_msghub_off(): bool {
	return defined( 'BP_MSG_HUB' ) && ! BP_MSG_HUB;
}

/** This install is the hub (holds the GBP token + the site registry). */
function sp_msghub_is_hub(): bool {
	return ! sp_msghub_off() && function_exists( 'sp_fleet_is_hub' ) && sp_fleet_is_hub();
}

function sp_msghub_hub_url(): string {
	$hub = function_exists( 'bpgbp_cfg' ) ? bpgbp_cfg( 'HUB_URL' ) : '';
	if ( '' === $hub && defined( 'BPGBP_PAIR_HUB' ) ) $hub = (string) BPGBP_PAIR_HUB;
	return rtrim( (string) $hub, '/' );
}

/** This install is a client with a pairing to sign with. */
function sp_msghub_client_on(): bool {
	if ( sp_msghub_off() || sp_msghub_is_hub() || ! function_exists( 'bpgbp_cfg' ) ) return false;
	return '' !== bpgbp_cfg( 'SITE_KEY' ) && '' !== bpgbp_cfg( 'SITE_SECRET' ) && '' !== sp_msghub_hub_url();
}

/** The battleplanweb user on THIS install (the same person on every site). */
function sp_msghub_bp_uid(): int {
	static $id = null;
	if ( null === $id ) {
		$u  = get_user_by( 'login', 'battleplanweb' );
		$id = $u ? (int) $u->ID : 0;
	}
	return $id;
}

/** On the hub: may the person using Site Pulse right now use other sites' chats? battleplanweb only, never while impersonating. */
function sp_msghub_hub_user_ok(): bool {
	if ( ! sp_msghub_is_hub() || site_pulse_is_impersonating() ) return false;
	$bp = sp_msghub_bp_uid();
	return $bp && site_pulse_effective_user_id() === $bp;
}

/**
 * On a client: should a local alert to $uid be skipped because the hub delivers it instead? Only for
 * battleplanweb, and only while this site's pushes are being accepted (a site whose pairing is broken
 * keeps alerting locally, so nothing goes silent).
 */
function sp_msghub_skip_local_notify( int $uid ): bool {
	return $uid > 0 && $uid === sp_msghub_bp_uid() && sp_msghub_client_on() && '1' === get_option( 'sp_msghub_ok' );
}


/*--------------------------------------------------------------
# Signed transport
--------------------------------------------------------------*/

/** POST signed JSON. Returns the decoded reply, or WP_Error with the far side's message. */
function sp_msghub_post( string $url, array $payload, string $secret, string $site_key = '' ) {
	$body = wp_json_encode( $payload );
	if ( false === $body ) return new WP_Error( 'sp_msghub_encode', 'Could not encode the request.' );
	$ts      = (string) time();
	$headers = [
		'Content-Type'      => 'application/json',
		'X-BPGBP-Timestamp' => $ts,
		'X-BPGBP-Signature' => hash_hmac( 'sha256', $ts . '.' . $body, $secret ),
	];
	if ( '' !== $site_key ) $headers['X-BPGBP-Site'] = $site_key;

	// No redirects: a redirected POST arrives as a GET and would fail in a confusing way.
	$res = wp_remote_post( $url, [ 'timeout' => 20, 'redirection' => 0, 'headers' => $headers, 'body' => $body ] );
	if ( is_wp_error( $res ) ) return $res;
	$code = (int) wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( 200 !== $code || ! is_array( $data ) ) {
		$msg = is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : 'HTTP ' . $code;
		return new WP_Error( 'sp_msghub_http', $msg, [ 'status' => $code ] );
	}
	return $data;
}

/** Client: verify a request from the hub, signed with this site's own pairing secret. */
function sp_msghub_client_verify( WP_REST_Request $request ) {
	if ( ! sp_msghub_client_on() ) return new WP_Error( 'sp_msghub_off', 'Cross-site messages are off here.', [ 'status' => 404 ] );
	$ts  = (string) $request->get_header( 'x-bpgbp-timestamp' );
	$sig = (string) $request->get_header( 'x-bpgbp-signature' );
	if ( '' === $ts || '' === $sig ) return new WP_Error( 'sp_msghub_auth', 'Missing authentication.', [ 'status' => 401 ] );
	if ( abs( time() - (int) $ts ) > SP_MSGHUB_SKEW ) return new WP_Error( 'sp_msghub_stale', 'Request timestamp outside the allowed window.', [ 'status' => 401 ] );
	$expected = hash_hmac( 'sha256', $ts . '.' . $request->get_body(), bpgbp_cfg( 'SITE_SECRET' ) );
	if ( ! hash_equals( $expected, $sig ) ) return new WP_Error( 'sp_msghub_sig', 'Signature mismatch.', [ 'status' => 403 ] );

	// One-time nonce: a replayed request inside the timestamp window is refused, not run twice.
	$p     = (array) $request->get_json_params();
	$nonce = (string) ( $p['nonce'] ?? '' );
	if ( '' === $nonce ) return new WP_Error( 'sp_msghub_nonce', 'Missing nonce.', [ 'status' => 400 ] );
	$key = 'sp_msghub_n_' . md5( $nonce );
	if ( get_transient( $key ) ) return new WP_Error( 'sp_msghub_replay', 'Request already handled.', [ 'status' => 409 ] );
	set_transient( $key, 1, 2 * SP_MSGHUB_SKEW );
	return true;
}

add_action( 'rest_api_init', function () {
	if ( sp_msghub_is_hub() && function_exists( 'sp_fleet_verify_signature' ) ) {
		register_rest_route( 'bpmsg/v1', '/hub', [
			'methods'             => 'POST',
			'callback'            => 'sp_msghub_hub_receive',
			'permission_callback' => 'sp_fleet_verify_signature', // registry secret, active sites only
		] );
	}
	if ( sp_msghub_client_on() ) {
		register_rest_route( 'bpmsg/v1', '/client', [
			'methods'             => 'POST',
			'callback'            => 'sp_msghub_client_receive',
			'permission_callback' => 'sp_msghub_client_verify',
		] );
	}
} );


/*--------------------------------------------------------------
# HUB — the registry, remote people, remote conversations
--------------------------------------------------------------*/

/** An active registry row for a site key (secret, site_url, label). */
function sp_msghub_site( string $site_key ): ?array {
	static $cache = [];
	if ( array_key_exists( $site_key, $cache ) ) return $cache[ $site_key ];
	if ( ! function_exists( 'bpgbp_registry_table' ) ) return $cache[ $site_key ] = null;
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		'SELECT site_key, label, site_url, secret FROM ' . bpgbp_registry_table() . ' WHERE site_key = %s AND status = %s',
		$site_key, 'active'
	), ARRAY_A );
	return $cache[ $site_key ] = $row ?: null;
}

function sp_msghub_site_label( string $site_key ): string {
	$s = sp_msghub_site( $site_key );
	$label = $s && ! empty( $s['label'] ) ? bp_decode_text( (string) $s['label'] ) : '';
	return '' !== $label ? $label : $site_key;
}

/** Sites that have reported in with Site Pulse (so they can take a new chat), for the New Message picker. */
function sp_msghub_sites_list(): array {
	$seen = get_option( 'sp_msghub_sites', [] );
	$out  = [];
	foreach ( is_array( $seen ) ? $seen : [] as $key => $ts ) {
		if ( ! sp_msghub_site( (string) $key ) ) continue;
		$out[] = [ 'key' => (string) $key, 'label' => sp_msghub_site_label( (string) $key ) ];
	}
	usort( $out, fn( $a, $b ) => strcasecmp( $a['label'], $b['label'] ) );
	return $out;
}

/** Hub: the remote site + id a local conversation mirrors, or null for an ordinary local one. */
function sp_msghub_remote_of( int $cid ): ?array {
	static $cache = [];
	if ( array_key_exists( $cid, $cache ) ) return $cache[ $cid ];
	if ( ! sp_msghub_is_hub() ) return $cache[ $cid ] = null;
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		'SELECT remote_site, remote_id FROM ' . site_pulse_table( 'conversations' ) . ' WHERE id = %d', $cid
	), ARRAY_A );
	if ( ! $row || empty( $row['remote_site'] ) || ! (int) $row['remote_id'] ) return $cache[ $cid ] = null;
	return $cache[ $cid ] = [ 'site' => (string) $row['remote_site'], 'remote_id' => (int) $row['remote_id'] ];
}

/** Hub: a client person as a local (negative) user id, created or refreshed. */
function sp_msghub_person( string $site, int $remote_uid, string $name = '', string $photo = '' ): int {
	static $cache = [];
	$k = $site . ':' . $remote_uid;
	if ( isset( $cache[ $k ] ) ) return $cache[ $k ];
	global $wpdb;
	$t = site_pulse_table( 'msg_remote_people' );
	if ( '' !== $name ) {
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO $t (site_key, remote_user_id, name, photo, updated_at) VALUES (%s, %d, %s, %s, %s)
			 ON DUPLICATE KEY UPDATE name = VALUES(name), photo = VALUES(photo), updated_at = VALUES(updated_at)",
			$site, $remote_uid, mb_substr( sanitize_text_field( $name ), 0, 190 ), esc_url_raw( $photo ), current_time( 'mysql' )
		) );
	}
	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE site_key = %s AND remote_user_id = %d", $site, $remote_uid ) );
	if ( ! $id ) {
		$wpdb->insert( $t, [ 'site_key' => $site, 'remote_user_id' => $remote_uid, 'name' => 'Unknown user', 'photo' => '', 'updated_at' => current_time( 'mysql' ) ] );
		$id = (int) $wpdb->insert_id;
	}
	return $cache[ $k ] = -$id;
}

/** Hub: name + photo of a remote (negative-id) person, for sp_msg_user(). */
function sp_msghub_person_row( int $neg_uid ): ?array {
	static $cache = [];
	if ( array_key_exists( $neg_uid, $cache ) ) return $cache[ $neg_uid ];
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		'SELECT name, photo FROM ' . site_pulse_table( 'msg_remote_people' ) . ' WHERE id = %d', -$neg_uid
	), ARRAY_A );
	return $cache[ $neg_uid ] = $row ?: null;
}

/** Hub: a client's message id → the local copy's id in that conversation (0 if not here). */
function sp_msghub_local_msg( int $cid, int $remote_mid ): int {
	if ( ! $remote_mid ) return 0;
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare(
		'SELECT id FROM ' . site_pulse_table( 'messages' ) . ' WHERE conversation_id = %d AND remote_id = %d', $cid, $remote_mid
	) );
}

/** Hub: the newest local message at or before a client message id (to place a "seen" pointer). */
function sp_msghub_local_msg_upto( int $cid, int $remote_mid ): int {
	if ( ! $remote_mid ) return 0;
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare(
		'SELECT MAX(id) FROM ' . site_pulse_table( 'messages' ) . ' WHERE conversation_id = %d AND remote_id IS NOT NULL AND remote_id <= %d', $cid, $remote_mid
	) );
}

/** Hub: call a client site about one of its conversations. Returns the reply or WP_Error. */
function sp_msghub_call_site( string $site_key, string $action, array $args = [] ) {
	$site = sp_msghub_site( $site_key );
	if ( ! $site || empty( $site['site_url'] ) ) return new WP_Error( 'sp_msghub_site', 'That site is not connected to the hub.' );
	$url = rtrim( (string) $site['site_url'], '/' ) . '/?rest_route=/bpmsg/v1/client';
	$res = sp_msghub_post( $url, [ 'action' => $action, 'nonce' => wp_generate_uuid4() ] + $args, (string) $site['secret'] );
	if ( is_wp_error( $res ) ) {
		$code = (int) ( $res->get_error_data()['status'] ?? 0 );
		if ( 404 === $code ) return new WP_Error( 'sp_msghub_404', sp_msghub_site_label( $site_key ) . ' isn’t running the update with cross-site messages yet.' );
		return new WP_Error( 'sp_msghub_fail', 'Couldn’t reach ' . sp_msghub_site_label( $site_key ) . ': ' . $res->get_error_message() );
	}
	return $res;
}

/** Hub: forward something about a mirrored conversation. null = it's a local conversation, carry on normally. */
function sp_msghub_forward( int $cid, string $action, array $args = [] ) {
	$r = sp_msghub_remote_of( $cid );
	if ( ! $r ) return null;
	return sp_msghub_call_site( $r['site'], $action, [ 'conv' => $r['remote_id'] ] + $args );
}

/**
 * Hub: send a new message (text and/or an attachment URL) to the client first. Returns the client's
 * message id, null for a local conversation, or WP_Error (then nothing is saved here either).
 */
function sp_msghub_forward_message( int $cid, string $body, int $reply_to_local, array $attach = [] ) {
	if ( ! sp_msghub_remote_of( $cid ) ) return null;
	global $wpdb;
	$reply_remote = $reply_to_local ? (int) $wpdb->get_var( $wpdb->prepare(
		'SELECT remote_id FROM ' . site_pulse_table( 'messages' ) . ' WHERE id = %d', $reply_to_local
	) ) : 0;
	$res = sp_msghub_forward( $cid, 'send', [
		'body'        => $body,
		'reply_to'    => $reply_remote,
		'attach_url'  => $attach['url'] ?? '',
		'attach_name' => $attach['name'] ?? '',
		'attach_mime' => $attach['mime'] ?? '',
	] );
	if ( is_wp_error( $res ) ) return $res;
	$rid = (int) ( $res['id'] ?? 0 );
	return $rid ?: new WP_Error( 'sp_msghub_send', 'The other site didn’t confirm the message.' );
}

/** Hub: edit/delete a mirrored message on the client first. null = local, true = done, WP_Error = refused. */
function sp_msghub_forward_change( int $local_mid, string $action, string $body = '' ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		'SELECT conversation_id, remote_id FROM ' . site_pulse_table( 'messages' ) . ' WHERE id = %d', $local_mid
	), ARRAY_A );
	if ( ! $row || ! sp_msghub_remote_of( (int) $row['conversation_id'] ) ) return null;
	if ( ! (int) $row['remote_id'] ) return true; // never reached the client; local change only
	$res = sp_msghub_forward( (int) $row['conversation_id'], $action, [ 'msg' => (int) $row['remote_id'], 'body' => $body ] );
	return is_wp_error( $res ) ? $res : true;
}

/** Hub: tell the client battleplanweb has seen a mirrored conversation up to its latest message. */
function sp_msghub_forward_seen( int $cid ): void {
	if ( ! sp_msghub_remote_of( $cid ) ) return;
	global $wpdb;
	$rmax = (int) $wpdb->get_var( $wpdb->prepare(
		'SELECT MAX(remote_id) FROM ' . site_pulse_table( 'messages' ) . ' WHERE conversation_id = %d', $cid
	) );
	if ( $rmax ) sp_msghub_forward( $cid, 'seen', [ 'msg' => $rmax ] );
}

/** Hub: a client's people, for the New Message picker. Returns [contacts] or WP_Error. */
function sp_msghub_remote_contacts( string $site_key ) {
	$res = sp_msghub_call_site( $site_key, 'contacts' );
	if ( is_wp_error( $res ) ) return $res;
	return array_map( fn( $c ) => [
		'id'    => (int) ( $c['id'] ?? 0 ),
		'name'  => sanitize_text_field( (string) ( $c['name'] ?? '' ) ),
		'meta'  => sanitize_text_field( (string) ( $c['meta'] ?? '' ) ),
		'photo' => esc_url_raw( (string) ( $c['photo'] ?? '' ) ),
	], (array) ( $res['contacts'] ?? [] ) );
}

/** Hub: start (or reopen) a DM or group on a client site and mirror it. Returns the local conversation id or WP_Error. */
function sp_msghub_remote_start( string $site_key, array $user_ids, string $title = '', bool $group = false ) {
	$res = sp_msghub_call_site( $site_key, 'start', [ 'user_ids' => array_values( array_map( 'intval', $user_ids ) ), 'title' => $title, 'group' => $group ] );
	if ( is_wp_error( $res ) ) return $res;
	if ( empty( $res['conversation'] ) || ! is_array( $res['conversation'] ) ) return new WP_Error( 'sp_msghub_start', 'The other site didn’t return the conversation.' );
	$in  = sp_msghub_ingest( $site_key, [ 'conversations' => [ $res['conversation'] ] ] );
	$cid = (int) ( $in['map'][ (int) $res['conversation']['id'] ] ?? 0 );
	if ( ! $cid ) return new WP_Error( 'sp_msghub_start', 'Couldn’t set up the conversation here.' );
	global $wpdb;
	$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'hidden_at' => null ], [ 'conversation_id' => $cid, 'user_id' => sp_msghub_bp_uid() ] );
	return $cid;
}


/*--------------------------------------------------------------
# HUB — taking in what a client sends
--------------------------------------------------------------*/

function sp_msghub_hub_receive( WP_REST_Request $request ) {
	$site = (string) $request->get_param( '_bp_fleet_site_key' );
	$p    = json_decode( $request->get_body(), true );
	if ( ! is_array( $p ) ) return new WP_Error( 'sp_msghub_bad', 'Unreadable body.', [ 'status' => 400 ] );
	if ( ! sp_msghub_bp_uid() ) return new WP_Error( 'sp_msghub_nouser', 'The hub has no battleplanweb user.', [ 'status' => 500 ] );

	// Remember the site runs Site Pulse with this feature, so the New Message picker can offer it.
	$seen = get_option( 'sp_msghub_sites', [] );
	if ( ! is_array( $seen ) ) $seen = [];
	$seen[ $site ] = time();
	update_option( 'sp_msghub_sites', $seen, false );

	$out = sp_msghub_ingest( $site, $p );
	return new WP_REST_Response( [ 'ok' => true, 'acked' => $out['acked'] ], 200 );
}

/**
 * Hub: take in a client's conversations (meta, participants, messages, seen pointers) and queued
 * edits/deletes. Safe to receive the same thing twice: messages are matched on (conversation, remote_id).
 * Returns [ 'map' => remote cid → local cid, 'acked' => remote cid → highest client message id held ].
 */
function sp_msghub_ingest( string $site, array $p ): array {
	global $wpdb;
	$me  = sp_msghub_bp_uid();
	$out = [ 'map' => [], 'acked' => [] ];
	if ( ! $me ) return $out;

	$ct  = site_pulse_table( 'conversations' );
	$cpt = site_pulse_table( 'conversation_participants' );
	$mt  = site_pulse_table( 'messages' );

	foreach ( (array) ( $p['conversations'] ?? [] ) as $c ) {
		if ( ! is_array( $c ) ) continue;
		$rid = (int) ( $c['id'] ?? 0 );
		if ( ! $rid ) continue;

		// People: client battleplanweb = me; everyone else a remote person.
		$pmap = [];
		foreach ( (array) ( $c['participants'] ?? [] ) as $pp ) {
			$ruid = (int) ( $pp['id'] ?? 0 );
			if ( ! $ruid ) continue;
			$pmap[ $ruid ] = ! empty( $pp['is_bp'] ) ? $me : sp_msghub_person( $site, $ruid, (string) ( $pp['name'] ?? '' ), (string) ( $pp['photo'] ?? '' ) );
		}
		$map_uid = function ( int $ruid, string $name = '' ) use ( &$pmap, $site, $c ) {
			if ( isset( $pmap[ $ruid ] ) ) return $pmap[ $ruid ];
			if ( $ruid && $ruid === (int) ( $c['bp_id'] ?? 0 ) ) return $pmap[ $ruid ] = sp_msghub_bp_uid();
			return $pmap[ $ruid ] = sp_msghub_person( $site, $ruid, $name );
		};

		// The conversation.
		$now     = current_time( 'mysql' );
		$created = ! empty( $c['created_gmt'] ) ? get_date_from_gmt( (string) $c['created_gmt'] ) : $now;
		$title   = isset( $c['title'] ) && '' !== (string) $c['title'] ? sanitize_text_field( (string) $c['title'] ) : null;
		$cid     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $ct WHERE remote_site = %s AND remote_id = %d", $site, $rid ) );
		if ( ! $cid ) {
			$wpdb->insert( $ct, [
				'is_group'    => (int) ! empty( $c['is_group'] ),
				'title'       => $title,
				'created_by'  => $map_uid( (int) ( $c['created_by'] ?? 0 ) ),
				'created_at'  => $created,
				'updated_at'  => $created,
				'remote_site' => $site,
				'remote_id'   => $rid,
			] );
			$cid = (int) $wpdb->insert_id;
			if ( ! $cid ) continue;
		} else {
			$wpdb->update( $ct, [ 'is_group' => (int) ! empty( $c['is_group'] ), 'title' => $title ], [ 'id' => $cid ] );
		}
		$out['map'][ $rid ] = $cid;

		// Participants: add who's new (starting read at the current end), drop who left the client's copy.
		// (Never act on an empty list: that's a bad payload, not "everyone left".)
		if ( $pmap ) {
			$want = array_values( array_unique( array_values( $pmap ) ) );
			$have = sp_msg_participant_ids( $cid );
			foreach ( array_diff( $want, $have ) as $uid ) sp_msg_add_participant( $cid, (int) $uid, $uid === $me ? 0 : sp_msg_max_message_id( $cid ) );
			foreach ( array_diff( $have, $want ) as $uid ) $wpdb->delete( $cpt, [ 'conversation_id' => $cid, 'user_id' => (int) $uid ] );
		}

		// Messages, oldest first.
		$msgs = (array) ( $c['messages'] ?? [] );
		usort( $msgs, fn( $a, $b ) => (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 ) );
		$historic_max = 0;
		$fresh        = []; // [ local sender, preview ] for alerts
		$latest_at    = '';
		$acked        = 0;
		foreach ( $msgs as $m ) {
			$rmid = (int) ( $m['id'] ?? 0 );
			if ( ! $rmid ) continue;
			$acked  = max( $acked, $rmid );
			$sender = $map_uid( (int) ( $m['sender_id'] ?? 0 ), (string) ( $m['sender_name'] ?? '' ) );
			$gmt    = (string) ( $m['created_gmt'] ?? '' );
			$at     = '' !== $gmt ? get_date_from_gmt( $gmt ) : $now;
			$row    = [
				'body'        => sanitize_textarea_field( (string) ( $m['body'] ?? '' ) ),
				'edited'      => (int) ! empty( $m['edited'] ),
				'attach_url'  => ! empty( $m['attach_url'] ) ? esc_url_raw( (string) $m['attach_url'] ) : null,
				'attach_name' => ! empty( $m['attach_name'] ) ? sanitize_text_field( (string) $m['attach_name'] ) : null,
				'attach_mime' => ! empty( $m['attach_mime'] ) ? sanitize_text_field( (string) $m['attach_mime'] ) : null,
			];
			$existing = sp_msghub_local_msg( $cid, $rmid );
			if ( $existing ) { $wpdb->update( $mt, $row, [ 'id' => $existing ] ); continue; } // heals a missed edit

			$wpdb->insert( $mt, $row + [
				'conversation_id' => $cid,
				'sender_id'       => $sender,
				'recipient_id'    => 0,
				'is_read'         => 0,
				'reply_to_id'     => sp_msghub_local_msg( $cid, (int) ( $m['reply_to_id'] ?? 0 ) ),
				'created_at'      => $at,
				'remote_id'       => $rmid,
			] );
			$lid = (int) $wpdb->insert_id;
			if ( ! $lid ) continue; // lost a race with the same message arriving another way
			if ( $at > $latest_at ) $latest_at = $at;

			if ( $sender === $me ) {
				$wpdb->query( $wpdb->prepare( "UPDATE $cpt SET last_read_message_id = GREATEST(last_read_message_id, %d) WHERE conversation_id = %d AND user_id = %d", $lid, $cid, $me ) );
			} elseif ( '' !== $gmt && strtotime( $gmt . ' UTC' ) < time() - SP_MSGHUB_HISTORIC ) {
				$historic_max = $lid; // backfilled history: arrives read, no alert
			} else {
				$fresh[] = [ $sender, '' !== $row['body'] ? $row['body'] : ( '📎 ' . ( $row['attach_name'] ?: 'Attachment' ) ) ];
			}
		}
		if ( '' !== $latest_at ) $wpdb->query( $wpdb->prepare( "UPDATE $ct SET updated_at = GREATEST(updated_at, %s) WHERE id = %d", $latest_at, $cid ) );
		if ( $historic_max ) $wpdb->query( $wpdb->prepare( "UPDATE $cpt SET last_read_message_id = GREATEST(last_read_message_id, %d) WHERE conversation_id = %d AND user_id = %d", $historic_max, $cid, $me ) );

		// Seen pointers. Theirs → "Seen" receipts here; battleplanweb's (read on the client site itself) → read here too.
		foreach ( (array) ( $c['participants'] ?? [] ) as $pp ) {
			$uid  = $pmap[ (int) ( $pp['id'] ?? 0 ) ] ?? 0;
			$seen = sp_msghub_local_msg_upto( $cid, (int) ( $pp['seen_message_id'] ?? 0 ) );
			if ( ! $uid || ! $seen ) continue;
			$seen_at = ! empty( $pp['seen_gmt'] ) ? get_date_from_gmt( (string) $pp['seen_gmt'] ) : $now;
			if ( $uid === $me ) {
				$wpdb->query( $wpdb->prepare( "UPDATE $cpt SET last_read_message_id = GREATEST(last_read_message_id, %d) WHERE conversation_id = %d AND user_id = %d", $seen, $cid, $me ) );
			} else {
				$wpdb->query( $wpdb->prepare( "UPDATE $cpt SET seen_message_id = %d, seen_at = %s WHERE conversation_id = %d AND user_id = %d AND seen_message_id < %d", $seen, $seen_at, $cid, $uid, $seen ) );
			}
		}

		$out['acked'][ $rid ] = $acked;
		foreach ( $fresh as [ $sender, $preview ] ) sp_msg_notify_participants( $cid, $sender, $preview );
	}

	// Edits and deletes made on the client after the message had already come over.
	foreach ( (array) ( $p['ops'] ?? [] ) as $op ) {
		if ( ! is_array( $op ) ) continue;
		$cid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $ct WHERE remote_site = %s AND remote_id = %d", $site, (int) ( $op['conv'] ?? 0 ) ) );
		$lid = $cid ? sp_msghub_local_msg( $cid, (int) ( $op['msg'] ?? 0 ) ) : 0;
		if ( ! $lid ) continue;
		if ( 'edit' === ( $op['type'] ?? '' ) ) {
			$wpdb->update( $mt, [ 'body' => sanitize_textarea_field( (string) ( $op['body'] ?? '' ) ), 'edited' => 1 ], [ 'id' => $lid ] );
		} elseif ( 'delete' === ( $op['type'] ?? '' ) ) {
			$wpdb->delete( $mt, [ 'id' => $lid ] );
		}
	}
	return $out;
}


/*--------------------------------------------------------------
# CLIENT — what the hub asks for
--------------------------------------------------------------*/

/** Client: one conversation as the hub needs it, with messages after $after_id. */
function sp_msghub_conv_payload( int $cid, int $after_id = 0 ): ?array {
	global $wpdb;
	$conv = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . site_pulse_table( 'conversations' ) . ' WHERE id = %d', $cid ), ARRAY_A );
	if ( ! $conv ) return null;
	$bp  = sp_msghub_bp_uid();
	$gmt = fn( $local ) => $local ? get_gmt_from_date( (string) $local ) : '';

	$people = [];
	$prows  = $wpdb->get_results( $wpdb->prepare(
		'SELECT user_id, seen_message_id, seen_at FROM ' . site_pulse_table( 'conversation_participants' ) . ' WHERE conversation_id = %d', $cid
	), ARRAY_A ) ?: [];
	foreach ( $prows as $pr ) {
		$uid = (int) $pr['user_id'];
		$u   = sp_msg_user( $uid );
		$people[] = [
			'id'              => $uid,
			'is_bp'           => $uid === $bp,
			'name'            => $u['name'],
			'photo'           => sp_msghub_abs_url( (string) $u['photo'] ),
			'seen_message_id' => (int) $pr['seen_message_id'],
			'seen_gmt'        => $gmt( $pr['seen_at'] ),
		];
	}

	$rows = $wpdb->get_results( $wpdb->prepare(
		'SELECT id, sender_id, body, edited, attach_url, attach_name, attach_mime, reply_to_id, created_at
		 FROM ' . site_pulse_table( 'messages' ) . ' WHERE conversation_id = %d AND id > %d ORDER BY id ASC LIMIT %d',
		$cid, $after_id, SP_MSGHUB_BATCH
	), ARRAY_A ) ?: [];
	$msgs = array_map( fn( $r ) => [
		'id'          => (int) $r['id'],
		'sender_id'   => (int) $r['sender_id'],
		'sender_name' => sp_msg_user( (int) $r['sender_id'] )['name'],
		'body'        => (string) $r['body'],
		'edited'      => (int) $r['edited'],
		'attach_url'  => sp_msghub_abs_url( (string) $r['attach_url'] ),
		'attach_name' => (string) $r['attach_name'],
		'attach_mime' => (string) $r['attach_mime'],
		'reply_to_id' => (int) $r['reply_to_id'],
		'created_gmt' => $gmt( $r['created_at'] ),
	], $rows );

	return [
		'id'           => $cid,
		'is_group'     => (int) $conv['is_group'],
		'title'        => (string) $conv['title'],
		'created_by'   => (int) $conv['created_by'],
		'created_gmt'  => $gmt( $conv['created_at'] ),
		'bp_id'        => $bp,
		'participants' => $people,
		'messages'     => $msgs,
	];
}

function sp_msghub_client_receive( WP_REST_Request $request ) {
	global $wpdb;
	$p   = (array) $request->get_json_params();
	$bp  = sp_msghub_bp_uid();
	$act = (string) ( $p['action'] ?? '' );
	if ( ! $bp || ! site_pulse_get_user_profile( $bp ) ) return new WP_Error( 'sp_msghub_nouser', 'battleplanweb has no Site Pulse profile on this site.', [ 'status' => 400 ] );

	if ( 'contacts' === $act ) {
		$contacts = array_map( fn( $c ) => [ 'photo' => sp_msghub_abs_url( (string) ( $c['photo'] ?? '' ) ) ] + $c, sp_msg_contacts( $bp ) );
		return new WP_REST_Response( [ 'contacts' => $contacts ], 200 );
	}

	if ( 'start' === $act ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $p['user_ids'] ?? [] ) ),
			fn( $id ) => $id > 0 && $id !== $bp && site_pulse_get_user_profile( $id ) ) ) );
		if ( ! $ids ) return new WP_Error( 'sp_msghub_who', 'Pick someone to message.', [ 'status' => 400 ] );
		if ( empty( $p['group'] ) && 1 === count( $ids ) ) {
			$cid = sp_msg_find_or_create_dm( $bp, $ids[0] );
			$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'hidden_at' => null ], [ 'conversation_id' => $cid, 'user_id' => $bp ] );
		} else {
			if ( count( $ids ) < 2 ) return new WP_Error( 'sp_msghub_who', 'Pick at least two people for a group.', [ 'status' => 400 ] );
			$now   = current_time( 'mysql' );
			$title = trim( sanitize_text_field( (string) ( $p['title'] ?? '' ) ) );
			$wpdb->insert( site_pulse_table( 'conversations' ), [ 'is_group' => 1, 'title' => '' !== $title ? $title : null, 'created_by' => $bp, 'created_at' => $now, 'updated_at' => $now ] );
			$cid = (int) $wpdb->insert_id;
			sp_msg_add_participant( $cid, $bp );
			foreach ( $ids as $id ) sp_msg_add_participant( $cid, $id );
		}
		$conv = sp_msghub_conv_payload( $cid );
		if ( $conv && $conv['messages'] ) sp_msghub_mark_synced( $cid, (int) end( $conv['messages'] )['id'] );
		return new WP_REST_Response( [ 'conversation' => $conv ], 200 );
	}

	// Everything else is about one conversation battleplanweb is in.
	$cid = (int) ( $p['conv'] ?? 0 );
	if ( ! $cid || ! sp_msg_is_participant( $cid, $bp ) ) return new WP_Error( 'sp_msghub_conv', 'That conversation no longer includes Battle Plan on this site.', [ 'status' => 404 ] );
	$mt = site_pulse_table( 'messages' );

	if ( 'send' === $act ) {
		$body = trim( sanitize_textarea_field( (string) ( $p['body'] ?? '' ) ) );
		$url  = esc_url_raw( (string) ( $p['attach_url'] ?? '' ) );
		if ( '' === $body && '' === $url ) return new WP_Error( 'sp_msghub_empty', 'Message is empty.', [ 'status' => 400 ] );
		$now = current_time( 'mysql' );
		$wpdb->insert( $mt, [
			'conversation_id' => $cid,
			'sender_id'       => $bp,
			'recipient_id'    => 0,
			'body'            => $body,
			'is_read'         => 0,
			'attach_url'      => '' !== $url ? $url : null,
			'attach_name'     => '' !== $url ? sanitize_text_field( (string) ( $p['attach_name'] ?? '' ) ) : null,
			'attach_mime'     => '' !== $url ? sanitize_text_field( (string) ( $p['attach_mime'] ?? '' ) ) : null,
			'reply_to_id'     => sp_msg_valid_reply_to( (int) ( $p['reply_to'] ?? 0 ), $cid ),
			'created_at'      => $now,
		] );
		$mid = (int) $wpdb->insert_id;
		if ( ! $mid ) return new WP_Error( 'sp_msghub_db', 'Could not save the message.', [ 'status' => 500 ] );
		$wpdb->update( site_pulse_table( 'conversations' ), [ 'updated_at' => $now ], [ 'id' => $cid ] );
		$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'last_read_message_id' => $mid ], [ 'conversation_id' => $cid, 'user_id' => $bp ] );
		sp_msg_notify_participants( $cid, $bp, '' !== $body ? $body : ( '📎 ' . ( $p['attach_name'] ?? 'Attachment' ) ) );
		return new WP_REST_Response( [ 'id' => $mid ], 200 );
	}

	$mid = (int) ( $p['msg'] ?? 0 );

	if ( 'edit' === $act || 'delete' === $act ) {
		$sender = (int) $wpdb->get_var( $wpdb->prepare( "SELECT sender_id FROM $mt WHERE id = %d AND conversation_id = %d", $mid, $cid ) );
		if ( ! $sender ) return new WP_REST_Response( [ 'ok' => true ], 200 ); // already gone
		if ( $sender !== $bp ) return new WP_Error( 'sp_msghub_own', 'Only your own messages can be changed.', [ 'status' => 403 ] );
		if ( 'edit' === $act ) {
			$body = trim( sanitize_textarea_field( (string) ( $p['body'] ?? '' ) ) );
			if ( '' === $body ) return new WP_Error( 'sp_msghub_empty', 'Message is empty.', [ 'status' => 400 ] );
			$wpdb->update( $mt, [ 'body' => $body, 'edited' => 1 ], [ 'id' => $mid ] );
		} else {
			$wpdb->delete( $mt, [ 'id' => $mid ] );
		}
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	if ( 'seen' === $act ) {
		$upto = min( $mid, sp_msg_max_message_id( $cid ) );
		$cpt  = site_pulse_table( 'conversation_participants' );
		$wpdb->query( $wpdb->prepare(
			"UPDATE $cpt SET last_read_message_id = GREATEST(last_read_message_id, %d), seen_message_id = GREATEST(seen_message_id, %d), seen_at = %s
			 WHERE conversation_id = %d AND user_id = %d",
			$upto, $upto, current_time( 'mysql' ), $cid, $bp
		) );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	return new WP_Error( 'sp_msghub_action', 'Unknown action.', [ 'status' => 400 ] );
}


/*--------------------------------------------------------------
# CLIENT — pushing to the hub
--------------------------------------------------------------*/

/** Client: a photo/attachment URL as the hub must see it (a site-relative path means nothing there). */
function sp_msghub_abs_url( string $url ): string {
	return ( '' !== $url && '/' === $url[0] && ( strlen( $url ) < 2 || '/' !== $url[1] ) ) ? home_url( $url ) : $url;
}

function sp_msghub_mark_synced( int $cid, int $upto ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare(
		'UPDATE ' . site_pulse_table( 'conversations' ) . ' SET hub_synced_id = GREATEST(hub_synced_id, %d) WHERE id = %d', $upto, $cid
	) );
}

function sp_msghub_bp_in( int $cid ): bool {
	$bp = sp_msghub_bp_uid();
	return $bp && sp_msg_is_participant( $cid, $bp );
}

/** Client: push once this request's reply has gone out (never holds up the person who made the change). */
function sp_msghub_push_soon(): void {
	static $queued = false;
	if ( $queued || ! sp_msghub_client_on() ) return;
	$queued = true;
	add_action( 'shutdown', function () {
		// wp_ob_end_flush_all (shutdown, priority 1) has already flushed the buffers; close the connection, then push.
		if ( function_exists( 'fastcgi_finish_request' ) ) { ignore_user_abort( true ); fastcgi_finish_request(); }
		sp_msghub_push();
	}, 999 );
}

/** Client: remember a conversation whose people or seen pointers changed. */
function sp_msghub_mark_dirty( int $cid ): void {
	$d = get_option( 'sp_msghub_dirty', [] );
	if ( ! is_array( $d ) ) $d = [];
	$d[ $cid ] = 1;
	update_option( 'sp_msghub_dirty', $d, false );
	sp_msghub_push_soon();
}

/** Client: queue an edit/delete of a message the hub may already hold. */
function sp_msghub_queue_op( array $op ): void {
	$ops = get_option( 'sp_msghub_ops', [] );
	if ( ! is_array( $ops ) ) $ops = [];
	$ops[] = $op;
	update_option( 'sp_msghub_ops', array_slice( $ops, -500 ), false );
	sp_msghub_push_soon();
}

// Hooks fired by includes-site-pulse-messages.php.
add_action( 'sp_msg_message_added', function ( int $cid ) {
	if ( sp_msghub_client_on() && sp_msghub_bp_in( $cid ) ) sp_msghub_push_soon();
} );
add_action( 'sp_msg_message_edited', function ( int $cid, int $mid, string $body ) {
	if ( sp_msghub_client_on() && sp_msghub_bp_in( $cid ) ) sp_msghub_queue_op( [ 'type' => 'edit', 'conv' => $cid, 'msg' => $mid, 'body' => $body ] );
}, 10, 3 );
add_action( 'sp_msg_message_deleted', function ( int $cid, int $mid ) {
	if ( sp_msghub_client_on() && sp_msghub_bp_in( $cid ) ) sp_msghub_queue_op( [ 'type' => 'delete', 'conv' => $cid, 'msg' => $mid ] );
}, 10, 2 );
add_action( 'sp_msg_conversation_changed', function ( int $cid ) {
	if ( ! sp_msghub_client_on() ) return;
	// battleplanweb's conversations, plus one the hub already holds that battleplanweb just left (so the hub drops it).
	global $wpdb;
	$held = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT hub_synced_id FROM ' . site_pulse_table( 'conversations' ) . ' WHERE id = %d', $cid ) ) > 0;
	if ( $held || sp_msghub_bp_in( $cid ) ) sp_msghub_mark_dirty( $cid );
} );

/**
 * Client: send the hub everything it hasn't got. Loops a few rounds so a first-run backfill of long
 * histories moves along; the hourly cron finishes whatever is left.
 */
function sp_msghub_push( bool $hello = false ): void {
	if ( ! sp_msghub_client_on() ) return;
	$bp = sp_msghub_bp_uid();
	if ( ! $bp || get_transient( 'sp_msghub_lock' ) ) return;
	set_transient( 'sp_msghub_lock', 1, 120 );

	global $wpdb;
	$ct  = site_pulse_table( 'conversations' );
	$cpt = site_pulse_table( 'conversation_participants' );
	$mt  = site_pulse_table( 'messages' );
	$url = sp_msghub_hub_url() . '/?rest_route=/bpmsg/v1/hub';

	for ( $round = 0; $round < 5; $round++ ) {
		$pending = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.id, c.hub_synced_id FROM $ct c
			 JOIN $cpt p ON p.conversation_id = c.id AND p.user_id = %d
			 WHERE EXISTS ( SELECT 1 FROM $mt m WHERE m.conversation_id = c.id AND m.id > c.hub_synced_id )
			 ORDER BY c.updated_at DESC LIMIT 10",
			$bp
		), ARRAY_A ) ?: [];
		$after = [];
		foreach ( $pending as $r ) $after[ (int) $r['id'] ] = (int) $r['hub_synced_id'];

		$dirty = get_option( 'sp_msghub_dirty', [] );
		$dirty = is_array( $dirty ) ? array_slice( array_map( 'intval', array_keys( $dirty ) ), 0, 20 ) : [];
		foreach ( $dirty as $cid ) {
			if ( ! isset( $after[ $cid ] ) ) $after[ $cid ] = PHP_INT_MAX; // meta + people only
		}
		$ops = get_option( 'sp_msghub_ops', [] );
		$ops = is_array( $ops ) ? array_slice( $ops, 0, 100 ) : [];

		if ( ! $after && ! $ops && ! ( $hello && 0 === $round ) ) break;

		$convs = [];
		$sent  = [];
		foreach ( $after as $cid => $from ) {
			$c = sp_msghub_conv_payload( $cid, PHP_INT_MAX === $from ? PHP_INT_MAX : $from );
			if ( ! $c ) continue;
			// battleplanweb left? Send the people only, so the hub drops it; no messages.
			if ( ! sp_msg_is_participant( $cid, $bp ) ) $c['messages'] = [];
			$convs[] = $c;
			if ( $c['messages'] ) $sent[ $cid ] = (int) end( $c['messages'] )['id'];
		}

		$res = sp_msghub_post( $url, [ 'conversations' => $convs, 'ops' => $ops, 'label' => bp_business_name() ], bpgbp_cfg( 'SITE_SECRET' ), bpgbp_cfg( 'SITE_KEY' ) );
		if ( is_wp_error( $res ) ) {
			$code = (int) ( $res->get_error_data()['status'] ?? 0 );
			if ( in_array( $code, [ 401, 403, 404 ], true ) ) update_option( 'sp_msghub_ok', '0', false ); // not accepted → alert locally again
			update_option( 'sp_msghub_last_error', $res->get_error_message(), false );
			break;
		}
		update_option( 'sp_msghub_ok', '1', false );
		update_option( 'sp_msghub_last_push', time(), false );
		delete_option( 'sp_msghub_last_error' );

		foreach ( $sent as $cid => $upto ) sp_msghub_mark_synced( $cid, $upto );
		// Remove only what this round sent; anything queued meanwhile stays for the next one.
		$d_now = get_option( 'sp_msghub_dirty', [] );
		if ( is_array( $d_now ) ) { foreach ( $dirty as $cid ) unset( $d_now[ $cid ] ); update_option( 'sp_msghub_dirty', $d_now, false ); }
		$o_now = get_option( 'sp_msghub_ops', [] );
		if ( is_array( $o_now ) ) update_option( 'sp_msghub_ops', array_slice( $o_now, count( $ops ) ), false );
		if ( $hello ) update_option( 'sp_msghub_hello', time(), false );
	}

	delete_transient( 'sp_msghub_lock' );
}

// Hourly catch-up (and a daily hello so the hub's New Message picker knows this site takes chats).
add_action( 'init', function () {
	if ( ! sp_msghub_client_on() ) return;
	if ( ! wp_next_scheduled( 'sp_msghub_cron' ) ) wp_schedule_event( time() + 300, 'hourly', 'sp_msghub_cron' );
} );
add_action( 'sp_msghub_cron', function () {
	sp_msghub_push( time() - (int) get_option( 'sp_msghub_hello', 0 ) > DAY_IN_SECONDS );
} );
