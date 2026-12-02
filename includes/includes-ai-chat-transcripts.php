<?php
/* Battle Plan Web Design — AI Chat transcript emails

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Config
# Idle Timer (schedule on every stored message)
# Fallback Sweep
# Send
--------------------------------------------------------------*/

/*
 * When a conversation goes quiet, the whole transcript is emailed. It runs on the
 * server, so it fires even when the visitor just closes the tab.
 *
 * Every stored message (web or SMS) restarts a per-conversation idle timer
 * (a single WP-Cron event). When the timer fires and nothing newer has arrived,
 * the transcript goes out. If the visitor comes back later and keeps going,
 * the next quiet period sends an updated transcript (new messages marked).
 *
 * WP-Cron isn't guaranteed to fire on a quiet WP Engine site (cached page views
 * never run PHP), so a throttled sweep also sends anything overdue whenever PHP
 * is running anyway: another visitor's chat request, wp-admin, or any cron run.
 *
 * Goes to the business email (customer_info 'email') on every chat site —
 * nothing to set. ai_chat 'copy_me' (default true, same idea as jobsite_geo's)
 * also Bcc's email@bp-webdev.com (lead emails too); 'copy_me' => 'false' stops that.
 * 'transcript_email' is an optional override (comma-separate several) for the
 * rare site whose transcripts shouldn't go to the business email.
 * 'transcript_idle_minutes' sets the quiet period (default 15, min 5).
 */

/*--------------------------------------------------------------
# Config
--------------------------------------------------------------*/

/** Who gets transcripts: 'transcript_email' override, else the business email. */
function bp_chat_transcript_recipients( array $o = [] ): array {
	if ( ! $o ) $o = bp_chat_config();
	$raw = trim( (string) ( $o['transcript_email'] ?? '' ) );
	if ( $raw === '' && function_exists( 'customer_info' ) ) $raw = (string) ( customer_info()['email'] ?? '' );
	return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'is_email' ) );
}

/** Bcc Battle Plan on transcripts? ai_chat 'copy_me' — on unless set to false. */
function bp_chat_copy_me( array $o = [] ): bool {
	if ( ! $o ) $o = bp_chat_config();
	$v = $o['copy_me'] ?? true;
	return ! ( $v === false || in_array( strtolower( trim( (string) $v ) ), [ 'false', '0', 'no', '' ], true ) );
}

function bp_chat_transcript_idle_seconds( array $o = [] ): int {
	if ( ! $o ) $o = bp_chat_config();
	$min = (int) ( $o['transcript_idle_minutes'] ?? 15 );
	return max( 5, $min ?: 15 ) * MINUTE_IN_SECONDS;
}


/*--------------------------------------------------------------
# Idle Timer
--------------------------------------------------------------*/

/** Called from bp_chat_msg_add(): push this conversation's send back to now + idle. */
function bp_chat_transcript_touch( int $conv_id ): void {
	if ( $conv_id <= 0 || ! bp_chat_transcript_recipients() ) return;
	if ( get_option( 'bp_chat_transcript_since', '' ) === '' ) update_option( 'bp_chat_transcript_since', date( 'Y-m-d H:i:s', current_time( 'timestamp' ) - HOUR_IN_SECONDS ), false );
	wp_clear_scheduled_hook( 'bp_chat_transcript_check', [ $conv_id ] );
	wp_schedule_single_event( time() + bp_chat_transcript_idle_seconds(), 'bp_chat_transcript_check', [ $conv_id ] );
}

add_action( 'bp_chat_transcript_check', 'bp_chat_transcript_check' );
function bp_chat_transcript_check( $conv_id ): void {
	$conv_id = (int) $conv_id;
	$o       = bp_chat_config();
	$to      = bp_chat_transcript_recipients( $o );
	if ( ! $to ) return;

	$conv = bp_chat_conv_get( $conv_id );
	if ( ! $conv ) return;

	// Activity since the timer was set (or cron ran early) → wait out the rest.
	$idle  = bp_chat_transcript_idle_seconds( $o );
	$quiet = current_time( 'timestamp' ) - strtotime( (string) $conv['updated_at'] );
	if ( $quiet < $idle - 30 ) {
		wp_schedule_single_event( time() + ( $idle - $quiet ), 'bp_chat_transcript_check', [ $conv_id ] );
		return;
	}

	bp_chat_transcript_send( $conv, $to );
	bp_chat_transcript_sweep( true );
}


/*--------------------------------------------------------------
# Fallback Sweep
--------------------------------------------------------------*/

/**
 * Send every overdue transcript (quiet past the idle window, with messages not
 * yet emailed). Throttled to once per 5 minutes unless $force. Only covers
 * conversations active after the feature first ran, so turning it on never
 * mails out old chats.
 */
function bp_chat_transcript_sweep( bool $force = false ): void {
	global $wpdb;
	$o  = bp_chat_config();
	$to = bp_chat_transcript_recipients( $o );
	if ( ! $to ) return;

	$since = (string) get_option( 'bp_chat_transcript_since', '' );
	if ( $since === '' ) { update_option( 'bp_chat_transcript_since', current_time( 'mysql' ), false ); return; }

	if ( ! $force ) {
		if ( get_transient( 'bp_chat_transcript_sweep' ) ) return;
		set_transient( 'bp_chat_transcript_sweep', 1, 5 * MINUTE_IN_SECONDS );
	}

	$cutoff = date( 'Y-m-d H:i:s', current_time( 'timestamp' ) - bp_chat_transcript_idle_seconds( $o ) );
	$convs  = bp_chat_table( 'conversations' );
	$msgs   = bp_chat_table( 'messages' );
	$rows   = $wpdb->get_results( $wpdb->prepare(
		"SELECT c.* FROM {$convs} c
		 WHERE c.updated_at > %s AND c.updated_at <= %s
		   AND ( SELECT COUNT(*) FROM {$msgs} m WHERE m.conversation_id = c.id ) > c.transcript_sent_msgs
		 ORDER BY c.updated_at ASC LIMIT 10",
		$since, $cutoff
	), ARRAY_A ) ?: [];

	foreach ( $rows as $conv ) {
		wp_clear_scheduled_hook( 'bp_chat_transcript_check', [ (int) $conv['id'] ] );
		bp_chat_transcript_send( $conv, $to );
	}
}

add_action( 'admin_init', function () { if ( ! wp_doing_ajax() ) bp_chat_transcript_sweep(); } );
add_action( 'shutdown',   function () { if ( wp_doing_cron() ) bp_chat_transcript_sweep(); } );


/*--------------------------------------------------------------
# Send
--------------------------------------------------------------*/

/** All of a conversation's messages, oldest first. Rows: [ role, channel, body, created_at ]. */
function bp_chat_conv_rows( int $conv_id ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare(
		"SELECT role, channel, body, created_at FROM " . bp_chat_table( 'messages' ) . "
		 WHERE conversation_id = %d ORDER BY id ASC", $conv_id
	), ARRAY_A ) ?: [];
}

/** US phone for emails: +12396827851 → (239) 682-7851. Anything that isn't 10 US digits comes back as given. */
function bp_chat_phone_display( string $phone ): string {
	$d = preg_replace( '/\D/', '', $phone );
	if ( strlen( $d ) === 11 && $d[0] === '1' ) $d = substr( $d, 1 );
	return strlen( $d ) === 10 ? '(' . substr( $d, 0, 3 ) . ') ' . substr( $d, 3, 3 ) . '-' . substr( $d, 6 ) : $phone;
}

/** Phone as a tap-to-call link for emails. */
function bp_chat_phone_html( string $phone ): string {
	return '<a href="tel:' . esc_attr( preg_replace( '/[^\d+]/', '', $phone ) ) . '">' . esc_html( bp_chat_phone_display( $phone ) ) . '</a>';
}

/**
 * The messages as email bubbles. $mark_from > 0 adds a "New since the last email" line before that row.
 * $visitor_name labels the visitor's messages once we know who they are (else "Visitor").
 */
function bp_chat_transcript_html( array $rows, int $mark_from = 0, string $visitor_name = '' ): string {
	$visitor_name = trim( $visitor_name );
	$h = '';
	foreach ( $rows as $i => $r ) {
		if ( $mark_from && $i === $mark_from ) {
			$h .= '<div style="margin:18px 0 12px; padding-top:8px; border-top:2px solid #c33; color:#c33; font-weight:bold; font-size:13px;">New since the last email</div>';
		}
		$visitor = $r['role'] !== 'assistant';
		$label   = $visitor ? ( $visitor_name !== '' ? $visitor_name : 'Visitor' ) : 'Website';
		$time    = mysql2date( 'g:i a', $r['created_at'] ) . ( $r['channel'] === 'sms' ? ' · text' : '' );
		$h .= '<div style="margin:0 0 12px; padding:10px 14px; border-radius:8px; background:' . ( $visitor ? '#eef4fb' : '#f4f4f4' ) . ';">';
		$h .= '<div style="font-size:12px; color:#666; margin-bottom:4px;"><strong>' . esc_html( $label ) . '</strong> · ' . esc_html( $time ) . '</div>';
		$h .= nl2br( esc_html( (string) $r['body'] ) );
		$h .= '</div>';
	}
	return $h;
}

/** "From" header for chat emails: Website · Company <email@admin.domain>. */
function bp_chat_email_from(): string {
	$customer = function_exists( 'customer_info' ) ? customer_info() : [];
	$company  = bp_decode_text( $customer['name'] ?? get_bloginfo( 'name' ) );
	$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	return 'From: Website · ' . str_replace( ',', '', $company ) . ' <email@admin.' . preg_replace( '/^www\./', '', $host ) . '>';
}

function bp_chat_transcript_send( array $conv, array $to ): bool {
	global $wpdb;
	$conv_id = (int) $conv['id'];
	$rows    = bp_chat_conv_rows( $conv_id );

	$sent_before = (int) ( $conv['transcript_sent_msgs'] ?? 0 );
	if ( count( $rows ) <= $sent_before ) return false;                                  // nothing new
	if ( ! array_filter( $rows, fn( $r ) => $r['role'] !== 'assistant' ) ) return false; // visitor never spoke

	$customer = function_exists( 'customer_info' ) ? customer_info() : [];
	$company  = bp_decode_text( $customer['name'] ?? get_bloginfo( 'name' ) );

	// Who it was, when we know.
	$who = [];
	if ( ! empty( $conv['name'] ) )         $who['Name']  = esc_html( $conv['name'] );
	if ( ! empty( $conv['email'] ) )        $who['Email'] = '<a href="mailto:' . esc_attr( $conv['email'] ) . '">' . esc_html( $conv['email'] ) . '</a>';
	if ( ! empty( $conv['phone'] ) )        $who['Phone'] = bp_chat_phone_html( (string) $conv['phone'] );
	$who['Started'] = esc_html( mysql2date( 'M j, Y g:i a', $conv['created_at'] ) );
	if ( ! empty( $conv['lead_sent_at'] ) ) $who['Lead'] = 'Sent ' . esc_html( mysql2date( 'M j, g:i a', $conv['lead_sent_at'] ) );
	if ( ! empty( $conv['consent_at'] ) )   $who['Texting'] = 'Opted in ' . esc_html( mysql2date( 'M j, g:i a', $conv['consent_at'] ) );

	$h  = '<div style="font-family:Arial,sans-serif; font-size:15px; color:#222; max-width:680px;">';
	$h .= '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse; margin-bottom:18px;">';
	foreach ( $who as $label => $value ) {
		$h .= '<tr><td style="font-weight:bold; vertical-align:top; padding-right:18px; white-space:nowrap;">' . esc_html( $label ) . '</td><td>' . $value . '</td></tr>';
	}
	$h .= '</table>';

	$h .= bp_chat_transcript_html( $rows, $sent_before, (string) ( $conv['name'] ?? '' ) );
	$h .= '</div>';

	// Subject: who (if known) + the visitor's opening question.
	$first = '';
	foreach ( $rows as $r ) { if ( $r['role'] !== 'assistant' ) { $first = trim( (string) $r['body'] ); break; } }
	if ( mb_strlen( $first ) > 70 ) $first = mb_substr( $first, 0, 67 ) . '…';
	$subject = 'Website chat' . ( ! empty( $conv['name'] ) ? ' with ' . $conv['name'] : '' ) . ( $sent_before ? ' (continued)' : '' ) . ': ' . $first;

	$headers = [ 'Content-Type: text/html; charset=UTF-8', bp_chat_email_from() ];
	if ( bp_chat_copy_me() && ! in_array( 'email@bp-webdev.com', $to, true ) ) $headers[] = 'Bcc: email@bp-webdev.com'; // copy_me (default on)
	if ( ! empty( $conv['email'] ) && is_email( $conv['email'] ) ) $headers[] = 'Reply-To: ' . $conv['email'];

	$ok = wp_mail( $to, $subject, $h, $headers );
	if ( $ok ) {
		$wpdb->update( bp_chat_table( 'conversations' ), [ 'transcript_sent_msgs' => count( $rows ) ], [ 'id' => $conv_id ] );
	} else {
		error_log( 'BP CHAT transcript email failed for conversation ' . $conv_id );
	}
	return (bool) $ok;
}
