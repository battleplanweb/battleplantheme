<?php
require_once get_template_directory() . '/prompts/prompts-ai-chat.php';
require_once get_template_directory() . '/includes/includes-ai-chat-sms.php';
require_once get_template_directory() . '/includes/includes-ai-chat-reviews.php';
require_once get_template_directory() . '/includes/includes-ai-chat-transcripts.php';
require_once get_template_directory() . '/includes/includes-ai-chat-knowledge.php';

/* Battle Plan Web Design — AI Chat (Phase 1: chat widget → text the lead)

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Config Helpers
# Asset Enqueueing + Widget Markup
# REST Endpoint
# Claude Call (with lead-capture tool)
# Lead Handoff (Twilio SMS)
--------------------------------------------------------------*/

/*--------------------------------------------------------------
# Config Helpers
--------------------------------------------------------------*/

function bp_chat_config(): array {
	return get_option( 'ai_chat', [] );
}

/**
 * Info-only mode (`'mode' => 'info'`): the chat answers questions from the
 * knowledge + FAQ files and never collects leads or texts anyone. No Twilio
 * or A2P needed — for non-contractor sites (restaurants, etc.).
 */
function bp_chat_info_only( array $o = [] ): bool {
	if ( ! $o ) $o = bp_chat_config();
	return strtolower( trim( (string) ( $o['mode'] ?? '' ) ) ) === 'info';
}

/**
 * Read the first non-empty readable file from a list of candidates. Relative
 * paths resolve against the child theme.
 */
function bp_chat_read_first_file( array $candidates ): string {
	foreach ( $candidates as $f ) {
		if ( ! $f ) continue;
		$is_abs = ( $f[0] ?? '' ) === '/' || preg_match( '#^[A-Za-z]:#', $f );
		$path   = $is_abs ? $f : get_stylesheet_directory() . '/' . ltrim( $f, '/' );
		if ( is_readable( $path ) ) {
			$txt = file_get_contents( $path );
			if ( $txt !== false && trim( $txt ) !== '' ) return trim( $txt );
		}
	}
	return '';
}

/**
 * Resolve the company knowledge block. Order of precedence:
 *   1. Inline `company_knowledge` in the site_option (short blurbs).
 *   2. An explicit `knowledge_file` (path relative to the child theme, or absolute).
 *   3. A conventional file in the child theme: ai-chat-knowledge.md / .txt.
 * Lets long, formatted knowledge live in its own file instead of functions-site.php.
 *
 * Client-maintained add-on files are appended after it, each under its own
 * heading: FAQs (`faq_file`, else child-theme ai-chat-faq.txt / .md) and
 * allergens (`allergies_file`, else ai-chat-allergies.txt / .md). Kept apart so
 * the client can edit them on their own without touching the site knowledge.
 */
function bp_chat_company_knowledge( array $o ): string {
	static $cache = null;
	if ( $cache !== null ) return $cache;

	$knowledge = trim( (string) ( $o['company_knowledge'] ?? '' ) );
	if ( $knowledge === '' ) {
		$knowledge = bp_chat_read_first_file( [
			(string) ( $o['knowledge_file'] ?? '' ),
			'ai-chat-knowledge.md',
			'ai-chat-knowledge.txt',
		] );
	}

	// Client-maintained add-on files: option key => [ default basename, section heading ].
	$extras = [
		'faq_file'       => [ 'ai-chat-faq',       'Frequently asked questions (from the business — treat these answers as authoritative)' ],
		'allergies_file' => [ 'ai-chat-allergies', 'Allergen and dietary information (from the business — authoritative; answer allergen questions ONLY from this, never guess, and suggest confirming with staff for severe allergies)' ],
	];

	$parts = $knowledge !== '' ? [ $knowledge ] : [];
	foreach ( $extras as $key => [ $base, $heading ] ) {
		$txt = bp_chat_read_first_file( [ (string) ( $o[ $key ] ?? '' ), "{$base}.txt", "{$base}.md" ] );
		if ( $txt !== '' ) $parts[] = "## {$heading}\n" . $txt;
	}

	return $cache = implode( "\n\n", $parts );
}

/**
 * Anthropic key — reuse the framework helper if present (functions-ai-alt.php),
 * else read the same constants directly.
 */
function bp_chat_api_key(): string {
	if ( function_exists( 'bp_ai_alt_api_key' ) ) return bp_ai_alt_api_key();
	if ( defined( 'BP_ANTHROPIC_API_KEY' ) && BP_ANTHROPIC_API_KEY ) return BP_ANTHROPIC_API_KEY;
	if ( defined( 'ANTHROPIC_API_KEY' )    && ANTHROPIC_API_KEY )    return ANTHROPIC_API_KEY;
	return '';
}

/**
 * Map the per-site `model` choice to a model ID. Defaults to Opus.
 */
function bp_chat_model(): string {
	$choice = strtolower( trim( (string) ( bp_chat_config()['model'] ?? '' ) ) );
	if ( $choice === 'haiku' ) return 'claude-haiku-4-5-20251001';
	return 'claude-opus-4-8';
}

function bp_chat_is_opus(): bool {
	return strpos( bp_chat_model(), 'opus' ) === 0;
}

/**
 * Resolve a Twilio credential. Prefers a wp-config.php constant (the
 * secure home for the secret Auth Token — out of the DB and out of the
 * theme repo), falling back to the site_option. $key = sid|token|number.
 */
function bp_chat_twilio( string $key ): string {
	$const = [
		'sid'    => 'BP_TWILIO_SID',
		'token'  => 'BP_TWILIO_TOKEN',
		'number' => 'BP_TWILIO_NUMBER',
	][ $key ] ?? '';
	if ( $const && defined( $const ) && constant( $const ) ) return (string) constant( $const );
	return (string) ( bp_chat_config()[ 'twilio_' . $key ] ?? '' );
}

/**
 * Numbers that receive lead alerts + handoff notices (informational broadcast).
 * `contractor_sms_notification` may be a comma-separated list of numbers. Falls
 * back to the legacy single `contractor_sms`, then to the reply number.
 */
function bp_chat_notify_numbers( array $o = [] ): array {
	if ( ! $o ) $o = bp_chat_config();
	$raw = trim( (string) ( $o['contractor_sms_notification'] ?? '' ) );
	if ( $raw === '' ) $raw = trim( (string) ( $o['contractor_sms'] ?? '' ) );
	if ( $raw === '' ) $raw = trim( (string) ( $o['contractor_sms_reply'] ?? '' ) );

	$out = [];
	foreach ( explode( ',', $raw ) as $n ) {
		$p = bp_chat_normalize_phone( trim( $n ) );
		if ( $p !== '' && ! in_array( $p, $out, true ) ) $out[] = $p;
	}
	return $out;
}

/**
 * The single number that two-way texts the customer (takeover relay). Only this
 * line can reply into a customer conversation. Falls back to the legacy
 * `contractor_sms`, then to the first notification number.
 */
function bp_chat_reply_number( array $o = [] ): string {
	if ( ! $o ) $o = bp_chat_config();
	$n = bp_chat_normalize_phone( trim( (string) ( $o['contractor_sms_reply'] ?? '' ) ) );
	if ( $n !== '' ) return $n;
	$n = bp_chat_normalize_phone( trim( (string) ( $o['contractor_sms'] ?? '' ) ) );
	if ( $n !== '' ) return $n;
	$notify = bp_chat_notify_numbers( $o );
	return $notify[0] ?? '';
}

/**
 * The widget can run only when both an Anthropic key and a Twilio
 * destination + credentials are configured. Info-only mode needs just the key.
 */
function bp_chat_ready(): bool {
	if ( bp_chat_api_key() === '' ) return false;
	if ( bp_chat_info_only() ) return true;
	return bp_chat_texts_on() || bp_chat_lead_emails() !== [];
}

/** Twilio fully configured (credentials + a number + someone to text). */
function bp_chat_twilio_ready( array $o = [] ): bool {
	return bp_chat_twilio( 'sid' ) !== '' && bp_chat_twilio( 'token' ) !== ''
		&& bp_chat_twilio( 'number' ) !== '' && bp_chat_reply_number( $o ) !== '';
}

/**
 * How leads go out: 'email', 'sms' or 'both'. Set with ai_chat 'lead_delivery'.
 * Default: 'email' — or 'both' when Twilio is already set up, so sites that text
 * leads keep texting and get the email too. Texting needs Twilio + an approved
 * A2P campaign; without Twilio, 'sms'/'both' quietly fall back to 'email'.
 */
function bp_chat_lead_delivery( array $o = [] ): string {
	if ( ! $o ) $o = bp_chat_config();
	$twilio = bp_chat_twilio_ready( $o );
	$want   = strtolower( trim( (string) ( $o['lead_delivery'] ?? '' ) ) );
	if ( ! in_array( $want, [ 'email', 'sms', 'both' ], true ) ) $want = $twilio ? 'both' : 'email';
	if ( $want !== 'email' && ! $twilio ) $want = 'email';
	return $want;
}

function bp_chat_texts_on( array $o = [] ): bool { return in_array( bp_chat_lead_delivery( $o ), [ 'sms', 'both' ], true ); }
function bp_chat_emails_on( array $o = [] ): bool { return in_array( bp_chat_lead_delivery( $o ), [ 'email', 'both' ], true ); }

/** Who gets lead emails: ai_chat 'lead_email' (comma-separate several), else the business email. */
function bp_chat_lead_emails( array $o = [] ): array {
	if ( ! $o ) $o = bp_chat_config();
	$raw = trim( (string) ( $o['lead_email'] ?? '' ) );
	if ( $raw === '' && function_exists( 'customer_info' ) ) $raw = (string) ( customer_info()['email'] ?? '' );
	return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'is_email' ) );
}


/*--------------------------------------------------------------
# Asset Enqueueing + Widget Markup
--------------------------------------------------------------*/

add_action( 'wp_enqueue_scripts', 'bp_chat_enqueue_assets' );
function bp_chat_enqueue_assets(): void {
	if ( is_admin() || bp_is_site_pulse_page() || ! bp_chat_ready() ) return;   // never on the Site Pulse app

	$o        = bp_chat_config();
	$customer = function_exists( 'customer_info' ) ? customer_info() : [];

	$script_file = file_exists( get_template_directory() . '/js/script-ai-chat.min.js' )
		? '/js/script-ai-chat.min.js'
		: '/js/script-ai-chat.js';

	wp_enqueue_script(
		'bp-ai-chat',
		get_template_directory_uri() . $script_file,
		[],
		filemtime( get_template_directory() . $script_file ),
		true
	);

	$style_path = get_template_directory() . '/style-ai-chat.css';
	if ( file_exists( $style_path ) ) {
		wp_enqueue_style(
			'bp-ai-chat',
			get_template_directory_uri() . '/style-ai-chat.css',
			[],
			filemtime( $style_path )
		);
	}

	$company = bp_decode_text( $customer['name'] ?? get_bloginfo( 'name' ) );
	$default_greeting = "Hi! Have a question or need service? Ask me anything and I'll help.";

	$default_text_consent = "{$company} can text you about your request. By tapping Yes, you consent to receive "
		. "customer care text messages from {$company} about your inquiry and appointment. Message frequency varies. "
		. "Message & data rates may apply. Reply STOP to unsubscribe or HELP for help.";

	// Always-visible disclosure under the input. Must (per A2P review) state SMS
	// consent explicitly in its own sentence; the widget appends the Privacy
	// Policy + Terms links after it.
	$default_consent = "By providing your mobile number, you consent to receive customer care text messages from "
		. "{$company}. Message frequency varies; msg & data rates may apply. Reply STOP to opt out.";

	// Info-only never texts, so no SMS disclosure (the Privacy/Terms links still show).
	if ( bp_chat_info_only( $o ) ) {
		$default_greeting = "Hi! Have a question? Ask me anything and I'll help.";
		$default_consent  = '';
	} elseif ( ! bp_chat_texts_on( $o ) ) {
		$default_consent  = ''; // leads go by email — no texting, so no SMS disclosure
	}

	wp_localize_script( 'bp-ai-chat', 'bpChat', [
		'restUrl'     => esc_url_raw( rest_url( 'bp-chat/v1/message' ) ),
		'consentUrl'  => esc_url_raw( rest_url( 'bp-chat/v1/consent' ) ),
		'company'     => $company,
		// Phone numbers in replies become [get-biz info="phone-link"] links; the business's own shows in this format.
		'phone'       => function_exists( 'customer_info' ) ? (string) ( customer_info()['phone'] ?? '' ) : '',
		'greeting'    => trim( (string) ( $o['greeting'] ?? '' ) ) ?: $default_greeting,
		'launcher'    => trim( (string) ( $o['launcher'] ?? '' ) ) ?: 'Chat with us',
		// 'bubble' (default) = round launcher + pop-up panel; 'search' = search bar above the Google badge.
		'style'             => strtolower( trim( (string) ( $o['style'] ?? '' ) ) ) === 'search' ? 'search' : 'bubble',
		'searchPlaceholder' => trim( (string) ( $o['search_placeholder'] ?? '' ) ) ?: "Can't find the answer you're looking for? Ask me.",
		'searchLabel'       => trim( (string) ( $o['search_label'] ?? '' ) ),   // optional heading left of the input
		// Reveal: bar sits in the page under the main content; scrolled to mid-screen it falls to the bottom.
		// Not reached after N seconds → it reveals itself (fade/scale at center, then falls). 'search_reveal' => 'false' = no reveal.
		'searchReveal'      => strtolower( trim( (string) ( $o['search_reveal'] ?? '' ) ) ) !== 'false',
		'searchRevealDelay' => max( 1, (int) ( $o['search_reveal_delay'] ?? 15 ) ),
		'searchButton'      => trim( (string) ( $o['search_button'] ?? '' ) ) ?: 'Find Answers',
		// Always-visible SMS-consent notice under the input (links appended by the widget).
		'consent'     => trim( (string) ( $o['consent'] ?? '' ) ) ?: $default_consent,
		// The explicit SMS opt-in disclosure shown on the consent card before any text is sent.
		'textConsent' => trim( (string) ( $o['text_consent'] ?? '' ) ) ?: $default_text_consent,
		'privacyUrl'  => trim( (string) ( $o['privacy_url'] ?? '' ) ) ?: '/privacy-policy/',
		'termsUrl'    => trim( (string) ( $o['terms_url'] ?? '' ) ) ?: '/terms-conditions/',
		// "Clear Chat" testing link — battleplanweb only. Logged-in pages bypass
		// EverCache, so this never ends up in a page a customer is served.
		'canReset'    => is_user_logged_in() && wp_get_current_user()->user_login === 'battleplanweb',
		'consentYes'  => 'Yes, text me',
		'consentNo'   => 'No thanks',
	] );
}

// Mount point — the widget builds its own DOM inside this.
add_action( 'wp_footer', function () {
	if ( is_admin() || bp_is_site_pulse_page() || ! bp_chat_ready() ) return;   // never on the Site Pulse app
	echo '<div id="bp-chat-root"></div>';
} );


/*--------------------------------------------------------------
# REST Endpoint
--------------------------------------------------------------*/

add_action( 'rest_api_init', function () {
	register_rest_route( 'bp-chat/v1', '/message', [
		'methods'             => 'POST',
		'callback'            => 'bp_chat_handle_message',
		'permission_callback' => '__return_true', // public widget; abuse guards below
	] );
	register_rest_route( 'bp-chat/v1', '/consent', [
		'methods'             => 'POST',
		'callback'            => 'bp_chat_handle_consent',
		'permission_callback' => '__return_true', // public widget; phone comes from server-side pending only
	] );
} );

function bp_chat_handle_message( WP_REST_Request $req ) {
	if ( ! bp_chat_ready() ) {
		return new WP_REST_Response( [ 'error' => 'Chat is not configured.' ], 503 );
	}

	// ---- Light abuse guards (public, unauthenticated, paid downstream) ----
	$ip      = bp_chat_client_ip();
	$rl_key  = 'bp_chat_rl_' . md5( $ip );
	$hits    = (int) get_transient( $rl_key );
	if ( $hits >= 40 ) { // ~40 messages / hour / IP
		return new WP_REST_Response( [ 'error' => 'Too many messages. Please try again later.' ], 429 );
	}
	set_transient( $rl_key, $hits + 1, HOUR_IN_SECONDS );

	$params = $req->get_json_params();
	$cid    = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) ( $params['cid'] ?? '' ) );
	$cid    = substr( $cid, 0, 64 );
	$raw    = $params['messages'] ?? [];

	if ( ! is_array( $raw ) || empty( $raw ) ) {
		return new WP_REST_Response( [ 'error' => 'No messages.' ], 400 );
	}
	if ( count( $raw ) > 40 ) {
		$raw = array_slice( $raw, -40 ); // keep the tail; conversations this long are rare
	}

	// Normalize to text-only user/assistant turns. The model only needs the
	// visible transcript; any tool exchange completed inside a prior request.
	$messages = [];
	foreach ( $raw as $m ) {
		$role = ( ( $m['role'] ?? '' ) === 'assistant' ) ? 'assistant' : 'user';
		$text = trim( (string) ( $m['content'] ?? '' ) );
		if ( $text === '' ) continue;
		$messages[] = [ 'role' => $role, 'content' => mb_substr( $text, 0, 2000 ) ];
	}
	if ( empty( $messages ) || $messages[0]['role'] !== 'user' ) {
		return new WP_REST_Response( [ 'error' => 'Invalid conversation.' ], 400 );
	}

	$result = bp_chat_run( $messages, $cid );
	if ( is_wp_error( $result ) ) {
		error_log( 'BP CHAT error: ' . $result->get_error_message() );
		return new WP_REST_Response( [ 'error' => 'Sorry — something went wrong. Please call us instead.' ], 502 );
	}

	return new WP_REST_Response( $result, 200 );
}

/**
 * The visitor's Yes/No on the consent card. "yes" is the verifiable opt-in:
 * we only act on a phone number we stashed server-side when the AI called
 * request_text_consent — the client never supplies the number here, so this
 * endpoint can't be used to text an arbitrary number. On "yes" we record the
 * consent audit trail (timestamp + IP) and send the opening SMS.
 */
function bp_chat_handle_consent( WP_REST_Request $req ) {
	if ( ! bp_chat_ready() ) {
		return new WP_REST_Response( [ 'error' => 'Chat is not configured.' ], 503 );
	}

	$params = $req->get_json_params();
	$cid    = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) ( $params['cid'] ?? '' ) );
	$cid    = substr( $cid, 0, 64 );
	$choice = strtolower( trim( (string) ( $params['choice'] ?? '' ) ) );
	if ( $cid === '' ) return new WP_REST_Response( [ 'error' => 'Missing conversation.' ], 400 );

	$pending = get_transient( 'bp_chat_pending_' . $cid );
	// No pending opt-in → nothing to do (idempotent; blocks replay/abuse).
	if ( ! is_array( $pending ) || empty( $pending['phone'] ) ) {
		return new WP_REST_Response( [ 'ok' => false, 'reply' => '' ], 200 );
	}

	$o        = bp_chat_config();
	$customer = function_exists( 'customer_info' ) ? customer_info() : [];
	$conv     = bp_chat_conv_get_or_create_by_cid( $cid );

	if ( $choice !== 'yes' ) {
		delete_transient( 'bp_chat_pending_' . $cid );
		bp_chat_msg_add( (int) $conv['id'], 'user', '[declined text updates]', 'web' );
		$reply = 'No problem — we can keep chatting right here.';
		bp_chat_msg_add( (int) $conv['id'], 'assistant', $reply, 'web' );
		return new WP_REST_Response( [ 'ok' => true, 'consent' => 'declined', 'reply' => $reply ], 200 );
	}

	// Consent granted — write the audit trail BEFORE sending anything.
	delete_transient( 'bp_chat_pending_' . $cid );
	bp_chat_conv_update( (int) $conv['id'], [
		'name'       => (string) ( $pending['name'] ?? ( $conv['name'] ?? '' ) ),
		'email'      => (string) ( $pending['email'] ?? ( $conv['email'] ?? '' ) ),
		'consent_at' => current_time( 'mysql' ),
		'consent_ip' => bp_chat_client_ip(),
	] );
	$conv = bp_chat_conv_get( (int) $conv['id'] );
	bp_chat_msg_add( (int) $conv['id'], 'user', '[agreed to receive text messages]', 'web' );

	$ok      = bp_chat_begin_text_thread( $conv, $customer, (string) $pending['phone'], (string) ( $pending['name'] ?? '' ) );
	$company = $customer['name'] ?? 'us';

	// Show the sending number and tell them to look for it — first texts from an
	// unsaved number often land in a phone's filtered/spam list with no alert.
	$from   = bp_chat_twilio( 'number' );
	$digits = preg_replace( '/\D/', '', $from );
	if ( strlen( $digits ) === 11 && $digits[0] === '1' ) $digits = substr( $digits, 1 );
	$pretty = strlen( $digits ) === 10
		? '(' . substr( $digits, 0, 3 ) . ') ' . substr( $digits, 3, 3 ) . '-' . substr( $digits, 6 )
		: $from;

	$reply   = $ok
		? "Great — I just texted you from {$pretty}. If you don't see it, check your phone's filtered or spam messages and save that number so you don't miss us. Reply there anytime and we'll keep helping."
		: "Thanks! We'll be in touch. If our text doesn't come through, just give us a call.";
	bp_chat_msg_add( (int) $conv['id'], 'assistant', $reply, 'web' );

	return new WP_REST_Response( [ 'ok' => $ok, 'consent' => 'granted', 'reply' => $reply ], 200 );
}

function bp_chat_client_ip(): string {
	foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ] as $k ) {
		if ( ! empty( $_SERVER[ $k ] ) ) {
			$ip = explode( ',', $_SERVER[ $k ] )[0];
			return trim( $ip );
		}
	}
	return '0.0.0.0';
}


/*--------------------------------------------------------------
# Claude Call (with lead-capture tool)
----------------------------------------------------------------
Runs the short agentic loop: call the model; if it decides it has
enough to hand off, it calls send_lead_to_contractor. We execute
that (text the contractor), feed the result back, and let the model
write its closing reply. Returns ['reply' => str, 'lead_sent' => bool].
--------------------------------------------------------------*/

function bp_chat_run( array $messages, string $cid ) {
	$o        = bp_chat_config();
	$customer = function_exists( 'customer_info' ) ? customer_info() : [];

	// Pull the (possibly file-based) knowledge into the option before building the prompt,
	// then what the website itself says (auto-condensed pages + posts) after it.
	$o['company_knowledge'] = bp_chat_company_knowledge( $o );
	if ( function_exists( 'bp_chat_site_knowledge_block' ) && ( $sk = bp_chat_site_knowledge_block() ) !== '' ) $o['company_knowledge'] .= "\n\n" . $sk;

	$system = bp_chat_system_prompt( $o, $customer, 'web' );
	$tools  = bp_chat_info_only( $o ) ? [] : bp_chat_tools();

	// First question = answer only. No lead tools and an explicit per-turn rule,
	// so asking for contact info on the opening reply can't happen.
	$user_turns = count( array_filter( $messages, function ( $m ) { return ( $m['role'] ?? '' ) === 'user'; } ) );
	$turn_note  = '';
	if ( $user_turns <= 1 && $tools ) {
		$tools     = [];
		$turn_note = "This is the visitor's first question. Answer it. Do not offer to connect them or ask for any "
			. "contact details. You may end with one short question about their situation if it fits naturally.";
	}

	// Persist the browser transcript so a handoff to SMS continues seamlessly.
	$conv = bp_chat_conv_get_or_create_by_cid( $cid );
	bp_chat_sync_web_history( (int) $conv['id'], $messages );

	$lead_sent         = false;
	$consent_requested = false;

	$resp = bp_chat_call_claude( $system, $messages, $tools, $turn_note );
	if ( is_wp_error( $resp ) ) return $resp;

	// Tool loop — capped at one round.
	if ( ( $resp['stop_reason'] ?? '' ) === 'tool_use' ) {
		$results = [];
		foreach ( (array) ( $resp['content'] ?? [] ) as $block ) {
			if ( ( $block['type'] ?? '' ) !== 'tool_use' ) continue;
			$results[] = [
				'type'        => 'tool_result',
				'tool_use_id' => $block['id'] ?? '',
				'content'     => bp_chat_handle_tool_block( $block, $customer, $o, $conv, 'web', $lead_sent, $consent_requested ),
			];
		}
		$messages[] = [ 'role' => 'assistant', 'content' => $resp['content'] ];
		$messages[] = [ 'role' => 'user', 'content' => $results ];
		$resp = bp_chat_call_claude( $system, $messages, $tools );
		if ( is_wp_error( $resp ) ) return $resp;
	}

	// Extract the final visible text.
	$reply = '';
	foreach ( (array) ( $resp['content'] ?? [] ) as $block ) {
		if ( ( $block['type'] ?? '' ) === 'text' ) $reply .= $block['text'];
	}
	$reply = trim( $reply );
	if ( $reply === '' ) {
		$reply = bp_chat_info_only( $o )
			? "Sorry, I didn't catch that. Could you ask another way?"
			: "Thanks! Someone from " . ( $customer['name'] ?? 'our team' ) . " will follow up shortly.";
	}

	bp_chat_msg_add( (int) $conv['id'], 'assistant', $reply, 'web' );

	// Catch other visitors' quiet conversations in case WP-Cron isn't firing.
	if ( function_exists( 'bp_chat_transcript_sweep' ) ) bp_chat_transcript_sweep();

	return [ 'reply' => $reply, 'lead_sent' => $lead_sent, 'request_consent' => $consent_requested ];
}

/**
 * The tool set offered to the model — shared by the web and SMS runners so
 * both behave identically.
 */
function bp_chat_tools(): array {
	$tools = [
		[
			'name'        => 'send_lead_to_contractor',
			'description' => "Send the business the visitor's details so they can follow up. "
				. "Call this as soon as you have the visitor's name, at least one way to reach them "
				. "(phone or email), and a clear description of what they need. Include everything "
				. "else you've learned (address or town, timing, details). Do not call it for casual browsers.",
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'customer_name'  => [ 'type' => 'string', 'description' => "Visitor's name." ],
					'customer_email' => [ 'type' => 'string', 'description' => "Visitor's email address." ],
					'customer_phone' => [ 'type' => 'string', 'description' => "Best callback phone number." ],
					'problem_summary'=> [ 'type' => 'string', 'description' => "Plain summary of what they need." ],
					'urgency'        => [ 'type' => 'string', 'description' => "How urgent (e.g. emergency, soon, flexible)." ],
					'service_area'   => [ 'type' => 'string', 'description' => "City/area or address, if given." ],
				],
				'required' => [ 'customer_name', 'problem_summary' ],
			],
		],
	];
	if ( ! bp_chat_texts_on() ) return $tools; // email-only: no SMS opt-in tool

	$tools[] =
		[
			'name'        => 'request_text_consent',
			'description' => "Ask the visitor to opt in to SMS text messages. Call this ONLY after the visitor "
				. "has agreed to be texted AND you have their name, email, and a real mobile number. This does NOT "
				. "send a text — it shows the visitor a consent form they must accept first. Do not tell them they "
				. "are signed up until they accept it.",
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'customer_name'  => [ 'type' => 'string', 'description' => "Visitor's name." ],
					'customer_email' => [ 'type' => 'string', 'description' => "Visitor's email address." ],
					'customer_phone' => [ 'type' => 'string', 'description' => "The visitor's mobile number." ],
				],
				'required' => [ 'customer_name', 'customer_email', 'customer_phone' ],
			],
		];
	return $tools;
}

/**
 * Execute one tool_use block and return the tool_result content string.
 * Shared by the web and SMS runners. $conv is updated in place; $lead_sent
 * and $consent_requested are set when those actions fire.
 */
function bp_chat_handle_tool_block( array $block, array $customer, array $o, array &$conv, string $channel, bool &$lead_sent, bool &$consent_requested ): string {
	$name  = $block['name'] ?? '';
	$input = (array) ( $block['input'] ?? [] );

	if ( $name === 'send_lead_to_contractor' ) {
		$email = sanitize_email( (string) ( $input['customer_email'] ?? '' ) );
		$phone = trim( (string) ( $input['customer_phone'] ?? '' ) );
		if ( ! is_email( $email ) && strlen( preg_replace( '/\D/', '', $phone ) ) < 10 ) {
			return 'Not sent yet: you need a phone number or an email address first. Ask for one naturally (one question), then call this again.';
		}

		// Who they are, on the conversation (transcript header, SMS matching).
		if ( ! empty( $conv['id'] ) ) {
			$who = [];
			if ( ! empty( $input['customer_name'] ) ) $who['name']  = sanitize_text_field( (string) $input['customer_name'] );
			if ( is_email( $email ) )                 $who['email'] = $email;
			$e164 = bp_chat_normalize_phone( $phone );
			if ( $e164 !== '' && empty( $conv['phone'] ) ) $who['phone'] = $e164;
			if ( $who ) { bp_chat_conv_update( (int) $conv['id'], $who ); $conv = array_merge( $conv, $who ); }
		}

		$ok = bp_chat_deliver_lead( $input, (string) ( $conv['cid'] ?? '' ), $customer, $o );
		if ( $ok && ! empty( $conv['id'] ) ) bp_chat_conv_update( (int) $conv['id'], [ 'lead_sent_at' => current_time( 'mysql' ) ] );
		$lead_sent = $lead_sent || $ok;
		if ( ! $ok ) {
			return 'Could not deliver the lead right now; ask the visitor to call the listed phone number.';
		}
		if ( ! bp_chat_texts_on( $o ) ) return 'Lead delivered by email.';

		// Compliance safety net: once we have a lead with a usable mobile number,
		// ALWAYS surface the SMS consent card (web only) — don't depend on the
		// model choosing to call request_text_consent. Guarded so it offers once
		// per conversation and never after the visitor has already opted in.
		$offered = bp_chat_offer_text_consent( $conv, $input, $channel, $consent_requested );
		return $offered
			? 'Lead delivered. An SMS opt-in form is now being shown to the visitor — invite them to accept it if they want updates by text. Do NOT say they are signed up for texts until they accept it.'
			: 'Lead delivered to the contractor.';
	}

	if ( $name === 'request_text_consent' ) {
		$phone = bp_chat_normalize_phone( (string) ( $input['customer_phone'] ?? '' ) );
		if ( $phone === '' ) return 'That phone number was not valid — ask for a 10-digit US mobile number.';
		if ( ( $conv['channel'] ?? 'web' ) === 'sms' ) return 'Already connected by text with this visitor.';

		if ( ! empty( $input['customer_email'] ) && ! empty( $conv['id'] ) ) {
			bp_chat_conv_update( (int) $conv['id'], [ 'email' => sanitize_email( (string) $input['customer_email'] ) ] );
		}
		// Visitor explicitly asked to be texted — force the card even if the lead
		// path already auto-offered it earlier in this conversation.
		bp_chat_offer_text_consent( $conv, $input, $channel, $consent_requested, true );
		return 'Consent form shown to the visitor. Wait for them to accept it — do NOT say they are signed up or that you have texted them yet. Briefly let them know a quick confirmation will pop up to approve.';
	}

	return 'Unknown tool.';
}

/**
 * Stash opt-in details server-side and flag the widget to show the SMS consent
 * card. The visitor's "Yes" tap on that card is the A2P-verifiable opt-in — no
 * text is sent before it. Returns true if the card will be shown.
 *
 * Web channel only (there's no widget on the SMS side). Offers once per
 * conversation and never after the visitor has already opted in, unless $force
 * is set (used when the visitor explicitly asks to be texted).
 */
function bp_chat_offer_text_consent( array $conv, array $input, string $channel, bool &$consent_requested, bool $force = false ): bool {
	if ( $channel !== 'web' ) return false;
	if ( ( $conv['channel'] ?? 'web' ) === 'sms' ) return false;
	if ( ! empty( $conv['consent_at'] ) ) return false; // already opted in

	$cid   = (string) ( $conv['cid'] ?? '' );
	$phone = bp_chat_normalize_phone( (string) ( $input['customer_phone'] ?? '' ) );
	if ( $cid === '' || $phone === '' ) return false;
	if ( ! $force && get_transient( 'bp_chat_offered_' . $cid ) ) return false;

	set_transient( 'bp_chat_pending_' . $cid, [
		'name'  => (string) ( $input['customer_name']  ?? ( $conv['name']  ?? '' ) ),
		'email' => sanitize_email( (string) ( $input['customer_email'] ?? ( $conv['email'] ?? '' ) ) ),
		'phone' => $phone,
	], HOUR_IN_SECONDS );
	set_transient( 'bp_chat_offered_' . $cid, 1, 6 * HOUR_IN_SECONDS );

	$consent_requested = true;
	return true;
}

/**
 * Begin the SMS thread once consent is confirmed: flip the conversation to the
 * SMS channel and send the opening text. Shared by the consent endpoint.
 * Returns true if the opening SMS sent.
 */
function bp_chat_begin_text_thread( array &$conv, array $customer, string $raw_phone, string $name ): bool {
	$phone = bp_chat_normalize_phone( $raw_phone );
	if ( $phone === '' ) return false;
	if ( ( $conv['channel'] ?? 'web' ) === 'sms' ) return true; // already texting

	$name = $name !== '' ? $name : (string) ( $conv['name'] ?? '' );
	bp_chat_conv_update( (int) $conv['id'], [
		'phone'   => $phone,
		'name'    => $name,
		'channel' => 'sms',
	] );
	$conv['channel'] = 'sms';
	$conv['phone']   = $phone;
	$conv['name']    = $name;

	$opening = bp_chat_text_opening( $customer, $name );
	$ok = bp_chat_send_sms( $phone, $opening );
	if ( $ok ) bp_chat_msg_add( (int) $conv['id'], 'assistant', $opening, 'sms' );

	// Hand this conversation to the contractor: make it the active relay target
	// and text them the chat so far, so they can take over whenever they want.
	// (The AI keeps covering the customer until the contractor's first reply.)
	bp_chat_active_conv_set( (int) $conv['id'] );
	$label      = bp_chat_conv_label( $conv );
	$transcript = bp_chat_transcript_text( (int) $conv['id'], 20, 1300 );  // cap leaves ~200 chars for the fixed note text, safely under Twilio's 1600 body limit
	$note       = "New text lead: {$label} ({$phone}).";
	if ( $transcript !== '' ) $note .= "\n\nChat so far:\n{$transcript}";
	$note .= "\n\nThey'll text you here. Reply to take over and I'll keep helping until you do.";
	bp_chat_broadcast_to_contractors( $note, bp_chat_config() );

	return $ok;
}

/**
 * One round-trip to the Anthropic Messages API. Returns the decoded
 * response array, or WP_Error. The system prompt is sent as a single
 * cache_control'd block so repeated turns read it from cache.
 */
function bp_chat_call_claude( string $system, array $messages, array $tools, string $turn_note = '' ) {
	$body = [
		'model'      => bp_chat_model(),
		'max_tokens' => 1024,
		'system'     => [ [
			'type'          => 'text',
			'text'          => $system,
			'cache_control' => [ 'type' => 'ephemeral' ],
		] ],
		'messages' => $messages,
	];
	if ( $tools ) $body['tools'] = $tools;
	// Per-turn rule in its own uncached block, after the cached prompt.
	if ( $turn_note !== '' ) $body['system'][] = [ 'type' => 'text', 'text' => $turn_note ];

	// `effort` is Opus/Sonnet-only — it errors on Haiku. Low effort keeps the
	// chat snappy and cheap; the task is light qualification, not deep reasoning.
	if ( bp_chat_is_opus() ) {
		$body['output_config'] = [ 'effort' => 'low' ];
		// Thinking is omitted (default) for latency; tell Opus to answer directly
		// so no reasoning leaks into the visible reply.
		$body['system'][0]['text'] .= "\n\nRespond only with your reply to the visitor — no internal reasoning or meta-commentary.";
	}

	$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
		'timeout' => 30,
		'headers' => [
			'Content-Type'      => 'application/json',
			'x-api-key'         => bp_chat_api_key(),
			'anthropic-version' => '2023-06-01',
		],
		'body' => wp_json_encode( $body ),
	] );

	if ( is_wp_error( $response ) ) return $response;

	$status  = wp_remote_retrieve_response_code( $response );
	$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( $status !== 200 || ! is_array( $decoded ) ) {
		$msg = $decoded['error']['message'] ?? ( 'HTTP ' . $status );
		return new WP_Error( 'api_error', "Anthropic API error ($status): $msg" );
	}

	return $decoded;
}


/*--------------------------------------------------------------
# Lead Handoff (Twilio SMS)
--------------------------------------------------------------*/

/**
 * Format + send the lead SMS, guarding against a duplicate send for
 * the same conversation. Returns true on a successful (or already-sent)
 * delivery, false on failure.
 */
function bp_chat_deliver_lead( array $lead, string $cid, array $customer, array $o ): bool {
	// Dedupe: only one lead per conversation.
	$sent_key = $cid ? ( 'bp_chat_sent_' . $cid ) : '';
	if ( $sent_key && get_transient( $sent_key ) ) return true;

	$ok = false;
	if ( bp_chat_emails_on( $o ) ) $ok = bp_chat_email_lead( $lead, $cid, $customer, $o ) || $ok;
	if ( bp_chat_texts_on( $o ) )  $ok = bp_chat_text_lead( $lead, $cid, $customer, $o ) || $ok;

	if ( $ok && $sent_key ) set_transient( $sent_key, 1, 6 * HOUR_IN_SECONDS );
	return $ok;
}

/**
 * The lead as an email: who, how to reach them, what they need, then the chat so
 * far. Reply-To = the visitor, so the business can answer straight from the inbox.
 */
function bp_chat_email_lead( array $lead, string $cid, array $customer, array $o ): bool {
	$to = bp_chat_lead_emails( $o );
	if ( ! $to ) return false;

	$name  = trim( (string) ( $lead['customer_name'] ?? '' ) ) ?: 'Website visitor';
	$email = sanitize_email( (string) ( $lead['customer_email'] ?? '' ) );
	$phone = trim( (string) ( $lead['customer_phone'] ?? '' ) );

	$rows = [ 'Name' => esc_html( $name ) ];
	if ( $phone !== '' )      $rows['Phone']   = bp_chat_phone_html( $phone );
	if ( is_email( $email ) ) $rows['Email']   = '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>';
	if ( ! empty( $lead['problem_summary'] ) ) $rows['Needs']   = nl2br( esc_html( (string) $lead['problem_summary'] ) );
	if ( ! empty( $lead['service_area'] ) )    $rows['Where']   = esc_html( (string) $lead['service_area'] );
	if ( ! empty( $lead['urgency'] ) )         $rows['Urgency'] = esc_html( (string) $lead['urgency'] );

	$h  = '<div style="font-family:Arial,sans-serif; font-size:15px; color:#222; max-width:680px;">';
	$h .= '<p style="margin:0 0 14px;">A visitor asked to be contacted through the chat on your website.</p>';
	$h .= '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse; margin-bottom:18px;">';
	foreach ( $rows as $label => $value ) {
		$h .= '<tr><td style="font-weight:bold; vertical-align:top; padding-right:18px; white-space:nowrap;">' . esc_html( $label ) . '</td><td>' . $value . '</td></tr>';
	}
	$h .= '</table>';
	if ( $cid !== '' && function_exists( 'bp_chat_conv_rows' ) ) {
		$conv = bp_chat_conv_get_or_create_by_cid( $cid );
		$msgs = bp_chat_conv_rows( (int) $conv['id'] );
		if ( $msgs ) $h .= '<p style="margin:0 0 10px; font-weight:bold;">The chat so far</p>' . bp_chat_transcript_html( $msgs, 0, $name === 'Website visitor' ? '' : $name );
	}
	$h .= '</div>';

	$summary = trim( (string) ( $lead['problem_summary'] ?? '' ) );
	if ( mb_strlen( $summary ) > 60 ) $summary = mb_substr( $summary, 0, 57 ) . '…';
	$subject = 'New website lead: ' . $name . ( $summary !== '' ? ' — ' . $summary : '' );

	$headers = [ 'Content-Type: text/html; charset=UTF-8' ];
	if ( function_exists( 'bp_chat_email_from' ) ) $headers[] = bp_chat_email_from();
	if ( is_email( $email ) ) $headers[] = 'Reply-To: ' . $name . ' <' . $email . '>';
	// copy_me (default on) covers lead emails too, same as transcripts.
	if ( function_exists( 'bp_chat_copy_me' ) && bp_chat_copy_me( $o ) && ! in_array( 'email@bp-webdev.com', $to, true ) ) $headers[] = 'Bcc: email@bp-webdev.com';

	$ok = wp_mail( $to, $subject, $h, $headers );
	if ( ! $ok ) error_log( 'BP CHAT lead email failed (' . implode( ', ', $to ) . ')' );
	return (bool) $ok;
}

/** The lead as a text to the business's notification number(s). */
function bp_chat_text_lead( array $lead, string $cid, array $customer, array $o ): bool {
	$company = bp_decode_text( $customer['name'] ?? get_bloginfo( 'name' ) );

	$lines   = [];
	$lines[] = "New lead from your {$company} website:";
	$lines[] = trim( ( $lead['customer_name'] ?? 'Customer' ) . ' - ' . ( ( $lead['customer_phone'] ?? '' ) ?: 'no number given' ) );
	if ( ! empty( $lead['customer_email'] ) )  $lines[] = $lead['customer_email'];
	if ( ! empty( $lead['problem_summary'] ) ) $lines[] = $lead['problem_summary'];
	if ( ! empty( $lead['urgency'] ) )         $lines[] = 'Urgency: ' . $lead['urgency'];
	if ( ! empty( $lead['service_area'] ) )    $lines[] = 'Area: ' . $lead['service_area'];
	$lines[] = 'Call them back.';

	// Include the recent conversation so you have context even on a call-back
	// lead that never opted into text.
	if ( $cid !== '' ) {
		$lead_conv  = bp_chat_conv_get_or_create_by_cid( $cid );
		$transcript = bp_chat_transcript_text( (int) $lead_conv['id'], 20, 1100 );
		if ( $transcript !== '' ) {
			$lines[] = '';
			$lines[] = 'Chat so far:';
			$lines[] = $transcript;
		}
	}

	return bp_chat_broadcast_to_contractors( implode( "\n", $lines ), $o );
}

/**
 * Send a single SMS via the site's Twilio subaccount. Credentials are
 * resolved by bp_chat_twilio() (wp-config constant → site_option).
 * Returns true on a 2xx from Twilio.
 */
function bp_chat_send_sms( string $to, string $message ): bool {
	$sid   = bp_chat_twilio( 'sid' );
	$token = bp_chat_twilio( 'token' );
	if ( ! $sid || ! $token || ! $to ) return false;

	$body = [ 'To' => $to, 'Body' => $message ];

	// Prefer sending through the Messaging Service (`twilio_messaging_sid`,
	// MG…) — it attributes traffic to the registered A2P campaign, which is
	// Twilio's recommended path and generally improves deliverability. Fall
	// back to a bare From number when no Messaging Service is configured, so
	// existing sites keep working untouched.
	$msg_sid = bp_chat_twilio( 'messaging_sid' );
	$from    = bp_chat_twilio( 'number' );
	if ( $msg_sid !== '' ) {
		$body['MessagingServiceSid'] = $msg_sid;
	} elseif ( $from !== '' ) {
		$body['From'] = $from;
	} else {
		return false;
	}

	$response = wp_remote_post(
		'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode( $sid ) . '/Messages.json',
		[
			'timeout' => 20,
			'headers' => [ 'Authorization' => 'Basic ' . base64_encode( "$sid:$token" ) ],
			'body'    => $body,
		]
	);

	if ( is_wp_error( $response ) ) {
		error_log( 'BP CHAT Twilio error: ' . $response->get_error_message() );
		return false;
	}

	$status = wp_remote_retrieve_response_code( $response );
	if ( $status < 200 || $status >= 300 ) {
		error_log( 'BP CHAT Twilio HTTP ' . $status . ': ' . wp_remote_retrieve_body( $response ) );
		// 21610 = the recipient replied STOP. Let opt-in lists (Site Pulse alerts) switch themselves off.
		$err = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( (int) ( $err['code'] ?? 0 ) === 21610 ) do_action( 'bp_sms_recipient_unsubscribed', $to );
		return false;
	}
	return true;
}
