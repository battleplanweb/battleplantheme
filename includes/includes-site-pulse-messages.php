<?php
/**
 * Site Pulse — Messages (1:1 DMs + group threads).
 *
 * Conversation model: a `conversations` row (is_group, title) has N `conversation_participants`
 * and N `messages`. A 1:1 DM is just a 2-person conversation. Read state is per-participant via
 * `last_read_message_id`. Poll-based delivery (no push). Anyone-to-anyone; anyone can create a
 * group; the group's creator can add/remove members and any member can leave.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ---- Helpers ---------------------------------------------------------------

// Active users the current user can message (everyone except themselves), with name + role·store.
function sp_msg_contacts( int $exclude_user_id ): array {
	global $wpdb;
	$rows = $wpdb->get_results( "SELECT user_id, role_id, location_id FROM " . site_pulse_table( 'user_profiles' ) . " WHERE status = 'active'", ARRAY_A ) ?: [];
	$out  = [];
	$see_super = site_pulse_can_see_superadmin( $exclude_user_id ); // viewer is the one starting the message
	foreach ( $rows as $r ) {
		$uid = (int) $r['user_id'];
		if ( $uid === $exclude_user_id ) continue;
		$u = get_userdata( $uid );
		if ( ! $u ) continue;
		if ( ! $see_super && $u->user_login === 'battleplanweb' ) continue; // protected superadmin

		$role = site_pulse_get_role( (int) $r['role_id'] );
		$loc  = (int) $r['location_id'] ? site_pulse_get_location( (int) $r['location_id'] ) : null;
		$meta = trim( ( $role ? $role['label'] : '' ) . ( $loc ? ' · ' . $loc['name'] : '' ) );
		$out[] = [ 'id' => $uid, 'name' => site_pulse_display_name( $u ), 'meta' => $meta, 'photo' => function_exists( 'site_pulse_user_photo' ) ? site_pulse_user_photo( $uid ) : '' ];
	}
	usort( $out, fn( $a, $b ) => strcmp( $a['name'], $b['name'] ) );
	return $out;
}

function sp_msg_user( int $uid ): array {
	// Negative ids are people on another site, mirrored into the hub's inbox (includes-site-pulse-messages-hub.php).
	if ( $uid < 0 ) {
		$r = function_exists( 'sp_msghub_person_row' ) ? sp_msghub_person_row( $uid ) : null;
		return [ 'id' => $uid, 'name' => $r ? (string) $r['name'] : 'Unknown user', 'photo' => $r ? (string) $r['photo'] : '' ];
	}
	$u = get_userdata( $uid );
	return [
		'id'    => $uid,
		'name'  => $u ? site_pulse_display_name( $u ) : 'Unknown user',
		'photo' => function_exists( 'site_pulse_user_photo' ) ? site_pulse_user_photo( $uid ) : '',
	];
}

// Participant user IDs of a conversation.
function sp_msg_participant_ids( int $conv_id ): array {
	global $wpdb;
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT user_id FROM " . site_pulse_table( 'conversation_participants' ) . " WHERE conversation_id = %d",
		$conv_id
	) ) ?: [] );
}

function sp_msg_is_participant( int $conv_id, int $user_id ): bool {
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table( 'conversation_participants' ) . " WHERE conversation_id = %d AND user_id = %d",
		$conv_id, $user_id
	) );
}

function sp_msg_add_participant( int $conv_id, int $user_id, int $last_read = 0 ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare(
		"INSERT IGNORE INTO " . site_pulse_table( 'conversation_participants' ) . "
		 (conversation_id, user_id, last_read_message_id, joined_at) VALUES (%d, %d, %d, %s)",
		$conv_id, $user_id, $last_read, current_time( 'mysql' )
	) );
}

// The latest message id in a conversation (for read pointers).
function sp_msg_max_message_id( int $conv_id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT MAX(id) FROM " . site_pulse_table( 'messages' ) . " WHERE conversation_id = %d", $conv_id
	) );
}

// Find (or create) the 1:1 conversation between two users.
function sp_msg_find_or_create_dm( int $a, int $b ): int {
	global $wpdb;
	$cp = site_pulse_table( 'conversation_participants' );
	$c  = site_pulse_table( 'conversations' );
	$id = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT c.id FROM $c c
		 JOIN $cp p1 ON p1.conversation_id = c.id AND p1.user_id = %d
		 JOIN $cp p2 ON p2.conversation_id = c.id AND p2.user_id = %d
		 WHERE c.is_group = 0 LIMIT 1",
		$a, $b
	) );
	if ( $id ) return $id;

	$now = current_time( 'mysql' );
	$wpdb->insert( $c, [ 'is_group' => 0, 'title' => null, 'created_by' => $a, 'created_at' => $now, 'updated_at' => $now ] );
	$id = (int) $wpdb->insert_id;
	sp_msg_add_participant( $id, $a );
	sp_msg_add_participant( $id, $b );
	return $id;
}

// The display title + participant list for a conversation, from a viewer's perspective.
function sp_msg_conversation_meta( int $conv_id, int $viewer ): array {
	global $wpdb;
	$conv = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'conversations' ) . " WHERE id = %d", $conv_id ), ARRAY_A );
	$pids = sp_msg_participant_ids( $conv_id );
	$people = array_map( 'sp_msg_user', $pids );

	$avatar = '';
	$members = [];
	if ( $conv && (int) $conv['is_group'] ) {
		$title = $conv['title'] !== null && $conv['title'] !== ''
			? $conv['title']
			: implode( ', ', array_map( fn( $p ) => $p['name'], array_filter( $people, fn( $p ) => $p['id'] !== $viewer ) ) );
		$members = sp_msg_group_members_ordered( $conv_id, $viewer ); // for the stacked group avatar
	} else {
		$other = array_values( array_filter( $people, fn( $p ) => $p['id'] !== $viewer ) );
		$title  = $other ? $other[0]['name'] : 'Conversation';
		$avatar = $other ? (string) ( $other[0]['photo'] ?? '' ) : ''; // the DM partner's directory photo
	}
	// A conversation mirrored from another site (hub only) says which site it's on.
	$site = $conv && ! empty( $conv['remote_site'] ) && function_exists( 'sp_msghub_site_label' ) ? sp_msghub_site_label( (string) $conv['remote_site'] ) : '';
	if ( '' !== $site ) $title .= ' · ' . $site;
	return [
		'site'         => $site,
		'id'           => $conv_id,
		'is_group'     => $conv ? (int) $conv['is_group'] : 0,
		'created_by'   => $conv ? (int) $conv['created_by'] : 0,
		'title'        => $title,
		'avatar'       => $avatar,
		'members'      => $members,
		'participants' => $people,
	];
}

// A group's members (excluding the viewer) as [ {name, photo} ], ordered by who commented most
// recently first — so the stacked group avatar shows the latest contributor on top.
function sp_msg_group_members_ordered( int $conv_id, int $viewer ): array {
	global $wpdb;
	$m  = site_pulse_table( 'messages' );
	$cp = site_pulse_table( 'conversation_participants' );
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT p.user_id, ( SELECT MAX(id) FROM $m WHERE conversation_id = %d AND sender_id = p.user_id ) AS last_mid
		 FROM $cp p WHERE p.conversation_id = %d",
		$conv_id, $conv_id
	), ARRAY_A ) ?: [];
	usort( $rows, fn( $a, $b ) => ( (int) $b['last_mid'] ) <=> ( (int) $a['last_mid'] ) ); // most recent first
	$out = [];
	foreach ( $rows as $r ) {
		$uid = (int) $r['user_id'];
		if ( $uid === $viewer ) continue;
		$u = sp_msg_user( $uid );
		$out[] = [ 'name' => $u['name'], 'photo' => $u['photo'] ];
	}
	return $out;
}

// One-time migration: fold legacy 1:1 messages (conversation_id = 0) into conversations.
function sp_msg_migrate_to_conversations(): void {
	global $wpdb;
	$mtable = site_pulse_table( 'messages' );
	$pairs  = $wpdb->get_results( "SELECT DISTINCT sender_id, recipient_id FROM $mtable WHERE conversation_id = 0", ARRAY_A ) ?: [];
	$done   = [];
	foreach ( $pairs as $p ) {
		$a = (int) $p['sender_id'];
		$b = (int) $p['recipient_id'];
		if ( ! $a || ! $b ) continue;
		$key = min( $a, $b ) . '-' . max( $a, $b );
		if ( isset( $done[ $key ] ) ) continue;
		$done[ $key ] = true;

		$conv_id = sp_msg_find_or_create_dm( $a, $b );
		$wpdb->query( $wpdb->prepare(
			"UPDATE $mtable SET conversation_id = %d
			 WHERE conversation_id = 0 AND ( (sender_id=%d AND recipient_id=%d) OR (sender_id=%d AND recipient_id=%d) )",
			$conv_id, $a, $b, $b, $a
		) );
		// updated_at = last message; mark everyone read up to the latest (one-time reset).
		$last = sp_msg_max_message_id( $conv_id );
		$lastat = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(created_at) FROM $mtable WHERE conversation_id = %d", $conv_id ) );
		if ( $lastat ) $wpdb->update( site_pulse_table( 'conversations' ), [ 'updated_at' => $lastat ], [ 'id' => $conv_id ] );
		$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'last_read_message_id' => $last ], [ 'conversation_id' => $conv_id ] );
	}
}

// ---- AJAX ------------------------------------------------------------------

add_action( 'wp_ajax_site_pulse_messages_contacts', 'site_pulse_ajax_messages_contacts' );
function site_pulse_ajax_messages_contacts(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me = site_pulse_effective_user_id();
	if ( ! $me ) wp_send_json_error( [ 'message' => 'Not signed in.' ] );
	// At the hub, battleplanweb can also pick another site and message its people.
	$hub  = function_exists( 'sp_msghub_hub_user_ok' ) && sp_msghub_hub_user_ok();
	$site = $hub ? sanitize_title( (string) ( $_POST['site'] ?? '' ) ) : '';
	$out  = [ 'sites' => $hub ? sp_msghub_sites_list() : [], 'site' => $site ];
	if ( '' !== $site ) {
		$remote = sp_msghub_remote_contacts( $site );
		if ( is_wp_error( $remote ) ) wp_send_json_success( $out + [ 'contacts' => [], 'error' => $remote->get_error_message() ] );
		wp_send_json_success( $out + [ 'contacts' => $remote ] );
	}
	wp_send_json_success( $out + [ 'contacts' => sp_msg_contacts( $me ) ] );
}

// The viewer's conversations: title, last preview, unread count — most-recent first.
add_action( 'wp_ajax_site_pulse_messages_conversations', 'site_pulse_ajax_messages_conversations' );
function site_pulse_ajax_messages_conversations(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me = site_pulse_effective_user_id();
	if ( ! $me ) wp_send_json_error( [ 'message' => 'Not signed in.' ] );

	global $wpdb;
	$c  = site_pulse_table( 'conversations' );
	$cp = site_pulse_table( 'conversation_participants' );
	$m  = site_pulse_table( 'messages' );

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT c.id, c.is_group, c.title, c.updated_at, p.last_read_message_id,
		        (SELECT MAX(id) FROM $m WHERE conversation_id = c.id) AS last_msg_id
		 FROM $c c JOIN $cp p ON p.conversation_id = c.id AND p.user_id = %d
		 WHERE p.hidden_at IS NULL OR c.updated_at > p.hidden_at
		 ORDER BY last_msg_id DESC, c.updated_at DESC LIMIT 200",
		$me
	), ARRAY_A ) ?: [];

	$out = [];
	foreach ( $rows as $r ) {
		$cid  = (int) $r['id'];
		$meta = sp_msg_conversation_meta( $cid, $me );
		$last = $wpdb->get_row( $wpdb->prepare(
			"SELECT sender_id, body FROM $m WHERE conversation_id = %d ORDER BY id DESC LIMIT 1", $cid
		), ARRAY_A );
		$unread = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $m WHERE conversation_id = %d AND id > %d AND sender_id != %d",
			$cid, (int) $r['last_read_message_id'], $me
		) );
		$out[] = [
			'id'        => $cid,
			'is_group'  => $meta['is_group'],
			'name'      => $meta['title'],
			'avatar'    => $meta['avatar'] ?? '',
			'members'   => $meta['members'] ?? [],
			'last'      => $last ? $last['body'] : '',
			'last_mine' => $last ? ( (int) $last['sender_id'] === $me ) : false,
			'unread'    => $unread,
		];
	}
	wp_send_json_success( [ 'conversations' => $out ] );
}

// A conversation's messages (ascending) + header meta. Marks it read for the viewer.
add_action( 'wp_ajax_site_pulse_messages_thread', 'site_pulse_ajax_messages_thread' );
// Short preview text of a message (for reply quotes): its body, or a label for an attachment-only one.
function sp_msg_reply_snippet( array $r ): string {
	$body = trim( (string) ( $r['body'] ?? '' ) );
	if ( $body !== '' ) return mb_strimwidth( $body, 0, 90, '…' );
	if ( ! empty( $r['attach_mime'] ) && strpos( (string) $r['attach_mime'], 'image/' ) === 0 ) return 'Photo';
	if ( ! empty( $r['attach_url'] ) ) return (string) ( $r['attach_name'] ?: 'Attachment' );
	return '';
}

// Build the {sender, snippet} quote for a message that replies to another. $by_id = id→row map from
// the thread fetch; falls back to a direct lookup if the replied-to message isn't in that window.
function sp_msg_reply_preview( int $reply_to_id, array $by_id = [] ): ?array {
	if ( ! $reply_to_id ) return null;
	$r = $by_id[ $reply_to_id ] ?? null;
	if ( ! $r ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare(
			"SELECT sender_id, body, attach_url, attach_name, attach_mime FROM " . site_pulse_table( 'messages' ) . " WHERE id = %d",
			$reply_to_id
		), ARRAY_A );
	}
	if ( ! $r ) return null;
	return [
		'sender'  => sp_msg_user( (int) $r['sender_id'] )['name'],
		'snippet' => sp_msg_reply_snippet( $r ),
	];
}

function site_pulse_ajax_messages_thread(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me  = site_pulse_effective_user_id();
	$cid = (int) ( $_POST['conversation_id'] ?? 0 );
	if ( ! $me || ! $cid || ! sp_msg_is_participant( $cid, $me ) ) wp_send_json_error( [ 'message' => 'Conversation not found.' ] );

	global $wpdb;
	$m = site_pulse_table( 'messages' );

	// Windowed load. The thread opens on the newest page; each "Load earlier messages" tap re-asks for a
	// larger window, and the client keeps sending that grown limit (including on the 10s poll) so the
	// older messages it already pulled in stay on screen. The window is always taken newest-first and
	// flipped back to chronological — an ascending LIMIT froze any conversation past the cap on its
	// OLDEST page, so everything sent after that silently vanished on the next load.
	$per   = sp_msg_page_size();
	$limit = (int) ( $_POST['limit'] ?? 0 );
	$limit = $limit > 0 ? min( 5000, max( $per, $limit ) ) : $per;

	$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $m WHERE conversation_id = %d", $cid ) );

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM (
			SELECT id, sender_id, body, edited, attach_url, attach_name, attach_mime, action_created, reply_to_id, created_at
			FROM $m WHERE conversation_id = %d ORDER BY created_at DESC, id DESC LIMIT %d
		) t ORDER BY t.created_at ASC, t.id ASC",
		$cid, $limit
	), ARRAY_A ) ?: [];

	// Map id → row so a message that replies to another can show a quoted preview of it.
	$by_id = [];
	foreach ( $rows as $r ) $by_id[ (int) $r['id'] ] = $r;

	$messages = array_map( fn( $r ) => [
		'id'          => (int) $r['id'],
		'mine'        => (int) $r['sender_id'] === $me,
		'sender'      => sp_msg_user( (int) $r['sender_id'] )['name'],
		'body'        => $r['body'],
		'edited'      => (int) $r['edited'],
		'attach_url'  => $r['attach_url'],
		'attach_name' => $r['attach_name'],
		'attach_mime' => $r['attach_mime'],
		'has_task'    => (int) $r['action_created'] === 1, // an action item was already made from this message
		'reply'       => sp_msg_reply_preview( (int) $r['reply_to_id'], $by_id ),
		'at'          => $r['created_at'],
	], $rows );

	// Where this user had previously read up to — captured BEFORE we mark the thread read below, so the
	// client can open the conversation scrolled to the first unread message.
	$prev_last_read = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT last_read_message_id FROM " . site_pulse_table( 'conversation_participants' ) . " WHERE conversation_id = %d AND user_id = %d",
		$cid, $me
	) );

	// Mark read up to the latest message + clear this conversation's bell notification — but NOT while
	// a god is impersonating: viewing as someone must not consume their unread state. The god is just
	// looking; only the real person opening it should mark it read.
	if ( ! site_pulse_is_impersonating() ) {
		$last = sp_msg_max_message_id( $cid );
		$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'last_read_message_id' => $last ], [ 'conversation_id' => $cid, 'user_id' => $me ] );
		$wpdb->query( $wpdb->prepare(
			"UPDATE " . site_pulse_table( 'notifications' ) . " SET is_read = 1
			 WHERE user_id = %d AND type = 'message' AND related_type = 'conversation' AND related_id = %d AND is_read = 0",
			$me, $cid
		) );
	}

	// Other participants' "seen" pointers, so the viewer can show read receipts on their own messages.
	$seen  = [];
	$prows = $wpdb->get_results( $wpdb->prepare(
		"SELECT user_id, seen_message_id, seen_at FROM " . site_pulse_table( 'conversation_participants' ) . "
		 WHERE conversation_id = %d AND user_id != %d", $cid, $me
	), ARRAY_A ) ?: [];
	foreach ( $prows as $p ) {
		$seen[] = [
			'user_id'         => (int) $p['user_id'],
			'name'            => sp_msg_user( (int) $p['user_id'] )['name'],
			'seen_message_id' => (int) $p['seen_message_id'],
			'seen_at'         => $p['seen_at'],
		];
	}

	$meta = sp_msg_conversation_meta( $cid, $me );
	wp_send_json_success( [
		'conversation' => $meta,
		'messages'     => $messages,
		'seen'         => $seen,
		'me'           => $me,
		'last_read_id' => $prev_last_read,
		'per_page'     => $per,                        // how much further back each "load earlier" step goes
		'total'        => $total,
		'has_more'     => $total > count( $messages ), // older messages exist beyond the loaded window
	] );
}

// How many messages a thread loads at a time — the initial open, and each "Load earlier messages" step.
function sp_msg_page_size(): int {
	return max( 20, (int) apply_filters( 'site_pulse_messages_page_size', 100 ) );
}

// Search the WHOLE conversation, not just the window the reader has open. Each hit carries its "depth" —
// how many messages sit at or after it, newest-first — because the thread window is literally "the newest
// N", so a hit is revealed by asking for a window at least `depth` big. That's what lets the find bar
// jump into history the reader never paged in.
add_action( 'wp_ajax_site_pulse_messages_search', 'site_pulse_ajax_messages_search' );
function site_pulse_ajax_messages_search(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me  = site_pulse_effective_user_id();
	$cid = (int) ( $_POST['conversation_id'] ?? 0 );
	$q   = trim( (string) wp_unslash( $_POST['q'] ?? '' ) );
	if ( ! $me || ! $cid || ! sp_msg_is_participant( $cid, $me ) ) wp_send_json_error( [ 'message' => 'Conversation not found.' ] );
	if ( mb_strlen( $q ) < 2 ) wp_send_json_success( [ 'query' => $q, 'hits' => [], 'capped' => false ] );

	global $wpdb;
	$m    = site_pulse_table( 'messages' );
	$like = '%' . $wpdb->esc_like( $q ) . '%';
	$max  = 300; // plenty to page through; keeps the payload bounded on a "search for e" style query

	// Body OR attachment filename, so "invoice.pdf" finds the file someone sent. LIKE is case-insensitive
	// under the table's _ci collation, matching how the client highlights.
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT id FROM $m
		 WHERE conversation_id = %d AND ( body LIKE %s OR attach_name LIKE %s )
		 ORDER BY created_at ASC, id ASC LIMIT %d",
		$cid, $like, $like, $max + 1
	), ARRAY_A ) ?: [];

	$capped = count( $rows ) > $max;
	if ( $capped ) array_pop( $rows );
	if ( ! $rows ) wp_send_json_success( [ 'query' => $q, 'hits' => [], 'capped' => false ] );

	// Depth map: one id-only pass in the thread's own order, so depth costs a single query rather than a
	// COUNT per hit. (Window functions would do this in SQL, but not on every MySQL the fleet runs.)
	$order = $wpdb->get_col( $wpdb->prepare(
		"SELECT id FROM $m WHERE conversation_id = %d ORDER BY created_at DESC, id DESC", $cid
	) ) ?: [];
	$depth = [];
	foreach ( $order as $i => $id ) $depth[ (int) $id ] = $i + 1;

	$hits = [];
	foreach ( $rows as $r ) {
		$id = (int) $r['id'];
		$hits[] = [ 'id' => $id, 'depth' => $depth[ $id ] ?? 1 ];
	}

	wp_send_json_success( [ 'query' => $q, 'hits' => $hits, 'capped' => $capped ] );
}

// Mark the conversation "seen" for the current user up to its latest message. Called by the client
// only after the thread has been displayed for 3+ seconds (genuine read receipt, not just opened).
add_action( 'wp_ajax_site_pulse_messages_seen', 'site_pulse_ajax_messages_seen' );
function site_pulse_ajax_messages_seen(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me  = site_pulse_effective_user_id();
	$cid = (int) ( $_POST['conversation_id'] ?? 0 );
	if ( ! $me || ! $cid || ! sp_msg_is_participant( $cid, $me ) ) wp_send_json_error( [ 'message' => 'Conversation not found.' ] );

	// Don't record "seen" while a god is impersonating — only the real person actually viewing the
	// message should mark it seen for themselves.
	if ( site_pulse_is_impersonating() ) { wp_send_json_success(); return; }

	$last = sp_msg_max_message_id( $cid );
	global $wpdb;
	$wpdb->update(
		site_pulse_table( 'conversation_participants' ),
		[ 'seen_message_id' => $last, 'seen_at' => current_time( 'mysql' ) ],
		[ 'conversation_id' => $cid, 'user_id' => $me ]
	);
	do_action( 'sp_msg_conversation_changed', $cid ); // a client site tells the hub; the hub tells the client (below)
	if ( function_exists( 'sp_msghub_remote_of' ) && sp_msghub_remote_of( $cid ) ) {
		site_pulse_reply_then( [], fn() => sp_msghub_forward_seen( $cid ) );
	}
	wp_send_json_success();
}

// Start (or reuse) a 1:1 DM with one user → returns the conversation id.
add_action( 'wp_ajax_site_pulse_messages_start_dm', 'site_pulse_ajax_messages_start_dm' );
function site_pulse_ajax_messages_start_dm(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me    = site_pulse_effective_user_id();
	$other = (int) ( $_POST['user_id'] ?? 0 );
	$site  = sanitize_title( (string) ( $_POST['site'] ?? '' ) );
	if ( '' !== $site ) { // someone on another site (hub only)
		if ( ! function_exists( 'sp_msghub_hub_user_ok' ) || ! sp_msghub_hub_user_ok() ) wp_send_json_error( [ 'message' => 'Not allowed.' ] );
		$cid = sp_msghub_remote_start( $site, [ $other ] );
		if ( is_wp_error( $cid ) ) wp_send_json_error( [ 'message' => $cid->get_error_message() ] );
		wp_send_json_success( [ 'conversation_id' => $cid ] );
	}
	if ( ! $me || ! $other || $other === $me ) wp_send_json_error( [ 'message' => 'Invalid recipient.' ] );
	if ( ! site_pulse_get_user_profile( $other ) ) wp_send_json_error( [ 'message' => 'That user can’t receive messages.' ] );
	$cid = sp_msg_find_or_create_dm( $me, $other );
	// Reopening a DM the user previously deleted un-hides it for them.
	global $wpdb;
	$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'hidden_at' => null ], [ 'conversation_id' => $cid, 'user_id' => $me ] );
	wp_send_json_success( [ 'conversation_id' => $cid ] );
}

// Create a group thread with a title + members (creator included) → returns the conversation id.
add_action( 'wp_ajax_site_pulse_messages_create_group', 'site_pulse_ajax_messages_create_group' );
function site_pulse_ajax_messages_create_group(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me     = site_pulse_effective_user_id();
	$title  = trim( (string) wp_unslash( $_POST['title'] ?? '' ) );
	$ids    = json_decode( (string) wp_unslash( $_POST['user_ids'] ?? '[]' ), true );
	$ids    = is_array( $ids ) ? array_unique( array_map( 'intval', $ids ) ) : [];
	$site   = sanitize_title( (string) ( $_POST['site'] ?? '' ) );
	if ( '' !== $site ) { // a group on another site (hub only)
		if ( ! function_exists( 'sp_msghub_hub_user_ok' ) || ! sp_msghub_hub_user_ok() ) wp_send_json_error( [ 'message' => 'Not allowed.' ] );
		$cid = sp_msghub_remote_start( $site, $ids, $title, true );
		if ( is_wp_error( $cid ) ) wp_send_json_error( [ 'message' => $cid->get_error_message() ] );
		wp_send_json_success( [ 'conversation_id' => $cid ] );
	}
	$ids    = array_values( array_filter( $ids, fn( $id ) => $id && $id !== $me && site_pulse_get_user_profile( $id ) ) );
	if ( ! $me )            wp_send_json_error( [ 'message' => 'Not signed in.' ] );
	if ( count( $ids ) < 2 ) wp_send_json_error( [ 'message' => 'Pick at least two people for a group.' ] );

	global $wpdb;
	$now = current_time( 'mysql' );
	$wpdb->insert( site_pulse_table( 'conversations' ), [
		'is_group'   => 1,
		'title'      => $title !== '' ? sanitize_text_field( $title ) : null,
		'created_by' => $me,
		'created_at' => $now,
		'updated_at' => $now,
	] );
	$cid = (int) $wpdb->insert_id;
	sp_msg_add_participant( $cid, $me );
	foreach ( $ids as $id ) sp_msg_add_participant( $cid, $id );
	do_action( 'sp_msg_conversation_changed', $cid );

	wp_send_json_success( [ 'conversation_id' => $cid ] );
}

// Add a member (group creator only). New member sees history but starts with a clean unread count.
add_action( 'wp_ajax_site_pulse_messages_add_member', 'site_pulse_ajax_messages_add_member' );
function site_pulse_ajax_messages_add_member(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me  = site_pulse_effective_user_id();
	$cid = (int) ( $_POST['conversation_id'] ?? 0 );
	$uid = (int) ( $_POST['user_id'] ?? 0 );
	$conv = sp_msg_require_group_creator( $me, $cid );
	if ( ! $uid || ! site_pulse_get_user_profile( $uid ) ) wp_send_json_error( [ 'message' => 'Invalid user.' ] );
	sp_msg_add_participant( $cid, $uid, sp_msg_max_message_id( $cid ) );
	do_action( 'sp_msg_conversation_changed', $cid );
	wp_send_json_success( [ 'conversation' => sp_msg_conversation_meta( $cid, $me ) ] );
}

// Remove a member (group creator only; can't remove the creator).
add_action( 'wp_ajax_site_pulse_messages_remove_member', 'site_pulse_ajax_messages_remove_member' );
function site_pulse_ajax_messages_remove_member(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me  = site_pulse_effective_user_id();
	$cid = (int) ( $_POST['conversation_id'] ?? 0 );
	$uid = (int) ( $_POST['user_id'] ?? 0 );
	$conv = sp_msg_require_group_creator( $me, $cid );
	if ( $uid === (int) $conv['created_by'] ) wp_send_json_error( [ 'message' => 'The creator can’t be removed.' ] );
	global $wpdb;
	$wpdb->delete( site_pulse_table( 'conversation_participants' ), [ 'conversation_id' => $cid, 'user_id' => $uid ] );
	do_action( 'sp_msg_conversation_changed', $cid );
	wp_send_json_success( [ 'conversation' => sp_msg_conversation_meta( $cid, $me ) ] );
}

// Leave a group (any member).
add_action( 'wp_ajax_site_pulse_messages_leave', 'site_pulse_ajax_messages_leave' );
function site_pulse_ajax_messages_leave(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me  = site_pulse_effective_user_id();
	$cid = (int) ( $_POST['conversation_id'] ?? 0 );
	if ( ! $me || ! $cid || ! sp_msg_is_participant( $cid, $me ) ) wp_send_json_error( [ 'message' => 'Not a member.' ] );
	if ( function_exists( 'sp_msghub_remote_of' ) && sp_msghub_remote_of( $cid ) ) wp_send_json_error( [ 'message' => 'This group lives on another site. Leave it there, or delete the conversation here to hide it.' ] );
	global $wpdb;
	$wpdb->delete( site_pulse_table( 'conversation_participants' ), [ 'conversation_id' => $cid, 'user_id' => $me ] );
	do_action( 'sp_msg_conversation_changed', $cid );
	wp_send_json_success( [ 'left' => true ] );
}

// Delete a thread FOR THIS USER only — hides it from their list without affecting anyone else. It comes
// back (unread) if a new message arrives, since the list shows threads whose updated_at beats hidden_at.
add_action( 'wp_ajax_site_pulse_messages_delete_thread', 'site_pulse_ajax_messages_delete_thread' );
function site_pulse_ajax_messages_delete_thread(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me  = site_pulse_effective_user_id();
	$cid = (int) ( $_POST['conversation_id'] ?? 0 );
	if ( ! $me || ! $cid || ! sp_msg_is_participant( $cid, $me ) ) wp_send_json_error( [ 'message' => 'Conversation not found.' ] );
	global $wpdb;
	$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'hidden_at' => current_time( 'mysql' ) ], [ 'conversation_id' => $cid, 'user_id' => $me ] );
	wp_send_json_success( [ 'deleted' => true ] );
}

// Shared guard: returns the conversation row if it's a group and $me created it, else errors out.
function sp_msg_require_group_creator( int $me, int $cid ): array {
	global $wpdb;
	$conv = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'conversations' ) . " WHERE id = %d", $cid ), ARRAY_A );
	if ( ! $conv || ! (int) $conv['is_group'] )       wp_send_json_error( [ 'message' => 'Not a group.' ] );
	if ( ! empty( $conv['remote_site'] ) )             wp_send_json_error( [ 'message' => 'This group lives on another site. Manage its members there.' ] );
	if ( (int) $conv['created_by'] !== $me )          wp_send_json_error( [ 'message' => 'Only the group creator can manage members.' ] );
	return $conv;
}

// Send a message to a conversation.
add_action( 'wp_ajax_site_pulse_messages_send', 'site_pulse_ajax_messages_send' );
function site_pulse_ajax_messages_send(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me   = site_pulse_effective_user_id();
	$cid  = (int) ( $_POST['conversation_id'] ?? 0 );
	$body = trim( (string) wp_unslash( $_POST['body'] ?? '' ) );

	if ( ! $me || ! $cid || ! sp_msg_is_participant( $cid, $me ) ) wp_send_json_error( [ 'message' => 'Conversation not found.' ] );
	if ( $body === '' ) wp_send_json_error( [ 'message' => 'Message is empty.' ] );

	$body = sanitize_textarea_field( $body );
	global $wpdb;
	$reply_to = sp_msg_valid_reply_to( (int) ( $_POST['reply_to_id'] ?? 0 ), $cid );
	// A conversation mirrored from another site: that site saves it first, or nothing is saved.
	$remote_id = function_exists( 'sp_msghub_forward_message' ) ? sp_msghub_forward_message( $cid, $body, $reply_to ) : null;
	if ( is_wp_error( $remote_id ) ) wp_send_json_error( [ 'message' => $remote_id->get_error_message() ] );
	$now = current_time( 'mysql' );
	$msg_id = sp_msg_insert( [
		'conversation_id' => $cid,
		'sender_id'       => $me,
		'recipient_id'    => 0,
		'body'            => $body,
		'is_read'         => 0,
		'reply_to_id'     => $reply_to,
		'created_at'      => $now,
		'remote_id'       => $remote_id,
	] );

	$wpdb->update( site_pulse_table( 'conversations' ), [ 'updated_at' => $now ], [ 'id' => $cid ] );
	// Sender has implicitly read their own message.
	$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'last_read_message_id' => $msg_id ], [ 'conversation_id' => $cid, 'user_id' => $me ] );

	sp_msg_notify_participants( $cid, $me, $body );
	do_action( 'sp_msg_message_added', $cid, $msg_id );

	wp_send_json_success( [ 'message' => [
		'id'          => $msg_id,
		'mine'        => true,
		'sender'      => sp_msg_user( $me )['name'],
		'body'        => $body,
		'edited'      => 0,
		'attach_url'  => null,
		'attach_name' => null,
		'attach_mime' => null,
		'reply'       => sp_msg_reply_preview( $reply_to ),
		'at'          => $now,
	] ] );
}

// Validate a reply target: must be a message in the same conversation, else 0.
function sp_msg_valid_reply_to( int $reply_to_id, int $cid ): int {
	if ( ! $reply_to_id ) return 0;
	global $wpdb;
	$ok = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table( 'messages' ) . " WHERE id = %d AND conversation_id = %d",
		$reply_to_id, $cid
	) );
	return $ok ? $reply_to_id : 0;
}

// Insert a message row and return its id. A copy of another site's message (remote_id set) can lose a
// race with the same message arriving by that site's own push; the unique (conversation, remote_id) key
// refuses the second insert, so hand back the row that won.
function sp_msg_insert( array $row ): int {
	global $wpdb;
	$t = site_pulse_table( 'messages' );
	if ( empty( $row['remote_id'] ) ) unset( $row['remote_id'] );
	$wpdb->insert( $t, $row );
	$id = (int) $wpdb->insert_id;
	if ( ! $id && ! empty( $row['remote_id'] ) ) {
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE conversation_id = %d AND remote_id = %d", $row['conversation_id'], $row['remote_id'] ) );
	}
	return $id;
}

// Upload a file and post it as a message (optionally with a caption from the composer). Multipart;
// validated server-side (extension allow/block + size + real MIME sniff). Stored under a randomized
// name in uploads/site-pulse-msg/Y/m so URLs aren't guessable.
add_action( 'wp_ajax_site_pulse_messages_upload_send', 'site_pulse_ajax_messages_upload_send' );
function site_pulse_ajax_messages_upload_send(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me   = site_pulse_effective_user_id();
	$cid  = (int) ( $_POST['conversation_id'] ?? 0 );
	$body = trim( (string) wp_unslash( $_POST['body'] ?? '' ) );
	if ( ! $me || ! $cid || ! sp_msg_is_participant( $cid, $me ) ) wp_send_json_error( [ 'message' => 'Conversation not found.' ] );
	if ( empty( $_FILES['file'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ?? '' ) ) wp_send_json_error( [ 'message' => 'No file received.' ] );

	$file = $_FILES['file'];
	$max  = 15 * 1024 * 1024; // 15 MB
	if ( (int) $file['size'] > $max ) wp_send_json_error( [ 'message' => 'File is too large (max 15 MB).' ] );

	$name = $file['name'];
	$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
	$blocked = [ 'php','phtml','phar','php3','php4','php5','pl','py','sh','cgi','exe','bat','cmd','com','msi','js','mjs','html','htm','svg','htaccess' ];
	$allowed = [ 'jpg','jpeg','png','gif','webp','heic','heif','bmp','tif','tiff','pdf','doc','docx','xls','xlsx','ppt','pptx','txt','csv','rtf','zip' ];
	if ( in_array( $ext, $blocked, true ) || ! in_array( $ext, $allowed, true ) ) {
		wp_send_json_error( [ 'message' => 'That file type isn’t allowed.' ] );
	}
	// Real-content type check (not the client-claimed type).
	$check = wp_check_filetype_and_ext( $file['tmp_name'], $name );
	if ( empty( $check['ext'] ) || empty( $check['type'] ) ) wp_send_json_error( [ 'message' => 'That file type isn’t allowed.' ] );

	// Route into a dedicated subfolder with a randomized basename.
	$subdir = 'site-pulse-msg';
	$redir  = function ( $dirs ) use ( $subdir ) {
		$dirs['subdir'] = '/' . $subdir . $dirs['subdir'];
		$dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];
		return $dirs;
	};
	add_filter( 'upload_dir', $redir );
	$file['name'] = 'spmsg-' . wp_generate_password( 16, false, false ) . '.' . $check['ext'];
	$moved = wp_handle_upload( $file, [ 'test_form' => false ] );
	remove_filter( 'upload_dir', $redir );

	if ( empty( $moved['url'] ) || ! empty( $moved['error'] ) ) {
		wp_send_json_error( [ 'message' => $moved['error'] ?? 'Upload failed.' ] );
	}

	// Bake in EXIF orientation so phone photos (iPhone especially) never show up sideways — the fix is
	// applied to the stored pixels, so it's reliable across every make/browser. Imagick-only; no-op
	// otherwise (browsers then fall back to honoring the orientation flag themselves).
	if ( ! empty( $moved['file'] ) && ! empty( $moved['type'] ) && strpos( (string) $moved['type'], 'image/' ) === 0 && function_exists( 'bp_bake_image_orientation' ) ) {
		bp_bake_image_orientation( $moved['file'] );
	}

	if ( $body !== '' ) $body = sanitize_textarea_field( $body );

	global $wpdb;
	$reply_to = sp_msg_valid_reply_to( (int) ( $_POST['reply_to_id'] ?? 0 ), $cid );
	// Another site's conversation: the file stays here and that site links to it. If it won't take the
	// message, drop the file too.
	$remote_id = function_exists( 'sp_msghub_forward_message' )
		? sp_msghub_forward_message( $cid, $body, $reply_to, [ 'url' => $moved['url'], 'name' => $name, 'mime' => $moved['type'] ] )
		: null;
	if ( is_wp_error( $remote_id ) ) {
		if ( ! empty( $moved['file'] ) ) wp_delete_file( $moved['file'] );
		wp_send_json_error( [ 'message' => $remote_id->get_error_message() ] );
	}
	$now = current_time( 'mysql' );
	$msg_id = sp_msg_insert( [
		'conversation_id' => $cid,
		'sender_id'       => $me,
		'recipient_id'    => 0,
		'body'            => $body,
		'is_read'         => 0,
		'attach_url'      => esc_url_raw( $moved['url'] ),
		'attach_name'     => sanitize_text_field( $name ),
		'attach_mime'     => sanitize_text_field( $moved['type'] ),
		'reply_to_id'     => $reply_to,
		'created_at'      => $now,
		'remote_id'       => $remote_id,
	] );

	$wpdb->update( site_pulse_table( 'conversations' ), [ 'updated_at' => $now ], [ 'id' => $cid ] );
	$wpdb->update( site_pulse_table( 'conversation_participants' ), [ 'last_read_message_id' => $msg_id ], [ 'conversation_id' => $cid, 'user_id' => $me ] );
	sp_msg_notify_participants( $cid, $me, $body !== '' ? $body : ( '📎 ' . $name ) );
	do_action( 'sp_msg_message_added', $cid, $msg_id );

	wp_send_json_success( [ 'message' => [
		'id'          => $msg_id,
		'mine'        => true,
		'sender'      => sp_msg_user( $me )['name'],
		'body'        => $body,
		'edited'      => 0,
		'attach_url'  => $moved['url'],
		'attach_name' => $name,
		'attach_mime' => $moved['type'],
		'reply'       => sp_msg_reply_preview( $reply_to ),
		'at'          => $now,
	] ] );
}

/**
 * Rotate an image file in place by a clockwise angle (90/180/270), rewriting the actual pixels so the
 * new orientation sticks for every viewer. Imagick first, GD as a fallback (so it works even where
 * Imagick isn't installed). Clears any EXIF orientation flag. Returns true on success.
 *
 * Defined HERE (an always-loaded Site Pulse include) rather than functions-admin.php, which only loads
 * for admins — the rotate endpoint runs under admin-ajax for ordinary users too. Guarded so it won't
 * clash if an admin-only copy is ever loaded first.
 */
if ( ! function_exists( 'bp_rotate_image_file' ) ) {
	function bp_rotate_image_file( $file, $degrees ) {
		if ( ! $file || ! file_exists( $file ) ) return false;
		$degrees = ( ( (int) $degrees % 360 ) + 360 ) % 360;
		if ( 0 === $degrees ) return true;

		// Imagick — rotateImage turns clockwise for a positive angle.
		if ( class_exists( 'Imagick' ) ) {
			try {
				$im = new Imagick( $file );
				$im->rotateImage( 'none', $degrees );
				$im->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
				$im->stripImage();
				$im->writeImage( $file );
				$im->clear();
				$im->destroy();
				return true;
			} catch ( Exception $e ) { /* fall through to GD */ }
		}

		// GD fallback. imagerotate turns COUNTER-clockwise for a positive angle, so pass (360 - degrees).
		if ( ! function_exists( 'imagerotate' ) ) return false;
		$info = @getimagesize( $file );
		if ( ! $info ) return false;
		$type = $info[2];
		switch ( $type ) {
			case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg( $file ); break;
			case IMAGETYPE_PNG:  $src = @imagecreatefrompng( $file ); break;
			case IMAGETYPE_GIF:  $src = @imagecreatefromgif( $file ); break;
			case IMAGETYPE_WEBP: $src = function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $file ) : false; break;
			default: return false;
		}
		if ( ! $src ) return false;
		$rot = imagerotate( $src, 360 - $degrees, 0 );
		imagedestroy( $src );
		if ( ! $rot ) return false;
		if ( in_array( $type, [ IMAGETYPE_PNG, IMAGETYPE_GIF ], true ) ) { imagealphablending( $rot, false ); imagesavealpha( $rot, true ); }
		$ok = false;
		switch ( $type ) {
			case IMAGETYPE_JPEG: $ok = imagejpeg( $rot, $file, 90 ); break;
			case IMAGETYPE_PNG:  $ok = imagepng( $rot, $file ); break;
			case IMAGETYPE_GIF:  $ok = imagegif( $rot, $file ); break;
			case IMAGETYPE_WEBP: $ok = function_exists( 'imagewebp' ) ? imagewebp( $rot, $file ) : false; break;
		}
		imagedestroy( $rot );
		return (bool) $ok;
	}
}

// Rotate a message's image attachment 90° (clockwise or counter-clockwise) in place, so the corrected
// orientation is baked into the file and everyone in the conversation sees it upright. Any participant
// may fix a sideways photo. Returns a cache-busted URL (the file path is unchanged, so we bump a ?r=
// version and persist it) which the client swaps into the viewer + thumbnail.
add_action( 'wp_ajax_site_pulse_messages_rotate_attachment', 'site_pulse_ajax_messages_rotate_attachment' );
function site_pulse_ajax_messages_rotate_attachment(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me     = site_pulse_effective_user_id();
	$msg_id = (int) ( $_POST['message_id'] ?? 0 );
	$dir    = ( (string) ( $_POST['direction'] ?? 'cw' ) === 'ccw' ) ? 'ccw' : 'cw';
	if ( ! $me || ! $msg_id ) wp_send_json_error( [ 'message' => 'Missing message.' ] );
	if ( ! function_exists( 'bp_rotate_image_file' ) ) wp_send_json_error( [ 'message' => 'Rotation unavailable on this server.' ] );

	global $wpdb;
	$msg = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'messages' ) . " WHERE id = %d", $msg_id ), ARRAY_A );
	if ( ! $msg ) wp_send_json_error( [ 'message' => 'Message not found.' ] );
	if ( ! sp_msg_is_participant( (int) $msg['conversation_id'], $me ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	if ( strpos( (string) $msg['attach_mime'], 'image/' ) !== 0 ) wp_send_json_error( [ 'message' => 'Not an image.' ] );

	// Map the stored URL (minus any ?query) to a path under the uploads dir — never trust it outside uploads.
	$url  = preg_replace( '/\?.*$/', '', (string) $msg['attach_url'] );
	$up   = wp_upload_dir();
	if ( strpos( $url, $up['baseurl'] ) !== 0 ) wp_send_json_error( [ 'message' => 'File not found.' ] );
	$path = $up['basedir'] . substr( $url, strlen( $up['baseurl'] ) );
	$path = realpath( $path );
	if ( ! $path || strpos( $path, realpath( $up['basedir'] ) ) !== 0 || ! file_exists( $path ) ) wp_send_json_error( [ 'message' => 'File not found.' ] );

	$degrees = ( 'ccw' === $dir ) ? 270 : 90;   // helper rotates clockwise; 270cw = 90ccw ("rotate left")
	if ( ! bp_rotate_image_file( $path, $degrees ) ) wp_send_json_error( [ 'message' => 'Could not rotate the image.' ] );

	$new_url = $url . '?r=' . time();            // same file, fresh URL → busts the browser/CDN cache everywhere
	$wpdb->update( site_pulse_table( 'messages' ), [ 'attach_url' => esc_url_raw( $new_url ) ], [ 'id' => $msg_id ] );
	wp_send_json_success( [ 'url' => $new_url ] );
}

// Notify every OTHER participant of a new message. Messages are NOT bell notifications — they live
// in the Messages tab with their own unread count (derived from the messages table's last_read
// pointers). So here we only wake the recipient's devices (push) and optionally email; nothing is
// written to the notifications table. The bell is reserved for system notifications.
function sp_msg_notify_participants( int $conv_id, int $sender_id, string $body ): void {
	$sender = $sender_id > 0 ? get_userdata( $sender_id ) : null;
	$name   = $sender ? site_pulse_display_name( $sender ) : ( $sender_id < 0 ? sp_msg_user( $sender_id )['name'] : 'Someone' );
	$meta   = sp_msg_conversation_meta( $conv_id, $sender_id );
	$prefix = $meta['is_group'] ? sprintf( '%s in %s', $name, $meta['title'] ) : $name . ( ! empty( $meta['site'] ) ? ' · ' . $meta['site'] : '' );

	foreach ( sp_msg_participant_ids( $conv_id ) as $uid ) {
		if ( $uid === $sender_id || $uid <= 0 ) continue; // negative = someone on another site; their own site alerts them
		if ( function_exists( 'sp_msghub_skip_local_notify' ) && sp_msghub_skip_local_notify( $uid ) ) continue; // the hub alerts battleplanweb instead
		// Each recipient's own Chat messages choices (Settings → Notifications), within the app switches.
		// Push goes with EVERY message, so the app's badge stays right.
		if ( site_pulse_user_wants( $uid, 'message', 'push' ) && function_exists( 'site_pulse_push_send' ) ) site_pulse_push_send( $uid );
		// Email only for a conversation's FIRST unread: this message is the only one they haven't read in
		// THIS conversation. Three in a row from Person A before they look = one email; a message from
		// Person B emails too. Once they've read A's, A's next message emails again. (The same batching
		// as the text nudges in sp_sms_nudge_sweep.)
		if ( site_pulse_user_wants( $uid, 'message', 'email' ) && sp_msg_unread_in( $conv_id, $uid ) <= 1 ) sp_msg_email_recipient( $uid, $prefix );
	}
}

/** Unread messages from others in one conversation, for one participant. */
function sp_msg_unread_in( int $conv_id, int $uid ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM " . site_pulse_table( 'messages' ) . " m
		 JOIN " . site_pulse_table( 'conversation_participants' ) . " p
		   ON p.conversation_id = m.conversation_id AND p.user_id = %d
		 WHERE m.conversation_id = %d AND m.id > p.last_read_message_id AND m.sender_id != %d",
		$uid, $conv_id, $uid
	) );
}

/** Unread messages from others across all of a person's conversations (the Messages badge). */
function sp_msg_unread_total( int $uid ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM " . site_pulse_table( 'messages' ) . " m
		 JOIN " . site_pulse_table( 'conversation_participants' ) . " p
		   ON p.conversation_id = m.conversation_id AND p.user_id = %d
		 WHERE m.id > p.last_read_message_id AND m.sender_id != %d",
		$uid, $uid
	) );
}

function sp_msg_email_recipient( int $recipient_id, string $sender_label ): void {
	$u = get_userdata( $recipient_id );
	if ( ! $u || ! is_email( $u->user_email ) ) return;
	$app  = site_pulse_get_setting( 'app_name', 'Site Pulse' );
	$link = home_url( '/site-pulse-dashboard/?sp_panel=messages' );
	$subject = sprintf( 'New message from %s · %s', $sender_label, $app );
	$body  = '<p>Hi ' . esc_html( $u->display_name ) . ',</p>';
	$body .= '<p><strong>' . esc_html( $sender_label ) . '</strong> sent you a message in ' . esc_html( $app ) . '.</p>';
	$body .= '<p><a href="' . esc_url( $link ) . '">Open ' . esc_html( $app ) . ' to read and reply</a></p>';
	wp_mail( $u->user_email, $subject, $body, [ 'Content-Type: text/html; charset=UTF-8' ] );
}

// Edit one of your OWN messages (sender-only). Marks it edited.
add_action( 'wp_ajax_site_pulse_messages_edit', 'site_pulse_ajax_messages_edit' );
function site_pulse_ajax_messages_edit(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me   = site_pulse_effective_user_id();
	$id   = (int) ( $_POST['id'] ?? 0 );
	$body = trim( (string) wp_unslash( $_POST['body'] ?? '' ) );
	if ( ! $me || ! $id ) wp_send_json_error( [ 'message' => 'Invalid message.' ] );
	if ( $body === '' )   wp_send_json_error( [ 'message' => 'Message is empty.' ] );

	global $wpdb;
	$table  = site_pulse_table( 'messages' );
	$row    = $wpdb->get_row( $wpdb->prepare( "SELECT sender_id, conversation_id FROM $table WHERE id = %d", $id ), ARRAY_A );
	$sender = $row ? (int) $row['sender_id'] : 0;
	if ( $sender !== $me ) wp_send_json_error( [ 'message' => 'You can only edit your own messages.' ] );

	$body = sanitize_textarea_field( $body );
	$fwd  = function_exists( 'sp_msghub_forward_change' ) ? sp_msghub_forward_change( $id, 'edit', $body ) : null;
	if ( is_wp_error( $fwd ) ) wp_send_json_error( [ 'message' => $fwd->get_error_message() ] );
	$wpdb->update( $table, [ 'body' => $body, 'edited' => 1 ], [ 'id' => $id ] );
	do_action( 'sp_msg_message_edited', (int) $row['conversation_id'], $id, $body );
	wp_send_json_success( [ 'id' => $id, 'body' => $body ] );
}

// Delete one of your OWN messages (sender-only).
add_action( 'wp_ajax_site_pulse_messages_delete', 'site_pulse_ajax_messages_delete' );
function site_pulse_ajax_messages_delete(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me = site_pulse_effective_user_id();
	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $me || ! $id ) wp_send_json_error( [ 'message' => 'Invalid message.' ] );

	global $wpdb;
	$table  = site_pulse_table( 'messages' );
	$row    = $wpdb->get_row( $wpdb->prepare( "SELECT sender_id, conversation_id FROM $table WHERE id = %d", $id ), ARRAY_A );
	$sender = $row ? (int) $row['sender_id'] : 0;
	if ( $sender !== $me ) wp_send_json_error( [ 'message' => 'You can only delete your own messages.' ] );

	$fwd = function_exists( 'sp_msghub_forward_change' ) ? sp_msghub_forward_change( $id, 'delete' ) : null;
	if ( is_wp_error( $fwd ) ) wp_send_json_error( [ 'message' => $fwd->get_error_message() ] );
	$wpdb->delete( $table, [ 'id' => $id ] );
	do_action( 'sp_msg_message_deleted', (int) $row['conversation_id'], $id );
	wp_send_json_success( [ 'id' => $id ] );
}

// ---- Action items from a message -------------------------------------------

// Build an AI excerpt: the focus message + up to 2 before and 2 after, with the focus marked.
function sp_msg_action_excerpt( int $message_id, int $me ): ?array {
	global $wpdb;
	$m   = site_pulse_table( 'messages' );
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, conversation_id FROM $m WHERE id = %d", $message_id ), ARRAY_A );
	if ( ! $row ) return null;
	$cid = (int) $row['conversation_id'];
	if ( ! sp_msg_is_participant( $cid, $me ) ) return null;

	$before = $wpdb->get_results( $wpdb->prepare( "SELECT id, sender_id, body FROM $m WHERE conversation_id = %d AND id < %d ORDER BY id DESC LIMIT 2", $cid, $message_id ), ARRAY_A ) ?: [];
	$after  = $wpdb->get_results( $wpdb->prepare( "SELECT id, sender_id, body FROM $m WHERE conversation_id = %d AND id > %d ORDER BY id ASC LIMIT 2", $cid, $message_id ), ARRAY_A ) ?: [];
	$focus  = $wpdb->get_row( $wpdb->prepare( "SELECT id, sender_id, body FROM $m WHERE id = %d", $message_id ), ARRAY_A );
	$seq    = array_merge( array_reverse( $before ), [ $focus ], $after );

	$text = "Conversation excerpt (the FOCUS message is marked with >>):\n\n";
	foreach ( $seq as $r ) {
		if ( ! $r ) continue;
		$who  = sp_msg_user( (int) $r['sender_id'] )['name'];
		$mark = ( (int) $r['id'] === $message_id ) ? '>> ' : '';
		$text .= $mark . $who . ': ' . trim( (string) $r['body'] ) . "\n";
	}
	$text .= "\nExtract any action items implied by the FOCUS message; use the surrounding messages only as context.";
	return [ 'conversation_id' => $cid, 'text' => $text ];
}

// Same AI call/parse as GM reports, but with a GENERAL-PURPOSE prompt (the report prompt is tuned
// for restaurant ops and returns nothing for ordinary chat).
function sp_msg_generate_action_items_from_text( string $text, &$debug = null ): array {
	$debug  = null;
	$system = function_exists( 'site_pulse_prompt_message_action_items' )
		? site_pulse_prompt_message_action_items()
		: site_pulse_prompt_extract_action_items();
	$ai_debug = null;
	$result   = site_pulse_call_claude( $text, $system, [], $ai_debug );
	if ( $result === null ) { $debug = 'AI request failed' . ( $ai_debug ? ': ' . $ai_debug : '.' ); return []; }
	$result = trim( $result );
	if ( strpos( $result, '```' ) !== false ) {
		$result = preg_replace( '/```(?:json)?\s*/', '', $result );
		$result = preg_replace( '/```\s*$/', '', $result );
		$result = trim( $result );
	}
	$items = json_decode( $result, true );
	if ( ! is_array( $items ) ) { $debug = 'AI returned an unreadable response: ' . substr( $result, 0, 160 ); return []; }
	return $items;
}

// AJAX: suggest action item(s) from a message (no DB write) — returns the proposed items + the other
// participant(s) so the client can offer "add to both lists".
add_action( 'wp_ajax_site_pulse_messages_action_suggest', 'site_pulse_ajax_messages_action_suggest' );
function site_pulse_ajax_messages_action_suggest(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me  = site_pulse_effective_user_id();
	$mid = (int) ( $_POST['message_id'] ?? 0 );
	if ( ! $me || ! $mid ) wp_send_json_error( [ 'message' => 'Invalid message.' ] );
	if ( ! site_pulse_get_api_key() ) wp_send_json_error( [ 'message' => 'AI isn’t configured on this site (set the Claude API key in Settings → API Keys).' ] );

	$ctx = sp_msg_action_excerpt( $mid, $me );
	if ( ! $ctx ) wp_send_json_error( [ 'message' => 'Conversation not found.' ] );

	$debug = null;
	$items = sp_msg_generate_action_items_from_text( $ctx['text'], $debug );
	$out   = [];
	foreach ( $items as $it ) {
		$desc = trim( (string) ( $it['description'] ?? '' ) );
		if ( $desc === '' ) continue;
		$out[] = [
			'category'    => sanitize_text_field( (string) ( $it['category'] ?? '' ) ),
			'description' => $desc,
			'priority'    => in_array( $it['priority'] ?? '', [ 'high', 'medium', 'low' ], true ) ? $it['priority'] : 'medium',
		];
	}

	// If the AI errored (vs. genuinely finding nothing), surface why so it's not a silent blank.
	if ( ! $out && $debug ) wp_send_json_error( [ 'message' => $debug ] );

	$others = [];
	foreach ( sp_msg_participant_ids( $ctx['conversation_id'] ) as $uid ) {
		if ( $uid !== $me && $uid > 0 ) $others[] = sp_msg_user( $uid );
	}

	wp_send_json_success( [ 'items' => $out, 'conversation_id' => $ctx['conversation_id'], 'others' => $others, 'empty' => empty( $out ) ] );
}

// AJAX: create the chosen action item(s) for me (and, if 'both', the other participant(s)). Created
// as live 'open' items (no review step — the user explicitly chose to create them).
add_action( 'wp_ajax_site_pulse_messages_action_create', 'site_pulse_ajax_messages_action_create' );
function site_pulse_ajax_messages_action_create(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me     = site_pulse_effective_user_id();
	$cid    = (int) ( $_POST['conversation_id'] ?? 0 );
	$src_mid = (int) ( $_POST['message_id'] ?? 0 ); // the message the action item was made from
	$assign = in_array( $_POST['assign'] ?? 'me', [ 'me', 'other', 'both' ], true ) ? $_POST['assign'] : 'me';
	$items  = json_decode( (string) wp_unslash( $_POST['items'] ?? '[]' ), true );
	if ( ! $me || ! $cid || ! sp_msg_is_participant( $cid, $me ) ) wp_send_json_error( [ 'message' => 'Conversation not found.' ] );
	if ( ! is_array( $items ) || ! $items ) wp_send_json_error( [ 'message' => 'No action items selected.' ] );

	// me = just me; other = the other participant(s); both = me + others.
	$assignees = [];
	if ( $assign !== 'other' ) $assignees[] = $me;
	if ( $assign !== 'me' ) {
		foreach ( sp_msg_participant_ids( $cid ) as $uid ) { if ( $uid !== $me && $uid > 0 ) $assignees[] = $uid; } // not people on another site
	}
	$assignees = array_values( array_unique( $assignees ) );
	if ( ! $assignees ) wp_send_json_error( [ 'message' => 'No one to assign this to.' ] );

	global $wpdb;
	$now     = current_time( 'mysql' );
	$due     = date( 'Y-m-d', strtotime( '+14 days' ) );
	$me_name = sp_msg_user( $me )['name'];
	$created = 0;
	$multi   = count( $assignees ) > 1; // same item assigned to several people → link the rows so completing one closes all
	$groups  = [];                      // per-item shared group_id (same across assignees)

	foreach ( $assignees as $uid ) {
		$prof = site_pulse_get_user_profile( $uid );
		$loc  = $prof ? (int) $prof['location_id'] : 0;
		foreach ( array_slice( $items, 0, 10 ) as $ix => $it ) {
			$desc = trim( (string) ( $it['description'] ?? '' ) );
			if ( $desc === '' ) continue;
			$priority = in_array( $it['priority'] ?? '', [ 'high', 'medium', 'low' ], true ) ? $it['priority'] : 'medium';
			if ( $multi && ! isset( $groups[ $ix ] ) ) $groups[ $ix ] = wp_generate_password( 20, false );
			$wpdb->insert( site_pulse_table( 'action_items' ), [
				'report_id'   => 0,
				'user_id'     => $uid,
				'created_by'  => $me,
				'location_id' => $loc,
				'category'    => sanitize_text_field( (string) ( $it['category'] ?? 'Message' ) ) ?: 'Message',
				'description' => sanitize_text_field( $desc ),
				'priority'    => $priority,
				'status'      => 'open',
				'due_date'    => $due,
				'group_id'    => $multi ? $groups[ $ix ] : null,
				'created_at'  => $now,
				'updated_at'  => $now,
			] );
			$created++;
			if ( $uid !== $me ) {
				site_pulse_deliver( $uid, 'action_pending', sprintf( '%s added an action item for you: %s', $me_name, $desc ), (int) $wpdb->insert_id, 'action_item' );
			}
		}
	}

	// Lock the source message's "create action item" button for everyone (prevents duplicate items from
	// two people acting on the same comment). Reflected via has_task on the next thread fetch/poll.
	if ( $created > 0 && $src_mid ) {
		$wpdb->update( site_pulse_table( 'messages' ), [ 'action_created' => 1 ], [ 'id' => $src_mid, 'conversation_id' => $cid ] );
	}

	wp_send_json_success( [ 'created' => $created ] );
}

// Unread message total for the Messages nav badge (across all the viewer's conversations).
add_action( 'wp_ajax_site_pulse_messages_unread', 'site_pulse_ajax_messages_unread' );
function site_pulse_ajax_messages_unread(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me = site_pulse_effective_user_id();
	if ( ! $me ) wp_send_json_success( [ 'count' => 0 ] );
	wp_send_json_success( [ 'count' => sp_msg_unread_total( $me ) ] );
}
