<?php
require_once get_template_directory() . '/prompts/prompts-site-pulse.php';
require_once get_template_directory() . '/includes/includes-site-pulse-modules.php';
require_once get_template_directory() . '/includes/includes-site-pulse-reviews.php';
require_once get_template_directory() . '/includes/includes-site-pulse-brightlocal.php';
require_once get_template_directory() . '/includes/includes-site-pulse-agency-reviews.php';
require_once get_template_directory() . '/includes/includes-site-pulse-fleet.php';
require_once get_template_directory() . '/includes/includes-site-pulse-ask.php';
require_once get_template_directory() . '/includes/includes-site-pulse-surveys.php';
require_once get_template_directory() . '/includes/includes-site-pulse-import.php';
require_once get_template_directory() . '/includes/includes-site-pulse-card-import.php';
require_once get_template_directory() . '/includes/includes-site-pulse-messages.php';
require_once get_template_directory() . '/includes/includes-site-pulse-messages-hub.php';
require_once get_template_directory() . '/includes/includes-site-pulse-notes.php';
require_once get_template_directory() . '/includes/includes-site-pulse-sms-nudge.php';
require_once get_template_directory() . '/includes/includes-site-pulse-push.php';
require_once get_template_directory() . '/includes/includes-site-pulse-pwa.php';
require_once get_template_directory() . '/includes/includes-site-pulse-customer-connect.php';
require_once get_template_directory() . '/includes/includes-site-pulse-directory.php';
require_once get_template_directory() . '/includes/includes-site-pulse-emails.php';
require_once get_template_directory() . '/includes/includes-site-pulse-customer-messages.php';
require_once get_template_directory() . '/includes/includes-site-pulse-booking.php';
require_once get_template_directory() . '/includes/includes-site-pulse-store.php';
require_once get_template_directory() . '/includes/includes-site-pulse-jobsites.php';
require_once get_template_directory() . '/includes/includes-site-pulse-events.php';
require_once get_template_directory() . '/includes/includes-site-pulse-content.php';
require_once get_template_directory() . '/includes/includes-site-pulse-media.php';
require_once get_template_directory() . '/includes/includes-site-pulse-waitlist.php';
require_once get_template_directory() . '/includes/includes-site-pulse-markup.php';
require_once get_template_directory() . '/includes/includes-site-pulse-profile.php';
require_once get_template_directory() . '/includes/includes-site-pulse-notif-prefs.php';
require_once get_template_directory() . '/includes/includes-site-pulse-schedules.php';

/* Battle Plan Web Design - Site Pulse Internal Operations Platform

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Constants & Setup
# Employee Directory — option lists
# Database Schema
# Asset Enqueueing
# User Roles & Capabilities
# Permission Helpers
# Location Helpers
# Report Template Helpers
# Report Submission & Retrieval
# Activity Log
# AJAX Handlers
# Body Class & Auth Guard
--------------------------------------------------------------*/


/*--------------------------------------------------------------
# Constants & Setup
--------------------------------------------------------------*/

define( 'SITE_PULSE_DB_VERSION', '1.67' );

function site_pulse_table( string $name ): string {
	return $GLOBALS['wpdb']->prefix . 'site_pulse_' . $name;
}

function site_pulse_effective_user_id(): int {
	$real_id = get_current_user_id();
	if ( ! site_pulse_is_god( $real_id ) ) return $real_id;
	$impersonate = (int) get_user_meta( $real_id, '_sp_impersonate', true );
	return $impersonate ?: $real_id;
}

function site_pulse_is_impersonating(): bool {
	$real_id = get_current_user_id();
	// Genuinely viewing AS someone else — i.e. the effective user differs from the real one. A god whose
	// impersonation target is themselves (or stale self-meta) is NOT impersonating, so things like
	// marking a thread read on open still work for their own account.
	return $real_id > 0 && site_pulse_effective_user_id() !== $real_id;
}

// "Is the god all-access bypass active right now?" — true only when the real user is a god AND is NOT
// impersonating. Every permission/visibility bypass uses this (not raw is_god) so that while a god is
// viewing-as another user, every gate falls through to that user's real capabilities — the god sees and
// can do EXACTLY what that user can, nothing more. (Stopping impersonation is gated on the real god id
// separately — the god bar and the impersonate handler — so the god can always exit.)
function site_pulse_god_can_override(): bool {
	return site_pulse_is_god( (int) get_current_user_id() ) && ! site_pulse_is_impersonating();
}

function site_pulse_log( string $action, string $description, array $meta = [], int $for_user_id = 0 ): void {
	global $wpdb;
	$actor_id = get_current_user_id();
	// The protected super-admin (battleplanweb — Battle Plan's own operator) is never written to a
	// company's audit trail; only the company's own employees are. Note this is the SUPER-admin, not
	// "any god": a god who is a company employee (e.g. Victor) still logs normally.
	if ( $actor_id && site_pulse_is_superadmin( $actor_id ) ) return;
	// A rich, hand-written log fired this request → the generic auto-logger (below) will stand down so we
	// don't double-record the same action.
	$GLOBALS['sp_activity_logged'] = true;
	$actor    = get_userdata( $actor_id );
	$wpdb->insert(
		site_pulse_table('activity_log'),
		[
			'actor_id'    => $actor_id,
			'actor_name'  => $actor ? $actor->display_name : 'System',
			'for_user_id' => $for_user_id,
			'action'      => substr( $action, 0, 50 ),
			'description' => $description,
			'meta'        => $meta ? wp_json_encode( $meta ) : null,
			'created_at'  => current_time( 'mysql' ),
		],
		[ '%d', '%s', '%d', '%s', '%s', '%s', '%s' ]
	);
}

/*--------------------------------------------------------------
# Audit trail — auto-log every WRITE (create/edit/delete)
--------------------------------------------------------------*/

// Is this AJAX action a WRITE (creates/edits/deletes stored data)? Reads/loads are skipped so the log
// stays a record of changes, not page views. Scoped to the app's own actions.
function site_pulse_action_is_write( string $action ): bool {
	if ( '' === $action ) return false;
	$prefixes = apply_filters( 'site_pulse_activity_prefixes', [ 'site_pulse_', 'schedules_', 'sp_' ] );
	$matched  = false;
	foreach ( $prefixes as $p ) { if ( 0 === strpos( $action, (string) $p ) ) { $matched = true; break; } }
	if ( ! $matched ) return false;
	// Read-only verbs anywhere in the name → not a write.
	if ( preg_match( '/(^|_)(get|load|list|search|fetch|count|poll|preview|export|render|unread|check|refresh|lookup|suggest|calc|estimate)(_|$)/', $action ) ) return false;
	// A few explicit skips: nonce refresh + AI drafting helpers that don't change stored company data.
	$skip = apply_filters( 'site_pulse_activity_skip_actions', [
		'site_pulse_refresh_nonce', 'site_pulse_generate_review_reply', 'site_pulse_ai_chat', 'site_pulse_ai_assistant', 'site_pulse_get_unread_count',
	] );
	return ! in_array( $action, $skip, true );
}

// On any WRITE AJAX request, arm a shutdown logger. It records the action even where the handler doesn't
// log itself — so coverage is complete — but stands down if a richer manual log already fired (dedup) or
// the actor is the protected super-admin.
add_action( 'admin_init', 'site_pulse_activity_autolog_arm' );
function site_pulse_activity_autolog_arm(): void {
	if ( ! wp_doing_ajax() ) return;
	$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
	if ( ! site_pulse_action_is_write( $action ) ) return;
	register_shutdown_function( 'site_pulse_activity_autolog_write', $action );
}

function site_pulse_activity_autolog_write( string $action ): void {
	if ( ! empty( $GLOBALS['sp_activity_logged'] ) ) return; // a manual log already covered this request
	$actor_id = get_current_user_id();
	if ( ! $actor_id || site_pulse_is_superadmin( $actor_id ) ) return;

	// A small snapshot of identifying fields only — never the whole payload (can be large / sensitive).
	$snap = [];
	foreach ( [ 'id', 'entry_id', 'report_id', 'template_id', 'field_id', 'review_id', 'user_id', 'section', 'category', 'store_number', 'location_id' ] as $k ) {
		if ( isset( $_REQUEST[ $k ] ) && ! is_array( $_REQUEST[ $k ] ) && '' !== (string) $_REQUEST[ $k ] ) {
			$snap[ $k ] = substr( sanitize_text_field( wp_unslash( (string) $_REQUEST[ $k ] ) ), 0, 100 );
		}
	}
	// Prettify the action into a readable description: "site_pulse_save_expense" → "Save expense".
	$verb = preg_replace( '/^(site_pulse_|schedules_|sp_)/', '', $action );
	$verb = ucfirst( trim( str_replace( '_', ' ', (string) $verb ) ) );

	global $wpdb;
	$actor = get_userdata( $actor_id );
	$wpdb->insert( site_pulse_table('activity_log'), [
		'actor_id'    => $actor_id,
		'actor_name'  => $actor ? $actor->display_name : 'System',
		'for_user_id' => isset( $snap['user_id'] ) ? (int) $snap['user_id'] : 0,
		'action'      => substr( $action, 0, 50 ),
		'description' => $verb,
		'meta'        => $snap ? wp_json_encode( $snap ) : null,
		'created_at'  => current_time( 'mysql' ),
	], [ '%d', '%s', '%d', '%s', '%s', '%s', '%s' ] );
}

// One-time: give the new "View the activity log" cap a sensible default so the trail is reachable out of
// the box — grant it to every role that can already manage roles or site defaults (system admins /
// owners / admins). God always has it (full catalog). System Admins can then grant/restrict it to anyone
// else via the Grant Permissions bar on the Activity Log page. Idempotent, option-guarded.
function site_pulse_migrate_activity_log_cap(): void {
	if ( get_option( 'sp_activity_log_cap_seeded' ) ) return;
	global $wpdb;
	$tbl   = site_pulse_table( 'roles' );
	$roles = $wpdb->get_results( "SELECT id, capabilities FROM $tbl", ARRAY_A ) ?: [];
	foreach ( $roles as $r ) {
		$caps = json_decode( (string) $r['capabilities'], true );
		if ( ! is_array( $caps ) ) continue;
		if ( ( in_array( 'manage_roles', $caps, true ) || in_array( 'manage_settings', $caps, true ) ) && ! in_array( 'view_activity_log', $caps, true ) ) {
			$caps[] = 'view_activity_log';
			$wpdb->update( $tbl, [ 'capabilities' => wp_json_encode( array_values( $caps ) ) ], [ 'id' => (int) $r['id'] ] );
		}
	}
	update_option( 'sp_activity_log_cap_seeded', '1' );
}

// One-time: purge historical activity_log rows written by the protected super-admin (battleplanweb) —
// these were recorded before the super-admin logging exclusion existed. Future entries are already
// suppressed in site_pulse_log() + the auto-logger, so this only cleans up the back-catalogue. Deletes by
// actor_id (rows where the super-admin was the ACTOR); entries where others acted on the super-admin's
// account (for_user_id) are left as legitimate records. Option-guarded → runs once.
function site_pulse_migrate_purge_superadmin_log(): void {
	if ( get_option( 'sp_activity_log_superadmin_purged' ) ) return;
	global $wpdb;
	$super = get_user_by( 'login', 'battleplanweb' );
	if ( $super ) {
		$wpdb->delete( site_pulse_table('activity_log'), [ 'actor_id' => (int) $super->ID ], [ '%d' ] );
	}
	update_option( 'sp_activity_log_superadmin_purged', '1' );
}

// One-time: give admins/owners the "manage all routed emails" cap so the Routed Emails section is usable
// out of the box (they can see everything + set it up). Individual recipients get "view_routed_emails"
// granted to their role/user by an admin — that's what scopes them to the emails addressed to them. God
// always has both (full catalog). Idempotent, option-guarded.
function site_pulse_migrate_routed_email_caps(): void {
	if ( get_option( 'sp_routed_email_caps_seeded' ) ) return;
	global $wpdb;
	$tbl   = site_pulse_table( 'roles' );
	$roles = $wpdb->get_results( "SELECT id, capabilities FROM $tbl", ARRAY_A ) ?: [];
	foreach ( $roles as $r ) {
		$caps = json_decode( (string) $r['capabilities'], true );
		if ( ! is_array( $caps ) ) continue;
		if ( in_array( 'manage_settings', $caps, true ) && ! in_array( 'manage_routed_emails', $caps, true ) ) {
			$caps[] = 'manage_routed_emails';
			$wpdb->update( $tbl, [ 'capabilities' => wp_json_encode( array_values( $caps ) ) ], [ 'id' => (int) $r['id'] ] );
		}
	}
	update_option( 'sp_routed_email_caps_seeded', '1' );
}

// Retention: keep the audit trail from growing forever. Prunes daily; window is filterable (default ~2y).
add_action( 'site_pulse_prune_activity_log', 'site_pulse_do_prune_activity_log' );
function site_pulse_do_prune_activity_log(): void {
	global $wpdb;
	$days = (int) apply_filters( 'site_pulse_activity_log_retention_days', 730 );
	if ( $days < 1 ) return;
	$cutoff = date( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS );
	$wpdb->query( $wpdb->prepare( "DELETE FROM " . site_pulse_table('activity_log') . " WHERE created_at < %s", $cutoff ) );
}
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'site_pulse_prune_activity_log' ) ) {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'site_pulse_prune_activity_log' );
	}
} );

// The Activity Log viewer (Settings → Activity Log). Filter by user, action, free text, and date range;
// paginated newest-first. Gated on manage_settings.
add_action( 'wp_ajax_site_pulse_admin_get_activity_log', 'site_pulse_ajax_admin_get_activity_log' );
function site_pulse_ajax_admin_get_activity_log(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'view_activity_log' ) ) return;

	global $wpdb;
	$tbl       = site_pulse_table('activity_log');
	$page      = max( 1, (int) ( $_POST['page'] ?? 1 ) );
	$per       = 50;
	$action_f  = sanitize_text_field( wp_unslash( $_POST['action_filter'] ?? '' ) );
	$actor_f   = (int) ( $_POST['actor_filter'] ?? 0 );
	$search    = sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) );
	$date_from = sanitize_text_field( wp_unslash( $_POST['date_from'] ?? '' ) );
	$date_to   = sanitize_text_field( wp_unslash( $_POST['date_to'] ?? '' ) );

	$where = []; $args = [];
	if ( $action_f ) { $where[] = 'action = %s';  $args[] = $action_f; }
	if ( $actor_f )  { $where[] = 'actor_id = %d'; $args[] = $actor_f; }
	if ( $search ) {
		$like    = '%' . $wpdb->esc_like( $search ) . '%';
		$where[] = '(actor_name LIKE %s OR description LIKE %s OR meta LIKE %s)';
		$args[]  = $like; $args[] = $like; $args[] = $like;
	}
	if ( $date_from && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from ) ) { $where[] = 'DATE(created_at) >= %s'; $args[] = $date_from; }
	if ( $date_to   && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) )   { $where[] = 'DATE(created_at) <= %s'; $args[] = $date_to; }

	$where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
	$count_sql = "SELECT COUNT(*) FROM {$tbl} {$where_sql}";
	$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) );

	$offset   = ( $page - 1 ) * $per;
	$data_sql = "SELECT id, actor_id, actor_name, for_user_id, action, description, meta, created_at FROM {$tbl} {$where_sql} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d";
	$rows     = $wpdb->get_results( $wpdb->prepare( $data_sql, array_merge( $args, [ $per, $offset ] ) ), ARRAY_A ) ?: [];
	foreach ( $rows as &$r ) {
		$r['for_user_name'] = ! empty( $r['for_user_id'] ) ? site_pulse_display_name( (int) $r['for_user_id'] ) : '';
	}
	unset( $r );

	// Distinct actions + actors present, to populate the filter dropdowns.
	$actions = $wpdb->get_col( "SELECT DISTINCT action FROM {$tbl} ORDER BY action" ) ?: [];
	$actors  = $wpdb->get_results( "SELECT DISTINCT actor_id, actor_name FROM {$tbl} WHERE actor_id > 0 ORDER BY actor_name", ARRAY_A ) ?: [];

	wp_send_json_success( [
		'rows'    => $rows,
		'total'   => $total,
		'page'    => $page,
		'per'     => $per,
		'actions' => $actions,
		'actors'  => $actors,
	] );
}


/*--------------------------------------------------------------
# Employee Directory — option lists
--------------------------------------------------------------*/

/* The staff directory now lives in the DB (includes-site-pulse-directory.php), NOT in a CPT — the old
   'employees' / 'former-employees' CPTs and their ACF field group have been removed. These three filters
   still feed the directory's Position / Brand / Location dropdowns; each company supplies its own in
   functions-site.php, e.g.:

	add_filter( 'site_pulse_employee_brands', function () {
		return [ 'babes' => "Babe's", 'bubbas' => "Bubba's" ];
	} );

   Empty by default. */
function site_pulse_employee_positions(): array { return apply_filters( 'site_pulse_employee_positions', array() ); }
function site_pulse_employee_brands(): array    { return apply_filters( 'site_pulse_employee_brands', array() ); }
function site_pulse_employee_locations(): array { return apply_filters( 'site_pulse_employee_locations', array() ); }


/*--------------------------------------------------------------
# Database Schema
--------------------------------------------------------------*/

function site_pulse_install_db(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE " . site_pulse_table('locations') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		name varchar(255) NOT NULL,
		location_type varchar(100) NOT NULL DEFAULT '',
		is_store tinyint(1) NOT NULL DEFAULT 1,
		address varchar(255) DEFAULT NULL,
		city varchar(100) DEFAULT NULL,
		state varchar(50) DEFAULT NULL,
		zip varchar(20) DEFAULT NULL,
		phone varchar(30) DEFAULT NULL,
		location_number varchar(50) DEFAULT NULL,
		status varchar(20) NOT NULL DEFAULT 'active',
		display_order tinyint(3) NOT NULL DEFAULT 0,
		meta text DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('roles') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		slug varchar(50) NOT NULL,
		label varchar(100) NOT NULL,
		capabilities text NOT NULL,
		hierarchy_level tinyint(3) NOT NULL DEFAULT 0,
		is_active tinyint(1) NOT NULL DEFAULT 1,
		PRIMARY KEY  (id),
		UNIQUE KEY slug (slug)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('user_profiles') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		role_id int(11) NOT NULL DEFAULT 0,
		location_id int(11) NOT NULL DEFAULT 0,
		supervisor_id int(11) NOT NULL DEFAULT 0,
		mileage_home_location_id int(11) NOT NULL DEFAULT 0,
		employee_id varchar(50) DEFAULT NULL,
		status varchar(20) NOT NULL DEFAULT 'active',
		meta text DEFAULT NULL,
		capability_overrides text DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY user_id (user_id),
		KEY location_id (location_id),
		KEY supervisor_id (supervisor_id),
		KEY role_id (role_id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('employees') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL DEFAULT 0,
		status varchar(20) NOT NULL DEFAULT 'active',
		first_name varchar(100) NOT NULL DEFAULT '',
		last_name varchar(100) NOT NULL DEFAULT '',
		photo_url varchar(255) DEFAULT NULL,
		position varchar(100) DEFAULT NULL,
		brand varchar(100) DEFAULT NULL,
		location varchar(100) DEFAULT NULL,
		email varchar(190) DEFAULT NULL,
		cell_phone varchar(40) DEFAULT NULL,
		sec_phone varchar(40) DEFAULT NULL,
		date_of_birth date DEFAULT NULL,
		date_of_hire date DEFAULT NULL,
		home_address varchar(255) DEFAULT NULL,
		address_city varchar(100) DEFAULT NULL,
		address_zip varchar(20) DEFAULT NULL,
		spouse varchar(150) DEFAULT NULL,
		children varchar(255) DEFAULT NULL,
		hobbies varchar(255) DEFAULT NULL,
		other_info text DEFAULT NULL,
		days_off varchar(100) DEFAULT NULL,
		legacy_post_id int(11) NOT NULL DEFAULT 0,
		display_order int(11) NOT NULL DEFAULT 0,
		meta text DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY status (status),
		KEY user_id (user_id),
		KEY legacy_post_id (legacy_post_id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('emails') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		source_site varchar(190) DEFAULT NULL,
		brand varchar(100) DEFAULT NULL,
		location varchar(100) DEFAULT NULL,
		category varchar(100) DEFAULT NULL,
		customer_name varchar(190) DEFAULT NULL,
		email varchar(190) DEFAULT NULL,
		phone varchar(40) DEFAULT NULL,
		message text DEFAULT NULL,
		page_url varchar(255) DEFAULT NULL,
		status varchar(20) NOT NULL DEFAULT 'new',
		handled_by int(11) NOT NULL DEFAULT 0,
		handled_at datetime DEFAULT NULL,
		source_ip varchar(64) DEFAULT NULL,
		stream varchar(50) DEFAULT NULL,
		to_email varchar(190) DEFAULT NULL,
		subject varchar(255) DEFAULT NULL,
		meta text DEFAULT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY status (status),
		KEY brand (brand),
		KEY location (location),
		KEY category (category),
		KEY stream (stream),
		KEY to_email (to_email)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('report_templates') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		slug varchar(100) NOT NULL,
		name varchar(255) NOT NULL,
		description text DEFAULT NULL,
		frequency varchar(20) NOT NULL DEFAULT 'weekly',
		report_anchor date DEFAULT NULL,
		send_reminders tinyint(1) NOT NULL DEFAULT 0,
		email_on_submit varchar(255) DEFAULT NULL,
		required_role_slug varchar(50) NOT NULL DEFAULT 'manager',
		submit_role_slugs text DEFAULT NULL,
		submit_user_ids text DEFAULT NULL,
		view_role_slugs text DEFAULT NULL,
		view_user_ids text DEFAULT NULL,
		show_header tinyint(1) NOT NULL DEFAULT 1,
		header_items text DEFAULT NULL,
		is_active tinyint(1) NOT NULL DEFAULT 1,
		display_order tinyint(3) NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY slug (slug)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('report_fields') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		template_id int(11) NOT NULL,
		field_key varchar(100) NOT NULL,
		label varchar(255) NOT NULL,
		field_type varchar(50) NOT NULL DEFAULT 'textarea',
		options text DEFAULT NULL,
		option_source varchar(50) DEFAULT NULL,
		placeholder varchar(255) DEFAULT NULL,
		is_required tinyint(1) NOT NULL DEFAULT 0,
		display_order tinyint(3) NOT NULL DEFAULT 0,
		section varchar(100) DEFAULT NULL,
		help_text text DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY template_field (template_id, field_key),
		KEY template_id (template_id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('reports') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		template_id int(11) NOT NULL,
		user_id int(11) NOT NULL,
		location_id int(11) NOT NULL,
		report_period_start date NOT NULL,
		report_period_end date NOT NULL,
		status varchar(20) NOT NULL DEFAULT 'draft',
		submitted_at datetime DEFAULT NULL,
		reviewed_by int(11) DEFAULT NULL,
		reviewed_at datetime DEFAULT NULL,
		review_notes text DEFAULT NULL,
		ai_digest text DEFAULT NULL,
		ai_digest_at datetime DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY user_id (user_id),
		KEY location_id (location_id),
		KEY template_id (template_id),
		KEY status (status),
		KEY period (report_period_start, report_period_end)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('report_answers') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		report_id int(11) NOT NULL,
		field_id int(11) NOT NULL,
		field_key varchar(100) NOT NULL,
		answer_text text DEFAULT NULL,
		answer_numeric decimal(12,2) DEFAULT NULL,
		answer_json text DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY report_field (report_id, field_id),
		KEY report_id (report_id),
		KEY field_key (field_key)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('config') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		config_key varchar(100) NOT NULL,
		config_value longtext DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY config_key (config_key)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('activity_log') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		actor_id int(11) NOT NULL,
		actor_name varchar(255) NOT NULL,
		for_user_id int(11) NOT NULL DEFAULT 0,
		action varchar(50) NOT NULL,
		description text NOT NULL,
		meta text DEFAULT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY actor_idx (actor_id),
		KEY action_idx (action),
		KEY created_idx (created_at)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('notifications') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		type varchar(50) NOT NULL,
		related_id int(11) DEFAULT NULL,
		related_type varchar(50) DEFAULT NULL,
		message text NOT NULL,
		is_read tinyint(1) NOT NULL DEFAULT 0,
		is_archived tinyint(1) NOT NULL DEFAULT 0,
		on_dashboard tinyint(1) NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY user_notifications (user_id, is_read, is_archived)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('messages') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		conversation_id int(11) NOT NULL DEFAULT 0,
		sender_id int(11) NOT NULL,
		recipient_id int(11) NOT NULL,
		body text NOT NULL,
		is_read tinyint(1) NOT NULL DEFAULT 0,
		edited tinyint(1) NOT NULL DEFAULT 0,
		attach_url varchar(255) DEFAULT NULL,
		attach_name varchar(255) DEFAULT NULL,
		attach_mime varchar(100) DEFAULT NULL,
		action_created tinyint(1) NOT NULL DEFAULT 0,
		reply_to_id int(11) NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		remote_id int(11) DEFAULT NULL,
		PRIMARY KEY  (id),
		KEY conversation (sender_id, recipient_id),
		KEY conv (conversation_id),
		KEY inbox (recipient_id, is_read),
		UNIQUE KEY conv_remote (conversation_id,remote_id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('conversations') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		is_group tinyint(1) NOT NULL DEFAULT 0,
		title varchar(255) DEFAULT NULL,
		created_by int(11) NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		remote_site varchar(100) DEFAULT NULL,
		remote_id int(11) NOT NULL DEFAULT 0,
		hub_synced_id int(11) NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		KEY remote (remote_site,remote_id)
	) $charset;";

	// Hub only (bp-webdev.com): people on client sites who appear in its mirrored conversations. They are
	// not users here; messages refer to them by the NEGATIVE of this id (includes-site-pulse-messages-hub.php).
	$sql .= "CREATE TABLE " . site_pulse_table('msg_remote_people') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		site_key varchar(100) NOT NULL,
		remote_user_id int(11) NOT NULL,
		name varchar(190) NOT NULL DEFAULT '',
		photo varchar(255) NOT NULL DEFAULT '',
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY site_user (site_key,remote_user_id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('conversation_participants') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		conversation_id int(11) NOT NULL,
		user_id int(11) NOT NULL,
		last_read_message_id int(11) NOT NULL DEFAULT 0,
		seen_message_id int(11) NOT NULL DEFAULT 0,
		seen_at datetime DEFAULT NULL,
		hidden_at datetime DEFAULT NULL,
		sms_nudged_message_id int(11) NOT NULL DEFAULT 0,
		sms_nudged_at datetime DEFAULT NULL,
		joined_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY convo_user (conversation_id, user_id),
		KEY user_convos (user_id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('sms_queue') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		event varchar(64) NOT NULL DEFAULT '',
		message text DEFAULT NULL,
		link varchar(255) DEFAULT NULL,
		created_at datetime NOT NULL,
		sent_at datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		KEY user_pending (user_id, sent_at)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('push_subscriptions') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		endpoint varchar(500) NOT NULL,
		endpoint_hash char(64) NOT NULL,
		p256dh varchar(255) DEFAULT NULL,
		auth varchar(255) DEFAULT NULL,
		ua varchar(255) DEFAULT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY endpoint_hash (endpoint_hash),
		KEY user_id (user_id)
	) $charset;";

	// Google reviews, accumulated from the GBP hub (one row per Google reviewId). Lets the panel build
	// up the full back-catalog via "Load older" instead of re-pulling the newest snapshot each time.
	$sql .= "CREATE TABLE " . site_pulse_table('reviews') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		review_id varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
		reviewer varchar(255) DEFAULT NULL,
		photo varchar(500) DEFAULT NULL,
		star_rating tinyint(1) NOT NULL DEFAULT 0,
		comment text DEFAULT NULL,
		create_time datetime DEFAULT NULL,
		update_time datetime DEFAULT NULL,
		reply_comment text DEFAULT NULL,
		reply_time datetime DEFAULT NULL,
		reply_by bigint(20) DEFAULT NULL,
		notes text DEFAULT NULL,
		closed_at datetime DEFAULT NULL,
		closed_by bigint(20) DEFAULT NULL,
		tags text DEFAULT NULL,
		tagged_at datetime DEFAULT NULL,
		location varchar(255) DEFAULT NULL,
		store varchar(255) DEFAULT NULL,
		brand varchar(255) DEFAULT NULL,
		source varchar(20) NOT NULL DEFAULT 'google',
		synced_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY review_id (review_id),
		KEY star_rating (star_rating),
		KEY create_time (create_time),
		KEY update_time (update_time),
		KEY location (location),
		KEY store (store),
		KEY brand (brand),
		KEY source (source)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('action_items') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		report_id int(11) NOT NULL,
		user_id int(11) NOT NULL,
		created_by int(11) NOT NULL DEFAULT 0,
		location_id int(11) NOT NULL DEFAULT 0,
		category varchar(100) DEFAULT NULL,
		project varchar(100) NOT NULL DEFAULT '',
		description text NOT NULL,
		priority varchar(20) NOT NULL DEFAULT 'medium',
		status varchar(20) NOT NULL DEFAULT 'open',
		due_date date DEFAULT NULL,
		resolved_at datetime DEFAULT NULL,
		resolved_by int(11) DEFAULT NULL,
		resolution_note text DEFAULT NULL,
		meta text DEFAULT NULL,
		group_id varchar(32) DEFAULT NULL,
		display_order int(11) NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY user_id (user_id),
		KEY report_id (report_id),
		KEY status (status),
		KEY location_id (location_id),
		KEY group_id (group_id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('embeddings') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		entity_type varchar(50) NOT NULL,
		entity_id int(11) NOT NULL,
		content_hash varchar(64) NOT NULL,
		embedding longtext NOT NULL,
		model varchar(100) NOT NULL DEFAULT '',
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY entity (entity_type, entity_id),
		KEY content_hash (content_hash)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('mileage_locations') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		name varchar(255) NOT NULL,
		address varchar(500) DEFAULT NULL,
		lat decimal(10,7) DEFAULT NULL,
		lng decimal(10,7) DEFAULT NULL,
		location_type varchar(50) NOT NULL DEFAULT 'vendor',
		is_private tinyint(1) NOT NULL DEFAULT 0,
		category varchar(50) DEFAULT NULL,
		code varchar(50) DEFAULT NULL,
		is_business tinyint(1) NOT NULL DEFAULT 1,
		is_active tinyint(1) NOT NULL DEFAULT 1,
		notes text DEFAULT NULL,
		pinned_purposes text DEFAULT NULL,
		marker_icon varchar(500) DEFAULT NULL,
		site_pulse_location_id int(11) DEFAULT NULL,
		status varchar(20) NOT NULL DEFAULT 'pending',
		created_by int(11) NOT NULL DEFAULT 0,
		approved_by int(11) DEFAULT NULL,
		approved_at datetime DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY status (status),
		KEY created_by (created_by)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('mileage_distances') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		from_id int(11) NOT NULL,
		to_id int(11) NOT NULL,
		miles decimal(8,2) NOT NULL,
		source varchar(20) NOT NULL DEFAULT 'api',
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY pair (from_id, to_id)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('mileage_entries') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		entry_date date NOT NULL,
		total_miles decimal(10,2) NOT NULL DEFAULT 0,
		reimbursement_amount decimal(10,2) NOT NULL DEFAULT 0,
		total_tolls decimal(10,2) NOT NULL DEFAULT 0,
		total_trailer decimal(10,2) NOT NULL DEFAULT 0,
		rate_used decimal(6,4) DEFAULT NULL,
		auto_return_home tinyint(1) NOT NULL DEFAULT 1,
		notes text DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY user_date (user_id, entry_date)
	) $charset;";

	$sql .= "CREATE TABLE " . site_pulse_table('mileage_legs') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		entry_id int(11) NOT NULL,
		leg_order tinyint(3) NOT NULL DEFAULT 0,
		from_location_id int(11) NOT NULL,
		to_location_id int(11) NOT NULL,
		miles decimal(8,2) DEFAULT NULL,
		miles_adjust decimal(8,2) DEFAULT NULL,
		miles_adjust_reason varchar(255) DEFAULT NULL,
		purpose varchar(255) DEFAULT NULL,
		charge_to varchar(50) DEFAULT NULL,
		note text DEFAULT NULL,
		has_toll tinyint(1) NOT NULL DEFAULT 0,
		toll_cost decimal(8,2) DEFAULT NULL,
		toll_estimate decimal(8,2) DEFAULT NULL,
		has_trailer tinyint(1) NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY entry_id (entry_id),
		KEY from_loc (from_location_id),
		KEY to_loc (to_location_id)
	) $charset;";

	// Toll reconciliation — directional route/plaza matrix (lazy TollGuru/Routes cache).
	// One row per (from → to) direction. Distances live in mileage_distances (symmetric);
	// polylines/plaza sequences are directional, so they live here instead.
	$sql .= "CREATE TABLE " . site_pulse_table('mileage_toll_routes') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		from_location_id int(11) NOT NULL,
		to_location_id int(11) NOT NULL,
		variant_index tinyint(3) NOT NULL DEFAULT 1,
		variant_label varchar(255) DEFAULT NULL,
		is_primary tinyint(1) NOT NULL DEFAULT 1,
		polyline longtext DEFAULT NULL,
		plaza_sequence longtext DEFAULT NULL,
		total_typical_cost decimal(8,2) DEFAULT NULL,
		tag_cost decimal(8,2) DEFAULT NULL,
		cash_cost decimal(8,2) DEFAULT NULL,
		toll_computed_at datetime DEFAULT NULL,
		plaza_count tinyint(3) NOT NULL DEFAULT 0,
		source varchar(20) NOT NULL DEFAULT 'google',
		use_count int(11) NOT NULL DEFAULT 0,
		last_used_date date DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY direction (from_location_id, to_location_id)
	) $charset;";

	// Toll reconciliation — one imported NTTA bill per user per billing period.
	$sql .= "CREATE TABLE " . site_pulse_table('mileage_toll_bills') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		period_start date DEFAULT NULL,
		period_end date DEFAULT NULL,
		plate varchar(50) DEFAULT NULL,
		toll_tag_id varchar(50) DEFAULT NULL,
		file_name varchar(255) DEFAULT NULL,
		txn_count int(11) NOT NULL DEFAULT 0,
		status varchar(20) NOT NULL DEFAULT 'pending_review',
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY user_period (user_id, period_start)
	) $charset;";

	// Toll reconciliation — one row per NTTA transaction line, with its allocation decision.
	$sql .= "CREATE TABLE " . site_pulse_table('mileage_toll_transactions') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		bill_id int(11) NOT NULL,
		user_id int(11) NOT NULL,
		txn_external_id varchar(50) DEFAULT NULL,
		txn_datetime datetime DEFAULT NULL,
		road varchar(255) DEFAULT NULL,
		gantry varchar(255) DEFAULT NULL,
		internal_code_prefix varchar(100) DEFAULT NULL,
		amount decimal(8,2) NOT NULL DEFAULT 0,
		plaza_lat decimal(10,7) DEFAULT NULL,
		plaza_lng decimal(10,7) DEFAULT NULL,
		allocation_status varchar(20) NOT NULL DEFAULT 'unprocessed',
		allocation_entry_id int(11) DEFAULT NULL,
		allocation_leg_id int(11) DEFAULT NULL,
		allocation_confidence decimal(4,3) DEFAULT NULL,
		allocation_note varchar(255) DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY bill_id (bill_id),
		KEY user_id (user_id),
		KEY allocation_status (allocation_status)
	) $charset;";

	// Expense report — general line items for sections B–F of the reimbursement form. One row
	// per line item; the `section` column decides which other columns are meaningful (e.g.
	// section B uses category/description/amount; C/D add place/business_purpose/attendees).
	$sql .= "CREATE TABLE " . site_pulse_table('expenses') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		section varchar(2) NOT NULL,
		expense_date date NOT NULL,
		category varchar(40) DEFAULT NULL,
		description text DEFAULT NULL,
		place varchar(255) DEFAULT NULL,
		business_purpose varchar(255) DEFAULT NULL,
		attendees varchar(255) DEFAULT NULL,
		store_number varchar(40) DEFAULT NULL,
		account_code varchar(20) DEFAULT NULL,
		amount decimal(10,2) NOT NULL DEFAULT 0,
		receipt_path varchar(255) DEFAULT NULL,
		meal_type varchar(20) DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY user_section (user_id, section),
		KEY user_date (user_id, expense_date)
	) $charset;";

	// Expense report SUBMISSIONS — one row per (employee, pay period) once they hit "Submit for
	// Approval". This is the approval/audit entity (the expense line items above stay per-line). The
	// frozen PDF is stored in `pdf_base64` at submit time, so approval emails accounting exactly what
	// was reviewed. status: submitted → approved (or rejected, which reopens the period for edits).
	$sql .= "CREATE TABLE " . site_pulse_table('expense_reports') . " (
		id bigint(20) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		period_start date NOT NULL,
		period_end date NOT NULL,
		period_label varchar(80) DEFAULT NULL,
		supervisor_id int(11) NOT NULL DEFAULT 0,
		status varchar(20) NOT NULL DEFAULT 'submitted',
		total_amount decimal(10,2) NOT NULL DEFAULT 0,
		submitted_at datetime DEFAULT NULL,
		approved_at datetime DEFAULT NULL,
		approved_by int(11) NOT NULL DEFAULT 0,
		emailed_at datetime DEFAULT NULL,
		reject_note text DEFAULT NULL,
		pdf_base64 longtext DEFAULT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY user_period (user_id, period_start, period_end),
		KEY supervisor_status (supervisor_id, status),
		KEY status (status)
	) $charset;";

	// Uploaded Forms library — files shared company-wide, organized into repositories
	// (training / kitchen / foh / misc). `file_format` is the auto-detected family (PDF, Word,
	// Excel, Image…); `type_label` is the uploader's manual label (Checklist, Policy…).
	$sql .= "CREATE TABLE " . site_pulse_table('forms') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		name varchar(200) NOT NULL,
		category varchar(20) NOT NULL,
		sub_category varchar(40) DEFAULT NULL,
		type_label varchar(80) DEFAULT NULL,
		file_path varchar(255) NOT NULL,
		file_name varchar(255) DEFAULT NULL,
		file_format varchar(20) DEFAULT NULL,
		file_size int(11) NOT NULL DEFAULT 0,
		uploaded_by int(11) NOT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY category (category),
		KEY uploaded_by (uploaded_by)
	) $charset;";

	// Customer satisfaction surveys forwarded in from the public restaurant sites (cross-site,
	// HMAC-signed — see includes-site-pulse-surveys.php). One row per submission. `ratings` is a
	// JSON map of dimension => 1-5 (dimensions can differ per brand); `avg_rating`/`overall` are
	// denormalized for fast sorting + summary cards. `location` is the customer-picked restaurant.
	// `extra` is a JSON list of [{label, value}] — any question the form asks beyond the fixed
	// columns, so a new survey question flows through with no schema change (DB 1.65).
	$sql .= "CREATE TABLE " . site_pulse_table('surveys') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		location varchar(150) DEFAULT NULL,
		source_site varchar(150) DEFAULT NULL,
		customer_name varchar(150) DEFAULT NULL,
		email varchar(190) DEFAULT NULL,
		phone varchar(40) DEFAULT NULL,
		address varchar(255) DEFAULT NULL,
		city varchar(100) DEFAULT NULL,
		state varchar(50) DEFAULT NULL,
		zip varchar(20) DEFAULT NULL,
		experience varchar(40) DEFAULT NULL,
		visit_date date DEFAULT NULL,
		referral varchar(80) DEFAULT NULL,
		ratings longtext DEFAULT NULL,
		avg_rating decimal(3,2) DEFAULT NULL,
		overall tinyint(4) DEFAULT NULL,
		comments text DEFAULT NULL,
		extra longtext DEFAULT NULL,
		source_ip varchar(60) DEFAULT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY location (location),
		KEY visit_date (visit_date),
		KEY created_at (created_at)
	) $charset;";

	// PER-USER survey archiving — archiving hides a survey from THAT user's list only; everyone
	// else still sees it until they archive it themselves. One row per (user, survey) archived.
	$sql .= "CREATE TABLE " . site_pulse_table('survey_archives') . " (
		id int(11) NOT NULL AUTO_INCREMENT,
		user_id int(11) NOT NULL,
		survey_id int(11) NOT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY user_survey (user_id, survey_id),
		KEY survey_id (survey_id)
	) $charset;";

	dbDelta( $sql );
	update_option( 'site_pulse_db_version', SITE_PULSE_DB_VERSION );
}

add_action( 'init', function() {
	$stored = get_option( 'site_pulse_db_version' );
	if ( $stored !== SITE_PULSE_DB_VERSION ) {
		site_pulse_install_db();
		site_pulse_seed_roles();
	}

	if ( ! get_option( 'site_pulse_seeded' ) ) {
		site_pulse_seed_initial_data();
		update_option( 'site_pulse_seeded', '1' );
	}

	if ( ! get_option( 'site_pulse_mileage_seeded' ) ) {
		site_pulse_seed_mileage_locations();
		update_option( 'site_pulse_mileage_seeded', '1' );
	}

	// One-time schema cleanups (config_value → LONGTEXT; drop the retired alcohol column). These are
	// blocking ALTER TABLE statements. Run ONLY in admin context (wp-admin has far lower concurrency
	// than front-end/AJAX/cron) and set each "done" flag BEFORE running the DDL — so a slow or
	// lock-blocked ALTER is attempted at most once and can never be re-run by every request, which
	// would pile onto the same table lock and hang the whole site (502s). Front-end requests skip this
	// entirely; the cleanups are optional (nothing references the alcohol column, and TEXT still works),
	// so deferring them to the next admin load costs nothing.
	if ( is_admin() ) {
		// config_value TEXT → LONGTEXT (fixes the 64KB truncation of the agency review cache / dismissed list).
		if ( ! get_option( 'site_pulse_config_longtext' ) ) {
			update_option( 'site_pulse_config_longtext', '1' );
			global $wpdb;
			$tbl  = site_pulse_table( 'config' );
			$type = $wpdb->get_var( $wpdb->prepare(
				"SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'config_value'",
				$tbl
			) );
			if ( $type && strtolower( (string) $type ) !== 'longtext' ) {
				$wpdb->query( "ALTER TABLE $tbl MODIFY config_value LONGTEXT DEFAULT NULL" );
			}
		}

		// Drop the retired alcohol-detection column (dbDelta never drops columns, so do it explicitly).
		if ( ! get_option( 'site_pulse_alcohol_flag_dropped' ) ) {
			update_option( 'site_pulse_alcohol_flag_dropped', '1' );
			global $wpdb;
			$tbl = site_pulse_table( 'expenses' );
			$has = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'alcohol_flag'",
				$tbl
			) );
			if ( $has ) $wpdb->query( "ALTER TABLE $tbl DROP COLUMN alcohol_flag" );
		}

		// "Who Submits / Who Views" assignment columns on report_templates. dbDelta can be unreliable
		// adding TEXT columns, and a missing column makes the report INSERT fail silently — so add them
		// explicitly here (report_templates is tiny, so the ALTERs are instant and lock-safe). The flag
		// is only latched once all four are confirmed present.
		if ( ! get_option( 'site_pulse_report_assign_cols' ) ) {
			global $wpdb;
			$tbl = site_pulse_table( 'report_templates' );
			$missing = 0;
			foreach ( [ 'submit_role_slugs', 'submit_user_ids', 'view_role_slugs', 'view_user_ids' ] as $col ) {
				$has = $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
					$tbl, $col
				) );
				if ( ! $has ) { $wpdb->query( "ALTER TABLE $tbl ADD COLUMN $col TEXT DEFAULT NULL" ); $missing++; }
			}
			if ( 0 === $missing ) update_option( 'site_pulse_report_assign_cols', '1' );
		}

		// report_fields.option_source — where a Drop Down field pulls its options from (a live site list
		// like 'stores', or empty for a custom list stored in `options`). Explicit add for dbDelta safety.
		if ( ! get_option( 'site_pulse_field_option_source_col' ) ) {
			global $wpdb;
			$tbl = site_pulse_table( 'report_fields' );
			$has = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'option_source'",
				$tbl
			) );
			if ( ! $has ) $wpdb->query( "ALTER TABLE $tbl ADD COLUMN option_source VARCHAR(50) DEFAULT NULL" );
			else update_option( 'site_pulse_field_option_source_col', '1' );
		}

		// report_templates.show_header — per-report toggle for the Period/Week/Date/Location header strip.
		if ( ! get_option( 'site_pulse_report_show_header_col' ) ) {
			global $wpdb;
			$tbl = site_pulse_table( 'report_templates' );
			$has = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'show_header'",
				$tbl
			) );
			if ( ! $has ) $wpdb->query( "ALTER TABLE $tbl ADD COLUMN show_header TINYINT(1) NOT NULL DEFAULT 1" );
			else update_option( 'site_pulse_report_show_header_col', '1' );
		}

		// report_templates.header_items — WHICH header items a report shows (CSV of keys: each header
		// field's calc, plus date / location / author). NULL = all of them (every report saved before this).
		if ( ! get_option( 'site_pulse_report_header_items_col' ) ) {
			global $wpdb;
			$tbl = site_pulse_table( 'report_templates' );
			$has = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'header_items'",
				$tbl
			) );
			if ( ! $has ) $wpdb->query( "ALTER TABLE $tbl ADD COLUMN header_items TEXT DEFAULT NULL" );
			else update_option( 'site_pulse_report_header_items_col', '1' );
		}
	}

	// One-time: stand up the Supervisor report (independent copy of the GM report) and bring
	// the existing Supervisor role onto the new report-visibility capabilities. Both self-guard
	// with their own option flag, so deleting either later won't resurrect it.
	if ( ! get_option( 'site_pulse_supervisor_report_seeded' ) ) {
		site_pulse_ensure_supervisor_template();
		update_option( 'site_pulse_supervisor_report_seeded', '1' );
	}

	// Nightly Report (a per-store nightly numbers sheet). Restaurant-specific, so it only stands up on
	// installs that opt in: add  add_filter( 'site_pulse_enable_nightly_report', '__return_true' );  in
	// the client's functions-site.php. Gated on the template NOT already existing (idempotent — the seed
	// self-guards on the slug too), so it heals itself the first load AFTER the filter goes live rather
	// than relying on a one-time option flag that could latch before the filter was registered.
	if ( ! site_pulse_has_nightly_template() && apply_filters( 'site_pulse_enable_nightly_report', false ) ) {
		site_pulse_ensure_nightly_template();
	}

	site_pulse_migrate_supervisor_report_caps();
	site_pulse_migrate_retire_legacy_report_caps();
	site_pulse_migrate_report_caps_unified(); // reports → per-report caps (additive; keeps legacy working)
	site_pulse_migrate_survey_caps();
	site_pulse_migrate_split_settings_caps();
	site_pulse_migrate_activity_log_cap();
	site_pulse_migrate_purge_superadmin_log();
	site_pulse_migrate_routed_email_caps();

	// One-time: grant the new directory caps to the tiers that should see it out of the box
	// (owner/admin manage; supervisor view), and import the legacy Employees/Former Employees
	// CPT records into the new directory table. Both self-guard with their own option flag.
	if ( function_exists( 'sp_directory_migrate_caps' ) )  sp_directory_migrate_caps();
	if ( function_exists( 'sp_directory_import_from_cpt' ) ) sp_directory_import_from_cpt();
	if ( function_exists( 'sp_emails_migrate_caps' ) )    sp_emails_migrate_caps();

	// One-time: fold legacy 1:1 messages into the conversation model (group threads). Self-guarded.
	if ( ! get_option( 'site_pulse_msg_convos_migrated' ) && function_exists( 'sp_msg_migrate_to_conversations' ) ) {
		sp_msg_migrate_to_conversations();
		update_option( 'site_pulse_msg_convos_migrated', '1' );
	}

	// One-time: the original store "Manager" tier is now the "GM" (and its report likewise). The
	// seed/template seeders are insert-only, so existing installs need this nudge. Each row is only
	// touched if it still holds the old default text, so a deliberate admin rename is never
	// clobbered. Runs once.
	if ( ! get_option( 'site_pulse_role_gm_relabel' ) ) {
		global $wpdb;
		$wpdb->update( site_pulse_table('roles'), [ 'label' => 'GM' ], [ 'slug' => 'manager', 'label' => 'Manager' ] );
		$wpdb->update( site_pulse_table('report_templates'), [ 'name' => 'GM Bi-Weekly Report' ], [ 'slug' => 'manager-biweekly', 'name' => 'Manager Bi-Weekly Report' ] );
		update_option( 'site_pulse_role_gm_relabel', '1' );
	}

	// One-time: clear every cached force-pw verdict so all users are re-evaluated against the current
	// default password on their next dashboard load. Catches anyone who slipped past the gate while the
	// cache went stale (e.g. password reset to the default via wp-admin). Self-guarded; runs once.
	if ( ! get_option( 'site_pulse_force_pw_recheck_2026' ) ) {
		delete_metadata( 'user', 0, 'site_pulse_force_pw', '', true ); // delete for ALL users in one call
		update_option( 'site_pulse_force_pw_recheck_2026', '1' );
	}

	// One-time: mark every EXISTING user as having completed first login, so the new "all new users must
	// change their password" rule only applies to accounts created from here on (existing users aren't
	// suddenly forced). Anyone created later has no marker → forced until they set their own password.
	if ( ! get_option( 'site_pulse_first_login_backfill' ) ) {
		foreach ( get_users( [ 'fields' => 'ID' ] ) as $uid ) {
			if ( ! get_user_meta( (int) $uid, 'site_pulse_first_login_done', true ) ) {
				update_user_meta( (int) $uid, 'site_pulse_first_login_done', '1' );
			}
		}
		update_option( 'site_pulse_first_login_backfill', '1' );
	}

	// One-time: link EXISTING multi-assignee action items (chat-created siblings: same creator, text, and
	// timestamp, no group yet) so completing one closes everyone's copy — fixing duplicates created before
	// the group_id column existed. Self-guarded; runs once.
	if ( ! get_option( 'site_pulse_action_group_backfill' ) ) {
		global $wpdb;
		$ai_t  = site_pulse_table( 'action_items' );
		$dupes = $wpdb->get_results(
			"SELECT created_by, description, created_at, COUNT(*) AS c
			 FROM $ai_t
			 WHERE ( group_id IS NULL OR group_id = '' ) AND report_id = 0 AND created_by > 0 AND status != 'resolved'
			 GROUP BY created_by, description, created_at
			 HAVING c > 1", ARRAY_A
		);
		foreach ( $dupes ?: [] as $d ) {
			$gid = wp_generate_password( 20, false );
			$wpdb->query( $wpdb->prepare(
				"UPDATE $ai_t SET group_id = %s
				 WHERE ( group_id IS NULL OR group_id = '' ) AND report_id = 0 AND status != 'resolved'
				   AND created_by = %d AND description = %s AND created_at = %s",
				$gid, (int) $d['created_by'], (string) $d['description'], (string) $d['created_at']
			) );
		}
		update_option( 'site_pulse_action_group_backfill', '1' );
	}

	// Make sure the daily mileage-reminder cron exists when enabled (survives restarts).
	if ( site_pulse_get_setting( 'mileage_reminders_enabled', '0' ) === '1' && ! wp_next_scheduled( 'site_pulse_mileage_reminder' ) ) {
		site_pulse_reschedule_mileage_reminder();
	}

	// Daily expense-period reminder cron (always scheduled; it self-gates on period config + the
	// Notifications matrix + pending-user list, so it's a no-op until the submit flow exists).
	if ( ! wp_next_scheduled( 'site_pulse_expense_period_reminder' ) ) {
		wp_schedule_event( strtotime( 'tomorrow 7:00am' ), 'daily', 'site_pulse_expense_period_reminder' );
	}

	// Daily GM/Supervisor report-due reminder cron (self-gates on the Reports schedule settings).
	if ( ! wp_next_scheduled( 'site_pulse_report_due_reminder' ) ) {
		wp_schedule_event( strtotime( 'tomorrow 7:00am' ), 'daily', 'site_pulse_report_due_reminder' );
	}

	// Hourly cron to AI-tag reviews that don't yet have sentiment chips (self-gates: no-op when there's
	// nothing untagged or no API key). The bulk backfill is the manual "Analyze reviews" button.
	if ( ! wp_next_scheduled( 'site_pulse_tag_reviews' ) ) {
		wp_schedule_event( time() + 300, 'hourly', 'site_pulse_tag_reviews' );
	}

	// Hourly cron to AI-condense submitted reports into search/trend digests (self-gates on count + key).

	// Every-5-min sweep for unread-chat SMS nudges (self-gates on the org toggle + Twilio + opt-in).
	if ( ! wp_next_scheduled( 'site_pulse_sms_nudge_sweep' ) ) {
		wp_schedule_event( time() + 120, 'site_pulse_5min', 'site_pulse_sms_nudge_sweep' );
	}
} );

function site_pulse_seed_mileage_locations(): void {
	global $wpdb;
	$existing = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . site_pulse_table('mileage_locations') );
	if ( $existing ) return;

	$restaurants = $wpdb->get_results(
		"SELECT id, name, city, state, address FROM " . site_pulse_table('locations') . " WHERE status = 'active' ORDER BY display_order, name",
		ARRAY_A
	) ?: [];

	$now = current_time( 'mysql' );
	foreach ( $restaurants as $r ) {
		$address_parts = array_filter( [ $r['address'], $r['city'], $r['state'] ] );
		$address       = implode( ', ', $address_parts );
		// Geocode as we seed. These rows are born 'approved', so they never pass through
		// site_pulse_mileage_approve_location() — without this they sit with NULL coordinates and
		// stay off the route map. Distances are NOT computed here (that's two Routes calls per stop,
		// far too slow for an install hook); the batched Recompute All Distances fills them, and the
		// JIT path covers any stop a driver reaches first.
		$geo = site_pulse_mileage_geocode( $address );
		$wpdb->insert( site_pulse_table('mileage_locations'), [
			'name'                   => $r['name'],
			'address'                => $address,
			'lat'                    => $geo['lat'] ?? null,
			'lng'                    => $geo['lng'] ?? null,
			'location_type'          => 'restaurant',
			'site_pulse_location_id' => (int) $r['id'],
			'status'                 => 'approved',
			'created_by'             => 0,
			'approved_at'            => $now,
			'created_at'             => $now,
			'updated_at'             => $now,
		] );
	}
}

/**
 * Ensure a store Location has a matching approved mileage_location, linked via site_pulse_location_id.
 * Home-base resolution (site_pulse_user_home_location_id) looks the driver's store up in this table and
 * requires status='approved', so without a linked row a driver based there gets no Home bookend and
 * their mileage start/end never pre-populate. The one-time seed only linked locations that existed then;
 * this keeps every location created or edited afterward (e.g. an "Accounting" home base added later) in
 * step. Idempotent — updates the existing linked row if present, otherwise creates it.
 */
function site_pulse_sync_mileage_location_for_store( int $store_id ): void {
	if ( ! $store_id ) return;
	global $wpdb;

	$loc = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, name, address, city, state, is_store FROM " . site_pulse_table('locations') . " WHERE id = %d",
		$store_id
	), ARRAY_A );
	if ( ! $loc ) return;

	$address = implode( ', ', array_filter( [ $loc['address'], $loc['city'], $loc['state'] ] ) );
	$now     = current_time( 'mysql' );

	$existing = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table('mileage_locations') . " WHERE site_pulse_location_id = %d ORDER BY id LIMIT 1",
		$store_id
	) );

	if ( $existing ) {
		// Keep the linked stop in step with the store, and make sure it's approved so home-base
		// resolution (which filters on status='approved') actually finds it.
		$prev = $wpdb->get_row( $wpdb->prepare(
			"SELECT address, lat, lng FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d",
			$existing
		), ARRAY_A );
		$moved = ! $prev || (string) $prev['address'] !== $address;

		$wpdb->update( site_pulse_table('mileage_locations'), [
			'name'       => $loc['name'],
			'address'    => $address,
			'status'     => 'approved',
			'updated_at' => $now,
		], [ 'id' => $existing ] );

		// A store that moved keeps its old coordinates and its old cached mileage until something
		// clears them, so re-ask Google rather than reimbursing against the previous address.
		if ( $moved ) {
			$wpdb->update( site_pulse_table('mileage_locations'),
				[ 'lat' => null, 'lng' => null ],
				[ 'id' => $existing ]
			);
			site_pulse_mileage_clear_api_distances( $existing );
		}
		if ( $moved || $prev['lat'] === null || $prev['lng'] === null ) {
			site_pulse_mileage_prepare_location( $existing );
		}
		return;
	}

	$wpdb->insert( site_pulse_table('mileage_locations'), [
		'name'                   => $loc['name'],
		'address'                => $address,
		'location_type'          => ( (int) $loc['is_store'] ) ? 'restaurant' : 'other',
		'site_pulse_location_id' => $store_id,
		'status'                 => 'approved',
		'created_by'             => 0,
		'approved_at'            => $now,
		'created_at'             => $now,
		'updated_at'             => $now,
	] );

	// Born 'approved', so the admin approve flow never runs for it — geocode and price it here or the
	// stop lands with no coordinates and an empty row in the distance matrix.
	site_pulse_mileage_prepare_location( (int) $wpdb->insert_id );
}

/**
 * One-time: backfill mileage_locations for any active store Location that predates the sync-on-save
 * behavior and never got a linked row (e.g. an "Accounting" home base). Runs once, then flags itself
 * off — matching the existing site_pulse_*_seeded idiom.
 */
add_action( 'init', 'site_pulse_backfill_mileage_locations' );
function site_pulse_backfill_mileage_locations(): void {
	if ( get_option( 'site_pulse_mileage_loc_backfill_done' ) ) return;
	global $wpdb;
	$ids = $wpdb->get_col( "SELECT id FROM " . site_pulse_table('locations') . " WHERE status = 'active'" );
	foreach ( (array) $ids as $lid ) {
		site_pulse_sync_mileage_location_for_store( (int) $lid );
	}
	update_option( 'site_pulse_mileage_loc_backfill_done', '1' );
}

function site_pulse_seed_initial_data(): void {
	$config = get_option( 'site_pulse', [] );
	$locations = $config['seed_locations'] ?? [];

	if ( ! empty( $locations ) ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		foreach ( $locations as $i => $loc ) {
			$name = is_array( $loc ) ? $loc['name'] : $loc;
			$type = is_array( $loc ) ? ( $loc['type'] ?? '' ) : '';
			$city = is_array( $loc ) ? ( $loc['city'] ?? '' ) : '';

			$exists = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM " . site_pulse_table('locations') . " WHERE name = %s", $name
			) );
			if ( ! $exists ) {
				$wpdb->insert( site_pulse_table('locations'), [
					'name'          => $name,
					'location_type' => $type,
					'city'          => $city,
					'state'         => 'TX',
					'status'        => 'active',
					'display_order' => $i,
					'created_at'    => $now,
					'updated_at'    => $now,
				] );
			}
		}
	}

	$bp_user = get_user_by( 'login', 'battleplanweb' );
	if ( $bp_user ) {
		$existing = site_pulse_get_user_profile( $bp_user->ID );
		if ( ! $existing ) {
			$role = site_pulse_get_role_by_slug( 'god' );
			if ( $role ) {
				global $wpdb;
				$now = current_time( 'mysql' );
				$wpdb->insert( site_pulse_table('user_profiles'), [
					'user_id'       => $bp_user->ID,
					'role_id'       => (int) $role['id'],
					'location_id'   => 0,
					'supervisor_id' => 0,
					'status'        => 'active',
					'created_at'    => $now,
					'updated_at'    => $now,
				], [ '%d', '%d', '%d', '%d', '%s', '%s', '%s' ] );
			}
		}
	}

	$templates = $config['seed_report_templates'] ?? [];
	if ( ! empty( $templates ) ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		foreach ( $templates as $t_index => $tpl ) {
			$exists = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM " . site_pulse_table('report_templates') . " WHERE slug = %s", $tpl['slug']
			) );
			if ( ! $exists ) {
				$wpdb->insert( site_pulse_table('report_templates'), [
					'slug'               => sanitize_title( $tpl['slug'] ),
					'name'               => sanitize_text_field( $tpl['name'] ),
					'description'        => sanitize_text_field( $tpl['description'] ?? '' ),
					'frequency'          => sanitize_text_field( $tpl['frequency'] ?? 'weekly' ),
					'required_role_slug' => sanitize_text_field( $tpl['role'] ?? 'manager' ),
					'is_active'          => 1,
					'display_order'      => $t_index,
					'created_at'         => $now,
					'updated_at'         => $now,
				] );
				$template_id = (int) $wpdb->insert_id;

				if ( $template_id && ! empty( $tpl['fields'] ) ) {
					foreach ( $tpl['fields'] as $f_index => $field ) {
						$wpdb->insert( site_pulse_table('report_fields'), [
							'template_id'   => $template_id,
							'field_key'     => sanitize_key( $field['key'] ),
							'label'         => sanitize_text_field( $field['label'] ),
							'field_type'    => sanitize_text_field( $field['type'] ?? 'textarea' ),
							'options'       => isset( $field['options'] ) ? wp_json_encode( $field['options'] ) : null,
							'placeholder'   => sanitize_text_field( $field['placeholder'] ?? '' ),
							'is_required'   => (int) ( $field['required'] ?? 0 ),
							'display_order' => $f_index,
							'section'       => sanitize_text_field( $field['section'] ?? '' ),
							'help_text'     => sanitize_text_field( $field['help_text'] ?? '' ),
						] );
					}
				}
			}
		}
	}
}

/**
 * Create the "Supervisor Bi-Weekly Report" as an independent copy of the GM report — the
 * template row plus every field as its own new record, so the two diverge freely from here.
 * Idempotent (no-ops if the supervisor template already exists or the GM one doesn't).
 */
function site_pulse_ensure_supervisor_template(): void {
	global $wpdb;
	$tpl_tbl = site_pulse_table('report_templates');
	$fld_tbl = site_pulse_table('report_fields');

	if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $tpl_tbl WHERE slug = %s", 'supervisor-biweekly' ) ) ) return;

	$gm = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $tpl_tbl WHERE slug = %s", 'manager-biweekly' ), ARRAY_A );
	if ( ! $gm ) return; // nothing to clone yet

	$now   = current_time( 'mysql' );
	$order = (int) $wpdb->get_var( "SELECT COALESCE(MAX(display_order), -1) + 1 FROM $tpl_tbl" );
	$wpdb->insert( $tpl_tbl, [
		'slug'               => 'supervisor-biweekly',
		'name'               => 'Supervisor Bi-Weekly Report',
		'description'        => $gm['description'],
		'frequency'          => $gm['frequency'],
		'required_role_slug' => 'supervisor',
		'is_active'          => 1,
		'display_order'      => $order,
		'created_at'         => $now,
		'updated_at'         => $now,
	] );
	$new_id = (int) $wpdb->insert_id;
	if ( ! $new_id ) return;

	$fields = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM $fld_tbl WHERE template_id = %d ORDER BY display_order, id", (int) $gm['id']
	), ARRAY_A ) ?: [];
	foreach ( $fields as $f ) {
		$wpdb->insert( $fld_tbl, [
			'template_id'   => $new_id,
			'field_key'     => $f['field_key'],
			'label'         => $f['label'],
			'field_type'    => $f['field_type'],
			'options'       => $f['options'],
			'placeholder'   => $f['placeholder'],
			'is_required'   => $f['is_required'],
			'display_order' => $f['display_order'],
			'section'       => $f['section'],
			'help_text'     => $f['help_text'],
		] );
	}
}

/**
 * Whether this install has a Nightly Report (a report_templates row with required_role_slug 'nightly').
 * Gates the Nightly Reports nav tab, the My-Reports type picker, and the email-on-submit — so installs
 * that don't use it never see any of it.
 */
function site_pulse_has_nightly_template(): bool {
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table('report_templates') . " WHERE slug = %s AND is_active = 1", 'nightly'
	) );
}

/**
 * One-time: stand up the "Nightly Report" — a per-store nightly numbers sheet (a THIRD report type
 * alongside GM + Supervisor, keyed by required_role_slug='nightly'). Restaurant-specific fields, so it
 * only seeds where opted in via the `site_pulse_enable_nightly_report` filter (a client's
 * functions-site.php adds it). Self-guards on the slug. Also seeds the default email recipient setting.
 */
function site_pulse_ensure_nightly_template(): void {
	global $wpdb;
	$tpl_tbl = site_pulse_table('report_templates');
	$fld_tbl = site_pulse_table('report_fields');
	if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $tpl_tbl WHERE slug = %s", 'nightly' ) ) ) return;

	$now   = current_time( 'mysql' );
	$order = (int) $wpdb->get_var( "SELECT COALESCE(MAX(display_order), -1) + 1 FROM $tpl_tbl" );
	$wpdb->insert( $tpl_tbl, [
		'slug'               => 'nightly',
		'name'               => 'Nightly Report',
		'description'        => 'Nightly store numbers.',
		'frequency'          => 'daily',
		'required_role_slug' => 'nightly',
		'is_active'          => 1,
		'display_order'      => $order,
		'created_at'         => $now,
		'updated_at'         => $now,
	] );
	$tid = (int) $wpdb->insert_id;
	if ( ! $tid ) return;

	// [ field_key, label, field_type, section ]
	$fields = [
		[ 'day',              'Day',                 'text',     '' ],
		[ 'dinein_lunch',     'Lunch',               'number',   'Dine In' ],
		[ 'dinein_dinner',    'Dinner',              'number',   'Dine In' ],
		[ 'dinein_total',     'Total',               'number',   'Dine In' ],
		[ 'curbside_lunch',   'Lunch',               'number',   'Curbside' ],
		[ 'curbside_dinner',  'Dinner',              'number',   'Curbside' ],
		[ 'curbside_total',   'Total',               'number',   'Curbside' ],
		[ 'cater',            'Cater',               'number',   'Catering & Guests' ],
		[ 'total_guests',     'Total Guests',        'number',   'Catering & Guests' ],
		[ 'togo_desserts',    'ToGo Desserts Sold',  'number',   'Add-On Sales' ],
		[ 'gallons_tea',      'Gallons of Tea Sold', 'number',   'Add-On Sales' ],
		[ 'curbside_tip_pct', 'Curbside Tip %',      'number',   'Add-On Sales' ],
		[ 'notes',            'Notes',               'textarea', 'Notes' ],
	];
	$i = 0;
	foreach ( $fields as $f ) {
		$wpdb->insert( $fld_tbl, [
			'template_id'   => $tid,
			'field_key'     => $f[0],
			'label'         => $f[1],
			'field_type'    => $f[2],
			'options'       => '',
			'placeholder'   => '',
			'is_required'   => 0,
			'display_order' => $i++,
			'section'       => $f[3],
			'help_text'     => '',
		] );
	}

	// Email each submitted Nightly Report to the owners (per-report recipient, editable in Settings → Reports).
	$wpdb->update( $tpl_tbl, [ 'email_on_submit' => 'owners@babeschicken.com' ], [ 'id' => $tid ] );
}

/**
 * Email a just-submitted report to $to (a per-report "email on submit" recipient set in Settings →
 * Reports; comma-separated allowed). Internal only. Builds a label/value table grouped by the template's
 * sections. Overridable via the `site_pulse_report_email_recipient` filter.
 */
function site_pulse_email_report_on_submit( int $report_id, string $to ): void {
	$to = trim( (string) apply_filters( 'site_pulse_report_email_recipient', $to, $report_id ) );
	if ( '' === $to ) return;

	$report = site_pulse_get_report( $report_id );
	if ( ! $report ) return;
	$template = site_pulse_get_template( (int) $report['template_id'] );
	$fields   = $template ? site_pulse_get_template_fields( (int) $template['id'] ) : [];
	$name     = $template ? (string) $template['name'] : 'Report';

	$amap = [];
	foreach ( (array) site_pulse_get_report_answers( $report_id ) as $a ) {
		$amap[ $a['field_key'] ] = (string) ( $a['answer_text'] ?? '' );
	}

	$loc   = site_pulse_get_location( (int) $report['location_id'] );
	$user  = get_userdata( (int) $report['user_id'] );
	$store = $loc ? $loc['name'] : 'Unknown Location';
	$date  = $report['report_period_start'] ?: gmdate( 'Y-m-d' );

	$rows = ''; $section = '';
	foreach ( $fields as $f ) {
		$v = $amap[ $f['field_key'] ] ?? '';
		if ( '' === trim( (string) $v ) ) continue; // skip blank lines
		if ( ! empty( $f['section'] ) && $f['section'] !== $section ) {
			$section = $f['section'];
			$rows .= '<tr><td colspan="2" style="padding:12px 8px 4px;font-weight:700;border-top:1px solid #eee;">' . esc_html( $section ) . '</td></tr>';
		}
		$rows .= '<tr><td style="padding:4px 8px;color:#555;">' . esc_html( $f['label'] ) . '</td>'
			. '<td style="padding:4px 8px;font-weight:600;">' . nl2br( esc_html( $v ) ) . '</td></tr>';
	}

	$subject = sprintf( '%s — %s — %s', $name, $store, $date );
	$body  = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#222;">';
	$body .= '<h2 style="margin:0 0 4px;">' . esc_html( $name ) . '</h2>';
	$body .= '<p style="margin:0 0 12px;color:#555;">' . esc_html( $store ) . ' &middot; ' . esc_html( $date )
		. ( $user ? ' &middot; submitted by ' . esc_html( $user->display_name ) : '' ) . '</p>';
	$body .= '<table style="border-collapse:collapse;width:100%;max-width:520px;">' . $rows . '</table>';
	$body .= '</div>';

	wp_mail( $to, $subject, $body, [ 'Content-Type: text/html; charset=UTF-8' ] );
}

/**
 * One-time: move an EXISTING Supervisor role off the legacy view_team_reports model onto the
 * new caps — see all GM reports + submit/view their own Supervisor report. Guarded by an option
 * so a later admin customization of the role isn't repeatedly clobbered. (New sites already get
 * these caps from seed_roles; this only fixes already-seeded sites.)
 */
function site_pulse_migrate_supervisor_report_caps(): void {
	if ( get_option( 'site_pulse_supervisor_caps_migrated' ) ) return;
	update_option( 'site_pulse_supervisor_caps_migrated', '1' );

	global $wpdb;
	$tbl = site_pulse_table('roles');
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, capabilities FROM $tbl WHERE slug = %s", 'supervisor' ), ARRAY_A );
	if ( ! $row ) return;

	$caps = json_decode( $row['capabilities'], true ) ?: [];
	$caps = array_values( array_diff( $caps, [ 'view_team_reports' ] ) );
	foreach ( [ 'view_gm_reports', 'submit_reports' ] as $c ) {
		if ( ! in_array( $c, $caps, true ) ) $caps[] = $c;
	}
	$wpdb->update( $tbl, [ 'capabilities' => wp_json_encode( $caps ), 'updated_at' => current_time( 'mysql' ) ], [ 'id' => (int) $row['id'] ] );
}

/**
 * One-time cap cleanup: retire view_all_reports / view_team_reports / review_reports across ALL
 * tiers. A tier that had "View all reports" is expanded to the two granular type caps so its
 * visibility is unchanged (it just shows the individual boxes checked). Guarded by an option so
 * a later admin customization of a tier isn't repeatedly clobbered.
 */
function site_pulse_migrate_retire_legacy_report_caps(): void {
	if ( get_option( 'site_pulse_report_caps_retired' ) ) return;
	update_option( 'site_pulse_report_caps_retired', '1' );

	global $wpdb;
	$tbl  = site_pulse_table('roles');
	$rows = $wpdb->get_results( "SELECT id, capabilities FROM $tbl", ARRAY_A ) ?: [];
	foreach ( $rows as $row ) {
		$caps = json_decode( $row['capabilities'], true ) ?: [];
		if ( in_array( 'view_all_reports', $caps, true ) ) {
			foreach ( [ 'view_gm_reports', 'view_supervisor_reports' ] as $c ) {
				if ( ! in_array( $c, $caps, true ) ) $caps[] = $c;
			}
		}
		$caps = array_values( array_diff( $caps, [ 'view_all_reports', 'view_team_reports', 'review_reports' ] ) );
		$wpdb->update( $tbl, [ 'capabilities' => wp_json_encode( $caps ), 'updated_at' => current_time( 'mysql' ) ], [ 'id' => (int) $row['id'] ] );
	}
}

/**
 * One-time: grant the Surveys caps to existing tiers that already manage Reviews (the Surveys
 * caps were added after Reviews shipped). Any tier with view_reviews gains view_surveys; any with
 * manage_reviews gains manage_surveys. Insert-only + option-guarded, so a later admin tweak sticks.
 * (New sites already get these from seed_roles.) They stay inert until the Surveys module is on.
 */
function site_pulse_migrate_survey_caps(): void {
	if ( get_option( 'site_pulse_survey_caps_seeded' ) ) return;
	update_option( 'site_pulse_survey_caps_seeded', '1' );

	global $wpdb;
	$tbl  = site_pulse_table('roles');
	$rows = $wpdb->get_results( "SELECT id, capabilities FROM $tbl", ARRAY_A ) ?: [];
	foreach ( $rows as $row ) {
		$caps    = json_decode( $row['capabilities'], true ) ?: [];
		$changed = false;
		if ( in_array( 'view_reviews', $caps, true ) && ! in_array( 'view_surveys', $caps, true ) )     { $caps[] = 'view_surveys';   $changed = true; }
		if ( in_array( 'manage_reviews', $caps, true ) && ! in_array( 'manage_surveys', $caps, true ) ) { $caps[] = 'manage_surveys'; $changed = true; }
		if ( $changed ) $wpdb->update( $tbl, [ 'capabilities' => wp_json_encode( array_values( $caps ) ), 'updated_at' => current_time( 'mysql' ) ], [ 'id' => (int) $row['id'] ] );
	}
}

/**
 * One-time: Notifications and API Keys were split out of the single "Manage site settings" cap into
 * their own permissions (manage_notifications, manage_api_keys). Grant both to every tier that already
 * has manage_settings so no admin loses access. Insert-only + option-guarded.
 */
function site_pulse_migrate_split_settings_caps(): void {
	if ( get_option( 'site_pulse_settings_caps_split' ) ) return;
	update_option( 'site_pulse_settings_caps_split', '1' );

	global $wpdb;
	$tbl  = site_pulse_table('roles');
	$rows = $wpdb->get_results( "SELECT id, capabilities FROM $tbl", ARRAY_A ) ?: [];
	foreach ( $rows as $row ) {
		$caps = json_decode( $row['capabilities'], true ) ?: [];
		if ( ! in_array( 'manage_settings', $caps, true ) ) continue;
		$changed = false;
		foreach ( [ 'manage_notifications', 'manage_api_keys' ] as $c ) {
			if ( ! in_array( $c, $caps, true ) ) { $caps[] = $c; $changed = true; }
		}
		if ( $changed ) $wpdb->update( $tbl, [ 'capabilities' => wp_json_encode( array_values( $caps ) ), 'updated_at' => current_time( 'mysql' ) ], [ 'id' => (int) $row['id'] ] );
	}
}

function site_pulse_seed_roles(): void {
	global $wpdb;
	$now = current_time( 'mysql' );
	$roles = [
		[
			'slug'            => 'god',
			'label'           => 'Odinson',
			'capabilities'    => wp_json_encode( [ 'view_gm_reports', 'view_supervisor_reports', 'manage_locations', 'manage_users', 'manage_templates', 'manage_roles', 'manage_settings', 'manage_notifications', 'manage_api_keys', 'submit_reports', 'view_gm_action_items', 'view_supervisor_action_items', 'god_mode', 'manage_mileage', 'submit_mileage', 'view_reviews', 'manage_reviews', 'view_surveys', 'manage_surveys' ] ),
			'hierarchy_level' => 255,
		],
		[
			'slug'            => 'owner',
			'label'           => 'Owner',
			'capabilities'    => wp_json_encode( [ 'view_marketing', 'view_gm_reports', 'view_supervisor_reports', 'manage_locations', 'manage_users', 'manage_templates', 'manage_roles', 'manage_settings', 'manage_notifications', 'manage_api_keys', 'manage_mileage', 'submit_mileage', 'view_reviews', 'manage_reviews', 'view_surveys', 'manage_surveys' ] ),
			'hierarchy_level' => 100,
		],
		[
			'slug'            => 'admin',
			'label'           => 'Administrator',
			'capabilities'    => wp_json_encode( [ 'view_gm_reports', 'view_supervisor_reports', 'manage_locations', 'manage_users', 'manage_templates', 'manage_settings', 'manage_notifications', 'manage_api_keys', 'manage_mileage', 'submit_mileage', 'view_reviews', 'manage_reviews', 'view_surveys', 'manage_surveys' ] ),
			'hierarchy_level' => 90,
		],
		[
			'slug'            => 'supervisor',
			'label'           => 'Supervisor',
			'capabilities'    => wp_json_encode( [ 'view_gm_reports', 'submit_reports', 'submit_mileage', 'view_reviews', 'view_surveys' ] ),
			'hierarchy_level' => 50,
		],
		[
			'slug'            => 'manager',
			'label'           => 'GM',
			'capabilities'    => wp_json_encode( [ 'submit_reports', 'submit_mileage' ] ),
			'hierarchy_level' => 20,
		],
		[
			'slug'            => 'non-store-manager',
			'label'           => 'Manager',
			'capabilities'    => wp_json_encode( [ 'submit_reports', 'submit_mileage' ] ),
			'hierarchy_level' => 20,
		],
		// System Admin = a full-access role (every current capability). Below God; auto NOT dynamic — an
		// admin re-ticks a brand-new feature (God always has it). A generic User is a minimal starter role.
		[
			'slug'            => 'system-admin',
			'label'           => 'System Admin',
			'capabilities'    => wp_json_encode( array_values( array_diff( array_keys( site_pulse_capability_catalog_all() ), site_pulse_preference_caps() ) ) ),
			'hierarchy_level' => 110,
		],
		[
			'slug'            => 'user',
			'label'           => 'User',
			'capabilities'    => wp_json_encode( [ 'submit_reports', 'submit_mileage' ] ),
			'hierarchy_level' => 10,
		],
	];

	// Insert-only: seed defaults on first run, but never overwrite a tier an admin has since
	// renamed or re-permissioned in the Tiers editor. (The God tier is force-synced so the
	// superuser can never be locked out by a stale/edited capability set.)
	foreach ( $roles as $role ) {
		$exists = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM " . site_pulse_table('roles') . " WHERE slug = %s", $role['slug']
		) );
		if ( ! $exists ) {
			$wpdb->insert( site_pulse_table('roles'), $role );
		} elseif ( $role['slug'] === 'god' ) {
			$wpdb->update( site_pulse_table('roles'), $role, [ 'slug' => 'god' ] );
		}
	}
}

/*--------------------------------------------------------------
# Technical settings — God / System Admin only, on EVERY install
--------------------------------------------------------------*/

/**
 * The "technical contact" caps: Users, Roles, Home Bases, AI Prompts, Forms (repositories), API Keys.
 * Every Site Pulse install is a client site (Rovin included), and these belong only to God — who holds
 * every cap — and the System Admin tier: the site's future technical contact, which God can assign.
 * Still ordinary capabilities (never a hard is_god gate), so God can tick any of them onto a tier later.
 */
function site_pulse_technical_caps(): array {
	return [ 'manage_users', 'manage_roles', 'manage_locations', 'manage_ai_prompts', 'manage_form_repositories', 'manage_api_keys' ];
}

/**
 * One-time, every install: take the technical caps off every tier except God + System Admin (System Admin
 * is given them, ready for a technical contact), and drop any per-person override that grants one to
 * someone outside those tiers. AI Prompts / Forms / Roles used to ride on manage_settings; they now have
 * their own caps, which this hands only to System Admin. Runs after the role + module seeds.
 */
add_action( 'init', 'site_pulse_migrate_technical_caps', 30 );
function site_pulse_migrate_technical_caps(): void {
	if ( get_option( 'site_pulse_technical_caps_migrated_v2' ) ) return;
	if ( ! get_option( 'site_pulse_modules_seeded' ) ) return;              // first load not finished yet
	global $wpdb;
	$t    = site_pulse_table( 'roles' );
	$tech = site_pulse_technical_caps();

	$keep_roles = [];                                                    // role ids allowed the technical caps
	foreach ( (array) $wpdb->get_results( "SELECT id, slug, capabilities FROM $t", ARRAY_A ) as $role ) {
		if ( $role['slug'] === 'god' ) { $keep_roles[] = (int) $role['id']; continue; }   // force-synced by the seed
		$have = json_decode( (string) $role['capabilities'], true ) ?: [];
		if ( $role['slug'] === 'system-admin' ) {
			$keep_roles[] = (int) $role['id'];
			$caps = array_values( array_unique( array_merge( $have, $tech ) ) );
		} else {
			$caps = array_values( array_diff( $have, $tech ) );
		}
		if ( $caps !== $have ) $wpdb->update( $t, [ 'capabilities' => wp_json_encode( $caps ) ], [ 'id' => (int) $role['id'] ] );
	}

	// Per-person overrides: an individual grant (true) of a technical cap outside God/System Admin goes.
	$pt = site_pulse_table( 'user_profiles' );
	foreach ( (array) $wpdb->get_results( "SELECT user_id, role_id, capability_overrides FROM $pt WHERE capability_overrides IS NOT NULL AND capability_overrides <> ''", ARRAY_A ) as $p ) {
		if ( in_array( (int) $p['role_id'], $keep_roles, true ) ) continue;
		$ov = json_decode( (string) $p['capability_overrides'], true );
		if ( ! is_array( $ov ) ) continue;
		$new = $ov;
		foreach ( $tech as $cap ) if ( ! empty( $new[ $cap ] ) ) unset( $new[ $cap ] );
		if ( $new !== $ov ) $wpdb->update( $pt, [ 'capability_overrides' => $new ? wp_json_encode( $new ) : '' ], [ 'user_id' => (int) $p['user_id'] ] );
	}
	update_option( 'site_pulse_technical_caps_migrated_v2', '1' );
}

// One-time (existing installs, no version bump): ensure the System Admin (full-access) + generic User
// roles exist. Insert-only — never touches roles an admin already has. New installs get these via the seed.
add_action( 'init', 'site_pulse_seed_extra_roles' );
function site_pulse_seed_extra_roles(): void {
	if ( get_option( 'site_pulse_extra_roles_seeded' ) ) return;
	global $wpdb;
	$t = site_pulse_table('roles');
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) return;
	$extra = [
		[ 'slug' => 'system-admin', 'label' => 'System Admin', 'capabilities' => wp_json_encode( array_values( array_diff( array_keys( site_pulse_capability_catalog_all() ), site_pulse_preference_caps() ) ) ), 'hierarchy_level' => 110, 'is_active' => 1 ],
		[ 'slug' => 'user',         'label' => 'User',         'capabilities' => wp_json_encode( [ 'submit_reports', 'submit_mileage' ] ),         'hierarchy_level' => 10,  'is_active' => 1 ],
	];
	foreach ( $extra as $r ) {
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE slug = %s", $r['slug'] ) ) ) {
			$wpdb->insert( $t, $r );
		}
	}
	update_option( 'site_pulse_extra_roles_seeded', '1' );
}

// One-time: Chat + Action Items used to be visible to everyone. Now they're gated by view_chat /
// view_action_items so admins can restrict them per-role. Grant both to EVERY existing role so current
// access is unchanged; a brand-new role starts without them (tick to grant), like any other feature.
add_action( 'init', 'site_pulse_grant_universal_caps', 25 );
function site_pulse_grant_universal_caps(): void {
	if ( get_option( 'site_pulse_universal_caps_v2' ) ) return;
	global $wpdb;
	$t = site_pulse_table('roles');
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) return;
	// Chat + Action Items → every role. The per-screen expense caps (split out of submit_mileage) → only
	// roles that already had submit_mileage, so who-can-see-what is unchanged. A brand-new role starts blank.
	$universal = [ 'view_chat', 'view_action_items' ];
	$expense   = [ 'view_tolls', 'view_vehicle_expenses', 'view_business_meals', 'view_competitive_shopping', 'view_other_expenses', 'view_expense_overview' ];
	foreach ( ( $wpdb->get_results( "SELECT id, slug, capabilities FROM $t", ARRAY_A ) ?: [] ) as $r ) {
		if ( $r['slug'] === 'god' ) continue; // god resolves dynamically
		$caps = json_decode( (string) $r['capabilities'], true );
		$caps = is_array( $caps ) ? $caps : [];
		$add  = $universal;
		if ( in_array( 'submit_mileage', $caps, true ) || in_array( 'manage_mileage', $caps, true ) ) $add = array_merge( $add, $expense );
		$changed = false;
		foreach ( $add as $c ) { if ( ! in_array( $c, $caps, true ) ) { $caps[] = $c; $changed = true; } }
		if ( $changed ) $wpdb->update( $t, [ 'capabilities' => wp_json_encode( array_values( $caps ) ) ], [ 'id' => (int) $r['id'] ] );
	}
	update_option( 'site_pulse_universal_caps_v2', '1' );
}

// Section F (Travel) shipped after the v2 grant above already ran, so it needs its own one-time
// backfill: give view_travel_expenses to every role that can already see the other expense screens
// (i.e. has submit_mileage or manage_mileage). A dedicated flag — rather than re-running the v2
// grant — so we don't risk re-adding one of the other six caps an admin has since removed.
add_action( 'init', 'site_pulse_grant_travel_cap', 26 );
function site_pulse_grant_travel_cap(): void {
	if ( get_option( 'site_pulse_travel_cap_v1' ) ) return;
	global $wpdb;
	$t = site_pulse_table('roles');
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) return;
	foreach ( ( $wpdb->get_results( "SELECT id, slug, capabilities FROM $t", ARRAY_A ) ?: [] ) as $r ) {
		if ( $r['slug'] === 'god' ) continue; // god resolves dynamically
		$caps = json_decode( (string) $r['capabilities'], true );
		$caps = is_array( $caps ) ? $caps : [];
		if ( in_array( 'view_travel_expenses', $caps, true ) ) continue;
		if ( in_array( 'submit_mileage', $caps, true ) || in_array( 'manage_mileage', $caps, true ) ) {
			$caps[] = 'view_travel_expenses';
			$wpdb->update( $t, [ 'capabilities' => wp_json_encode( array_values( $caps ) ) ], [ 'id' => (int) $r['id'] ] );
		}
	}
	update_option( 'site_pulse_travel_cap_v1', '1' );
}


function site_pulse_is_god( int $user_id = 0 ): bool {
	if ( ! $user_id ) $user_id = get_current_user_id();
	$profile = site_pulse_get_user_profile( $user_id );
	if ( ! $profile ) return false;
	$role = site_pulse_get_role( $profile['role_id'] );
	return $role && $role['slug'] === 'god';
}

// The protected super-admin: the `battleplanweb` account. It alone manages the God tier
// (grant/revoke/delete Gods) and is the only account hidden from the user list. Other Gods are
// ordinary visible users that happen to hold the God role.
function site_pulse_is_superadmin( int $user_id = 0 ): bool {
	if ( ! $user_id ) $user_id = get_current_user_id();
	$u = get_user_by( 'id', $user_id );
	return $u && $u->user_login === 'battleplanweb';
}

/**
 * Whether a user holds a capability by EXPLICIT assignment — their role's stored caps plus per-user
 * overrides — WITHOUT the god "sees everything" bypass or module filtering. Use this for gates that must
 * be hand-picked per person (e.g. who may see the protected superadmin), where auto-granting every god
 * would defeat the purpose.
 */
function site_pulse_has_cap_raw( int $user_id, string $capability ): bool {
	$profile = site_pulse_get_user_profile( $user_id );
	if ( ! $profile ) return false;
	$role = site_pulse_get_role( (int) $profile['role_id'] );
	$caps = $role ? ( json_decode( $role['capabilities'], true ) ?: [] ) : [];
	$has  = in_array( $capability, $caps, true );
	$ov   = site_pulse_parse_overrides( $profile['capability_overrides'] ?? null );
	if ( array_key_exists( $capability, $ov ) ) $has = $ov[ $capability ]; // override wins over role default
	return (bool) $has;
}

/**
 * Whether the current viewer is allowed to SEE the protected superadmin (battleplanweb) in user lists,
 * the messages contact picker, the impersonation bar, etc. Hidden from everyone by default; revealed
 * only to people granted the `see_superadmin` capability (by role default or per-user override). The
 * superadmin always sees itself.
 */
function site_pulse_can_see_superadmin( int $viewer_id = 0 ): bool {
	if ( ! $viewer_id ) $viewer_id = site_pulse_effective_user_id();
	if ( ! $viewer_id ) return false;
	if ( site_pulse_is_superadmin( $viewer_id ) ) return true;
	if ( site_pulse_superadmin_visible() ) return true;
	return site_pulse_has_cap_raw( $viewer_id, 'see_superadmin' );
}

/**
 * Per-install switch (Settings → Modules, superadmin only): is the protected superadmin visible to
 * everyone? ON by default so clients can find and message Battle Plan. When OFF, it is hidden again
 * from everyone except people granted `see_superadmin`. A site that must start hidden seeds it from
 * its child theme: add_option( 'site_pulse_superadmin_visible', '0' ) — add_option, so the switch
 * still works afterwards.
 */
function site_pulse_superadmin_visible(): bool {
	return get_option( 'site_pulse_superadmin_visible', '1' ) !== '0';
}

/**
 * The name to SHOW for a user in the app. Applies the optional superadmin (battleplanweb) alias from the
 * `site_pulse_superadmin_alias` filter WITHOUT touching the real WP display_name. Accepts a WP_User or id.
 * Use this anywhere a user's name is rendered so the alias is consistent everywhere.
 */
function site_pulse_display_name( $user ): string {
	$login = ''; $name = '';
	if ( $user instanceof WP_User ) {
		$login = $user->user_login; $name = $user->display_name;
	} elseif ( is_numeric( $user ) ) {
		$u = get_userdata( (int) $user );
		if ( $u ) { $login = $u->user_login; $name = $u->display_name; }
	}
	if ( 'battleplanweb' === $login ) {
		$alias = (string) apply_filters( 'site_pulse_superadmin_alias', '' );
		if ( '' !== $alias ) return $alias;
	}
	return (string) $name;
}


/*--------------------------------------------------------------
# Page Detection & Caching
--------------------------------------------------------------*/

add_action( 'template_redirect', function() {
	global $post;
	// The entire Site Pulse app is per-user, auth-gated, nonce-bearing content with no caching
	// upside (no heavy media). Never cache ANY of it — a cached page can serve one user another's
	// dashboard or hand out a stale nonce that silently 403s every request. Match the whole
	// `site-pulse-*` slug family so future Site Pulse pages are covered automatically.
	if ( ! $post || strpos( (string) $post->post_name, 'site-pulse' ) !== 0 ) return;

	// DONOTCACHEPAGE → WP Engine EverCache; nocache_headers() + the explicit header below →
	// browsers AND Cloudflare (a separate layer that obeys Cache-Control, not DONOTCACHEPAGE).
	if ( ! defined('DONOTCACHEPAGE') ) define( 'DONOTCACHEPAGE', true );
	nocache_headers();
	if ( ! headers_sent() ) header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );

	// The full-screen Site Pulse app has its own header + sidebar nav, so the WP admin bar is
	// just clutter here — and on mobile it reserves a 46px margin at the top of the page (the
	// gap). Suppress it on every Site Pulse page; that also stops admin-bar.css from loading,
	// so the reserved space disappears at the source (no CSS override needed).
	add_filter( 'show_admin_bar', '__return_false' );

	add_filter( 'body_class', function( $classes ) {
		$classes[] = 'has-site-pulse';
		$eff_id  = site_pulse_effective_user_id();
		$profile = site_pulse_get_user_profile( $eff_id );
		if ( $profile ) {
			$role = site_pulse_get_role( $profile['role_id'] );
			if ( $role ) $classes[] = 'sp-role-' . $role['slug'];
		}
		// The god bar renders for a REAL god (even while impersonating, so it can't key off the
		// impersonated sp-role-* class above). This one class drives the whole-layout god-bar offset
		// (CSS var --sp-god-h) AND the bar's own visibility — remove it to preview the non-god layout.
		if ( site_pulse_is_god( (int) get_current_user_id() ) ) $classes[] = 'sp-has-god-bar';
		return $classes;
	} );
} );


/*--------------------------------------------------------------
# Asset Enqueueing
--------------------------------------------------------------*/

add_action( 'wp_enqueue_scripts', 'site_pulse_enqueue_assets' );

// Site Pulse is internal staff tooling, not customer-facing, so it shouldn't inherit the
// client website's branding. Strip the site-specific style + script (compiled style-site.css
// and script-site.js) on every Site Pulse page. Priority 99999 so it runs AFTER both are
// enqueued — the style goes on at 20, but the script rides battleplan_enqueue_footer_scripts
// at 9998, so anything earlier re-enqueues it. Core framework CSS (normalize/grid/navigation)
// is left intact — the Site Pulse UI relies on those structural styles; style-site-pulse.css
// supplies its own look.
add_action( 'wp_enqueue_scripts', function() {
	global $post;
	if ( ! $post || strpos( (string) $post->post_name, 'site-pulse' ) !== 0 ) return;
	wp_dequeue_style(  'battleplan-site' );        // dist/site.min.css (compiled style-site.css) — legacy no-op now it's inlined
	wp_dequeue_script( 'battleplan-script-site' ); // script-site.js
}, 99999 );

// The site CSS is now inlined in wp_head (not enqueued), so the dequeue above can't strip it.
// Suppress the inline on Site Pulse pages instead, keeping this staff tooling free of client branding.
add_filter( 'bp_inline_site_css', function( $inline ) {
	global $post;
	if ( $post && strpos( (string) $post->post_name, 'site-pulse' ) === 0 ) return false;
	return $inline;
} );

/*--------------------------------------------------------------
# Public document pages (Privacy Policy, Terms…) on a private app install
--------------------------------------------------------------
A private Site Pulse install (site_private) has no public website, but some pages must stay public —
the legal pages Twilio/A2P reviewers and app stores check. Those are the site_private `allow_slugs`.
They'd otherwise render in the bare client-site styling; here they wear the Site Pulse look instead:
the SP stylesheet + company color scheme, no client site CSS/JS, the article as a card, and an
app-name bar on top. Nothing to configure — listing a slug in allow_slugs is enough.*/

function site_pulse_is_doc_page(): bool {
	$post = get_queried_object();
	if ( ! $post instanceof WP_Post || strpos( (string) $post->post_name, 'site-pulse' ) === 0 ) return false;
	$opts = get_option( 'site_private', [] );
	if ( ! bp_module_on( $opts ) ) return false;
	$allow = array_map( fn( $s ) => trim( (string) $s, '/' ), (array) ( $opts['allow_slugs'] ?? [] ) );
	return in_array( $post->post_name, $allow, true );
}

add_filter( 'body_class', function( $classes ) {
	if ( site_pulse_is_doc_page() ) array_push( $classes, 'has-site-pulse', 'sp-doc-page' );
	return $classes;
} );

add_filter( 'bp_inline_site_css', fn( $inline ) => site_pulse_is_doc_page() ? false : $inline );

add_action( 'wp_enqueue_scripts', function() {
	if ( ! site_pulse_is_doc_page() ) return;
	$style_path = get_template_directory() . '/style-site-pulse.css';
	if ( file_exists( $style_path ) ) {
		wp_enqueue_style( 'site-pulse-style', get_template_directory_uri() . '/style-site-pulse.css', [], filemtime( $style_path ) );
	}
}, 20 );

add_action( 'wp_enqueue_scripts', function() {
	if ( site_pulse_is_doc_page() ) wp_dequeue_script( 'battleplan-script-site' );
}, 99999 );

add_action( 'wp_head', function() {
	if ( site_pulse_is_doc_page() ) echo site_pulse_color_scheme_css();
}, 99 );

// App icon + name above the card, linking back to sign-in — so the page reads as part of the app.
add_action( 'wp_body_open', function() {
	if ( ! site_pulse_is_doc_page() ) return;
	$app  = site_pulse_get_setting( 'app_name', 'Site Pulse' );
	$icon = function_exists( 'site_pulse_pwa_preview_url' ) ? site_pulse_pwa_preview_url() : '';
	echo '<div class="sp-doc-brand">';
	if ( $icon ) echo '<img src="' . esc_url( $icon ) . '" alt="" class="sp-doc-brand__icon" width="44" height="44">';
	echo '<div class="sp-doc-brand__name">' . esc_html( $app ) . '</div>';
	echo '<a class="sp-btn sp-doc-brand__signin" href="' . esc_url( home_url( '/site-pulse-login/' ) ) . '">' . ( is_user_logged_in() ? 'Back to app' : 'Sign in' ) . '</a>';
	echo '</div>';
} );

function site_pulse_enqueue_assets(): void {
	$sp_slugs = [ 'site-pulse-login', 'site-pulse-dashboard' ];

	global $post;
	if ( ! $post || ! in_array( $post->post_name, $sp_slugs, true ) ) return;

	$script_file = file_exists( get_template_directory() . '/js/script-site-pulse.min.js' )
		? '/js/script-site-pulse.min.js'
		: '/js/script-site-pulse.js';

	$script_deps = [];

	// jsPDF + autoTable power the polished PDF/CSV mileage report (dashboard only).
	if ( $post->post_name === 'site-pulse-dashboard' ) {
		wp_enqueue_script( 'jspdf', 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js', [], '2.5.1', true );
		wp_enqueue_script( 'jspdf-autotable', 'https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.28/jspdf.plugin.autotable.min.js', [ 'jspdf' ], '3.5.28', true );
		$script_deps = [ 'jspdf', 'jspdf-autotable' ];
	}

	wp_enqueue_script(
		'site-pulse-script',
		get_template_directory_uri() . $script_file,
		$script_deps,
		filemtime( get_template_directory() . $script_file ),
		true
	);

	// Site Pulse styles load here — scoped to the SP pages (login/dashboard), alongside the
	// SP script — rather than via the global deferred CSS bundle. The SP UI only exists on
	// these slugs, so this is both leaner (off every other page) and reliable (no dependence
	// on the combined-bundle signature/cache that previously left it missing).
	$style_path = get_template_directory() . '/style-site-pulse.css';
	if ( file_exists( $style_path ) ) {
		wp_enqueue_style(
			'site-pulse-style',
			get_template_directory_uri() . '/style-site-pulse.css',
			[],
			filemtime( $style_path )
		);
	}

	$eff_user_id = site_pulse_effective_user_id();
	$real_user_id = get_current_user_id();
	$profile   = site_pulse_get_user_profile( $eff_user_id );
	$role_data = $profile ? site_pulse_get_role( $profile['role_id'] ) : null;
	$is_god    = site_pulse_is_god( $real_user_id );

	$sp_config          = get_option( 'site_pulse', [] );
	$header_fields      = $sp_config['report_header_fields'] ?? [];
	// Per-user remembered Action Items sort order (importance | duedate | custom). Read from the EFFECTIVE
	// user, like every other per-user preference here, so "view as" shows exactly what that person sees.
	$action_sort        = get_user_meta( $eff_user_id, '_sp_action_sort', true );
	$action_sort        = in_array( $action_sort, [ 'importance', 'duedate', 'custom' ], true ) ? $action_sort : 'importance';
	$location_name      = '';
	if ( $profile && $profile['location_id'] ) {
		$loc = site_pulse_get_location( (int) $profile['location_id'] );
		$location_name = $loc ? $loc['name'] : '';
	}

	wp_localize_script( 'site-pulse-script', 'sitePulseData', [
		'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
		'nonce'              => wp_create_nonce( 'site_pulse_nonce' ),
		'userId'             => $eff_user_id,
		'userRole'           => $role_data ? $role_data['slug'] : '',
		'userCaps'           => site_pulse_effective_caps( $eff_user_id ),
		// Sticky default for the expense/mileage "Charge To" — this user's last-used store/account.
		// Gated on the `remember_charge_to` preference capability (off unless a role/person is given
		// it), so with it off the forms open on the plain default. The value keeps being RECORDED
		// either way, so granting the cap works from the very next page load.
		'lastChargeTo'       => site_pulse_user_can( $eff_user_id, 'remember_charge_to' )
			? (string) get_user_meta( $eff_user_id, '_sp_last_charge_to', true ) : '',
		'locationId'         => $profile ? (int) $profile['location_id'] : 0,
		'locationName'       => $location_name,
		'appName'            => site_pulse_get_setting( 'app_name', 'Site Pulse' ),
		'companyName'        => site_pulse_get_setting( 'company_name', '' ),
		'reportHeaderFields' => $header_fields,
		// God power for the JS UI is suppressed while impersonating, so "view as <user>" hides every
		// god-only control just like that user sees. (The god bar/picker is server-rendered for the real
		// god, so the god can still switch/stop.)
		'isGod'              => site_pulse_god_can_override(),
		'terms'              => [
			'product' => [ 'one' => site_pulse_term( 'product' ), 'many' => site_pulse_term( 'product', 'many' ) ],
			'service' => [ 'one' => site_pulse_term( 'service' ), 'many' => site_pulse_term( 'service', 'many' ) ],
		],
		// Only true for the real battleplanweb session AND not while impersonating — so "view as
		// <someone>" hides the super-admin-only controls (Grant/Revoke God) like that user sees.
		'isSuperadmin'       => site_pulse_is_superadmin( $real_user_id ) && ! site_pulse_is_impersonating(),
		// God or a System Admin — the only people who see the per-page Grant/Restrict bar.
		'isSystemAdmin'      => site_pulse_is_system_admin( $eff_user_id ),
		'impersonating'      => site_pulse_is_impersonating(),
		// Whether this user has ever opened the installed (home-screen) app — used to stop nagging
		// installers with the dashboard install card. Effective user, so "view as" matches their card.
		'appInstalled'       => (bool) get_user_meta( $eff_user_id, '_sp_app_installed', true ),
		// Per-user chart style for the distribution graphs (bar | pie). Effective user.
		'chartStyle'         => get_user_meta( $eff_user_id, '_sp_chart_style', true ) === 'pie' ? 'pie' : 'bar',
		// Per-user button counts for the adaptive bottom bar: [ screen => [ key => [ n, label, icon, sel ] ] ].
		// Effective user, so "view as" shows that person's own bar.
		'barUsage'           => (object) site_pulse_bar_usage_get( $eff_user_id ),
		'storeSquareOk'      => (bool) get_user_meta( $eff_user_id, '_sp_store_square_ok', true ),
		// Whether a Claude API key is saved. Without one the bar's Ask button is shown disabled: its screen
		// finder and Ask AI both need Claude.
		'hasClaude'          => site_pulse_get_api_key() !== '',
		// Per-user remembered Action Items sort order (importance | duedate | custom).
		'actionSort'         => $action_sort,
		// Google Maps JS key for the (client-side) mileage/toll maps. Browser keys ONLY — see
		// site_pulse_maps_browser_key(). This value ends up in page source, so it must be
		// HTTP-referrer restricted in the Google Cloud Console; it must never fall back to
		// the server key, which can't be referrer-restricted.
		'mapsKey'            => $post->post_name === 'site-pulse-dashboard'
			? site_pulse_maps_browser_key()
			: '',
		// Custom icons registered through the framework `battleplan_icon_map` filter (512-viewBox,
		// fill-based). Exposed to the JS so stat cards etc. can use any registered icon by name
		// (e.g. 'speedometer'). Value = the inner SVG path string for that icon.
		'icons'              => array_map(
			fn( $i ) => is_array( $i ) ? (string) ( $i[0] ?? '' ) : (string) $i,
			apply_filters( 'battleplan_icon_map', [] )
		),
		// Review platforms (sp_review_sources) — label + logo slug + whether replies are possible.
		// The review card reads this instead of branching on "is it Facebook", so a new platform
		// needs no JS change at all. `icon` is already filesystem-checked server-side, so an empty
		// value means "no logo file" and the card draws its monogram fallback.
		'reviewSources'      => sp_review_sources(),
		// Where those logos live. Adding a platform's icon = dropping {slug}.webp in here.
		'logoBase'           => get_template_directory_uri() . '/common/logos',
		// Sign-off appended to every review reply (Settings → Reviews). The server does the appending;
		// the reply form only shows it, so the replier isn't surprised by text they didn't type.
		'replySignature'     => function_exists( 'sp_reviews_reply_signature' ) ? sp_reviews_reply_signature() : '',
	] );
}

// Hand a logged-in user a FRESH nonce so a long-idle tab can keep saving. WordPress nonces expire after
// ~24h, so a page left open overnight sends a dead nonce and every save fails — losing whatever the user
// typed. There's deliberately NO nonce check here (the whole point is the old one may be expired); being
// logged in is the gate. A logged-OUT visitor never reaches this handler — admin-ajax echoes '0', which
// the client reads as "your login itself expired".
add_action( 'wp_ajax_site_pulse_refresh_nonce', 'site_pulse_ajax_refresh_nonce' );
function site_pulse_ajax_refresh_nonce(): void {
	// Store MEMBERS are logged in too, but they are customers, not staff — a member
	// must never be handed the nonce every Site Pulse endpoint trusts.
	if ( function_exists( 'sp_member_only' ) && sp_member_only() ) wp_send_json_error( [ 'message' => 'Not a Site Pulse account.' ], 403 );
	wp_send_json_success( [ 'nonce' => wp_create_nonce( 'site_pulse_nonce' ) ] );
}


/*--------------------------------------------------------------
# User Roles & Capabilities
--------------------------------------------------------------*/

function site_pulse_register_wp_roles(): void {
	add_role( 'site_pulse_user', 'Site Pulse User', [ 'read' => true ] );
	add_role( 'site_pulse_admin', 'Site Pulse Admin', [ 'read' => true, 'manage_site_pulse' => true ] );
}

add_action( 'admin_init', function() {
	if ( get_option('site_pulse_roles_registered') !== '1' ) {
		site_pulse_register_wp_roles();
		update_option( 'site_pulse_roles_registered', '1' );
	}
} );


/*--------------------------------------------------------------
# Permission Helpers
--------------------------------------------------------------*/

function site_pulse_get_role( int $role_id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('roles') . " WHERE id = %d",
		$role_id
	), ARRAY_A );
	return $row ?: null;
}

/*--------------------------------------------------------------
# Roles — capability helpers (module-grouped grid support)
--------------------------------------------------------------*/

/** God, or a user who can manage roles (a "system admin"). Gates the per-page Grant/Restrict bar. */
function site_pulse_is_system_admin( int $user_id ): bool {
	return site_pulse_is_god( $user_id ) || site_pulse_user_can( $user_id, 'manage_roles' );
}

/** Every catalog capability owned by a module (via the cap→module map). */
function site_pulse_module_caps( string $module ): array {
	$map  = site_pulse_cap_module_map();  // cap => owning module
	$caps = [];
	foreach ( site_pulse_capability_catalog_all() as $cap => $label ) {
		if ( ( $map[ $cap ] ?? null ) === $module ) $caps[] = $cap;
	}
	return $caps;
}

/** Whether a cap is an admin/"manage" capability (Module Manager gets these; Module User doesn't). */
function site_pulse_cap_is_admin( string $cap ): bool {
	return strpos( $cap, 'manage_' ) === 0 || in_array( $cap, [ 'upload_forms', 'import_data' ], true );
}

/**
 * The capability catalog grouped BY MODULE for the permission grids — one group per module (in registry
 * order) with its caps, plus a trailing "General" group for caps owned by no module. Uses the DISPLAY
 * catalog (module-off caps hidden), so an off module simply doesn't appear.
 * Returns: [ { key, label, caps: [ { cap, label, admin } ] } ].
 */
function site_pulse_capability_catalog_grouped(): array {
	$catalog = site_pulse_capability_catalog();   // display catalog (module-filtered)
	$map     = site_pulse_cap_module_map();        // cap => owning module
	$modules = function_exists( 'site_pulse_modules' ) ? site_pulse_modules() : [];

	$groups = [];
	foreach ( $modules as $mslug => $mod ) {
		$groups[ $mslug ] = [ 'key' => $mslug, 'label' => trim( wp_strip_all_tags( html_entity_decode( (string) $mod['label'] ) ) ), 'caps' => [] ];
	}
	$core = [ 'key' => 'core', 'label' => 'General', 'caps' => [] ];

	foreach ( $catalog as $cap => $label ) {
		$entry = [ 'cap' => $cap, 'label' => $label, 'admin' => site_pulse_cap_is_admin( $cap ) ];
		$m = $map[ $cap ] ?? null;
		if ( $m !== null && isset( $groups[ $m ] ) ) $groups[ $m ]['caps'][] = $entry;
		else $core['caps'][] = $entry;
	}

	$out = [];
	foreach ( $groups as $g ) { if ( $g['caps'] ) $out[] = $g; }
	if ( $core['caps'] ) $out[] = $core;
	return $out;
}

function site_pulse_get_role_by_slug( string $slug ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('roles') . " WHERE slug = %s",
		$slug
	), ARRAY_A );
	return $row ?: null;
}

function site_pulse_get_all_roles( bool $include_god = false ): array {
	global $wpdb;
	$where = $include_god ? "WHERE is_active = 1" : "WHERE is_active = 1 AND slug != 'god'";
	return $wpdb->get_results(
		"SELECT * FROM " . site_pulse_table('roles') . " $where ORDER BY hierarchy_level DESC",
		ARRAY_A
	) ?: [];
}

/**
 * The catalog of assignable capabilities (cap => friendly label). Single source of truth
 * for the Tiers editor's checkbox grid and for validating saved capabilities. `god_mode` is
 * intentionally excluded — it is internal and only the (hidden) God tier carries it.
 */
function site_pulse_capability_catalog_all(): array {
	// Ordered so every non-"manage" capability comes first, then all the admin "Manage …" ones grouped
	// at the end (submit_mileage sits with the other submit/view caps). The Tiers / per-user grids draw
	// a divider above the first "Manage" item, so this grouping keeps regular vs admin caps cleanly split.
	$cat = [];
	// Per-report submit/view caps, generated from the report templates — so adding or renaming a report
	// flows straight into the Roles & Individual permission grids. Keyed on the immutable slug; label uses
	// the (renameable) report name, e.g. "Submit GM Bi-Weekly Reports" / "View all GM Bi-Weekly Reports".
	foreach ( site_pulse_get_all_report_templates() as $t ) {
		$name   = (string) $t['name'];
		$plural = $name . ( substr( $name, -1 ) === 's' ? '' : 's' );
		$cat[ site_pulse_report_submit_cap( (string) $t['slug'] ) ] = 'Submit ' . $plural;
		$cat[ site_pulse_report_view_cap( (string) $t['slug'] ) ]   = 'View all ' . $plural;
	}
	// Website Content: five levels per managed content type (includes-site-pulse-content.php).
	if ( function_exists( 'sp_content_caps_catalog' ) ) $cat = array_merge( $cat, sp_content_caps_catalog() );
	return array_merge( $cat, [
		'view_gm_action_items'         => 'View all GM action items',
		'view_supervisor_action_items' => 'View all supervisor action items',
		'view_chat'         => 'Use Chat',
		'view_action_items' => 'View Action Items',
		'view_notes'        => 'Use Notes',
		'use_ai_assistant'  => 'Use AI Assistant',
		'view_forms'        => 'View Forms',
		'view_reviews'      => 'View reviews',
		'view_surveys'      => 'View comment cards',
		'view_directory'    => 'View company directory',
		'view_marketing'    => 'View this site’s marketing reports',
		'view_fleet'        => 'View the site fleet',
		'view_emails'       => 'View customer emails',
		'view_routed_emails' => 'View routed emails addressed to me',
		'view_customer_messages' => 'View customer messages (FB/IG)',
		'view_customers'         => 'View customers',
		'send_customer_push'     => 'Send customer notifications',
		'view_schedule_requests' => 'View scheduling requests',
		'view_bookings'          => 'View all bookings',
		'view_orders'            => 'View orders',
		'view_own_bookings'      => 'View own bookings only',
		'use_shift_scheduling'   => 'Use shift scheduling (my schedule, claim OT, PDO, coverage)',
		'view_jobsites'          => 'View jobsites',
		'add_jobsites'           => 'Add jobsites (and edit their own)',
		'view_events'            => 'View events',
		'see_superadmin'    => 'See protected admin in lists',
		'view_activity_log' => 'View the activity log',
		'submit_mileage'    => 'Submit mileage',
		'view_tolls'                 => 'Tolls (reconcile)',
		'view_vehicle_expenses'      => 'Vehicle Expenses',
		'view_business_meals'        => 'Business Meals',
		'view_competitive_shopping'  => 'Competitive Shopping',
		'view_other_expenses'        => 'Other Expenses',
		'view_travel_expenses'       => 'Travel Expenses',
		'view_expense_overview'      => 'Expense Report Overview',
		// A PREFERENCE, not access (see site_pulse_preference_caps) — off unless a role/person is given it.
		'remember_charge_to'         => 'Remember last &quot;Charge To&quot; (defaults the next expense/mileage form to it)',
		'approve_expense_reports'    => 'Approve expense reports (supervisor queue)',
		'view_approved_expense_reports' => 'View approved expense reports (archive)',
		'import_data'       => 'Import reports &amp; comment cards',
		// "Manage …" block, ordered to follow the admin menu.
		'manage_users'         => 'Manage users',
		'manage_roles'         => 'Manage roles',
		'manage_locations'     => 'Manage home bases',
		'manage_templates'     => 'Manage reports',
		'manage_ai_prompts'    => 'Manage AI prompts',
		'manage_form_repositories' => 'Manage form repositories',
		'manage_mileage'       => 'Manage mileage settings',
		'upload_forms'         => 'Manage forms',
		'manage_settings'      => 'Manage site defaults',
		'manage_notifications' => 'Manage notifications',
		'manage_api_keys'      => 'Manage API keys',
		'manage_surveys'       => 'Manage comment cards',
		'delete_surveys'       => 'Delete comment cards',
		'manage_reviews'       => 'Manage reviews &amp; replies',
		'manage_directory'     => 'Manage company directory',
		'manage_fleet'         => 'Manage the site fleet',
		'manage_emails'        => 'Manage customer emails',
		'manage_routed_emails' => 'Manage all routed emails (see everyone\'s)',
		'manage_customer_messages' => 'Reply to customer messages (FB/IG)',
		'manage_customers'         => 'Manage customers',
		'manage_schedule_requests' => 'Manage scheduling requests',
		'manage_bookings'          => 'Book, reschedule &amp; cancel for customers',
		'delete_bookings'          => 'Permanently delete bookings (test bookings)',
		'manage_booking_services'  => 'Manage services, resources &amp; availability',
		'manage_booking_payments'  => 'Manage passes, memberships &amp; refunds',
		'manage_booking_settings'  => 'Manage booking settings',
		'manage_orders'            => 'Process, fulfill &amp; cancel orders',
		'manage_products'          => 'Manage products, variants &amp; inventory',
		'manage_store_payments'    => 'Refund orders &amp; view payment records',
		'manage_store_settings'    => 'Manage store settings',
		'manage_jobsites'          => 'Edit &amp; delete everyone\'s jobsites',
		'manage_events'            => 'Add, edit &amp; delete events',
		'manage_shift_schedules'   => 'Supervise shift scheduling (members, approvals, duty, logs)',
		'manage_shift_settings'    => 'Manage shift scheduling settings (shifts, agency, disciplines)',
	] );
}

/**
 * The catalog as SHOWN to admins (Tiers editor, per-user override grid) and as
 * granted to god — the full set minus any capability whose module is currently
 * off. Stored role/override caps are always validated against
 * site_pulse_capability_catalog_all() (not this), so toggling a module off never
 * strips a saved capability; it just sleeps until the module is re-enabled.
 */
function site_pulse_capability_catalog(): array {
	$all  = site_pulse_capability_catalog_all();
	$keep = array_flip( site_pulse_filter_caps_by_module( array_keys( $all ) ) );
	return array_intersect_key( $all, $keep );
}

function site_pulse_get_user_profile( int $user_id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('user_profiles') . " WHERE user_id = %d",
		$user_id
	), ARRAY_A );
	return $row ?: null;
}

/**
 * Parse a stored per-user capability-override blob into a clean cap => bool map. Overrides are
 * sparse — only the capabilities that differ from the role default are present. Anything not in
 * the catalog is dropped, so a renamed/removed capability can never linger.
 */
function site_pulse_parse_overrides( $raw ): array {
	if ( empty( $raw ) ) return [];
	$decoded = json_decode( (string) $raw, true );
	if ( ! is_array( $decoded ) ) return [];
	// Validate against the FULL catalog (not the module-filtered one) so a stored
	// override for an off module is preserved, not silently dropped on the next save.
	$catalog = site_pulse_capability_catalog_all();
	$out = [];
	foreach ( $decoded as $cap => $on ) {
		if ( isset( $catalog[ $cap ] ) ) $out[ $cap ] = (bool) $on;
	}
	return $out;
}

/**
 * A user's effective capabilities: their ACCESS ROLE's capabilities (the software permission dimension),
 * then per-user overrides applied on top (an override of true grants a cap the access role lacks; false
 * revokes one it grants). Falls back to the legacy POSITION caps when no access role is assigned yet, so
 * behavior is identical before the migration runs. THE single source of truth — used by
 * site_pulse_user_can() for server-side AJAX gating, the dashboard template, and the JS localization.
 */
function site_pulse_effective_caps( int $user_id ): array {
	$caps = site_pulse_stored_caps( $user_id );   // role capabilities + per-user overrides

	// A god sees and can do everything, all the time — the FULL capability catalog, never
	// module-filtered. (Impersonation passes the impersonated user's id here, so this only
	// applies when a god is acting as themselves; an impersonated god gets the user's real caps.)
	// The ONE exception is preference caps: they are UX defaults, not access, so they stay opt-in
	// for a god too — otherwise a "default off" preference would be permanently on for gods.
	if ( site_pulse_is_god( $user_id ) ) {
		$prefs = site_pulse_preference_caps();
		$all   = array_values( array_diff( array_keys( site_pulse_capability_catalog_all() ), $prefs ) );
		return array_merge( $all, array_values( array_intersect( $caps, $prefs ) ), [ 'god_mode' ] );
	}

	// Caps owned by an off module go inert here — the single runtime chokepoint for
	// site_pulse_user_can() and the dashboard's per-user nav. Stored caps are untouched.
	return site_pulse_filter_caps_by_module( $caps );
}

/**
 * The capabilities STORED for a user — their access role's capability list with their per-user
 * overrides applied on top (an override of true grants a cap the role lacks; false revokes one it
 * grants). No god shortcut and no module filtering; site_pulse_effective_caps() adds both.
 */
function site_pulse_stored_caps( int $user_id ): array {
	$profile = site_pulse_get_user_profile( $user_id );
	if ( ! $profile ) return [];

	$role = site_pulse_get_role( (int) $profile['role_id'] );
	$caps = $role ? ( json_decode( $role['capabilities'], true ) ?: [] ) : [];
	$caps = array_values( array_filter( (array) $caps, static fn( $c ) => $c !== 'god_mode' ) );

	foreach ( site_pulse_parse_overrides( $profile['capability_overrides'] ?? null ) as $cap => $on ) {
		if ( $on ) {
			if ( ! in_array( $cap, $caps, true ) ) $caps[] = $cap;
		} else {
			$caps = array_values( array_diff( $caps, [ $cap ] ) );
		}
	}
	return $caps;
}

/**
 * PREFERENCE capabilities — catalog entries that switch on a convenience behavior rather than grant
 * access to anything. They live in the same Roles / Individual grids (so they can be turned on per role
 * AND per person), but they are deliberately left OUT of every blanket grant: god's "everything" set,
 * the dashboard's god branch, and the seeded full-access roles. That keeps "default off" honest —
 * nobody gets one without somebody ticking the box.
 */
function site_pulse_preference_caps(): array {
	return [ 'remember_charge_to' ];
}

function site_pulse_user_can( int $user_id, string $capability ): bool {
	return in_array( $capability, site_pulse_effective_caps( $user_id ), true );
}

function site_pulse_get_team_user_ids( int $supervisor_id ): array {
	global $wpdb;
	return $wpdb->get_col( $wpdb->prepare(
		"SELECT user_id FROM " . site_pulse_table('user_profiles') . " WHERE supervisor_id = %d AND status = 'active'",
		$supervisor_id
	) ) ?: [];
}

// Active user IDs whose Site Pulse role has the given slug (e.g. 'manager' = GMs, 'supervisor').
function site_pulse_user_ids_with_role( string $role_slug ): array {
	global $wpdb;
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT up.user_id
		 FROM " . site_pulse_table('user_profiles') . " up
		 INNER JOIN " . site_pulse_table('roles') . " r ON r.id = up.role_id
		 WHERE r.slug = %s AND up.status = 'active'",
		$role_slug
	) ) ?: [] );
}

/**
 * The set of submitter user IDs whose reports/action items $viewer may see, driven by the
 * report-visibility capabilities (keyed on the submitter's role = the report type):
 *   - view_gm_reports         → all GMs (role 'manager')
 *   - view_supervisor_reports → all supervisors (role 'supervisor')
 * The viewer always sees their own. Returns the (always non-empty) list of user IDs — to see
 * every report a role simply holds both type caps.
 */
function site_pulse_visible_report_user_ids( int $viewer_id ): array {
	$ids = [ $viewer_id ]; // own
	if ( site_pulse_user_can( $viewer_id, 'view_gm_reports' ) ) {
		$ids = array_merge( $ids, site_pulse_user_ids_with_role( 'manager' ) );
	}
	if ( site_pulse_user_can( $viewer_id, 'view_supervisor_reports' ) ) {
		$ids = array_merge( $ids, site_pulse_user_ids_with_role( 'supervisor' ) );
	}
	return array_values( array_unique( array_map( 'intval', $ids ) ) );
}

/**
 * Whose ACTION ITEMS $viewer may see. Separate from report visibility and OFF by default — everyone
 * sees only their own unless their tier holds the action-item view caps:
 *   - view_gm_action_items         → all GMs (role 'manager')
 *   - view_supervisor_action_items → all supervisors (role 'supervisor')
 * The viewer always sees their own. (Gods get the whole catalog via site_pulse_effective_caps, so
 * they hold both caps automatically.)
 */
function site_pulse_visible_action_item_user_ids( int $viewer_id ): array {
	$ids = [ $viewer_id ]; // own
	if ( site_pulse_user_can( $viewer_id, 'view_gm_action_items' ) ) {
		$ids = array_merge( $ids, site_pulse_user_ids_with_role( 'manager' ) );
	}
	if ( site_pulse_user_can( $viewer_id, 'view_supervisor_action_items' ) ) {
		$ids = array_merge( $ids, site_pulse_user_ids_with_role( 'supervisor' ) );
	}
	return array_values( array_unique( array_map( 'intval', $ids ) ) );
}

// Every user BELOW a viewer in the supervisor tree (their whole org chain, not just direct reports).
// Walks supervisor_id downward breadth-first: Joel → Ed & Patrick → Ed's GMs, Patrick's GMs, … A
// $seen set guards against misconfigured cycles. Returns the flat list of descendant user IDs.
function site_pulse_get_descendant_user_ids( int $viewer_id ): array {
	$descendants = [];
	$seen        = [ $viewer_id => true ];
	$queue       = array_map( 'intval', site_pulse_get_team_user_ids( $viewer_id ) );
	while ( $queue ) {
		$uid = (int) array_shift( $queue );
		if ( isset( $seen[ $uid ] ) ) continue;
		$seen[ $uid ]   = true;
		$descendants[]  = $uid;
		foreach ( site_pulse_get_team_user_ids( $uid ) as $child ) {
			$child = (int) $child;
			if ( ! isset( $seen[ $child ] ) ) $queue[] = $child;
		}
	}
	return array_values( array_unique( $descendants ) );
}

// The store IDs a viewer "manages" = the stores of EVERY user beneath them in the supervisor tree
// (recursive, so a regional manager over several supervisors sees all of their stores). Drives the
// "My Stores" default filter in GM Reports. Empty for viewers with no one under them.
function site_pulse_managed_location_ids( int $viewer_id ): array {
	$loc_ids = [];
	foreach ( site_pulse_get_descendant_user_ids( $viewer_id ) as $tid ) {
		$p = site_pulse_get_user_profile( (int) $tid );
		if ( $p && (int) $p['location_id'] ) $loc_ids[] = (int) $p['location_id'];
	}
	return array_values( array_unique( $loc_ids ) );
}

function site_pulse_can_view_report( int $viewer_id, array $report ): bool {
	if ( (int) $report['user_id'] === $viewer_id ) return true; // always your own
	$tpl = site_pulse_get_template( (int) $report['template_id'] );
	return $tpl && site_pulse_can_view_all_report( $viewer_id, $tpl ); // per-report view-all cap (legacy honored)
}


/*--------------------------------------------------------------
# Settings Helpers
--------------------------------------------------------------*/

/**
 * What this business calls the things it sells or books: 'product' (Store, default Product/Products,
 * e.g. Artwork) and 'service' (Booking, default Service/Services, e.g. Retreats). Set in Settings →
 * E-Commerce (store_name_one / _many) and Settings → Booking (booking_name_one / _many).
 * $form: 'one' | 'many'. Lower-case it at the call site when it sits mid-sentence.
 */
function site_pulse_term( string $key, string $form = 'one' ): string {
	static $cache = [];
	$defaults = [ 'product' => [ 'Product', 'Products', 'store_' ], 'service' => [ 'Service', 'Services', 'booking_' ] ];
	if ( ! isset( $defaults[ $key ] ) ) return '';
	if ( ! isset( $cache[ $key ] ) ) {
		[ $one, $many, $prefix ] = $defaults[ $key ];
		$set_one  = trim( site_pulse_get_setting( $prefix . 'name_one', '' ) );
		$set_many = trim( site_pulse_get_setting( $prefix . 'name_many', '' ) );
		$cache[ $key ] = [
			'one'  => $set_one !== '' ? $set_one : ( $set_many !== '' ? $set_many : $one ),
			'many' => $set_many !== '' ? $set_many : ( $set_one !== '' ? $set_one : $many ),
		];
	}
	return $cache[ $key ][ $form === 'many' ? 'many' : 'one' ];
}

function site_pulse_get_setting( string $key, string $default = '' ): string {
	global $wpdb;
	$val = $wpdb->get_var( $wpdb->prepare(
		"SELECT config_value FROM " . site_pulse_table('config') . " WHERE config_key = %s",
		$key
	) );
	if ( $val !== null ) return $val;

	$option = get_option( 'site_pulse', [] );
	if ( isset( $option[ $key ] ) ) return $option[ $key ];

	return $default;
}

/**
 * The site's own logo, for the sidebar/mobile header when no header_logo_url is configured — so a
 * client install shows its company logo (white box + "Powered by Battle Plan Site Pulse") with no
 * per-site setup. Same lookup as the rest of the framework: customer_info['logo'], then the
 * uploads-folder logo.webp → .png → .jpg. '' if none.
 */
function site_pulse_default_logo(): string {
	$ci = function_exists( 'customer_info' ) ? customer_info() : [];
	if ( ! empty( $ci['logo'] ) ) return is_array( $ci['logo'] ) ? (string) ( $ci['logo']['url'] ?? '' ) : (string) $ci['logo'];
	foreach ( [ 'logo.webp', 'logo.png', 'logo.jpg' ] as $f ) {
		if ( is_file( WP_CONTENT_DIR . '/uploads/' . $f ) ) return content_url( '/uploads/' . $f );
	}
	return '';
}

function site_pulse_set_setting( string $key, string $value ): void {
	global $wpdb;
	$exists = $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table('config') . " WHERE config_key = %s",
		$key
	) );
	if ( $exists ) {
		$wpdb->update( site_pulse_table('config'), [ 'config_value' => $value ], [ 'config_key' => $key ] );
	} else {
		$wpdb->insert( site_pulse_table('config'), [ 'config_key' => $key, 'config_value' => $value ] );
	}
}


/*--------------------------------------------------------------
# Location Helpers
--------------------------------------------------------------*/

function site_pulse_get_location( int $id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('locations') . " WHERE id = %d",
		$id
	), ARRAY_A );
	return $row ?: null;
}

function site_pulse_get_all_locations( bool $active_only = true, bool $stores_only = false ): array {
	global $wpdb;
	$conds = [];
	if ( $active_only ) $conds[] = "status = 'active'";
	if ( $stores_only ) $conds[] = "is_store = 1";
	$where = $conds ? 'WHERE ' . implode( ' AND ', $conds ) : '';
	return $wpdb->get_results(
		"SELECT * FROM " . site_pulse_table('locations') . " $where ORDER BY display_order, name",
		ARRAY_A
	) ?: [];
}


/*--------------------------------------------------------------
# Report Template Helpers
--------------------------------------------------------------*/

function site_pulse_get_template( int $id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('report_templates') . " WHERE id = %d",
		$id
	), ARRAY_A );
	return $row ?: null;
}

function site_pulse_get_template_by_slug( string $slug ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('report_templates') . " WHERE slug = %s",
		$slug
	), ARRAY_A );
	return $row ?: null;
}

// Drop Down field option sources — live site lists a Drop Down can pull its choices from, so a report
// can reuse (e.g.) the current restaurant list instead of a hand-typed one. key => label for the
// editor; site_pulse_resolve_option_source() returns the current string values (resolved at render).
function site_pulse_field_option_sources(): array {
	return [
		'stores'    => 'Restaurants / Stores',
		'locations' => 'All Locations',
		'people'    => 'People',
		'roles'     => 'Roles',
	];
}

function site_pulse_resolve_option_source( string $key ): array {
	static $cache = [];
	if ( isset( $cache[ $key ] ) ) return $cache[ $key ];
	$vals = [];
	switch ( $key ) {
		case 'stores':
			foreach ( site_pulse_get_all_locations( true, true )  as $l ) $vals[] = (string) $l['name'];
			break;
		case 'locations':
			foreach ( site_pulse_get_all_locations( true, false ) as $l ) $vals[] = (string) $l['name'];
			break;
		case 'people':
			foreach ( site_pulse_get_all_users( true ) as $u ) $vals[] = (string) ( $u['display_name'] ?: $u['user_login'] );
			break;
		case 'roles':
			foreach ( site_pulse_get_all_roles() as $r ) $vals[] = (string) $r['label'];
			break;
	}
	$vals = array_values( array_filter( array_map( 'trim', $vals ), 'strlen' ) );
	return $cache[ $key ] = $vals;
}

function site_pulse_get_template_fields( int $template_id, bool $include_archived = true ): array {
	global $wpdb;
	// Archived fields (display_order >= 999) are retired questions kept ONLY so past reports that
	// already have answers for them still render. Exclude them from blank new-report forms and the
	// template editor (pass false); include them when rendering/saving/emailing an existing report.
	$arch = $include_archived ? '' : ' AND display_order < 999';
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('report_fields') . " WHERE template_id = %d" . $arch . " ORDER BY display_order",
		$template_id
	), ARRAY_A ) ?: [];
	// A Drop Down bound to a live site list gets its options filled in here, so the submission form (which
	// just JSON-parses `options`) always sees the CURRENT list without any client-side changes.
	$sources = site_pulse_field_option_sources();
	foreach ( $rows as &$f ) {
		$src = (string) ( $f['option_source'] ?? '' );
		if ( 'select' === (string) ( $f['field_type'] ?? '' ) && '' !== $src && isset( $sources[ $src ] ) ) {
			$f['options'] = wp_json_encode( site_pulse_resolve_option_source( $src ) );
		}
	}
	unset( $f );
	return $rows;
}

/**
 * All report templates (active by default) — the source of truth for the dynamic per-report capabilities,
 * viewing tabs, and submit picker. Cached per-request so the capability catalog (called a lot) is cheap.
 */
function site_pulse_get_all_report_templates( bool $active_only = true ): array {
	static $cache = [];
	$k = $active_only ? 'a' : 'all';
	if ( isset( $cache[ $k ] ) ) return $cache[ $k ];
	global $wpdb;
	$where = $active_only ? "WHERE is_active = 1" : "";
	$rows  = $wpdb->get_results( "SELECT * FROM " . site_pulse_table('report_templates') . " $where ORDER BY display_order, id", ARRAY_A ) ?: [];
	return $cache[ $k ] = $rows;
}

// Per-report capability keys (stable — keyed on the immutable slug, so renaming a report keeps its caps).
function site_pulse_report_submit_cap( string $slug ): string { return 'submit_report_' . $slug; }
function site_pulse_report_view_cap( string $slug ): string { return 'view_report_' . $slug; }

function site_pulse_report_legacy_view_cap( array $tpl ): string {
	$r = (string) ( $tpl['required_role_slug'] ?? '' );
	if ( 'supervisor' === $r ) return 'view_supervisor_reports';
	if ( 'manager' === $r )    return 'view_gm_reports';
	return '';
}

// Parse a stored CSV of user IDs (submit_user_ids / view_user_ids) into an int array.
function site_pulse_parse_user_id_csv( $csv ): array {
	if ( is_array( $csv ) ) $parts = $csv;
	else $parts = array_filter( array_map( 'trim', explode( ',', (string) $csv ) ), 'strlen' );
	return array_values( array_unique( array_map( 'intval', $parts ) ) );
}

// Parse a stored CSV of role slugs (submit_role_slugs / view_role_slugs) into a sanitized slug array.
function site_pulse_parse_slug_csv( $csv ): array {
	if ( is_array( $csv ) ) $parts = $csv;
	else $parts = explode( ',', (string) $csv );
	$parts = array_filter( array_map( 'sanitize_key', array_map( 'trim', $parts ) ), 'strlen' );
	return array_values( array_unique( $parts ) );
}

// Is $user_id's role slug in $slug_csv? (Shared by the "Who Submits / Who Views" role checks below.)
function site_pulse_user_role_in_csv( int $user_id, $slug_csv ): bool {
	$slugs = site_pulse_parse_slug_csv( $slug_csv );
	if ( ! $slugs ) return false;
	$prof = site_pulse_get_user_profile( $user_id );
	$role = $prof ? site_pulse_get_role( (int) $prof['role_id'] ) : null;
	return $role && in_array( (string) ( $role['slug'] ?? '' ), $slugs, true );
}

// Can $user_id SUBMIT this report? Per-report cap, OR the "Who Submits" assignment (any of its roles /
// any of its people), OR the legacy required_role_slug match. All additive — configuring the pickers
// only GRANTS access; it never removes what the caps system already allows.
function site_pulse_can_submit_report( int $user_id, array $tpl ): bool {
	if ( site_pulse_is_god( $user_id ) ) return true;
	if ( site_pulse_user_can( $user_id, site_pulse_report_submit_cap( (string) $tpl['slug'] ) ) ) return true;
	if ( in_array( $user_id, site_pulse_parse_user_id_csv( $tpl['submit_user_ids'] ?? '' ), true ) ) return true;
	if ( site_pulse_user_role_in_csv( $user_id, $tpl['submit_role_slugs'] ?? '' ) ) return true;
	// Legacy: role matches required_role_slug and holds the blanket submit_reports cap.
	$role_slug = (string) ( $tpl['required_role_slug'] ?? '' );
	if ( '' !== $role_slug && 'user' !== $role_slug && site_pulse_user_can( $user_id, 'submit_reports' )
	     && site_pulse_user_role_in_csv( $user_id, $role_slug ) ) return true;
	return false;
}

// Can $user_id VIEW ALL submissions of this report (not just their own)? Per-report cap or legacy, OR
// the "Who Views" assignment (any of its roles / any of its people). Additive, same as above.
function site_pulse_can_view_all_report( int $user_id, array $tpl ): bool {
	if ( site_pulse_is_god( $user_id ) ) return true;
	if ( site_pulse_user_can( $user_id, site_pulse_report_view_cap( (string) $tpl['slug'] ) ) ) return true;
	if ( in_array( $user_id, site_pulse_parse_user_id_csv( $tpl['view_user_ids'] ?? '' ), true ) ) return true;
	if ( site_pulse_user_role_in_csv( $user_id, $tpl['view_role_slugs'] ?? '' ) ) return true;
	$legacy = site_pulse_report_legacy_view_cap( $tpl );
	return '' !== $legacy && site_pulse_user_can( $user_id, $legacy );
}

// Templates $user_id may SUBMIT / VIEW-ALL (for the My-Reports picker and the dynamic viewing tabs).
function site_pulse_submittable_templates( int $user_id ): array {
	return array_values( array_filter( site_pulse_get_all_report_templates(), fn( $t ) => site_pulse_can_submit_report( $user_id, $t ) ) );
}
function site_pulse_viewable_report_templates( int $user_id ): array {
	return array_values( array_filter( site_pulse_get_all_report_templates(), fn( $t ) => site_pulse_can_view_all_report( $user_id, $t ) ) );
}

// How many submitted/draft reports exist for a template — gates deletion (block if any).
function site_pulse_template_report_count( int $template_id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM " . site_pulse_table('reports') . " WHERE template_id = %d", $template_id
	) );
}

/**
 * One-time unification migration (additive, non-destructive): reports move from three hard-coded caps
 * (submit_reports / view_gm_reports / view_supervisor_reports) to per-report caps. This:
 *  1. Backfills each template's frequency + first-due from the old per-type schedule settings.
 *  2. Adds the matching per-report caps to every role / user-override that holds a legacy report cap,
 *     so permissions survive even after a later Roles-grid save (which drops caps no longer in the
 *     catalog). Legacy caps are LEFT in place (harmless) — the cap-check helpers also honor them, so the
 *     app keeps working the instant this deploys, before or after the migration runs.
 * Guarded by an option flag.
 */
function site_pulse_migrate_report_caps_unified(): void {
	if ( get_option( 'site_pulse_report_caps_unified' ) ) return;

	global $wpdb;
	$tpl_tbl   = site_pulse_table('report_templates');
	$templates = $wpdb->get_results( "SELECT * FROM $tpl_tbl", ARRAY_A ) ?: [];
	if ( ! $templates ) return; // nothing to migrate yet — try again next load

	// 1) Backfill frequency + first-due onto templates from the legacy per-type settings.
	$prefix_for = [ 'manager' => 'gm', 'supervisor' => 'supervisor' ];
	foreach ( $templates as $t ) {
		if ( ! empty( $t['report_anchor'] ) ) continue;
		$pfx = $prefix_for[ (string) $t['required_role_slug'] ] ?? '';
		if ( '' === $pfx ) continue;
		$freq   = (string) site_pulse_get_setting( $pfx . '_report_frequency', '' );
		$anchor = (string) site_pulse_get_setting( $pfx . '_report_anchor', '' );
		$upd = [];
		if ( '' !== $freq )   $upd['frequency']     = $freq;
		if ( '' !== $anchor ) { $upd['report_anchor'] = $anchor; $upd['send_reminders'] = 1; } // had a schedule → keep reminders on
		if ( $upd ) $wpdb->update( $tpl_tbl, $upd, [ 'id' => (int) $t['id'] ] );
	}

	// 2) Legacy → new cap mapping.
	$gm  = site_pulse_get_template_by_slug( 'manager-biweekly' );
	$sup = site_pulse_get_template_by_slug( 'supervisor-biweekly' );
	$submit_by_role = []; // role_slug => [ submit_report_{slug}, ... ] (the reports that role submits)
	foreach ( $templates as $t ) {
		$rs = (string) $t['required_role_slug'];
		if ( '' !== $rs ) $submit_by_role[ $rs ][] = site_pulse_report_submit_cap( (string) $t['slug'] );
	}

	// Roles.
	$roles_tbl = site_pulse_table('roles');
	foreach ( $wpdb->get_results( "SELECT id, slug, capabilities FROM $roles_tbl", ARRAY_A ) ?: [] as $r ) {
		$caps = json_decode( (string) $r['capabilities'], true ) ?: [];
		$add  = [];
		if ( $gm  && in_array( 'view_gm_reports', $caps, true ) )         $add[] = site_pulse_report_view_cap( (string) $gm['slug'] );
		if ( $sup && in_array( 'view_supervisor_reports', $caps, true ) ) $add[] = site_pulse_report_view_cap( (string) $sup['slug'] );
		if ( in_array( 'submit_reports', $caps, true ) ) $add = array_merge( $add, $submit_by_role[ (string) $r['slug'] ] ?? [] );
		$new = array_values( array_unique( array_merge( $caps, $add ) ) );
		if ( count( $new ) !== count( $caps ) ) {
			$wpdb->update( $roles_tbl, [ 'capabilities' => wp_json_encode( $new ), 'updated_at' => current_time( 'mysql' ) ], [ 'id' => (int) $r['id'] ] );
		}
	}

	// Per-user capability overrides (grant a new cap wherever the matching legacy one is granted).
	$up_tbl = site_pulse_table('user_profiles');
	foreach ( $wpdb->get_results( "SELECT user_id, role_id, capability_overrides FROM $up_tbl WHERE capability_overrides IS NOT NULL AND capability_overrides <> ''", ARRAY_A ) ?: [] as $p ) {
		$ov = site_pulse_parse_overrides( $p['capability_overrides'] );
		if ( ! $ov ) continue;
		$changed = false;
		if ( $gm  && ! empty( $ov['view_gm_reports'] ) && ! isset( $ov[ site_pulse_report_view_cap( (string) $gm['slug'] ) ] ) ) { $ov[ site_pulse_report_view_cap( (string) $gm['slug'] ) ] = true; $changed = true; }
		if ( $sup && ! empty( $ov['view_supervisor_reports'] ) && ! isset( $ov[ site_pulse_report_view_cap( (string) $sup['slug'] ) ] ) ) { $ov[ site_pulse_report_view_cap( (string) $sup['slug'] ) ] = true; $changed = true; }
		if ( ! empty( $ov['submit_reports'] ) ) {
			$role = site_pulse_get_role( (int) $p['role_id'] );
			foreach ( $submit_by_role[ (string) ( $role['slug'] ?? '' ) ] ?? [] as $sc ) {
				if ( ! isset( $ov[ $sc ] ) ) { $ov[ $sc ] = true; $changed = true; }
			}
		}
		if ( $changed ) $wpdb->update( $up_tbl, [ 'capability_overrides' => wp_json_encode( $ov ) ], [ 'user_id' => (int) $p['user_id'] ] );
	}

	update_option( 'site_pulse_report_caps_unified', '1' );
}


/*--------------------------------------------------------------
# Report Submission & Retrieval
--------------------------------------------------------------*/

function site_pulse_create_report( int $template_id, int $user_id, int $location_id, string $period_start, string $period_end ): int {
	global $wpdb;
	$now = current_time( 'mysql' );
	$wpdb->insert(
		site_pulse_table('reports'),
		[
			'template_id'         => $template_id,
			'user_id'             => $user_id,
			'location_id'         => $location_id,
			'report_period_start' => $period_start,
			'report_period_end'   => $period_end,
			'status'              => 'draft',
			'created_at'          => $now,
			'updated_at'          => $now,
		],
		[ '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
	);
	return (int) $wpdb->insert_id;
}

function site_pulse_save_answer( int $report_id, int $field_id, string $field_key, $value ): void {
	global $wpdb;
	$data = [
		'report_id' => $report_id,
		'field_id'  => $field_id,
		'field_key' => $field_key,
	];

	if ( is_numeric( $value ) && ! is_string( $value ) ) {
		$data['answer_numeric'] = $value;
		$data['answer_text']    = (string) $value;
	} elseif ( is_array( $value ) ) {
		$data['answer_json'] = wp_json_encode( $value );
		$data['answer_text'] = wp_json_encode( $value );
	} else {
		$data['answer_text'] = (string) $value;
	}

	$wpdb->replace( site_pulse_table('report_answers'), $data );
}

// Mark a report submitted. $notify = false skips the log + "Report submitted" notifications so a caller can
// run them after replying (site_pulse_ajax_save_report does — notifications may email/push, which is slow).
function site_pulse_submit_report( int $report_id, bool $notify = true ): bool {
	global $wpdb;
	$now = current_time( 'mysql' );
	$updated = $wpdb->update(
		site_pulse_table('reports'),
		[ 'status' => 'submitted', 'submitted_at' => $now, 'updated_at' => $now ],
		[ 'id' => $report_id ],
		[ '%s', '%s', '%s' ],
		[ '%d' ]
	);

	if ( $updated && $notify ) site_pulse_report_submitted_notify( $report_id );

	return (bool) $updated;
}

function site_pulse_report_submitted_notify( int $report_id ): void {
	$report = site_pulse_get_report( $report_id );
	if ( ! $report ) return;
	$user = get_userdata( $report['user_id'] );
	$loc  = site_pulse_get_location( $report['location_id'] );
	$msg  = sprintf( '%s submitted a report for %s (%s – %s)',
		$user ? $user->display_name : 'Unknown',
		$loc ? $loc['name'] : 'Unknown Location',
		$report['report_period_start'],
		$report['report_period_end']
	);

	site_pulse_log( 'report_submitted', $msg, [ 'report_id' => $report_id ] );

	// One "Report submitted" event for every report type. The contextual recipients adapt to
	// who submitted: User = the submitter, User's Supervisor = their direct supervisor — so a
	// GM's report notifies their Supervisor, a Supervisor's report notifies their Owner, etc.
	site_pulse_dispatch_notification( 'report_submitted', (int) $report['user_id'], $msg, $report_id, 'report' );
}

/**
 * Send the JSON success reply NOW, then run $after with the connection already closed — so slow follow-up
 * work (the AI action-item pass, email, push) never holds the phone past WP Engine's ~60s gateway limit,
 * which showed managers "Error saving report" on a report that had actually saved. Needs PHP-FPM
 * (fastcgi_finish_request — WP Engine has it). Without it, $after runs inline first (the old behavior) and
 * its int result, if any, lands in $data['pending_count'].
 */
function site_pulse_reply_then( array $data, callable $after ): void {
	if ( ! function_exists( 'fastcgi_finish_request' ) ) {
		$n = $after();
		if ( is_int( $n ) ) $data['pending_count'] = $n;
		wp_send_json_success( $data );
	}
	ignore_user_abort( true );
	@set_time_limit( 300 );
	status_header( 200 );
	header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
	echo wp_json_encode( [ 'success' => true, 'data' => $data ] );
	// Flush every output buffer first (functions.php opens one for its final-HTML search & replace) — the
	// connection only closes on what has actually left PHP, or the reply would wait for $after after all.
	while ( ob_get_level() > 0 ) ob_end_flush();
	fastcgi_finish_request();
	try {
		$after();
	} catch ( \Throwable $e ) {
		error_log( 'site_pulse_reply_then: ' . $e->getMessage() );
	}
	exit;
}

function site_pulse_get_report( int $id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('reports') . " WHERE id = %d",
		$id
	), ARRAY_A );
	return $row ?: null;
}

function site_pulse_get_report_answers( int $report_id ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('report_answers') . " WHERE report_id = %d",
		$report_id
	), ARRAY_A ) ?: [];
}

function site_pulse_get_previous_report( int $template_id, int $location_id, int $exclude_report_id = 0 ): ?array {
	if ( ! $template_id || ! $location_id ) return null;

	global $wpdb;
	$where  = "template_id = %d AND location_id = %d AND status = 'submitted'";
	$values = [ $template_id, $location_id ];

	if ( $exclude_report_id ) {
		$where    .= " AND id != %d";
		$values[]  = $exclude_report_id;
	}

	$prev = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, report_period_start, report_period_end FROM " . site_pulse_table('reports') . "
		 WHERE $where
		 ORDER BY report_period_end DESC, submitted_at DESC
		 LIMIT 1",
		...$values
	), ARRAY_A );
	if ( ! $prev ) return null;

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT field_key, answer_text FROM " . site_pulse_table('report_answers') . " WHERE report_id = %d",
		(int) $prev['id']
	), ARRAY_A ) ?: [];

	$map = [];
	foreach ( $rows as $row ) {
		if ( ! empty( $row['field_key'] ) && trim( (string) $row['answer_text'] ) !== '' ) {
			$map[ $row['field_key'] ] = $row['answer_text'];
		}
	}

	return [
		'date'    => $prev['report_period_start'],
		'answers' => $map,
	];
}

function site_pulse_get_reports( array $args = [] ): array {
	global $wpdb;
	$where  = [ "1=1" ];
	$values = [];

	if ( ! empty( $args['user_id'] ) ) {
		$where[]  = "r.user_id = %d";
		$values[] = (int) $args['user_id'];
	}
	if ( ! empty( $args['location_id'] ) ) {
		$where[]  = "r.location_id = %d";
		$values[] = (int) $args['location_id'];
	}
	if ( ! empty( $args['template_id'] ) ) {
		$where[]  = "r.template_id = %d";
		$values[] = (int) $args['template_id'];
	}
	// Filter by report TYPE = the template's required_role_slug ('manager' = GM reports,
	// 'supervisor' = Supervisor reports). Lets the GM/Supervisor review tabs scope by type.
	if ( ! empty( $args['template_role'] ) ) {
		$where[]  = "r.template_id IN ( SELECT id FROM " . site_pulse_table('report_templates') . " WHERE required_role_slug = %s )";
		$values[] = $args['template_role'];
	}
	if ( ! empty( $args['status'] ) ) {
		$where[]  = "r.status = %s";
		$values[] = $args['status'];
	}
	if ( ! empty( $args['period_start'] ) ) {
		$where[]  = "r.report_period_start >= %s";
		$values[] = $args['period_start'];
	}
	if ( ! empty( $args['period_end'] ) ) {
		$where[]  = "r.report_period_end <= %s";
		$values[] = $args['period_end'];
	}
	if ( ! empty( $args['user_ids'] ) ) {
		$placeholders = implode( ',', array_fill( 0, count( $args['user_ids'] ), '%d' ) );
		$where[]      = "r.user_id IN ($placeholders)";
		$values       = array_merge( $values, array_map( 'intval', $args['user_ids'] ) );
	}
	if ( ! empty( $args['location_ids'] ) ) {
		$placeholders = implode( ',', array_fill( 0, count( $args['location_ids'] ), '%d' ) );
		$where[]      = "r.location_id IN ($placeholders)";
		$values       = array_merge( $values, array_map( 'intval', $args['location_ids'] ) );
	}

	$order_by = $args['order_by'] ?? 'r.report_period_end DESC, r.created_at DESC';
	$limit    = isset( $args['limit'] ) ? (int) $args['limit'] : 50;
	$offset   = isset( $args['offset'] ) ? (int) $args['offset'] : 0;

	$sql = "SELECT r.*, l.name AS location_name, u.display_name AS author_name, t.required_role_slug AS template_role, t.name AS template_name
			FROM " . site_pulse_table('reports') . " r
			LEFT JOIN " . site_pulse_table('locations') . " l ON l.id = r.location_id
			LEFT JOIN {$wpdb->users} u ON u.ID = r.user_id
			LEFT JOIN " . site_pulse_table('report_templates') . " t ON t.id = r.template_id
			WHERE " . implode( ' AND ', $where ) . "
			ORDER BY $order_by
			LIMIT $limit OFFSET $offset";

	if ( $values ) {
		$sql = $wpdb->prepare( $sql, ...$values );
	}

	return $wpdb->get_results( $sql, ARRAY_A ) ?: [];
}


/*--------------------------------------------------------------
# User Management
--------------------------------------------------------------*/

function site_pulse_create_user( array $data ): array {
	$username = sanitize_user( $data['username'] );
	$email    = sanitize_email( $data['email'] ?? $username . '@placeholder.local' );
	$password = $data['password'] ?? wp_generate_password( 12, true );

	if ( username_exists( $username ) ) {
		return [ 'success' => false, 'error' => 'Username already exists.' ];
	}

	$wp_user_id = wp_create_user( $username, $password, $email );
	if ( is_wp_error( $wp_user_id ) ) {
		return [ 'success' => false, 'error' => $wp_user_id->get_error_message() ];
	}

	wp_update_user( [
		'ID'           => $wp_user_id,
		'first_name'   => sanitize_text_field( $data['first_name'] ?? '' ),
		'last_name'    => sanitize_text_field( $data['last_name'] ?? '' ),
		'display_name' => trim( ( $data['first_name'] ?? '' ) . ' ' . ( $data['last_name'] ?? '' ) ) ?: $username,
		'role'         => 'site_pulse_user',
	] );

	global $wpdb;
	$now = current_time( 'mysql' );
	$wpdb->insert(
		site_pulse_table('user_profiles'),
		[
			'user_id'                  => $wp_user_id,
			'role_id'                  => (int) ( $data['role_id'] ?? 0 ),
			'location_id'              => (int) ( $data['location_id'] ?? 0 ),
			'supervisor_id'            => (int) ( $data['supervisor_id'] ?? 0 ),
			'mileage_home_location_id' => (int) ( $data['mileage_home_location_id'] ?? 0 ),
			'employee_id'              => sanitize_text_field( $data['employee_id'] ?? '' ),
			'status'                   => 'active',
			'created_at'               => $now,
			'updated_at'               => $now,
		],
		[ '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ]
	);

	site_pulse_log( 'user_created', sprintf( 'Created user %s', $username ), [ 'wp_user_id' => $wp_user_id ] );

	return [ 'success' => true, 'user_id' => $wp_user_id, 'password' => $password ];
}

function site_pulse_get_all_users( bool $active_only = true, bool $include_god = false ): array {
	global $wpdb;
	$conditions = [];
	if ( $active_only ) $conditions[] = "up.status = 'active'";
	// Hide the protected super-admin (battleplanweb), not the whole God role — other Gods stay visible.
	// NULL-safe so orphaned profiles (no WP user) still appear for cleanup. The superadmin is revealed
	// only to viewers explicitly granted the see_superadmin capability (role default or per-user override).
	$show_super = $include_god || site_pulse_can_see_superadmin();
	if ( ! $show_super ) $conditions[] = "( u.user_login IS NULL OR u.user_login != 'battleplanweb' )";
	$where = $conditions ? "WHERE " . implode( ' AND ', $conditions ) : "";
	$rows = $wpdb->get_results(
		"SELECT up.*, u.user_login, u.user_email, u.display_name, r.slug AS role_slug, r.label AS role_label, r.hierarchy_level AS role_rank, l.name AS location_name,
		        hb.address AS home_address, hb.is_private AS home_is_private
		 FROM " . site_pulse_table('user_profiles') . " up
		 LEFT JOIN {$wpdb->users} u ON u.ID = up.user_id
		 LEFT JOIN " . site_pulse_table('roles') . " r ON r.id = up.role_id
		 LEFT JOIN " . site_pulse_table('locations') . " l ON l.id = up.location_id
		 LEFT JOIN " . site_pulse_table('mileage_locations') . " hb ON hb.id = up.mileage_home_location_id
		 $where
		 ORDER BY u.display_name",
		ARRAY_A
	) ?: [];

	// Optional: show the superadmin under a friendly alias in the app, WITHOUT changing its WP display_name.
	$alias = (string) apply_filters( 'site_pulse_superadmin_alias', '' );
	if ( '' !== $alias ) {
		foreach ( $rows as &$row ) {
			if ( ( $row['user_login'] ?? '' ) === 'battleplanweb' ) $row['display_name'] = $alias;
		}
		unset( $row );
	}
	return $rows;
}


/*--------------------------------------------------------------
# Activity tracking (last-active + app-installed)
--------------------------------------------------------------*/

// Stamp the REAL logged-in user's last-active time (throttled to once / 2 min to avoid write spam).
// "Real" not effective, so a god impersonating someone doesn't mark that person active.
function site_pulse_touch_last_active(): void {
	// Always stamp the REAL logged-in user, never the effective/impersonated one. So a god
	// impersonating Bill marks the GOD active (it's the god actually using the app), and Bill is
	// only marked active when Bill's own session uses it. (Impersonation is a meta flag, not a login
	// switch, so get_current_user_id() stays the god throughout.)
	$uid = get_current_user_id();
	if ( ! $uid ) return;
	$last = (int) get_user_meta( $uid, '_sp_last_active', true );
	if ( time() - $last >= 120 ) update_user_meta( $uid, '_sp_last_active', time() );
}

// Fires on every Site Pulse AJAX call (the SPA polls regularly), so "last active" reflects real use.
add_action( 'init', function () {
	if ( ! is_user_logged_in() || ! wp_doing_ajax() ) return;
	$action = isset( $_REQUEST['action'] ) ? (string) $_REQUEST['action'] : '';
	if ( strpos( $action, 'site_pulse' ) !== 0 && strpos( $action, 'sp_' ) !== 0 ) return;
	site_pulse_touch_last_active();
}, 1 );

// Also stamp on every login — guarantees a sign-in is recorded even if the dashboard is served from
// cache and the user leaves before the SPA fires its first poll.
add_action( 'wp_login', function ( $login, $user ) {
	if ( $user instanceof WP_User && $user->ID ) update_user_meta( $user->ID, '_sp_last_active', time() );
}, 10, 2 );

// The installed-PWA client pings this when it detects it's running standalone (home-screen app), so
// we know which users have actually installed it (adoption) and can stop nudging them.
add_action( 'wp_ajax_site_pulse_record_app_open', 'site_pulse_ajax_record_app_open' );
function site_pulse_ajax_record_app_open(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = get_current_user_id();
	if ( $uid ) {
		update_user_meta( $uid, '_sp_app_installed', 1 );
		update_user_meta( $uid, '_sp_app_open_at', time() );
	}
	wp_send_json_success();
}

// Remember a user's chart style (bar | pie) for the distribution graphs. Preferences are READ from the
// effective user (so "view as" shows exactly their view); while a god is viewing-as, a toggle is
// on-screen only and saved to nobody — it neither overwrites that person's choice nor the god's own.
add_action( 'wp_ajax_site_pulse_set_chart_style', 'site_pulse_ajax_set_chart_style' );
function site_pulse_ajax_set_chart_style(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = get_current_user_id();
	if ( ! $uid ) wp_send_json_error();
	$style = ( ( $_POST['style'] ?? '' ) === 'pie' ) ? 'pie' : 'bar';
	if ( ! site_pulse_is_impersonating() ) update_user_meta( $uid, '_sp_chart_style', $style );
	wp_send_json_success( [ 'style' => $style ] );
}

/* ---- Adaptive bottom bar: which buttons each person presses on each screen ----
   The bar puts a person's most-pressed buttons for a screen in its slots, left-most first (JS spRenderBar).
   Stored per user in one meta row, _sp_bar_usage: [ screen => [ key => [ 'n' => count, 'label', 'icon',
   'sel' => the CSS selector that finds the button again ] ] ]. Counts decay: when a screen's total passes
   SITE_PULSE_BAR_DECAY_AT, every count on it is halved and the ones under 1 drop, so a habit that changed
   last month gives way to this month's. At most 24 buttons a screen are remembered (the least pressed go).
   Like the chart style, a god viewing-as someone saves nothing. */
const SITE_PULSE_BAR_DECAY_AT = 200;

function site_pulse_bar_usage_get( int $user_id ): array {
	$u = get_user_meta( $user_id, '_sp_bar_usage', true );
	return is_array( $u ) ? $u : [];
}

add_action( 'wp_ajax_site_pulse_bar_usage', 'site_pulse_ajax_bar_usage' );
function site_pulse_ajax_bar_usage(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = get_current_user_id();
	if ( ! $uid ) wp_send_json_error();
	if ( site_pulse_is_impersonating() ) wp_send_json_success();   // viewing-as: on-screen only

	$hits = json_decode( wp_unslash( (string) ( $_POST['hits'] ?? '' ) ), true );
	if ( ! is_array( $hits ) ) wp_send_json_error();

	$usage = site_pulse_bar_usage_get( $uid );
	foreach ( array_slice( $hits, 0, 40, true ) as $screen => $buttons ) {
		$screen = sanitize_key( (string) $screen );
		if ( $screen === '' || ! is_array( $buttons ) ) continue;
		$row = $usage[ $screen ] ?? [];
		foreach ( array_slice( $buttons, 0, 40, true ) as $key => $b ) {
			$key = substr( sanitize_text_field( (string) $key ), 0, 160 );
			if ( $key === '' || ! is_array( $b ) ) continue;
			$add = max( 0, min( 50, (int) ( $b['n'] ?? 0 ) ) );
			if ( ! $add ) continue;
			$was = $row[ $key ] ?? [];   // a field the update leaves out keeps its saved value
			$row[ $key ] = [
				'n'     => (float) ( $was['n'] ?? 0 ) + $add,
				'label' => substr( sanitize_text_field( (string) ( $b['label'] ?? '' ) ), 0, 40 ) ?: ( $was['label'] ?? '' ),
				'icon'  => sanitize_key( (string) ( $b['icon'] ?? '' ) ) ?: ( $was['icon'] ?? '' ),
				'sel'   => substr( wp_strip_all_tags( (string) ( $b['sel'] ?? '' ) ), 0, 200 ) ?: ( $was['sel'] ?? '' ),
			];
		}
		// Decay, then keep the 24 most pressed.
		if ( array_sum( array_column( $row, 'n' ) ) > SITE_PULSE_BAR_DECAY_AT ) {
			foreach ( $row as $k => $b ) {
				$row[ $k ]['n'] = round( $b['n'] / 2, 2 );
				if ( $row[ $k ]['n'] < 1 ) unset( $row[ $k ] );
			}
		}
		uasort( $row, fn( $a, $b ) => $b['n'] <=> $a['n'] );
		$usage[ $screen ] = array_slice( $row, 0, 24, true );
	}
	update_user_meta( $uid, '_sp_bar_usage', $usage );
	wp_send_json_success();
}

add_action( 'wp_ajax_site_pulse_store_square_ok', 'site_pulse_ajax_store_square_ok' );
function site_pulse_ajax_store_square_ok(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = get_current_user_id();
	if ( ! $uid ) wp_send_json_error();
	if ( ! site_pulse_is_impersonating() ) update_user_meta( $uid, '_sp_store_square_ok', 1 );
	wp_send_json_success();
}

// Remember the user's Action Items sort order so it loads that way next time (same view-as rule).
add_action( 'wp_ajax_site_pulse_set_action_sort', 'site_pulse_ajax_set_action_sort' );
function site_pulse_ajax_set_action_sort(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = get_current_user_id();
	if ( ! $uid ) wp_send_json_error();
	$sort = in_array( $_POST['sort'] ?? '', [ 'importance', 'duedate', 'custom' ], true ) ? $_POST['sort'] : 'importance';
	if ( ! site_pulse_is_impersonating() ) update_user_meta( $uid, '_sp_action_sort', $sort );
	wp_send_json_success( [ 'sort' => $sort ] );
}


/*--------------------------------------------------------------
# AJAX Handlers
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_login', 'site_pulse_ajax_login' );
add_action( 'wp_ajax_nopriv_site_pulse_login', 'site_pulse_ajax_login' );
function site_pulse_ajax_login(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$username = sanitize_user( $_POST['username'] ?? '' );
	// Field is `sp_pass`, not `password`: WP Engine's WAF strips a POST field named
	// `password` on non-login endpoints (admin-ajax.php), which would blank the password
	// here and break every login. Accept the old name as a fallback for safety.
	$password = $_POST['sp_pass'] ?? ( $_POST['password'] ?? '' );

	if ( empty( $username ) || empty( $password ) ) {
		wp_send_json_error( [ 'message' => 'Please enter your username and password.' ] );
	}

	$user = wp_authenticate( $username, $password );
	if ( is_wp_error( $user ) ) {
		wp_send_json_error( [ 'message' => 'Invalid username or password.' ] );
	}

	$profile = site_pulse_get_user_profile( $user->ID );
	$is_wp_admin = in_array( 'administrator', (array) $user->roles, true );

	if ( ! $is_wp_admin && ( ! $profile || $profile['status'] !== 'active' ) ) {
		wp_send_json_error( [ 'message' => 'Your account is not active. Please contact an administrator.' ] );
	}

	wp_set_current_user( $user->ID );
	wp_set_auth_cookie( $user->ID, true );

	// If they signed in with the shared default password, flag them so the dashboard forces
	// a password change before they can use the app. A non-default login clears the flag.
	$default = site_pulse_default_password();
	if ( $default !== '' ) {
		update_user_meta( $user->ID, 'site_pulse_force_pw', hash_equals( $default, (string) $password ) ? '1' : '0' );
	}

	site_pulse_log( 'login', sprintf( '%s logged in', $user->display_name ) );

	wp_send_json_success( [ 'redirect' => home_url( '/site-pulse-dashboard/' ) ] );
}

add_action( 'wp_ajax_site_pulse_logout', 'site_pulse_ajax_logout' );
function site_pulse_ajax_logout(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	wp_logout();
	wp_send_json_success( [ 'redirect' => home_url( '/site-pulse-login/' ) ] );
}

/*--------------------------------------------------------------
# Forced Password Change (shared default password)
--------------------------------------------------------------*/

// The shared temporary password handed out to new users. Anyone whose password is still
// this exact string is forced to pick a new one before they can use the app. Filterable so
// a deployment can change the default, or disable the gate entirely by returning ''.
function site_pulse_default_password(): string {
	return (string) apply_filters( 'site_pulse_default_password', 'Pa55w0rd@2026!' );
}

// Whether $user_id is still on the default password and must change it. The verdict is
// cached in user meta so we only run the (relatively expensive) bcrypt check once: after
// that it's a plain meta read. The cache is reset to '1'/'0' whenever the password changes
// through a Site Pulse path (login, admin reset, or the forced-change screen below).
function site_pulse_must_change_password( int $user_id ): bool {
	if ( ! $user_id ) return false;

	// Every NEW user must set their own password before using the app — they're handed a generic one,
	// so force a change until they've completed it once (regardless of what that generic password is).
	// Existing users are backfilled as "done" on upgrade so this only affects accounts created after.
	if ( ! get_user_meta( $user_id, 'site_pulse_first_login_done', true ) ) return true;

	$default = site_pulse_default_password();
	if ( $default === '' ) return false;

	$flag = get_user_meta( $user_id, 'site_pulse_force_pw', true );
	if ( $flag === '' ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) return false;
		$flag = wp_check_password( $default, $user->user_pass, $user_id ) ? '1' : '0';
		update_user_meta( $user_id, 'site_pulse_force_pw', $flag );
	}
	return $flag === '1';
}

// Drop the cached force-pw verdict whenever a password changes through WordPress's OWN flows — the
// wp-admin Users screen (profile_update) or a lost-password reset (after_password_reset) — so the next
// dashboard load re-evaluates against the new password. Without this, resetting someone back to the
// shared default OUTSIDE Site Pulse leaves a stale '0' and the forced-change screen never appears.
// (Site Pulse's own login / user-editor paths already set the flag explicitly, so they're unaffected.)
add_action( 'profile_update',        'site_pulse_clear_force_pw_cache', 10, 1 );
add_action( 'after_password_reset',  'site_pulse_clear_force_pw_cache', 10, 1 );
function site_pulse_clear_force_pw_cache( $user ): void {
	$user_id = $user instanceof WP_User ? (int) $user->ID : (int) $user;
	if ( $user_id ) delete_user_meta( $user_id, 'site_pulse_force_pw' );
}

// Process the new password from the forced-change screen. Runs on template_redirect — before
// any output — so we can reset the auth cookie (wp_set_password invalidates it) and redirect.
// On a validation error we stash a message and let the dashboard re-render the form with it.
add_action( 'template_redirect', 'site_pulse_force_password_change_handler' );
function site_pulse_force_password_change_handler(): void {
	if ( empty( $_POST['sp_force_pw_submit'] ) ) return;
	if ( ! is_user_logged_in() ) return;
	if ( site_pulse_is_impersonating() ) return; // god is just viewing — not their own gate

	$user_id = get_current_user_id();
	if ( ! site_pulse_must_change_password( $user_id ) ) return;

	if ( ! isset( $_POST['sp_force_pw_nonce'] ) || ! wp_verify_nonce( $_POST['sp_force_pw_nonce'], 'sp_force_pw_' . $user_id ) ) {
		$GLOBALS['sp_force_pw_error'] = 'Your session expired. Please try again.';
		return;
	}

	// Field names dodge `password` (WP Engine's WAF strips it) and arrive slash-escaped.
	$new  = (string) wp_unslash( $_POST['sp_new_pass']  ?? '' );
	$new2 = (string) wp_unslash( $_POST['sp_new_pass2'] ?? '' );

	if ( strlen( $new ) < 8 ) {
		$GLOBALS['sp_force_pw_error'] = 'Your new password must be at least 8 characters.';
		return;
	}
	if ( $new !== $new2 ) {
		$GLOBALS['sp_force_pw_error'] = "The two passwords don't match.";
		return;
	}
	if ( hash_equals( site_pulse_default_password(), $new ) ) {
		$GLOBALS['sp_force_pw_error'] = 'Please choose a password different from the temporary one.';
		return;
	}

	// wp_set_password() invalidates the current auth cookie, so re-issue one to stay logged in.
	wp_set_password( $new, $user_id );
	update_user_meta( $user_id, 'site_pulse_force_pw', '0' );
	update_user_meta( $user_id, 'site_pulse_first_login_done', '1' ); // they've now set their own password
	wp_set_current_user( $user_id );
	wp_set_auth_cookie( $user_id, true );
	site_pulse_log( 'password_changed', 'Replaced the temporary password with a new one' );

	wp_safe_redirect( home_url( '/site-pulse-dashboard/' ) );
	exit;
}

// The blocking "choose a new password" screen, styled like the Site Pulse login. Rendered by
// the dashboard page (returns its HTML) whenever the logged-in user is still on the default.
function site_pulse_render_force_password_screen(): string {
	$app_name = site_pulse_get_setting( 'app_name', 'Site Pulse' );
	$logo_url = site_pulse_get_setting( 'login_logo_url', '' );
	$error    = $GLOBALS['sp_force_pw_error'] ?? '';
	$nonce    = wp_create_nonce( 'sp_force_pw_' . get_current_user_id() );
	$logout   = wp_logout_url( home_url( '/site-pulse-login/' ) );

	$html  = '<div id="sp-login-wrap"><div class="sp-login-box">';
	$html .=   '<div class="sp-login-header">';
	if ( $logo_url ) {
		$html .= '<img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $app_name ) . '" class="sp-login-logo">';
	}
	$html .=     '<h1>Choose a New Password</h1>';
	$html .=     '<p>For your security, please replace the temporary password before you continue.</p>';
	$html .=   '</div>';

	$html .=   '<form id="sp-force-pw-form" method="post" action="" autocomplete="off" novalidate>';
	$html .=     '<input type="hidden" name="sp_force_pw_submit" value="1">';
	$html .=     '<input type="hidden" name="sp_force_pw_nonce" value="' . esc_attr( $nonce ) . '">';
	$html .=     '<div class="sp-form-group">';
	$html .=       '<label for="sp-new-pass">New Password</label>';
	$html .=       '<input type="password" id="sp-new-pass" name="sp_new_pass" autocomplete="new-password" minlength="8" required placeholder="At least 8 characters">';
	$html .=     '</div>';
	$html .=     '<div class="sp-form-group">';
	$html .=       '<label for="sp-new-pass2">Confirm New Password</label>';
	$html .=       '<input type="password" id="sp-new-pass2" name="sp_new_pass2" autocomplete="new-password" minlength="8" required placeholder="Re-enter your new password">';
	$html .=     '</div>';
	if ( $error ) {
		$html .= '<div class="sp-form-error" role="alert" style="display:block;">' . esc_html( $error ) . '</div>';
	}
	$html .=     '<button type="submit" class="sp-btn sp-btn--primary sp-btn--block">Save New Password</button>';
	$html .=   '</form>';
	$html .=   '<p class="sp-login-foot"><a href="' . esc_url( $logout ) . '">Log out</a></p>';
	$html .= '</div></div>';

	return $html;
}

add_action( 'wp_ajax_site_pulse_save_report', 'site_pulse_ajax_save_report' );
function site_pulse_ajax_save_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id     = site_pulse_effective_user_id();
	$template_id = (int) ( $_POST['template_id'] ?? 0 );
	$report_id   = (int) ( $_POST['report_id'] ?? 0 );
	// WordPress slash-escapes all superglobals, so an apostrophe arrives as \'.
	// Unslash before sanitizing/saving or the backslash gets stored (HGTV\'s).
	$answers     = wp_unslash( $_POST['answers'] ?? [] );
	$action_type = sanitize_text_field( $_POST['action_type'] ?? 'save' );

	// Per-report submit permission (submit_report_{slug}, with legacy submit_reports honored during the
	// transition). Any submit_reports-holder can save any template on the backend was the OLD rule; now it's
	// scoped to the specific report being saved.
	$submit_tpl = $template_id ? site_pulse_get_template( $template_id ) : null;
	if ( ! $user_id || ! $submit_tpl || ! site_pulse_can_submit_report( $user_id, $submit_tpl ) ) {
		wp_send_json_error( [ 'message' => 'You do not have permission to submit this report.' ] );
	}

	$profile = site_pulse_get_user_profile( $user_id );
	if ( ! $profile ) {
		wp_send_json_error( [ 'message' => 'User profile not found.' ] );
	}

	// Retry protection: the form sends one token per report form. If an earlier request with this token already
	// created the report (its reply was lost — a timeout on a bad connection), reuse that report instead of
	// creating a duplicate. A new report form always has a new token, so two genuine reports still save apart.
	$token     = substr( preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $_POST['submit_token'] ?? '' ) ) ), 0, 40 );
	$token_key = $token ? 'sp_report_tok_' . md5( $user_id . '|' . $token ) : '';
	$is_retry  = false;
	if ( ! $report_id && $token_key ) {
		$prev = (int) get_transient( $token_key );
		if ( $prev ) { $report_id = $prev; $is_retry = true; }
	}

	if ( ! $report_id ) {
		$period_start = sanitize_text_field( $_POST['period_start'] ?? '' );
		$period_end   = sanitize_text_field( $_POST['period_end'] ?? '' );

		if ( ! $period_start || ! $period_end ) {
			wp_send_json_error( [ 'message' => 'Report period is required.' ] );
		}

		$report_id = site_pulse_create_report( $template_id, $user_id, (int) $profile['location_id'], $period_start, $period_end );
		if ( $report_id && $token_key ) set_transient( $token_key, $report_id, DAY_IN_SECONDS );
	}

	if ( ! $report_id ) {
		wp_send_json_error( [ 'message' => 'Failed to create report.' ] );
	}

	$report = site_pulse_get_report( $report_id );
	if ( ! $report || (int) $report['user_id'] !== $user_id ) {
		wp_send_json_error( [ 'message' => 'You cannot edit this report.' ] );
	}
	// A retry of a submit that already went through: answers are re-saved below, but the submit work
	// (status, notifications, action items / email) is NOT run a second time.
	$already_submitted = $is_retry && ( $report['status'] ?? '' ) === 'submitted';

	$fields = site_pulse_get_template_fields( $template_id );
	$field_map = [];
	foreach ( $fields as $f ) {
		$field_map[ $f['field_key'] ] = $f;
	}

	foreach ( $answers as $key => $value ) {
		$key = sanitize_key( $key );
		if ( isset( $field_map[ $key ] ) ) {
			site_pulse_save_answer( $report_id, (int) $field_map[ $key ]['id'], $key, sanitize_textarea_field( $value ) );
		}
	}

	// Submit: the status flips now (so the list shows it submitted the moment the phone hears back); the slow
	// follow-ups — the "Report submitted" notifications, then the AI action-item pass or the email-on-submit
	// — run AFTER the reply (site_pulse_reply_then), so they can never time the phone out.
	$after = null;
	if ( $action_type === 'submit' && ! $already_submitted ) {
		site_pulse_submit_report( $report_id, false );
		// A report with an "email on submit" recipient (set per-report in Settings → Reports) is a lean
		// data report: email it and skip the AI action-item pass. Otherwise generate action items as usual.
		$tpl      = $submit_tpl ?: site_pulse_get_template( $template_id );
		$email_to = $tpl ? trim( (string) ( $tpl['email_on_submit'] ?? '' ) ) : '';
		$after    = function () use ( $report_id, $email_to ) {
			site_pulse_report_submitted_notify( $report_id );
			if ( '' !== $email_to ) {
				site_pulse_email_report_on_submit( $report_id, $email_to );
				return 0;
			}
			return site_pulse_create_action_items_from_report( $report_id );
		};
	}

	global $wpdb;
	$wpdb->update(
		site_pulse_table('reports'),
		[ 'updated_at' => current_time( 'mysql' ) ],
		[ 'id' => $report_id ]
	);

	// Submitting clears THIS user's report-due / past-due dashboard banner for THIS report — no need to X it.
	if ( 'submit' === $action_type ) {
		$due_type = 'report_due:' . (string) ( $submit_tpl['slug'] ?? '' );
		$wpdb->query( $wpdb->prepare(
			"UPDATE " . site_pulse_table('notifications') . " SET on_dashboard = 0, is_read = 1
			 WHERE user_id = %d AND on_dashboard = 1 AND type = %s",
			$user_id, $due_type
		) );
	}

	$reply = [
		'report_id'     => $report_id,
		'status'        => $action_type === 'submit' ? 'submitted' : 'draft',
		'message'       => $action_type === 'submit' ? 'Report submitted successfully.' : 'Report saved as draft.',
		'pending_count' => 0,   // action items now arrive just after (with their "need your review" notification)
	];
	if ( $after ) site_pulse_reply_then( $reply, $after );
	wp_send_json_success( $reply );
}

add_action( 'wp_ajax_site_pulse_get_reports', 'site_pulse_ajax_get_reports' );
function site_pulse_ajax_get_reports(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id = site_pulse_effective_user_id();
	$args    = [];

	// scope=own → strictly the viewer's own reports (the "My Reports" panel). The review panel passes a
	// template_id → visibility is PER-REPORT: see everyone's if the viewer can view-all THAT report,
	// otherwise just their own of it. (Legacy path, no template_id, falls back to the old visible-user set.)
	$scope       = sanitize_text_field( $_POST['scope'] ?? '' );
	$g_tmpl_id   = (int) ( $_POST['template_id'] ?? 0 );
	if ( $scope === 'own' ) {
		$args['user_id'] = $user_id;
	} elseif ( $g_tmpl_id ) {
		$tpl        = site_pulse_get_template( $g_tmpl_id );
		$can_all    = $tpl && site_pulse_can_view_all_report( $user_id, $tpl );
		if ( ! $can_all ) {
			$args['user_id'] = $user_id;                                   // own of this report only
		} elseif ( ! empty( $_POST['user_id'] ) ) {
			$args['user_id'] = (int) $_POST['user_id'];                    // narrow to one submitter
		}
	} else {
		$visible = site_pulse_visible_report_user_ids( $user_id );
		if ( ! empty( $_POST['user_id'] ) && in_array( (int) $_POST['user_id'], $visible, true ) ) {
			$args['user_id'] = (int) $_POST['user_id'];
		} else {
			$args['user_ids'] = $visible;
		}
	}

	if ( ! empty( $_POST['location_id'] ) ) $args['location_id'] = (int) $_POST['location_id'];

	// "My Stores" filter — limit to the stores the viewer manages (their team's stores). Resolved
	// server-side so the client can't widen it. No managed stores → match nothing (id 0).
	if ( ! empty( $_POST['mine'] ) ) {
		$managed = site_pulse_managed_location_ids( $user_id );
		$args['location_ids'] = $managed ?: [ 0 ];
	}

	if ( ! empty( $_POST['template_id'] ) )    $args['template_id']    = (int) $_POST['template_id'];
	if ( ! empty( $_POST['template_role'] ) )  $args['template_role']  = sanitize_text_field( $_POST['template_role'] );
	if ( ! empty( $_POST['status'] ) )       $args['status']       = sanitize_text_field( $_POST['status'] );
	if ( ! empty( $_POST['period_start'] ) ) $args['period_start'] = sanitize_text_field( $_POST['period_start'] );
	if ( ! empty( $_POST['period_end'] ) )   $args['period_end']   = sanitize_text_field( $_POST['period_end'] );
	if ( isset( $_POST['limit'] ) )          $args['limit']        = (int) $_POST['limit'];
	if ( isset( $_POST['offset'] ) )         $args['offset']       = (int) $_POST['offset'];

	$reports = site_pulse_get_reports( $args );

	wp_send_json_success( [ 'reports' => $reports ] );
}

add_action( 'wp_ajax_site_pulse_get_report_detail', 'site_pulse_ajax_get_report_detail' );
function site_pulse_ajax_get_report_detail(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id   = site_pulse_effective_user_id();
	$report_id = (int) ( $_POST['report_id'] ?? 0 );

	$report = site_pulse_get_report( $report_id );
	if ( ! $report ) {
		wp_send_json_error( [ 'message' => 'Report not found.' ] );
	}

	if ( ! site_pulse_can_view_report( $user_id, $report ) ) {
		wp_send_json_error( [ 'message' => 'You do not have permission to view this report.' ] );
	}

	$answers  = site_pulse_get_report_answers( $report_id );
	$template = site_pulse_get_template( (int) $report['template_id'] );
	$fields   = $template ? site_pulse_get_template_fields( $template['id'] ) : [];
	$location = site_pulse_get_location( (int) $report['location_id'] );
	$author   = get_userdata( (int) $report['user_id'] );

	$previous_report = site_pulse_get_previous_report(
		(int) $report['template_id'],
		(int) $report['location_id'],
		(int) $report['id']
	);

	wp_send_json_success( [
		'report'          => $report,
		'answers'         => $answers,
		'template'        => $template,
		'fields'          => $fields,
		'location'        => $location,
		'author'          => $author ? [ 'id' => $author->ID, 'name' => $author->display_name ] : null,
		'previous_report' => $previous_report,
	] );
}

add_action( 'wp_ajax_site_pulse_get_dashboard', 'site_pulse_ajax_get_dashboard' );
function site_pulse_ajax_get_dashboard(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id = site_pulse_effective_user_id();
	$profile = site_pulse_get_user_profile( $user_id );
	$role    = $profile ? site_pulse_get_role( $profile['role_id'] ) : null;

	$data = [
		'user'      => [
			'id'       => $user_id,
			'name'     => get_userdata( $user_id )->display_name ?? '',
			'role'     => $role ? $role['label'] : '',
			'location' => $profile ? site_pulse_get_location( (int) $profile['location_id'] ) : null,
		],
		'locations' => site_pulse_get_all_locations(),
		'templates' => site_pulse_get_active_templates(),
	];

	wp_send_json_success( $data );
}

function site_pulse_get_active_templates(): array {
	global $wpdb;
	return $wpdb->get_results(
		"SELECT * FROM " . site_pulse_table('report_templates') . " WHERE is_active = 1 ORDER BY display_order",
		ARRAY_A
	) ?: [];
}


/*--------------------------------------------------------------
# Admin AJAX — Users
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_admin_get_users', 'site_pulse_ajax_admin_get_users' );
function site_pulse_ajax_admin_get_users(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_users' ) ) return;

	$users     = site_pulse_get_all_users( false, false );
	$roles     = site_pulse_get_all_roles( false );
	$locations = site_pulse_get_all_locations();

	// Attach activity + app-install state for the "Last Active" / adoption columns.
	foreach ( $users as &$u ) {
		$uid = (int) ( $u['user_id'] ?? 0 );
		$u['last_active']   = $uid ? (int) get_user_meta( $uid, '_sp_last_active', true ) : 0;
		$u['app_installed'] = $uid ? ( get_user_meta( $uid, '_sp_app_installed', true ) ? 1 : 0 ) : 0;
	}
	unset( $u );

	global $wpdb;
	// Shared (non-private) approved locations for the Home Base picker. Private
	// work-from-home residences are set via the separate address field, not this list.
	$mileage_locations = $wpdb->get_results(
		"SELECT id, name, location_type FROM " . site_pulse_table('mileage_locations') . "
		 WHERE status = 'approved' AND is_private = 0 ORDER BY location_type, name",
		ARRAY_A
	) ?: [];

	wp_send_json_success( [ 'users' => $users, 'roles' => $roles, 'locations' => $locations, 'mileage_locations' => $mileage_locations, 'catalog' => site_pulse_capability_catalog() ] );
}

add_action( 'wp_ajax_site_pulse_admin_create_user', 'site_pulse_ajax_admin_create_user' );
function site_pulse_ajax_admin_create_user(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_users' ) ) return;

	$result = site_pulse_create_user( [
		'username'                 => $_POST['username'] ?? '',
		'email'                    => $_POST['email'] ?? '',
		'password'                 => $_POST['user_pass'] ?? ( $_POST['password'] ?? '' ),
		'first_name'               => $_POST['first_name'] ?? '',
		'last_name'                => $_POST['last_name'] ?? '',
		'role_id'                  => (int) ( $_POST['role_id'] ?? 0 ),
		'location_id'              => (int) ( $_POST['location_id'] ?? 0 ),
		'supervisor_id'            => (int) ( $_POST['supervisor_id'] ?? 0 ),
		'mileage_home_location_id' => (int) ( $_POST['mileage_home_location_id'] ?? 0 ),
		'employee_id'              => $_POST['employee_id'] ?? '',
	] );

	if ( $result['success'] ) {
		global $wpdb;
		// Work-from-home (no store location): set a private home as the mileage home base.
		if ( (int) ( $_POST['location_id'] ?? 0 ) === 0 && isset( $_POST['home_private_address'] ) && trim( $_POST['home_private_address'] ) !== '' ) {
			$hid = site_pulse_mileage_set_private_home( (int) $result['user_id'], sanitize_text_field( $_POST['home_private_address'] ) );
			$wpdb->update( site_pulse_table('user_profiles'), [ 'mileage_home_location_id' => $hid ], [ 'user_id' => (int) $result['user_id'] ] );
		}
		wp_send_json_success( $result );
	} else {
		wp_send_json_error( [ 'message' => $result['error'] ] );
	}
}

/**
 * Link an EXISTING WordPress user to Site Pulse by giving them a user_profiles row (and adding the
 * site_pulse_user role WITHOUT removing their existing WP roles). Unlike site_pulse_create_user()
 * this never creates a WP account — it adopts one that already exists, e.g. a client who already
 * logs into WordPress. Refuses if they already have a profile, or if linking straight to God.
 */
function site_pulse_link_existing_user( int $wp_user_id, array $data ): array {
	$user = get_user_by( 'id', $wp_user_id );
	if ( ! $user ) {
		return [ 'success' => false, 'error' => 'That WordPress user no longer exists.' ];
	}
	if ( site_pulse_get_user_profile( $wp_user_id ) ) {
		return [ 'success' => false, 'error' => 'That user is already a Site Pulse user.' ];
	}
	$role = site_pulse_get_role( (int) ( $data['role_id'] ?? 0 ) );
	if ( $role && ( $role['slug'] ?? '' ) === 'god' ) {
		return [ 'success' => false, 'error' => 'Grant God access from the user\'s edit screen, not here.' ];
	}

	// Additive: keep whatever WP role(s) they already have (administrator, editor, …) and just add ours.
	$user->add_role( 'site_pulse_user' );

	global $wpdb;
	$now = current_time( 'mysql' );
	$wpdb->insert(
		site_pulse_table('user_profiles'),
		[
			'user_id'                  => $wp_user_id,
			'role_id'                  => (int) ( $data['role_id'] ?? 0 ),
			'location_id'              => (int) ( $data['location_id'] ?? 0 ),
			'supervisor_id'            => (int) ( $data['supervisor_id'] ?? 0 ),
			'mileage_home_location_id' => (int) ( $data['mileage_home_location_id'] ?? 0 ),
			'employee_id'              => sanitize_text_field( $data['employee_id'] ?? '' ),
			'status'                   => 'active',
			'created_at'               => $now,
			'updated_at'               => $now,
		],
		[ '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ]
	);

	site_pulse_log( 'user_linked', sprintf( 'Linked existing WP user %s to Site Pulse', $user->user_login ), [ 'wp_user_id' => $wp_user_id ] );

	return [ 'success' => true, 'user_id' => $wp_user_id ];
}

/** WP users who are NOT yet Site Pulse users (no user_profiles row) — the candidates to link. */
add_action( 'wp_ajax_site_pulse_admin_get_linkable_users', 'site_pulse_ajax_admin_get_linkable_users' );
function site_pulse_ajax_admin_get_linkable_users(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_users' ) ) return;

	global $wpdb;
	$profiles = site_pulse_table( 'user_profiles' );
	$rows = $wpdb->get_results(
		"SELECT u.ID, u.user_login, u.user_email, u.display_name
		 FROM {$wpdb->users} u
		 LEFT JOIN $profiles p ON p.user_id = u.ID
		 WHERE p.user_id IS NULL
		 ORDER BY u.display_name ASC LIMIT 500",
		ARRAY_A
	) ?: [];

	$users = array_map( function ( $r ) {
		$name    = $r['display_name'] ?: $r['user_login'];
		$details = $r['user_login'] . ( $r['user_email'] ? ' · ' . $r['user_email'] : '' );
		return [ 'id' => (int) $r['ID'], 'label' => $name . ' (' . $details . ')' ];
	}, $rows );

	wp_send_json_success( [ 'users' => $users ] );
}

/** Adopt an existing WP user as a Site Pulse user (see site_pulse_link_existing_user). */
add_action( 'wp_ajax_site_pulse_admin_link_user', 'site_pulse_ajax_admin_link_user' );
function site_pulse_ajax_admin_link_user(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_users' ) ) return;

	$wp_user_id = (int) ( $_POST['wp_user_id'] ?? 0 );
	if ( $wp_user_id <= 0 ) {
		wp_send_json_error( [ 'message' => 'Pick a WordPress user.' ] );
	}
	$result = site_pulse_link_existing_user( $wp_user_id, [
		'role_id'       => (int) ( $_POST['role_id'] ?? 0 ),
		'location_id'   => (int) ( $_POST['location_id'] ?? 0 ),
		'supervisor_id' => (int) ( $_POST['supervisor_id'] ?? 0 ),
		'employee_id'   => $_POST['employee_id'] ?? '',
	] );

	if ( $result['success'] ) {
		wp_send_json_success( $result );
	} else {
		wp_send_json_error( [ 'message' => $result['error'] ] );
	}
}

add_action( 'wp_ajax_site_pulse_admin_update_user', 'site_pulse_ajax_admin_update_user' );
function site_pulse_ajax_admin_update_user(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_users' ) ) return;

	global $wpdb;
	$user_id = (int) ( $_POST['user_id'] ?? 0 );
	if ( ! $user_id ) {
		wp_send_json_error( [ 'message' => 'Invalid user.' ] );
	}

	$profile = site_pulse_get_user_profile( $user_id );
	if ( ! $profile ) {
		wp_send_json_error( [ 'message' => 'User profile not found.' ] );
	}

	$updates = [];
	if ( isset( $_POST['role_id'] ) )       $updates['role_id']       = (int) $_POST['role_id'];

	// God membership is managed ONLY via the super-admin's Grant/Revoke actions — never through
	// this form. Drop any role change that would move a user into or out of God.
	if ( isset( $updates['role_id'] ) ) {
		$cur_role = site_pulse_get_role( (int) $profile['role_id'] );
		$new_role = site_pulse_get_role( (int) $updates['role_id'] );
		$cur_god  = $cur_role && $cur_role['slug'] === 'god';
		$new_god  = $new_role && $new_role['slug'] === 'god';
		if ( $cur_god || $new_god ) unset( $updates['role_id'] );
	}
	if ( isset( $_POST['location_id'] ) )   $updates['location_id']   = (int) $_POST['location_id'];
	if ( isset( $_POST['supervisor_id'] ) ) $updates['supervisor_id'] = (int) $_POST['supervisor_id'];
	// Home base is derived from the store Location when one is set. Only a work-from-home
	// user (no location) needs an explicit private home address.
	$posted_loc = isset( $_POST['location_id'] ) ? (int) $_POST['location_id'] : (int) $profile['location_id'];
	if ( $posted_loc === 0 && isset( $_POST['home_private_address'] ) && trim( $_POST['home_private_address'] ) !== '' ) {
		$updates['mileage_home_location_id'] = site_pulse_mileage_set_private_home( $user_id, sanitize_text_field( $_POST['home_private_address'] ) );
	}
	if ( isset( $_POST['employee_id'] ) )   $updates['employee_id']   = sanitize_text_field( $_POST['employee_id'] );
	if ( isset( $_POST['status'] ) )        $updates['status']        = sanitize_text_field( $_POST['status'] );

	// Per-user capability overrides — a sparse {cap: bool} map of only the caps that differ from
	// the role default. Validated against the catalog; an empty map clears all overrides (NULL).
	if ( isset( $_POST['capability_overrides'] ) ) {
		$raw     = json_decode( (string) wp_unslash( $_POST['capability_overrides'] ), true );
		// Full catalog so overrides for an off module are kept, not wiped on save.
		$catalog = site_pulse_capability_catalog_all();
		$clean   = [];
		if ( is_array( $raw ) ) {
			foreach ( $raw as $cap => $on ) {
				if ( isset( $catalog[ $cap ] ) ) $clean[ $cap ] = (bool) $on;
			}
		}
		$updates['capability_overrides'] = $clean ? wp_json_encode( $clean ) : null;
	}

	$updates['updated_at'] = current_time( 'mysql' );

	$wpdb->update( site_pulse_table('user_profiles'), $updates, [ 'user_id' => $user_id ] );

	if ( isset( $_POST['first_name'] ) || isset( $_POST['last_name'] ) ) {
		$wp_updates = [ 'ID' => $user_id ];
		if ( isset( $_POST['first_name'] ) ) $wp_updates['first_name'] = sanitize_text_field( $_POST['first_name'] );
		if ( isset( $_POST['last_name'] ) )  $wp_updates['last_name']  = sanitize_text_field( $_POST['last_name'] );
		$wp_updates['display_name'] = trim( ( $_POST['first_name'] ?? '' ) . ' ' . ( $_POST['last_name'] ?? '' ) );
		wp_update_user( $wp_updates );
	}

	$new_pass = $_POST['new_user_pass'] ?? ( $_POST['new_password'] ?? '' );
	if ( ! empty( $new_pass ) ) {
		wp_set_password( $new_pass, $user_id );
		// If an admin (re)sets the shared default, force a change at next login; otherwise clear.
		$default = site_pulse_default_password();
		if ( $default !== '' ) {
			update_user_meta( $user_id, 'site_pulse_force_pw', hash_equals( $default, (string) wp_unslash( $new_pass ) ) ? '1' : '0' );
		}
	}

	site_pulse_log( 'user_updated', sprintf( 'Updated user #%d', $user_id ), [], $user_id );
	wp_send_json_success( [ 'message' => 'User updated.' ] );
}

add_action( 'wp_ajax_site_pulse_admin_create_profile', 'site_pulse_ajax_admin_create_profile' );
function site_pulse_ajax_admin_create_profile(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_users' ) ) return;

	global $wpdb;
	$user_id = (int) ( $_POST['user_id'] ?? 0 );
	if ( ! $user_id ) {
		wp_send_json_error( [ 'message' => 'Invalid user ID.' ] );
	}

	$existing = site_pulse_get_user_profile( $user_id );
	if ( $existing ) {
		wp_send_json_error( [ 'message' => 'Profile already exists for this user.' ] );
	}

	$now = current_time( 'mysql' );
	$wpdb->insert(
		site_pulse_table('user_profiles'),
		[
			'user_id'       => $user_id,
			'role_id'       => (int) ( $_POST['role_id'] ?? 0 ),
			'location_id'   => (int) ( $_POST['location_id'] ?? 0 ),
			'supervisor_id' => (int) ( $_POST['supervisor_id'] ?? 0 ),
			'employee_id'   => sanitize_text_field( $_POST['employee_id'] ?? '' ),
			'status'        => 'active',
			'created_at'    => $now,
			'updated_at'    => $now,
		],
		[ '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ]
	);

	site_pulse_log( 'profile_created', sprintf( 'Created profile for user #%d', $user_id ), [], $user_id );
	wp_send_json_success( [ 'message' => 'Profile created.' ] );
}


/*--------------------------------------------------------------
# Admin AJAX — Locations
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_admin_get_locations', 'site_pulse_ajax_admin_get_locations' );
function site_pulse_ajax_admin_get_locations(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_locations' ) ) return;

	wp_send_json_success( [ 'locations' => site_pulse_get_all_locations( false ) ] );
}

add_action( 'wp_ajax_site_pulse_admin_save_location', 'site_pulse_ajax_admin_save_location' );
function site_pulse_ajax_admin_save_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_locations' ) ) return;

	global $wpdb;
	$id   = (int) ( $_POST['id'] ?? 0 );
	$now  = current_time( 'mysql' );
	// WordPress slash-escapes every superglobal, so an apostrophe arrives as \' — wp_unslash()
	// before sanitizing or names like "Babe's Chicken" get stored as "Babe\'s Chicken".
	$data = [
		'name'          => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
		'location_type' => sanitize_text_field( wp_unslash( $_POST['location_type'] ?? '' ) ),
		// Whether this is a store (restaurant). Stores appear in the report location filters; non-store
		// locations (accounting office, storage, vendor) are kept off those lists. New locations default
		// to store unless the checkbox is cleared.
		'is_store'      => ( isset( $_POST['is_store'] ) ? ( (int) $_POST['is_store'] ? 1 : 0 ) : 1 ),
		'address'       => sanitize_text_field( wp_unslash( $_POST['address'] ?? '' ) ),
		'city'          => sanitize_text_field( wp_unslash( $_POST['city'] ?? '' ) ),
		'state'         => sanitize_text_field( wp_unslash( $_POST['state'] ?? '' ) ),
		'zip'           => sanitize_text_field( wp_unslash( $_POST['zip'] ?? '' ) ),
		'phone'         => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
		// Store/accounting number used to charge mileage to this location ("Charge To" on entries).
		'location_number' => sanitize_text_field( wp_unslash( $_POST['location_number'] ?? '' ) ),
		'status'        => sanitize_text_field( $_POST['status'] ?? 'active' ),
		'display_order' => (int) ( $_POST['display_order'] ?? 0 ),
		'updated_at'    => $now,
	];

	if ( empty( $data['name'] ) ) {
		wp_send_json_error( [ 'message' => 'Location name is required.' ] );
	}

	if ( $id ) {
		$wpdb->update( site_pulse_table('locations'), $data, [ 'id' => $id ] );
		site_pulse_sync_mileage_location_for_store( $id ); // keep this store's mileage home base linked
		site_pulse_log( 'location_updated', sprintf( 'Updated location: %s', $data['name'] ) );
		wp_send_json_success( [ 'message' => 'Location updated.', 'id' => $id ] );
	} else {
		$data['created_at'] = $now;
		$wpdb->insert( site_pulse_table('locations'), $data );
		$new_id = (int) $wpdb->insert_id;
		site_pulse_sync_mileage_location_for_store( $new_id ); // new store gets a linked mileage home base
		site_pulse_log( 'location_created', sprintf( 'Created location: %s', $data['name'] ) );
		wp_send_json_success( [ 'message' => 'Location created.', 'id' => $new_id ] );
	}
}

add_action( 'wp_ajax_site_pulse_admin_delete_location', 'site_pulse_ajax_admin_delete_location' );
function site_pulse_ajax_admin_delete_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_locations' ) ) return;

	global $wpdb;
	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) {
		wp_send_json_error( [ 'message' => 'Invalid location.' ] );
	}

	$wpdb->update( site_pulse_table('locations'), [ 'status' => 'inactive' ], [ 'id' => $id ] );
	site_pulse_log( 'location_deactivated', sprintf( 'Deactivated location #%d', $id ) );
	wp_send_json_success( [ 'message' => 'Location deactivated.' ] );
}

/*--------------------------------------------------------------
# Admin AJAX — Report Templates
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_admin_get_templates', 'site_pulse_ajax_admin_get_templates' );
function site_pulse_ajax_admin_get_templates(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_templates' ) ) return;

	global $wpdb;
	$templates = $wpdb->get_results(
		"SELECT * FROM " . site_pulse_table('report_templates') . " ORDER BY display_order",
		ARRAY_A
	) ?: [];

	foreach ( $templates as &$t ) {
		$t['fields'] = site_pulse_get_template_fields( (int) $t['id'], false ); // editor: hide archived (retired) questions
	}
	unset( $t );

	// Roles (excluding God) so the form's "Who Submits/Views" role pickers show real labels, plus the
	// people list for the "specific people" pickers ({user_id, name}).
	$users = array_map(
		static fn( $u ) => [ 'user_id' => (int) $u['user_id'], 'name' => (string) ( $u['display_name'] ?: $u['user_login'] ) ],
		site_pulse_get_all_users( true )
	);
	wp_send_json_success( [
		'templates'      => $templates,
		'roles'          => site_pulse_get_all_roles(),
		'users'          => $users,
		'option_sources' => site_pulse_field_option_sources(),
		'schedule'       => [
			'gm_frequency'         => site_pulse_get_setting( 'gm_report_frequency', '' ),
			'gm_anchor'            => site_pulse_get_setting( 'gm_report_anchor', '' ),
			'supervisor_frequency' => site_pulse_get_setting( 'supervisor_report_frequency', '' ),
			'supervisor_anchor'    => site_pulse_get_setting( 'supervisor_report_anchor', '' ),
		],
	] );
}

// Save the GM/Supervisor report-due schedule (frequency + starting due date). Powers the daily
// site_pulse_report_due_reminder cron (a "report due today" notification on each due date).
add_action( 'wp_ajax_site_pulse_save_report_schedule', 'site_pulse_ajax_save_report_schedule' );
function site_pulse_ajax_save_report_schedule(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_templates' ) ) return;

	global $wpdb;
	$valid    = [ '', 'weekly', 'biweekly', 'monthly' ];
	$slug_map = [ 'gm' => 'manager-biweekly', 'supervisor' => 'supervisor-biweekly' ]; // fixed report set
	$prefix   = [ 'gm' => 'GM', 'supervisor' => 'Supervisor' ];
	$tpl_tbl  = site_pulse_table( 'report_templates' );

	foreach ( [ 'gm', 'supervisor' ] as $key ) {
		$freq = sanitize_key( wp_unslash( $_POST[ $key . '_frequency' ] ?? '' ) );
		if ( ! in_array( $freq, $valid, true ) ) $freq = '';
		$anchor = sanitize_text_field( wp_unslash( $_POST[ $key . '_anchor' ] ?? '' ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $anchor ) ) $anchor = '';
		site_pulse_set_setting( $key . '_report_frequency', $freq );
		site_pulse_set_setting( $key . '_report_anchor', $anchor );

		// (continued below) Make this the single source of truth for the cadence: sync the report template's
		// frequency, and its name's frequency word — unless the admin gave it a non-standard name.
		if ( '' !== $freq ) {
			$tpl = $wpdb->get_row( $wpdb->prepare( "SELECT id, name FROM $tpl_tbl WHERE slug = %s", $slug_map[ $key ] ), ARRAY_A );
			if ( $tpl ) {
				$update = [ 'frequency' => $freq ];
				$label  = site_pulse_frequency_label( $freq );
				if ( $label && preg_match( '/^' . preg_quote( $prefix[ $key ], '/' ) . ' .+ Report$/', (string) $tpl['name'] ) ) {
					$update['name'] = $prefix[ $key ] . ' ' . $label . ' Report';
				}
				$wpdb->update( $tpl_tbl, $update, [ 'id' => (int) $tpl['id'] ] );
			}
		}
	}
	wp_send_json_success();
}

add_action( 'wp_ajax_site_pulse_admin_save_template', 'site_pulse_ajax_admin_save_template' );
function site_pulse_ajax_admin_save_template(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_templates' ) ) return;

	global $wpdb;
	$id   = (int) ( $_POST['id'] ?? 0 );
	$now  = current_time( 'mysql' );
	$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
	if ( '' === $name ) wp_send_json_error( [ 'message' => 'Report name is required.' ] );

	$anchor = (string) ( $_POST['report_anchor'] ?? '' );

	// "Who Submits" / "Who Views": each is a set of roles + a set of people (like the report screen's
	// Grant bar). Stored as CSVs and consumed additively by site_pulse_can_submit_report() /
	// site_pulse_can_view_all_report(). required_role_slug keeps the FIRST submit role as its legacy
	// anchor (type filter / due reminders for the built-in GM & Supervisor reports).
	$submit_roles = site_pulse_parse_slug_csv( $_POST['submit_role_slugs'] ?? '' );
	$submit_users = site_pulse_parse_user_id_csv( $_POST['submit_user_ids'] ?? '' );
	$view_roles   = site_pulse_parse_slug_csv( $_POST['view_role_slugs'] ?? '' );
	$view_users   = site_pulse_parse_user_id_csv( $_POST['view_user_ids'] ?? '' );
	$header_items = implode( ',', array_filter( array_map( 'sanitize_key', explode( ',', (string) wp_unslash( $_POST['header_items'] ?? '' ) ) ) ) );

	$data = [
		'name'               => $name,
		'description'        => sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) ),
		'frequency'          => sanitize_text_field( $_POST['frequency'] ?? 'weekly' ),
		'report_anchor'      => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $anchor ) ? $anchor : null,
		'send_reminders'     => ! empty( $_POST['send_reminders'] ) ? 1 : 0,
		'email_on_submit'    => ( sanitize_text_field( wp_unslash( $_POST['email_on_submit'] ?? '' ) ) ?: null ),
		'required_role_slug' => ( $submit_roles[0] ?? '' ),
		'submit_role_slugs'  => ( $submit_roles ? implode( ',', $submit_roles ) : null ),
		'submit_user_ids'    => ( $submit_users ? implode( ',', $submit_users ) : null ),
		'view_role_slugs'    => ( $view_roles ? implode( ',', $view_roles ) : null ),
		'view_user_ids'      => ( $view_users ? implode( ',', $view_users ) : null ),
		// Which header items show (the checkboxes); none ticked = no header at all.
		'header_items'       => $header_items,
		'show_header'        => $header_items !== '' ? 1 : 0,
		'is_active'          => isset( $_POST['is_active'] ) ? (int) $_POST['is_active'] : 1,
		'updated_at'         => $now,
	];

	if ( $id ) {
		// Rename/edit in place — the slug is NOT changed (the per-report caps key on it, so it must stay stable).
		$ok = $wpdb->update( site_pulse_table('report_templates'), $data, [ 'id' => $id ] );
		if ( false === $ok ) wp_send_json_error( [ 'message' => 'Could not save the report: ' . ( $wpdb->last_error ?: 'database error' ) ] );
	} else {
		// New report: derive a unique slug from the name (the immutable cap key).
		$base = sanitize_title( $name ); if ( '' === $base ) $base = 'report';
		$slug = $base; $n = 2;
		while ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . site_pulse_table('report_templates') . " WHERE slug = %s", $slug ) ) ) { $slug = $base . '-' . $n++; }
		$data['slug']          = $slug;
		$data['display_order']  = (int) $wpdb->get_var( "SELECT COALESCE(MAX(display_order), -1) + 1 FROM " . site_pulse_table('report_templates') );
		$data['created_at']     = $now;
		$ok = $wpdb->insert( site_pulse_table('report_templates'), $data );
		if ( false === $ok || ! $wpdb->insert_id ) wp_send_json_error( [ 'message' => 'Could not create the report: ' . ( $wpdb->last_error ?: 'database error' ) ] );
		$id = (int) $wpdb->insert_id;
	}

	site_pulse_log( 'template_saved', sprintf( 'Saved report template: %s', $name ) );
	wp_send_json_success( [ 'message' => 'Report saved.', 'id' => $id ] );
}

// Delete a report template — BLOCKED if it has submissions (deactivated instead, to preserve the data).
add_action( 'wp_ajax_site_pulse_admin_delete_template', 'site_pulse_ajax_admin_delete_template' );
function site_pulse_ajax_admin_delete_template(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_templates' ) ) return;

	global $wpdb;
	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Missing report.' ] );
	$tpl = site_pulse_get_template( $id );
	if ( ! $tpl ) wp_send_json_error( [ 'message' => 'Report not found.' ] );

	$count = site_pulse_template_report_count( $id );
	if ( $count > 0 ) {
		$wpdb->update( site_pulse_table('report_templates'), [ 'is_active' => 0, 'updated_at' => current_time( 'mysql' ) ], [ 'id' => $id ] );
		site_pulse_log( 'template_deactivated', sprintf( 'Deactivated report template (has %d submissions): %s', $count, $tpl['name'] ) );
		wp_send_json_success( [ 'deactivated' => true, 'message' => sprintf( 'This report has %d submitted report%s, so it was deactivated (hidden everywhere, data kept) instead of deleted.', $count, $count === 1 ? '' : 's' ) ] );
	}

	$wpdb->delete( site_pulse_table('report_fields'), [ 'template_id' => $id ], [ '%d' ] );
	$wpdb->delete( site_pulse_table('report_templates'), [ 'id' => $id ], [ '%d' ] );
	site_pulse_log( 'template_deleted', sprintf( 'Deleted report template: %s', $tpl['name'] ) );
	wp_send_json_success( [ 'deleted' => true, 'message' => 'Report deleted.' ] );
}

add_action( 'wp_ajax_site_pulse_admin_save_field', 'site_pulse_ajax_admin_save_field' );
function site_pulse_ajax_admin_save_field(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_templates' ) ) return;

	global $wpdb;
	$id          = (int) ( $_POST['id'] ?? 0 );
	$template_id = (int) ( $_POST['template_id'] ?? 0 );

	if ( ! $template_id ) {
		wp_send_json_error( [ 'message' => 'Template ID is required.' ] );
	}

	$field_type    = sanitize_text_field( $_POST['field_type'] ?? 'textarea' );

	// Options handling depends on the type:
	//   math   → `options` holds the equation (posted directly).
	//   select → either a live source (option_source, options left null and resolved at render) OR a
	//            custom list typed one-per-line (built into a JSON array here).
	//   other  → no options.
	$options       = null;
	$option_source = null;
	if ( 'math' === $field_type ) {
		$options = ! empty( $_POST['options'] ) ? sanitize_text_field( $_POST['options'] ) : null;
	} elseif ( 'select' === $field_type ) {
		$src = sanitize_key( $_POST['option_source'] ?? '' );
		if ( '' !== $src && isset( site_pulse_field_option_sources()[ $src ] ) ) {
			$option_source = $src; // live list — resolved when the form is rendered
		} else {
			$raw   = wp_unslash( $_POST['select_options'] ?? '' );
			$items = is_array( $raw ) ? $raw : preg_split( '/\r\n|\r|\n/', (string) $raw );
			$items = array_values( array_filter( array_map( fn( $s ) => sanitize_text_field( trim( (string) $s ) ), $items ), 'strlen' ) );
			$options = $items ? wp_json_encode( $items ) : null;
		}
	} elseif ( 'rating' === $field_type ) {
		// A preset numeric scale (1..5 / 1..10) or a custom set of labels (e.g. good/better/best).
		$preset = sanitize_text_field( $_POST['rating_preset'] ?? '10' );
		if ( '5' === $preset || '10' === $preset ) {
			$options = wp_json_encode( array_map( 'strval', range( 1, (int) $preset ) ) );
		} else {
			$raw   = wp_unslash( $_POST['rating_options'] ?? '' );
			$items = is_array( $raw ) ? $raw : preg_split( '/\r\n|\r|\n/', (string) $raw );
			$items = array_values( array_filter( array_map( fn( $s ) => sanitize_text_field( trim( (string) $s ) ), $items ), 'strlen' ) );
			$options = $items ? wp_json_encode( $items ) : null;
		}
	}

	$data = [
		'template_id'   => $template_id,
		'field_key'     => sanitize_key( $_POST['field_key'] ?? '' ),
		'label'         => sanitize_text_field( $_POST['label'] ?? '' ),
		'field_type'    => $field_type,
		'options'       => $options,
		'option_source' => $option_source,
		'placeholder'   => sanitize_text_field( $_POST['placeholder'] ?? '' ),
		'is_required'   => (int) ( $_POST['is_required'] ?? 0 ),
		'section'       => sanitize_text_field( $_POST['section'] ?? '' ),
		'help_text'     => sanitize_text_field( $_POST['help_text'] ?? '' ),
	];

	// A Rating field may have a blank label (the section title stands in for it). Every other type needs one.
	if ( empty( $data['label'] ) && 'rating' !== $field_type ) {
		wp_send_json_error( [ 'message' => 'Field label is required.' ] );
	}

	if ( empty( $data['field_key'] ) ) {
		$key_src = $data['label'] ?: ( $data['section'] ?: 'rating' ); // blank rating label → key off the section
		$data['field_key'] = sanitize_key( str_replace( ' ', '_', strtolower( $key_src ) ) );
	}

	if ( $id ) {
		$wpdb->update( site_pulse_table('report_fields'), $data, [ 'id' => $id ] );
	} else {
		$data['display_order'] = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(MAX(display_order), -1) + 1 FROM " . site_pulse_table('report_fields') . " WHERE template_id = %d",
			$template_id
		) );
		$wpdb->insert( site_pulse_table('report_fields'), $data );
		$id = (int) $wpdb->insert_id;
	}

	wp_send_json_success( [ 'message' => 'Field saved.', 'id' => $id ] );
}

add_action( 'wp_ajax_site_pulse_admin_delete_field', 'site_pulse_ajax_admin_delete_field' );
function site_pulse_ajax_admin_delete_field(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_templates' ) ) return;

	global $wpdb;
	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) {
		wp_send_json_error( [ 'message' => 'Invalid field.' ] );
	}

	$has_answers = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM " . site_pulse_table('report_answers') . " WHERE field_id = %d", $id
	) );

	if ( $has_answers ) {
		// Can't hard-delete without orphaning answers on already-submitted reports, so retire it:
		// display_order 999 removes it from the editor and from new report forms, but it still renders
		// on the past reports that used it.
		$wpdb->update( site_pulse_table('report_fields'), [ 'is_required' => 0, 'display_order' => 999 ], [ 'id' => $id ] );
		wp_send_json_success( [ 'message' => 'Question removed. (It stays on past reports that already used it.)' ] );
	} else {
		$wpdb->delete( site_pulse_table('report_fields'), [ 'id' => $id ] );
		wp_send_json_success( [ 'message' => 'Question deleted.' ] );
	}
}

add_action( 'wp_ajax_site_pulse_admin_reorder_fields', 'site_pulse_ajax_admin_reorder_fields' );
function site_pulse_ajax_admin_reorder_fields(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_templates' ) ) return;

	global $wpdb;
	$order = $_POST['order'] ?? [];
	if ( ! is_array( $order ) ) {
		wp_send_json_error( [ 'message' => 'Invalid order data.' ] );
	}

	foreach ( $order as $position => $field_id ) {
		$wpdb->update(
			site_pulse_table('report_fields'),
			[ 'display_order' => (int) $position ],
			[ 'id' => (int) $field_id ]
		);
	}

	wp_send_json_success( [ 'message' => 'Fields reordered.' ] );
}

// Reorder the report templates themselves. This display_order drives BOTH the Settings list and the
// Reports menu (site_pulse_get_all_report_templates orders by display_order), so a drag here changes
// the nav order too.
add_action( 'wp_ajax_site_pulse_admin_reorder_templates', 'site_pulse_ajax_admin_reorder_templates' );
function site_pulse_ajax_admin_reorder_templates(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_templates' ) ) return;

	global $wpdb;
	$order = $_POST['order'] ?? [];
	if ( ! is_array( $order ) ) {
		wp_send_json_error( [ 'message' => 'Invalid order data.' ] );
	}

	foreach ( $order as $position => $template_id ) {
		$wpdb->update(
			site_pulse_table('report_templates'),
			[ 'display_order' => (int) $position ],
			[ 'id' => (int) $template_id ]
		);
	}

	wp_send_json_success( [ 'message' => 'Reports reordered.' ] );
}

add_action( 'wp_ajax_site_pulse_get_template_fields', 'site_pulse_ajax_get_template_fields' );
function site_pulse_ajax_get_template_fields(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$template_id = (int) ( $_POST['template_id'] ?? 0 );
	if ( ! $template_id ) {
		wp_send_json_error( [ 'message' => 'Template ID required.' ] );
	}

	$user_id     = site_pulse_effective_user_id();
	$profile     = site_pulse_get_user_profile( $user_id );
	$location_id = $profile ? (int) $profile['location_id'] : 0;

	$fields          = site_pulse_get_template_fields( $template_id, false ); // blank new form: no archived questions
	$previous_report = site_pulse_get_previous_report( $template_id, $location_id );

	wp_send_json_success( [ 'fields' => $fields, 'previous_report' => $previous_report ] );
}


/*--------------------------------------------------------------
# Admin AJAX — Tiers (Roles)
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_admin_get_roles', 'site_pulse_ajax_admin_get_roles' );
function site_pulse_ajax_admin_get_roles(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_roles' ) ) return;

	global $wpdb;
	$counts = [];
	$rows = $wpdb->get_results(
		"SELECT role_id, COUNT(*) AS n FROM " . site_pulse_table('user_profiles') . " GROUP BY role_id",
		ARRAY_A
	) ?: [];
	foreach ( $rows as $r ) $counts[ (int) $r['role_id'] ] = (int) $r['n'];

	wp_send_json_success( [
		'roles'       => site_pulse_get_all_roles(),          // excludes the hidden God tier
		'catalog'     => site_pulse_capability_catalog(),
		'grouped'     => site_pulse_capability_catalog_grouped(),  // caps grouped by module for the grid
		'user_counts' => $counts,
	] );
}

add_action( 'wp_ajax_site_pulse_admin_save_role', 'site_pulse_ajax_admin_save_role' );
function site_pulse_ajax_admin_save_role(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_roles' ) ) return;

	global $wpdb;
	$id    = (int) ( $_POST['id'] ?? 0 );
	$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
	if ( $label === '' ) {
		wp_send_json_error( [ 'message' => 'Role name is required.' ] );
	}

	// Only ever store known capabilities; silently drop anything not in the catalog.
	// Validate against the FULL catalog so a role keeps caps for a module that
	// happens to be off right now (they'd otherwise be stripped on every save).
	$posted = (array) ( $_POST['capabilities'] ?? [] );
	$caps   = array_values( array_intersect( array_map( 'strval', $posted ), array_keys( site_pulse_capability_catalog_all() ) ) );

	if ( $id ) {
		$role = site_pulse_get_role( $id );
		if ( ! $role || $role['slug'] === 'god' ) {
			wp_send_json_error( [ 'message' => 'That role cannot be edited.' ] );
		}
		// Label + capabilities only — slug and rank are stable identity, untouched.
		$wpdb->update( site_pulse_table('roles'),
			[ 'label' => $label, 'capabilities' => wp_json_encode( $caps ) ],
			[ 'id' => $id ]
		);
		site_pulse_log( 'tier_updated', sprintf( 'Updated role "%s" (#%d)', $label, $id ) );
		wp_send_json_success( [ 'message' => 'Role saved.' ] );
	}

	// Create — derive a unique, stable slug from the name; never reuse the reserved 'god'.
	$base = sanitize_title( $label ) ?: 'tier';
	$slug = $base;
	$i    = 2;
	while ( $slug === 'god' || site_pulse_get_role_by_slug( $slug ) ) {
		$slug = $base . '-' . $i++;
	}

	$min = (int) $wpdb->get_var(
		"SELECT MIN(hierarchy_level) FROM " . site_pulse_table('roles') . " WHERE slug != 'god'"
	);
	$new_level = max( 1, $min - 10 ); // appended at the bottom (least senior)

	$wpdb->insert( site_pulse_table('roles'), [
		'slug'            => $slug,
		'label'           => $label,
		'capabilities'    => wp_json_encode( $caps ),
		'hierarchy_level' => $new_level,
		'is_active'       => 1,
	] );
	site_pulse_log( 'tier_created', sprintf( 'Created role "%s" (%s)', $label, $slug ) );
	wp_send_json_success( [ 'message' => 'Role created.', 'id' => (int) $wpdb->insert_id ] );
}

add_action( 'wp_ajax_site_pulse_admin_delete_role', 'site_pulse_ajax_admin_delete_role' );
function site_pulse_ajax_admin_delete_role(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_roles' ) ) return;

	global $wpdb;
	$id   = (int) ( $_POST['id'] ?? 0 );
	$role = $id ? site_pulse_get_role( $id ) : null;
	if ( ! $role || $role['slug'] === 'god' ) {
		wp_send_json_error( [ 'message' => 'That role cannot be deleted.' ] );
	}

	$members = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM " . site_pulse_table('user_profiles') . " WHERE role_id = %d", $id
	) );
	if ( $members ) {
		wp_send_json_error( [ 'message' => sprintf( 'Reassign this role\'s %d member%s to another role first.', $members, $members === 1 ? '' : 's' ) ] );
	}

	$wpdb->delete( site_pulse_table('roles'), [ 'id' => $id ] );
	site_pulse_log( 'tier_deleted', sprintf( 'Deleted role "%s" (%s)', $role['label'], $role['slug'] ) );
	wp_send_json_success( [ 'message' => 'Role deleted.' ] );
}

add_action( 'wp_ajax_site_pulse_admin_reorder_roles', 'site_pulse_ajax_admin_reorder_roles' );
function site_pulse_ajax_admin_reorder_roles(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_roles' ) ) return;

	global $wpdb;
	$order = $_POST['order'] ?? []; // role IDs, most-senior first (God excluded)
	if ( ! is_array( $order ) || ! $order ) {
		wp_send_json_error( [ 'message' => 'Invalid order data.' ] );
	}

	// Even gaps below God's fixed 255 — tie-free and leaves room to insert between later.
	$n = count( $order );
	foreach ( $order as $i => $role_id ) {
		$role = site_pulse_get_role( (int) $role_id );
		if ( ! $role || $role['slug'] === 'god' ) continue;
		$wpdb->update( site_pulse_table('roles'),
			[ 'hierarchy_level' => ( $n - (int) $i ) * 10 ],
			[ 'id' => (int) $role_id ]
		);
	}
	wp_send_json_success( [ 'message' => 'Roles reordered.' ] );
}

/*--------------------------------------------------------------
# Per-page Grant/Restrict bar (God + System Admin only) — edits the SAME access-role caps + overrides
--------------------------------------------------------------*/

/** Which capability gates each panel/page. Every leaf screen is here so the Grant/Restrict bar shows on
 *  it. Dashboard (home) is intentionally omitted; report tabs are managed via the per-report caps grid.
 *  Forms sub-panels ('forms-<cat>') fall back to view_forms in the resolver below. */
function site_pulse_page_access_map(): array {
	return apply_filters( 'site_pulse_page_access_map', [
		'messages'            => 'view_chat',
		'action-items'        => 'view_action_items',
		// reports-my (each report's submit cap) + reports-review (a report's view cap) are resolved
		// dynamically in site_pulse_page_access_report_caps() — not here.
		'import-reports'      => 'import_data',
		// Expense Report + sub-pages — each its own capability so they're granted/restricted independently.
		'mileage'             => 'submit_mileage',
		'mileage-tolls'       => 'view_tolls',
		'vehicle-expenses'    => 'view_vehicle_expenses',
		'business-meals'      => 'view_business_meals',
		'competitive-shopping'=> 'view_competitive_shopping',
		'other-expenses'      => 'view_other_expenses',
		'travel-expenses'     => 'view_travel_expenses',
		'expense-report'      => 'view_expense_overview',
		// Customer Feedback area. A page with both a view + manage cap lists both (shown as two rows).
		'reviews'             => [ 'view_reviews', 'manage_reviews' ],
		'agency-reviews'      => 'manage_reviews',
		'customer-messages'   => [ 'view_customer_messages', 'manage_customer_messages' ],
		'surveys'             => [ 'view_surveys', 'manage_surveys' ],
		'import-cards'        => 'import_data',
		'emails'              => [ 'view_emails', 'manage_emails' ],
		'emails-routed'       => [ 'view_routed_emails', 'manage_routed_emails' ],
		'directory'           => [ 'view_directory', 'manage_directory' ],
		'fleet'               => [ 'view_fleet', 'manage_fleet' ],
		'forms'               => [ 'view_forms', 'upload_forms' ],
		'forms-all'           => [ 'view_forms', 'upload_forms' ],
		'jobsites'            => [ 'view_jobsites', 'add_jobsites', 'manage_jobsites' ],
		'ai-assistant'        => 'use_ai_assistant',
		// Settings sub-pages.
		'admin-users'         => 'manage_users',
		'admin-tiers'         => 'manage_roles',
		'admin-locations'     => 'manage_locations',
		'admin-templates'     => 'manage_templates',
		'admin-ai-prompts'    => 'manage_ai_prompts',
		'review-settings'     => 'manage_reviews',
		'admin-mileage'       => 'manage_mileage',
		'admin-forms'         => 'manage_form_repositories',
		'admin-settings'      => 'manage_settings',
		// admin-notifications: open to everyone (personal choices); its app-wide parts gate themselves.
		'admin-apikeys'       => 'manage_api_keys',
		'admin-activity'      => 'view_activity_log',
	] );
}

/** The capabilities that gate a page — a list (a page may have several, e.g. View + Manage). Includes a
 *  fallback for the dynamic forms-<category> sub-panels. */
function site_pulse_page_access_caps( string $page ): array {
	$map = site_pulse_page_access_map();
	$v = $map[ $page ] ?? null;
	if ( $v === null && strpos( $page, 'forms-' ) === 0 ) $v = [ 'view_forms', 'upload_forms' ];
	if ( $v === null ) return [];
	return is_array( $v ) ? array_values( $v ) : [ $v ];
}

function site_pulse_page_access_gate(): bool {
	return site_pulse_is_system_admin( site_pulse_effective_user_id() );
}

/**
 * Report pages use dynamic per-report caps (submit_reports is gone from the catalog):
 *  - reports-my    → every active report's Submit cap (one permission row per report)
 *  - reports-review → the posted template's View cap (one row)
 * Returns [] for any other page. $template_id is only used for reports-review.
 */
function site_pulse_page_access_report_caps( string $page, int $template_id = 0 ): array {
	if ( 'reports-my' === $page ) {
		$caps = [];
		foreach ( site_pulse_get_all_report_templates() as $t ) $caps[] = site_pulse_report_submit_cap( (string) $t['slug'] );
		return $caps;
	}
	if ( 'reports-review' === $page ) {
		$tpl = $template_id ? site_pulse_get_template( $template_id ) : null;
		return $tpl ? [ site_pulse_report_view_cap( (string) $tpl['slug'] ) ] : [];
	}
	return [];
}

add_action( 'wp_ajax_site_pulse_admin_page_access_get', 'site_pulse_ajax_admin_page_access_get' );
function site_pulse_ajax_admin_page_access_get(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_page_access_gate() ) { wp_send_json_error( [ 'message' => 'Not authorized.' ] ); return; }

	$page = sanitize_text_field( wp_unslash( $_POST['page'] ?? '' ) );
	// Reports resolve to dynamic per-report caps; everything else uses the static map.
	$caps = site_pulse_page_access_report_caps( $page, (int) ( $_POST['template_id'] ?? 0 ) );
	if ( ! $caps ) $caps = site_pulse_page_access_caps( $page );
	if ( ! $caps ) { wp_send_json_success( [ 'has_cap' => false ] ); return; }

	$catalog = site_pulse_capability_catalog_all();

	// Parse role caps + user overrides ONCE, then compute has-access per permission.
	$all_roles = site_pulse_get_all_roles();   // excludes the hidden God role
	$role_caps = [];
	foreach ( $all_roles as $r ) { $rc = json_decode( (string) $r['capabilities'], true ); $role_caps[ (int) $r['id'] ] = is_array( $rc ) ? $rc : []; }
	$all_users = site_pulse_get_all_users( true );

	$permissions = [];
	foreach ( $caps as $cap ) {
		if ( ! isset( $catalog[ $cap ] ) ) continue;
		$roles = [];
		foreach ( $all_roles as $r ) {
			$roles[] = [ 'id' => (int) $r['id'], 'label' => (string) $r['label'], 'has' => in_array( $cap, $role_caps[ (int) $r['id'] ], true ) ];
		}
		$users = [];
		foreach ( $all_users as $u ) {
			$via_role = in_array( $cap, $role_caps[ (int) $u['role_id'] ] ?? [], true );
			$ov = site_pulse_parse_overrides( $u['capability_overrides'] ?? null );
			$has = array_key_exists( $cap, $ov ) ? ( $ov[ $cap ] === true ) : $via_role;
			$users[] = [ 'user_id' => (int) $u['user_id'], 'name' => (string) ( $u['display_name'] ?: $u['user_login'] ), 'has' => $has ];
		}
		$permissions[] = [
			'cap'       => $cap,
			'cap_label' => html_entity_decode( wp_strip_all_tags( (string) $catalog[ $cap ] ) ),
			'roles'     => $roles,
			'users'     => $users,
		];
	}

	wp_send_json_success( [ 'has_cap' => ! empty( $permissions ), 'permissions' => $permissions ] );
}

add_action( 'wp_ajax_site_pulse_admin_page_access_set', 'site_pulse_ajax_admin_page_access_set' );
function site_pulse_ajax_admin_page_access_set(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_page_access_gate() ) { wp_send_json_error( [ 'message' => 'Not authorized.' ] ); return; }

	global $wpdb;
	$page  = sanitize_text_field( wp_unslash( $_POST['page'] ?? '' ) );
	$ttype = ( (string) ( $_POST['target_type'] ?? '' ) === 'user' ) ? 'user' : 'role';
	$tid   = (int) ( $_POST['target_id'] ?? 0 );
	$grant = ! empty( $_POST['grant'] );
	$cap   = sanitize_text_field( wp_unslash( $_POST['cap'] ?? '' ) );
	// The cap must be one this page actually gates on (a real catalog cap) — never trust an arbitrary cap.
	$valid = in_array( $cap, site_pulse_page_access_caps( $page ), true );
	if ( ! $valid && 'reports-my' === $page )     $valid = ( strpos( $cap, 'submit_report_' ) === 0 );  // any report's Submit cap
	if ( ! $valid && 'reports-review' === $page )  $valid = ( strpos( $cap, 'view_report_' ) === 0 );    // any report's View cap
	if ( ! $valid || ! isset( site_pulse_capability_catalog_all()[ $cap ] ) ) wp_send_json_error( [ 'message' => 'Unknown permission.' ] );

	if ( 'role' === $ttype ) {
		$r = site_pulse_get_role( $tid );
		if ( ! $r || $r['slug'] === 'god' ) wp_send_json_error( [ 'message' => 'That role can\'t be changed here.' ] );
		$caps = json_decode( (string) $r['capabilities'], true );
		$caps = is_array( $caps ) ? $caps : [];
		if ( $grant ) { if ( ! in_array( $cap, $caps, true ) ) $caps[] = $cap; }
		else          { $caps = array_values( array_diff( $caps, [ $cap ] ) ); }
		$wpdb->update( site_pulse_table('roles'), [ 'capabilities' => wp_json_encode( array_values( $caps ) ) ], [ 'id' => $tid ] );
		site_pulse_log( 'page_access_role', sprintf( '%s %s on role #%d (%s)', $grant ? 'Granted' : 'Restricted', $cap, $tid, $page ) );
		wp_send_json_success( [ 'message' => 'Saved.' ] );
	}

	$p = site_pulse_get_user_profile( $tid );
	if ( ! $p ) wp_send_json_error( [ 'message' => 'User not found.' ] );
	$role = site_pulse_get_role( (int) $p['role_id'] );
	$rc   = $role ? ( json_decode( (string) $role['capabilities'], true ) ?: [] ) : [];
	$via_role = is_array( $rc ) && in_array( $cap, $rc, true );
	$ov = site_pulse_parse_overrides( $p['capability_overrides'] ?? null );
	// Keep overrides minimal: only store one when it DIFFERS from the role default, else clear it.
	if ( $grant ) { if ( $via_role ) unset( $ov[ $cap ] ); else $ov[ $cap ] = true; }
	else          { if ( $via_role ) $ov[ $cap ] = false; else unset( $ov[ $cap ] ); }
	$wpdb->update( site_pulse_table('user_profiles'), [ 'capability_overrides' => wp_json_encode( $ov ), 'updated_at' => current_time('mysql') ], [ 'user_id' => $tid ] );
	site_pulse_log( 'page_access_user', sprintf( '%s %s for user #%d (%s)', $grant ? 'Granted' : 'Restricted', $cap, $tid, $page ) );
	wp_send_json_success( [ 'message' => 'Saved.' ] );
}


/*--------------------------------------------------------------
# Review Filters AJAX
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_get_review_filters', 'site_pulse_ajax_get_review_filters' );
function site_pulse_ajax_get_review_filters(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id = site_pulse_effective_user_id();
	// The full store list — every viewer can drill into any store. Reports are filed for stores, so
	// this excludes non-store locations (accounting office, storage yard, vendor) via stores_only.
	$locations = site_pulse_get_all_locations( true, true );

	// The stores this viewer manages (their team's stores). Non-empty → the GM Reports filter shows a
	// "My Stores" option as the default. Org-wide viewers (god/owner/admin) have no team and just get
	// the normal "All Locations" default.
	$org_wide = site_pulse_is_god( $user_id ) || site_pulse_user_can( $user_id, 'manage_users' );
	$my_location_ids = $org_wide ? [] : site_pulse_managed_location_ids( $user_id );

	// Submitters the viewer is allowed to filter by (GMs and/or supervisors, per their caps).
	$users = [];
	foreach ( site_pulse_visible_report_user_ids( $user_id ) as $tid ) {
		if ( (int) $tid === (int) $user_id ) continue; // self isn't a "filter by" option
		$u = get_userdata( $tid );
		if ( $u ) $users[] = [ 'user_id' => $tid, 'display_name' => $u->display_name ];
	}

	wp_send_json_success( [ 'locations' => $locations, 'users' => $users, 'my_location_ids' => $my_location_ids ] );
}


/*--------------------------------------------------------------
# Notifications AJAX
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_get_unread_count', 'site_pulse_ajax_get_unread_count' );
function site_pulse_ajax_get_unread_count(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	global $wpdb;
	// The bell is system notifications only — messages have their own Messages-tab count, so exclude
	// any (legacy) message-type rows. The app-icon badge = this count + unread messages.
	$count = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM " . site_pulse_table('notifications') . " WHERE user_id = %d AND is_read = 0 AND is_archived = 0 AND type != 'message'",
		$user_id
	) );
	wp_send_json_success( [ 'count' => $count ] );
}

add_action( 'wp_ajax_site_pulse_get_notifications', 'site_pulse_ajax_get_notifications' );
function site_pulse_ajax_get_notifications(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	global $wpdb;
	$notifications = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('notifications') . " WHERE user_id = %d AND is_archived = 0 AND type != 'message' ORDER BY created_at DESC LIMIT 50",
		$user_id
	), ARRAY_A ) ?: [];
	wp_send_json_success( [ 'notifications' => $notifications ] );
}

// Clicking a notification dismisses it — read AND archived, so it leaves the bell (the panel only
// lists is_archived=0). Scoped to the owner.
add_action( 'wp_ajax_site_pulse_mark_notification_read', 'site_pulse_ajax_mark_notification_read' );
function site_pulse_ajax_mark_notification_read(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$id = (int) ( $_POST['id'] ?? 0 );
	if ( $id ) {
		global $wpdb;
		$wpdb->update(
			site_pulse_table('notifications'),
			[ 'is_read' => 1, 'is_archived' => 1 ],
			[ 'id' => $id, 'user_id' => site_pulse_effective_user_id() ]
		);
	}
	wp_send_json_success();
}

// "Mark all read" clears the bell — archives every still-showing notification for the user.
add_action( 'wp_ajax_site_pulse_mark_notifications_read', 'site_pulse_ajax_mark_notifications_read' );
function site_pulse_ajax_mark_notifications_read(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	global $wpdb;
	$wpdb->update(
		site_pulse_table('notifications'),
		[ 'is_read' => 1, 'is_archived' => 1 ],
		[ 'user_id' => $user_id, 'is_archived' => 0 ]
	);
	wp_send_json_success();
}

function site_pulse_notify( int $user_id, string $type, string $message, int $related_id = 0, string $related_type = '', bool $on_dashboard = false ): void {
	global $wpdb;
	$wpdb->insert( site_pulse_table('notifications'), [
		'user_id'      => $user_id,
		'type'         => $type,
		'message'      => $message,
		'related_id'   => $related_id,
		'related_type' => $related_type,
		'is_read'      => 0,
		'is_archived'  => 0,
		'on_dashboard' => $on_dashboard ? 1 : 0,
		'created_at'   => current_time( 'mysql' ),
	] );
}

/*--------------------------------------------------------------
# Notification routing (Settings → Notifications matrix)
--------------------------------------------------------------*/

// One-time migration for the consolidated notifications model: (a) backfill 'bell' => 1 into every
// previously-saved routing row (the bell was implicitly always-on before it became a column), and
// (b) seed the new global email switch from the old per-message email flag.
add_action( 'init', 'site_pulse_migrate_notifications_v2' );
function site_pulse_migrate_notifications_v2(): void {
	if ( get_option( 'site_pulse_notif_v2_seeded' ) ) return;

	$raw = site_pulse_get_setting( 'notification_routing', '' );
	if ( '' !== $raw ) {
		$saved = json_decode( $raw, true );
		if ( is_array( $saved ) ) {
			foreach ( $saved as $ev => &$cols ) {
				if ( is_array( $cols ) && ! empty( $cols ) ) $cols['bell'] = 1; // had a bell before
			}
			unset( $cols );
			site_pulse_set_setting( 'notification_routing', wp_json_encode( $saved ) );
		}
	}

	if ( '' === site_pulse_get_setting( 'notifications_email_enabled', '' ) ) {
		$legacy = site_pulse_get_setting( 'messages_email_enabled', '0' );
		site_pulse_set_setting( 'notifications_email_enabled', '1' === $legacy ? '1' : '0' );
	}

	update_option( 'site_pulse_notif_v2_seeded', '1' );
}

// One-time: convert the old fixed role-broadcast keys to the dynamic 'role:<slug>' keys so saved
// routing keeps working after the recipient columns became role-driven.
add_action( 'init', 'site_pulse_migrate_notifications_v3' );
function site_pulse_migrate_notifications_v3(): void {
	if ( get_option( 'site_pulse_notif_v3_seeded' ) ) return;

	$map = [ 'all_gms' => 'role:manager', 'all_supervisors' => 'role:supervisor', 'admin' => 'role:admin', 'managers' => 'role:non-store-manager', 'owners' => 'role:owner' ];
	$raw = site_pulse_get_setting( 'notification_routing', '' );
	if ( '' !== $raw ) {
		$saved = json_decode( $raw, true );
		if ( is_array( $saved ) ) {
			foreach ( $saved as $ev => &$cols ) {
				if ( ! is_array( $cols ) ) continue;
				foreach ( $map as $old => $new ) {
					if ( ! empty( $cols[ $old ] ) ) $cols[ $new ] = 1;
					unset( $cols[ $old ] );
				}
			}
			unset( $cols );
			site_pulse_set_setting( 'notification_routing', wp_json_encode( $saved ) );
		}
	}

	update_option( 'site_pulse_notif_v3_seeded', '1' );
}

// The notifiable situations (rows of the Settings → Notifications matrix). The per-report "due today"
// reminders are dynamic: one row per report that has "Send reminders" turned on, keyed report_due:{slug}
// so each report's reminder routes independently and a report's row disappears when reminders are off.
function site_pulse_notification_events(): array {
	$events = [
		'report_submitted'            => 'Report submitted',
	];
	if ( function_exists( 'site_pulse_get_all_report_templates' ) ) {
		foreach ( site_pulse_get_all_report_templates() as $tpl ) {
			if ( empty( $tpl['send_reminders'] ) ) continue;
			$events[ 'report_due:' . (string) $tpl['slug'] ] = (string) ( $tpl['name'] ?? 'Report' ) . ' — due-date reminder';
		}
	}
	return array_merge( $events, [
		'reports_past_due'            => 'Reports past due — who sees the dashboard widget',
		'survey_received'             => 'New comment card submitted',
		'action_pending'              => 'Action items created from a new report',
		'action_followup'             => 'Action item needs follow-up (not fully resolved)',
		'action_resolved'             => 'Action item resolved',
		'action_urgent'               => 'High-priority action item created',
		'period_ending_2days'         => 'Expense period ends in 2 days (not yet submitted)',
		'period_ending_tomorrow'      => 'Expense period ends tomorrow (not yet submitted)',
		'period_ends_today'           => 'Expense period ends today (not yet submitted)',
		'mileage_pending'             => 'New mileage location proposed (needs approval)',
		'mileage_approved'            => 'Mileage location approved',
		'mileage_rejected'            => 'Mileage location rejected',
		'expense_report_submitted'    => 'Expense report submitted for approval',
		'expense_report_approved'     => 'Expense report approved',
		'expense_report_rejected'     => 'Expense report sent back (rejected)',
	] );
}

// The events relevant to THIS install — the ones whose feature is actually on. Used to decide which
// rows the Settings → Notifications matrix shows; an event for an off feature can never fire, so its
// row is just clutter. Routing for hidden events is preserved (the save merges), so turning a feature
// back on restores its prior notification settings.
function site_pulse_notification_events_active(): array {
	// Which module powers each event — if that module is off, the event can't fire.
	$event_module = [
		'report_submitted'            => 'reports',
		'reports_past_due'            => 'reports',
		'action_pending'              => 'reports',
		'action_followup'             => 'reports',
		'action_resolved'             => 'reports',
		'action_urgent'               => 'reports',
		'survey_received'             => 'surveys',
		'period_ending_2days'         => 'mileage',
		'period_ending_tomorrow'      => 'mileage',
		'period_ends_today'           => 'mileage',
		'mileage_pending'             => 'mileage',
		'mileage_approved'            => 'mileage',
		'mileage_rejected'            => 'mileage',
		'expense_report_submitted'    => 'mileage',
		'expense_report_approved'     => 'mileage',
		'expense_report_rejected'     => 'mileage',
	];

	// The new-destination approval flow is optional; with it off, those three events never fire.
	$approval_on     = site_pulse_get_setting( 'mileage_require_approval', '1' ) === '1';
	$approval_events = [ 'mileage_pending', 'mileage_approved', 'mileage_rejected' ];

	$out = [];
	foreach ( site_pulse_notification_events() as $ev => $label ) {
		// Dynamic per-report reminder rows (report_due:{slug}) belong to the reports module.
		$mod = ( 0 === strpos( $ev, 'report_due:' ) ) ? 'reports' : ( $event_module[ $ev ] ?? null );
		if ( $mod && function_exists( 'site_pulse_module_on' ) && ! site_pulse_module_on( $mod ) ) continue;
		if ( ! $approval_on && in_array( $ev, $approval_events, true ) ) continue;
		$out[ $ev ] = $label;
	}
	return $out;
}

// The matrix columns. The first group are DELIVERY channels (how it's sent): 'bell' = an in-app
// notification-bell entry; 'dashboard' = additionally a dismissible banner (a flagged bell entry, so
// Dashboard implies Bell); 'email' = also emailed; 'push' = also a device push. Email/Push obey the
// app-level switches in Settings → Notifications. The rest are RECIPIENTS (who): 'gm' = the event's
// subject person; 'supervisor' = that person's direct supervisor; the others broadcast to everyone
// holding that Site Pulse role.
function site_pulse_notification_columns(): array {
	// Delivery channels + the two contextual recipients are fixed. The role-broadcast columns are
	// generated from Settings → Roles (key 'role:<slug>', label = the role's label), so adding,
	// renaming, or removing a role flows straight through to this matrix. 'god' is excluded.
	$cols = [
		'dashboard'  => 'Banner', // also a dismissible dashboard banner (channels are per-person now)
		'gm'         => 'User',
		'supervisor' => "User's Supervisor",
	];
	// Roles listed in reverse (last role → role 1): site_pulse_get_all_roles() returns hierarchy
	// DESC, so array_reverse() puts the lowest role first here without disturbing that shared order.
	foreach ( array_reverse( site_pulse_get_all_roles() ) as $r ) {
		$slug = (string) ( $r['slug'] ?? '' );
		if ( '' === $slug ) continue;
		$cols[ 'role:' . $slug ] = (string) ( $r['label'] ?? $slug );
	}
	return $cols;
}

// Defaults mirror the original hard-coded recipients (push on by default — every notified event also
// wakes the recipient's devices; an admin can uncheck Push per event in Settings → Notifications).
function site_pulse_notification_defaults(): array {
	$defaults = [
		'report_submitted'            => [ 'bell' => 1, 'supervisor' => 1, 'push' => 1 ],
	];
	// Each report with reminders on defaults to notifying its own submitter (+ push), matching the old
	// single "report due" behavior; admins can re-route per report in Settings → Notifications.
	if ( function_exists( 'site_pulse_get_all_report_templates' ) ) {
		foreach ( site_pulse_get_all_report_templates() as $tpl ) {
			if ( empty( $tpl['send_reminders'] ) ) continue;
			$defaults[ 'report_due:' . (string) $tpl['slug'] ] = [ 'bell' => 1, 'gm' => 1, 'push' => 1 ];
		}
	}
	return array_merge( $defaults, [
		'reports_past_due'            => [ 'bell' => 1, 'role:supervisor' => 1, 'role:admin' => 1, 'role:owner' => 1 ],
		'survey_received'             => [ 'bell' => 1, 'gm' => 1, 'supervisor' => 1, 'push' => 1 ],
		'action_pending'              => [ 'bell' => 1, 'gm' => 1, 'push' => 1 ],
		'action_followup'             => [ 'bell' => 1, 'gm' => 1, 'supervisor' => 1, 'push' => 1 ],
		'action_resolved'             => [ 'bell' => 1, 'supervisor' => 1, 'push' => 1 ],
		'action_urgent'               => [ 'bell' => 1, 'supervisor' => 1, 'push' => 1 ],
		'period_ending_2days'         => [ 'bell' => 1, 'gm' => 1, 'push' => 1 ],
		'period_ending_tomorrow'      => [ 'bell' => 1, 'gm' => 1, 'push' => 1 ],
		'period_ends_today'           => [ 'bell' => 1, 'gm' => 1, 'push' => 1 ],
		'mileage_pending'             => [ 'bell' => 1, 'role:admin' => 1, 'role:owner' => 1, 'push' => 1 ],
		'mileage_approved'            => [ 'bell' => 1, 'gm' => 1, 'push' => 1 ],
		'mileage_rejected'            => [ 'bell' => 1, 'gm' => 1, 'push' => 1 ],
		// Expense-report approval: submit → the employee's supervisor; approve/reject → the employee.
		'expense_report_submitted'    => [ 'bell' => 1, 'supervisor' => 1, 'email' => 1, 'push' => 1 ],
		'expense_report_approved'     => [ 'bell' => 1, 'gm' => 1, 'push' => 1 ],
		'expense_report_rejected'     => [ 'bell' => 1, 'gm' => 1, 'push' => 1 ],
	] );
}

// The effective matrix: saved overrides per event, falling back to defaults for any event not saved.
function site_pulse_get_notification_routing(): array {
	$raw   = site_pulse_get_setting( 'notification_routing', '' );
	$saved = $raw !== '' ? json_decode( $raw, true ) : null;
	$defaults = site_pulse_notification_defaults();
	$out = [];
	foreach ( site_pulse_notification_events() as $ev => $label ) {
		$out[ $ev ] = ( is_array( $saved ) && isset( $saved[ $ev ] ) && is_array( $saved[ $ev ] ) )
			? $saved[ $ev ]
			: ( $defaults[ $ev ] ?? [] );
	}
	return $out;
}

// Fan a notification out to whichever recipient groups the matrix enables for this event.
// $subject_user_id is the person the event is "about" (report author, action-item owner, the
// proposer/creator of a mileage location) — it drives the contextual 'gm' and 'supervisor' columns.
function site_pulse_dispatch_notification( string $event, int $subject_user_id, string $message, int $related_id = 0, string $related_type = '' ): void {
	$cols = site_pulse_get_notification_routing()[ $event ] ?? [];
	if ( empty( $cols ) ) return;

	// The routing decides WHO (and whether it's also a dashboard banner). HOW each recipient hears —
	// App / Push / Email / Text — is their own choice in Settings → Notifications (site_pulse_deliver).
	// The old per-event bell/push/email/sms flags in saved routing are ignored.
	$on_dashboard = ! empty( $cols['dashboard'] );

	$recipients = [];
	if ( ! empty( $cols['gm'] ) && $subject_user_id ) {
		$recipients[] = $subject_user_id;
	}
	if ( ! empty( $cols['supervisor'] ) && $subject_user_id ) {
		$p = site_pulse_get_user_profile( $subject_user_id );
		if ( $p && (int) $p['supervisor_id'] ) $recipients[] = (int) $p['supervisor_id'];
	}
	// Role-broadcast columns ('role:<slug>'), plus back-compat for the pre-dynamic fixed keys.
	$legacy_role_cols = [ 'all_gms' => 'manager', 'all_supervisors' => 'supervisor', 'admin' => 'admin', 'managers' => 'non-store-manager', 'owners' => 'owner' ];
	foreach ( $cols as $ckey => $on ) {
		if ( empty( $on ) ) continue;
		$slug = ( 0 === strpos( $ckey, 'role:' ) ) ? substr( $ckey, 5 ) : ( $legacy_role_cols[ $ckey ] ?? '' );
		if ( '' !== $slug ) $recipients = array_merge( $recipients, site_pulse_user_ids_with_role( $slug ) );
	}

	$recipients = array_values( array_unique( array_map( 'intval', array_filter( $recipients ) ) ) );
	foreach ( $recipients as $rid ) site_pulse_deliver( $rid, $event, $message, $related_id, $related_type, $on_dashboard );
}

// Email one recipient a plain notification (used by the matrix' Email channel + new-message emails).
function site_pulse_notify_email( int $user_id, string $message ): void {
	$u = get_userdata( $user_id );
	if ( ! $u || ! is_email( $u->user_email ) ) return;
	$site = bp_business_name();
	wp_mail( $u->user_email, $site . ' — notification', $message . "\n\n" . home_url( '/' ) );
}

// The current user's un-acknowledged dashboard banner messages (notifications flagged on_dashboard
// via the matrix' "Dashboard" column), newest first.
function site_pulse_get_dashboard_messages( int $user_id ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare(
		"SELECT id, message, related_id, related_type, created_at
		 FROM " . site_pulse_table('notifications') . "
		 WHERE user_id = %d AND on_dashboard = 1 AND is_archived = 0
		 ORDER BY created_at DESC",
		$user_id
	), ARRAY_A ) ?: [];
}

// Acknowledge (X) a dashboard banner — clears its dashboard flag and marks it read. Owner-only.
add_action( 'wp_ajax_site_pulse_ack_dashboard_message', 'site_pulse_ajax_ack_dashboard_message' );
function site_pulse_ajax_ack_dashboard_message(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$id      = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid id.' ] );
	global $wpdb;
	$wpdb->update(
		site_pulse_table('notifications'),
		[ 'on_dashboard' => 0, 'is_read' => 1 ],
		[ 'id' => $id, 'user_id' => $user_id ]
	);
	wp_send_json_success( [ 'message' => 'Acknowledged.' ] );
}

add_action( 'wp_ajax_site_pulse_get_notification_settings', 'site_pulse_ajax_get_notification_settings' );
function site_pulse_ajax_get_notification_settings(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_can_manage_global_notifications() ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );

	wp_send_json_success( [
		'events'        => site_pulse_notification_events_active(),   // only events whose feature is on
		'columns'       => site_pulse_notification_columns(),
		'routing'       => site_pulse_get_notification_routing(),
		'email_enabled' => site_pulse_get_setting( 'notifications_email_enabled', '0' ),
		'push_enabled'  => site_pulse_get_setting( 'push_enabled', '0' ),
		'sms_enabled'   => ( site_pulse_get_setting( 'sms_nudge_enabled', '0' ) === '1' && function_exists( 'sp_sms_nudge_twilio_ready' ) && sp_sms_nudge_twilio_ready() ) ? '1' : '0',
		'sms_switch'    => site_pulse_get_setting( 'sms_nudge_enabled', '0' ),   // the raw "Allow text" switch (Twilio may still be missing)
	] );
}

add_action( 'wp_ajax_site_pulse_save_notification_settings', 'site_pulse_ajax_save_notification_settings' );
function site_pulse_ajax_save_notification_settings(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_can_manage_global_notifications() ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );

	$in = json_decode( wp_unslash( $_POST['routing'] ?? '' ), true );
	if ( ! is_array( $in ) ) wp_send_json_error( [ 'message' => 'Invalid data.' ] );

	// Start from whatever's already saved so events HIDDEN from the matrix (feature off) keep their
	// settings, then overwrite only the rows the matrix actually posted (the active events).
	$existing = json_decode( (string) site_pulse_get_setting( 'notification_routing', '' ), true );
	$clean    = is_array( $existing ) ? $existing : [];

	foreach ( site_pulse_notification_events() as $ev => $label ) {
		if ( ! isset( $in[ $ev ] ) ) continue;            // not in this save (hidden row) → leave as-is
		$row        = is_array( $in[ $ev ] ) ? $in[ $ev ] : [];
		$clean[ $ev ] = [];
		foreach ( site_pulse_notification_columns() as $ck => $cl ) {
			if ( ! empty( $row[ $ck ] ) ) $clean[ $ev ][ $ck ] = 1;
		}
	}
	site_pulse_set_setting( 'notification_routing', wp_json_encode( $clean ) );

	wp_send_json_success( [ 'message' => 'Saved.' ] );
}

// Current expense/mileage reporting period [start,end] from the configured anchor + length (the
// Mileage Settings period), or null if not configured. Periods tile forward from the anchor date.
function site_pulse_current_expense_period(): ?array {
	$length = (int) site_pulse_get_setting( 'mileage_period_length', '0' );
	$anchor = site_pulse_get_setting( 'mileage_period_anchor', '' );
	if ( $length < 1 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $anchor ) ) return null;

	$day       = 86400;
	$anchor_ts = strtotime( $anchor . ' 00:00:00' );
	$today_ts  = strtotime( current_time( 'Y-m-d' ) . ' 00:00:00' );
	if ( $anchor_ts === false || $today_ts === false ) return null;

	$idx      = (int) floor( ( $today_ts - $anchor_ts ) / ( $day * $length ) );
	$start_ts = $anchor_ts + $idx * $length * $day;
	$end_ts   = $start_ts + ( $length - 1 ) * $day;
	return [ 'start' => gmdate( 'Y-m-d', $start_ts ), 'end' => gmdate( 'Y-m-d', $end_ts ) ];
}

// PLACEHOLDER — the user IDs who still owe an expense report for the given period. The expense-report
// SUBMIT flow doesn't exist yet, so this returns [] (no reminders fire). When that flow is built,
// return the people who CAN submit (e.g. submit_mileage cap) MINUS those who already submitted an
// expense report whose period matches [$period_start,$period_end].
function site_pulse_users_pending_expense_report( string $period_start, string $period_end ): array {
	return [];
}

// Daily cron — fires the period-ending reminders to whoever still owes an expense report. Wired now
// (events + matrix + dispatch); no-ops until the placeholder above returns real pending users.
add_action( 'site_pulse_expense_period_reminder', 'site_pulse_run_expense_period_reminders' );
function site_pulse_run_expense_period_reminders(): void {
	$period = site_pulse_current_expense_period();
	if ( ! $period ) return;

	$today_ts   = strtotime( current_time( 'Y-m-d' ) . ' 00:00:00' );
	$end_ts     = strtotime( $period['end'] . ' 00:00:00' );
	$days_until  = (int) round( ( $end_ts - $today_ts ) / 86400 );

	$event = '';
	if     ( $days_until === 2 ) $event = 'period_ending_2days';
	elseif ( $days_until === 1 ) $event = 'period_ending_tomorrow';
	elseif ( $days_until === 0 ) $event = 'period_ends_today';
	if ( ! $event ) return;

	$pending = site_pulse_users_pending_expense_report( $period['start'], $period['end'] );
	if ( empty( $pending ) ) return;

	$when = [ 'period_ending_2days' => 'in 2 days', 'period_ending_tomorrow' => 'tomorrow', 'period_ends_today' => 'today' ][ $event ];
	$msg  = sprintf( 'Reminder: the expense report period ends %s and you haven\'t submitted yet.', $when );
	foreach ( $pending as $uid ) {
		site_pulse_dispatch_notification( $event, (int) $uid, $msg, 0, 'expense_period' );
	}
}

// Human label for a report frequency value. '' for unknown/unset.
function site_pulse_frequency_label( string $freq ): string {
	$map = [ 'weekly' => 'Weekly', 'biweekly' => 'Bi-Weekly', 'monthly' => 'Monthly' ];
	return $map[ $freq ] ?? '';
}

// Is today a report due date, given a frequency (weekly | biweekly | monthly) and a starting due date?
// Periods tile forward from the anchor — like the expense period, but driven by a frequency.
function site_pulse_report_is_due_today( string $frequency, string $anchor ): bool {
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $anchor ) ) return false;
	$anchor_ts = strtotime( $anchor . ' 00:00:00' );
	$today_ts  = strtotime( current_time( 'Y-m-d' ) . ' 00:00:00' );
	if ( $anchor_ts === false || $today_ts === false || $today_ts < $anchor_ts ) return false;

	if ( 'monthly' === $frequency ) {
		// Same day-of-month as the anchor, clamped to the month's length (e.g. a 31st anchor → 30th/28th).
		$want = (int) gmdate( 'j', $anchor_ts );
		$dim  = (int) gmdate( 't', $today_ts );
		return (int) gmdate( 'j', $today_ts ) === min( $want, $dim );
	}

	$step = ( 'weekly' === $frequency ) ? 7 : ( ( 'biweekly' === $frequency ) ? 14 : 0 );
	if ( $step < 1 ) return false;
	$days = (int) round( ( $today_ts - $anchor_ts ) / 86400 );
	return ( $days % $step ) === 0;
}

// Daily cron — when any report with "Send reminders" on falls due today (per that report's own
// frequency + first-due date), post a PERSONAL "due today" reminder to each person who must submit it.
// Routing is per-report: the event key is 'report_due:{slug}', so Settings → Notifications can route
// each report's reminder independently (the contextual User column reaches the person who owes it,
// User's Supervisor their boss). No-op for reports without send_reminders / frequency / start date.
add_action( 'site_pulse_report_due_reminder', 'site_pulse_run_report_due_reminders' );
function site_pulse_run_report_due_reminders(): void {
	if ( function_exists( 'site_pulse_module_on' ) && ! site_pulse_module_on( 'reports' ) ) return;

	global $wpdb;
	$today  = current_time( 'Y-m-d' );
	$ntable = site_pulse_table('notifications');
	$users  = site_pulse_get_all_users( true );   // active, non-superadmin — evaluated once per run

	foreach ( site_pulse_get_all_report_templates() as $tpl ) {
		if ( empty( $tpl['send_reminders'] ) ) continue;
		$freq   = (string) ( $tpl['frequency'] ?? '' );
		$anchor = (string) ( $tpl['report_anchor'] ?? '' );
		if ( '' === $freq || '' === $anchor ) continue;                 // not scheduled → skip
		if ( ! site_pulse_report_is_due_today( $freq, $anchor ) ) continue;

		$slug        = (string) $tpl['slug'];
		$event       = 'report_due:' . $slug;
		$submit_cap  = site_pulse_report_submit_cap( $slug );
		$legacy_role = (string) ( $tpl['required_role_slug'] ?? '' );
		$name        = (string) ( $tpl['name'] ?? 'report' );

		// Due today — one personal banner per person who can submit THIS report (new per-report cap,
		// or the legacy submit_reports cap when their role matches the report's original required role).
		foreach ( $users as $u ) {
			$uid = (int) ( $u['user_id'] ?? 0 );
			if ( ! $uid ) continue;
			$can = site_pulse_has_cap_raw( $uid, $submit_cap )
				|| ( '' !== $legacy_role && (string) ( $u['role_slug'] ?? '' ) === $legacy_role && site_pulse_has_cap_raw( $uid, 'submit_reports' ) );
			if ( ! $can ) continue;
			// Clear this user's leftover due banner for THIS report first, then post a fresh "due today".
			$wpdb->query( $wpdb->prepare(
				"UPDATE $ntable SET on_dashboard = 0, is_read = 1 WHERE user_id = %d AND type = %s AND on_dashboard = 1",
				$uid, $event
			) );
			site_pulse_dispatch_notification( $event, $uid, 'Your ' . $name . ' is due today.', 0, 'report' );
		}
	}

	// Day(s) after a due date: anyone still holding an un-acked "due today" banner from a prior day
	// (didn't submit, didn't X it) has the wording switched to "past due". Today's fresh banners are
	// excluded by the created_at < today guard. Matches every per-report reminder type.
	$wpdb->query( $wpdb->prepare(
		"UPDATE $ntable SET message = 'Your report is past due.'
		 WHERE type LIKE 'report_due:%' AND on_dashboard = 1 AND message LIKE 'Your %is due today.' AND DATE(created_at) < %s",
		$today
	) );
}


// Past-due reports: GMs / Supervisors whose last SUBMITTED report is older than their report
// frequency (or who've never submitted while a schedule is configured). Powers the dashboard widget.
function site_pulse_reports_past_due(): array {
	global $wpdb;
	$now   = current_time( 'timestamp' );
	$out   = [];
	$types = [
		'manager'    => [ 'freq' => site_pulse_get_setting( 'gm_report_frequency', '' ),         'role' => 'GM' ],
		'supervisor' => [ 'freq' => site_pulse_get_setting( 'supervisor_report_frequency', '' ), 'role' => 'Supervisor' ],
	];
	foreach ( $types as $slug => $cfg ) {
		$freq = $cfg['freq'];
		if ( '' === $freq ) continue;   // that report type isn't on a schedule → nobody's "past due"
		$cutoff = strtotime( ( 'weekly' === $freq ? '-7 days' : ( 'biweekly' === $freq ? '-14 days' : '-1 month' ) ), $now );
		foreach ( site_pulse_user_ids_with_role( $slug ) as $uid ) {
			// Only people whose "Submit reports" box is actually checked (role default or per-user
			// override). has_cap_raw — NOT user_can — so a god doesn't bypass it, and the reports
			// module being on/off (already gated at the widget level) doesn't change the roster.
			if ( ! site_pulse_has_cap_raw( $uid, 'submit_reports' ) ) continue;
			$profile = site_pulse_get_user_profile( $uid );
			if ( ! $profile || ( $profile['status'] ?? 'active' ) !== 'active' ) continue;
			$last    = $wpdb->get_var( $wpdb->prepare(
				"SELECT MAX(submitted_at) FROM " . site_pulse_table('reports') . " WHERE user_id = %d AND status = 'submitted'",
				$uid
			) );
			$last_ts = $last ? strtotime( $last ) : 0;
			if ( $last_ts && $last_ts >= $cutoff ) continue;   // submitted recently enough → not past due
			$u   = get_userdata( $uid );
			$loc = site_pulse_get_location( (int) ( $profile['location_id'] ?? 0 ) );
			$out[] = [
				'user_id'    => $uid,
				'name'       => $u ? $u->display_name : ( 'User #' . $uid ),
				'role'       => $cfg['role'],
				'location'   => $loc ? $loc['name'] : '',
				'last_label' => $last_ts ? ( human_time_diff( $last_ts, $now ) . ' ago' ) : 'Never submitted',
				'last'       => $last ?: '',
			];
		}
	}
	// Most overdue first: never-submitted (empty 'last') sort ahead of the oldest dates.
	usort( $out, function( $a, $b ) { return strcmp( $a['last'], $b['last'] ); } );
	return $out;
}

// Who sees the past-due widget — driven by the role-group columns of the 'reports_past_due' row in
// Settings → Notifications (All GMs / All Supervisors / Admin / Managers / Owners). God always sees it.
function site_pulse_user_sees_pastdue_widget( int $user_id ): bool {
	if ( function_exists( 'site_pulse_is_god' ) && site_pulse_is_god( $user_id ) ) return true;
	if ( function_exists( 'site_pulse_module_on' ) && ! site_pulse_module_on( 'reports' ) ) return false;
	$profile = site_pulse_get_user_profile( $user_id );
	if ( ! $profile ) return false;
	$role = site_pulse_get_role( (int) $profile['role_id'] );
	$slug = $role['slug'] ?? '';
	if ( '' === $slug ) return false;
	$routing = site_pulse_get_notification_routing();
	return ! empty( $routing['reports_past_due'][ 'role:' . $slug ] );
}

add_action( 'wp_ajax_site_pulse_pastdue_reports', 'site_pulse_ajax_pastdue_reports' );
function site_pulse_ajax_pastdue_reports(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	if ( ! site_pulse_user_sees_pastdue_widget( $user_id ) ) wp_send_json_error( [ 'message' => 'Not permitted.' ] );
	wp_send_json_success( [ 'list' => site_pulse_reports_past_due() ] );
}

/*--------------------------------------------------------------
# AI — Claude API
--------------------------------------------------------------*/

function site_pulse_get_api_key(): string {
	$key = site_pulse_get_setting( 'claude_api_key', '' );
	return $key ? base64_decode( $key ) : '';
}

function site_pulse_set_api_key( string $key ): void {
	site_pulse_set_setting( 'claude_api_key', base64_encode( $key ) );
}

function site_pulse_call_claude( string $prompt, string $system = '', array $opts = [], &$debug = null ): ?string {
	$debug = null;
	$api_key = site_pulse_get_api_key();
	if ( ! $api_key ) { $debug = 'No API key configured.'; return null; }

	// Multi-turn callers (the AI Assistant) pass a full messages array via opts; everyone else sends a
	// single user prompt.
	$messages = ( ! empty( $opts['messages'] ) && is_array( $opts['messages'] ) )
		? $opts['messages']
		: [ [ 'role' => 'user', 'content' => $prompt ] ];

	// Defaults preserved for existing callers; toll reconciliation passes a larger max_tokens.
	// Model: claude-sonnet-4-6 (the prior claude-sonnet-4-20250514 now 404s — retired on this account).
	$body = [
		'model'      => $opts['model']      ?? 'claude-sonnet-4-6',
		'max_tokens' => $opts['max_tokens'] ?? 2048,
		'messages'   => $messages,
	];

	if ( $system ) {
		$body['system'] = $system;
	}

	$args = [
		'headers' => [
			'Content-Type'      => 'application/json',
			'x-api-key'         => $api_key,
			'anthropic-version' => '2023-06-01',
		],
		'body'    => wp_json_encode( $body ),
		'timeout' => $opts['timeout'] ?? 30,
	];

	// Anthropic returns transient errors under load — 429 (rate limit), 500/502/503, and 529 (overloaded).
	// Retry a few times with backoff so a momentary blip doesn't surface to the user. A 'Retry-After'
	// header (sent on 429) is honored. Permanent errors (400/401/404…) fail immediately.
	$max_attempts = max( 1, (int) ( $opts['retries'] ?? 3 ) );
	$transient    = [ 429, 500, 502, 503, 529 ];
	$status       = 0;
	$data         = null;
	$response     = null;

	for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
		$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', $args );

		if ( is_wp_error( $response ) ) {
			if ( $attempt < $max_attempts ) { sleep( min( 4, $attempt * 2 ) ); continue; }
			$debug = 'Request failed: ' . $response->get_error_message();
			site_pulse_log( 'ai_error', 'Claude API error: ' . $response->get_error_message() );
			return null;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $status && ! empty( $data['content'][0]['text'] ) ) {
			return $data['content'][0]['text'];
		}

		if ( in_array( $status, $transient, true ) && $attempt < $max_attempts ) {
			$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			sleep( $retry_after > 0 ? min( 10, $retry_after ) : min( 4, $attempt * 2 ) );
			continue;
		}
		break; // success was handled above; anything here is a permanent error or the last attempt
	}

	$api_msg = $data['error']['message'] ?? wp_remote_retrieve_response_message( $response );
	$debug   = ( in_array( $status, [ 429, 529 ], true ) )
		? "Claude is temporarily overloaded (HTTP $status) — please try again in a moment."
		: "HTTP $status" . ( $api_msg ? ": $api_msg" : '' );
	site_pulse_log( 'ai_error', 'Claude API returned status ' . $status, [ 'response' => $data ] );
	bp_ai_model_alert( $status, $data, $body['model'], 'Site Pulse AI' );
	return null;
}

/**
 * Vision sibling of site_pulse_call_claude: one image (base64) + a text prompt → model reply.
 * Used by the reusable receipt scanner; reused by any future "read this photo" feature.
 */
function site_pulse_call_claude_vision( string $image_b64, string $media_type, string $prompt, string $system = '', array $opts = [], &$debug = null ): ?string {
	$debug   = null;
	$api_key = site_pulse_get_api_key();
	if ( ! $api_key ) { $debug = 'No API key configured.'; return null; }

	$body = [
		'model'      => $opts['model']      ?? 'claude-sonnet-4-6',
		'max_tokens' => $opts['max_tokens'] ?? 1024,
		'messages'   => [ [
			'role'    => 'user',
			'content' => [
				[ 'type' => 'image', 'source' => [ 'type' => 'base64', 'media_type' => $media_type, 'data' => $image_b64 ] ],
				[ 'type' => 'text', 'text' => $prompt ],
			],
		] ],
	];
	if ( $system ) $body['system'] = $system;

	$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
		'headers' => [
			'Content-Type'      => 'application/json',
			'x-api-key'         => $api_key,
			'anthropic-version' => '2023-06-01',
		],
		'body'    => wp_json_encode( $body ),
		'timeout' => $opts['timeout'] ?? 45,
	] );

	if ( is_wp_error( $response ) ) {
		$debug = 'Request failed: ' . $response->get_error_message();
		site_pulse_log( 'ai_error', 'Claude vision error: ' . $response->get_error_message() );
		return null;
	}

	$status = wp_remote_retrieve_response_code( $response );
	$data   = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( $status !== 200 || empty( $data['content'][0]['text'] ) ) {
		$api_msg = $data['error']['message'] ?? wp_remote_retrieve_response_message( $response );
		$debug   = "HTTP $status" . ( $api_msg ? ": $api_msg" : '' );
		site_pulse_log( 'ai_error', 'Claude vision returned status ' . $status, [ 'response' => $data ] );
		bp_ai_model_alert( (int) $status, $data, $body['model'], 'Site Pulse AI' );
		return null;
	}

	return $data['content'][0]['text'];
}


/*--------------------------------------------------------------
# Ask (bottom bar) — "how do I…" → the screen that does it
#
# The browser matches the question against the user's own menu first; when that
# isn't confident it sends the question plus that same numbered list of screens
# here, and Claude picks one. The list comes from the menu the user can already
# see, so Ask can only ever point at a screen they have access to.
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_ask_nav', 'site_pulse_ajax_ask_nav' );
function site_pulse_ajax_ask_nav(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! is_user_logged_in() ) wp_send_json_error( [ 'message' => 'Please sign in again.' ] );

	$question = sanitize_text_field( wp_unslash( $_POST['question'] ?? '' ) );
	$list     = json_decode( wp_unslash( (string) ( $_POST['destinations'] ?? '[]' ) ), true );
	if ( $question === '' || ! is_array( $list ) || ! $list ) wp_send_json_error( [ 'message' => 'Type what you want to do.' ] );

	$lines = [];
	foreach ( array_slice( $list, 0, 200 ) as $d ) {
		$id   = (int) ( $d['id'] ?? 0 );
		$path = sanitize_text_field( (string) ( $d['path'] ?? '' ) );
		if ( $id > 0 && $path !== '' ) $lines[] = "{$id}: {$path}";
	}
	$system = 'You route questions in a business web app to the one screen where the user can do or find what they ask about. '
	        . 'Reply with only the number of the best screen from the list, or 0 if none fits. No other text.';
	$reply  = site_pulse_call_claude( "Question: {$question}\n\nScreens:\n" . implode( "\n", $lines ), $system,
		[ 'model' => 'claude-haiku-4-5', 'max_tokens' => 10, 'timeout' => 15, 'retries' => 1 ], $debug );
	if ( $reply === null ) wp_send_json_error( [ 'message' => $debug ?: 'Ask is unavailable right now.' ] );

	wp_send_json_success( [ 'id' => (int) preg_replace( '/\D+/', '', $reply ) ] );
}


/*--------------------------------------------------------------
# AI Assistant — company-voiced chat (role + brand voice → tailored output)
--------------------------------------------------------------*/

// Default roles, used until an admin customizes the list (Settings → AI Roles). Each = name + persona.
function site_pulse_ai_assistant_default_roles(): array {
	return [
		[ 'name' => 'Social Media Manager',  'persona' => 'You craft engaging social posts (Facebook, Instagram). Hook fast, keep it skimmable, end with a clear call to action, and add a few relevant hashtags when useful.' ],
		[ 'name' => 'Ad Copy Writer',        'persona' => 'You write persuasive, benefit-led ad and promotional copy. Lead with the offer, create a little urgency, and finish with a strong CTA. Offer 2-3 variations unless told otherwise.' ],
		[ 'name' => 'Customer Service Agent', 'persona' => 'You write warm, professional, solution-focused customer replies. Acknowledge, empathize, resolve, and keep it concise.' ],
		[ 'name' => 'Email Writer',          'persona' => 'You write clear, friendly business emails — a strong subject line, a brief body, and an obvious next step.' ],
		[ 'name' => 'General Assistant',     'persona' => 'You are a helpful, versatile business assistant.' ],
	];
}

// The configured role list (or defaults if none saved).
function site_pulse_ai_assistant_roles(): array {
	$raw = site_pulse_get_setting( 'ai_assistant_roles', '' );
	$arr = $raw ? json_decode( $raw, true ) : null;
	if ( ! is_array( $arr ) || ! $arr ) return site_pulse_ai_assistant_default_roles();
	$out = [];
	foreach ( $arr as $r ) {
		if ( ! is_array( $r ) ) continue;
		$n = trim( (string) ( $r['name'] ?? '' ) );
		if ( '' === $n ) continue;
		$out[] = [ 'name' => $n, 'persona' => trim( (string) ( $r['persona'] ?? '' ) ) ];
	}
	return $out ?: site_pulse_ai_assistant_default_roles();
}

// The assistant's display name (what employees see in the nav/header). Defaults to "AI Assistant";
// a company can rename it (e.g. "bAIbes") in Settings → AI Roles.
function site_pulse_ai_assistant_name(): string {
	$n = trim( (string) site_pulse_get_setting( 'ai_assistant_name', '' ) );
	return '' !== $n ? $n : 'AI Assistant';
}

// System prompt = role persona + company brand voice + "interpret casual requests like a pro" guidance.
function site_pulse_ai_assistant_system( string $role_name, string $persona ): string {
	$company = trim( (string) site_pulse_get_setting( 'company_name', '' ) );
	$voice   = function_exists( 'site_pulse_get_company_voice' ) ? trim( site_pulse_get_company_voice( '' ) ) : '';
	$who     = '' !== $company ? "for {$company}" : 'for this company';

	$s  = 'You are an expert ' . ( '' !== $role_name ? $role_name : 'assistant' ) . " {$who}. ";
	if ( '' !== $persona ) $s .= $persona . ' ';
	$s .= "\n\nProduce polished, ready-to-use output. Employees often type brief or casual requests — interpret them generously like a skilled colleague would, make reasonable assumptions, and deliver something usable rather than asking a lot of clarifying questions. Only ask a question when the request genuinely can't proceed without it.";
	if ( '' !== $voice ) {
		$s .= "\n\nAlways write in this company's brand voice and follow these guidelines:\n" . $voice;
	}
	return $s;
}

// AJAX — roles for the assistant's dropdown (anyone who can use the assistant).
add_action( 'wp_ajax_site_pulse_ai_assistant_roles', 'site_pulse_ajax_ai_assistant_roles' );
function site_pulse_ajax_ai_assistant_roles(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	if ( ! ( site_pulse_user_can( $uid, 'use_ai_assistant' ) || site_pulse_god_can_override() ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	wp_send_json_success( [ 'roles' => site_pulse_ai_assistant_roles(), 'name' => site_pulse_ai_assistant_name() ] );
}

// AJAX — one chat turn. Takes the role + the running conversation; returns the assistant's reply.
add_action( 'wp_ajax_site_pulse_ai_assistant_send', 'site_pulse_ajax_ai_assistant_send' );
function site_pulse_ajax_ai_assistant_send(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	if ( ! ( site_pulse_user_can( $uid, 'use_ai_assistant' ) || site_pulse_god_can_override() ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	if ( ! site_pulse_get_api_key() ) wp_send_json_error( [ 'message' => 'No AI key is configured for this site.' ] );

	$role_name = sanitize_text_field( wp_unslash( $_POST['role'] ?? '' ) );
	$raw_msgs  = json_decode( wp_unslash( $_POST['messages'] ?? '' ), true );
	if ( ! is_array( $raw_msgs ) || ! $raw_msgs ) wp_send_json_error( [ 'message' => 'Nothing to send.' ] );

	// Sanitize the conversation: only user/assistant turns, non-empty, capped length + history depth.
	$messages = [];
	foreach ( array_slice( $raw_msgs, -40 ) as $m ) {
		$role = ( ( $m['role'] ?? '' ) === 'assistant' ) ? 'assistant' : 'user';
		$text = trim( (string) ( $m['content'] ?? '' ) );
		if ( '' === $text ) continue;
		$messages[] = [ 'role' => $role, 'content' => mb_substr( $text, 0, 8000 ) ];
	}
	$lastMsg = $messages ? end( $messages ) : null;
	if ( ! $lastMsg || 'user' !== $lastMsg['role'] ) wp_send_json_error( [ 'message' => 'Nothing to send.' ] );

	// Resolve the role's persona (blank for a custom-typed role — the name alone still steers the system).
	$persona = '';
	foreach ( site_pulse_ai_assistant_roles() as $r ) {
		if ( strcasecmp( $r['name'], $role_name ) === 0 ) { $persona = $r['persona']; break; }
	}
	$system = site_pulse_ai_assistant_system( $role_name, $persona );

	$dbg   = null;
	$reply = site_pulse_call_claude( '', $system, [ 'messages' => $messages, 'max_tokens' => 2048 ], $dbg );
	if ( null === $reply ) wp_send_json_error( [ 'message' => $dbg ?: 'The AI did not respond — please try again.' ] );

	site_pulse_log( 'ai_assistant', 'AI Assistant used', [ 'role' => $role_name ] );
	wp_send_json_success( [ 'reply' => $reply ] );
}

// AJAX — admin get/save the editable role list (Settings → AI Roles).
add_action( 'wp_ajax_site_pulse_get_ai_roles', 'site_pulse_ajax_get_ai_roles' );
function site_pulse_ajax_get_ai_roles(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_settings' ) ) return;
	wp_send_json_success( [ 'roles' => site_pulse_ai_assistant_roles(), 'name' => site_pulse_ai_assistant_name() ] );
}
add_action( 'wp_ajax_site_pulse_save_ai_roles', 'site_pulse_ajax_save_ai_roles' );
function site_pulse_ajax_save_ai_roles(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_settings' ) ) return;
	if ( isset( $_POST['name'] ) ) {
		site_pulse_set_setting( 'ai_assistant_name', mb_substr( trim( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ), 0, 40 ) );
	}
	$in  = json_decode( wp_unslash( $_POST['roles'] ?? '' ), true );
	$out = [];
	if ( is_array( $in ) ) {
		foreach ( $in as $r ) {
			if ( ! is_array( $r ) ) continue;
			$n = trim( (string) ( $r['name'] ?? '' ) );
			if ( '' === $n ) continue;
			$out[] = [ 'name' => mb_substr( $n, 0, 60 ), 'persona' => mb_substr( trim( (string) ( $r['persona'] ?? '' ) ), 0, 1500 ) ];
		}
	}
	site_pulse_set_setting( 'ai_assistant_roles', wp_json_encode( $out ) );
	wp_send_json_success( [ 'roles' => site_pulse_ai_assistant_roles(), 'name' => site_pulse_ai_assistant_name() ] );
}


/*--------------------------------------------------------------
# AI — Action Items from Report
--------------------------------------------------------------*/

function site_pulse_generate_action_items( int $report_id ): array {
	$report  = site_pulse_get_report( $report_id );
	if ( ! $report ) return [];

	$answers  = site_pulse_get_report_answers( $report_id );
	$template = site_pulse_get_template( (int) $report['template_id'] );
	$fields   = $template ? site_pulse_get_template_fields( $template['id'] ) : [];
	$location = site_pulse_get_location( (int) $report['location_id'] );
	$user     = get_userdata( $report['user_id'] );

	$field_map = [];
	foreach ( $fields as $f ) $field_map[ $f['field_key'] ] = $f['label'];

	$report_text = "Manager Report\n";
	$report_text .= "Location: " . ( $location ? $location['name'] : 'Unknown' ) . "\n";
	$report_text .= "Manager: " . ( $user ? $user->display_name : 'Unknown' ) . "\n";
	$report_text .= "Date: " . $report['report_period_start'] . "\n\n";

	foreach ( $answers as $a ) {
		$label = $field_map[ $a['field_key'] ] ?? $a['field_key'];
		$text  = $a['answer_text'] ?? '';
		if ( trim( $text ) ) {
			$report_text .= "## {$label}\n{$text}\n\n";
		}
	}

	// Include unresolved items from previous reports
	$open_items = site_pulse_get_action_items( [
		'user_id' => $report['user_id'],
		'status'  => 'open',
	] );

	if ( $open_items ) {
		$report_text .= "\n## Previously Unresolved Action Items\n";
		foreach ( $open_items as $item ) {
			$from = ! empty( $item['created_at'] ) ? date_i18n( 'M j, Y', strtotime( (string) $item['created_at'] ) ) : 'earlier';
			$report_text .= "- [{$item['category']}] {$item['description']} (from {$from})\n";
		}
	}

	$system = site_pulse_prompt_extract_action_items();

	$result = site_pulse_call_claude( $report_text, $system );
	if ( ! $result ) return [];

	$result = trim( $result );
	if ( strpos( $result, '```' ) !== false ) {
		$result = preg_replace( '/```(?:json)?\s*/', '', $result );
		$result = preg_replace( '/```\s*$/', '', $result );
	}

	$items = json_decode( $result, true );
	if ( ! is_array( $items ) ) {
		site_pulse_log( 'ai_error', 'Failed to parse action items JSON', [ 'raw' => $result ] );
		return [];
	}

	return $items;
}

// Map an action-item urgency/priority to a due date: high → +3 days, medium → +7, low → +14.
// One source of truth for every path that creates an action item.
function site_pulse_action_due_for_priority( string $priority ): string {
	$days = [ 'high' => 3, 'medium' => 7, 'low' => 14 ];
	$d    = $days[ $priority ] ?? 7;
	return date( 'Y-m-d', strtotime( "+{$d} days" ) );
}

function site_pulse_create_action_items_from_report( int $report_id ): int {
	$report = site_pulse_get_report( $report_id );
	if ( ! $report ) return 0;

	$items = site_pulse_generate_action_items( $report_id );
	if ( empty( $items ) ) return 0;

	global $wpdb;
	$now       = current_time( 'mysql' );
	$count     = 0;
	$high_items = [];

	foreach ( $items as $item ) {
		if ( empty( $item['description'] ) ) continue;

		$priority = in_array( $item['priority'] ?? '', [ 'high', 'medium', 'low' ] ) ? $item['priority'] : 'medium';

		$wpdb->insert( site_pulse_table('action_items'), [
			'report_id'   => $report_id,
			'user_id'     => (int) $report['user_id'],
			'location_id' => (int) $report['location_id'],
			'category'    => sanitize_text_field( $item['category'] ?? '' ),
			'description' => sanitize_text_field( $item['description'] ),
			'priority'    => $priority,
			'status'      => 'pending',
			'due_date'    => site_pulse_action_due_for_priority( $priority ),
			'created_at'  => $now,
			'updated_at'  => $now,
		] );
		$count++;
	}

	if ( $count ) {
		$loc = site_pulse_get_location( $report['location_id'] );
		$msg = sprintf( '%d action item%s need your review (%s)',
			$count,
			$count > 1 ? 's' : '',
			$loc ? $loc['name'] : 'Unknown'
		);

		site_pulse_dispatch_notification( 'action_pending', (int) $report['user_id'], $msg, $report_id, 'action_item' );
		site_pulse_log( 'action_items_pending', $msg, [ 'report_id' => $report_id, 'count' => $count ] );
	}

	return $count;
}


// Manually add a personal to-do (the "+ Add Action Item" button) for the current user.
add_action( 'wp_ajax_site_pulse_create_action_item', 'site_pulse_ajax_create_action_item' );
function site_pulse_ajax_create_action_item(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me   = site_pulse_effective_user_id();
	$desc = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );
	$prio = in_array( $_POST['priority'] ?? '', [ 'high', 'medium', 'low' ], true ) ? $_POST['priority'] : 'medium';
	$due  = trim( (string) ( $_POST['due_date'] ?? '' ) );
	$cat  = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
	if ( '' === $cat ) $cat = 'To-Do'; // blank → keep the default label
	$cat  = mb_substr( $cat, 0, 50 );  // labels stay short
	$project = site_pulse_action_project_name( $_POST['project'] ?? '' );
	if ( ! $me )         wp_send_json_error( [ 'message' => 'Not signed in.' ] );
	if ( $desc === '' )  wp_send_json_error( [ 'message' => 'Please enter the to-do.' ] );
	if ( $due === '' || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) ) $due = site_pulse_action_due_for_priority( $prio );

	site_pulse_action_project_add( $me, $project ); // a brand-new one joins my drop-down

	// Optional additional assignees (besides me) — each gets their OWN copy. Validate against the same
	// contact set the New Message picker uses, so you can only assign to people you may interact with.
	$extra = json_decode( (string) wp_unslash( $_POST['assignees'] ?? '[]' ), true );
	$extra = is_array( $extra ) ? array_values( array_unique( array_map( 'intval', $extra ) ) ) : [];
	if ( $extra && function_exists( 'sp_msg_contacts' ) ) {
		$allowed = array_map( 'intval', array_column( sp_msg_contacts( $me ), 'id' ) );
		$extra   = array_values( array_intersect( $extra, $allowed ) );
	}

	// Me first, then the additional people. >1 assignee → a shared group_id so completing/reopening one
	// copy syncs the whole set (same model the chat-created multi-assign items use).
	$assignees = array_values( array_unique( array_merge( [ $me ], array_filter( $extra, fn( $u ) => $u !== $me ) ) ) );
	$multi     = count( $assignees ) > 1;
	$group_id  = $multi ? wp_generate_password( 20, false ) : null;

	$now     = current_time( 'mysql' );
	$me_user = get_userdata( $me );
	$me_name = $me_user ? $me_user->display_name : 'Someone';
	$my_id   = 0;

	global $wpdb;
	foreach ( $assignees as $uid ) {
		$prof = site_pulse_get_user_profile( $uid );
		$loc  = $prof ? (int) $prof['location_id'] : 0;
		$wpdb->insert( site_pulse_table( 'action_items' ), [
			'report_id'   => 0,
			'user_id'     => $uid,
			'created_by'  => $me,
			'location_id' => $loc,
			'category'    => $cat,
			'project'     => $project,
			'description' => $desc,
			'priority'    => $prio,
			'status'      => 'open',
			'due_date'    => $due,
			'group_id'    => $group_id,
			'created_at'  => $now,
			'updated_at'  => $now,
		] );
		$new_id = (int) $wpdb->insert_id;
		if ( $uid === $me ) {
			$my_id = $new_id;
		} else {
			// Notify the added person (bell + their devices), mirroring the chat→action flow.
			site_pulse_deliver( $uid, 'action_pending', sprintf( '%s added an action item for you: %s', $me_name, $desc ), $new_id, 'action_item' );
		}
	}
	wp_send_json_success( [ 'id' => $my_id ] );
}


// Save a user's dashboard widget layout (order + hidden set). Stored per-user; only known widget ids
// are persisted, so stale/unknown ids can't accumulate.
add_action( 'wp_ajax_site_pulse_save_dashboard_layout', 'site_pulse_ajax_save_dashboard_layout' );
function site_pulse_ajax_save_dashboard_layout(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	if ( ! $uid ) wp_send_json_error( [ 'message' => 'Not signed in.' ] );

	// Every dashboard section id (the $sp_widgets registry in page-site-pulse-dashboard.php). A missing id
	// here is silently dropped on save, so the section reverts to its default on the next load.
	$known  = [ 'alerts', 'chat', 'actions', 'reports', 'pastdue', 'mileage', 'feedback', 'directory' ];
	$order  = array_values( array_intersect( array_map( 'sanitize_text_field', (array) ( $_POST['order'] ?? [] ) ), $known ) );
	$hidden = array_values( array_intersect( array_map( 'sanitize_text_field', (array) ( $_POST['hidden'] ?? [] ) ), $known ) );

	update_user_meta( $uid, '_sp_dashboard_layout', wp_json_encode( [ 'order' => $order, 'hidden' => $hidden ] ) );
	wp_send_json_success();
}

// Per-channel feedback counts for the Customer Feedback dashboard widget. Each channel is included
// only if the viewer can access it (so the widget never leaks an area they lack permission for).
add_action( 'wp_ajax_site_pulse_feedback_summary', 'site_pulse_ajax_feedback_summary' );
function site_pulse_ajax_feedback_summary(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	if ( ! $uid ) wp_send_json_error( [ 'message' => 'Not signed in.' ] );

	global $wpdb;
	// Each area also needs its module on — a god holds every cap, even for modules this site doesn't run.
	$mods   = site_pulse_cap_module_map();
	$can    = function ( $c ) use ( $uid, $mods ) {
		if ( isset( $mods[ $c ] ) && ! site_pulse_module_on( $mods[ $c ] ) ) return false;
		return site_pulse_user_can( $uid, $c );
	};
	$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp', true ) - 30 * DAY_IN_SECONDS );
	$out    = [];

	if ( ( $can( 'view_reviews' ) || $can( 'manage_reviews' ) ) && function_exists( 'sp_reviews_table' ) ) {
		$rt  = sp_reviews_table();
		$cnt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $rt WHERE create_time >= %s", $cutoff ) );
		$avg = $wpdb->get_var( $wpdb->prepare( "SELECT AVG(star_rating) FROM $rt WHERE create_time >= %s AND star_rating BETWEEN 1 AND 5", $cutoff ) );
		$out['reviews'] = [ 'count' => $cnt, 'avg' => ( null !== $avg ? round( (float) $avg, 1 ) : null ) ];
	}
	if ( $can( 'view_surveys' ) || $can( 'manage_surveys' ) ) {
		$st = site_pulse_table( 'surveys' );
		$out['surveys'] = [ 'count' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $st WHERE created_at >= %s", $cutoff ) ) ];
	}
	if ( ( $can( 'view_customer_messages' ) || $can( 'manage_customer_messages' ) ) && function_exists( 'sp_cm_table' ) ) {
		$out['messages'] = [ 'unread' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . sp_cm_table( 'cm_conversations' ) . " WHERE unread = 1" ) ];
	}
	if ( ( $can( 'view_emails' ) || $can( 'manage_emails' ) ) && function_exists( 'sp_emails_table' ) ) {
		$out['emails'] = [ 'new' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . sp_emails_table() . " WHERE status = 'new'" ) ];
	}

	wp_send_json_success( $out );
}

/*--------------------------------------------------------------
# Action Items — Queries & AJAX
--------------------------------------------------------------*/

function site_pulse_get_action_items( array $args = [] ): array {
	global $wpdb;
	$where  = [ "1=1" ];
	$values = [];

	if ( ! empty( $args['user_id'] ) ) {
		$where[]  = "ai.user_id = %d";
		$values[] = (int) $args['user_id'];
	}
	if ( ! empty( $args['user_ids'] ) ) {
		$placeholders = implode( ',', array_fill( 0, count( $args['user_ids'] ), '%d' ) );
		$where[]      = "ai.user_id IN ($placeholders)";
		$values       = array_merge( $values, array_map( 'intval', $args['user_ids'] ) );
	}
	if ( ! empty( $args['location_id'] ) ) {
		$where[]  = "ai.location_id = %d";
		$values[] = (int) $args['location_id'];
	}
	if ( ! empty( $args['report_id'] ) ) {
		$where[]  = "ai.report_id = %d";
		$values[] = (int) $args['report_id'];
	}
	if ( ! empty( $args['status'] ) ) {
		$where[]  = "ai.status = %s";
		$values[] = $args['status'];
	} else {
		$where[] = "ai.status != 'pending'";
	}

	$sql = "SELECT ai.*, l.name AS location_name, u.display_name AS user_name, cu.display_name AS creator_name
			FROM " . site_pulse_table('action_items') . " ai
			LEFT JOIN " . site_pulse_table('locations') . " l ON l.id = ai.location_id
			LEFT JOIN {$wpdb->users} u ON u.ID = ai.user_id
			LEFT JOIN {$wpdb->users} cu ON cu.ID = ai.created_by
			WHERE " . implode( ' AND ', $where ) . "
			ORDER BY ai.display_order ASC, FIELD(ai.priority, 'high', 'medium', 'low'), ai.due_date ASC";

	if ( $values ) {
		$sql = $wpdb->prepare( $sql, ...$values );
	}

	$rows = $wpdb->get_results( $sql, ARRAY_A ) ?: [];

	// Who each item is visible to = its assignee(s): all members for a grouped (multi-assigned) item,
	// else just the owner. {id,name} per person so the client can swap the viewer's own name for "you"
	// (and drop the line for solo items). Batch-resolved by group_id — a single extra query, not N+1.
	$group_ids = [];
	foreach ( $rows as $r ) { $g = (string) ( $r['group_id'] ?? '' ); if ( '' !== $g ) $group_ids[ $g ] = true; }
	$group_members = [];
	if ( $group_ids ) {
		$gids = array_keys( $group_ids );
		$ph   = implode( ',', array_fill( 0, count( $gids ), '%s' ) );
		$grows = $wpdb->get_results( $wpdb->prepare(
			"SELECT ai.group_id, ai.user_id, u.display_name AS name
			 FROM " . site_pulse_table('action_items') . " ai
			 LEFT JOIN {$wpdb->users} u ON u.ID = ai.user_id
			 LEFT JOIN " . site_pulse_table('user_profiles') . " up ON up.user_id = ai.user_id
			 LEFT JOIN " . site_pulse_table('roles') . " r ON r.id = up.role_id
			 WHERE ai.group_id IN ($ph)
			 ORDER BY r.hierarchy_level DESC, u.display_name", ...$gids ), ARRAY_A ) ?: [];
		foreach ( $grows as $gr ) {
			$g = (string) $gr['group_id']; $uid = (int) $gr['user_id']; $n = (string) $gr['name'];
			if ( ! $uid || '' === $n ) continue;
			if ( ! isset( $group_members[ $g ] ) ) $group_members[ $g ] = [];
			if ( ! isset( $group_members[ $g ][ $uid ] ) ) $group_members[ $g ][ $uid ] = [ 'id' => $uid, 'name' => $n ];
		}
	}
	// Each person's directory photo too (the same one chat shows), so the avatars can be faces.
	// site_pulse_user_photo() caches per request, so a person on many items is looked up once.
	$with_photo = function ( array $p ): array {
		$p['photo'] = function_exists( 'site_pulse_user_photo' ) ? site_pulse_user_photo( (int) $p['id'] ) : '';
		return $p;
	};
	foreach ( $rows as &$r ) {
		$g = (string) ( $r['group_id'] ?? '' );
		$people = ( '' !== $g && ! empty( $group_members[ $g ] ) )
			? array_values( $group_members[ $g ] )
			: [ [ 'id' => (int) ( $r['user_id'] ?? 0 ), 'name' => (string) ( $r['user_name'] ?? '' ) ] ];
		$r['visible_to'] = array_map( $with_photo, $people );
	}
	unset( $r );

	return $rows;
}

// Whose action items a request is scoped to — the "My Action Items" default, one other person the viewer
// is allowed to see, or everyone they oversee (optionally narrowed to a location). Read from the same
// POST fields the panel's filters send, and shared by the list and the Summarize button so a summary
// always covers exactly what the list beside it is showing.
function site_pulse_action_item_scope_args( int $user_id ): array {
	$args    = [];
	$visible = site_pulse_visible_action_item_user_ids( $user_id );
	if ( ! empty( $_POST['mine'] ) ) {
		// Default to-do view: just my own items.
		$args['user_id'] = $user_id;
	} elseif ( ! empty( $_POST['user_id'] ) && in_array( (int) $_POST['user_id'], $visible, true ) ) {
		$args['user_id'] = (int) $_POST['user_id'];
	} else {
		$args['user_ids'] = $visible;
		if ( ! empty( $_POST['location_id'] ) ) $args['location_id'] = (int) $_POST['location_id'];
	}
	return $args;
}

// An action item can carry SEVERAL labels, stored comma-separated in `category`. Split into the list.
function site_pulse_action_labels( $cat ): array {
	return array_values( array_filter( array_map( 'trim', explode( ',', (string) $cat ) ), 'strlen' ) );
}

// Projects: each item has at most one (its `project` column). The drop-down's choices are the user's own
// list in user meta, so deleting one never touches the items that already carry it.
function site_pulse_action_project_name( $raw ): string {
	return trim( mb_substr( sanitize_text_field( wp_unslash( (string) $raw ) ), 0, 60 ) );
}
function site_pulse_action_projects( int $user_id ): array {
	$list = get_user_meta( $user_id, '_sp_action_projects', true );
	return is_array( $list ) ? array_values( $list ) : [];
}
function site_pulse_action_project_add( int $user_id, string $name ): void {
	if ( ! $user_id || '' === $name ) return;
	$list = site_pulse_action_projects( $user_id );
	if ( in_array( mb_strtolower( $name ), array_map( 'mb_strtolower', $list ), true ) ) return;
	$list[] = $name;
	natcasesort( $list );
	update_user_meta( $user_id, '_sp_action_projects', wp_slash( array_values( $list ) ) );
}
// The Project filter, shared by the list and both summary endpoints ('' = every project).
function site_pulse_action_project_match( $row ): bool {
	$want = site_pulse_action_project_name( $_POST['project'] ?? '' );
	return '' === $want || mb_strtolower( (string) ( $row['project'] ?? '' ) ) === mb_strtolower( $want );
}

// Add a project to, or delete one from, the user's own drop-down.
add_action( 'wp_ajax_site_pulse_save_action_project', 'site_pulse_ajax_save_action_project' );
function site_pulse_ajax_save_action_project(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me = site_pulse_effective_user_id();
	if ( ! $me || ! site_pulse_user_can( $me, 'view_action_items' ) ) wp_send_json_error( [ 'message' => 'Not allowed.' ] );
	$name = site_pulse_action_project_name( $_POST['name'] ?? '' );
	if ( '' === $name ) wp_send_json_error( [ 'message' => 'Please enter a project name.' ] );

	if ( 'delete' === ( $_POST['op'] ?? '' ) ) {
		$keep = array_filter( site_pulse_action_projects( $me ), fn( $p ) => mb_strtolower( $p ) !== mb_strtolower( $name ) );
		update_user_meta( $me, '_sp_action_projects', wp_slash( array_values( $keep ) ) );
	} else {
		site_pulse_action_project_add( $me, $name );
	}
	wp_send_json_success( [ 'projects' => site_pulse_action_projects( $me ) ] );
}

// Due-date filter for the Action Items panel. 'due' = dated today or later, 'overdue' = the date has
// already passed. An item with NO due date belongs to neither bucket — it only shows under "Any due date".
function site_pulse_action_due_match( $due, string $mode ): bool {
	if ( '' === $mode ) return true;
	$due = substr( trim( (string) $due ), 0, 10 );
	if ( '' === $due || '0000-00-00' === $due ) return false;
	$today = current_time( 'Y-m-d' );
	return ( 'overdue' === $mode ) ? ( $due < $today ) : ( $due >= $today );
}

add_action( 'wp_ajax_site_pulse_get_action_items', 'site_pulse_ajax_get_action_items' );
function site_pulse_ajax_get_action_items(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id = site_pulse_effective_user_id();
	$args    = site_pulse_action_item_scope_args( $user_id );

	// Pull the full in-scope set (all non-pending statuses) once, so the label list reflects EVERY label
	// the user has — open or completed — regardless of the current status/label filter.
	$all = site_pulse_get_action_items( $args );

	// Distinct labels for the filter dropdown — an item can carry several comma-separated labels, so split
	// each row into its individual labels.
	$cat_keys = [];
	foreach ( $all as $r ) { foreach ( site_pulse_action_labels( $r['category'] ) as $c ) $cat_keys[ $c ] = true; }
	$categories = array_keys( $cat_keys );
	natcasesort( $categories );
	$categories = array_values( $categories );

	// Distinct projects in use, for the Project filter.
	$projects_used = array_values( array_unique( array_filter( array_map( fn( $r ) => (string) ( $r['project'] ?? '' ), $all ), 'strlen' ) ) );
	natcasesort( $projects_used );
	$projects_used = array_values( $projects_used );

	// Apply the status + label filters in PHP against that one fetch. The label filter matches if the item
	// CARRIES that label (case-insensitive) among its comma-separated labels.
	$status = ! empty( $_POST['status'] ) ? sanitize_text_field( $_POST['status'] ) : '';
	$cat_l  = strtolower( isset( $_POST['category'] ) ? sanitize_text_field( wp_unslash( $_POST['category'] ) ) : '' );
	$due_f  = isset( $_POST['due'] ) ? sanitize_text_field( wp_unslash( $_POST['due'] ) ) : '';
	if ( ! in_array( $due_f, [ 'due', 'overdue' ], true ) ) $due_f = '';
	$items = array_values( array_filter( $all, function ( $r ) use ( $status, $cat_l, $due_f ) {
		if ( '' !== $status && (string) $r['status'] !== $status ) return false;
		if ( ! site_pulse_action_due_match( $r['due_date'] ?? '', $due_f ) ) return false;
		if ( ! site_pulse_action_project_match( $r ) ) return false;
		if ( '' !== $cat_l && ! in_array( $cat_l, array_map( 'strtolower', site_pulse_action_labels( $r['category'] ) ), true ) ) return false;
		return true;
	} ) );

	$pending = site_pulse_get_action_items( [ 'user_id' => $user_id, 'status' => 'pending' ] );

	// Flag the viewer's OWN items so the UI can hide the owner name and gate "Mark Complete".
	$flag_mine = static function ( array $rows ) use ( $user_id ): array {
		foreach ( $rows as &$r ) $r['mine'] = ( (int) $r['user_id'] === $user_id ) ? 1 : 0;
		return $rows;
	};

	wp_send_json_success( [
		'items'      => $flag_mine( $items ),
		'pending'    => $flag_mine( $pending ),
		'categories' => $categories,
		'projects'      => site_pulse_action_projects( $user_id ),
		'projects_used' => $projects_used,
	] );
}

/**
 * "Summarize" on the Action Items panel. Hands the OPEN items in the current scope — each with the notes
 * that have accumulated on it — to Claude, and returns a short briefing bucketed by the kind of next move
 * each item needs (calls, meetings, blocked on someone, ready to go), not by the labels they carry.
 *
 * Scoped through site_pulse_action_item_scope_args() so the summary always covers exactly what the list
 * beside it is showing. Completed items are deliberately excluded: this answers "what's on my plate".
 */
add_action( 'wp_ajax_site_pulse_summarize_action_items', 'site_pulse_ajax_summarize_action_items' );
function site_pulse_ajax_summarize_action_items(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id = site_pulse_effective_user_id();
	if ( ! $user_id || ! site_pulse_user_can( $user_id, 'view_action_items' ) ) {
		wp_send_json_error( [ 'message' => 'Not allowed.' ] );
	}
	if ( ! site_pulse_get_api_key() ) {
		wp_send_json_error( [ 'message' => 'AI isn’t set up for this site yet — add a Claude API key under Settings.' ] );
	}

	$args           = site_pulse_action_item_scope_args( $user_id );
	$args['status'] = 'open';
	$items          = site_pulse_get_action_items( $args );

	// Respect the label filter too, so summarizing a filtered list summarizes what's on screen.
	$category = isset( $_POST['category'] ) ? sanitize_text_field( wp_unslash( $_POST['category'] ) ) : '';
	if ( '' !== $category ) {
		$cat_l = strtolower( $category );
		$items = array_values( array_filter( $items, fn( $r ) => in_array( $cat_l, array_map( 'strtolower', site_pulse_action_labels( $r['category'] ) ), true ) ) );
	}
	$items = array_values( array_filter( $items, 'site_pulse_action_project_match' ) );
	// …and the due-date filter, for the same reason.
	$due_f = isset( $_POST['due'] ) ? sanitize_text_field( wp_unslash( $_POST['due'] ) ) : '';
	if ( in_array( $due_f, [ 'due', 'overdue' ], true ) ) {
		$items = array_values( array_filter( $items, fn( $r ) => site_pulse_action_due_match( $r['due_date'] ?? '', $due_f ) ) );
	}
	if ( ! $items ) {
		wp_send_json_error( [ 'message' => 'There are no open action items to summarize.' ] );
	}

	// Fingerprint the WHOLE scoped set before trimming — the staleness check compares against everything
	// in scope, so signing only the slice would leave a long list permanently reading as out of date.
	$signature = site_pulse_action_items_signature( $items );

	// Bound the payload: the first 150 items in the list's own order (custom order, then priority, then
	// due date), and the last 6 notes on each. A to-do list this long is already unusual, and the tail
	// adds tokens without changing the brief.
	$items = array_slice( $items, 0, 150 );

	$today   = current_time( 'Y-m-d' );
	$mine    = ! empty( $args['user_id'] ) && (int) $args['user_id'] === $user_id;
	$ids     = [];
	$lines   = [];
	foreach ( $items as $it ) {
		$id    = (int) $it['id'];
		$ids[] = $id;

		$due  = trim( (string) ( $it['due_date'] ?? '' ) );
		$when = $due ? ( $due < $today ? "due {$due} (OVERDUE)" : "due {$due}" ) : 'no due date';

		$line  = "[#{$id}] " . trim( (string) $it['description'] );
		$line .= "\n  priority: " . ( $it['priority'] ?: 'medium' ) . " · " . $when;
		if ( ! empty( $it['category'] ) )      $line .= " · label: " . $it['category'];
		if ( ! empty( $it['project'] ) )       $line .= " · project: " . $it['project'];
		if ( ! empty( $it['location_name'] ) ) $line .= " · " . $it['location_name'];
		// Whose item it is only matters when the scope covers more than the viewer.
		if ( ! $mine && (int) $it['user_id'] !== $user_id && ! empty( $it['user_name'] ) ) {
			$line .= " · assigned to " . $it['user_name'];
		}

		$meta  = ! empty( $it['meta'] ) ? json_decode( (string) $it['meta'], true ) : [];
		$notes = ( is_array( $meta ) && ! empty( $meta['notes'] ) && is_array( $meta['notes'] ) ) ? $meta['notes'] : [];
		// notes[0] is a copy of the original description (seeded when the first note was added) — skip it.
		$notes = array_slice( array_slice( $notes, 1 ), -6 );
		foreach ( $notes as $n ) {
			$n = trim( wp_strip_all_tags( (string) $n ) );
			if ( '' !== $n ) $line .= "\n  note: " . $n;
		}
		$lines[] = $line;
	}

	$prompt  = "Today's date: {$today}.\n";
	$prompt .= $mine
		? "These are YOUR open action items. Write the brief to me in the second person.\n\n"
		: "These are the open action items across the people you oversee. Say whose an item is when it matters.\n\n";
	$prompt .= implode( "\n\n", $lines );

	$debug = null;
	$raw   = site_pulse_call_claude( $prompt, site_pulse_prompt_summarize_action_items(), [ 'max_tokens' => 2000 ], $debug );
	if ( ! $raw ) {
		site_pulse_log( 'ai_error', 'Action item summary failed: ' . (string) $debug );
		wp_send_json_error( [ 'message' => 'The summary couldn’t be generated. Please try again in a moment.' ] );
	}

	$raw = trim( $raw );
	if ( strpos( $raw, '```' ) !== false ) {
		$raw = preg_replace( '/```(?:json)?\s*/', '', $raw );
		$raw = trim( preg_replace( '/```\s*$/', '', $raw ) );
	}
	$parsed = json_decode( $raw, true );
	if ( ! is_array( $parsed ) || empty( $parsed['groups'] ) || ! is_array( $parsed['groups'] ) ) {
		wp_send_json_error( [ 'message' => 'The summary came back in an unexpected format. Please try again.' ] );
	}

	// Rebuild the structure ourselves rather than passing the model's output through — text is stripped to
	// plain, and every id is checked against the items we actually sent so a hallucinated one can't link
	// to someone else's action item.
	$valid  = array_flip( $ids );
	$groups = [];
	foreach ( $parsed['groups'] as $g ) {
		if ( ! is_array( $g ) || empty( $g['items'] ) || ! is_array( $g['items'] ) ) continue;
		$rows = [];
		foreach ( $g['items'] as $row ) {
			$text = trim( wp_strip_all_tags( (string) ( $row['text'] ?? '' ) ) );
			if ( '' === $text ) continue;
			$row_ids = [];
			foreach ( (array) ( $row['ids'] ?? [] ) as $rid ) {
				$rid = (int) $rid;
				if ( isset( $valid[ $rid ] ) ) $row_ids[] = $rid;
			}
			$rows[] = [ 'text' => $text, 'ids' => array_values( array_unique( $row_ids ) ) ];
		}
		if ( ! $rows ) continue;
		$title = trim( wp_strip_all_tags( (string) ( $g['title'] ?? '' ) ) );
		$groups[] = [ 'title' => ( '' !== $title ? $title : 'Other' ), 'items' => $rows ];
	}
	if ( ! $groups ) {
		wp_send_json_error( [ 'message' => 'The summary came back empty. Please try again.' ] );
	}

	// Keep the brief so closing it doesn't throw it away: it stays readable (and re-openable) until the
	// next Summarize replaces it. One slot per person — this is "my latest summary", not a history.
	$payload = [
		'overview'     => trim( wp_strip_all_tags( (string) ( $parsed['overview'] ?? '' ) ) ),
		'groups'       => $groups,
		'count'        => count( $items ),
		'scope'        => $mine ? 'mine' : 'team',
		'signature'    => $signature,
		'generated_at' => current_time( 'mysql' ),
		// Unix epoch alongside it: current_time('mysql') is the SITE's local clock, and the browser reading
		// it may be in another timezone (it parses a bare timestamp as its own local time — which is how a
		// brief written seconds ago showed as "1h ago"). Epoch is absolute, so the age comes out right.
		'generated_ts' => time(),
	];
	// wp_slash first: update_user_meta() runs the value through wp_unslash(), which would eat the
	// backslashes in the encoded JSON — turning "—" into a literal "u2014" and, worse, breaking any
	// escaped quote badly enough that the whole saved summary would fail to decode on the way back.
	update_user_meta( $user_id, '_sp_action_summary', wp_slash( wp_json_encode( $payload ) ) );

	$payload['stale'] = false; // just written from these exact items
	wp_send_json_success( $payload );
}

// Fingerprint of a set of action items — id + last-updated each. Adding, completing, editing or noting an
// item all move it, which is how a saved summary knows to say "your list has changed since this".
function site_pulse_action_items_signature( array $items ): string {
	$parts = [];
	foreach ( $items as $it ) $parts[] = (int) $it['id'] . ':' . (string) ( $it['updated_at'] ?? '' );
	sort( $parts );
	return md5( implode( '|', $parts ) );
}

// The saved summary, if there is one, plus whether the list has moved since it was written. Cheap — no
// AI call — so opening the panel's Summarize button can show the last brief instantly.
add_action( 'wp_ajax_site_pulse_get_action_summary', 'site_pulse_ajax_get_action_summary' );
function site_pulse_ajax_get_action_summary(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id = site_pulse_effective_user_id();
	if ( ! $user_id || ! site_pulse_user_can( $user_id, 'view_action_items' ) ) {
		wp_send_json_error( [ 'message' => 'Not allowed.' ] );
	}

	$saved = get_user_meta( $user_id, '_sp_action_summary', true );
	$saved = $saved ? json_decode( (string) $saved, true ) : null;
	// No saved copy, or one written before the wp_slash fix — those were stored with their JSON escapes
	// stripped, so an em dash reads as a literal "u2014". Treat them as absent and let a fresh one be
	// generated rather than show mangled text. (generated_ts only exists on correctly-saved payloads.)
	if ( ! is_array( $saved ) || empty( $saved['groups'] ) || empty( $saved['generated_ts'] ) ) {
		wp_send_json_success( [ 'summary' => null ] );
	}

	// Compare against the items in scope RIGHT NOW, so a brief written before three things were ticked
	// off announces itself as out of date instead of quietly misleading.
	$args           = site_pulse_action_item_scope_args( $user_id );
	$args['status'] = 'open';
	$items          = site_pulse_get_action_items( $args );
	$category = isset( $_POST['category'] ) ? sanitize_text_field( wp_unslash( $_POST['category'] ) ) : '';
	if ( '' !== $category ) {
		$cat_l = strtolower( $category );
		$items = array_values( array_filter( $items, fn( $r ) => in_array( $cat_l, array_map( 'strtolower', site_pulse_action_labels( $r['category'] ) ), true ) ) );
	}
	$items = array_values( array_filter( $items, 'site_pulse_action_project_match' ) );
	// …and the due-date filter, for the same reason.
	$due_f = isset( $_POST['due'] ) ? sanitize_text_field( wp_unslash( $_POST['due'] ) ) : '';
	if ( in_array( $due_f, [ 'due', 'overdue' ], true ) ) {
		$items = array_values( array_filter( $items, fn( $r ) => site_pulse_action_due_match( $r['due_date'] ?? '', $due_f ) ) );
	}

	$saved['stale']     = ( (string) ( $saved['signature'] ?? '' ) !== site_pulse_action_items_signature( $items ) );
	$saved['open_now']  = count( $items );

	wp_send_json_success( [ 'summary' => $saved ] );
}

add_action( 'wp_ajax_site_pulse_resolve_action_item', 'site_pulse_ajax_resolve_action_item' );
function site_pulse_ajax_resolve_action_item(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	$note    = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );

	if ( ! $item_id ) {
		wp_send_json_error( [ 'message' => 'Invalid item.' ] );
	}

	if ( empty( $note ) ) {
		wp_send_json_error( [ 'message' => 'Please describe what you did to resolve this item.' ] );
	}

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('action_items') . " WHERE id = %d", $item_id
	), ARRAY_A );

	if ( ! $item ) {
		wp_send_json_error( [ 'message' => 'Item not found.' ] );
	}

	$now     = current_time( 'mysql' );
	$user    = get_userdata( $user_id );
	$profile = site_pulse_get_user_profile( (int) $item['user_id'] );

	// Ask Claude to evaluate the resolution
	$ai_verdict = site_pulse_evaluate_resolution( $item, $note );

	if ( $ai_verdict && $ai_verdict['resolved'] === false ) {
		// Not truly resolved — save the attempt and create follow-up
		$wpdb->update( site_pulse_table('action_items'), [
			'resolution_note' => $note,
			'status'          => 'resolved',
			'resolved_at'     => $now,
			'resolved_by'     => $user_id,
			'updated_at'      => $now,
		], [ 'id' => $item_id ] );

		$follow_up = sanitize_text_field( $ai_verdict['follow_up'] ?? $item['description'] );

		// Build history chain — carry forward any previous history
		$prev_history = ! empty( $item['meta'] ) ? json_decode( $item['meta'], true ) : [];
		if ( ! is_array( $prev_history ) ) $prev_history = [];
		$history = $prev_history;
		$history[] = [
			'original'    => $item['description'],
			'response'    => $note,
			'ai_reason'   => $ai_verdict['reason'] ?? '',
			'date'        => $now,
		];

		$wpdb->insert( site_pulse_table('action_items'), [
			'report_id'     => (int) $item['report_id'],
			'user_id'       => (int) $item['user_id'],
			'location_id'   => (int) $item['location_id'],
			'category'      => $item['category'],
			'project'       => (string) ( $item['project'] ?? '' ),
			'description'   => $follow_up,
            'group_id'      => preg_match('/^seo[a-f0-9]{21}[0-9]{8}$/D',(string)($item['group_id']??''))?$item['group_id']:null,
			'priority'      => $item['priority'],
			'status'        => 'open',
			'due_date'      => site_pulse_action_due_for_priority( (string) $item['priority'] ),
			'meta'          => wp_json_encode( $history ),
			'display_order' => 0,
			'created_at'    => $now,
			'updated_at'    => $now,
		] );

		$msg = sprintf( 'Action item needs follow-up: %s', $follow_up );
		site_pulse_dispatch_notification( 'action_followup', (int) $item['user_id'], $msg, $item_id, 'action_item' );

		site_pulse_log( 'action_item_followup', $msg, [ 'item_id' => $item_id, 'ai_reason' => $ai_verdict['reason'] ?? '' ] );

		wp_send_json_success( [
			'resolved'  => false,
			'message'   => 'This doesn\'t fully resolve the issue. A follow-up item has been created.',
			'follow_up' => $follow_up,
			'reason'    => $ai_verdict['reason'] ?? '',
		] );
		return;
	}

	// Truly resolved
	$wpdb->update( site_pulse_table('action_items'), [
		'status'          => 'resolved',
		'resolved_at'     => $now,
		'resolved_by'     => $user_id,
		'resolution_note' => $note,
		'updated_at'      => $now,
	], [ 'id' => $item_id ] );

	$msg = sprintf( '%s resolved action item: %s', $user ? $user->display_name : 'Unknown', $item['description'] );

	site_pulse_log( 'action_item_resolved', $msg, [ 'item_id' => $item_id ] );

	site_pulse_dispatch_notification( 'action_resolved', (int) $item['user_id'], $msg, $item_id, 'action_item' );

	wp_send_json_success( [ 'resolved' => true, 'message' => 'Item resolved.' ] );
}

function site_pulse_evaluate_resolution( array $item, string $note ): ?array {
	$system = site_pulse_prompt_evaluate_resolution();

	$prompt = '';

	// Include history for context
	$history = ! empty( $item['meta'] ) ? json_decode( $item['meta'], true ) : [];
	if ( is_array( $history ) && ! empty( $history ) ) {
		$prompt .= "Previous History:\n";
		foreach ( $history as $i => $h ) {
			$prompt .= "--- Attempt " . ( $i + 1 ) . " ---\n";
			$prompt .= "Original Item: {$h['original']}\n";
			$prompt .= "Manager's Response: {$h['response']}\n";
			if ( ! empty( $h['ai_reason'] ) ) {
				$prompt .= "Why it wasn't resolved: {$h['ai_reason']}\n";
			}
			$prompt .= "\n";
		}
	}

	$prompt .= "Current Action Item: {$item['description']}\n";
	$prompt .= "Category: {$item['category']}\n\n";
	$prompt .= "Manager's Resolution: {$note}";

	$result = site_pulse_call_claude( $prompt, $system );
	if ( ! $result ) return null;

	$result = trim( $result );
	if ( strpos( $result, '```' ) !== false ) {
		$result = preg_replace( '/```(?:json)?\s*/', '', $result );
		$result = preg_replace( '/```\s*$/', '', $result );
	}

	$data = json_decode( $result, true );
	if ( ! is_array( $data ) || ! isset( $data['resolved'] ) ) {
		site_pulse_log( 'ai_error', 'Failed to parse resolution evaluation', [ 'raw' => $result ] );
		return null;
	}

	return $data;
}

// Shared: can $me touch this action item? (their own, or one belonging to someone they can see).
function sp_action_item_editable_by( array $item, int $me ): bool {
	if ( (int) $item['user_id'] === $me ) return true;
	return in_array( (int) $item['user_id'], site_pulse_visible_action_item_user_ids( $me ), true );
}

// Notes are stored as "M/D — text" (no year). The date is read as its most recent occurrence on or
// before today, so a 12/30 note read in January belongs to last December. Returns Y-m-d or ''.
function sp_action_note_date( string $note ): string {
	if ( ! preg_match( '#^(\d{1,2})/(\d{1,2}) — #u', $note, $m ) ) return '';
	$today = current_time( 'Y-m-d' );
	$y     = (int) substr( $today, 0, 4 );
	if ( ! checkdate( (int) $m[1], (int) $m[2], $y ) && ! checkdate( (int) $m[1], (int) $m[2], $y - 1 ) ) return '';
	$d = sprintf( '%04d-%02d-%02d', $y, (int) $m[1], (int) $m[2] );
	return $d > $today ? sprintf( '%04d-%02d-%02d', $y - 1, (int) $m[1], (int) $m[2] ) : $d;
}

// Keep notes in date order (oldest first) so a back-dated note lands where it belongs. notes[0] is the
// seeded original item and stays first; a note without a date keeps the date of the note before it.
function sp_action_notes_sort( array $notes ): array {
	if ( count( $notes ) < 3 ) return $notes;
	$head = array_shift( $notes );
	$keyed = [];
	$last  = '';
	foreach ( array_values( $notes ) as $i => $n ) {
		$d = sp_action_note_date( (string) $n );
		if ( '' === $d ) $d = $last; else $last = $d;
		$keyed[] = [ $d, $i, $n ];
	}
	usort( $keyed, fn( $a, $b ) => [ $a[0], $a[1] ] <=> [ $b[0], $b[1] ] );
	return array_merge( [ $head ], array_column( $keyed, 2 ) );
}

// A note date from the browser: a real Y-m-d, not in the future. '' = today.
function sp_action_note_input_date( string $raw ): ?string {
	$today = current_time( 'Y-m-d' );
	if ( '' === $raw ) return $today;
	if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) return null;
	if ( $raw > $today ) return null;
	if ( $raw < gmdate( 'Y-m-d', strtotime( $today . ' -364 days' ) ) ) return null; // M/D can't tell years apart
	return $raw;
}

// Add Note: append a note, keep a running notes list (seeded with the original item), and let the AI
// rewrite the item description to reflect the latest state. The item STAYS open.
add_action( 'wp_ajax_site_pulse_add_action_note', 'site_pulse_ajax_add_action_note' );
function site_pulse_ajax_add_action_note(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	$note    = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );
	if ( ! $item_id )       wp_send_json_error( [ 'message' => 'Invalid item.' ] );
	if ( $note === '' )     wp_send_json_error( [ 'message' => 'Please enter a note.' ] );
	$note_date = sp_action_note_input_date( sanitize_text_field( wp_unslash( $_POST['note_date'] ?? '' ) ) );
	if ( null === $note_date ) wp_send_json_error( [ 'message' => 'Pick a date within the past year, not in the future.' ] );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item )                              wp_send_json_error( [ 'message' => 'Item not found.' ] );
	if ( ! sp_action_item_editable_by( $item, $me ) ) wp_send_json_error( [ 'message' => 'Not allowed.' ] );

	$meta  = $item['meta'] ? json_decode( $item['meta'], true ) : [];
	if ( ! is_array( $meta ) ) $meta = [];
	$notes = ( isset( $meta['notes'] ) && is_array( $meta['notes'] ) ) ? $meta['notes'] : [];
	if ( ! $notes ) $notes[] = (string) $item['description']; // seed list with the original item
	// Stamp with a short M/D date — today, or the back-dated day the person picked — then re-sort so a
	// late entry sits in date order.
	$stamped = gmdate( 'n/j', strtotime( $note_date ) ) . ' — ' . $note;
	$notes[] = $stamped;
	$notes   = sp_action_notes_sort( $notes );
	$meta['notes'] = $notes;
	// Who wrote each note, keyed by the note's text (the notes stay plain strings for everything that
	// reads them; this map rides alongside). Notes from before it existed simply have no author.
	if ( ! isset( $meta['note_authors'] ) || ! is_array( $meta['note_authors'] ) ) $meta['note_authors'] = [];
	$meta['note_authors'][ $stamped ] = $me;

	// Rewrite the item from the original + all notes, and let the AI extend the due date when the
	// notes imply a new timeframe (falls back to the existing text/date if AI is off or unparseable).
	$new_desc = $item['description'];
	$new_due  = $item['due_date'];
	if ( site_pulse_get_api_key() ) {
		$today   = current_time( 'Y-m-d' );
		$prompt  = "Today's date: {$today}.\nCurrent due date: " . ( $item['due_date'] ?: 'none' ) . ".\n\n";
		$prompt .= "Action item: " . $notes[0] . "\n\nNotes added since (oldest first):\n";
		foreach ( array_slice( $notes, 1 ) as $n ) $prompt .= "- " . $n . "\n";
		$prompt .= "\nRewrite the action item to reflect the latest state, and set a new due date only if the notes imply one.";
		$ai = site_pulse_call_claude( $prompt, site_pulse_prompt_rewrite_action_item() );
		if ( $ai ) {
			$ai = trim( $ai );
			if ( strpos( $ai, '```' ) !== false ) {
				$ai = preg_replace( '/```(?:json)?\s*/', '', $ai );
				$ai = trim( preg_replace( '/```\s*$/', '', $ai ) );
			}
			$parsed = json_decode( $ai, true );
			if ( is_array( $parsed ) && ! empty( $parsed['item'] ) ) {
				$new_desc = trim( wp_strip_all_tags( (string) $parsed['item'] ) );
				$d = trim( (string) ( $parsed['due_date'] ?? '' ) );
				// Accept only a real future-or-today date; never pull it earlier than now.
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) && $d >= $today ) $new_due = $d;
			} else {
				// Older/plain-text response — treat the whole thing as the rewritten item.
				$plain = trim( wp_strip_all_tags( $ai ), " \t\n\r\0\x0B\"'" );
				if ( $plain !== '' ) $new_desc = $plain;
			}
			if ( $new_desc === '' ) $new_desc = $item['description'];
		}
	}

	$fields = [
		'description' => sanitize_text_field( $new_desc ),
		'due_date'    => $new_due,
		'meta'        => wp_json_encode( $meta ),
		'updated_at'  => current_time( 'mysql' ),
	];
	$wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'id' => $item_id ] );

	// Joint item (assigned to several people): keep EVERY copy in the shared group in sync — the
	// rewritten description, due date, and notes — so adding details shows for all parties, not just
	// the person who added them (mirrors how completing a grouped item closes everyone's copy).
	$group = (string) ( $item['group_id'] ?? '' );
	if ( '' !== $group ) {
		$wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'group_id' => $group ] );
	}

	wp_send_json_success( [ 'due_date' => $new_due ] );
}

// Change the date on an existing note. The note is identified by its index AND its current text, so a
// list that changed underneath the browser can't rewrite the wrong note. Synced across grouped copies.
add_action( 'wp_ajax_site_pulse_set_action_note_date', 'site_pulse_ajax_set_action_note_date' );
function site_pulse_ajax_set_action_note_date(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	$index   = (int) ( $_POST['index'] ?? -1 );
	$text    = (string) wp_unslash( $_POST['note'] ?? '' );
	$date    = sp_action_note_input_date( sanitize_text_field( wp_unslash( $_POST['note_date'] ?? '' ) ) );
	if ( ! $item_id || $index < 1 ) wp_send_json_error( [ 'message' => 'Invalid note.' ] );
	if ( null === $date )           wp_send_json_error( [ 'message' => 'Pick a date within the past year, not in the future.' ] );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item )                                   wp_send_json_error( [ 'message' => 'Item not found.' ] );
	if ( ! sp_action_item_editable_by( $item, $me ) ) wp_send_json_error( [ 'message' => 'Not allowed.' ] );

	$meta  = $item['meta'] ? json_decode( $item['meta'], true ) : [];
	$notes = ( is_array( $meta ) && isset( $meta['notes'] ) && is_array( $meta['notes'] ) ) ? $meta['notes'] : [];
	if ( ! isset( $notes[ $index ] ) || (string) $notes[ $index ] !== $text ) {
		wp_send_json_error( [ 'message' => 'That note changed since the page loaded — refresh and try again.' ] );
	}
	$body = preg_replace( '#^\d{1,2}/\d{1,2} — #u', '', $text );
	$notes[ $index ] = gmdate( 'n/j', strtotime( $date ) ) . ' — ' . $body;
	$meta['notes']   = sp_action_notes_sort( $notes );
	// The note's text changed (new date), so its author entry moves with it.
	if ( isset( $meta['note_authors'][ $text ] ) ) {
		$meta['note_authors'][ $notes[ $index ] ] = $meta['note_authors'][ $text ];
		if ( $notes[ $index ] !== $text ) unset( $meta['note_authors'][ $text ] );
	}

	$fields = [ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql' ) ];
	$group  = (string) ( $item['group_id'] ?? '' );
	if ( '' !== $group ) $wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'group_id' => $group ] );
	else                 $wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'id' => $item_id ] );
	wp_send_json_success();
}

// Attach a photo to an action item. Stored in the item's meta.attachments[] (JSON — no schema change)
// and synced across every grouped copy, like notes. Anyone who can edit the item may attach.
add_action( 'wp_ajax_site_pulse_action_item_upload', 'site_pulse_ajax_action_item_upload' );
function site_pulse_ajax_action_item_upload(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	if ( ! $me || ! $item_id ) wp_send_json_error( [ 'message' => 'Invalid item.' ] );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item ) wp_send_json_error( [ 'message' => 'Item not found.' ] );
	if ( ! sp_action_item_editable_by( $item, $me ) ) wp_send_json_error( [ 'message' => 'Not allowed.' ] );
	if ( empty( $_FILES['file'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ?? '' ) ) wp_send_json_error( [ 'message' => 'No file received.' ] );

	$file = $_FILES['file'];
	if ( (int) $file['size'] > 15 * 1024 * 1024 ) wp_send_json_error( [ 'message' => 'Image is too large (max 15 MB).' ] );

	$name    = (string) $file['name'];
	$ext     = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
	$allowed = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif' ];
	if ( ! in_array( $ext, $allowed, true ) ) wp_send_json_error( [ 'message' => 'Please choose an image.' ] );
	$check = wp_check_filetype_and_ext( $file['tmp_name'], $name );
	if ( empty( $check['ext'] ) || empty( $check['type'] ) || strpos( (string) $check['type'], 'image/' ) !== 0 ) {
		wp_send_json_error( [ 'message' => 'That file isn’t an image.' ] );
	}

	$subdir = 'site-pulse-action';
	$redir  = function ( $dirs ) use ( $subdir ) {
		$dirs['subdir'] = '/' . $subdir . $dirs['subdir'];
		$dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];
		return $dirs;
	};
	add_filter( 'upload_dir', $redir );
	$file['name'] = 'spai-' . wp_generate_password( 16, false, false ) . '.' . $check['ext'];
	$moved = wp_handle_upload( $file, [ 'test_form' => false ] );
	remove_filter( 'upload_dir', $redir );
	if ( empty( $moved['url'] ) || ! empty( $moved['error'] ) ) wp_send_json_error( [ 'message' => $moved['error'] ?? 'Upload failed.' ] );

	$att = [ 'url' => esc_url_raw( $moved['url'] ), 'name' => sanitize_text_field( $name ), 'mime' => sanitize_text_field( $moved['type'] ) ];

	$meta = $item['meta'] ? json_decode( $item['meta'], true ) : [];
	if ( ! is_array( $meta ) ) $meta = [];
	$atts   = ( isset( $meta['attachments'] ) && is_array( $meta['attachments'] ) ) ? $meta['attachments'] : [];
	$atts[] = $att;
	$meta['attachments'] = $atts;

	$fields = [ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql' ) ];
	$wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'id' => $item_id ] );
	$group = (string) ( $item['group_id'] ?? '' );
	if ( '' !== $group ) $wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'group_id' => $group ] );

	wp_send_json_success( [ 'attachment' => $att ] );
}

// Remove a photo from an action item (matched by URL). Editable-by gated; synced across grouped copies.
add_action( 'wp_ajax_site_pulse_action_item_remove_attachment', 'site_pulse_ajax_action_item_remove_attachment' );
function site_pulse_ajax_action_item_remove_attachment(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	$url     = esc_url_raw( (string) ( $_POST['url'] ?? '' ) );
	if ( ! $me || ! $item_id || '' === $url ) wp_send_json_error( [ 'message' => 'Invalid request.' ] );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item ) wp_send_json_error( [ 'message' => 'Item not found.' ] );
	if ( ! sp_action_item_editable_by( $item, $me ) ) wp_send_json_error( [ 'message' => 'Not allowed.' ] );

	$meta = $item['meta'] ? json_decode( $item['meta'], true ) : [];
	if ( ! is_array( $meta ) ) $meta = [];
	$atts = ( isset( $meta['attachments'] ) && is_array( $meta['attachments'] ) ) ? $meta['attachments'] : [];
	$meta['attachments'] = array_values( array_filter( $atts, function ( $a ) use ( $url ) {
		return ( (string) ( $a['url'] ?? '' ) ) !== $url;
	} ) );

	$fields = [ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql' ) ];
	$wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'id' => $item_id ] );
	$group = (string) ( $item['group_id'] ?? '' );
	if ( '' !== $group ) $wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'group_id' => $group ] );

	wp_send_json_success( [] );
}

// Change an action item's due date (clickable due date on open & pending items — extend/move time).
add_action( 'wp_ajax_site_pulse_set_action_due_date', 'site_pulse_ajax_set_action_due_date' );
function site_pulse_ajax_set_action_due_date(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	$due     = trim( (string) ( $_POST['due_date'] ?? '' ) );
	if ( ! $item_id ) wp_send_json_error( [ 'message' => 'Invalid item.' ] );
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) ) wp_send_json_error( [ 'message' => 'Invalid date.' ] );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item )                              wp_send_json_error( [ 'message' => 'Item not found.' ] );
	if ( ! sp_action_item_editable_by( $item, $me ) ) wp_send_json_error( [ 'message' => 'Not allowed.' ] );

	$now = current_time( 'mysql' );
	$wpdb->update( site_pulse_table( 'action_items' ), [ 'due_date' => $due, 'updated_at' => $now ], [ 'id' => $item_id ] );

	// Joint item: move the due date on every copy in the shared group, so it stays in sync.
	$group = (string) ( $item['group_id'] ?? '' );
	if ( '' !== $group ) {
		$wpdb->update( site_pulse_table( 'action_items' ), [ 'due_date' => $due, 'updated_at' => $now ], [ 'group_id' => $group ] );
	}
	wp_send_json_success( [ 'due_date' => $due ] );
}

// Item Complete: mark done (moves it to the completed/archived view). Urgent items fire the
// configured notification.
add_action( 'wp_ajax_site_pulse_complete_action_item', 'site_pulse_ajax_complete_action_item' );
function site_pulse_ajax_complete_action_item(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	if ( ! $item_id ) wp_send_json_error( [ 'message' => 'Invalid item.' ] );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item ) wp_send_json_error( [ 'message' => 'Item not found.' ] );
	// Only the owner can complete an item — someone else can add details but not close it.
	if ( (int) $item['user_id'] !== $me ) wp_send_json_error( [ 'message' => 'Only the owner can mark this complete.' ] );

	$now = current_time( 'mysql' );
	$wpdb->update( site_pulse_table( 'action_items' ), [
		'status'      => 'resolved',
		'resolved_at' => $now,
		'resolved_by' => $me,
		'updated_at'  => $now,
	], [ 'id' => $item_id ] );

	// If this item was assigned to several people (a shared group), completing it closes EVERYONE's copy —
	// so it drops off all involved parties' pending lists, not just the person who clicked complete.
	$group = (string) ( $item['group_id'] ?? '' );
	if ( '' !== $group ) {
		$wpdb->query( $wpdb->prepare(
			"UPDATE " . site_pulse_table( 'action_items' ) . "
			 SET status = 'resolved', resolved_at = %s, resolved_by = %d, updated_at = %s
			 WHERE group_id = %s AND status != 'resolved'",
			$now, $me, $now, $group
		) );
	}

	if ( ( $item['priority'] ?? '' ) === 'high' ) {
		$user = get_userdata( $me );
		$msg  = sprintf( '%s completed an urgent action item: %s', $user ? $user->display_name : 'Someone', $item['description'] );
		site_pulse_dispatch_notification( 'action_resolved', (int) $item['user_id'], $msg, $item_id, 'action_item' );
	}

	// Tell everyone INVOLVED it's done — every person who held a copy (a shared group) PLUS the item's
	// creator — except whoever just completed it. So on a 2+ person item everyone gets the "completed"
	// ping no matter who closes it; on a solo item it's just the creator (when they didn't close it).
	$recipients = [];
	if ( '' !== $group ) {
		$recipients = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT user_id FROM " . site_pulse_table( 'action_items' ) . " WHERE group_id = %s",
			$group
		) ) );
	} else {
		$recipients[] = (int) $item['user_id'];
	}
	$creator = (int) ( $item['created_by'] ?? 0 );
	if ( $creator ) $recipients[] = $creator;
	$recipients = array_values( array_unique( array_filter( $recipients, fn( $u ) => $u && $u !== $me ) ) );

	if ( $recipients ) {
		$who = site_pulse_display_name( $me );
		$msg = sprintf( '%s completed an action item: %s', $who, $item['description'] );
		foreach ( $recipients as $uid ) {
			site_pulse_deliver( $uid, 'action_item', $msg, $item_id, 'action_item' );
		}
	}

	site_pulse_log( 'action_item_completed', 'Action item completed', [ 'item_id' => $item_id ] );
	wp_send_json_success();
}

// Edit an item's original text + label — owner only.
add_action( 'wp_ajax_site_pulse_update_action_item', 'site_pulse_ajax_update_action_item' );
function site_pulse_ajax_update_action_item(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	$desc    = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );
	$cat     = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
	$prio    = in_array( $_POST['priority'] ?? '', [ 'high', 'medium', 'low' ], true ) ? $_POST['priority'] : 'medium';
	$due     = trim( (string) ( $_POST['due_date'] ?? '' ) );
	if ( '' === $cat ) $cat = 'To-Do';
	$cat = mb_substr( $cat, 0, 50 );
	$project = site_pulse_action_project_name( $_POST['project'] ?? '' );
	if ( ! $item_id )      wp_send_json_error( [ 'message' => 'Invalid item.' ] );
	if ( '' === $desc )    wp_send_json_error( [ 'message' => 'Please enter the to-do.' ] );
	if ( $due === '' || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) ) $due = site_pulse_action_due_for_priority( $prio );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item ) wp_send_json_error( [ 'message' => 'Item not found.' ] );
	if ( (int) $item['user_id'] !== $me ) wp_send_json_error( [ 'message' => 'Only the owner can edit this item.' ] );

	// A brand-new project joins my drop-down. One the item already had doesn't: I may have deleted it from
	// my list, or it may have come with a shared item.
	if ( strcasecmp( $project, (string) ( $item['project'] ?? '' ) ) !== 0 ) site_pulse_action_project_add( $me, $project );

	$now    = current_time( 'mysql' );
	$fields = [
		'description' => $desc,
		'category'    => $cat,
		'project'     => $project,
		'priority'    => $prio,
		'due_date'    => $due,
		'updated_at'  => $now,
	];
	$wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'id' => $item_id ] );

	// Grouped (multi-assignee) item: keep every copy in sync, mirroring the due-date changer and Add Details.
	$group = (string) ( $item['group_id'] ?? '' );
	if ( '' !== $group ) {
		$wpdb->update( site_pulse_table( 'action_items' ), $fields, [ 'group_id' => $group ] );
	}

	// Additional assignees (besides me) — mirrors the Add form's "Also assign to". Validate against the
	// same contact set the New Message picker uses, then give each a linked copy. This only ADDS people:
	// anyone already in the group is skipped (never duplicated); nobody is removed here.
	$extra = json_decode( (string) wp_unslash( $_POST['assignees'] ?? '[]' ), true );
	$extra = is_array( $extra ) ? array_values( array_unique( array_map( 'intval', $extra ) ) ) : [];
	if ( $extra && function_exists( 'sp_msg_contacts' ) ) {
		$allowed = array_map( 'intval', array_column( sp_msg_contacts( $me ), 'id' ) );
		$extra   = array_values( array_intersect( $extra, $allowed ) );
	}
	$extra = array_values( array_filter( $extra, fn( $u ) => $u !== $me ) );

	if ( $extra ) {
		// Standalone item gaining its first co-assignee → start a shared group and link my copy into it.
		if ( '' === $group ) {
			$group = wp_generate_password( 20, false );
			$wpdb->update( site_pulse_table( 'action_items' ), [ 'group_id' => $group ], [ 'id' => $item_id ] );
		}
		$existing = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT user_id FROM " . site_pulse_table( 'action_items' ) . " WHERE group_id = %s", $group
		) ) );

		$me_user = get_userdata( $me );
		$me_name = $me_user ? $me_user->display_name : 'Someone';
		foreach ( $extra as $uid ) {
			if ( in_array( $uid, $existing, true ) ) continue; // already on this item
			$prof = site_pulse_get_user_profile( $uid );
			$loc  = $prof ? (int) $prof['location_id'] : 0;
			$wpdb->insert( site_pulse_table( 'action_items' ), [
				'report_id'   => (int) $item['report_id'],
				'user_id'     => $uid,
				'created_by'  => $me,
				'location_id' => $loc,
				'category'    => $cat,
				'project'     => $project,
				'description' => $desc,
				'priority'    => $prio,
				'status'      => 'open',
				'due_date'    => $due,
				'group_id'    => $group,
				'created_at'  => $now,
				'updated_at'  => $now,
			] );
			$new_id = (int) $wpdb->insert_id;
			site_pulse_deliver( $uid, 'action_pending', sprintf( '%s added an action item for you: %s', $me_name, $desc ), $new_id, 'action_item' );
		}
	}

	site_pulse_log( 'action_item_edited', 'Action item edited', [ 'item_id' => $item_id ] );
	wp_send_json_success();
}

// Delete an action item outright — for when it was a mistake and should vanish entirely (unlike
// "Mark Complete", which files it under Completed). Owner-only, matching who may edit it. A grouped
// (multi-assignee) item is removed for everyone, the same way completing/reopening a group syncs all copies.
add_action( 'wp_ajax_site_pulse_delete_action_item', 'site_pulse_ajax_delete_action_item' );
function site_pulse_ajax_delete_action_item(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	if ( ! $item_id ) wp_send_json_error( [ 'message' => 'Invalid item.' ] );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item ) wp_send_json_error( [ 'message' => 'Item not found.' ] );
	if ( (int) $item['user_id'] !== $me ) wp_send_json_error( [ 'message' => 'Only the owner can delete this item.' ] );

	$group = (string) ( $item['group_id'] ?? '' );
	$scope = ( (string) ( $_POST['scope'] ?? '' ) === 'me' ) ? 'me' : 'all';

	if ( '' !== $group && 'me' === $scope ) {
		// Shared item, "just remove me": drop only my copy; everyone else keeps theirs. If that leaves a
		// single copy, unshare it (clear the group_id) so it stops rendering as a shared item.
		$wpdb->delete( site_pulse_table( 'action_items' ), [ 'id' => $item_id ] );
		$remaining = (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM " . site_pulse_table( 'action_items' ) . " WHERE group_id = %s", $group
		) );
		if ( count( $remaining ) === 1 && !preg_match('/^seo[a-f0-9]{21}[0-9]{8}$/D',$group) ) {
			$wpdb->update( site_pulse_table( 'action_items' ), [ 'group_id' => null ], [ 'group_id' => $group ] );
		}
	} elseif ( '' !== $group ) {
		// "Delete for everyone" — remove the whole shared group.
		$wpdb->delete( site_pulse_table( 'action_items' ), [ 'group_id' => $group ] );
	} else {
		$wpdb->delete( site_pulse_table( 'action_items' ), [ 'id' => $item_id ] );
	}

	site_pulse_log( 'action_item_deleted', 'Action item deleted', [ 'item_id' => $item_id, 'group_id' => $group, 'scope' => $scope ] );
	wp_send_json_success();
}

// Reopen a completed item (undo an accidental "Mark Complete") — owner only. Clears the resolution and
// puts it back on the open list; reopens the whole shared group if it was a group item.
add_action( 'wp_ajax_site_pulse_reopen_action_item', 'site_pulse_ajax_reopen_action_item' );
function site_pulse_ajax_reopen_action_item(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me      = site_pulse_effective_user_id();
	$item_id = (int) ( $_POST['item_id'] ?? 0 );
	if ( ! $item_id ) wp_send_json_error( [ 'message' => 'Invalid item.' ] );

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table( 'action_items' ) . " WHERE id = %d", $item_id ), ARRAY_A );
	if ( ! $item ) wp_send_json_error( [ 'message' => 'Item not found.' ] );
	if ( (int) $item['user_id'] !== $me ) wp_send_json_error( [ 'message' => 'Only the owner can reopen this item.' ] );

	$now = current_time( 'mysql' );
	$wpdb->update( site_pulse_table( 'action_items' ), [
		'status'          => 'open',
		'resolved_at'     => null,
		'resolved_by'     => null,
		'resolution_note' => null,
		'updated_at'      => $now,
	], [ 'id' => $item_id ] );

	$group = (string) ( $item['group_id'] ?? '' );
	if ( '' !== $group ) {
		$wpdb->query( $wpdb->prepare(
			"UPDATE " . site_pulse_table( 'action_items' ) . "
			 SET status = 'open', resolved_at = NULL, resolved_by = NULL, resolution_note = NULL, updated_at = %s
			 WHERE group_id = %s AND status = 'resolved'",
			$now, $group
		) );
	}

	site_pulse_log( 'action_item_reopened', 'Action item reopened', [ 'item_id' => $item_id ] );
	wp_send_json_success();
}

add_action( 'wp_ajax_site_pulse_review_action_item', 'site_pulse_ajax_review_action_item' );
function site_pulse_ajax_review_action_item(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id  = site_pulse_effective_user_id();
	$item_id  = (int) ( $_POST['item_id'] ?? 0 );
	$decision = sanitize_text_field( $_POST['decision'] ?? '' );

	if ( ! $item_id || ! in_array( $decision, [ 'approve', 'reject' ], true ) ) {
		wp_send_json_error( [ 'message' => 'Invalid request.' ] );
	}

	global $wpdb;
	$item = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('action_items') . " WHERE id = %d", $item_id
	), ARRAY_A );

	if ( ! $item ) {
		wp_send_json_error( [ 'message' => 'Item not found.' ] );
	}

	if ( (int) $item['user_id'] !== $user_id && ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'You can only review your own action items.' ] );
	}

	if ( $item['status'] !== 'pending' ) {
		wp_send_json_error( [ 'message' => 'This item has already been reviewed.' ] );
	}

	if ( $decision === 'reject' ) {
		$wpdb->delete( site_pulse_table('action_items'), [ 'id' => $item_id ] );
		site_pulse_log( 'action_item_rejected',
			sprintf( 'Rejected action item: %s', $item['description'] ),
			[ 'item_id' => $item_id, 'priority' => $item['priority'] ]
		);
		wp_send_json_success( [ 'decision' => 'reject' ] );
	}

	// approve
	$now = current_time( 'mysql' );
	$wpdb->update(
		site_pulse_table('action_items'),
		[ 'status' => 'open', 'updated_at' => $now ],
		[ 'id' => $item_id ]
	);

	site_pulse_log( 'action_item_approved',
		sprintf( 'Approved action item: %s', $item['description'] ),
		[ 'item_id' => $item_id, 'priority' => $item['priority'] ]
	);

	if ( $item['priority'] === 'high' ) {
		$user = get_userdata( (int) $item['user_id'] );
		$loc  = site_pulse_get_location( (int) $item['location_id'] );

		$urgent_msg = sprintf( 'URGENT — high-priority item from %s (%s): %s',
			$user ? $user->display_name : 'Unknown',
			$loc ? $loc['name'] : 'Unknown',
			$item['description']
		);

		site_pulse_dispatch_notification( 'action_urgent', (int) $item['user_id'], $urgent_msg, $item_id, 'action_item' );
	}

	wp_send_json_success( [ 'decision' => 'approve' ] );
}

add_action( 'wp_ajax_site_pulse_reorder_action_items', 'site_pulse_ajax_reorder_action_items' );
function site_pulse_ajax_reorder_action_items(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$order = $_POST['order'] ?? [];
	if ( ! is_array( $order ) ) {
		wp_send_json_error( [ 'message' => 'Invalid order data.' ] );
	}

	global $wpdb;
	$me = site_pulse_effective_user_id();
	foreach ( $order as $position => $item_id ) {
		$wpdb->update(
			site_pulse_table('action_items'),
			[ 'display_order' => (int) $position, 'updated_at' => current_time( 'mysql' ) ],
			[ 'id' => (int) $item_id, 'user_id' => $me ]   // only the caller's own list
		);
	}

	wp_send_json_success( [ 'message' => 'Items reordered.' ] );
}

add_action( 'wp_ajax_site_pulse_admin_save_setting', 'site_pulse_ajax_admin_save_setting' );
function site_pulse_ajax_admin_save_setting(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$key   = sanitize_key( $_POST['key'] ?? '' );
	$value = wp_unslash( $_POST['value'] ?? '' );   // strip WP's auto-added POST slashes before storing

	if ( ! $key ) {
		wp_send_json_error( [ 'message' => 'Setting key is required.' ] );
	}

	// This one endpoint saves several Settings tabs, each governed by its own permission. Pick the
	// required capability from the key being written (API keys / notifications / everything else).
	// Booking's payment secrets are ENCRYPTED at rest rather than obfuscated (see
	// sp_book_set_secret) — read access to this database must not be read access to
	// the client's money. They still route through manage_api_keys like every other key.
	$booking_secret_keys = [ 'booking_stripe_secret_key', 'booking_stripe_webhook_secret' ];
	// The Store's payment secrets get the same treatment as Booking's, through the Store
	// module's own encryption (a separately namespaced key, so the two modules' secrets
	// are not interchangeable even on a site running both).
	$store_secret_keys   = [ 'store_stripe_secret', 'store_stripe_webhook' ];
	$api_key_keys   = array_merge(
		[ 'claude_api_key', 'maps_js_api_key', 'google_api_key', 'tollguru_api_key', 'brightlocal_api_key', 'booking_stripe_publishable_key', 'store_stripe_publishable' ],
		$booking_secret_keys,
		$store_secret_keys
	);
	$notif_keys     = [ 'push_enabled', 'messages_email_enabled', 'notifications_email_enabled', 'push_contact_email', 'sms_nudge_enabled' ];
	// App-wide notification switches: god / System Admin only (everyone else sets their own channels).
	if ( in_array( $key, $notif_keys, true ) ) {
		if ( ! site_pulse_can_manage_global_notifications() ) wp_send_json_error( [ 'message' => 'Only a System Admin can change app-wide notifications.' ] );
	} elseif ( ! site_pulse_admin_check( in_array( $key, $api_key_keys, true ) ? 'manage_api_keys' : 'manage_settings' ) ) return;

	if ( $key === 'claude_api_key' ) {
		site_pulse_set_api_key( $value );
	} elseif ( in_array( $key, $booking_secret_keys, true ) && function_exists( 'sp_book_set_secret' ) ) {
		sp_book_set_secret( substr( $key, 8 ), sanitize_text_field( $value ) );   // strip the 'booking_' namespace prefix
	} elseif ( in_array( $key, $store_secret_keys, true ) && function_exists( 'sp_store_set_secret' ) ) {
		sp_store_set_secret( substr( $key, 6 ), sanitize_text_field( $value ) );  // strip the 'store_' namespace prefix
	} else {
		site_pulse_set_setting( $key, sanitize_text_field( $value ) );
	}

	wp_send_json_success( [ 'message' => 'Setting saved.' ] );
}

add_action( 'wp_ajax_site_pulse_admin_get_settings', 'site_pulse_ajax_admin_get_settings' );
function site_pulse_ajax_admin_get_settings(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_api_keys' ) ) return;   // this payload is the API Keys tab

	$api_key = site_pulse_get_api_key();
	$masked  = $api_key ? substr( $api_key, 0, 8 ) . '...' . substr( $api_key, -4 ) : '';

	// Server-side key (IP-restricted): geocoding + routes/distance matrix.
	$google_key    = (string) site_pulse_get_setting( 'google_api_key', '' );
	$google_masked = $google_key ? substr( $google_key, 0, 8 ) . '...' . substr( $google_key, -4 ) : '';

	// Browser key (website/referrer-restricted): Maps JavaScript + Places autocomplete.
	$maps_key    = (string) site_pulse_get_setting( 'maps_js_api_key', '' );
	$maps_masked = $maps_key ? substr( $maps_key, 0, 8 ) . '...' . substr( $maps_key, -4 ) : '';

	$toll_key    = (string) site_pulse_get_setting( 'tollguru_api_key', '' );
	$toll_masked = $toll_key ? substr( $toll_key, 0, 6 ) . '...' . substr( $toll_key, -4 ) : '';

	// The CLIENT's own BrightLocal account key (their plan, their credits). Empty is the off switch —
	// no key, no directory review sync, and the Reviews panel keeps showing only Google + Facebook.
	$bl_key    = (string) site_pulse_get_setting( 'brightlocal_api_key', '' );
	$bl_masked = $bl_key ? substr( $bl_key, 0, 6 ) . '...' . substr( $bl_key, -4 ) : '';

	// Store payment secrets. Decrypted only to be MASKED — the real value never goes back
	// to the browser. The mode badge is derived from the key's own sk_/rk_ prefix rather
	// than from a separate setting that could disagree with it.
	$store_secret = function_exists( 'sp_store_get_secret' ) ? sp_store_get_secret( 'stripe_secret' ) : '';
	$store_hook   = function_exists( 'sp_store_get_secret' ) ? sp_store_get_secret( 'stripe_webhook' ) : '';
	$store_forced = defined( 'BP_STORE_STRIPE_SECRET' ) && BP_STORE_STRIPE_SECRET;
	// Saved by the generic branch as store_stripe_publishable, which is the Store's own
	// stripe_publishable setting. Public by design, but masked like its neighbours.
	$store_pk     = function_exists( 'sp_store_stripe_publishable' ) ? sp_store_stripe_publishable() : '';

	wp_send_json_success( [
		'claude_api_key_masked'      => $masked,
		'claude_api_key_set'         => ! empty( $api_key ),
		'store_stripe_secret_masked'  => $store_secret ? sp_store_mask_secret( $store_secret ) : '',
		'store_stripe_secret_set'     => ! empty( $store_secret ) || $store_forced,
		'store_stripe_pk_masked'      => $store_pk ? sp_store_mask_secret( $store_pk ) : '',
		'store_stripe_pk_set'         => $store_pk !== '',
		'store_stripe_pk_mode'        => $store_pk === '' ? '' : ( strpos( $store_pk, 'pk_live_' ) === 0 ? 'live' : 'test' ),
		'store_stripe_pk_forced'      => defined( 'BP_STORE_STRIPE_PUBLISHABLE' ) && BP_STORE_STRIPE_PUBLISHABLE,
		'store_stripe_webhook_masked' => $store_hook ? sp_store_mask_secret( $store_hook ) : '',
		'store_stripe_webhook_set'    => ! empty( $store_hook ) || ( defined( 'BP_STORE_STRIPE_WEBHOOK_SECRET' ) && BP_STORE_STRIPE_WEBHOOK_SECRET ),
		// Shown beside the fields so there is no guessing about what to paste into Stripe.
		//
		// Two URLs, deliberately. store_webhook_url is the ACTIVE provider's endpoint;
		// store_stripe_webhook_url is always Stripe's. The Stripe field used the first
		// one, so on a site running Clover it printed the Clover endpoint under a
		// heading that said Stripe — and a webhook registered there reaches Clover's
		// verifier, fails its signature check, and silently confirms nothing.
		'store_webhook_url'           => function_exists( 'sp_store_webhook_url' ) ? sp_store_webhook_url() : '',
		'store_stripe_webhook_url'    => function_exists( 'sp_store_provider_webhook_url' ) ? sp_store_provider_webhook_url( 'stripe' ) : '',
		'store_stripe_mode'           => function_exists( 'sp_store_stripe_mode' ) ? sp_store_stripe_mode() : '',
		'store_stripe_forced'         => (bool) $store_forced,
		'store_module_on'             => function_exists( 'site_pulse_module_on' ) && site_pulse_module_on( 'ecommerce' ),   // payment keys are E-Commerce's
		'google_api_key_masked'      => $google_masked,
		'google_api_key_set'         => ! empty( $google_key ),
		'maps_js_api_key_masked'     => $maps_masked,
		'maps_js_api_key_set'        => ! empty( $maps_key ),
		'tollguru_api_key_masked'    => $toll_masked,
		'tollguru_api_key_set'       => ! empty( $toll_key ),
		'brightlocal_api_key_masked' => $bl_masked,
		'brightlocal_api_key_set'    => ! empty( $bl_key ),
	] );
}


/*--------------------------------------------------------------
# Color Scheme — per-install theming of the CSS variables
--------------------------------------------------------------*/

function site_pulse_sanitize_hex( string $val ): string {
	$val = trim( $val );
	if ( preg_match( '/^#?([0-9a-fA-F]{6})$/', $val, $m ) ) return '#' . strtolower( $m[1] );
	if ( preg_match( '/^#?([0-9a-fA-F]{3})$/', $val, $m ) ) {
		$c = $m[1];
		return '#' . strtolower( $c[0].$c[0].$c[1].$c[1].$c[2].$c[2] );
	}
	return '';
}

function site_pulse_hex_to_rgb( string $hex ): array {
	$hex = ltrim( site_pulse_sanitize_hex( $hex ) ?: '#000000', '#' );
	return [ hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) ];
}
function site_pulse_rgb_to_hex( int $r, int $g, int $b ): string {
	$clamp = fn( $n ) => max( 0, min( 255, (int) round( $n ) ) );
	return sprintf( '#%02x%02x%02x', $clamp( $r ), $clamp( $g ), $clamp( $b ) );
}
function site_pulse_color_mix_white( string $hex, float $w ): string {
	[ $r, $g, $b ] = site_pulse_hex_to_rgb( $hex );
	return site_pulse_rgb_to_hex( $r + ( 255 - $r ) * $w, $g + ( 255 - $g ) * $w, $b + ( 255 - $b ) * $w );
}
function site_pulse_color_rgba( string $hex, float $a ): string {
	[ $r, $g, $b ] = site_pulse_hex_to_rgb( $hex );
	return "rgba($r,$g,$b,$a)";
}
/** WCAG relative luminance (0–1) of a hex color. */
function site_pulse_luminance( string $hex ): float {
	[ $r, $g, $b ] = site_pulse_hex_to_rgb( $hex );
	$lin = function ( $c ) {
		$c = $c / 255;
		return $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
	};
	return 0.2126 * $lin( $r ) + 0.7152 * $lin( $g ) + 0.0722 * $lin( $b );
}

/*--------------------------------------------------------------
# OKLCH color engine — perceptual, luminance-locked brand ramps
#
# The scheme is built deterministically from three anchors (no AI) — a preset's,
# or a preset tuned toward the company colors (see "Color presets" below). Each
# anchor becomes the base of a 5-step family, so the role tokens are reliable:
#   --sp-primary-*   = the DARK family   (primary-color is always dark → safe as a dark surface / dark text; -light/-lightest are guaranteed lighter)
#   --sp-secondary-* = the LIGHT family  (secondary-color is always light → safe as a light background; -dark/-darkest are guaranteed dark foregrounds)
#   --sp-accent-*    = the VIVID family  (kept saturated → buttons, active states, links, highlights)
# Math is OKLab/OKLCH (Björn Ottosson) so lightening/darkening stays on-hue
# instead of going chalky or muddy the way naive RGB white/black mixing does.
--------------------------------------------------------------*/

/** sRGB 0–255 channel → linear-light 0–1. */
function site_pulse_srgb_to_linear( float $c ): float {
	$c = $c / 255;
	return $c <= 0.04045 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
}
/** Linear-light 0–1 → sRGB 0–255 (gamut-clamped). */
function site_pulse_linear_to_srgb( float $c ): float {
	$c = max( 0.0, min( 1.0, $c ) );
	$c = $c <= 0.0031308 ? 12.92 * $c : 1.055 * pow( $c, 1 / 2.4 ) - 0.055;
	return $c * 255;
}

/** Hex → [ L, C, H ] in OKLCH (L 0–1, C ~0–0.4, H radians). */
function site_pulse_hex_to_oklch( string $hex ): array {
	[ $r, $g, $b ] = site_pulse_hex_to_rgb( $hex );
	$r = site_pulse_srgb_to_linear( $r );
	$g = site_pulse_srgb_to_linear( $g );
	$b = site_pulse_srgb_to_linear( $b );

	$l = 0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b;
	$m = 0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b;
	$s = 0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b;
	// inputs are non-negative, so a plain cube-root is safe.
	$l_ = $l ** ( 1 / 3 ); $m_ = $m ** ( 1 / 3 ); $s_ = $s ** ( 1 / 3 );

	$L = 0.2104542553 * $l_ + 0.7936177850 * $m_ - 0.0040720468 * $s_;
	$A = 1.9779984951 * $l_ - 2.4285922050 * $m_ + 0.4505937099 * $s_;
	$B = 0.0259040371 * $l_ + 0.7827717662 * $m_ - 0.8086757660 * $s_;

	return [ $L, sqrt( $A * $A + $B * $B ), atan2( $B, $A ) ];
}

/** [ L, C, H ] OKLCH → hex (gamut-clamped in linear light). */
function site_pulse_oklch_to_hex( float $L, float $C, float $H ): string {
	$A = $C * cos( $H );
	$B = $C * sin( $H );

	$l_ = $L + 0.3963377774 * $A + 0.2158037573 * $B;
	$m_ = $L - 0.1055613458 * $A - 0.0638541728 * $B;
	$s_ = $L - 0.0894841775 * $A - 1.2914855480 * $B;
	$l = $l_ ** 3; $m = $m_ ** 3; $s = $s_ ** 3; // integer exponent: sign-safe

	$r =  4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s;
	$g = -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s;
	$b = -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s;

	return site_pulse_rgb_to_hex(
		site_pulse_linear_to_srgb( $r ),
		site_pulse_linear_to_srgb( $g ),
		site_pulse_linear_to_srgb( $b )
	);
}

/**
 * The primary (DARK) family, from the brand anchor. primary-color IS the anchor (presets and the
 * matcher already guarantee white text reads on it); the pale rungs are fixed high for tints and the
 * deep rungs sit below it at full chroma.
 */
function site_pulse_oklch_primary_ramp( string $srcHex ): array {
	[ $L0, $C0, $H ] = site_pulse_hex_to_oklch( $srcHex );
	$tintC = min( $C0, 0.10 );
	return [
		'lightest' => site_pulse_oklch_to_hex( 0.965, $tintC * 0.45, $H ),
		'light'    => site_pulse_oklch_to_hex( 0.880, $tintC * 0.80, $H ),
		'color'    => $srcHex,
		'dark'     => site_pulse_oklch_to_hex( max( 0.12, $L0 - 0.09 ), $C0, $H ),
		'darkest'  => site_pulse_oklch_to_hex( max( 0.08, $L0 - 0.17 ), $C0, $H ),
	];
}

/**
 * The secondary (LIGHT) family, from the page-tint anchor. secondary-lightest IS the tint (the page
 * background); the rungs above it step a little deeper for surfaces that sit on the tint, and the deep
 * rungs are fixed low for dark text on them.
 */
function site_pulse_oklch_secondary_ramp( string $srcHex ): array {
	[ $L0, $C0, $H ] = site_pulse_hex_to_oklch( $srcHex );
	$Cs = min( max( $C0 * 1.6, 0.012 ), 0.05 );
	return [
		'lightest' => $srcHex,
		'light'    => site_pulse_oklch_to_hex( $L0 - 0.025, $Cs * 0.8, $H ),
		'color'    => site_pulse_oklch_to_hex( $L0 - 0.06, $Cs, $H ),
		'dark'     => site_pulse_oklch_to_hex( 0.45, min( $C0 * 3, 0.06 ), $H ),
		'darkest'  => site_pulse_oklch_to_hex( 0.30, min( $C0 * 3, 0.06 ), $H ),
	];
}

/**
 * The accent (vivid) family, from the accent anchor. accent-color IS the anchor (used as a fill with
 * computed-contrast text, so its lightness is free); the other rungs are offset around it.
 */
function site_pulse_oklch_accent_ramp( string $srcHex ): array {
	[ $L0, $C0, $H ] = site_pulse_hex_to_oklch( $srcHex );
	// A near-achromatic input (silver/grey/black/white) has no real hue — atan2() on the sRGB→OKLab
	// matrix's floating-point residue invents one (pure grey lands near hue 90° = GOLD). Pin it so the
	// tints stay a true neutral instead of drifting gold.
	if ( $C0 < 0.02 ) $H = 0.0;
	return [
		'lightest' => site_pulse_oklch_to_hex( 0.95, $C0 * 0.35, $H ),
		'light'    => site_pulse_oklch_to_hex( min( 0.90, $L0 + 0.12 ), $C0 * 0.70, $H ),
		'color'    => $srcHex,
		'dark'     => site_pulse_oklch_to_hex( max( 0.30, $L0 - 0.14 ), $C0, $H ),
		'darkest'  => site_pulse_oklch_to_hex( max( 0.22, $L0 - 0.26 ), $C0 * 0.95, $H ),
	];
}

/**
 * The complete CSS-variable map for a scheme's anchors (see site_pulse_color_presets()): the three
 * families (+ each one's best-contrast text), lightly-branded neutrals and the semantic colors, then
 * the WCAG contrast guard. Deterministic — same anchors in, same scheme out.
 */
function site_pulse_build_color_scheme( array $anchors ): array {
	$brand  = site_pulse_sanitize_hex( (string) ( $anchors['brand'] ?? '' ) );
	$canvas = site_pulse_sanitize_hex( (string) ( $anchors['canvas'] ?? '' ) );
	$accent = site_pulse_sanitize_hex( (string) ( $anchors['accent'] ?? '' ) );
	$danger = site_pulse_sanitize_hex( (string) ( $anchors['danger'] ?? '' ) ) ?: '#d0432f';
	if ( $brand === '' || $canvas === '' || $accent === '' ) return [];
	$roles = [ 'primary' => $brand, 'secondary' => $canvas ];

	$ramps = [
		'primary'   => site_pulse_oklch_primary_ramp( $brand ),
		'secondary' => site_pulse_oklch_secondary_ramp( $canvas ),
		'accent'    => site_pulse_oklch_accent_ramp( $accent ),
	];

	$vars = [];
	foreach ( $ramps as $fam => $ramp ) {
		$vars[ "--sp-{$fam}-lightest" ] = $ramp['lightest'];
		$vars[ "--sp-{$fam}-light" ]    = $ramp['light'];
		$vars[ "--sp-{$fam}-color" ]    = $ramp['color'];
		$vars[ "--sp-{$fam}-dark" ]     = $ramp['dark'];
		$vars[ "--sp-{$fam}-darkest" ]  = $ramp['darkest'];
		$vars[ "--sp-{$fam}-contrast" ] = site_pulse_best_foreground( [ $ramp['color'] ] );
	}
	$vars['--sp-accent-hover'] = $ramps['accent']['dark'];
	$vars['--sp-accent-glow']  = site_pulse_color_rgba( $ramps['accent']['color'], 0.18 ); // active-item edge glow
	$vars['--sp-primary-line'] = 'rgba(255,255,255,0.10)';                                 // hairline on the dark sidebar

	// Lightly-branded neutrals (tinted by the brand hues, kept near-neutral by tiny chroma).
	$pH = site_pulse_hex_to_oklch( $roles['primary'] )[2];
	$sH = site_pulse_hex_to_oklch( $roles['secondary'] )[2];
	$vars['--sp-text']           = site_pulse_oklch_to_hex( 0.27, 0.012, $pH );
	$vars['--sp-text-secondary'] = site_pulse_oklch_to_hex( 0.50, 0.012, $pH );
	$vars['--sp-text-light']     = site_pulse_oklch_to_hex( 0.66, 0.012, $pH );
	$vars['--sp-bg']             = site_pulse_oklch_to_hex( 0.975, 0.010, $sH );
	$vars['--sp-bg-white']       = '#ffffff';
	$vars['--sp-border']         = site_pulse_oklch_to_hex( 0.900, 0.012, $sH );
	$vars['--sp-border-focus']   = $ramps['accent']['light'];

	// Fixed semantic colors — meaning beats brand-matching; keep green/amber/red recognizable.
	$vars['--sp-success']       = '#2f8f57';
	$vars['--sp-success-light'] = site_pulse_color_mix_white( '#2f8f57', 0.90 );
	$vars['--sp-warning']       = '#c77d18';
	$vars['--sp-warning-light'] = site_pulse_color_mix_white( '#c77d18', 0.90 );
	$vars['--sp-danger']        = $danger;
	$vars['--sp-danger-light']  = site_pulse_color_mix_white( $danger, 0.90 );

	// Element-level tokens — each defaults to a generated family value, but is individually
	// overridable in Settings → Site Defaults (the override rows). The CSS reads them as
	// var(--sp-btn-bg, <family value>), so an override changes ONLY that element, no override
	// looks identical to today, and pre-override saved schemes still resolve via the fallback.
	$vars['--sp-btn-bg']              = $vars['--sp-primary-color'];
	$vars['--sp-btn-border']          = $vars['--sp-primary-color'];
	$vars['--sp-btn-text']            = $vars['--sp-primary-contrast'];
	$vars['--sp-btn-bg-hover']        = $vars['--sp-primary-light'];
	$vars['--sp-btn-border-hover']    = $vars['--sp-primary-darkest'];
	$vars['--sp-btn-text-hover']      = $vars['--sp-primary-contrast'];
	$vars['--sp-sidebar-bg']          = $vars['--sp-primary-color'];
	$vars['--sp-sidebar-text']        = $vars['--sp-primary-contrast'];
	$vars['--sp-sidebar-active-bg']   = $vars['--sp-accent-color'];
	$vars['--sp-sidebar-active-text'] = $vars['--sp-accent-contrast'];
	$vars['--sp-nav-hover-bg']        = $vars['--sp-primary-dark'];
	$vars['--sp-nav-hover-text']      = $vars['--sp-primary-contrast'];
	// Secondary + ghost buttons (default from the accent family, matching the current stylesheet).
	$vars['--sp-btn2-bg']             = $vars['--sp-accent-lightest'];
	$vars['--sp-btn2-border']         = $vars['--sp-accent-light'];
	$vars['--sp-btn2-text']           = $vars['--sp-accent-color'];
	$vars['--sp-btn2-bg-hover']       = $vars['--sp-accent-lightest'];
	$vars['--sp-btn2-border-hover']   = $vars['--sp-accent-light'];
	$vars['--sp-btn2-text-hover']     = $vars['--sp-accent-darkest'];
	$vars['--sp-btn-ghost-text']      = $vars['--sp-accent-color'];
	$vars['--sp-btn-ghost-bg-hover']  = $vars['--sp-accent-lightest'];
	$vars['--sp-btn-ghost-text-hover'] = $vars['--sp-accent-dark'];
	// Cards — separate controls for the header/footer/thead band background (card tops & bottoms,
	// table headers, the review "Owner reply" strip) and the card outline.
	$vars['--sp-card-band']           = $vars['--sp-secondary-lightest'];
	$vars['--sp-card-border']         = $vars['--sp-secondary-color'];
	$vars['--sp-card-text']           = $vars['--sp-text'];
	$vars['--sp-card-band-text']      = $vars['--sp-secondary-darkest'];
	// Stat tiles.
	$vars['--sp-tile-bg']             = $vars['--sp-secondary-lightest'];
	$vars['--sp-tile-border']         = $vars['--sp-secondary-dark'];
	$vars['--sp-tile-value']          = $vars['--sp-secondary-darkest'];
	$vars['--sp-tile-label']          = $vars['--sp-secondary-darkest'];

	return site_pulse_enforce_contrast( $vars );
}

/** WCAG contrast ratio (1–21) between two hex colors. */
function site_pulse_contrast_ratio( string $a, string $b ): float {
	$la = site_pulse_luminance( $a );
	$lb = site_pulse_luminance( $b );
	$hi = max( $la, $lb );
	$lo = min( $la, $lb );
	return ( $hi + 0.05 ) / ( $lo + 0.05 );
}

/**
 * Pick the foreground that reads best across ALL the given backgrounds: the candidate whose
 * WORST contrast (over every background) is highest. Defaults to white vs near-black — so a
 * text color forced to read on two very different backgrounds (e.g. the active menu item, which
 * shows on both --sp-sidebar-bg-active and --sp-sidebar-bg-hover) gets the best compromise.
 */
function site_pulse_best_foreground( array $bgs, array $candidates = [ '#ffffff', '#16181d' ] ): string {
	$best      = $candidates[0];
	$bestScore = -1.0;
	foreach ( $candidates as $cand ) {
		$worst = INF;
		foreach ( $bgs as $bg ) $worst = min( $worst, site_pulse_contrast_ratio( $cand, $bg ) );
		if ( $worst > $bestScore ) { $bestScore = $worst; $best = $cand; }
	}
	return $best;
}

/**
 * Deterministic legibility guard. The AI chooses every color for LOOKS, but text-on-background
 * contrast is pure math the model can't be trusted with, so we verify the critical pairs here:
 * if a text color doesn't clear its minimum WCAG ratio against the background(s) it actually sits
 * on, replace it with whichever of white / near-black reads best on those backgrounds. Everything
 * that already passes is left exactly as the AI chose it. Idempotent — safe to run at render too.
 */
function site_pulse_enforce_contrast( array $v ): array {
	// text var => [ [ background vars it must read on ], minimum ratio ]
	$rules = [
		'--sp-primary-contrast'   => [ [ '--sp-primary-color' ], 4.5 ],   // light text on the dark family
		'--sp-accent-contrast'    => [ [ '--sp-accent-color' ], 4.5 ],    // text on accent buttons/fills
		'--sp-secondary-contrast' => [ [ '--sp-secondary-color' ], 4.5 ], // dark text on the light family
		'--sp-text'               => [ [ '--sp-bg-white', '--sp-bg' ], 4.5 ],
	];
	foreach ( $rules as $textVar => $rule ) {
		[ $bgVars, $minRatio ] = $rule;
		$fg = site_pulse_sanitize_hex( (string) ( $v[ $textVar ] ?? '' ) );
		if ( $fg === '' ) continue;
		$bgs = [];
		foreach ( $bgVars as $bv ) {
			$bg = site_pulse_sanitize_hex( (string) ( $v[ $bv ] ?? '' ) );
			if ( $bg !== '' ) $bgs[] = $bg;
		}
		if ( ! $bgs ) continue;
		$worst = INF;
		foreach ( $bgs as $bg ) $worst = min( $worst, site_pulse_contrast_ratio( $fg, $bg ) );
		if ( $worst < $minRatio ) $v[ $textVar ] = site_pulse_best_foreground( $bgs );
	}
	return $v;
}

/** Accept a #hex or rgb()/rgba() string for inline output; '' if it isn't a safe color literal. */
function site_pulse_sanitize_css_color( string $v ): string {
	$v = trim( $v );
	if ( preg_match( '/^#[0-9a-fA-F]{3}$/', $v ) || preg_match( '/^#[0-9a-fA-F]{6}$/', $v ) ) return strtolower( $v );
	if ( preg_match( '/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(?:,\s*(?:0|1|0?\.\d+)\s*)?\)$/', $v ) ) return $v;
	return '';
}

/*--------------------------------------------------------------
# Color presets — curated schemes the company colors are matched to
#
# A scheme is three anchors: a deep BRAND color (header, bottom bar, primary
# buttons — white text on it passes WCAG AA), a pale page TINT, and an ACCENT
# (second-level buttons, the Ask button). The admin either picks a preset by
# hand, or enters the company colors: each logo color takes the role (brand or
# accent) of the closest preset nearest in hue, darkness and saturation. A logo
# color that already WORKS in its role (contrast, not too light/dark/loud/dull)
# is used exactly as entered; only a failing one is tuned toward the preset,
# whose darkness band and calm saturation act as a ceiling, keeping the logo's
# hue. Contrast is re-checked after tuning. Pure math, so the same colors always
# give the same scheme.
--------------------------------------------------------------*/

/** The curated presets. `danger` moves the "overdue" red toward orange where the brand itself is red. */
function site_pulse_color_presets(): array {
	return [
		'navy-gold'           => [ 'name' => 'Navy & Gold',          'brand' => '#1b2a4a', 'canvas' => '#f1f3f7', 'accent' => '#c9a84c', 'fits' => 'navy, dark blue' ],
		'royal-coral'         => [ 'name' => 'Royal & Coral',        'brand' => '#1f4bb5', 'canvas' => '#eef3fc', 'accent' => '#f0715f', 'fits' => 'royal or medium blue' ],
		'ocean-amber'         => [ 'name' => 'Ocean & Amber',        'brand' => '#0b4f6c', 'canvas' => '#ecf5f8', 'accent' => '#f4a259', 'fits' => 'sky blue, steel blue' ],
		'teal-apricot'        => [ 'name' => 'Teal & Apricot',       'brand' => '#00504b', 'canvas' => '#edf5f2', 'accent' => '#f9bc60', 'fits' => 'teal, turquoise' ],
		'forest-mustard'      => [ 'name' => 'Forest & Mustard',     'brand' => '#1f4d3a', 'canvas' => '#f0f4ee', 'accent' => '#d9a441', 'fits' => 'green, lime' ],
		'crimson-gold'        => [ 'name' => 'Crimson & Gold',       'brand' => '#b0182b', 'canvas' => '#f8f2ef', 'accent' => '#e8b04a', 'fits' => 'bright red', 'danger' => '#c2410c' ],
		'burgundy-champagne'  => [ 'name' => 'Burgundy & Champagne', 'brand' => '#7a0c25', 'canvas' => '#f6f1e9', 'accent' => '#c9a15b', 'fits' => 'maroon, wine' ],
		'burnt-orange-teal'   => [ 'name' => 'Burnt Orange & Teal',  'brand' => '#b8480f', 'canvas' => '#fbf3ec', 'accent' => '#5cc2b7', 'fits' => 'orange, rust' ],
		'charcoal-yellow'     => [ 'name' => 'Charcoal & Yellow',    'brand' => '#22252b', 'canvas' => '#f8f6ec', 'accent' => '#f2c230', 'fits' => 'yellow, black and yellow' ],
		'plum-peach'          => [ 'name' => 'Plum & Peach',         'brand' => '#4b2a6b', 'canvas' => '#f5f1f8', 'accent' => '#f2a65a', 'fits' => 'purple, violet' ],
		'charcoal-blue'       => [ 'name' => 'Charcoal & Blue',      'brand' => '#23262d', 'canvas' => '#f2f4f7', 'accent' => '#5ba3f2', 'fits' => 'black, gray' ],
		'raspberry-gold'      => [ 'name' => 'Raspberry & Gold',     'brand' => '#9e1a57', 'canvas' => '#fbf1f5', 'accent' => '#f0b342', 'fits' => 'pink, magenta', 'danger' => '#c2410c' ],
		'espresso-copper'     => [ 'name' => 'Espresso & Copper',    'brand' => '#4a2f22', 'canvas' => '#f7f1ea', 'accent' => '#d27f35', 'fits' => 'brown, tan' ],
	];
}

/** A preset's anchors, exactly as curated. */
function site_pulse_preset_anchors( string $slug ): array {
	$p = site_pulse_color_presets()[ $slug ];
	return [ 'slug' => $slug, 'name' => $p['name'], 'brand' => $p['brand'], 'canvas' => $p['canvas'], 'accent' => $p['accent'], 'danger' => $p['danger'] ?? '#d0432f' ];
}

/** Hex → OKLCH with the hue in DEGREES (the engine helpers work in radians). */
function site_pulse_oklch_deg( string $hex ): array {
	[ $L, $C, $H ] = site_pulse_hex_to_oklch( $hex );
	return [ 'L' => $L, 'C' => $C, 'H' => fmod( rad2deg( $H ) + 360, 360 ) ];
}

function site_pulse_hue_gap( float $a, float $b ): float {
	$d = fmod( abs( $a - $b ), 360 );
	return min( $d, 360 - $d );
}

/** OKLCH (hue in degrees) → hex, easing the saturation down until the color fits sRGB, so the hue holds. */
function site_pulse_oklch_fit_hex( array $c ): string {
	$h = deg2rad( $c['H'] );
	for ( $C = $c['C']; $C > 0; $C -= 0.004 ) {
		$A = $C * cos( $h ); $B = $C * sin( $h );
		$l = ( $c['L'] + 0.3963377774 * $A + 0.2158037573 * $B ) ** 3;
		$m = ( $c['L'] - 0.1055613458 * $A - 0.0638541728 * $B ) ** 3;
		$s = ( $c['L'] - 0.0894841775 * $A - 1.2914855480 * $B ) ** 3;
		$rgb = [
			 4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
			-1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
			-0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
		];
		if ( min( $rgb ) >= -0.001 && max( $rgb ) <= 1.001 ) return site_pulse_oklch_to_hex( $c['L'], $C, $h );
	}
	return site_pulse_oklch_to_hex( $c['L'], 0, $h );
}

/**
 * Match company colors to the closest preset and tune it toward them (see the section note above).
 * One color takes the brand role and the preset keeps its accent; with two or three, every pairing is
 * tried and the closest wins. Returns the anchors plus the chosen preset's slug and name, or [] if none.
 * $ordered = the colors arrived as [brand, accent, page tint] (the logo reader picked the roles from
 * the logo itself), so only that pairing is tried; the preset search and contrast tuning still run.
 */
function site_pulse_preset_match( array $colors, bool $ordered = false ): array {
	$neutral = 0.02;    // OKLCH chroma below this is a true black/gray/white: hue is noise. (Was 0.045, which
	                    // called a muted olive or slate "gray" and handed it the Charcoal preset's blue.)
	$cols = [];
	foreach ( $colors as $c ) { $h = site_pulse_sanitize_hex( (string) $c ); if ( $h !== '' ) $cols[] = $h; }
	$cols = array_slice( array_values( array_unique( $cols ) ), 0, 3 );
	if ( ! $cols ) return [];

	// Hue first, then darkness and saturation: a dark maroon shares crimson's hue but belongs with burgundy.
	$cost = static function ( array $logo, array $target ) use ( $neutral ): float {
		$shade = abs( $logo['L'] - $target['L'] ) * 160 + abs( $logo['C'] - $target['C'] ) * 120;
		$ln = $logo['C'] < $neutral; $tn = $target['C'] < $neutral;
		if ( $ln && $tn ) return $shade;
		if ( $ln || $tn ) return 140 + $shade;
		return site_pulse_hue_gap( $logo['H'], $target['H'] ) + $shade;
	};
	// White / cream / pale gray is a page-tint color, never a brand or accent: left in, a white logo
	// color could win the brand role and come out as a gray sidebar. It stays a page-tint candidate below.
	$roleCols = array_values( array_filter( $cols, static function ( string $h ): bool {
		$o = site_pulse_oklch_deg( $h );
		return ! ( $o['L'] >= 0.90 && $o['C'] < 0.05 );
	} ) ) ?: $cols;
	$pairs = [];
	if ( $ordered ) {
		[ $b, $a ] = [ $roleCols[0], $roleCols[1] ?? null ];
		// Safety net: a brand white text can't read on, beside an accent it CAN, means the roles came
		// back reversed (yellow handed the sidebar, black the accent). Swap rather than lose the dark one.
		if ( $a && site_pulse_contrast_ratio( $b, '#ffffff' ) < 4.5 && site_pulse_contrast_ratio( $a, '#ffffff' ) >= 4.5 ) [ $b, $a ] = [ $a, $b ];
		$pairs[] = [ $b, $a ];
	} else {
		foreach ( $roleCols as $i => $b ) {
			if ( count( $roleCols ) === 1 ) $pairs[] = [ $b, null ];
			foreach ( $roleCols as $j => $a ) if ( $i !== $j ) $pairs[] = [ $b, $a ];
		}
	}
	$best = null;
	foreach ( site_pulse_color_presets() as $slug => $p ) {
		$pb = site_pulse_oklch_deg( $p['brand'] );
		$pa = site_pulse_oklch_deg( $p['accent'] );
		foreach ( $pairs as [ $b, $a ] ) {
			$c = $cost( site_pulse_oklch_deg( $b ), $pb ) * 1.2 + ( $a ? $cost( site_pulse_oklch_deg( $a ), $pa ) : 0 );
			if ( ! $best || $c < $best['cost'] ) $best = [ 'cost' => $c, 'slug' => $slug, 'b' => $b, 'a' => $a ];
		}
	}

	$p  = site_pulse_color_presets()[ $best['slug'] ];
	$pb = site_pulse_oklch_deg( $p['brand'] );
	$pa = site_pulse_oklch_deg( $p['accent'] );
	$pc = site_pulse_oklch_deg( $p['canvas'] );
	$readable = static fn( string $h ): bool => max( site_pulse_contrast_ratio( $h, '#ffffff' ), site_pulse_contrast_ratio( $h, '#16181d' ) ) >= 4.5;

	// 1. A logo color that already works in its role is used EXACTLY as entered. Brand: white text reads
	//    on it (not too light), it isn't near-black (the deeper rungs need room below it), and it isn't
	//    loud. Accent: it has real color without being neon, isn't washed out, button text reads on it,
	//    and it stands apart from the brand (it's the active item on the brand-colored sidebar).
	$brandWorks = static function ( string $hex ): bool {
		$c = site_pulse_oklch_deg( $hex );
		return site_pulse_contrast_ratio( $hex, '#ffffff' ) >= 4.5 && $c['L'] >= 0.20 && $c['C'] <= 0.20;
	};
	$accentWorks = static function ( string $hex, string $brandHex ) use ( $readable ): bool {
		$c = site_pulse_oklch_deg( $hex );
		return $c['C'] >= 0.05 && $c['C'] <= 0.25 && $c['L'] <= 0.92 && $readable( $hex )
			&& site_pulse_contrast_ratio( $hex, $brandHex ) >= 1.3;
	};

	// 2. Only a color that fails is tuned toward the matched preset: lightness clamped to the preset's
	//    band, saturation capped at its own (plus a little), the logo's hue kept. A gray/white logo color
	//    has no hue to keep: a brand takes the preset's hue at the logo's grayness; an accent can't be
	//    gray, so it takes the preset's own accent.
	$tune = static function ( array $pre, ?string $hex, float $lo, float $hi, bool $isAccent ) use ( $neutral ): array {
		if ( ! $hex ) return $pre;
		$l = site_pulse_oklch_deg( $hex );
		$L = max( $lo, min( $hi, $l['L'] ) );
		if ( $l['C'] < $neutral ) return $isAccent ? $pre : [ 'L' => $L, 'C' => $l['C'], 'H' => $pre['H'] ];
		return [ 'L' => $L, 'C' => min( $l['C'], $pre['C'] * 1.15 + 0.01 ), 'H' => $l['H'] ];
	};

	$keptBrand = $brandWorks( $best['b'] );
	if ( $keptBrand ) {
		$brandHex = $best['b'];
		$brand    = site_pulse_oklch_deg( $brandHex );
	} else {
		$brand    = $tune( $pb, $best['b'], 0.24, $pb['L'] + 0.03, false );
		$brandHex = site_pulse_oklch_fit_hex( $brand );
		while ( site_pulse_contrast_ratio( $brandHex, '#ffffff' ) < 4.5 && $brand['L'] > 0.15 ) {
			$brand['L'] -= 0.02;
			$brandHex = site_pulse_oklch_fit_hex( $brand );
		}
	}

	$keptAccent = $best['a'] && $accentWorks( $best['a'], $brandHex );
	if ( $keptAccent ) {
		$accentHex = $best['a'];
		$accent    = site_pulse_oklch_deg( $accentHex );
	} else {
		$accent    = $tune( $pa, $best['a'], $pa['L'] - 0.10, $pa['L'] + 0.10, true );
		// Still unreadable? Step lighter AND darker and take the smaller move (pure red goes deeper red, not coral).
		$accentHex = site_pulse_oklch_fit_hex( $accent );
		for ( $d = 0.02; ! $readable( $accentHex ) && $d < 0.9; $d += 0.02 ) {
			foreach ( [ $accent['L'] >= 0.6 ? $d : -$d, $accent['L'] >= 0.6 ? -$d : $d ] as $step ) {
				$L = $accent['L'] + $step;
				if ( $L <= 0.1 || $L >= 0.97 ) continue;
				$try = site_pulse_oklch_fit_hex( [ 'L' => $L ] + $accent );
				if ( $readable( $try ) ) { $accentHex = $try; $accent['L'] = $L; break; }
			}
		}
	}

	// Page tint: a pale logo color not already used (cream, ivory, pale gray — not pure white, which
	// would erase the white cards) is used as-is; otherwise the preset's tint, turned to the brand's hue.
	$keptCanvas = false;
	$canvasHex  = '';
	foreach ( $cols as $c ) {
		if ( $c === $best['b'] || ( $keptAccent && $c === $best['a'] ) ) continue;
		$o = site_pulse_oklch_deg( $c );
		if ( $o['L'] >= 0.92 && $o['L'] <= 0.985 && $o['C'] <= 0.06 ) { $canvasHex = $c; $keptCanvas = true; break; }
	}
	if ( ! $keptCanvas ) {
		$turn      = ( $brand['C'] < $neutral || $pb['C'] < $neutral ) ? 0 : $brand['H'] - $pb['H'];
		$canvasHex = site_pulse_oklch_fit_hex( [ 'L' => $pc['L'], 'C' => $pc['C'], 'H' => fmod( $pc['H'] + $turn + 360, 360 ) ] );
	}
	$nearRed = static fn( array $c ): bool => $c['C'] >= 0.045 && site_pulse_hue_gap( $c['H'], 27 ) < 22;

	return [
		'slug'   => $best['slug'],
		'name'   => $p['name'],
		'brand'  => $brandHex,
		'canvas' => $canvasHex,
		'accent' => $accentHex,
		'kept'   => [ 'brand' => $keptBrand, 'accent' => $keptAccent, 'canvas' => $keptCanvas ],
		'danger' => ( $nearRed( $brand ) || $nearRed( $accent ) ) ? '#c2410c' : ( $p['danger'] ?? '#d0432f' ),
	];
}

/** The saved company-color inputs (sanitized hex, max 3). */
function site_pulse_saved_brand_colors(): array {
	$raw  = (string) site_pulse_get_setting( 'color_brand', '' );
	$list = $raw !== '' ? json_decode( $raw, true ) : [];
	if ( ! is_array( $list ) ) $list = [];
	$out = [];
	foreach ( $list as $c ) {
		$h = site_pulse_sanitize_hex( (string) $c );
		if ( $h !== '' ) $out[] = $h;
	}
	return array_slice( $out, 0, 3 );
}

/** Anchors from a posted or saved choice: a preset picked by hand wins, else the company colors matched. */
function site_pulse_color_anchors_for( string $slug, array $brand, bool $ordered = false ): array {
	if ( isset( site_pulse_color_presets()[ $slug ] ) ) return site_pulse_preset_anchors( $slug );
	return site_pulse_preset_match( $brand, $ordered );
}

/** The saved scheme's anchors, or [] when nothing is set (the stylesheet :root defaults stand). */
function site_pulse_color_anchors(): array {
	return site_pulse_color_anchors_for( (string) site_pulse_get_setting( 'color_preset', '' ), site_pulse_saved_brand_colors(),
		site_pulse_get_setting( 'color_brand_ordered', '' ) === '1' );
}

/** The active CSS-variable map. */
function site_pulse_color_active_vars(): array {
	$a = site_pulse_color_anchors();
	return $a ? site_pulse_build_color_scheme( $a ) : [];
}

/**
 * A <style> block overriding the :root CSS variables from the saved scheme. Emitted near the
 * top of the dashboard/login markup; later source order beats the external stylesheet. Returns
 * '' when no custom scheme is set, so the stylesheet defaults stand.
 *
 * $id lets a second, earlier copy be emitted without colliding on the element id — a page-loader
 * painting before the dashboard markup needs the palette defined ahead of it, or it comes up in the
 * stylesheet's default colors and recolors once this block is parsed.
 */
function site_pulse_color_scheme_css( string $id = 'sp-color-scheme' ): string {
	$vars = site_pulse_color_active_vars();
	if ( ! $vars ) return '';

	$css = ':root{';
	foreach ( $vars as $k => $v ) {
		if ( ! preg_match( '/^--sp-[a-z0-9-]+$/', (string) $k ) ) continue;
		$val = site_pulse_sanitize_css_color( (string) $v );
		if ( $val === '' ) continue;
		$css .= $k . ':' . $val . ';';
	}
	$css .= '}';
	return '<style id="' . esc_attr( $id ) . '">' . $css . '</style>';
}

/** Posted company colors (JSON list), sanitized, max 3, entry order kept. */
function site_pulse_posted_brand_colors(): array {
	$raw  = $_POST['brand_colors'] ?? '';
	$list = is_string( $raw ) ? json_decode( wp_unslash( $raw ), true ) : ( is_array( $raw ) ? $raw : [] );
	$out  = [];
	if ( is_array( $list ) ) foreach ( $list as $c ) { $h = site_pulse_sanitize_hex( (string) $c ); if ( $h !== '' ) $out[] = $h; }
	return array_slice( $out, 0, 3 );
}

/*--------------------------------------------------------------
# Read colors from the logo (AI)
#
# Settings → Color Scheme fills the company-color slots from the logo when
# nothing is saved yet, and again whenever "Match my company colors" is clicked.
# The server measures the logo's real pixel colors (so the hex codes are exact,
# not a model's guess) and Claude looks at the logo with that list beside it and
# decides which color is the brand (dark sidebar, white text on it), which is the
# accent, and whether a pale one should tint the page. Those go to the matcher
# above IN THAT ORDER, which still runs every contrast check and tunes anything
# that fails. One AI call per logo: the answer is cached against the logo's bytes.
--------------------------------------------------------------*/

/** Where a logo might live, best first: the Site Pulse sidebar logo, the login logo, the site's own. */
function site_pulse_logo_source_candidates(): array {
	$urls = [
		(string) site_pulse_get_setting( 'header_logo_url', '' ),
		(string) site_pulse_get_setting( 'login_logo_url', '' ),
		site_pulse_default_logo(),
	];
	foreach ( [ 'logo.png', 'logo.webp', 'logo.jpg' ] as $f ) {
		if ( is_file( WP_CONTENT_DIR . '/uploads/' . $f ) ) $urls[] = content_url( '/uploads/' . $f );
	}
	return array_values( array_unique( array_filter( $urls ) ) );
}

/** The first candidate logo we can actually read as a raster image: [ 'bytes' => …, 'url' => … ] or []. */
function site_pulse_logo_bytes(): array {
	$up = wp_upload_dir();
	$maps = [
		[ (string) ( $up['baseurl'] ?? '' ), (string) ( $up['basedir'] ?? '' ) ],
		[ content_url(), WP_CONTENT_DIR ],
		[ home_url(), untrailingslashit( ABSPATH ) ],
	];
	foreach ( site_pulse_logo_source_candidates() as $url ) {
		if ( preg_match( '/\.svgz?(\?|$)/i', $url ) ) continue;   // vision can't read SVG; try the next one
		$bytes = '';
		$bare  = preg_replace( '#^https?:#i', '', $url );
		foreach ( $maps as [ $base, $dir ] ) {
			$b = preg_replace( '#^https?:#i', '', $base );
			if ( $b === '' || $dir === '' || stripos( $bare, $b ) !== 0 ) continue;
			$path = $dir . '/' . ltrim( strtok( substr( $bare, strlen( $b ) ), '?' ), '/' );
			if ( is_file( $path ) && filesize( $path ) < 8 * MB_IN_BYTES ) { $bytes = (string) file_get_contents( $path ); break; }
		}
		if ( $bytes === '' ) {
			$r = wp_remote_get( $url, [ 'timeout' => 10 ] );
			if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) $bytes = (string) wp_remote_retrieve_body( $r );
		}
		if ( $bytes !== '' && site_pulse_image_mime( $bytes ) !== '' ) return [ 'bytes' => $bytes, 'url' => $url ];
	}
	return [];
}

/** png / jpeg / gif / webp from the file's magic bytes ('' for anything else). */
function site_pulse_image_mime( string $bytes ): string {
	if ( strncmp( $bytes, "\x89PNG", 4 ) === 0 ) return 'image/png';
	if ( strncmp( $bytes, "\xFF\xD8\xFF", 3 ) === 0 ) return 'image/jpeg';
	if ( strncmp( $bytes, 'GIF8', 4 ) === 0 ) return 'image/gif';
	if ( strncmp( $bytes, 'RIFF', 4 ) === 0 && substr( $bytes, 8, 4 ) === 'WEBP' ) return 'image/webp';
	return '';
}

/**
 * The logo ready for the model, plus its measured palette.
 * Returns [ 'b64', 'type', 'palette' => [ [ 'hex', 'pct' ], … ] ]. With GD: scaled to 800px, transparent
 * areas filled with flat mid-gray (#808080, which the prompt names as not-a-logo-color) so white
 * lettering on a transparent PNG stays visible, and the opaque pixels bucketed into a palette with
 * near-identical shades merged. Without GD (or a format GD can't open) the file goes as-is, no palette.
 */
function site_pulse_logo_prepare( string $bytes ): array {
	$raw = [ 'b64' => base64_encode( $bytes ), 'type' => site_pulse_image_mime( $bytes ), 'palette' => [] ];
	if ( ! function_exists( 'imagecreatefromstring' ) ) return $raw;
	$src = @imagecreatefromstring( $bytes );
	if ( ! $src ) return $raw;
	$w = imagesx( $src ); $h = imagesy( $src );
	if ( $w < 1 || $h < 1 ) return $raw;

	// Palette: sample a ≤160px copy, skip mostly-transparent pixels, bucket at 16 levels a channel.
	$k  = min( 1, 160 / max( $w, $h ) );
	$sw = max( 1, (int) round( $w * $k ) ); $sh = max( 1, (int) round( $h * $k ) );
	$sm = imagecreatetruecolor( $sw, $sh );
	imagealphablending( $sm, false ); imagesavealpha( $sm, true );
	imagefill( $sm, 0, 0, imagecolorallocatealpha( $sm, 0, 0, 0, 127 ) );
	imagecopyresampled( $sm, $src, 0, 0, 0, 0, $sw, $sh, $w, $h );
	$buckets = []; $total = 0;
	for ( $y = 0; $y < $sh; $y++ ) for ( $x = 0; $x < $sw; $x++ ) {
		$c = imagecolorat( $sm, $x, $y );
		if ( ( ( $c >> 24 ) & 0x7F ) > 64 ) continue;
		$r = ( $c >> 16 ) & 0xFF; $g = ( $c >> 8 ) & 0xFF; $b = $c & 0xFF;
		$key = ( $r >> 4 ) << 8 | ( $g >> 4 ) << 4 | ( $b >> 4 );
		if ( ! isset( $buckets[ $key ] ) ) $buckets[ $key ] = [ 0, 0, 0, 0 ];
		$buckets[ $key ][0] += $r; $buckets[ $key ][1] += $g; $buckets[ $key ][2] += $b; $buckets[ $key ][3]++;
		$total++;
	}
	imagedestroy( $sm );
	usort( $buckets, static fn( $a, $b ) => $b[3] <=> $a[3] );
	$lab = static function ( string $hex ): array { [ $L, $C, $H ] = site_pulse_hex_to_oklch( $hex ); return [ $L, $C * cos( $H ), $C * sin( $H ) ]; };
	$merged = [];
	foreach ( $buckets as $bk ) {
		$hex = site_pulse_rgb_to_hex( (int) round( $bk[0] / $bk[3] ), (int) round( $bk[1] / $bk[3] ), (int) round( $bk[2] / $bk[3] ) );
		$o   = $lab( $hex );
		foreach ( $merged as $i => $m ) {
			if ( sqrt( ( $m['lab'][0] - $o[0] ) ** 2 + ( $m['lab'][1] - $o[1] ) ** 2 + ( $m['lab'][2] - $o[2] ) ** 2 ) < 0.04 ) { $merged[ $i ]['n'] += $bk[3]; continue 2; }
		}
		if ( count( $merged ) < 40 ) $merged[] = [ 'hex' => $hex, 'lab' => $o, 'n' => $bk[3] ];
	}
	usort( $merged, static fn( $a, $b ) => $b['n'] <=> $a['n'] );
	foreach ( $merged as $m ) {
		$pct = $total ? round( $m['n'] * 100 / $total, 1 ) : 0;
		if ( $pct < 0.5 || count( $raw['palette'] ) >= 12 ) break;
		$raw['palette'][] = [ 'hex' => $m['hex'], 'pct' => $pct ];
	}

	// The image itself: ≤800px, flattened onto mid-gray, as PNG.
	$k  = min( 1, 800 / max( $w, $h ) );
	$ow = max( 1, (int) round( $w * $k ) ); $oh = max( 1, (int) round( $h * $k ) );
	$out = imagecreatetruecolor( $ow, $oh );
	imagefill( $out, 0, 0, imagecolorallocate( $out, 128, 128, 128 ) );
	imagealphablending( $out, true );
	imagecopyresampled( $out, $src, 0, 0, 0, 0, $ow, $oh, $w, $h );
	imagedestroy( $src );
	ob_start(); imagepng( $out ); $png = (string) ob_get_clean();
	imagedestroy( $out );
	if ( $png !== '' ) { $raw['b64'] = base64_encode( $png ); $raw['type'] = 'image/png'; }
	return $raw;
}

/**
 * Ask Claude for the logo's scheme colors. Returns [ 'colors' => [brand, accent?, canvas?], 'note' ]
 * or [ 'error' => … ]. Cached against the logo bytes unless $force.
 */
function site_pulse_logo_colors( bool $force = false ): array {
	$logo = site_pulse_logo_bytes();
	if ( ! $logo ) return [ 'error' => 'We couldn’t find a logo to read (a PNG, JPG or WEBP). Enter your colors below instead.' ];
	$hash  = md5( 'v2|' . $logo['bytes'] );
	$cache = json_decode( (string) site_pulse_get_setting( 'color_logo_ai', '' ), true );
	if ( ! $force && is_array( $cache ) && ( $cache['hash'] ?? '' ) === $hash && ! empty( $cache['colors'] ) ) {
		return [ 'colors' => $cache['colors'], 'note' => (string) ( $cache['note'] ?? '' ), 'cached' => true ];
	}

	$img  = site_pulse_logo_prepare( $logo['bytes'] );
	$list = '';
	foreach ( $img['palette'] as $p ) $list .= "\n{$p['hex']}  ({$p['pct']}% of the logo)";

	$system = 'You are a brand designer choosing a business web app\'s color scheme from the company logo. Reply with JSON only.';
	$prompt = "This is the logo for " . ( function_exists( 'bp_business_name' ) ? bp_business_name() : get_bloginfo( 'name' ) ) . ".\n"
		. "Any transparent background has been filled with flat mid-gray #808080: that gray is NOT a logo color.\n"
		. ( $list !== '' ? "\nThese are the logo's exact measured colors, most-used first:{$list}\n\nPick from this list (copy the hex exactly). Ignore the background, blended edge pixels between two colors, shadows and gradient highlights.\n" : "\nRead the colors carefully; ignore the background, blended edges, shadows and gradient highlights.\n" )
		. "\nChoose the app's three colors:\n"
		. "- brand: the sidebar and main buttons, with WHITE text on it, so it must be dark enough for white text to read (WCAG 4.5:1). Use the color that most says \"this company\" and can carry white text. If the signature color is bright (yellow, orange, lime, light blue), it belongs in accent, and the logo's dark color (black, navy, charcoal, dark green…) takes brand.\n"
		. "- accent: the highlighted menu item on that sidebar and secondary buttons. A real color (red, gold, orange, green, light blue…), clearly different from the brand. Gray, silver, black and white are NEVER the accent when the logo has any other real color. null only if the logo truly has one real color.\n"
		. "- canvas: the logo color the page background should be a very pale tint of. Usually the logo's gray, silver, cream or tan; otherwise its softest remaining color. Give that color as it appears in the logo, even if it's a mid or dark gray: the app lightens it into a pale page tint itself. null only if the logo has no third color worth echoing (plain white doesn't count).\n"
		. "Don't lighten or darken any color: the app fine-tunes contrast itself. Pick the truest logo colors.\n\n"
		. 'Reply exactly: {"brand":"#rrggbb","accent":"#rrggbb" or null,"canvas":"#rrggbb" or null,"note":"one short, plain sentence for the business owner naming the logo colors you used and why"}';

	$reply = site_pulse_call_claude_vision( $img['b64'], $img['type'], $prompt, $system, [ 'max_tokens' => 300, 'timeout' => 40 ], $debug );
	if ( $reply === null ) return [ 'error' => 'The logo reader is unavailable right now (' . ( $debug ?: 'no reply' ) . '). Enter your colors below instead.' ];
	$data = preg_match( '/\{.*\}/s', $reply, $m ) ? json_decode( $m[0], true ) : null;
	$brand = is_array( $data ) ? site_pulse_sanitize_hex( (string) ( $data['brand'] ?? '' ) ) : '';
	if ( $brand === '' ) return [ 'error' => 'Couldn’t read colors from your logo. Enter them below instead.' ];

	// Snap a near-miss onto the measured color it meant (a model rounding a hex), never a distant one.
	$snap = static function ( string $hex ) use ( $img ): string {
		if ( $hex === '' || ! $img['palette'] ) return $hex;
		[ $L, $C, $H ] = site_pulse_hex_to_oklch( $hex );
		$best = $hex; $bd = 0.06;
		foreach ( $img['palette'] as $p ) {
			[ $l, $c, $h ] = site_pulse_hex_to_oklch( $p['hex'] );
			$d = sqrt( ( $L - $l ) ** 2 + ( $C * cos( $H ) - $c * cos( $h ) ) ** 2 + ( $C * sin( $H ) - $c * sin( $h ) ) ** 2 );
			if ( $d < $bd ) { $bd = $d; $best = $p['hex']; }
		}
		return $best;
	};
	$brand  = $snap( $brand );
	$accent = $snap( site_pulse_sanitize_hex( (string) ( $data['accent'] ?? '' ) ) );
	if ( $accent === $brand ) $accent = '';
	$canvas = site_pulse_sanitize_hex( (string) ( $data['canvas'] ?? '' ) );
	if ( $canvas !== '' ) {
		// The page tint is the chosen logo color (often a mid gray) LIFTED to a pale tint: its hue, a
		// whisper of its saturation. That lands inside the matcher's page-tint window (L .92–.985,
		// C ≤ .06) and outside its accent role (L ≥ .90, C < .05), so it's kept as the tint, as-is.
		$o      = site_pulse_oklch_deg( $snap( $canvas ) );
		$canvas = site_pulse_oklch_fit_hex( [ 'L' => max( $o['L'], 0.965 ), 'C' => min( $o['C'], 0.025 ), 'H' => $o['H'] ] );
		$c2     = site_pulse_oklch_deg( $canvas );
		if ( $c2['L'] > 0.985 ) $canvas = site_pulse_oklch_fit_hex( [ 'L' => 0.965 ] + $c2 );   // near-white → a real tint
	}
	// Slot order is the role order: [brand, accent, tint]. With no accent the tint sits in slot 2,
	// which the matcher still reads as a tint (it's pale and nearly gray, so never an accent).
	$colors = array_values( array_filter( [ $brand, $accent, $canvas ] ) );

	$note = sanitize_text_field( (string) ( $data['note'] ?? '' ) );
	site_pulse_set_setting( 'color_logo_ai', wp_json_encode( [ 'hash' => $hash, 'colors' => $colors, 'note' => $note ] ) );
	return [ 'colors' => $colors, 'note' => $note, 'cached' => false ];
}

add_action( 'wp_ajax_site_pulse_admin_logo_colors', 'site_pulse_ajax_admin_logo_colors' );
function site_pulse_ajax_admin_logo_colors(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_settings' ) ) return;
	$r = site_pulse_logo_colors( ( $_POST['force'] ?? '' ) === '1' );
	if ( isset( $r['error'] ) ) wp_send_json_error( [ 'message' => $r['error'] ] );
	wp_send_json_success( $r );
}

add_action( 'wp_ajax_site_pulse_admin_get_color_scheme', 'site_pulse_ajax_admin_get_color_scheme' );
function site_pulse_ajax_admin_get_color_scheme(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_settings' ) ) return;

	$presets = [];
	foreach ( site_pulse_color_presets() as $slug => $p ) {
		$presets[] = [ 'slug' => $slug, 'name' => $p['name'], 'brand' => $p['brand'], 'canvas' => $p['canvas'], 'accent' => $p['accent'], 'fits' => $p['fits'] ];
	}
	wp_send_json_success( [
		'brand'          => site_pulse_saved_brand_colors(),
		'preset'         => (string) site_pulse_get_setting( 'color_preset', '' ),
		'presets'        => $presets,
		'anchors'        => (object) site_pulse_color_anchors(),
		'ordered'        => site_pulse_get_setting( 'color_brand_ordered', '' ) === '1',
		'has_logo'       => site_pulse_logo_source_candidates() !== [],
		'alert_keywords' => (string) site_pulse_get_setting( 'dashboard_alert_keywords', '' ),
		'news_enabled'   => (string) site_pulse_get_setting( 'dashboard_news_enabled', '1' ),
		'app_icon'       => site_pulse_pwa_icon_setting_url(),
		'app_icon_built' => function_exists( 'site_pulse_pwa_preview_url' ) ? site_pulse_pwa_preview_url() : '',
	] );
}

/** Live preview (not saved): the scheme a preset or a set of company colors would produce. */
add_action( 'wp_ajax_site_pulse_admin_preview_color_scheme', 'site_pulse_ajax_admin_preview_color_scheme' );
function site_pulse_ajax_admin_preview_color_scheme(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_settings' ) ) return;

	$anchors = site_pulse_color_anchors_for( sanitize_key( $_POST['preset'] ?? '' ), site_pulse_posted_brand_colors(), ( $_POST['ordered'] ?? '' ) === '1' );
	if ( ! $anchors ) wp_send_json_error( [ 'message' => 'Pick a preset or enter at least one company color.' ] );
	wp_send_json_success( [ 'anchors' => $anchors, 'vars' => site_pulse_build_color_scheme( $anchors ) ] );
}

add_action( 'wp_ajax_site_pulse_admin_save_color_scheme', 'site_pulse_ajax_admin_save_color_scheme' );
function site_pulse_ajax_admin_save_color_scheme(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_settings' ) ) return;

	$slug  = sanitize_key( $_POST['preset'] ?? '' );
	$slug  = isset( site_pulse_color_presets()[ $slug ] ) ? $slug : '';
	$brand = site_pulse_posted_brand_colors();
	if ( $slug === '' && ! $brand ) wp_send_json_error( [ 'message' => 'Pick a preset or enter at least one company color.' ] );

	site_pulse_set_setting( 'color_preset', $slug );
	site_pulse_set_setting( 'color_brand', wp_json_encode( $brand ) );
	site_pulse_set_setting( 'color_brand_ordered', ( $_POST['ordered'] ?? '' ) === '1' ? '1' : '0' );
	global $wpdb;   // retired: the AI-generated map and the per-element overrides
	foreach ( [ 'color_vars', 'color_overrides', 'color_mood' ] as $k ) $wpdb->delete( site_pulse_table( 'config' ), [ 'config_key' => $k ] );

	wp_send_json_success( [ 'message' => 'Color scheme saved.', 'anchors' => site_pulse_color_anchors() ] );
}

add_action( 'wp_ajax_site_pulse_admin_reset_color_scheme', 'site_pulse_ajax_admin_reset_color_scheme' );
function site_pulse_ajax_admin_reset_color_scheme(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_settings' ) ) return;

	global $wpdb;
	$t = site_pulse_table( 'config' );
	$keys = [ 'color_preset', 'color_brand', 'color_brand_ordered', 'color_vars', 'color_overrides', 'color_mood',
		'color_primary', 'color_sidebar', 'color_bg', 'color_text', 'color_success', 'color_warning', 'color_danger' ];   // last row: pre-engine per-role keys
	foreach ( $keys as $k ) $wpdb->delete( $t, [ 'config_key' => $k ] );
	wp_send_json_success( [ 'message' => 'Colors reset to defaults.' ] );
}


/*--------------------------------------------------------------
# One-time maintenance — strip legacy WordPress over-escaping
# Text saved before the save handlers were fixed to wp_unslash()
# their input kept the slashes WP adds to $_POST (HGTV\'s, O\"Brien).
# Visit, logged in as a God account:   /?sp_fix_slashes=run
# Idempotent: only rows whose value actually changes are rewritten,
# so it is safe to run more than once and a no-op once everything is
# clean. stripslashes() is the exact inverse of the addslashes() WP
# applied, so user-typed backslashes (stored doubled) restore intact.
--------------------------------------------------------------*/
add_action( 'init', 'site_pulse_maybe_fix_legacy_slashes', 99 );
function site_pulse_maybe_fix_legacy_slashes(): void {
	if ( ( $_GET['sp_fix_slashes'] ?? '' ) !== 'run' ) return;
	if ( ! is_user_logged_in() || ! site_pulse_god_can_override() ) wp_die( 'Not authorized.' );
	nocache_headers();

	global $wpdb;
	// Every column users type prose into — the same fields whose save paths now wp_unslash().
	$targets = [
		[ site_pulse_table('report_answers'),    'answer_text' ],
		[ site_pulse_table('reports'),           'review_notes' ],
		[ site_pulse_table('action_items'),      'description' ],
		[ site_pulse_table('action_items'),      'resolution_note' ],
		[ site_pulse_table('mileage_entries'),   'notes' ],
		[ site_pulse_table('mileage_locations'), 'name' ],
		[ site_pulse_table('mileage_locations'), 'address' ],
		[ site_pulse_table('mileage_locations'), 'notes' ],
		[ site_pulse_table('mileage_legs'),      'purpose' ],
		[ site_pulse_table('locations'),         'name' ],
		[ site_pulse_table('locations'),         'location_type' ],
		[ site_pulse_table('locations'),         'address' ],
		[ site_pulse_table('locations'),         'city' ],
	];

	$lines = [];
	$grand = 0;
	foreach ( $targets as [ $table, $col ] ) {
		// Skip NULL/empty — stripslashes(null) would blank the cell. Column names are
		// hardcoded (not user input), so the interpolation is safe.
		$rows  = $wpdb->get_results( "SELECT id, `$col` AS val FROM `$table` WHERE `$col` IS NOT NULL AND `$col` <> ''" );
		$fixed = 0;
		foreach ( $rows as $row ) {
			$clean = stripslashes( $row->val );
			if ( $clean !== $row->val ) {
				$wpdb->update( $table, [ $col => $clean ], [ 'id' => (int) $row->id ] );
				$fixed++;
			}
		}
		$lines[] = sprintf( '%s.%s — %d scanned, %d fixed', $table, $col, count( $rows ), $fixed );
		$grand  += $fixed;
	}

	if ( function_exists( 'site_pulse_log' ) ) {
		site_pulse_log( 'maintenance', sprintf( 'Legacy slash cleanup: %d rows fixed', $grand ) );
	}

	wp_die(
		'<h2>Site Pulse — legacy slash cleanup</h2><p><strong>' . (int) $grand
		. '</strong> rows fixed.</p><pre>' . esc_html( implode( "\n", $lines ) )
		. '</pre><p>Idempotent — refresh to re-run (it will report 0 once clean).</p>',
		'Slash cleanup',
		[ 'response' => 200 ]
	);
}


/*--------------------------------------------------------------
# God Mode — Nuclear Reset
--------------------------------------------------------------*/

// God-only single-record deletes. GOD alone (not owner/admin/supervisor) can permanently blank
// out user-entered data that otherwise has no delete path. Each verifies the god role explicitly
// — these are not gated by manage_* capabilities, so a non-god admin can never reach them.
add_action( 'wp_ajax_site_pulse_god_delete_report', 'site_pulse_ajax_god_delete_report' );
function site_pulse_ajax_god_delete_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$id = (int) ( $_POST['report_id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid report id.' ] );

	global $wpdb;
	// Cascade: the report's answers and any action items it generated go with it.
	$wpdb->delete( site_pulse_table('report_answers'), [ 'report_id' => $id ] );
	$wpdb->delete( site_pulse_table('action_items'),   [ 'report_id' => $id ] );
	$deleted = $wpdb->delete( site_pulse_table('reports'), [ 'id' => $id ] );

	if ( ! $deleted ) wp_send_json_error( [ 'message' => 'Report not found.' ] );

	site_pulse_log( 'god_delete', sprintf( 'GOD deleted report #%d (and its answers + action items)', $id ) );
	wp_send_json_success( [ 'message' => 'Report deleted.' ] );
}

// Throw away your own DRAFT (the trash button beside Save draft / Submit). Only the author, and only
// while it's still a draft — a submitted report has no delete path here (god's delete above is separate).
add_action( 'wp_ajax_site_pulse_delete_draft_report', 'site_pulse_ajax_delete_draft_report' );
function site_pulse_ajax_delete_draft_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$me = site_pulse_effective_user_id();
	$id = (int) ( $_POST['report_id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid report.' ] );

	global $wpdb;
	$r = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, status FROM " . site_pulse_table('reports') . " WHERE id = %d", $id ), ARRAY_A );
	if ( ! $r ) wp_send_json_error( [ 'message' => 'Report not found.' ] );
	if ( (int) $r['user_id'] !== $me ) wp_send_json_error( [ 'message' => 'Only the person who started this draft can delete it.' ] );
	if ( $r['status'] !== 'draft' ) wp_send_json_error( [ 'message' => 'Only drafts can be deleted.' ] );

	$wpdb->delete( site_pulse_table('report_answers'), [ 'report_id' => $id ] );
	$wpdb->delete( site_pulse_table('action_items'),   [ 'report_id' => $id ] );
	$wpdb->delete( site_pulse_table('reports'),        [ 'id' => $id ] );
	wp_send_json_success( [ 'message' => 'Draft deleted.' ] );
}

// GOD only: the option lists for the Reassign dialog — every active Site Pulse user (so god can pick
// the correct author when the AI matched the wrong person) plus the store list.
add_action( 'wp_ajax_site_pulse_god_report_options', 'site_pulse_ajax_god_report_options' );
function site_pulse_ajax_god_report_options(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	global $wpdb;
	$rows  = $wpdb->get_results( "SELECT user_id, role_id, location_id FROM " . site_pulse_table('user_profiles') . " WHERE status = 'active'", ARRAY_A ) ?: [];
	$users = [];
	foreach ( $rows as $r ) {
		$u = get_userdata( (int) $r['user_id'] );
		if ( ! $u ) continue;
		$role = site_pulse_get_role( (int) $r['role_id'] );
		$loc  = (int) $r['location_id'] ? site_pulse_get_location( (int) $r['location_id'] ) : null;
		$meta = trim( ( $role ? $role['label'] : '' ) . ( $loc ? ' · ' . $loc['name'] : '' ) );
		$users[] = [ 'id' => (int) $r['user_id'], 'name' => $u->display_name, 'meta' => $meta ];
	}
	usort( $users, fn( $a, $b ) => strcmp( $a['name'], $b['name'] ) );

	$locations = array_map(
		fn( $l ) => [ 'id' => (int) $l['id'], 'name' => $l['name'] ],
		site_pulse_get_all_locations( true, true )
	);

	wp_send_json_success( [ 'users' => $users, 'locations' => $locations ] );
}

// GOD only: fix a report's attribution — reassign its submitter (and store). Used when an imported
// report was matched to the wrong person (e.g. the wrong "Grant"). Action items created from the
// report inherit the new author/location so they stay correctly attributed.
add_action( 'wp_ajax_site_pulse_god_reassign_report', 'site_pulse_ajax_god_reassign_report' );
function site_pulse_ajax_god_reassign_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$report_id   = (int) ( $_POST['report_id'] ?? 0 );
	$new_user_id = (int) ( $_POST['user_id'] ?? 0 );
	$new_loc_id  = (int) ( $_POST['location_id'] ?? 0 );

	$report = site_pulse_get_report( $report_id );
	if ( ! $report )      wp_send_json_error( [ 'message' => 'Report not found.' ] );
	if ( ! $new_user_id ) wp_send_json_error( [ 'message' => 'Choose a submitter.' ] );
	if ( ! site_pulse_get_user_profile( $new_user_id ) ) {
		wp_send_json_error( [ 'message' => 'That user has no Site Pulse profile.' ] );
	}

	global $wpdb;
	$wpdb->update(
		site_pulse_table('reports'),
		[ 'user_id' => $new_user_id, 'location_id' => $new_loc_id, 'updated_at' => current_time( 'mysql' ) ],
		[ 'id' => $report_id ]
	);
	$wpdb->update(
		site_pulse_table('action_items'),
		[ 'user_id' => $new_user_id, 'location_id' => $new_loc_id ],
		[ 'report_id' => $report_id ]
	);

	$u = get_userdata( $new_user_id );
	site_pulse_log( 'god_reassign_report', sprintf( 'GOD reassigned report #%d to %s', $report_id, $u ? $u->display_name : 'user ' . $new_user_id ) );
	wp_send_json_success( [ 'message' => 'Report reassigned.' ] );
}

// GOD only (temporary, for PDF/JPG-imported reports): edit EVERYTHING on a report in one save — the
// date, submitter, location, and the field answers. Action items inherit the new author/store, and
// the report period length is preserved when the date moves.
add_action( 'wp_ajax_site_pulse_god_edit_report', 'site_pulse_ajax_god_edit_report' );
function site_pulse_ajax_god_edit_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );

	$report_id = (int) ( $_POST['report_id'] ?? 0 );
	$report    = site_pulse_get_report( $report_id );
	if ( ! $report ) wp_send_json_error( [ 'message' => 'Report not found.' ] );

	$new_user_id = (int) ( $_POST['user_id'] ?? 0 );
	$new_loc_id  = (int) ( $_POST['location_id'] ?? 0 );
	$new_date    = trim( (string) ( $_POST['report_date'] ?? '' ) );
	$answers     = wp_unslash( $_POST['answers'] ?? [] );

	if ( ! $new_user_id ) wp_send_json_error( [ 'message' => 'Choose a submitter.' ] );
	if ( ! site_pulse_get_user_profile( $new_user_id ) ) wp_send_json_error( [ 'message' => 'That user has no Site Pulse profile.' ] );

	$update = [
		'user_id'     => $new_user_id,
		'location_id' => $new_loc_id,
		'updated_at'  => current_time( 'mysql' ),
	];
	// Move the report date, preserving the original period length (start..end span).
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $new_date ) ) {
		$update['report_period_start'] = $new_date;
		$old_start = $report['report_period_start'] ?? '';
		$old_end   = $report['report_period_end'] ?? '';
		if ( $old_start && $old_end ) {
			$span = max( 0, (int) round( ( strtotime( $old_end ) - strtotime( $old_start ) ) / 86400 ) );
			$update['report_period_end'] = date( 'Y-m-d', strtotime( $new_date . ' +' . $span . ' days' ) );
		}
	}

	global $wpdb;
	$wpdb->update( site_pulse_table( 'reports' ), $update, [ 'id' => $report_id ] );

	// Action items follow the new author/store.
	$wpdb->update(
		site_pulse_table( 'action_items' ),
		[ 'user_id' => $new_user_id, 'location_id' => $new_loc_id ],
		[ 'report_id' => $report_id ]
	);

	// Save the answer edits.
	if ( is_array( $answers ) && $answers ) {
		$field_map = [];
		foreach ( site_pulse_get_template_fields( (int) $report['template_id'] ) as $f ) {
			$field_map[ $f['field_key'] ] = $f;
		}
		foreach ( $answers as $key => $value ) {
			$key = sanitize_key( $key );
			if ( isset( $field_map[ $key ] ) ) {
				site_pulse_save_answer( $report_id, (int) $field_map[ $key ]['id'], $key, sanitize_textarea_field( $value ) );
			}
		}
	}

	site_pulse_log( 'god_edit_report', sprintf( 'GOD edited report #%d', $report_id ) );
	wp_send_json_success( [ 'message' => 'Report updated.' ] );
}

add_action( 'wp_ajax_site_pulse_god_delete_action_item', 'site_pulse_ajax_god_delete_action_item' );
function site_pulse_ajax_god_delete_action_item(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$id = (int) ( $_POST['item_id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid item id.' ] );

	global $wpdb;
	$deleted = $wpdb->delete( site_pulse_table('action_items'), [ 'id' => $id ] );
	if ( ! $deleted ) wp_send_json_error( [ 'message' => 'Action item not found.' ] );

	site_pulse_log( 'god_delete', sprintf( 'GOD deleted action item #%d', $id ) );
	wp_send_json_success( [ 'message' => 'Action item deleted.' ] );
}

// Wipe one user's Site Pulse data + their profile row. Shared by the single-user delete and the
// orphan purge. Does NOT touch the WordPress account — callers decide whether to remove that.
function site_pulse_purge_user_data( int $uid ): void {
	global $wpdb;

	// Reports + their answers.
	$report_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM " . site_pulse_table('reports') . " WHERE user_id = %d", $uid ) );
	if ( $report_ids ) {
		$in = implode( ',', array_map( 'intval', $report_ids ) );
		$wpdb->query( "DELETE FROM " . site_pulse_table('report_answers') . " WHERE report_id IN ($in)" );
	}
	$wpdb->delete( site_pulse_table('reports'), [ 'user_id' => $uid ] );
	$wpdb->delete( site_pulse_table('action_items'), [ 'user_id' => $uid ] );

	// Mileage entries + their legs.
	$entry_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM " . site_pulse_table('mileage_entries') . " WHERE user_id = %d", $uid ) );
	if ( $entry_ids ) {
		$in = implode( ',', array_map( 'intval', $entry_ids ) );
		$wpdb->query( "DELETE FROM " . site_pulse_table('mileage_legs') . " WHERE entry_id IN ($in)" );
	}
	$wpdb->delete( site_pulse_table('mileage_entries'), [ 'user_id' => $uid ] );

	// Their private/home destinations (never shared global ones), notifications, supervisor links.
	$wpdb->query( $wpdb->prepare( "DELETE FROM " . site_pulse_table('mileage_locations') . " WHERE created_by = %d AND is_private = 1", $uid ) );
	$wpdb->delete( site_pulse_table('notifications'), [ 'user_id' => $uid ] );
	$wpdb->update( site_pulse_table('user_profiles'), [ 'supervisor_id' => 0 ], [ 'supervisor_id' => $uid ] );
	$wpdb->delete( site_pulse_table('user_profiles'), [ 'user_id' => $uid ] );
}

// God-only HARD delete of a user + all their Site Pulse data + the WordPress account itself.
// In normal use a user is set Inactive, never deleted — this exists purely so God can clean up
// test/mistake accounts. Guarded so it can never nuke yourself, another God, or a WP admin.
// Handles an ALREADY-orphaned profile too (WP account gone but the profile row lingers).
add_action( 'wp_ajax_site_pulse_god_delete_user', 'site_pulse_ajax_god_delete_user' );
function site_pulse_ajax_god_delete_user(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$uid = (int) ( $_POST['user_id'] ?? 0 );
	if ( ! $uid ) wp_send_json_error( [ 'message' => 'Invalid user id.' ] );
	if ( $uid === get_current_user_id() ) wp_send_json_error( [ 'message' => 'You cannot delete your own account.' ] );
	if ( site_pulse_is_superadmin( $uid ) ) wp_send_json_error( [ 'message' => 'The super-admin account cannot be deleted.' ] );
	// A God account can only be deleted by the super-admin (battleplanweb); regular Gods can't.
	if ( site_pulse_is_god( $uid ) && ! site_pulse_is_superadmin() ) {
		wp_send_json_error( [ 'message' => 'Only the super-admin can delete an Odinson account.' ] );
	}

	// $target may be false for an orphaned profile — that's fine, we still purge the profile.
	$target = get_user_by( 'id', $uid );
	if ( $target && in_array( 'administrator', (array) $target->roles, true ) ) {
		wp_send_json_error( [ 'message' => 'WordPress administrators cannot be deleted here.' ] );
	}

	site_pulse_purge_user_data( $uid );

	if ( $target ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
	}

	site_pulse_log( 'god_delete', sprintf( 'GOD deleted user #%d (%s) and all their data', $uid, $target ? $target->user_login : 'orphaned profile' ) );
	wp_send_json_success( [ 'message' => $target ? 'User and all their data deleted.' : 'Orphaned profile purged.' ] );
}

// God-only HARD delete of a Home Base (store) — the regular admin button only deactivates.
add_action( 'wp_ajax_site_pulse_god_delete_location', 'site_pulse_ajax_god_delete_location' );
function site_pulse_ajax_god_delete_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	global $wpdb;
	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid location.' ] );

	$loc = $wpdb->get_row( $wpdb->prepare(
		"SELECT name FROM " . site_pulse_table('locations') . " WHERE id = %d", $id
	), ARRAY_A );
	if ( ! $loc ) wp_send_json_error( [ 'message' => 'Location not found.' ] );

	// Detach any driver whose Home Base pointed here so no dangling reference is left behind.
	// (Mileage legs reference mileage_locations, a separate table, so nothing there to clean.)
	$wpdb->update( site_pulse_table('user_profiles'), [ 'location_id' => 0 ], [ 'location_id' => $id ] );
	$wpdb->delete( site_pulse_table('locations'), [ 'id' => $id ] );

	site_pulse_log( 'god_delete', sprintf( 'GOD deleted location "%s" (#%d)', $loc['name'], $id ) );
	wp_send_json_success( [ 'message' => 'Location deleted.' ] );
}

// God-only bulk cleanup: purge every user_profiles row whose WordPress account no longer exists
// (blank-name "ghost" users from earlier test deletes). God's own row and the WP-user JOIN keep
// real accounts safe — only genuinely orphaned profiles match.
add_action( 'wp_ajax_site_pulse_god_purge_orphans', 'site_pulse_ajax_god_purge_orphans' );
function site_pulse_ajax_god_purge_orphans(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	global $wpdb;
	$orphans = $wpdb->get_col(
		"SELECT up.user_id FROM " . site_pulse_table('user_profiles') . " up
		 LEFT JOIN {$wpdb->users} u ON u.ID = up.user_id
		 WHERE u.ID IS NULL"
	) ?: [];

	foreach ( $orphans as $oid ) {
		site_pulse_purge_user_data( (int) $oid );
	}

	site_pulse_log( 'god_delete', sprintf( 'GOD purged %d orphaned profile(s)', count( $orphans ) ) );
	wp_send_json_success( [ 'message' => count( $orphans ) . ' orphaned profile(s) purged.', 'count' => count( $orphans ) ] );
}

// Super-admin only: promote another user into God mode. The God role is intentionally absent from
// the Users role dropdown, so this is the sanctioned way to add a God. ONLY battleplanweb may do
// it — other Gods cannot. Creates a profile if the user doesn't have one yet.
add_action( 'wp_ajax_site_pulse_god_grant', 'site_pulse_ajax_god_grant' );
function site_pulse_ajax_god_grant(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_is_superadmin() ) {
		wp_send_json_error( [ 'message' => 'Only the super-admin can grant Odin access.' ] );
	}

	$uid = (int) ( $_POST['user_id'] ?? 0 );
	if ( ! $uid ) wp_send_json_error( [ 'message' => 'Invalid user id.' ] );
	if ( ! get_user_by( 'id', $uid ) ) wp_send_json_error( [ 'message' => 'User not found.' ] );

	$god = site_pulse_get_role_by_slug( 'god' );
	if ( ! $god ) wp_send_json_error( [ 'message' => 'Odinson role is missing.' ] );

	global $wpdb;
	$now = current_time( 'mysql' );
	if ( site_pulse_get_user_profile( $uid ) ) {
		$wpdb->update( site_pulse_table('user_profiles'),
			[ 'role_id' => (int) $god['id'], 'status' => 'active', 'updated_at' => $now ],
			[ 'user_id' => $uid ]
		);
	} else {
		$wpdb->insert( site_pulse_table('user_profiles'), [
			'user_id'       => $uid,
			'role_id'       => (int) $god['id'],
			'location_id'   => 0,
			'supervisor_id' => 0,
			'status'        => 'active',
			'created_at'    => $now,
			'updated_at'    => $now,
		] );
	}

	site_pulse_log( 'god_grant', sprintf( 'Super-admin granted Odin access to user #%d', $uid ) );
	wp_send_json_success( [ 'message' => 'User now has Odin access.' ] );
}

// Super-admin only: revoke God from a user, demoting them to the lowest-privilege role. The account
// and its data stay intact — only the God role is removed. battleplanweb can never be revoked here.
add_action( 'wp_ajax_site_pulse_god_revoke', 'site_pulse_ajax_god_revoke' );
function site_pulse_ajax_god_revoke(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_is_superadmin() ) {
		wp_send_json_error( [ 'message' => 'Only the super-admin can revoke Odin access.' ] );
	}

	$uid = (int) ( $_POST['user_id'] ?? 0 );
	if ( ! $uid ) wp_send_json_error( [ 'message' => 'Invalid user id.' ] );
	if ( site_pulse_is_superadmin( $uid ) ) wp_send_json_error( [ 'message' => 'The super-admin cannot be revoked.' ] );
	if ( ! site_pulse_is_god( $uid ) ) wp_send_json_error( [ 'message' => 'That user is not an Odinson.' ] );

	global $wpdb;
	$fallback = $wpdb->get_row(
		"SELECT id FROM " . site_pulse_table('roles') . " WHERE slug != 'god' AND is_active = 1 ORDER BY hierarchy_level ASC LIMIT 1"
	);
	if ( ! $fallback ) wp_send_json_error( [ 'message' => 'No role to demote to.' ] );

	$wpdb->update( site_pulse_table('user_profiles'),
		[ 'role_id' => (int) $fallback->id, 'updated_at' => current_time( 'mysql' ) ],
		[ 'user_id' => $uid ]
	);

	site_pulse_log( 'god_revoke', sprintf( 'Super-admin revoked Odin from user #%d', $uid ) );
	wp_send_json_success( [ 'message' => 'Odin access revoked. Edit the user to set their proper role.' ] );
}


/*--------------------------------------------------------------
# Admin Helper
--------------------------------------------------------------*/

function site_pulse_admin_check( string $capability ): bool {
	// While a god views as someone, the check is THAT person's caps and nothing else — no WP-admin
	// pass-through — so "view as" can neither see nor do more than they can.
	$user_id = site_pulse_effective_user_id();
	if ( ! site_pulse_is_impersonating() && in_array( 'administrator', (array) wp_get_current_user()->roles, true ) ) return true;
	if ( site_pulse_user_can( $user_id, $capability ) ) return true;
	wp_send_json_error( [ 'message' => 'You do not have permission to perform this action.' ] );
	return false;
}


/*--------------------------------------------------------------
# God Mode — Impersonation
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_impersonate', 'site_pulse_ajax_impersonate' );
function site_pulse_ajax_impersonate(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$real_id = get_current_user_id();
	if ( ! site_pulse_is_god( $real_id ) ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$target_id = (int) ( $_POST['user_id'] ?? 0 );
	if ( $target_id && $target_id !== $real_id ) {
		update_user_meta( $real_id, '_sp_impersonate', $target_id );
	} else {
		// No target, or the god picked themselves → stop impersonating (and clear any stale self-meta).
		delete_user_meta( $real_id, '_sp_impersonate' );
	}

	wp_send_json_success( [ 'redirect' => home_url( '/site-pulse-dashboard/' ) ] );
}


/*--------------------------------------------------------------
# Mileage — Helpers
--------------------------------------------------------------*/

function site_pulse_mileage_rate(): float {
	$rate = (float) site_pulse_get_setting( 'mileage_rate', '0.67' );
	return $rate > 0 ? $rate : 0.67;
}

/**
 * Extra $/mile paid on top of the base rate for legs the driver pulls a trailer on.
 * Default $0.10. Applies only to legs flagged has_trailer.
 */
function site_pulse_mileage_trailer_rate(): float {
	$rate = (float) site_pulse_get_setting( 'mileage_trailer_rate', '0.10' );
	return $rate >= 0 ? $rate : 0.10;
}

/**
 * The editable library of common business purposes (mirrors the prototype's PurposeLib).
 * Stored as a JSON array in config; falls back to a sensible default set. Each purpose is
 * returned as { label, requires_note } — requires_note flags purposes (e.g. "Meeting") that
 * prompt the driver for the additional-notes line. Legacy bare-string entries normalize to
 * requires_note = false, so older saved libraries keep working.
 */
function site_pulse_mileage_purposes(): array {
	$raw  = site_pulse_get_setting( 'mileage_purposes', '' );
	$list = $raw ? json_decode( $raw, true ) : null;
	if ( ! is_array( $list ) || empty( $list ) ) {
		$list = [
			'Store visit', 'Manager meeting', 'Inspection', 'Deliver supplies',
			'Pick up supplies', 'Cash deposit / bank', 'Vendor visit', 'Training',
			'Maintenance / repair', 'Catering / event',
		];
	}
	$out = [];
	foreach ( $list as $item ) {
		if ( is_array( $item ) ) {
			$label = sanitize_text_field( (string) ( $item['label'] ?? '' ) );
			$req   = ! empty( $item['requires_note'] ) && $item['requires_note'] !== 'false';
		} else {
			$label = sanitize_text_field( (string) $item );
			$req   = false;
		}
		if ( $label === '' ) continue;
		$out[] = [ 'label' => $label, 'requires_note' => (bool) $req ];
	}
	return $out;
}

/**
 * Create or update a PRIVATE home-base location for a work-from-home driver, geocode it,
 * and return its id. Reuses the user's existing private home row if they already have one,
 * so editing the address doesn't spawn duplicates. Private homes are hidden from other
 * drivers' location pickers (PII); store-based home bases don't need this.
 */
function site_pulse_mileage_set_private_home( int $user_id, string $address ): int {
	global $wpdb;
	$now  = current_time( 'mysql' );
	$user = get_userdata( $user_id );
	$name = ( $user ? $user->display_name : 'Driver' ) . ' (home)';

	$geo = site_pulse_mileage_geocode( $address );
	$lat = $geo['lat'] ?? null;
	$lng = $geo['lng'] ?? null;

	// Reuse an existing private home already assigned to this user.
	$current = site_pulse_user_home_location_id( $user_id );
	if ( $current ) {
		$is_priv = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT is_private FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d", $current
		) );
		if ( $is_priv ) {
			$moved = (string) $wpdb->get_var( $wpdb->prepare(
				"SELECT address FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d", $current
			) ) !== $address;
			$wpdb->update( site_pulse_table('mileage_locations'),
				[ 'name' => $name, 'address' => $address, 'lat' => $lat, 'lng' => $lng, 'updated_at' => $now ],
				[ 'id' => $current ]
			);
			// A driver who moved house keeps every cached mile from the old address until these go.
			if ( $moved ) site_pulse_mileage_clear_api_distances( $current );
			site_pulse_mileage_prepare_location( $current );
			return $current;
		}
	}

	$wpdb->insert( site_pulse_table('mileage_locations'), [
		'name'          => $name,
		'address'       => $address,
		'lat'           => $lat,
		'lng'           => $lng,
		'location_type' => 'home',
		'is_private'    => 1,
		'is_business'   => 0,
		'is_active'     => 1,
		'status'        => 'approved',
		'created_by'    => get_current_user_id(),
		'approved_by'   => get_current_user_id(),
		'approved_at'   => $now,
		'created_at'    => $now,
		'updated_at'    => $now,
	] );
	$id = (int) $wpdb->insert_id;

	// Inserted 'approved', so the admin approve flow never runs for it — price it here or the driver's
	// own home base is a blank row in the distance matrix and every leg from it stays pending.
	site_pulse_mileage_prepare_location( $id );
	return $id;
}

/**
 * (Re)schedule the daily reminder WP-Cron event to match the current settings.
 * Called on settings save and ensured on init. Clears the event when disabled.
 */
function site_pulse_reschedule_mileage_reminder(): void {
	$existing = wp_next_scheduled( 'site_pulse_mileage_reminder' );
	if ( $existing ) wp_unschedule_event( $existing, 'site_pulse_mileage_reminder' );

	if ( site_pulse_get_setting( 'mileage_reminders_enabled', '0' ) !== '1' ) return;

	$hour       = max( 0, min( 23, (int) site_pulse_get_setting( 'mileage_reminder_hour', '7' ) ) );
	$now_local  = current_time( 'timestamp' );
	$target     = strtotime( date( 'Y-m-d', $now_local ) . sprintf( ' %02d:00:00', $hour ) );
	if ( $target <= $now_local ) $target = strtotime( '+1 day', $target );
	$gmt_offset = current_time( 'timestamp' ) - time(); // local − UTC, in seconds
	wp_schedule_event( $target - $gmt_offset, 'daily', 'site_pulse_mileage_reminder' );
}

add_action( 'site_pulse_mileage_reminder', 'site_pulse_send_mileage_reminders' );
function site_pulse_send_mileage_reminders(): void {
	if ( site_pulse_get_setting( 'mileage_reminders_enabled', '0' ) !== '1' ) return;

	global $wpdb;
	$target     = date( 'Y-m-d', strtotime( '-1 day', current_time( 'timestamp' ) ) ); // yesterday (local)
	$date_label = date( 'F j, Y', strtotime( $target ) );
	$dash       = home_url( '/site-pulse-dashboard/?sp_panel=mileage' );
	$app_name   = site_pulse_get_setting( 'app_name', 'Site Pulse' );

	// Active drivers (submit_mileage capability).
	$drivers = $wpdb->get_results(
		"SELECT up.user_id, u.user_email, u.display_name
		 FROM " . site_pulse_table('user_profiles') . " up
		 INNER JOIN " . site_pulse_table('roles') . " r ON r.id = up.role_id
		 INNER JOIN {$wpdb->users} u ON u.ID = up.user_id
		 WHERE up.status = 'active' AND r.capabilities LIKE '%submit_mileage%'",
		ARRAY_A
	) ?: [];

	$sent = 0;
	foreach ( $drivers as $d ) {
		if ( ! is_email( $d['user_email'] ) ) continue;
		// Skip anyone who already logged that day.
		$logged = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM " . site_pulse_table('mileage_entries') . " WHERE user_id = %d AND entry_date = %s",
			(int) $d['user_id'], $target
		) );
		if ( $logged ) continue;

		$first   = $d['display_name'] ? ' ' . esc_html( explode( ' ', $d['display_name'] )[0] ) : '';
		$subject = 'Mileage reminder — ' . $date_label;
		$body  = '<div style="font-family:sans-serif;color:#1e293b;max-width:520px;">';
		$body .= '<h2 style="margin:0 0 12px;">Don\'t forget your mileage</h2>';
		$body .= '<p style="color:#475569;line-height:1.5;">Hi' . $first . ', this is a quick reminder to log any business miles for <strong>' . esc_html( $date_label ) . '</strong>.</p>';
		$body .= '<p style="margin:20px 0;"><a href="' . esc_url( $dash ) . '" style="background:#15243a;color:#fff;text-decoration:none;padding:11px 20px;border-radius:8px;display:inline-block;font-weight:600;">Log my mileage</a></p>';
		$body .= '<p style="color:#94a3b8;font-size:13px;line-height:1.5;">Tip: you can type or speak your stops (e.g. "Carrollton, Garland") and we\'ll fill in the rest. Nothing to log that day? You can ignore this email.</p>';
		$body .= '<p style="color:#94a3b8;font-size:12px;margin-top:18px;">' . esc_html( $app_name ) . '</p>';
		$body .= '</div>';
		$headers = [ 'Content-Type: text/html; charset=UTF-8' ];
		if ( wp_mail( $d['user_email'], $subject, $body, $headers ) ) $sent++;
	}

	site_pulse_log( 'mileage_reminder', sprintf( 'Sent %d mileage reminder(s) for %s', $sent, $target ) );
}

/**
 * This user's mileage home base (start/end bookend), or 0 if none.
 *
 * A user assigned to a store (profile location_id) uses that store as their home base —
 * resolved to the mileage_location seeded from that store. Work-from-home users (no
 * location) fall back to an explicitly-set private home (mileage_home_location_id).
 */
function site_pulse_user_home_location_id( int $user_id ): int {
	global $wpdb;
	$profile = $wpdb->get_row( $wpdb->prepare(
		"SELECT location_id, mileage_home_location_id FROM " . site_pulse_table('user_profiles') . " WHERE user_id = %d",
		$user_id
	), ARRAY_A );
	if ( ! $profile ) return 0;

	$loc_id = (int) $profile['location_id'];
	if ( $loc_id ) {
		$home = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM " . site_pulse_table('mileage_locations') . "
			 WHERE site_pulse_location_id = %d AND status = 'approved' ORDER BY id LIMIT 1",
			$loc_id
		) );
		if ( $home ) return $home;
	}
	return (int) $profile['mileage_home_location_id'];
}

function site_pulse_mileage_normalize_pair( int $a, int $b ): array {
	return $a <= $b ? [ $a, $b ] : [ $b, $a ];
}

function site_pulse_mileage_get_distance( int $a, int $b ): ?float {
	if ( $a === $b ) return 0.0;
	[ $lo, $hi ] = site_pulse_mileage_normalize_pair( $a, $b );
	global $wpdb;
	$miles = $wpdb->get_var( $wpdb->prepare(
		"SELECT miles FROM " . site_pulse_table('mileage_distances') . " WHERE from_id = %d AND to_id = %d",
		$lo, $hi
	) );
	return $miles === null ? null : (float) $miles;
}

/**
 * Returns miles for a pair, computing on the fly via API if both endpoints
 * are approved but the cache miss. Returns null if either endpoint is pending,
 * the pair has same id, or the API call fails.
 */
function site_pulse_mileage_ensure_distance( int $from, int $to ): ?float {
	if ( $from === $to ) return 0.0;

	$cached = site_pulse_mileage_get_distance( $from, $to );
	if ( $cached !== null ) return $cached;

	global $wpdb;
	$statuses = $wpdb->get_col( $wpdb->prepare(
		"SELECT status FROM " . site_pulse_table('mileage_locations') . " WHERE id IN (%d, %d)",
		$from, $to
	) );
	if ( count( $statuses ) !== 2 ) return null;
	foreach ( $statuses as $s ) {
		if ( $s !== 'approved' ) return null;
	}

	// JIT — compute distances from $from to every other approved location
	// (that's one Distance Matrix call out, one back, and caches them all).
	site_pulse_mileage_compute_distances_for( $from );
	return site_pulse_mileage_get_distance( $from, $to );
}

function site_pulse_mileage_save_distance( int $a, int $b, float $miles, string $source = 'api' ): void {
	if ( $a === $b ) return;
	[ $lo, $hi ] = site_pulse_mileage_normalize_pair( $a, $b );
	global $wpdb;
	$existing = $wpdb->get_var( $wpdb->prepare(
		"SELECT miles FROM " . site_pulse_table('mileage_distances') . " WHERE from_id = %d AND to_id = %d",
		$lo, $hi
	) );
	if ( $existing === null ) {
		$wpdb->insert( site_pulse_table('mileage_distances'), [
			'from_id'    => $lo,
			'to_id'      => $hi,
			'miles'      => round( $miles, 2 ),
			'source'     => $source,
			'created_at' => current_time( 'mysql' ),
		] );
	} elseif ( (float) $existing < $miles ) {
		// Keep the larger distance per agreement
		$wpdb->update( site_pulse_table('mileage_distances'),
			[ 'miles' => round( $miles, 2 ), 'source' => $source ],
			[ 'from_id' => $lo, 'to_id' => $hi ]
		);
	}
}

function site_pulse_mileage_google_key(): string {
	// Site Pulse's own Google key (Site Settings) wins — it's the single key wired into the
	// distance matrix, geocoding, the route map, and place search. Fall back to the framework
	// constant/option so existing installs keep working until a key is entered here.
	$k = (string) site_pulse_get_setting( 'google_api_key', '' );
	if ( $k ) return $k;
	if ( defined( '_PLACES_API' ) && _PLACES_API ) return (string) _PLACES_API;
	return (string) get_option( 'bp_places_api', '' );
}

/**
 * The BROWSER-side Google key — and only ever a browser-side key.
 *
 * This deliberately does NOT fall back to site_pulse_mileage_google_key(), which ends at the
 * _PLACES_API server constant. That fallback published the server key in page source on every
 * install without a dedicated browser key, and a server key can't be HTTP-referrer restricted
 * (referrer rules would break the server-side cURL that uses it) — i.e. it was shipping an
 * unrestricted, harvestable key to the public.
 *
 * There is deliberately NO fallback at all. _JOBSITE_API isn't one either: it's referrer-locked
 * to client marketing domains (so it wouldn't authorise on a Site Pulse host anyway) and it's
 * scoped to Maps JavaScript API only — it has no Places entitlement to lend. Site Pulse installs
 * that want the route map and place search set their own referrer-restricted browser key in
 * Settings → API Keys. With no key the JS degrades quietly: ensureGoogleMaps() rejects with
 * no-maps-key and autocomplete just shows nothing, leaving the fields fully usable.
 */
function site_pulse_maps_browser_key(): string {
	return (string) site_pulse_get_setting( 'maps_js_api_key', '' );
}

/**
 * Why the last geocode returned null.
 *
 * The function below has three quite different failure modes — no key configured, the HTTP call
 * failing, and Google answering but refusing or finding nothing — and all three collapse into a
 * bare null. Callers that show the result to a human need to tell them apart, because "check the
 * ZIP is real" is unhelpful and wrong when the actual problem is an unconfigured API key.
 *
 * Pass a value to set, omit to read. Returns '' when the last call succeeded.
 */
function site_pulse_geocode_last_status( ?string $set = null ): string {
	static $status = '';
	if ( $set !== null ) $status = $set;
	return $status;
}

function site_pulse_mileage_geocode( string $address ): ?array {
	site_pulse_geocode_last_status( '' );

	$key = site_pulse_mileage_google_key();
	if ( ! $key || ! $address ) {
		site_pulse_geocode_last_status( $key ? 'NO_ADDRESS' : 'NO_KEY' );
		return null;
	}

	$url = add_query_arg( [
		'address' => $address,
		'key'     => $key,
	], 'https://maps.googleapis.com/maps/api/geocode/json' );

	$response = wp_remote_get( $url, [ 'timeout' => 15 ] );
	if ( is_wp_error( $response ) ) {
		site_pulse_geocode_last_status( 'HTTP_ERROR' );
		site_pulse_log( 'mileage_error', 'Geocode failed: ' . $response->get_error_message() );
		return null;
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( empty( $data['results'][0]['geometry']['location'] ) ) {
		// Google's own error_message is the single most diagnostic thing here — it is what
		// distinguishes "Geocoding API not enabled on this key" from "billing disabled" from
		// "that ZIP does not exist" — so it is logged and carried out with the status.
		$status = (string) ( $data['status'] ?? 'UNKNOWN' );
		site_pulse_geocode_last_status( $status . ( ! empty( $data['error_message'] ) ? ': ' . $data['error_message'] : '' ) );
		site_pulse_log( 'mileage_error', 'Geocode no results', [
			'address' => $address,
			'status'  => $status,
			'error'   => $data['error_message'] ?? '',
		] );
		return null;
	}
	return [
		'lat' => (float) $data['results'][0]['geometry']['location']['lat'],
		'lng' => (float) $data['results'][0]['geometry']['location']['lng'],
	];
}

/**
 * Calls Distance Matrix once per direction. Returns map of [other_id => miles_max_of_both_directions].
 */
function site_pulse_mileage_compute_distances_for( int $location_id ): array {
	$key = site_pulse_mileage_google_key();
	if ( ! $key ) {
		site_pulse_mileage_api_error( 'No Google API key is set (Settings → API Keys).' );
		site_pulse_log( 'mileage_error', 'Distance Matrix skipped — no Google API key', [ 'location_id' => $location_id ] );
		return [];
	}

	global $wpdb;
	$loc = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, name, address, lat, lng FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d",
		$location_id
	), ARRAY_A );
	if ( ! $loc ) return [];

	$others = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, name, address, lat, lng FROM " . site_pulse_table('mileage_locations') . " WHERE status = 'approved' AND id != %d",
		$location_id
	), ARRAY_A ) ?: [];

	if ( empty( $others ) ) return [];

	$loc_point = ( $loc['lat'] !== null && $loc['lng'] !== null )
		? $loc['lat'] . ',' . $loc['lng']
		: $loc['address'];

	$other_points = [];
	$other_ids    = [];
	foreach ( $others as $o ) {
		$other_ids[]    = (int) $o['id'];
		$other_points[] = ( $o['lat'] !== null && $o['lng'] !== null )
			? $o['lat'] . ',' . $o['lng']
			: $o['address'];
	}

	$miles_outbound = site_pulse_mileage_distance_matrix_call( [ $loc_point ], $other_points, $key );
	$miles_inbound  = site_pulse_mileage_distance_matrix_call( $other_points, [ $loc_point ], $key );
	if ( $miles_outbound === null && $miles_inbound === null ) return [];

	$result = [];
	foreach ( $other_ids as $idx => $oid ) {
		$out = $miles_outbound[0][ $idx ] ?? null;
		$in  = $miles_inbound[ $idx ][0] ?? null;
		$candidates = array_filter( [ $out, $in ], fn( $v ) => $v !== null );
		if ( empty( $candidates ) ) continue;
		$miles = max( $candidates );
		site_pulse_mileage_save_distance( $location_id, $oid, $miles, 'api' );
		$result[ $oid ] = $miles;
	}
	return $result;
}

function site_pulse_mileage_routes_waypoint( string $point ): array {
	if ( preg_match( '/^-?\d+\.\d+,-?\d+\.\d+$/', $point ) ) {
		[ $lat, $lng ] = array_map( 'floatval', explode( ',', $point ) );
		return [ 'waypoint' => [ 'location' => [ 'latLng' => [ 'latitude' => $lat, 'longitude' => $lng ] ] ] ];
	}
	return [ 'waypoint' => [ 'address' => $point ] ];
}

/**
 * Last Google failure seen during this request, so a caller can TELL THE ADMIN why nothing computed.
 * Without it a failing recompute reports "0 distances stored across 36 locations" and looks like a
 * no-op instead of 72 rejected API calls — the reason was only ever visible in the activity log.
 * Pass a string to record, '' to reset, null to read.
 */
function site_pulse_mileage_api_error( ?string $set = null ): string {
	static $last = '';
	if ( $set !== null ) $last = $set;
	return $last;
}

function site_pulse_mileage_distance_matrix_call( array $origins, array $destinations, string $key ): ?array {
	$body = [
		'origins'           => array_map( 'site_pulse_mileage_routes_waypoint', $origins ),
		'destinations'      => array_map( 'site_pulse_mileage_routes_waypoint', $destinations ),
		'travelMode'        => 'DRIVE',
		'routingPreference' => 'TRAFFIC_UNAWARE',
	];

	$response = wp_remote_post( 'https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix', [
		'timeout' => 25,
		'headers' => [
			'Content-Type'     => 'application/json',
			'X-Goog-Api-Key'   => $key,
			'X-Goog-FieldMask' => 'originIndex,destinationIndex,distanceMeters,condition',
		],
		'body'    => wp_json_encode( $body ),
	] );

	if ( is_wp_error( $response ) ) {
		site_pulse_mileage_api_error( 'Could not reach Google: ' . $response->get_error_message() );
		site_pulse_log( 'mileage_error', 'Routes API failed: ' . $response->get_error_message() );
		return null;
	}

	$raw  = wp_remote_retrieve_body( $response );
	$data = json_decode( $raw, true );
	if ( ! is_array( $data ) ) {
		site_pulse_mileage_api_error( 'Google returned an unreadable response (HTTP ' . wp_remote_retrieve_response_code( $response ) . ').' );
		site_pulse_log( 'mileage_error', 'Routes API: invalid response', [ 'body' => substr( $raw, 0, 500 ) ] );
		return null;
	}

	// Routes API can wrap an error either at the top level or in the first array element
	$err_obj = $data['error'] ?? ( isset( $data[0]['error'] ) ? $data[0]['error'] : null );
	if ( $err_obj ) {
		$msg = (string) ( $err_obj['message'] ?? 'unknown error' );
		site_pulse_mileage_api_error( trim( ( $err_obj['status'] ?? '' ) . ' — ' . $msg, ' —' ) );
		site_pulse_log( 'mileage_error', 'Routes API error: ' . $msg, [ 'status' => $err_obj['status'] ?? '' ] );
		return null;
	}

	// Initialize matrix with nulls so missing pairs stay null
	$matrix = [];
	foreach ( $origins as $i => $_ ) {
		$matrix[ $i ] = [];
		foreach ( $destinations as $j => $__ ) {
			$matrix[ $i ][ $j ] = null;
		}
	}

	foreach ( $data as $element ) {
		$i = $element['originIndex']      ?? null;
		$j = $element['destinationIndex'] ?? null;
		if ( $i === null || $j === null ) continue;
		if ( ( $element['condition'] ?? '' ) === 'ROUTE_EXISTS' && isset( $element['distanceMeters'] ) ) {
			$matrix[ $i ][ $j ] = (float) $element['distanceMeters'] / 1609.344;
		}
	}
	return $matrix;
}

function site_pulse_mileage_recalc_entry( int $entry_id ): void {
	global $wpdb;
	$legs = $wpdb->get_results( $wpdb->prepare(
		"SELECT miles, miles_adjust, toll_cost, has_trailer FROM " . site_pulse_table('mileage_legs') . " WHERE entry_id = %d",
		$entry_id
	), ARRAY_A ) ?: [];

	$total         = 0.0;
	$tolls         = 0.0;
	$trailer_miles = 0.0;
	$pending       = false;
	foreach ( $legs as $leg ) {
		if ( $leg['miles'] === null ) {
			$pending = true;
		} else {
			// A driver can nudge a leg's miles for a detour/closure; the adjustment is stored
			// separately so the original computed distance stays visible. Effective = base + adjust.
			$eff = (float) $leg['miles'] + (float) ( $leg['miles_adjust'] ?? 0 );
			$total += $eff;
			if ( ! empty( $leg['has_trailer'] ) ) $trailer_miles += $eff;
		}
		if ( $leg['toll_cost'] !== null ) $tolls += (float) $leg['toll_cost'];
	}

	$rate         = site_pulse_mileage_rate();
	$trailer_rate = site_pulse_mileage_trailer_rate();
	// Mileage reimbursement stays miles × rate (all legs). Tolls and the trailer surcharge
	// (extra $/mile on trailer legs only) are tracked separately so each expense category
	// stays distinct. Grand total = reimbursement_amount + total_tolls + total_trailer.
	$wpdb->update( site_pulse_table('mileage_entries'),
		[
			'total_miles'          => round( $total, 2 ),
			'reimbursement_amount' => round( $total * $rate, 2 ),
			'total_tolls'          => round( $tolls, 2 ),
			'total_trailer'        => round( $trailer_miles * $trailer_rate, 2 ),
			'rate_used'            => $rate,
			'updated_at'           => current_time( 'mysql' ),
		],
		[ 'id' => $entry_id ]
	);
}

function site_pulse_mileage_finalize_legs_for_location( int $location_id ): array {
	global $wpdb;
	$legs = $wpdb->get_results( $wpdb->prepare(
		"SELECT l.id, l.entry_id, l.from_location_id, l.to_location_id
		 FROM " . site_pulse_table('mileage_legs') . " l
		 INNER JOIN " . site_pulse_table('mileage_locations') . " lf ON lf.id = l.from_location_id
		 INNER JOIN " . site_pulse_table('mileage_locations') . " lt ON lt.id = l.to_location_id
		 WHERE l.miles IS NULL
		   AND ( l.from_location_id = %d OR l.to_location_id = %d )
		   AND lf.status = 'approved' AND lt.status = 'approved'",
		$location_id, $location_id
	), ARRAY_A ) ?: [];

	$entries_touched = [];
	foreach ( $legs as $leg ) {
		$miles = site_pulse_mileage_get_distance( (int) $leg['from_location_id'], (int) $leg['to_location_id'] );
		if ( $miles === null ) continue;
		$wpdb->update( site_pulse_table('mileage_legs'),
			[ 'miles' => $miles ],
			[ 'id' => (int) $leg['id'] ]
		);
		$entries_touched[ (int) $leg['entry_id'] ] = true;
	}

	foreach ( array_keys( $entries_touched ) as $eid ) {
		site_pulse_mileage_recalc_entry( $eid );
	}
	return array_keys( $entries_touched );
}

/**
 * Bring a location fully online: geocode it if it has no coordinates, compute its distance to every
 * other approved location, and finalize any legs that were waiting on those distances.
 *
 * EVERY path that creates an already-'approved' location must call this. site_pulse_mileage_approve_location()
 * does the same work, but only the admin approve flow goes through it — the store sync and the private
 * home-base helper insert status='approved' directly. Without this they land with no coordinates and no
 * distances, which is exactly what leaves a permanent "+" (manual entry only) in the admin distance
 * matrix: Google isn't failing on those stops, it was simply never asked. The gap then only closes if a
 * driver happens to log a leg there and the JIT path (site_pulse_mileage_ensure_distance) fires.
 *
 * Safe to re-run: geocoding is skipped when coordinates already exist, and site_pulse_mileage_save_distance()
 * keeps the larger of the cached/new value, so re-running never loses an existing pair.
 */
function site_pulse_mileage_prepare_location( int $id ): array {
	$empty = [ 'geocoded' => false, 'distances' => 0, 'entries' => 0, 'error' => '' ];
	if ( ! $id ) return $empty;

	global $wpdb;
	$loc = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, address, lat, lng FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d",
		$id
	), ARRAY_A );
	if ( ! $loc ) return $empty;

	$geocoded = false;
	if ( $loc['lat'] === null || $loc['lng'] === null ) {
		$geo = site_pulse_mileage_geocode( (string) $loc['address'] );
		if ( $geo ) {
			$wpdb->update( site_pulse_table('mileage_locations'),
				[ 'lat' => $geo['lat'], 'lng' => $geo['lng'] ],
				[ 'id' => $id ]
			);
			$geocoded = true;
		}
	}

	// Clear first, so what we read back belongs to THIS location's calls and not an earlier one's.
	site_pulse_mileage_api_error( '' );
	$distances = count( site_pulse_mileage_compute_distances_for( $id ) );

	return [
		'geocoded'  => $geocoded,
		'distances' => $distances,
		'entries'   => count( site_pulse_mileage_finalize_legs_for_location( $id ) ),
		'error'     => $distances ? '' : site_pulse_mileage_api_error(),
	];
}

/**
 * Drop the API-computed distances for a location whose address moved, so the next prepare() re-asks
 * Google instead of keeping the old address's mileage. Manual overrides survive — an admin typed those
 * on purpose, and save_distance()'s keep-the-larger rule would otherwise pin the stale value forever.
 */
function site_pulse_mileage_clear_api_distances( int $id ): void {
	if ( ! $id ) return;
	global $wpdb;
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM " . site_pulse_table('mileage_distances') . "
		 WHERE ( from_id = %d OR to_id = %d ) AND source = 'api'",
		$id, $id
	) );
}


/*--------------------------------------------------------------
# Mileage — Duplicate destinations
--------------------------------------------------------------*/

/**
 * Normalize an address for comparison: lowercase, curly apostrophes flattened, punctuation dropped,
 * whitespace collapsed, and the noise that differs between two records of the SAME place removed —
 * a trailing "USA" that only Places-autocompleted addresses carry, and a ZIP one record has and the
 * other doesn't.
 */
function site_pulse_mileage_address_key( string $address ): string {
	$a = strtolower( trim( $address ) );
	$a = str_replace( [ "\xE2\x80\x99", "\xE2\x80\x98", '`' ], "'", $a );
	$a = preg_replace( '/[.,#]/', ' ', $a );
	$a = preg_replace( '/\b\d{5}(-\d{4})?\b/', ' ', $a );
	$a = preg_replace( '/\s+/', ' ', trim( (string) $a ) );
	$a = preg_replace( '/\s*\b(usa|u s a|united states)$/', '', (string) $a );
	return trim( preg_replace( '/\s+/', ' ', (string) $a ) );
}

/**
 * The part of an address that identifies the building: house number + the next two words
 * ("6720 ne loop", "124 rose lane"). Two records of one place agree here even when one spells the
 * city out and the other abbreviates it ("NRH" vs "North Richland Hills"), or one carries the state
 * and the other doesn't — which is exactly how the store sync's rows differ from hand-typed ones.
 * Returns '' when the address doesn't start with a number; those fall back to the full key.
 */
function site_pulse_mileage_street_key( string $address ): string {
	$key = site_pulse_mileage_address_key( $address );
	if ( ! preg_match( '/^(\d+[a-z]?)\s+(.+)$/', $key, $m ) ) return '';
	$words = preg_split( '/\s+/', $m[2] );
	return $m[1] . ' ' . implode( ' ', array_slice( $words, 0, 2 ) );
}

function site_pulse_mileage_meters_between( float $lat1, float $lng1, float $lat2, float $lng2 ): float {
	$d_lat = deg2rad( $lat2 - $lat1 );
	$d_lng = deg2rad( $lng2 - $lng1 );
	$a     = sin( $d_lat / 2 ) ** 2
	       + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $d_lng / 2 ) ** 2;
	return 6371000.0 * 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );
}

/**
 * Split a same-street bucket into clusters that are actually the same building. "100 Main St" exists
 * in every town, so anything more than $limit_m from a cluster's first row starts its own cluster.
 * A row with no coordinates can't be ruled out, so it stays in the cluster for the admin to judge.
 */
function site_pulse_mileage_cluster_by_distance( array $rows, float $limit_m = 200.0 ): array {
	$clusters = [];
	foreach ( $rows as $row ) {
		$placed = false;
		foreach ( $clusters as $i => $cluster ) {
			$seed = $cluster[0];
			$near = true;
			if ( $row['lat'] !== null && $row['lng'] !== null && $seed['lat'] !== null && $seed['lng'] !== null ) {
				$near = site_pulse_mileage_meters_between(
					(float) $seed['lat'], (float) $seed['lng'], (float) $row['lat'], (float) $row['lng']
				) <= $limit_m;
			}
			if ( $near ) { $clusters[ $i ][] = $row; $placed = true; break; }
		}
		if ( ! $placed ) $clusters[] = [ $row ];
	}
	return $clusters;
}

/**
 * Decorate a candidate row with how much history hangs off it, so whoever picks the survivor is
 * choosing with the consequences visible rather than by name alone.
 */
function site_pulse_mileage_duplicate_row( array $l ): array {
	global $wpdb;
	$id = (int) $l['id'];
	return [
		'id'           => $id,
		'name'         => (string) $l['name'],
		'address'      => (string) $l['address'],
		'status'       => (string) $l['status'],
		'is_private'   => (int) $l['is_private'],
		'store_linked' => ( (int) $l['site_pulse_location_id'] ) > 0,
		'geocoded'     => ( $l['lat'] !== null && $l['lng'] !== null ),
		'created_at'   => (string) $l['created_at'],
		'legs'         => (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM " . site_pulse_table('mileage_legs') . "
			 WHERE from_location_id = %d OR to_location_id = %d", $id, $id
		) ),
		'home_for'     => (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM " . site_pulse_table('user_profiles') . "
			 WHERE mileage_home_location_id = %d", $id
		) ),
	];
}

/**
 * Candidate duplicate destinations, grouped. This proposes, it does NOT merge — an admin reviews each
 * group and picks the survivor — so it deliberately errs toward offering a group over staying quiet.
 *
 * One hard rule that is NOT left to review: a home base only ever groups with a home of the same
 * NAME. Two employees living at one address is ordinary (Rovin has exactly that), and merging them
 * would silently rebase one person's home onto the other's — easy to approve, hard to ever notice.
 */
function site_pulse_mileage_duplicate_groups(): array {
	global $wpdb;
	$locs = $wpdb->get_results(
		"SELECT id, name, address, lat, lng, status, is_private, location_type, site_pulse_location_id, created_at
		 FROM " . site_pulse_table('mileage_locations') . " ORDER BY id",
		ARRAY_A
	) ?: [];
	if ( count( $locs ) < 2 ) return [];

	$buckets = [];
	foreach ( $locs as $l ) {
		$street = site_pulse_mileage_street_key( (string) $l['address'] );
		$key    = $street !== '' ? $street : site_pulse_mileage_address_key( (string) $l['address'] );
		if ( $key === '' ) continue;
		// Keyed on location_type, NOT is_private: private only means "hidden from other drivers'
		// pickers" and is set on ordinary business stops too. Home rows are always type 'home'.
		if ( $l['location_type'] === 'home' ) {
			$key = 'home|' . strtolower( trim( (string) $l['name'] ) ) . '|' . $key;
		}
		$buckets[ $key ][] = $l;
	}

	$groups = [];
	foreach ( $buckets as $rows ) {
		if ( count( $rows ) < 2 ) continue;
		foreach ( site_pulse_mileage_cluster_by_distance( $rows ) as $cluster ) {
			if ( count( $cluster ) < 2 ) continue;
			$groups[] = array_map( 'site_pulse_mileage_duplicate_row', $cluster );
		}
	}
	return $groups;
}

/**
 * Fold $loser_ids into $survivor_id and delete them. Every surface that can point at a location has
 * to be repointed first or the merge quietly destroys history:
 *   legs (trip history) · distances (the cached matrix) · toll routes (directional cache) ·
 *   user_profiles.mileage_home_location_id (a driver's home base) · the store link.
 *
 * The survivor's own name/address/coordinates always win — merging is not an edit. Only fields the
 * survivor left BLANK are inherited, so nothing an admin typed on the survivor is overwritten.
 */
function site_pulse_mileage_merge_locations( int $survivor_id, array $loser_ids ): ?array {
	global $wpdb;

	$survivor_id = (int) $survivor_id;
	$loser_ids   = array_values( array_unique( array_filter( array_map( 'intval', $loser_ids ) ) ) );
	$loser_ids   = array_values( array_diff( $loser_ids, [ $survivor_id ] ) );
	if ( ! $survivor_id || ! $loser_ids ) return null;

	$locations = site_pulse_table('mileage_locations');
	$survivor  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $locations WHERE id = %d", $survivor_id ), ARRAY_A );
	if ( ! $survivor ) return null;

	$ph     = implode( ',', array_fill( 0, count( $loser_ids ), '%d' ) );
	$losers = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $locations WHERE id IN ($ph)", ...$loser_ids ), ARRAY_A ) ?: [];
	if ( ! $losers ) return null;
	$loser_ids = array_map( fn( $l ) => (int) $l['id'], $losers );
	$ph        = implode( ',', array_fill( 0, count( $loser_ids ), '%d' ) );

	$legs_t = site_pulse_table('mileage_legs');
	$dist_t = site_pulse_table('mileage_distances');

	// Entries whose totals will change once their legs point somewhere else.
	$affected_entries = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT entry_id FROM $legs_t WHERE from_location_id IN ($ph) OR to_location_id IN ($ph)",
		...array_merge( $loser_ids, $loser_ids )
	) ) ?: [];

	$legs_moved  = (int) $wpdb->query( $wpdb->prepare(
		"UPDATE $legs_t SET from_location_id = %d WHERE from_location_id IN ($ph)", $survivor_id, ...$loser_ids
	) );
	$legs_moved += (int) $wpdb->query( $wpdb->prepare(
		"UPDATE $legs_t SET to_location_id = %d WHERE to_location_id IN ($ph)", $survivor_id, ...$loser_ids
	) );

	// A leg that ran between two rows for the same place really is a zero-mile leg.
	$wpdb->query( $wpdb->prepare(
		"UPDATE $legs_t SET miles = 0 WHERE from_location_id = %d AND to_location_id = %d",
		$survivor_id, $survivor_id
	) );

	// Distances: fold each loser's pairs onto the survivor BEFORE deleting them, so a pair the
	// survivor never had is inherited instead of lost. The table has a UNIQUE key on (from_id,to_id),
	// so this is read-then-write per pair rather than one blanket UPDATE.
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM $dist_t WHERE from_id IN ($ph) OR to_id IN ($ph)",
		...array_merge( $loser_ids, $loser_ids )
	), ARRAY_A ) ?: [];

	foreach ( $rows as $r ) {
		$a = in_array( (int) $r['from_id'], $loser_ids, true ) ? $survivor_id : (int) $r['from_id'];
		$b = in_array( (int) $r['to_id'],   $loser_ids, true ) ? $survivor_id : (int) $r['to_id'];
		if ( $a === $b ) continue;   // was a pair between two rows of the same place

		[ $lo, $hi ] = site_pulse_mileage_normalize_pair( $a, $b );
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT miles, source FROM $dist_t WHERE from_id = %d AND to_id = %d", $lo, $hi
		), ARRAY_A );

		if ( ! $existing ) {
			$wpdb->insert( $dist_t, [
				'from_id'    => $lo,
				'to_id'      => $hi,
				'miles'      => (float) $r['miles'],
				'source'     => $r['source'],
				'created_at' => current_time( 'mysql' ),
			] );
			continue;
		}
		// A manual value is somebody's decision — it outranks anything computed. Between two of the
		// same kind, keep the larger, matching site_pulse_mileage_save_distance()'s agreement.
		$take = $r['source'] === 'manual' && $existing['source'] !== 'manual'
			|| ( $r['source'] === $existing['source'] && (float) $r['miles'] > (float) $existing['miles'] );
		if ( $take ) {
			$wpdb->update( $dist_t,
				[ 'miles' => (float) $r['miles'], 'source' => $r['source'] ],
				[ 'from_id' => $lo, 'to_id' => $hi ]
			);
		}
	}

	$wpdb->query( $wpdb->prepare(
		"DELETE FROM $dist_t WHERE from_id IN ($ph) OR to_id IN ($ph)",
		...array_merge( $loser_ids, $loser_ids )
	) );

	// Directional toll/polyline cache — no value worth folding, and it re-fetches on demand.
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM " . site_pulse_table('mileage_toll_routes') . "
		 WHERE from_location_id IN ($ph) OR to_location_id IN ($ph)",
		...array_merge( $loser_ids, $loser_ids )
	) );

	// Drivers based at a merged row keep their home base — it just points at the survivor now.
	$homes_moved = (int) $wpdb->query( $wpdb->prepare(
		"UPDATE " . site_pulse_table('user_profiles') . "
		 SET mileage_home_location_id = %d WHERE mileage_home_location_id IN ($ph)",
		$survivor_id, ...$loser_ids
	) );

	// Inherit only what the survivor is missing. The store link matters most: home-base resolution
	// finds a driver's store through it, so losing it would break their Home bookend.
	$fill = [];
	foreach ( [ 'site_pulse_location_id', 'marker_icon', 'code', 'category', 'notes' ] as $field ) {
		if ( ! empty( $survivor[ $field ] ) ) continue;
		foreach ( $losers as $l ) {
			if ( ! empty( $l[ $field ] ) ) { $fill[ $field ] = $l[ $field ]; break; }
		}
	}
	if ( $fill ) {
		$fill['updated_at'] = current_time( 'mysql' );
		$wpdb->update( $locations, $fill, [ 'id' => $survivor_id ] );
	}

	$wpdb->query( $wpdb->prepare( "DELETE FROM $locations WHERE id IN ($ph)", ...$loser_ids ) );

	foreach ( $affected_entries as $eid ) {
		site_pulse_mileage_recalc_entry( (int) $eid );
	}
	// Fill any pair the survivor is now missing (and geocode it if the merge left it without coords).
	$prepared = site_pulse_mileage_prepare_location( $survivor_id );

	$merged_names = implode( ', ', array_map( fn( $l ) => $l['name'], $losers ) );
	site_pulse_log( 'mileage_locations_merged',
		sprintf( 'Merged %d duplicate destination(s) into %s', count( $losers ), $survivor['name'] ),
		[
			'survivor_id'      => $survivor_id,
			'survivor'         => $survivor['name'],
			'merged'           => $merged_names,
			'merged_ids'       => $loser_ids,
			'legs_repointed'   => $legs_moved,
			'homes_repointed'  => $homes_moved,
			'entries_recalced' => count( $affected_entries ),
			'inherited'        => array_keys( $fill ),
		]
	);

	return [
		'survivor'         => $survivor['name'],
		'merged'           => count( $losers ),
		'merged_names'     => $merged_names,
		'legs_repointed'   => $legs_moved,
		'homes_repointed'  => $homes_moved,
		'entries_recalced' => count( $affected_entries ),
		'distances_added'  => $prepared['distances'],
	];
}


/*--------------------------------------------------------------
# Toll Reconciliation — Helpers
--------------------------------------------------------------*/

function site_pulse_toll_vehicle_type(): string {
	$type = site_pulse_get_setting( 'toll_vehicle_type', '2AxlesAuto' );
	return $type ?: '2AxlesAuto';
}

/**
 * How tolls get onto a reimbursement: 'tollguru' (auto-price each tolled leg via the TollGuru API —
 * the default) or 'ntta_csv' (admin uploads NTTA toll-statement CSVs and reconciles them against
 * routes). Kept as a setting so TollGuru can stay dormant for clients that prefer CSV reconciliation
 * without ripping the integration out.
 */
function site_pulse_toll_mode(): string {
	$m = site_pulse_get_setting( 'toll_mode', 'tollguru' );
	return $m === 'ntta_csv' ? 'ntta_csv' : 'tollguru';
}

function site_pulse_tollguru_key(): string {
	return (string) site_pulse_get_setting( 'tollguru_api_key', '' );
}

/**
 * Which TollGuru cost column to reimburse at: 'tag' (transponder rate, what NTTA
 * TollTag holders actually pay) or 'cash' (pay-by-plate, the higher rate). Defaults
 * to 'tag' since drivers run transponders; flip it off in Mileage → Toll Pricing
 * to reimburse at the cash rate instead.
 */
function site_pulse_toll_cost_basis(): string {
	$basis = site_pulse_get_setting( 'toll_cost_basis', 'tag' );
	return $basis === 'cash' ? 'cash' : 'tag';
}

/**
 * Returns the cached directional toll route for a (from → to) pair, fetching the
 * encoded polyline from Google's Routes API on a cache miss. Unlike mileage_distances
 * (symmetric), routes are directional — outbound and return have different geometry.
 *
 * Lazy by design: only called during toll-bill reconciliation, never at entry-save time.
 * Returns the route row (assoc array) or null if it can't be built.
 */
function site_pulse_mileage_ensure_route( int $from, int $to ): ?array {
	if ( $from === $to || ! $from || ! $to ) return null;

	global $wpdb;
	$existing = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_toll_routes') . "
		 WHERE from_location_id = %d AND to_location_id = %d
		 ORDER BY is_primary DESC, use_count DESC, id ASC LIMIT 1",
		$from, $to
	), ARRAY_A );
	if ( $existing && ! empty( $existing['polyline'] ) ) return $existing;

	$polyline = site_pulse_mileage_compute_route( $from, $to );
	if ( $polyline === null ) return $existing ?: null;

	$now = current_time( 'mysql' );
	if ( $existing ) {
		$wpdb->update( site_pulse_table('mileage_toll_routes'),
			[ 'polyline' => $polyline, 'source' => 'google', 'updated_at' => $now ],
			[ 'id' => (int) $existing['id'] ]
		);
		$existing['polyline'] = $polyline;
		return $existing;
	}

	$wpdb->insert( site_pulse_table('mileage_toll_routes'), [
		'from_location_id' => $from,
		'to_location_id'   => $to,
		'variant_index'    => 1,
		'is_primary'       => 1,
		'polyline'         => $polyline,
		'source'           => 'google',
		'created_at'       => $now,
		'updated_at'       => $now,
	] );
	$id = (int) $wpdb->insert_id;
	return $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_toll_routes') . " WHERE id = %d", $id
	), ARRAY_A );
}

/**
 * Calls Google Routes API v2:computeRoutes for a single directional leg and returns
 * the encoded overview polyline (string) or null. This is the polyline that TollGuru
 * needs — note computeRouteMatrix (used for distances) does NOT return geometry, so
 * this is a separate, lazily-made call.
 */
function site_pulse_mileage_compute_route( int $from, int $to ): ?string {
	$key = site_pulse_mileage_google_key();
	if ( ! $key ) {
		site_pulse_log( 'mileage_error', 'computeRoutes skipped — no Google API key', [ 'from' => $from, 'to' => $to ] );
		return null;
	}

	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, address, lat, lng FROM " . site_pulse_table('mileage_locations') . " WHERE id IN (%d, %d)",
		$from, $to
	), ARRAY_A ) ?: [];
	$by_id = [];
	foreach ( $rows as $r ) $by_id[ (int) $r['id'] ] = $r;
	if ( ! isset( $by_id[ $from ], $by_id[ $to ] ) ) return null;

	$point = function( array $loc ): string {
		return ( $loc['lat'] !== null && $loc['lng'] !== null ) ? $loc['lat'] . ',' . $loc['lng'] : (string) $loc['address'];
	};

	// computeRouteMatrix wraps each endpoint as { waypoint: {...} }; computeRoutes wants the
	// Waypoint object directly on origin/destination, so unwrap the shared helper's result.
	$origin_wp = site_pulse_mileage_routes_waypoint( $point( $by_id[ $from ] ) )['waypoint'];
	$dest_wp   = site_pulse_mileage_routes_waypoint( $point( $by_id[ $to ] ) )['waypoint'];

	$body = [
		'origin'            => $origin_wp,
		'destination'       => $dest_wp,
		'travelMode'        => 'DRIVE',
		'routingPreference' => 'TRAFFIC_UNAWARE',
		'polylineEncoding'  => 'ENCODED_POLYLINE',
	];

	$response = wp_remote_post( 'https://routes.googleapis.com/directions/v2:computeRoutes', [
		'timeout' => 25,
		'headers' => [
			'Content-Type'     => 'application/json',
			'X-Goog-Api-Key'   => $key,
			'X-Goog-FieldMask' => 'routes.polyline.encodedPolyline,routes.distanceMeters',
		],
		'body'    => wp_json_encode( $body ),
	] );

	if ( is_wp_error( $response ) ) {
		site_pulse_log( 'mileage_error', 'computeRoutes failed: ' . $response->get_error_message() );
		return null;
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || empty( $data['routes'][0]['polyline']['encodedPolyline'] ) ) {
		$err = $data['error']['message'] ?? 'no polyline in response';
		site_pulse_log( 'mileage_error', 'computeRoutes error: ' . $err );
		return null;
	}
	return (string) $data['routes'][0]['polyline']['encodedPolyline'];
}

/**
 * Prices the toll between two mileage locations via TollGuru's basic Toll API
 * (origin-destination-waypoints — NOT the premium "TollTally" polyline product, which
 * standard keys aren't authorized for). TollGuru routes internally from the from/to
 * lat-lng, so no Google polyline is needed. Returns
 * [ 'tag' => float, 'cash' => float, 'plaza_sequence' => string|null, 'plaza_count' => int ]
 * or null on any failure. $debug (if passed by ref) collects the raw HTTP status/body.
 */
function site_pulse_tollguru_compute_toll( int $from, int $to, array &$debug = null ): ?array {
	$key = site_pulse_tollguru_key();
	if ( ! $key || ! $from || ! $to ) return null;

	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, address, lat, lng FROM " . site_pulse_table('mileage_locations') . " WHERE id IN (%d, %d)",
		$from, $to
	), ARRAY_A ) ?: [];
	$by_id = [];
	foreach ( $rows as $r ) $by_id[ (int) $r['id'] ] = $r;
	if ( ! isset( $by_id[ $from ], $by_id[ $to ] ) ) return null;

	// Prefer lat/lng (exact); fall back to the address string if a row isn't geocoded.
	$point = function( array $l ): array {
		return ( $l['lat'] !== null && $l['lng'] !== null )
			? [ 'lat' => (float) $l['lat'], 'lng' => (float) $l['lng'] ]
			: [ 'address' => (string) $l['address'] ];
	};

	$body = [
		'from'            => $point( $by_id[ $from ] ),
		'to'              => $point( $by_id[ $to ] ),
		'serviceProvider' => 'here',   // TollGuru's default routing engine for this endpoint
		'vehicle'         => [ 'type' => site_pulse_toll_vehicle_type() ],
	];

	$response = wp_remote_post( 'https://apis.tollguru.com/toll/v2/origin-destination-waypoints', [
		'timeout' => 25,
		'headers' => [ 'Content-Type' => 'application/json', 'x-api-key' => $key ],
		'body'    => wp_json_encode( $body ),
	] );

	if ( is_wp_error( $response ) ) {
		if ( $debug !== null ) $debug = [ 'status' => 'wp_error', 'body' => $response->get_error_message() ];
		site_pulse_log( 'mileage_error', 'TollGuru failed: ' . $response->get_error_message() );
		return null;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$raw  = (string) wp_remote_retrieve_body( $response );

	$data  = json_decode( $raw, true );
	$route = is_array( $data ) ? ( $data['routes'][0] ?? null ) : null;
	if ( $debug !== null ) $debug = [
		'status'      => $code,
		'costs'       => is_array( $route ) ? ( $route['costs'] ?? null ) : null,
		'sample_toll' => is_array( $route ) ? ( $route['tolls'][0] ?? null ) : null,
		'body'        => mb_substr( $raw, 0, 800 ),
	];
	if ( $code !== 200 || ! $route ) {
		$err = is_array( $data ) ? ( $data['message'] ?? ( $data['error'] ?? ( 'HTTP ' . $code ) ) ) : ( 'HTTP ' . $code );
		site_pulse_log( 'mileage_error', 'TollGuru error: ' . ( is_string( $err ) ? $err : wp_json_encode( $err ) ) );
		return null;
	}

	$costs = $route['costs'] ?? [];
	// TollGuru returns null/absent costs when a route has no tolls — treat as $0, not failure.
	$tag  = isset( $costs['tag'] )  ? (float) $costs['tag']  : ( isset( $costs['minimumTollCost'] ) ? (float) $costs['minimumTollCost'] : 0.0 );
	$cash = isset( $costs['cash'] ) ? (float) $costs['cash'] : ( isset( $costs['maximumTollCost'] ) ? (float) $costs['maximumTollCost'] : $tag );

	$plazas = is_array( $route['tolls'] ?? null ) ? $route['tolls'] : [];
	$names  = array_filter( array_map( fn( $t ) => $t['name'] ?? null, $plazas ) );

	// Fallback: some responses leave the route-level costs at 0 but carry per-plaza prices.
	// Sum them (covering the field-name variants TollGuru uses) when the totals look empty.
	if ( $tag <= 0 && $cash <= 0 && $plazas ) {
		$sum_tag = 0.0; $sum_cash = 0.0;
		foreach ( $plazas as $p ) {
			$sum_tag  += (float) ( $p['tagCost']  ?? $p['tagPrimaryCost']  ?? $p['tagPrice']  ?? 0 );
			$sum_cash += (float) ( $p['cashCost'] ?? $p['cashPrice']       ?? 0 );
		}
		if ( $sum_tag > 0 || $sum_cash > 0 ) {
			$tag  = $sum_tag;
			$cash = $sum_cash ?: $sum_tag;
		}
	}

	return [
		'tag'            => round( $tag, 2 ),
		'cash'           => round( $cash, 2 ),
		'plaza_sequence' => $names ? wp_json_encode( array_values( $names ) ) : null,
		'plaza_count'    => count( $plazas ),
	];
}

/**
 * Lazy, cached toll cost for a (from → to) leg — the toll analogue of
 * site_pulse_mileage_ensure_distance(). Prices the pair via TollGuru once and caches
 * tag/cash on a directional mileage_toll_routes row (no polyline needed). Returns the
 * cost at the configured basis (tag|cash), or null if it can't be priced (caller leaves
 * the leg pending). One TollGuru call per directional pair, ever.
 */
function site_pulse_mileage_ensure_toll( int $from, int $to ): ?float {
	if ( $from === $to || ! $from || ! $to ) return null;

	global $wpdb;
	$basis = site_pulse_toll_cost_basis();

	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_toll_routes') . "
		 WHERE from_location_id = %d AND to_location_id = %d
		 ORDER BY is_primary DESC, id ASC LIMIT 1",
		$from, $to
	), ARRAY_A );

	// Cache hit: tag/cash already priced for this directional pair.
	if ( $row && ( $row['tag_cost'] !== null || $row['cash_cost'] !== null ) ) {
		$val = $basis === 'tag' ? $row['tag_cost'] : $row['cash_cost'];
		return $val === null ? null : (float) $val;
	}

	$toll = site_pulse_tollguru_compute_toll( $from, $to );
	if ( $toll === null ) return null;

	$now    = current_time( 'mysql' );
	$fields = [
		'tag_cost'           => $toll['tag'],
		'cash_cost'          => $toll['cash'],
		'total_typical_cost' => $toll['cash'],
		'plaza_sequence'     => $toll['plaza_sequence'],
		'plaza_count'        => $toll['plaza_count'],
		'source'             => 'tollguru',
		'toll_computed_at'   => $now,
		'updated_at'         => $now,
	];
	if ( $row ) {
		$wpdb->update( site_pulse_table('mileage_toll_routes'), $fields, [ 'id' => (int) $row['id'] ] );
	} else {
		$wpdb->insert( site_pulse_table('mileage_toll_routes'), array_merge( $fields, [
			'from_location_id' => $from,
			'to_location_id'   => $to,
			'variant_index'    => 1,
			'is_primary'       => 1,
			'created_at'       => $now,
		] ) );
	}

	return $basis === 'tag' ? (float) $toll['tag'] : (float) $toll['cash'];
}


/*--------------------------------------------------------------
# Toll Reconciliation — CSV import + AI matching
#
# The driver uploads their toll-authority statement (NTTA etc.). We parse it,
# keep only the charges on dates the driver actually logged a trip, then have
# Claude cross-reference each day's charges against that day's route — matching
# each toll to a leg, ignoring off-path charges as personal detours, and
# flagging anything that doesn't map cleanly. Review-then-apply: the AI result
# is staged on the transaction rows; nothing hits a leg's reimbursable toll_cost
# until the driver confirms. TollGuru is still priced per matched leg purely as
# an accuracy comparison (toll_estimate), pending its eventual removal.
--------------------------------------------------------------*/

// Strip the Excel formula wrappers NTTA exports wrap cells in — ="..." or
// =Text("01/05/2026 08:15","mm/dd/yyyy"). Returns the first quoted token, which
// is the underlying value in both shapes; otherwise the raw trimmed string.
function site_pulse_toll_csv_clean( string $v ): string {
	$v = trim( $v );
	if ( $v !== '' && $v[0] === '=' ) {
		if ( preg_match( '/"([^"]*)"/', $v, $m ) ) return trim( $m[1] );
		return trim( ltrim( $v, '=' ) );
	}
	return $v;
}

// Parse a toll-authority CSV into normalized transactions. Header-keyword driven
// so other authorities degrade gracefully; tuned for NTTA's column names.
// Returns rows: [ external_id, datetime (Y-m-d H:i:s|null), date (Y-m-d|null),
// road, gantry, amount (abs float), acct ].
/**
 * Convert an .xlsx workbook (raw binary) to CSV text, so the toll upload can accept Excel files without
 * a library/Composer. Reads the first worksheet with ZipArchive + SimpleXML: resolves shared strings,
 * detects date-formatted cells (so Excel serial dates become readable date strings the parser can
 * strtotime()), and emits a properly-quoted CSV. Returns '' if it can't be read (caller errors clearly).
 */
function site_pulse_xlsx_to_csv( string $bin ): string {
	if ( ! class_exists( 'ZipArchive' ) ) return '';
	$tmp = wp_tempnam( 'sp-toll-xlsx' );
	if ( ! $tmp || file_put_contents( $tmp, $bin ) === false ) return '';

	$csv = '';
	$zip = new ZipArchive();
	if ( $zip->open( $tmp ) === true ) {

		// Shared strings (t="s" cells are indices into this table). A string may be a single <t> or
		// several runs <r><t>…</t></r> that must be concatenated.
		$shared = [];
		$ss = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( is_string( $ss ) && $ss !== '' ) {
			$sx = @simplexml_load_string( $ss );
			if ( $sx !== false ) {
				foreach ( $sx->si as $si ) {
					$text = isset( $si->t ) ? (string) $si->t : '';
					if ( isset( $si->r ) ) { $text = ''; foreach ( $si->r as $r ) $text .= (string) $r->t; }
					$shared[] = $text;
				}
			}
		}

		$date_styles = site_pulse_xlsx_date_styles( $zip->getFromName( 'xl/styles.xml' ) );

		// First worksheet — pick the lowest-numbered sheetN.xml (robust to odd sheet naming/order).
		$sheet_name = '';
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$n = $zip->getNameIndex( $i );
			if ( preg_match( '#^xl/worksheets/sheet(\d+)\.xml$#', (string) $n ) ) {
				if ( $sheet_name === '' || strcmp( (string) $n, $sheet_name ) < 0 ) $sheet_name = (string) $n;
			}
		}
		$sheet = $sheet_name !== '' ? $zip->getFromName( $sheet_name ) : $zip->getFromName( 'xl/worksheets/sheet1.xml' );

		if ( is_string( $sheet ) && $sheet !== '' ) {
			$sx = @simplexml_load_string( $sheet );
			if ( $sx !== false && isset( $sx->sheetData ) ) {
				$lines = [];
				foreach ( $sx->sheetData->row as $row ) {
					$cells  = [];
					$max_col = -1;
					foreach ( $row->c as $c ) {
						$col = site_pulse_xlsx_col_index( (string) $c['r'] );
						if ( $col < 0 ) continue;
						$type  = (string) $c['t'];
						$style = (string) $c['s'];
						if ( $type === 's' ) {
							$val = $shared[ (int) $c->v ] ?? '';
						} elseif ( $type === 'inlineStr' ) {
							$val = isset( $c->is->t ) ? (string) $c->is->t : '';
						} elseif ( $type === 'b' ) {
							$val = ( (string) $c->v === '1' ) ? 'TRUE' : 'FALSE';
						} else {
							$raw = isset( $c->v ) ? (string) $c->v : '';
							$val = ( $raw !== '' && $style !== '' && is_numeric( $raw ) && isset( $date_styles[ (int) $style ] ) )
								? site_pulse_xlsx_serial_to_datetime( (float) $raw )
								: $raw;
						}
						$cells[ $col ] = $val;
						if ( $col > $max_col ) $max_col = $col;
					}
					$line = [];
					for ( $i = 0; $i <= $max_col; $i++ ) {
						$v = (string) ( $cells[ $i ] ?? '' );
						$line[] = preg_match( '/["\',\r\n]/', $v ) ? '"' . str_replace( '"', '""', $v ) . '"' : $v;
					}
					$lines[] = implode( ',', $line );
				}
				$csv = implode( "\n", $lines );
			}
		}
		$zip->close();
	}
	@unlink( $tmp );
	return $csv;
}

// 0-based column index from a cell ref like "B7" (B → 1) or "AA10" (AA → 26). -1 if unparseable.
function site_pulse_xlsx_col_index( string $ref ): int {
	if ( ! preg_match( '/^([A-Za-z]+)/', $ref, $m ) ) return -1;
	$letters = strtoupper( $m[1] );
	$n = 0;
	for ( $i = 0, $len = strlen( $letters ); $i < $len; $i++ ) {
		$n = $n * 26 + ( ord( $letters[ $i ] ) - 64 );
	}
	return $n - 1;
}

// Excel serial date/time → "Y-m-d H:i:s". Serial 25569 = 1970-01-01, so shift to a Unix timestamp.
function site_pulse_xlsx_serial_to_datetime( float $serial ): string {
	$unix = (int) round( ( $serial - 25569 ) * 86400 );
	return gmdate( 'Y-m-d H:i:s', $unix );
}

// Map cell-style index → true when that style is a date/time number format, so numeric date serials get
// formatted (not left as raw numbers strtotime can't read). Covers Excel's built-in date formats
// (numFmtId 14-22, 45-47) and any custom numFmt whose format code contains date/time tokens.
function site_pulse_xlsx_date_styles( $styles_xml ): array {
	$out = [];
	if ( ! is_string( $styles_xml ) || $styles_xml === '' ) return $out;
	$sx = @simplexml_load_string( $styles_xml );
	if ( $sx === false ) return $out;

	$builtin_date = array_merge( range( 14, 22 ), [ 45, 46, 47 ] );
	$custom_date  = []; // custom numFmtId => is-date
	if ( isset( $sx->numFmts ) ) {
		foreach ( $sx->numFmts->numFmt as $nf ) {
			$id   = (int) $nf['numFmtId'];
			$code = strtolower( (string) $nf['formatCode'] );
			// Strip color/quoted literals, then look for date/time tokens.
			$code = preg_replace( '/\[[^\]]*\]|"[^"]*"/', '', $code );
			$custom_date[ $id ] = (bool) preg_match( '/[dmyhs]/', $code ) && ! preg_match( '/^[#0.,%\s()\-]+$/', $code );
		}
	}

	if ( isset( $sx->cellXfs ) ) {
		$idx = 0;
		foreach ( $sx->cellXfs->xf as $xf ) {
			$fmt = (int) $xf['numFmtId'];
			if ( in_array( $fmt, $builtin_date, true ) || ! empty( $custom_date[ $fmt ] ) ) $out[ $idx ] = true;
			$idx++;
		}
	}
	return $out;
}

function site_pulse_parse_toll_csv( string $csv, ?int &$skipped = null, ?int &$dupes = null ): array {
	$skipped = 0; // count of obviously-bogus rows auto-expelled (see ceiling check below)
	$dupes   = 0; // count of exact-duplicate rows collapsed
	$csv = str_replace( [ "\r\n", "\r" ], "\n", $csv );

	// CRITICAL: NTTA/Excel exports wrap cells in spreadsheet formulas that CONTAIN COMMAS —
	// =Text("01/07/2026 10:28:35","mm/dd/yyyy hh:mm:ss") and ="0003826043". If we tokenized
	// on commas first, those internal commas split one cell into several and shifted every
	// later column, so the amount slot landed on the wrong value (a tag/reference number like
	// 598602) and one transaction smeared across multiple junk rows. Neutralize the wrappers
	// to plain quoted fields BEFORE parsing so the commas inside them are protected.
	$csv = preg_replace( '/=Text\(\s*"((?:[^"]|"")*)"\s*(?:,\s*"(?:[^"]|"")*"\s*)?\)/i', '"$1"', $csv ); // =Text("X","fmt") | =Text("X") → "X"
	$csv = preg_replace( '/="((?:[^"]|"")*)"/', '"$1"', $csv );                                          // ="X" → "X"

	// Parse the WHOLE blob with fgetcsv (in-memory stream) so quoted commas and any embedded
	// newlines inside quotes are handled correctly — naive line-by-line splitting is what
	// fragmented records and shifted columns.
	$records = [];
	$fh = fopen( 'php://temp', 'r+' );
	if ( $fh ) {
		fwrite( $fh, $csv );
		rewind( $fh );
		while ( ( $rec = fgetcsv( $fh, 0, ',', '"', '' ) ) !== false ) {
			if ( $rec === [ null ] ) continue; // blank line
			$records[] = $rec;
		}
		fclose( $fh );
	}
	if ( count( $records ) < 2 ) return [];

	// Header row = first record that names an amount column plus a date/transaction column.
	$header_idx = 0;
	foreach ( $records as $i => $rec ) {
		$low = strtolower( implode( ' ', array_map( 'strval', $rec ) ) );
		if ( strpos( $low, 'amount' ) !== false && ( strpos( $low, 'date' ) !== false || strpos( $low, 'time' ) !== false || strpos( $low, 'transaction' ) !== false ) ) {
			$header_idx = $i;
			break;
		}
	}

	$headers = array_map( fn( $h ) => strtolower( site_pulse_toll_csv_clean( (string) $h ) ), $records[ $header_idx ] );

	// Find a column by header text. $needles = substrings that qualify a column;
	// $exclude = substrings that DISqualify it (checked first), so a look-alike like
	// "Toll Tag ID" or "Account Balance" can never win a slot it shouldn't.
	$find = function( array $needles, array $exclude = [] ) use ( $headers ): int {
		foreach ( $headers as $idx => $h ) {
			foreach ( $exclude as $x ) { if ( $x !== '' && strpos( $h, $x ) !== false ) continue 2; }
			foreach ( $needles as $n ) { if ( strpos( $h, $n ) !== false ) return $idx; }
		}
		return -1;
	};
	// Match an exact header name (after normalize) — used where a substring match is risky.
	$find_exact = function( array $names ) use ( $headers ): int {
		foreach ( $headers as $idx => $h ) { if ( in_array( $h, $names, true ) ) return $idx; }
		return -1;
	};

	// Prefer the "Entry" date/time over "Posted".
	$col_dt = -1;
	foreach ( $headers as $idx => $h ) { if ( strpos( $h, 'entry' ) !== false && ( strpos( $h, 'date' ) !== false || strpos( $h, 'time' ) !== false ) ) { $col_dt = $idx; break; } }
	if ( $col_dt < 0 ) $col_dt = $find( [ 'date', 'time' ] );

	// Amount: the column the toll dollar value lives in. This is the one that bit us —
	// "Toll Tag ID" contains "toll", so keyword-matching "toll" grabbed the wrong column.
	// Match explicit money-column names first; on the fallback, exclude tag/account/plate/
	// balance/number/id columns so only a real amount column qualifies.
	$col_amt = $find_exact( [ 'transaction amount', 'toll amount', 'amount', 'amount ($)', 'charge amount', 'fee', 'toll', 'charge' ] );
	if ( $col_amt < 0 ) $col_amt = $find( [ 'amount', 'amt' ], [ 'tag', 'account', 'plate', 'license', 'balance', 'number', ' id', 'id ' ] );

	$col_id    = $find( [ 'transaction id', 'transaction number', 'reference', 'txn', 'trip id' ] );
	$col_road  = $find( [ 'road', 'highway', 'tollway', 'facility', 'route' ], [ 'date', 'time' ] );
	// Location/gantry: exclude any date/time column. NTTA has "Transaction Exit Date/Time",
	// which contains "exit" — a generic 'exit' keyword wrongly grabbed that timestamp column
	// and showed a date where the gantry should be. "location"/"gantry"/"plaza" + the
	// date/time exclusion pins it to the real Location column.
	$col_plaza = $find( [ 'location', 'gantry', 'plaza' ], [ 'date', 'time' ] );
	$col_acct  = $find( [ 'plate', 'license', 'tag', 'account' ], [ 'date', 'time' ] );

	// A single toll is a few dollars. Some exports interleave auxiliary/summary rows
	// (e.g. the tag/account number landing in the amount column), which surface as a
	// constant nonsense charge like $598,602 with no real plaza. Auto-expel anything
	// non-positive or above this ceiling so drivers never have to reject it by hand.
	$max_sane_toll = (float) site_pulse_get_setting( 'toll_max_sane', '100' );
	if ( $max_sane_toll <= 0 ) $max_sane_toll = 100.0;

	$rows = [];
	$seen = []; // dedupe keys of rows already kept, so exact repeats are dropped
	for ( $i = $header_idx + 1; $i < count( $records ); $i++ ) {
		$cells = $records[ $i ];
		$get   = fn( $c ) => ( $c >= 0 && isset( $cells[ $c ] ) ) ? site_pulse_toll_csv_clean( (string) $cells[ $c ] ) : '';

		$dt_raw = $get( $col_dt );
		$ts     = $dt_raw !== '' ? strtotime( $dt_raw ) : false;
		if ( $ts === false ) continue; // no usable date → can't bucket it to a day

		$amt_raw = $get( $col_amt );
		$amount  = abs( (float) preg_replace( '/[^0-9.\-]/', '', $amt_raw ) );
		if ( $amount <= 0 || $amount > $max_sane_toll ) { $skipped++; continue; } // obviously bogus → drop

		$external_id = $get( $col_id );
		$road        = $get( $col_road );
		$gantry      = $get( $col_plaza );
		$acct        = $get( $col_acct );

		// Exact duplicate? Same transaction id (if the export gives one), else identical
		// timestamp + road + gantry + amount + account. You can't pass one gantry twice in
		// the same second, so these are export artifacts — collapse to one, silently.
		$key = $external_id !== ''
			? 'id:' . $external_id
			: implode( '|', [ date( 'Y-m-d H:i:s', $ts ), $road, $gantry, number_format( $amount, 2, '.', '' ), $acct ] );
		if ( isset( $seen[ $key ] ) ) { $dupes++; continue; }
		$seen[ $key ] = true;

		// Preserve the statement's wall-clock date/time exactly as written (no timezone
		// conversion) — date() round-trips the strtotime() result in the same TZ, so a
		// late-night toll never slips to the wrong calendar day the way gmdate() could.
		$rows[] = [
			'external_id' => $external_id,
			'datetime'    => date( 'Y-m-d H:i:s', $ts ),
			'date'        => date( 'Y-m-d', $ts ),
			'road'        => $road,
			'gantry'      => $gantry,
			'amount'      => $amount,
			'acct'        => $acct,
		];
	}
	return $rows;
}

// Build the review payload for one day's entry directly from the staged transaction
// rows + legs, so the review screen and the apply step always agree. Includes the
// live TollGuru estimate per matched leg (cached) for the accuracy comparison.
function site_pulse_toll_day_proposal( int $entry_id, int $user_id ): array {
	global $wpdb;

	$entry = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, entry_date FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d AND user_id = %d",
		$entry_id, $user_id
	), ARRAY_A );
	if ( ! $entry ) return [];

	$legs = $wpdb->get_results( $wpdb->prepare(
		"SELECT l.id, l.leg_order, l.miles, lf.name AS from_name, lt.name AS to_name,
		        l.from_location_id, l.to_location_id
		 FROM " . site_pulse_table('mileage_legs') . " l
		 LEFT JOIN " . site_pulse_table('mileage_locations') . " lf ON lf.id = l.from_location_id
		 LEFT JOIN " . site_pulse_table('mileage_locations') . " lt ON lt.id = l.to_location_id
		 WHERE l.entry_id = %d ORDER BY l.leg_order ASC",
		$entry_id
	), ARRAY_A ) ?: [];

	$txns = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, txn_external_id, txn_datetime, road, gantry, amount, allocation_status, allocation_leg_id, allocation_note
		 FROM " . site_pulse_table('mileage_toll_transactions') . "
		 WHERE user_id = %d AND allocation_entry_id = %d
		   AND allocation_status != 'no_trip'
		 ORDER BY txn_datetime ASC, id ASC",
		$user_id, $entry_id
	), ARRAY_A ) ?: [];

	$by_leg = [];
	foreach ( $txns as $t ) {
		if ( $t['allocation_status'] === 'proposed_matched' || $t['allocation_status'] === 'matched' ) {
			$by_leg[ (int) $t['allocation_leg_id'] ][] = $t;
		}
	}

	$leg_out = [];
	$matched_total = 0.0;
	foreach ( $legs as $leg ) {
		$lid    = (int) $leg['id'];
		$mtxns  = $by_leg[ $lid ] ?? [];
		if ( ! $mtxns ) continue; // only show legs that got a toll
		$ltotal = 0.0;
		foreach ( $mtxns as $mt ) $ltotal += (float) $mt['amount'];
		$matched_total += $ltotal;
		$estimate = site_pulse_mileage_ensure_toll( (int) $leg['from_location_id'], (int) $leg['to_location_id'] );
		$leg_out[] = [
			'leg_id'       => $lid,
			'leg_order'    => (int) $leg['leg_order'],
			'from_name'    => $leg['from_name'],
			'to_name'      => $leg['to_name'],
			'miles'        => $leg['miles'] !== null ? (float) $leg['miles'] : null,
			'transactions' => array_map( fn( $t ) => [
				'id'       => (int) $t['id'],
				'datetime' => $t['txn_datetime'],
				'road'     => $t['road'],
				'gantry'   => $t['gantry'],
				'amount'   => (float) $t['amount'],
			], $mtxns ),
			'leg_total'    => round( $ltotal, 2 ),
			'estimate'     => $estimate === null ? null : round( $estimate, 2 ),
		];
	}

	$excluded = $ambiguous = [];
	foreach ( $txns as $t ) {
		$status = $t['allocation_status'];
		if ( $status === 'proposed_matched' || $status === 'matched' ) continue;
		$row = [
			'id'       => (int) $t['id'],
			'datetime' => $t['txn_datetime'],
			'road'     => $t['road'],
			'gantry'   => $t['gantry'],
			'amount'   => (float) $t['amount'],
			'reason'   => $t['allocation_note'],
		];
		if ( $status === 'proposed_ambiguous' ) $ambiguous[] = $row;
		else $excluded[] = $row; // proposed_excluded / unprocessed / excluded
	}

	// Every leg, for the review screen's "assign this charge to…" dropdown.
	$all_legs = array_map( fn( $l ) => [
		'leg_id'    => (int) $l['id'],
		'leg_order' => (int) $l['leg_order'],
		'label'     => $l['from_name'] . ' → ' . $l['to_name'],
	], $legs );

	return [
		'entry_id'      => $entry_id,
		'date'          => $entry['entry_date'],
		'legs'          => $leg_out,
		'all_legs'      => $all_legs,
		'excluded'      => $excluded,
		'ambiguous'     => $ambiguous,
		'matched_total' => round( $matched_total, 2 ),
	];
}

add_action( 'wp_ajax_site_pulse_upload_toll_csv', 'site_pulse_ajax_upload_toll_csv' );
function site_pulse_ajax_upload_toll_csv(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	if ( ! site_pulse_user_can( $user_id, 'submit_mileage' ) && ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$csv      = (string) wp_unslash( $_POST['csv'] ?? '' );
	$xlsx_b64 = (string) wp_unslash( $_POST['xlsx_base64'] ?? '' );
	$filename = sanitize_text_field( wp_unslash( $_POST['filename'] ?? '' ) );

	// CSV or XLSX only — nothing else. The client detects the format by CONTENT (an .xlsx is a ZIP) and
	// sends xlsx_base64 for a workbook, else the raw text as csv. XLSX is converted to CSV rows here so
	// the same parser runs; a non-CSV, non-xlsx binary (e.g. old .xls or a PDF) is rejected below.
	if ( $xlsx_b64 !== '' ) {
		if ( ( $p = strpos( $xlsx_b64, 'base64,' ) ) !== false ) $xlsx_b64 = substr( $xlsx_b64, $p + 7 );
		$bin = base64_decode( $xlsx_b64, true );
		if ( $bin === false || $bin === '' ) wp_send_json_error( [ 'message' => 'No file received.' ] );
		$csv = site_pulse_xlsx_to_csv( $bin );
		if ( trim( $csv ) === '' ) {
			wp_send_json_error( [ 'message' => "Couldn't read any rows from that Excel file. Make sure it's the toll statement, or export it as CSV and try again." ] );
		}
	} else {
		if ( trim( $csv ) === '' ) wp_send_json_error( [ 'message' => 'No file received.' ] );
		if ( strpos( $csv, "\0" ) !== false ) {
			wp_send_json_error( [ 'message' => "That file isn't a plain CSV or .xlsx (an old .xls, PDF, or image won't work). In your toll account, export as CSV — or open it in Excel and Save As .xlsx — then try again." ] );
		}
	}

	$skipped_invalid = 0;
	$skipped_dupes   = 0;
	$rows = site_pulse_parse_toll_csv( $csv, $skipped_invalid, $skipped_dupes );
	if ( ! $rows ) wp_send_json_error( [ 'message' => "Couldn't find any toll transactions in that file. Make sure it's the CSV export from your toll account." ] );

	$dates = array_values( array_unique( array_column( $rows, 'date' ) ) );
	sort( $dates );

	global $wpdb;

	// Which of those dates does this driver actually have a logged trip for?
	$ph      = implode( ',', array_fill( 0, count( $dates ), '%s' ) );
	$entries = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, entry_date FROM " . site_pulse_table('mileage_entries') . "
		 WHERE user_id = %d AND entry_date IN ( $ph )",
		array_merge( [ $user_id ], $dates )
	), ARRAY_A ) ?: [];
	$entry_by_date = [];
	foreach ( $entries as $e ) $entry_by_date[ $e['entry_date'] ] = (int) $e['id'];

	$now = current_time( 'mysql' );

	// Fresh start: clear this driver's prior UN-APPLIED toll rows before importing the new
	// file, so re-uploading is a clean reset instead of piling new transactions on top of old
	// ones. (Reconcile/"Re-run" only re-reads stored rows — it never re-parses the CSV — so
	// without this, garbage from an earlier broken-parser upload lingers forever.) Rows already
	// 'matched' (applied to a leg) are kept so we don't wipe reconciled history.
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM " . site_pulse_table('mileage_toll_transactions') . "
		 WHERE user_id = %d AND allocation_status != 'matched'",
		$user_id
	) );

	$wpdb->insert( site_pulse_table('mileage_toll_bills'), [
		'user_id'      => $user_id,
		'period_start' => $dates[0],
		'period_end'   => end( $dates ),
		'file_name'    => $filename,
		'txn_count'    => count( $rows ),
		'status'       => 'pending_review',
		'created_at'   => $now,
		'updated_at'   => $now,
	] );
	$bill_id = (int) $wpdb->insert_id;

	// Which of these logged days were ALREADY reconciled + applied in a prior session?
	// 'matched' rows survive the delete above, so a day with any matched toll is "done".
	// We keep that result and DON'T re-import its charges (no duplicates, no asking the
	// driver to redo it) — it surfaces as a done day with Review / Re-analyze.
	$applied = [];
	if ( $entry_by_date ) {
		$eids = array_values( $entry_by_date );
		$ph2  = implode( ',', array_fill( 0, count( $eids ), '%d' ) );
		$applied_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT allocation_entry_id FROM " . site_pulse_table('mileage_toll_transactions') . "
			 WHERE user_id = %d AND allocation_status = 'matched' AND allocation_entry_id IN ( $ph2 )",
			array_merge( [ $user_id ], $eids )
		) );
		foreach ( $applied_ids as $aid ) $applied[ (int) $aid ] = true;
	}

	$ignored = 0;
	$no_trip = []; // charges on days with no logged trip — listed back to the driver so they can spot a forgotten trip
	foreach ( $rows as $r ) {
		$eid = $entry_by_date[ $r['date'] ] ?? 0;
		if ( $eid && isset( $applied[ $eid ] ) ) continue; // day already applied — keep it, don't duplicate
		$status = $eid ? 'unprocessed' : 'no_trip';
		if ( ! $eid ) {
			$ignored++;
			$no_trip[] = [
				'date'     => $r['date'],
				'datetime' => $r['datetime'],
				'road'     => $r['road'],
				'gantry'   => $r['gantry'],
				'amount'   => round( (float) $r['amount'], 2 ),
			];
		}
		$wpdb->insert( site_pulse_table('mileage_toll_transactions'), [
			'bill_id'             => $bill_id,
			'user_id'             => $user_id,
			'txn_external_id'     => $r['external_id'],
			'txn_datetime'        => $r['datetime'],
			'road'                => $r['road'],
			'gantry'              => $r['gantry'],
			'internal_code_prefix'=> $r['acct'],
			'amount'              => $r['amount'],
			'allocation_status'   => $status,
			'allocation_entry_id' => $eid ?: null,
			'created_at'          => $now,
			'updated_at'          => $now,
		] );
	}

	// Day list: already-applied days are marked done (with their stored total); the rest
	// are pending analysis.
	$days = [];
	foreach ( $entry_by_date as $date => $eid ) {
		if ( isset( $applied[ $eid ] ) ) {
			$tt = (float) $wpdb->get_var( $wpdb->prepare(
				"SELECT total_tolls FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d", $eid ) );
			$mc = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM " . site_pulse_table('mileage_toll_transactions') . " WHERE allocation_entry_id = %d AND allocation_status = 'matched'", $eid ) );
			$days[] = [ 'entry_id' => $eid, 'date' => $date, 'txn_count' => $mc, 'applied' => true, 'total_tolls' => round( $tt, 2 ) ];
		} else {
			$cnt = 0;
			foreach ( $rows as $r ) if ( $r['date'] === $date ) $cnt++;
			if ( $cnt > 0 ) $days[] = [ 'entry_id' => $eid, 'date' => $date, 'txn_count' => $cnt, 'applied' => false, 'total_tolls' => 0 ];
		}
	}
	usort( $days, fn( $a, $b ) => strcmp( $a['date'], $b['date'] ) );

	wp_send_json_success( [
		'bill_id'         => $bill_id,
		'days'            => $days,
		'ignored_count'   => $ignored,
		'no_trip'         => $no_trip, // in CSV order; the JS sorts by date/time
		'skipped_invalid' => $skipped_invalid,
		'skipped_dupes'   => $skipped_dupes,
		'total_txns'      => count( $rows ),
	] );
}

// Read-only: return the already-stored allocation for a day (no AI call) so the driver can
// "Review" what was found/applied without spending an API call re-analyzing.
add_action( 'wp_ajax_site_pulse_get_toll_day', 'site_pulse_ajax_get_toll_day' );
function site_pulse_ajax_get_toll_day(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id  = site_pulse_effective_user_id();
	$entry_id = (int) ( $_POST['entry_id'] ?? 0 );
	if ( ! site_pulse_user_can( $user_id, 'submit_mileage' ) && ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}
	$proposal = site_pulse_toll_day_proposal( $entry_id, $user_id );
	if ( ! $proposal ) wp_send_json_error( [ 'message' => 'Trip not found.' ] );
	wp_send_json_success( $proposal );
}

add_action( 'wp_ajax_site_pulse_reconcile_toll_day', 'site_pulse_ajax_reconcile_toll_day' );
function site_pulse_ajax_reconcile_toll_day(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id  = site_pulse_effective_user_id();
	$entry_id = (int) ( $_POST['entry_id'] ?? 0 );
	if ( ! site_pulse_user_can( $user_id, 'submit_mileage' ) && ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}
	if ( ! site_pulse_get_api_key() ) {
		wp_send_json_error( [ 'message' => 'No Claude API key is configured for this site, so AI toll matching is unavailable. Add one in Site Settings.' ] );
	}

	global $wpdb;
	$entry = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, entry_date FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d AND user_id = %d",
		$entry_id, $user_id
	), ARRAY_A );
	if ( ! $entry ) wp_send_json_error( [ 'message' => 'Trip not found.' ] );

	$legs = $wpdb->get_results( $wpdb->prepare(
		"SELECT l.id, l.leg_order, l.miles, lf.name AS from_name, lf.address AS from_addr, lf.lat AS from_lat, lf.lng AS from_lng,
		        lt.name AS to_name, lt.address AS to_addr, lt.lat AS to_lat, lt.lng AS to_lng
		 FROM " . site_pulse_table('mileage_legs') . " l
		 LEFT JOIN " . site_pulse_table('mileage_locations') . " lf ON lf.id = l.from_location_id
		 LEFT JOIN " . site_pulse_table('mileage_locations') . " lt ON lt.id = l.to_location_id
		 WHERE l.entry_id = %d ORDER BY l.leg_order ASC",
		$entry_id
	), ARRAY_A ) ?: [];
	if ( ! $legs ) wp_send_json_error( [ 'message' => 'This trip has no route legs to match against.' ] );

	// Re-runnable: reconcile considers every charge for this day (even ones a previous
	// pass matched or excluded), so "Review again" after applying works.
	$txns = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, txn_datetime, road, gantry, amount, internal_code_prefix
		 FROM " . site_pulse_table('mileage_toll_transactions') . "
		 WHERE user_id = %d AND allocation_entry_id = %d AND allocation_status != 'no_trip'
		 ORDER BY txn_datetime ASC, id ASC",
		$user_id, $entry_id
	), ARRAY_A ) ?: [];
	if ( ! $txns ) wp_send_json_error( [ 'message' => 'No toll charges for this day.' ] );

	// Build the route + charges text for the model.
	$leg_by_order = [];
	$route_txt = '';
	foreach ( $legs as $leg ) {
		$leg_by_order[ (int) $leg['leg_order'] ] = (int) $leg['id'];
		$from = $leg['from_name'] . ( $leg['from_addr'] ? ' — ' . $leg['from_addr'] : '' );
		$to   = $leg['to_name']   . ( $leg['to_addr']   ? ' — ' . $leg['to_addr']   : '' );
		$flat = ( $leg['from_lat'] !== null && $leg['from_lng'] !== null ) ? " [{$leg['from_lat']},{$leg['from_lng']}]" : '';
		$tlat = ( $leg['to_lat']   !== null && $leg['to_lng']   !== null ) ? " [{$leg['to_lat']},{$leg['to_lng']}]"   : '';
		$miles = $leg['miles'] !== null ? ' (' . (float) $leg['miles'] . ' mi)' : '';
		$route_txt .= "Leg {$leg['leg_order']}: {$from}{$flat}  ->  {$to}{$tlat}{$miles}\n";
	}
	$txn_txt = '';
	foreach ( $txns as $t ) {
		$txn_txt .= "ID {$t['id']} | {$t['txn_datetime']} | road: {$t['road']} | gantry: {$t['gantry']} | \$" . number_format( (float) $t['amount'], 2 ) . " | acct: {$t['internal_code_prefix']}\n";
	}

	$system = "You are reconciling a driver's toll charges against the route they drove that day. Cross-reference each toll charge against the route.\n"
		. "1. Match each toll charge to a specific leg of the trip based on the gantry location, tollway/road, and timestamp.\n"
		. "2. Do not assume a trip uses tolls in both directions. A driver may take a tolled route one way and a non-tolled (free) route the other, so a leg with no tolls is normal — do not treat a missing outbound or missing return as a problem to explain, and do not flag charges as out-of-sequence merely because the opposite leg has no tolls to mirror them against.\n"
		. "3. Flag any charge that doesn't map cleanly to the route — anything off-geography, out of sequence in the timeline, sitting in an unexplained time gap, or carrying a different transaction/account ID than the rest.\n"
		. "4. Total only the tolls that belong to this trip. Report excluded charges separately with the reason each was excluded.\n"
		. "5. Do not force a charge to fit by inventing an explanation for it. Equally, do not invent a problem where none exists — a one-way-only toll pattern is expected, not suspect. If something is genuinely ambiguous, list it as ambiguous rather than including or excluding it silently.\n\n"
		. "Respond with ONLY a JSON object — no prose, no markdown code fences — in exactly this shape:\n"
		. '{"legs":[{"leg_order":<int>,"transaction_ids":[<int>,...]}],"excluded":[{"transaction_id":<int>,"reason":"<short reason>"}],"ambiguous":[{"transaction_id":<int>,"reason":"<short reason>"}]}' . "\n"
		. "Only include legs that have at least one matched charge. Use the exact ID numbers given. Every charge must appear exactly once across legs, excluded, or ambiguous.";

	$prompt = "ROUTE FOR " . $entry['entry_date'] . ":\n" . $route_txt . "\nTOLL CHARGES:\n" . $txn_txt;

	$ai_debug = null;
	$raw = site_pulse_call_claude( $prompt, $system, [ 'max_tokens' => 4096, 'timeout' => 60 ], $ai_debug );
	if ( $raw === null ) {
		$detail = $ai_debug ? ' (' . $ai_debug . ')' : '';
		wp_send_json_error( [ 'message' => 'The AI matching service did not respond' . $detail . '. Try again in a moment.' ] );
	}

	// Tolerant JSON parse: strip code fences / surrounding prose.
	$json = trim( $raw );
	$json = preg_replace( '/^```(?:json)?|```$/m', '', $json );
	if ( preg_match( '/\{.*\}/s', $json, $m ) ) $json = $m[0];
	$result = json_decode( $json, true );
	if ( ! is_array( $result ) ) {
		site_pulse_log( 'toll_error', 'Toll reconcile: unparseable AI response', [ 'raw' => $raw ] );
		wp_send_json_error( [ 'message' => 'The AI returned an unexpected response. Try again.' ] );
	}

	$valid_ids = array_map( fn( $t ) => (int) $t['id'], $txns );
	$now       = current_time( 'mysql' );

	// Reset this day's staging so a re-run starts clean (matched/excluded included).
	$wpdb->query( $wpdb->prepare(
		"UPDATE " . site_pulse_table('mileage_toll_transactions') . "
		 SET allocation_status = 'unprocessed', allocation_leg_id = NULL, allocation_note = NULL, updated_at = %s
		 WHERE user_id = %d AND allocation_entry_id = %d AND allocation_status != 'no_trip'",
		$now, $user_id, $entry_id
	) );

	$stage = function( int $txn_id, string $status, ?int $leg_id, string $note ) use ( $wpdb, $user_id, $entry_id, $valid_ids, $now ) {
		if ( ! in_array( $txn_id, $valid_ids, true ) ) return;
		$wpdb->update( site_pulse_table('mileage_toll_transactions'),
			[ 'allocation_status' => $status, 'allocation_leg_id' => $leg_id, 'allocation_note' => $note, 'updated_at' => $now ],
			[ 'id' => $txn_id, 'user_id' => $user_id, 'allocation_entry_id' => $entry_id ]
		);
	};

	foreach ( $result['legs'] ?? [] as $leg ) {
		$lid = $leg_by_order[ (int) ( $leg['leg_order'] ?? 0 ) ] ?? null;
		if ( ! $lid ) continue;
		foreach ( (array) ( $leg['transaction_ids'] ?? [] ) as $tid ) {
			$stage( (int) $tid, 'proposed_matched', $lid, '' );
		}
	}
	foreach ( $result['excluded'] ?? [] as $ex ) {
		$stage( (int) ( $ex['transaction_id'] ?? 0 ), 'proposed_excluded', null, sanitize_text_field( $ex['reason'] ?? '' ) );
	}
	foreach ( $result['ambiguous'] ?? [] as $am ) {
		$stage( (int) ( $am['transaction_id'] ?? 0 ), 'proposed_ambiguous', null, sanitize_text_field( $am['reason'] ?? '' ) );
	}
	// Any charge the model didn't address → surface it rather than silently dropping it.
	$wpdb->query( $wpdb->prepare(
		"UPDATE " . site_pulse_table('mileage_toll_transactions') . "
		 SET allocation_status = 'proposed_ambiguous', allocation_note = 'Not addressed by AI — review manually', updated_at = %s
		 WHERE user_id = %d AND allocation_entry_id = %d AND allocation_status = 'unprocessed'",
		$now, $user_id, $entry_id
	) );

	wp_send_json_success( site_pulse_toll_day_proposal( $entry_id, $user_id ) );
}

add_action( 'wp_ajax_site_pulse_apply_toll_day', 'site_pulse_ajax_apply_toll_day' );
function site_pulse_ajax_apply_toll_day(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id  = site_pulse_effective_user_id();
	$entry_id = (int) ( $_POST['entry_id'] ?? 0 );
	if ( ! site_pulse_user_can( $user_id, 'submit_mileage' ) && ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	global $wpdb;
	$entry = $wpdb->get_row( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d AND user_id = %d",
		$entry_id, $user_id
	), ARRAY_A );
	if ( ! $entry ) wp_send_json_error( [ 'message' => 'Trip not found.' ] );

	$now = current_time( 'mysql' );

	// Optional driver overrides from the review screen: a list of { id, status, leg_id }.
	// status is 'matched' or 'excluded'; leg_id required when matched.
	$decisions_raw = wp_unslash( $_POST['decisions'] ?? '' );
	$decisions     = is_string( $decisions_raw ) && $decisions_raw !== '' ? json_decode( $decisions_raw, true ) : [];
	if ( is_array( $decisions ) ) {
		foreach ( $decisions as $d ) {
			$tid = (int) ( $d['id'] ?? 0 );
			if ( ! $tid ) continue;
			$status = ( ( $d['status'] ?? '' ) === 'matched' ) ? 'proposed_matched' : 'proposed_excluded';
			$leg_id = $status === 'proposed_matched' ? ( (int) ( $d['leg_id'] ?? 0 ) ?: null ) : null;
			$wpdb->update( site_pulse_table('mileage_toll_transactions'),
				[ 'allocation_status' => $status, 'allocation_leg_id' => $leg_id, 'updated_at' => $now ],
				[ 'id' => $tid, 'user_id' => $user_id, 'allocation_entry_id' => $entry_id ]
			);
		}
	}

	// Finalize: proposed_matched → matched, everything else for this day → excluded.
	$wpdb->query( $wpdb->prepare(
		"UPDATE " . site_pulse_table('mileage_toll_transactions') . "
		 SET allocation_status = 'matched', updated_at = %s
		 WHERE user_id = %d AND allocation_entry_id = %d AND allocation_status = 'proposed_matched'",
		$now, $user_id, $entry_id
	) );
	$wpdb->query( $wpdb->prepare(
		"UPDATE " . site_pulse_table('mileage_toll_transactions') . "
		 SET allocation_status = 'excluded', allocation_leg_id = NULL, updated_at = %s
		 WHERE user_id = %d AND allocation_entry_id = %d AND allocation_status IN ( 'proposed_excluded', 'proposed_ambiguous', 'unprocessed' )",
		$now, $user_id, $entry_id
	) );

	// Write the reimbursable toll per leg (CSV actual) + the TollGuru comparison estimate.
	$legs = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, from_location_id, to_location_id FROM " . site_pulse_table('mileage_legs') . " WHERE entry_id = %d",
		$entry_id
	), ARRAY_A ) ?: [];
	foreach ( $legs as $leg ) {
		$lid = (int) $leg['id'];
		$sum = $wpdb->get_var( $wpdb->prepare(
			"SELECT SUM(amount) FROM " . site_pulse_table('mileage_toll_transactions') . "
			 WHERE allocation_leg_id = %d AND allocation_status = 'matched'",
			$lid
		) );
		if ( $sum !== null ) {
			$estimate = site_pulse_mileage_ensure_toll( (int) $leg['from_location_id'], (int) $leg['to_location_id'] );
			$wpdb->update( site_pulse_table('mileage_legs'),
				[ 'has_toll' => 1, 'toll_cost' => round( (float) $sum, 2 ), 'toll_estimate' => $estimate === null ? null : round( $estimate, 2 ) ],
				[ 'id' => $lid ]
			);
		} else {
			$wpdb->update( site_pulse_table('mileage_legs'),
				[ 'has_toll' => 0, 'toll_cost' => null, 'toll_estimate' => null ],
				[ 'id' => $lid ]
			);
		}
	}

	site_pulse_mileage_recalc_entry( $entry_id );

	$total_tolls = (float) $wpdb->get_var( $wpdb->prepare(
		"SELECT total_tolls FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d", $entry_id
	) );

	wp_send_json_success( [ 'entry_id' => $entry_id, 'total_tolls' => round( $total_tolls, 2 ) ] );
}


/*--------------------------------------------------------------
# Mileage — Manager AJAX
--------------------------------------------------------------*/

// Optional per-type marker images for the map (empty = fall back to the colored dot). Keyed by
// the same buckets the map colors by: home / restaurant / vendor / office / other.
function site_pulse_mileage_marker_icons(): array {
	$out = [];
	foreach ( [ 'home', 'restaurant', 'vendor', 'office', 'other' ] as $t ) {
		$out[ $t ] = (string) site_pulse_get_setting( 'mileage_marker_' . $t, '' );
	}
	return $out;
}

add_action( 'wp_ajax_site_pulse_get_mileage_locations', 'site_pulse_ajax_get_mileage_locations' );
function site_pulse_ajax_get_mileage_locations(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$home_id = site_pulse_user_home_location_id( $user_id );

	global $wpdb;
	// Most home bases are shared stores (no privacy concern). Locations flagged is_private
	// are restricted: a work-from-home driver's residence, or a personal destination a driver
	// saved without sharing it globally. Show those to their owner only — the driver they're
	// the home base for, or whoever created the personal destination — never to other drivers.
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, name, address, lat, lng, location_type, is_private, category, code, is_business, is_active, pinned_purposes, marker_icon, status, created_by
		 FROM " . site_pulse_table('mileage_locations') . "
		 WHERE ( status = 'approved' OR ( status = 'pending' AND created_by = %d ) )
		   AND is_active = 1
		   AND ( is_private = 0 OR id = %d OR created_by = %d )
		 ORDER BY status DESC, location_type, name",
		$user_id, $home_id, $user_id
	), ARRAY_A ) ?: [];

	// "Charge To" options: every Home Base (store) that has a Location # set, so a driver can
	// bill each leg to a specific store. The client also appends a fixed "Misc (#99)" option.
	$charge_options = $wpdb->get_results(
		"SELECT location_number AS number, name FROM " . site_pulse_table('locations') . "
		 WHERE status = 'active' AND location_number IS NOT NULL AND location_number != ''
		 ORDER BY name",
		ARRAY_A
	) ?: [];

	wp_send_json_success( [
		'locations'        => $rows,
		'charge_options'   => $charge_options,
		'rate'             => site_pulse_mileage_rate(),
		'home_location_id' => $home_id,
		'require_approval' => site_pulse_get_setting( 'mileage_require_approval', '1' ) === '1',
		'purposes'         => site_pulse_mileage_purposes(),
		'marker_icons'     => site_pulse_mileage_marker_icons(),
		'period_length'    => (int) site_pulse_get_setting( 'mileage_period_length', '0' ),
		'period_anchor'    => site_pulse_get_setting( 'mileage_period_anchor', '' ),
	] );
}

add_action( 'wp_ajax_site_pulse_add_mileage_location', 'site_pulse_ajax_add_mileage_location' );
function site_pulse_ajax_add_mileage_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );

	$user_id     = site_pulse_effective_user_id();
	// wp_unslash() before sanitizing so an apostrophe (arriving as \') isn't stored as Babe\'s.
	$name        = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
	$address     = sanitize_text_field( wp_unslash( $_POST['address'] ?? '' ) );
	$type        = sanitize_text_field( wp_unslash( $_POST['location_type'] ?? 'vendor' ) );
	$category    = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
	$is_business = isset( $_POST['is_business'] ) ? ( (int) $_POST['is_business'] ? 1 : 0 ) : 1;
	$notes       = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );

	if ( ! $name || ! $address ) {
		wp_send_json_error( [ 'message' => 'Name and address are required.' ] );
	}

	// With approval off, the driver chooses whether the destination joins the shared global
	// list (save_global) or stays personal to them (is_private). With approval on, save_global
	// is irrelevant — it goes to the queue as a normal shared location.
	$require_approval = site_pulse_get_setting( 'mileage_require_approval', '1' ) === '1';
	$save_global      = isset( $_POST['save_global'] ) ? ( (int) $_POST['save_global'] ? 1 : 0 ) : 1;
	$personal         = ( ! $require_approval && ! $save_global );

	global $wpdb;
	$now = current_time( 'mysql' );
	$wpdb->insert( site_pulse_table('mileage_locations'), [
		'name'          => $name,
		'address'       => $address,
		'location_type' => in_array( $type, [ 'restaurant', 'vendor', 'other' ], true ) ? $type : 'vendor',
		'is_private'    => $personal ? 1 : 0,
		'category'      => $category,
		'is_business'   => $is_business,
		'notes'         => $notes,
		'status'        => 'pending',
		'created_by'    => $user_id,
		'created_at'    => $now,
		'updated_at'    => $now,
	] );
	$id = (int) $wpdb->insert_id;

	// When admin approval is turned off, the destination goes straight into the database —
	// geocoded, distance-priced, and immediately usable on entries. No admin notification.
	// A personal save is geocoded and priced the same way but kept private to its creator.
	if ( ! $require_approval ) {
		site_pulse_mileage_approve_location( $id, $user_id );
		site_pulse_log( 'mileage_location_added', sprintf( 'Added location (%s): %s', $personal ? 'personal' : 'auto-approved', $name ), [ 'location_id' => $id ] );
		wp_send_json_success( [ 'id' => $id, 'name' => $name, 'address' => $address, 'status' => 'approved', 'is_private' => $personal ? 1 : 0 ] );
	}

	site_pulse_log( 'mileage_location_proposed', sprintf( 'Proposed location: %s', $name ), [ 'location_id' => $id ] );

	$msg = sprintf( 'New mileage location pending approval: %s', $name );
	site_pulse_dispatch_notification( 'mileage_pending', $user_id, $msg, $id, 'mileage_location' );

	wp_send_json_success( [ 'id' => $id, 'name' => $name, 'address' => $address, 'status' => 'pending' ] );
}

add_action( 'wp_ajax_site_pulse_get_mileage_entries', 'site_pulse_ajax_get_mileage_entries' );
function site_pulse_ajax_get_mileage_entries(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();

	$start = sanitize_text_field( $_POST['start'] ?? '' );
	$end   = sanitize_text_field( $_POST['end']   ?? '' );

	global $wpdb;
	$where  = "WHERE e.user_id = %d";
	$values = [ $user_id ];
	if ( $start ) { $where .= " AND e.entry_date >= %s"; $values[] = $start; }
	if ( $end )   { $where .= " AND e.entry_date <= %s"; $values[] = $end; }

	// A day is "pending" (not Final) when any leg is incomplete: no computed distance (an
	// unapproved destination), OR no "Charge To" on any leg, OR no Business Purpose on any leg
	// that arrives at a real stop (the drive-home leg needs a charge but carries no purpose).
	// Resolve the user's ACTUAL home base — for store-based drivers it's derived from their
	// store Location, not the raw mileage_home_location_id (which is 0 for them); using the raw
	// value left every home leg looking purpose-less and kept fully-filled days stuck "Pending".
	$home_id = site_pulse_user_home_location_id( $user_id );
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT e.*, ( SELECT COUNT(*) FROM " . site_pulse_table('mileage_legs') . " l
		      WHERE l.entry_id = e.id
		        AND ( l.miles IS NULL
		           OR l.charge_to IS NULL OR l.charge_to = ''
		           OR ( ( l.purpose IS NULL OR l.purpose = '' ) AND l.to_location_id <> %d ) )
		    ) AS pending_legs
		 FROM " . site_pulse_table('mileage_entries') . " e
		 $where
		 ORDER BY e.entry_date DESC, e.id DESC
		 LIMIT 100",
		...array_merge( [ $home_id ], $values )
	), ARRAY_A ) ?: [];

	wp_send_json_success( [ 'entries' => $rows, 'rate' => site_pulse_mileage_rate() ] );
}

// Consolidated dataset for the PDF/CSV report: entries in a date range, each with a
// pre-built route string from its legs. One call feeds the client-side report builder.
add_action( 'wp_ajax_site_pulse_get_mileage_report', 'site_pulse_ajax_get_mileage_report' );
function site_pulse_ajax_get_mileage_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();

	// An approver / archive viewer can pull another employee's report by passing report_user. Only allow
	// it when the caller is authorized for that person (their supervisor, a mileage admin, or archive viewer).
	$target = (int) ( $_POST['report_user'] ?? 0 );
	if ( $target && $target !== $user_id ) {
		$cur  = $user_id;                                         // effective — impersonation sees only what they could
		$prof = site_pulse_get_user_profile( $target );
		$ok   = site_pulse_god_can_override()
			|| site_pulse_user_can( $cur, 'manage_mileage' )
			|| site_pulse_can_view_approved_expense_reports( $cur )
			|| ( site_pulse_user_can( $cur, 'approve_expense_reports' ) && $prof && (int) $prof['supervisor_id'] === $cur );
		if ( ! $ok ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
		$user_id = $target;
	}

	$start = sanitize_text_field( $_POST['start'] ?? '' );
	$end   = sanitize_text_field( $_POST['end']   ?? '' );

	global $wpdb;
	$where  = "WHERE e.user_id = %d";
	$values = [ $user_id ];
	if ( $start ) { $where .= " AND e.entry_date >= %s"; $values[] = $start; }
	if ( $end )   { $where .= " AND e.entry_date <= %s"; $values[] = $end; }

	$entries = $wpdb->get_results( $wpdb->prepare(
		"SELECT id, entry_date, total_miles, reimbursement_amount, total_tolls, total_trailer, rate_used, notes
		 FROM " . site_pulse_table('mileage_entries') . " e
		 $where
		 ORDER BY e.entry_date ASC, e.id ASC
		 LIMIT 500",
		...$values
	), ARRAY_A ) ?: [];

	// Build a "Home → A → B → Home" route string and a distinct-purpose summary per entry.
	foreach ( $entries as &$e ) {
		$legs = $wpdb->get_results( $wpdb->prepare(
			"SELECT l.purpose, l.miles, l.miles_adjust, l.toll_cost, l.charge_to, lf.name AS from_name, lt.name AS to_name
			 FROM " . site_pulse_table('mileage_legs') . " l
			 LEFT JOIN " . site_pulse_table('mileage_locations') . " lf ON lf.id = l.from_location_id
			 LEFT JOIN " . site_pulse_table('mileage_locations') . " lt ON lt.id = l.to_location_id
			 WHERE l.entry_id = %d
			 ORDER BY l.leg_order, l.id",
			(int) $e['id']
		), ARRAY_A ) ?: [];
		$route       = '';
		// [{ name, purpose, miles, toll }] — the leg's own effective miles + matched toll, so the
		// PDF/CSV can break each leg out (origin stop carries no miles/toll). purpose = the reason
		// for arriving at that stop.
		$route_stops = [];
		$purposes    = [];
		if ( $legs ) {
			$route         = $legs[0]['from_name'] ?? '?';
			$route_stops[] = [ 'name' => $legs[0]['from_name'] ?? '?', 'purpose' => '', 'miles' => null, 'toll' => null, 'charge_to' => '' ];
			foreach ( $legs as $lg ) {
				$route        .= ' → ' . ( $lg['to_name'] ?? '?' );
				$p = trim( (string) ( $lg['purpose'] ?? '' ) );
				$miles = ( $lg['miles'] === null ) ? null : round( (float) $lg['miles'] + (float) ( $lg['miles_adjust'] ?? 0 ), 2 );
				$toll  = ( $lg['toll_cost'] === null ) ? null : (float) $lg['toll_cost'];
				$route_stops[] = [ 'name' => $lg['to_name'] ?? '?', 'purpose' => $p, 'miles' => $miles, 'toll' => $toll, 'charge_to' => (string) ( $lg['charge_to'] ?? '' ) ];
				if ( $p !== '' && ! in_array( $p, $purposes, true ) ) $purposes[] = $p;
			}
		}
		$e['route']       = $route;
		$e['route_stops'] = $route_stops;
		// Prefer the per-stop purposes; fall back to the entry notes if none were set.
		$e['purpose'] = $purposes ? implode( ', ', $purposes ) : (string) ( $e['notes'] ?? '' );
	}
	unset( $e );

	$user = get_userdata( $user_id );

	// Home base / store, shown under the employee name. Prefer the assigned store (location);
	// fall back to the mileage home base, masking a private home address as "Home Office".
	$home_label = (string) $wpdb->get_var( $wpdb->prepare(
		"SELECT l.name FROM " . site_pulse_table('user_profiles') . " up
		 LEFT JOIN " . site_pulse_table('locations') . " l ON l.id = up.location_id
		 WHERE up.user_id = %d",
		$user_id
	) );
	if ( $home_label === '' ) {
		$hb = $wpdb->get_row( $wpdb->prepare(
			"SELECT name, is_private FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d",
			site_pulse_user_home_location_id( $user_id )
		), ARRAY_A );
		if ( $hb ) $home_label = (int) $hb['is_private'] ? 'Home Office' : (string) $hb['name'];
	}

	// Section B — vehicle expenses for the same period, so the composed PDF has everything
	// in one round-trip. (Sections C–F join below.)
	$bwhere  = "WHERE user_id = %d AND section = 'B'";
	$bvalues = [ $user_id ];
	if ( $start ) { $bwhere .= " AND expense_date >= %s"; $bvalues[] = $start; }
	if ( $end )   { $bwhere .= " AND expense_date <= %s"; $bvalues[] = $end; }
	$vehicle = $wpdb->get_results( $wpdb->prepare(
		"SELECT expense_date, category, description, store_number, account_code, amount, receipt_path FROM " . site_pulse_table('expenses') . "
		 $bwhere ORDER BY expense_date ASC, id ASC LIMIT 500",
		...$bvalues
	), ARRAY_A ) ?: [];

	// Section C — business meals for the same period (Date · Place · Purpose · Attendees · Store · Amount).
	$cwhere  = "WHERE user_id = %d AND section = 'C'";
	$cvalues = [ $user_id ];
	if ( $start ) { $cwhere .= " AND expense_date >= %s"; $cvalues[] = $start; }
	if ( $end )   { $cwhere .= " AND expense_date <= %s"; $cvalues[] = $end; }
	$meals = $wpdb->get_results( $wpdb->prepare(
		"SELECT expense_date, place, business_purpose, attendees, store_number, account_code, amount, receipt_path, meal_type FROM " . site_pulse_table('expenses') . "
		 $cwhere ORDER BY expense_date ASC, id ASC LIMIT 500",
		...$cvalues
	), ARRAY_A ) ?: [];

	// Section D — competitive shopping for the same period (Date · Place · Purpose · Store · Amount).
	$dwhere  = "WHERE user_id = %d AND section = 'D'";
	$dvalues = [ $user_id ];
	if ( $start ) { $dwhere .= " AND expense_date >= %s"; $dvalues[] = $start; }
	if ( $end )   { $dwhere .= " AND expense_date <= %s"; $dvalues[] = $end; }
	$shopping = $wpdb->get_results( $wpdb->prepare(
		"SELECT expense_date, place, business_purpose, attendees, store_number, account_code, amount, receipt_path FROM " . site_pulse_table('expenses') . "
		 $dwhere ORDER BY expense_date ASC, id ASC LIMIT 500",
		...$dvalues
	), ARRAY_A ) ?: [];

	// Section E — other expenses for the same period (Date · Description · Account · Store · Amount).
	$ewhere  = "WHERE user_id = %d AND section = 'E'";
	$evalues = [ $user_id ];
	if ( $start ) { $ewhere .= " AND expense_date >= %s"; $evalues[] = $start; }
	if ( $end )   { $ewhere .= " AND expense_date <= %s"; $evalues[] = $end; }
	$other = $wpdb->get_results( $wpdb->prepare(
		"SELECT expense_date, place, description, account_code, store_number, amount, receipt_path FROM " . site_pulse_table('expenses') . "
		 $ewhere ORDER BY expense_date ASC, id ASC LIMIT 500",
		...$evalues
	), ARRAY_A ) ?: [];

	// Section F — travel expenses for the same period (Date · Category · Description · Amount). Like
	// Section B: several categories (Airfare/Hotel/Car Rental·Taxi/Meals) all rolling up to GL 91110.
	$fwhere  = "WHERE user_id = %d AND section = 'F'";
	$fvalues = [ $user_id ];
	if ( $start ) { $fwhere .= " AND expense_date >= %s"; $fvalues[] = $start; }
	if ( $end )   { $fwhere .= " AND expense_date <= %s"; $fvalues[] = $end; }
	$travel = $wpdb->get_results( $wpdb->prepare(
		"SELECT expense_date, category, description, account_code, amount, receipt_path FROM " . site_pulse_table('expenses') . "
		 $fwhere ORDER BY expense_date ASC, id ASC LIMIT 500",
		...$fvalues
	), ARRAY_A ) ?: [];

	// Surface a public receipt URL per expense line so the PDF can append the photos.
	foreach ( [ &$vehicle, &$meals, &$shopping, &$other, &$travel ] as &$_set ) {
		foreach ( $_set as &$_row ) { $_row['receipt_url'] = site_pulse_receipt_url( (string) ( $_row['receipt_path'] ?? '' ) ); }
		unset( $_row );
	}
	unset( $_set );

	// Toll statement — the driver's uploaded toll-authority transactions for this period, so the report
	// PDF can append the toll CSV as its own table (the source doc behind the reimbursed tolls, exactly
	// like the receipt photos are the source behind the expense lines). allocation_status = 'matched'
	// means that toll was reconciled onto a leg (i.e. reimbursed).
	$toll_where  = "WHERE user_id = %d";
	$toll_values = [ $user_id ];
	if ( $start ) { $toll_where .= " AND DATE(txn_datetime) >= %s"; $toll_values[] = $start; }
	if ( $end )   { $toll_where .= " AND DATE(txn_datetime) <= %s"; $toll_values[] = $end; }
	$toll_txns = $wpdb->get_results( $wpdb->prepare(
		"SELECT txn_datetime, road, gantry, amount, allocation_status FROM " . site_pulse_table('mileage_toll_transactions') . "
		 $toll_where ORDER BY txn_datetime ASC, id ASC LIMIT 2000",
		...$toll_values
	), ARRAY_A ) ?: [];

	wp_send_json_success( [
		'entries'             => $entries,
		'rate'                => site_pulse_mileage_rate(),
		'user_name'           => $user ? $user->display_name : '',
		'home_label'          => $home_label,
		'app_name'            => site_pulse_get_setting( 'app_name', 'Site Pulse' ),
		'company_name'        => site_pulse_get_setting( 'company_name', '' ),
		'vehicle_expenses'    => $vehicle,
		'vehicle_categories'  => site_pulse_expense_sections()['B']['categories'],
		'business_meals'      => $meals,
		'competitive_shopping'=> $shopping,
		'other_expenses'      => $other,
		'travel_expenses'     => $travel,
		'travel_categories'   => site_pulse_expense_sections()['F']['categories'],
		'toll_transactions'   => $toll_txns,
		// Chart of accounts + mileage→account map, so the Overview/PDF can roll the Summary of
		// Expenses up dynamically by GL account (one line per account) and label each account.
		'accounts'            => site_pulse_expense_accounts(),
		'mileage_accounts'    => site_pulse_expense_mileage_accounts(),
		// Submission/approval state for THIS exact period (drives the Overview Submit button / pill).
		// Null when no period is selected (start+end empty) — you can only submit a defined pay period.
		'report'              => ( function() use ( $user_id, $start, $end ) {
			$r = site_pulse_expense_report_row( $user_id, $start, $end );
			if ( ! $r ) return null;
			$r = site_pulse_expense_report_public( $r );
			return [ 'id' => (int) $r['id'], 'status' => $r['status'], 'submitted_at' => $r['submitted_at'], 'approved_at' => $r['approved_at'], 'approved_by_name' => $r['approved_by_name'] ?? '', 'reject_note' => $r['reject_note'], 'emailed_at' => $r['emailed_at'] ];
		} )(),
		'can_submit_report'   => ( $start !== '' && $end !== '' && $user_id === site_pulse_effective_user_id() ),
		'submit_paused'       => site_pulse_expense_submit_paused(), // button shows greyed-out while paused
	] );
}

/*--------------------------------------------------------------
# Expense line items (sections B–F of the reimbursement form)
--------------------------------------------------------------*/

/**
 * The FALLBACK/seed sections + categories (the original Rovin chart). A brand-new install seeds
 * `expense_categories` from this; site_pulse_expense_sections() then reads that setting so an admin
 * can re-classify per business. Section labels/structure are fixed here; only the categories are
 * configurable. Keep this as the immutable default.
 */
function site_pulse_expense_sections_defaults(): array {
	return [
		'B' => [
			'label'      => 'Vehicle Expenses',
			'categories' => [
				'fuel'     => [ 'label' => 'Fuel',                   'account' => '91300' ],
				'wash'     => [ 'label' => 'Wash',                   'account' => '91300' ],
				'parking'  => [ 'label' => 'Parking',               'account' => '91300' ],
				'repairs'  => [ 'label' => 'Company Driven Repairs', 'account' => '91310' ],
				'trailers' => [ 'label' => 'Trailers',              'account' => '91310' ],
				// Provisional GL: filed under 91310 (grouped on the "Personal Tolls/Trailers"
				// summary line, i.e. Trailer/Antiques) until Rovin confirms the right account. If it
				// changes, update this account AND the B-summary grouping in renderExpenseReport /
				// exportMileagePDF (JS) together, so the row's account_code and its Summary line agree.
				'parade_vehicle' => [ 'label' => 'Parade Vehicle',  'account' => '91310' ],
			],
		],
		'C' => [
			'label'      => 'Business Meals',
			// One implicit category — the paper form has no category column for C; everything
			// posts to GL 91110 (Meals & Entertainment). The UI auto-sends category 'meals'.
			'categories' => [
				'meals' => [ 'label' => 'Meals & Entertainment', 'account' => '91110' ],
			],
		],
		'D' => [
			'label'      => 'Competitive Shopping',
			// One implicit category — like C, no category column on the paper form. Everything
			// posts to GL 81095 (R&D-Food; the Summary labels it "D - R&D-Food"). UI sends 'shopping'.
			'categories' => [
				'shopping' => [ 'label' => 'R&D-Food', 'account' => '81095' ],
			],
		],
		'E' => [
			'label'      => 'Other Expenses',
			// NO fixed categories — the paper form's Account column is free-entry per line (Food
			// R&D, Home Office, Postage, etc. each carry their own GL account, which is why the
			// Summary of Expenses just reads "See Section E"). The UI sends a per-row account_code.
			'categories' => [],
		],
		'F' => [
			'label'      => 'Travel Expenses',
			// The F-Travel tab breaks travel into Airfare / Hotel / Car Rental·Taxi / Meals, but the
			// Summary of Expenses rolls them ALL up under one GL account (91110) — so this is modeled
			// like Section B: several named categories that happen to share an account. Each line is
			// one category + amount, and the Summary totals them together as "F - Travel Expenses".
			'categories' => [
				'airfare'     => [ 'label' => 'Airfare',          'account' => '91110' ],
				'hotel'       => [ 'label' => 'Hotel',            'account' => '91110' ],
				'car_rental'  => [ 'label' => 'Car Rental / Taxi', 'account' => '91110' ],
				'meals'       => [ 'label' => 'Meals',            'account' => '91110' ],
			],
		],
	];
}

/**
 * The live sections + categories. Section labels/structure come from the fixed defaults; the
 * per-section CATEGORY lists come from the admin-editable `expense_categories` setting (Settings →
 * Expense Reports). Falls back to the default categories for any section the setting doesn't cover,
 * so a partial/empty setting never blanks a section. Per-request cached.
 */
function site_pulse_expense_sections(): array {
	static $cache = null;
	if ( $cache !== null ) return $cache;

	$defaults = site_pulse_expense_sections_defaults();
	$stored   = json_decode( (string) site_pulse_get_setting( 'expense_categories', '' ), true );

	$out = [];
	foreach ( $defaults as $sec => $info ) {
		$cats = $info['categories'];
		if ( is_array( $stored ) && isset( $stored[ $sec ] ) && is_array( $stored[ $sec ] ) ) {
			// Rebuild this section's categories from the stored [{key,label,account}] list.
			$cats = [];
			foreach ( $stored[ $sec ] as $c ) {
				if ( ! is_array( $c ) ) continue;
				$key = sanitize_key( (string) ( $c['key'] ?? '' ) );
				if ( $key === '' ) continue;
				$cats[ $key ] = [
					'label'   => (string) ( $c['label'] ?? $key ),
					'account' => (string) ( $c['account'] ?? '' ),
				];
			}
		}
		$out[ $sec ] = [ 'label' => $info['label'], 'categories' => $cats ];
	}
	$cache = $out;
	return $out;
}

/**
 * The master chart of accounts (Settings → Expense Reports), as [{number, description}]. Feeds the
 * Section E account dropdown and the category editor's account picker. Falls back to the seeded
 * Rovin chart's numbers if unset. Per-request cached.
 */
function site_pulse_expense_accounts(): array {
	static $cache = null;
	if ( $cache !== null ) return $cache;
	$stored = json_decode( (string) site_pulse_get_setting( 'expense_accounts', '' ), true );
	$out = [];
	if ( is_array( $stored ) ) {
		foreach ( $stored as $a ) {
			if ( ! is_array( $a ) ) continue;
			$num = sanitize_text_field( (string) ( $a['number'] ?? '' ) );
			if ( $num === '' ) continue;
			// category = short GL name (shown on the report Overview); description = the long detail
			// (shown only in the staff account dropdown, so accounting notes don't clutter the report).
			$out[] = [
				'number'      => $num,
				'category'    => sanitize_text_field( (string) ( $a['category'] ?? '' ) ),
				'description' => sanitize_text_field( (string) ( $a['description'] ?? '' ) ),
			];
		}
	}
	// Sort by GL number (natural/numeric), so the dropdown, settings list, and Summary all read in order.
	usort( $out, fn( $a, $b ) => strnatcasecmp( $a['number'], $b['number'] ) );
	$cache = $out;
	return $out;
}

/** Which GL accounts mileage (Section A) posts to, for the dynamic Summary. Defaults all to 91310. */
function site_pulse_expense_mileage_accounts(): array {
	$d = [ 'reimbursement' => '91310', 'tolls' => '91310', 'trailer' => '91310' ];
	$stored = json_decode( (string) site_pulse_get_setting( 'expense_mileage_accounts', '' ), true );
	if ( ! is_array( $stored ) ) return $d;
	foreach ( $d as $k => $v ) {
		if ( ! empty( $stored[ $k ] ) ) $d[ $k ] = sanitize_text_field( (string) $stored[ $k ] );
	}
	return $d;
}

/**
 * One-time seed of the expense config so a live install behaves exactly as before until an admin
 * edits: the chart of accounts (from the Rovin workbook's Chart of Accounts tab), the per-section
 * categories (from the fixed defaults), and the mileage→account map. Idempotent + non-destructive —
 * each setting is only written if currently unset, and the whole thing is flag-guarded.
 */
add_action( 'init', 'site_pulse_seed_expense_config', 27 );
function site_pulse_seed_expense_config(): void {
	if ( get_option( 'site_pulse_expense_config_seeded' ) ) return;

	if ( site_pulse_get_setting( 'expense_accounts', '' ) === '' ) {
		$chart = [
			[ 'number' => '61010', 'description' => 'COS - Food' ],
			[ 'number' => '61040', 'description' => 'COS- Gift Products' ],
			[ 'number' => '61090', 'description' => 'COS- Paper Goods' ],
			[ 'number' => '74040', 'description' => 'Employee Benefits' ],
			[ 'number' => '74046', 'description' => '401K Expenses' ],
			[ 'number' => '74050', 'description' => 'Medical Expense - FOH' ],
			[ 'number' => '74055', 'description' => 'Medical Expense - Kitchen' ],
			[ 'number' => '81010', 'description' => 'Soap & Janitorial Supplies' ],
			[ 'number' => '81015', 'description' => 'Dish Room Expense' ],
			[ 'number' => '81020', 'description' => 'Linen Supply & Service' ],
			[ 'number' => '81040', 'description' => 'Kitchen Operating Supplies - BOH items' ],
			[ 'number' => '81050', 'description' => 'Replacement of Utensils - FOH items' ],
			[ 'number' => '81060', 'description' => 'Operating Supplies - Other' ],
			[ 'number' => '81070', 'description' => 'Repairs & Maintenance Equipment' ],
			[ 'number' => '81080', 'description' => 'Repairs & Maintenance Kitchen Equipment' ],
			[ 'number' => '81090', 'description' => 'Food R&D' ],
			[ 'number' => '81095', 'description' => 'Competition R&D' ],
			[ 'number' => '81099', 'description' => 'Sales Tax Expense' ],
			[ 'number' => '82000', 'description' => 'Catering Expenses' ],
			[ 'number' => '82001', 'description' => 'Catering Vehicle Repair' ],
			[ 'number' => '82030', 'description' => 'Security Expense' ],
			[ 'number' => '84015', 'description' => 'Employment Expense' ],
			[ 'number' => '84040', 'description' => 'Printing' ],
			[ 'number' => '84050', 'description' => 'Advertising - Billboards' ],
			[ 'number' => '84055', 'description' => 'Restaurant Decorations' ],
			[ 'number' => '84060', 'description' => 'Public Relations & Promotion' ],
			[ 'number' => '88020', 'description' => 'Repairs & Maintenance Building' ],
			[ 'number' => '88100', 'description' => 'Utilities - Telephone' ],
			[ 'number' => '88110', 'description' => 'Utilities - Electricity' ],
			[ 'number' => '88120', 'description' => 'Utilities - Gas' ],
			[ 'number' => '88130', 'description' => 'Utilities - Water' ],
			[ 'number' => '88200', 'description' => 'Utilities - Trash Removal' ],
			[ 'number' => '88230', 'description' => 'Licenses - Other' ],
			[ 'number' => '88240', 'description' => 'Pest Control' ],
			[ 'number' => '88250', 'description' => 'Landscaping Expense' ],
			[ 'number' => '91010', 'description' => 'Professional Fees - Legal' ],
			[ 'number' => '91020', 'description' => 'Professional Fees - Accounting' ],
			[ 'number' => '91025', 'description' => 'Professional Fees - Other' ],
			[ 'number' => '91040', 'description' => 'Employee Development' ],
			[ 'number' => '91100', 'description' => 'Fringe Hunting' ],
			[ 'number' => '91110', 'description' => 'Meetings & Conventions (Quality Checks)' ],
			[ 'number' => '91200', 'description' => 'Office Supplies' ],
			[ 'number' => '91210', 'description' => 'Technology Expense' ],
			[ 'number' => '91300', 'description' => 'Fringe-Automotive Expense' ],
			[ 'number' => '91310', 'description' => 'Vehicle Maintenance' ],
			[ 'number' => '91800', 'description' => 'Storage Expense' ],
			[ 'number' => '91810', 'description' => 'Dues & Subscriptions' ],
			[ 'number' => '92026', 'description' => 'Sales Tax Over/Short' ],
			[ 'number' => '93010', 'description' => 'Charitable Contributions' ],
		];
		// The seed's short names ARE the categories (what the report Overview shows). The long per-account
		// detail lives in `description` and is left blank for the admin to fill. Reshape accordingly.
		$chart = array_map( fn( $a ) => [ 'number' => $a['number'], 'category' => $a['description'], 'description' => '' ], $chart );
		site_pulse_set_setting( 'expense_accounts', wp_json_encode( $chart ) );
	}

	if ( site_pulse_get_setting( 'expense_categories', '' ) === '' ) {
		$cats = [];
		foreach ( site_pulse_expense_sections_defaults() as $sec => $info ) {
			$rows = [];
			foreach ( $info['categories'] as $key => $c ) {
				$rows[] = [ 'key' => $key, 'label' => $c['label'], 'account' => $c['account'] ];
			}
			$cats[ $sec ] = $rows; // E seeds as [] (no fixed categories) — preserved
		}
		site_pulse_set_setting( 'expense_categories', wp_json_encode( $cats ) );
	}

	if ( site_pulse_get_setting( 'expense_mileage_accounts', '' ) === '' ) {
		site_pulse_set_setting( 'expense_mileage_accounts', wp_json_encode( [ 'reimbursement' => '91310', 'tolls' => '91310', 'trailer' => '91310' ] ) );
	}

	update_option( 'site_pulse_expense_config_seeded', '1' );
}

function site_pulse_expense_account( string $section, string $category ): string {
	return site_pulse_expense_sections()[ $section ]['categories'][ $category ]['account'] ?? '';
}

/**
 * A flat list of every place an expense can live — { section, category, label } — across ALL sections.
 * Powers the "move to another category" picker in the expense edit forms, so a receipt filed in the
 * wrong panel (e.g. a meal under Vehicle/Fuel) can be re-filed to the right one. A section with no fixed
 * categories (E) contributes one entry with an empty category; the row keeps its free-entry account code.
 */
function site_pulse_expense_destinations(): array {
	$out = [];
	foreach ( site_pulse_expense_sections() as $sec => $info ) {
		$slabel = $info['label'] ?? $sec;
		if ( ! empty( $info['categories'] ) ) {
			$multi = count( $info['categories'] ) > 1; // only prefix the section name when it has >1 category
			foreach ( $info['categories'] as $cat => $cinfo ) {
				$label   = $multi ? ( $slabel . ' — ' . ( $cinfo['label'] ?? $cat ) ) : $slabel;
				$out[]   = [ 'section' => $sec, 'category' => $cat, 'label' => $label ];
			}
		} else {
			$out[] = [ 'section' => $sec, 'category' => '', 'label' => $slabel ];
		}
	}
	return $out;
}

// Each expense section is its own screen with its own capability (B=Vehicle, C=Meals, D=Competitive
// Shopping, E=Other, F=Travel). manage_mileage / god see all; an unknown section falls back to submit_mileage.
function site_pulse_expense_section_cap( string $section ): string {
	$map = [ 'B' => 'view_vehicle_expenses', 'C' => 'view_business_meals', 'D' => 'view_competitive_shopping', 'E' => 'view_other_expenses', 'F' => 'view_travel_expenses' ];
	return $map[ $section ] ?? '';
}
function site_pulse_can_expense_section( int $user_id, string $section ): bool {
	if ( site_pulse_god_can_override() || site_pulse_user_can( $user_id, 'manage_mileage' ) ) return true;
	$cap = site_pulse_expense_section_cap( $section );
	return $cap ? site_pulse_user_can( $user_id, $cap ) : site_pulse_user_can( $user_id, 'submit_mileage' );
}

add_action( 'wp_ajax_site_pulse_get_expenses', 'site_pulse_ajax_get_expenses' );
function site_pulse_ajax_get_expenses(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$section  = sanitize_text_field( $_POST['section'] ?? 'B' );
	if ( ! site_pulse_can_expense_section( $user_id, $section ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	$sections = site_pulse_expense_sections();
	if ( ! isset( $sections[ $section ] ) ) wp_send_json_error( [ 'message' => 'Unknown expense section.' ] );

	$start = sanitize_text_field( $_POST['start'] ?? '' );
	$end   = sanitize_text_field( $_POST['end']   ?? '' );

	global $wpdb;
	$where  = "WHERE user_id = %d AND section = %s";
	$values = [ $user_id, $section ];
	if ( $start ) { $where .= " AND expense_date >= %s"; $values[] = $start; }
	if ( $end )   { $where .= " AND expense_date <= %s"; $values[] = $end; }

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('expenses') . " $where ORDER BY expense_date ASC, id ASC LIMIT 500",
		...$values
	), ARRAY_A ) ?: [];
	foreach ( $rows as &$r ) { $r['receipt_url'] = site_pulse_receipt_url( (string) ( $r['receipt_path'] ?? '' ) ); }
	unset( $r );

	wp_send_json_success( [
		'expenses'     => $rows,
		'categories'   => $sections[ $section ]['categories'],
		'destinations' => site_pulse_expense_destinations(), // for the "move to category" picker
		'accounts'     => site_pulse_expense_accounts(),      // for the Section E account dropdown
		'recurring'    => site_pulse_recurring_get( $user_id ), // this user's recurring templates (Other Expenses)
		// Locked = a submitted/approved report overlaps this period, so the screen freezes add/edit/delete.
		'locked'       => site_pulse_expense_range_locked( $user_id, $start, $end ),
		'locked_by'    => site_pulse_expense_locking_reports( $user_id, $start, $end ), // which report(s), for the banner
	] );
}

/*--------------------------------------------------------------
# Recurring Other Expenses — per-user templates (cell phone, internet, …)
#
# A "recurring" expense is a saved TEMPLATE (account + description + store + usual amount), kept in
# per-user meta (not a period-bound row). On the Other Expenses screen it shows in a strip the driver
# TAPS to drop a pre-filled line into the current period — a normal, editable/deletable expense from
# then on. Deleting that line removes just that period; deleting the template stops it recurring.
--------------------------------------------------------------*/

/** This user's recurring templates: [ { key, account_code, description, store_number, amount } ]. */
function site_pulse_recurring_get( int $user_id ): array {
	$raw = get_user_meta( $user_id, 'sp_recurring_expenses', true );
	$out = is_array( $raw ) ? $raw : ( is_string( $raw ) && $raw !== '' ? json_decode( $raw, true ) : [] );
	if ( ! is_array( $out ) ) return [];
	$clean = [];
	foreach ( $out as $t ) {
		if ( ! is_array( $t ) || empty( $t['key'] ) ) continue;
		$clean[] = [
			'key'          => sanitize_key( (string) $t['key'] ),
			'account_code' => sanitize_text_field( (string) ( $t['account_code'] ?? '' ) ),
			'description'  => sanitize_text_field( (string) ( $t['description'] ?? '' ) ),
			'store_number' => sanitize_text_field( (string) ( $t['store_number'] ?? '' ) ),
			'amount'       => round( (float) ( $t['amount'] ?? 0 ), 2 ),
		];
	}
	return $clean;
}

/** Upsert a template (deduped by description|account). Returns the full list. */
function site_pulse_recurring_upsert( int $user_id, array $tpl ): array {
	$desc = sanitize_text_field( (string) ( $tpl['description'] ?? '' ) );
	$acct = sanitize_text_field( (string) ( $tpl['account_code'] ?? '' ) );
	$key  = sanitize_key( strtolower( $desc !== '' ? $desc : $acct ) );
	if ( $key === '' ) return site_pulse_recurring_get( $user_id );

	$row = [
		'key'          => $key,
		'account_code' => $acct,
		'description'  => $desc,
		'store_number' => sanitize_text_field( (string) ( $tpl['store_number'] ?? '' ) ),
		'amount'       => round( (float) ( $tpl['amount'] ?? 0 ), 2 ),
	];
	$list  = site_pulse_recurring_get( $user_id );
	$found = false;
	foreach ( $list as $i => $t ) { if ( $t['key'] === $key ) { $list[ $i ] = $row; $found = true; break; } }
	if ( ! $found ) $list[] = $row;
	update_user_meta( $user_id, 'sp_recurring_expenses', $list );
	return $list;
}

function site_pulse_recurring_delete( int $user_id, string $key ): array {
	$key  = sanitize_key( $key );
	$list = array_values( array_filter( site_pulse_recurring_get( $user_id ), static fn( $t ) => $t['key'] !== $key ) );
	update_user_meta( $user_id, 'sp_recurring_expenses', $list );
	return $list;
}

add_action( 'wp_ajax_site_pulse_save_recurring', 'site_pulse_ajax_save_recurring' );
function site_pulse_ajax_save_recurring(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	if ( ! site_pulse_can_expense_section( $user_id, 'E' ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	$list = site_pulse_recurring_upsert( $user_id, [
		'account_code' => wp_unslash( $_POST['account_code'] ?? '' ),
		'description'  => wp_unslash( $_POST['description'] ?? '' ),
		'store_number' => wp_unslash( $_POST['store_number'] ?? '' ),
		'amount'       => $_POST['amount'] ?? 0,
	] );
	wp_send_json_success( [ 'recurring' => $list ] );
}

add_action( 'wp_ajax_site_pulse_delete_recurring', 'site_pulse_ajax_delete_recurring' );
function site_pulse_ajax_delete_recurring(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	if ( ! site_pulse_can_expense_section( $user_id, 'E' ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	$list = site_pulse_recurring_delete( $user_id, sanitize_key( (string) ( $_POST['key'] ?? '' ) ) );
	wp_send_json_success( [ 'recurring' => $list ] );
}

/*--------------------------------------------------------------
# Expense report approval workflow
#
# An employee SUBMITS a pay period (Overview → "Submit for Approval"); the browser freezes the report
# to a PDF and posts it here. The row lands in the supervisor's "Approve Reports" queue. On APPROVE the
# frozen PDF is emailed to accounting (Settings → Expense Reports → AP email) and the employee is
# notified. REJECT sends it back (reopens the period for edits). A supervisor can AUTO-APPROVE a given
# employee — their submissions approve on arrival (still shown in the queue, already approved). Approved
# reports are archived under "Approved Reports" for anyone with the view-archive capability.
--------------------------------------------------------------*/

// The report covering a given date for a user IF it's SUBMITTED or APPROVED — i.e. the date is locked.
// Rejected reports don't lock; they've been sent back for edits.
function site_pulse_expense_report_for_date( int $user_id, string $date ): ?array {
	if ( $date === '' ) return null;
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('expense_reports') . "
		 WHERE user_id = %d AND period_start <= %s AND period_end >= %s AND status IN ( 'submitted', 'approved' )
		 ORDER BY id DESC LIMIT 1",
		$user_id, $date, $date
	), ARRAY_A );
	return $row ?: null;
}

// Does a submitted/approved report overlap [start,end] for this user? (Locks the section screens.)
function site_pulse_expense_range_locked( int $user_id, string $start, string $end ): bool {
	if ( $start === '' || $end === '' ) return false;
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table('expense_reports') . "
		 WHERE user_id = %d AND status IN ( 'submitted', 'approved' ) AND period_start <= %s AND period_end >= %s LIMIT 1",
		$user_id, $end, $start
	) );
}

// The submitted/approved reports that overlap [start,end] — named in the lock banner so a bad range
// (e.g. a report that ran past its pay period) is obvious instead of a mystery lock.
function site_pulse_expense_locking_reports( int $user_id, string $start, string $end ): array {
	if ( $start === '' || $end === '' ) return [];
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare(
		"SELECT id, period_start, period_end, status FROM " . site_pulse_table('expense_reports') . "
		 WHERE user_id = %d AND status IN ( 'submitted', 'approved' ) AND period_start <= %s AND period_end >= %s ORDER BY period_start",
		$user_id, $end, $start
	), ARRAY_A ) ?: [];
}

// The report row for an EXACT period (drives the Overview submit button / pill state). Any status.
function site_pulse_expense_report_row( int $user_id, string $start, string $end ): ?array {
	if ( $start === '' || $end === '' ) return null;
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE user_id = %d AND period_start = %s AND period_end = %s LIMIT 1",
		$user_id, $start, $end
	), ARRAY_A );
	return $row ?: null;
}

// Strip the heavy pdf_base64 out of a row for JSON, and add display names. (PDF is fetched separately.)
function site_pulse_expense_report_public( array $row ): array {
	unset( $row['pdf_base64'] );
	$row['has_pdf'] = 1; // rows always carry a PDF (frozen at submit); flag kept for the client
	$u = get_userdata( (int) $row['user_id'] );
	$row['user_name'] = $u ? $u->display_name : ( 'User #' . (int) $row['user_id'] );
	if ( (int) $row['approved_by'] ) {
		$ab = get_userdata( (int) $row['approved_by'] );
		$row['approved_by_name'] = $ab ? $ab->display_name : '';
	}
	return $row;
}

// --- Permissions ---
function site_pulse_can_approve_expense_reports( int $user_id ): bool {
	if ( site_pulse_is_god( $user_id ) ) return true;
	return site_pulse_user_can( $user_id, 'approve_expense_reports' ) || site_pulse_user_can( $user_id, 'manage_mileage' );
}
function site_pulse_can_view_approved_expense_reports( int $user_id ): bool {
	if ( site_pulse_is_god( $user_id ) ) return true;
	return site_pulse_user_can( $user_id, 'view_approved_expense_reports' );
}
// May $user_id approve/reject/open THIS report? God + mileage admins → any; a plain approver → only the
// reports routed to them (they are the submitter's supervisor).
function site_pulse_can_act_on_expense_report( int $user_id, array $row ): bool {
	if ( site_pulse_god_can_override() || site_pulse_user_can( $user_id, 'manage_mileage' ) ) return true;
	if ( ! site_pulse_user_can( $user_id, 'approve_expense_reports' ) ) return false;
	return (int) $row['supervisor_id'] === $user_id;
}

// --- Auto-approve (per supervisor: the set of employee user-ids whose reports approve on submit) ---
function site_pulse_expense_auto_approve_get( int $supervisor_id ): array {
	$raw = get_user_meta( $supervisor_id, 'sp_expense_auto_approve', true );
	$ids = is_array( $raw ) ? $raw : ( is_string( $raw ) && $raw !== '' ? json_decode( $raw, true ) : [] );
	return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : [];
}
function site_pulse_expense_auto_approve_is( int $supervisor_id, int $employee_id ): bool {
	return in_array( $employee_id, site_pulse_expense_auto_approve_get( $supervisor_id ), true );
}
function site_pulse_expense_auto_approve_set( int $supervisor_id, int $employee_id, bool $on ): array {
	$ids = array_values( array_filter( site_pulse_expense_auto_approve_get( $supervisor_id ), static fn( $i ) => $i !== $employee_id ) );
	if ( $on ) $ids[] = $employee_id;
	update_user_meta( $supervisor_id, 'sp_expense_auto_approve', $ids );
	return $ids;
}

// Auto-approve is effectively a per-EMPLOYEE flag: it's ON if ANY user's list names them. (It used to be
// saved on whoever clicked the toggle — a god or an impersonating god — while submit only checked the
// employee's own supervisor's list, so the box showed checked and reports still queued.)
function site_pulse_expense_auto_approved_ids(): array {
	global $wpdb;
	$ids = [];
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", 'sp_expense_auto_approve' ) ) as $owner ) {
		$ids = array_merge( $ids, site_pulse_expense_auto_approve_get( (int) $owner ) );
	}
	return array_values( array_unique( array_map( 'intval', $ids ) ) );
}
function site_pulse_expense_is_auto_approved( int $employee_id ): bool {
	return in_array( $employee_id, site_pulse_expense_auto_approved_ids(), true );
}

// Turn an employee's auto-approve on/off. ON is filed under the employee's supervisor (falling back to
// the actor); OFF clears them from EVERY list so stray entries can't keep it on.
function site_pulse_expense_auto_approve_toggle( int $employee_id, bool $on, int $actor_id ): void {
	global $wpdb;
	if ( $on ) {
		$prof  = site_pulse_get_user_profile( $employee_id );
		$owner = ( $prof && (int) $prof['supervisor_id'] ) ? (int) $prof['supervisor_id'] : $actor_id;
		site_pulse_expense_auto_approve_set( $owner, $employee_id, true );
	} else {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", 'sp_expense_auto_approve' ) ) as $owner ) {
			if ( site_pulse_expense_auto_approve_is( (int) $owner, $employee_id ) ) site_pulse_expense_auto_approve_set( (int) $owner, $employee_id, false );
		}
	}
}

// Approve every still-SUBMITTED report from auto-approved employees (whoever they're routed to). Run when
// the toggle turns on and whenever the queue loads, so anything stuck from the old bug clears itself.
function site_pulse_expense_sweep_auto_approved( int $actor_id ): void {
	$ids = site_pulse_expense_auto_approved_ids();
	if ( ! $ids ) return;
	global $wpdb;
	$in   = implode( ',', array_map( 'intval', $ids ) );
	$rows = $wpdb->get_results( "SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE status = 'submitted' AND user_id IN ($in)", ARRAY_A ) ?: [];
	foreach ( $rows as $r ) site_pulse_finalize_expense_approval( $r, (int) $r['supervisor_id'] ?: $actor_id );
}
add_action( 'site_pulse_expense_auto_sweep', static function () { site_pulse_expense_sweep_auto_approved( 0 ); } );

// Email the frozen PDF to accounting (Settings → Expense Reports → AP email). Returns whether it sent.
function site_pulse_email_expense_report_to_ap( array $row ): bool {
	$to = trim( (string) site_pulse_get_setting( 'expense_ap_email', '' ) );

	// TEMP TESTING (2026-07-27) — route approval emails to Victor instead of the configured AP address.
	// To revert to the real AP inbox (ap@babeschicken.com, set in Settings → Expense Reports), DELETE
	// this one line.
	$to = 'victorv@babeschicken.com';

	if ( ! is_email( $to ) ) return false;
	$b64 = (string) ( $row['pdf_base64'] ?? '' );
	if ( ( $pos = strpos( $b64, 'base64,' ) ) !== false ) $b64 = substr( $b64, $pos + 7 );
	$pdf = $b64 !== '' ? base64_decode( $b64 ) : false;
	if ( $pdf === false || $pdf === '' ) return false;

	$u       = get_userdata( (int) $row['user_id'] );
	$who     = $u ? $u->display_name : ( 'User #' . (int) $row['user_id'] );
	$label   = (string) ( $row['period_label'] ?: ( $row['period_start'] . ' – ' . $row['period_end'] ) );
	$company = site_pulse_get_setting( 'company_name', '' ) ?: site_pulse_get_setting( 'app_name', 'Site Pulse' );

	$fname = sanitize_file_name( 'Expense_Report_' . $who . '_' . $row['period_end'] . '.pdf' );
	$dir   = get_temp_dir();
	$path  = trailingslashit( $dir ) . wp_unique_filename( $dir, $fname );
	if ( file_put_contents( $path, $pdf ) === false ) return false;

	$total   = number_format( (float) $row['total_amount'], 2 );
	$subject = $company . ' — Expense Report: ' . $who . ' (' . $label . ')';
	$body    = "An expense report has been approved and is attached.\n\n"
	         . "Employee: {$who}\nPeriod: {$label}\nTotal due to employee: \${$total}\n\n"
	         . "Sent automatically by {$company}.";
	$sent = wp_mail( $to, $subject, $body, [], [ $path ] );
	@unlink( $path );
	return (bool) $sent;
}

// Stamp a report approved, email accounting, notify the employee. Shared by manual approve + auto-approve.
// $row MUST be a full row (includes pdf_base64). Returns [ 'emailed' => bool, 'row' => public row ].
function site_pulse_finalize_expense_approval( array $row, int $approver_id ): array {
	global $wpdb;
	$now     = current_time( 'mysql' );
	$emailed = site_pulse_email_expense_report_to_ap( $row );
	$wpdb->update( site_pulse_table('expense_reports'), [
		'status'      => 'approved',
		'approved_at' => $now,
		'approved_by' => $approver_id,
		'emailed_at'  => $emailed ? $now : null,
		'reject_note' => null,
		'updated_at'  => $now,
	], [ 'id' => (int) $row['id'] ] );

	$label = (string) ( $row['period_label'] ?: $row['period_end'] );
	$note  = $emailed ? '' : ' (accounting email not configured — set it in Settings → Expense Reports)';
	site_pulse_dispatch_notification( 'expense_report_approved', (int) $row['user_id'],
		'Your expense report for ' . $label . ' was approved.' . $note, (int) $row['id'], 'expense_report' );

	$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE id = %d", (int) $row['id'] ), ARRAY_A );
	return [ 'emailed' => $emailed, 'row' => $fresh ? site_pulse_expense_report_public( $fresh ) : [] ];
}

// TEMPORARY PAUSE (2026-10-06): expense report submission is switched off while the pay-period / lock
// issues get sorted out. To turn submitting back on, change `true` to `false` here (or add
// `add_filter( 'site_pulse_expense_submit_paused', '__return_false' );` in the child theme).
function site_pulse_expense_submit_paused(): bool {
	return (bool) apply_filters( 'site_pulse_expense_submit_paused', true );
}

// Employee submits a pay period for approval; the browser posts the frozen PDF (base64).
add_action( 'wp_ajax_site_pulse_submit_expense_report', 'site_pulse_ajax_submit_expense_report' );
function site_pulse_ajax_submit_expense_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( site_pulse_expense_submit_paused() ) wp_send_json_error( [ 'message' => 'Submitting expense reports is temporarily paused. Your entries are saved — please check back soon.' ] );
	$user_id = site_pulse_effective_user_id();
	if ( ! site_pulse_god_can_override() && ! site_pulse_user_can( $user_id, 'view_expense_overview' ) && ! site_pulse_user_can( $user_id, 'manage_mileage' ) ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$start = sanitize_text_field( $_POST['start'] ?? '' );
	$end   = sanitize_text_field( $_POST['end'] ?? '' );
	if ( $start === '' || $end === '' ) wp_send_json_error( [ 'message' => 'Pick a pay period before submitting.' ] );

	global $wpdb;
	$existing = site_pulse_expense_report_row( $user_id, $start, $end );
	if ( $existing && in_array( $existing['status'], [ 'submitted', 'approved' ], true ) ) {
		wp_send_json_error( [ 'message' => 'This period has already been submitted.' ] );
	}

	$hasE = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM " . site_pulse_table('expenses') . " WHERE user_id = %d AND expense_date BETWEEN %s AND %s", $user_id, $start, $end ) );
	$hasM = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM " . site_pulse_table('mileage_entries') . " WHERE user_id = %d AND entry_date BETWEEN %s AND %s", $user_id, $start, $end ) );
	if ( ! $hasE && ! $hasM ) wp_send_json_error( [ 'message' => 'There is nothing to submit for this period.' ] );

	$pdf   = (string) wp_unslash( $_POST['pdf_base64'] ?? '' );
	if ( $pdf === '' ) wp_send_json_error( [ 'message' => 'Could not build the report PDF — please try again.' ] );
	$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
	$total = round( (float) ( $_POST['total'] ?? 0 ), 2 );
	$prof  = site_pulse_get_user_profile( $user_id );
	$sup   = $prof ? (int) $prof['supervisor_id'] : 0;
	$now   = current_time( 'mysql' );

	$data = [
		'user_id' => $user_id, 'period_start' => $start, 'period_end' => $end, 'period_label' => $label,
		'supervisor_id' => $sup, 'status' => 'submitted', 'total_amount' => $total, 'submitted_at' => $now,
		'approved_at' => null, 'approved_by' => 0, 'emailed_at' => null, 'reject_note' => null,
		'pdf_base64' => $pdf, 'updated_at' => $now,
	];
	if ( $existing ) {
		$wpdb->update( site_pulse_table('expense_reports'), $data, [ 'id' => (int) $existing['id'] ] );
		$id = (int) $existing['id'];
	} else {
		$data['created_at'] = $now;
		$wpdb->insert( site_pulse_table('expense_reports'), $data );
		$id = (int) $wpdb->insert_id;
	}
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE id = %d", $id ), ARRAY_A );

	// Auto-approved employee? Approve on arrival (email + notify), still shown in the queue as approved.
	if ( site_pulse_expense_is_auto_approved( $user_id ) ) {
		$res = site_pulse_finalize_expense_approval( $row, $sup );
		wp_send_json_success( [ 'report' => $res['row'], 'auto_approved' => true ] );
	}

	$u   = get_userdata( $user_id );
	$who = $u ? $u->display_name : 'An employee';
	site_pulse_dispatch_notification( 'expense_report_submitted', $user_id,
		$who . ' submitted an expense report for ' . ( $label ?: $end ) . ' — needs your approval.', $id, 'expense_report' );
	wp_send_json_success( [ 'report' => site_pulse_expense_report_public( $row ), 'auto_approved' => false ] );
}

// Supervisor approves a queued report.
add_action( 'wp_ajax_site_pulse_approve_expense_report', 'site_pulse_ajax_approve_expense_report' );
function site_pulse_ajax_approve_expense_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	$id  = (int) ( $_POST['report_id'] ?? 0 );
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE id = %d", $id ), ARRAY_A );
	if ( ! $row ) wp_send_json_error( [ 'message' => 'Report not found.' ] );
	if ( ! site_pulse_can_act_on_expense_report( $uid, $row ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	if ( $row['status'] === 'approved' ) wp_send_json_success( [ 'report' => site_pulse_expense_report_public( $row ), 'already' => true ] );
	$res = site_pulse_finalize_expense_approval( $row, $uid );
	wp_send_json_success( [ 'report' => $res['row'], 'emailed' => $res['emailed'] ] );
}

// Supervisor rejects / sends a report back (reopens the period for edits).
add_action( 'wp_ajax_site_pulse_reject_expense_report', 'site_pulse_ajax_reject_expense_report' );
function site_pulse_ajax_reject_expense_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid  = site_pulse_effective_user_id();
	$id   = (int) ( $_POST['report_id'] ?? 0 );
	$note = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE id = %d", $id ), ARRAY_A );
	if ( ! $row ) wp_send_json_error( [ 'message' => 'Report not found.' ] );
	if ( ! site_pulse_can_act_on_expense_report( $uid, $row ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	$now = current_time( 'mysql' );
	$wpdb->update( site_pulse_table('expense_reports'),
		[ 'status' => 'rejected', 'reject_note' => $note, 'approved_at' => null, 'approved_by' => 0, 'emailed_at' => null, 'updated_at' => $now ],
		[ 'id' => $id ] );
	$label = (string) ( $row['period_label'] ?: $row['period_end'] );
	$msg   = 'Your expense report for ' . $label . ' was sent back' . ( $note !== '' ? ': ' . $note : ' for edits.' );
	site_pulse_dispatch_notification( 'expense_report_rejected', (int) $row['user_id'], $msg, $id, 'expense_report' );
	$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE id = %d", $id ), ARRAY_A );
	wp_send_json_success( [ 'report' => site_pulse_expense_report_public( $fresh ) ] );
}

// GOD-ONLY: reopen an APPROVED report (e.g. it was submitted with the wrong date range). Deliberately
// not a capability — Glendon wants this un-delegatable so it can't be abused. Same end state as a
// send-back: status rejected (unlocks its dates), employee notified, they resubmit. Logged.
add_action( 'wp_ajax_site_pulse_reopen_expense_report', 'site_pulse_ajax_reopen_expense_report' );
function site_pulse_ajax_reopen_expense_report(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_god_can_override() ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	$id   = (int) ( $_POST['report_id'] ?? 0 );
	$note = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE id = %d", $id ), ARRAY_A );
	if ( ! $row ) wp_send_json_error( [ 'message' => 'Report not found.' ] );
	if ( $row['status'] !== 'approved' ) wp_send_json_error( [ 'message' => 'Only approved reports can be reopened.' ] );
	$wpdb->update( site_pulse_table('expense_reports'),
		[ 'status' => 'rejected', 'reject_note' => $note, 'approved_at' => null, 'approved_by' => 0, 'emailed_at' => null, 'updated_at' => current_time( 'mysql' ) ],
		[ 'id' => $id ] );
	$label = (string) ( $row['period_label'] ?: ( $row['period_start'] . ' – ' . $row['period_end'] ) );
	site_pulse_dispatch_notification( 'expense_report_rejected', (int) $row['user_id'],
		'Your approved expense report for ' . $label . ' was reopened' . ( $note !== '' ? ': ' . $note : ' — please review and resubmit.' ), $id, 'expense_report' );
	site_pulse_log( 'expense_report_reopened', 'Reopened an approved expense report', [
		'report_id' => $id, 'user_id' => (int) $row['user_id'], 'period' => $row['period_start'] . '..' . $row['period_end'],
		'was_approved_by' => (int) $row['approved_by'], 'was_approved_at' => $row['approved_at'], 'note' => $note,
	] );
	wp_send_json_success( [] );
}

// Toggle auto-approve for one employee. Turning it ON also clears any of their already-queued submissions.
add_action( 'wp_ajax_site_pulse_set_expense_auto_approve', 'site_pulse_ajax_set_expense_auto_approve' );
function site_pulse_ajax_set_expense_auto_approve(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	if ( ! site_pulse_can_approve_expense_reports( $uid ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	$emp = (int) ( $_POST['user_id'] ?? 0 );
	$on  = ! empty( $_POST['on'] ) && $_POST['on'] !== '0' && $_POST['on'] !== 'false';
	if ( ! $emp ) wp_send_json_error( [ 'message' => 'No employee specified.' ] );
	site_pulse_expense_auto_approve_toggle( $emp, $on, $uid );
	// Approve this employee's already-queued reports in the background (inline emailing can time out).
	if ( $on && ! wp_next_scheduled( 'site_pulse_expense_auto_sweep' ) ) wp_schedule_single_event( time(), 'site_pulse_expense_auto_sweep' );
	wp_send_json_success( [ 'auto_approve' => site_pulse_expense_auto_approved_ids(), 'on' => $on ] );
}

// The supervisor's approval queue: their team's submitted (top) + already-actioned reports.
add_action( 'wp_ajax_site_pulse_get_expense_approvals', 'site_pulse_ajax_get_expense_approvals' );
function site_pulse_ajax_get_expense_approvals(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	if ( ! site_pulse_can_approve_expense_reports( $uid ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	// Self-heal stuck auto-approve reports in the BACKGROUND — each approval emails a PDF, so doing it
	// inline here timed the queue out (it spun forever). The sweep is idempotent.
	if ( ! wp_next_scheduled( 'site_pulse_expense_auto_sweep' ) ) wp_schedule_single_event( time(), 'site_pulse_expense_auto_sweep' );
	global $wpdb;
	$t   = site_pulse_table('expense_reports');
	$all = site_pulse_god_can_override() || site_pulse_user_can( $uid, 'manage_mileage' );
	if ( $all ) {
		$rows = $wpdb->get_results( "SELECT * FROM $t WHERE status IN ( 'submitted', 'approved', 'rejected' ) ORDER BY ( status = 'submitted' ) DESC, submitted_at DESC LIMIT 400", ARRAY_A ) ?: [];
	} else {
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM $t WHERE supervisor_id = %d AND status IN ( 'submitted', 'approved', 'rejected' ) ORDER BY ( status = 'submitted' ) DESC, submitted_at DESC LIMIT 400", $uid ), ARRAY_A ) ?: [];
	}
	wp_send_json_success( [
		'reports'      => array_map( 'site_pulse_expense_report_public', $rows ),
		'auto_approve' => site_pulse_expense_auto_approved_ids(),
		'can_view_all' => $all,
	] );
}

// The company-wide archive of APPROVED reports (special view capability).
add_action( 'wp_ajax_site_pulse_get_approved_expense_reports', 'site_pulse_ajax_get_approved_expense_reports' );
function site_pulse_ajax_get_approved_expense_reports(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	if ( ! site_pulse_can_view_approved_expense_reports( $uid ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	global $wpdb;
	$t     = site_pulse_table('expense_reports');
	$where = "WHERE status = 'approved'";
	$vals  = [];
	$start = sanitize_text_field( $_POST['start'] ?? '' );
	$end   = sanitize_text_field( $_POST['end'] ?? '' );
	$emp   = (int) ( $_POST['user'] ?? 0 );
	if ( $start ) { $where .= " AND period_end >= %s";   $vals[] = $start; }
	if ( $end )   { $where .= " AND period_start <= %s"; $vals[] = $end; }
	if ( $emp )   { $where .= " AND user_id = %d";        $vals[] = $emp; }
	$sql  = "SELECT * FROM $t $where ORDER BY approved_at DESC LIMIT 500";
	$rows = $vals ? $wpdb->get_results( $wpdb->prepare( $sql, ...$vals ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );
	wp_send_json_success( [ 'reports' => array_map( 'site_pulse_expense_report_public', $rows ?: [] ) ] );
}

// Fetch a report's frozen PDF (base64) for download — owner, its approver, or an archive viewer.
add_action( 'wp_ajax_site_pulse_get_expense_report_pdf', 'site_pulse_ajax_get_expense_report_pdf' );
function site_pulse_ajax_get_expense_report_pdf(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	$id  = (int) ( $_POST['report_id'] ?? 0 );
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('expense_reports') . " WHERE id = %d", $id ), ARRAY_A );
	if ( ! $row ) wp_send_json_error( [ 'message' => 'Report not found.' ] );
	$own = (int) $row['user_id'] === site_pulse_effective_user_id();
	if ( ! $own && ! site_pulse_can_act_on_expense_report( $uid, $row ) && ! site_pulse_can_view_approved_expense_reports( $uid ) ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}
	$b64 = (string) ( $row['pdf_base64'] ?? '' );
	if ( $b64 === '' ) wp_send_json_error( [ 'message' => 'No PDF stored for this report.' ] );
	wp_send_json_success( [ 'pdf_base64' => $b64, 'filename' => sanitize_file_name( 'Expense_Report_' . $row['period_end'] . '.pdf' ) ] );
}

// Settings → Expense Reports: the accounting (AP) email that approved reports are sent to.
add_action( 'wp_ajax_site_pulse_admin_save_expense_ap_email', 'site_pulse_ajax_admin_save_expense_ap_email' );
function site_pulse_ajax_admin_save_expense_ap_email(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;
	$email = sanitize_email( (string) wp_unslash( $_POST['email'] ?? '' ) );
	if ( $email !== '' && ! is_email( $email ) ) wp_send_json_error( [ 'message' => 'Enter a valid email address.' ] );
	site_pulse_set_setting( 'expense_ap_email', $email );
	wp_send_json_success( [ 'email' => $email ] );
}

add_action( 'wp_ajax_site_pulse_save_expense', 'site_pulse_ajax_save_expense' );
function site_pulse_ajax_save_expense(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();

	global $wpdb;
	$id       = (int) ( $_POST['id'] ?? 0 );
	$section  = sanitize_text_field( $_POST['section'] ?? 'B' );
	if ( ! site_pulse_can_expense_section( $user_id, $section ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	$sections = site_pulse_expense_sections();
	if ( ! isset( $sections[ $section ] ) ) wp_send_json_error( [ 'message' => 'Unknown expense section.' ] );

	$category = sanitize_text_field( $_POST['category'] ?? '' );
	if ( $sections[ $section ]['categories'] && ! isset( $sections[ $section ]['categories'][ $category ] ) ) {
		wp_send_json_error( [ 'message' => 'Please choose a category.' ] );
	}

	$date = sanitize_text_field( $_POST['expense_date'] ?? '' );
	if ( ! $date ) wp_send_json_error( [ 'message' => 'A date is required.' ] );

	// Locked-period guard: once a period is submitted (or approved) its expenses freeze. God can override.
	if ( ! site_pulse_god_can_override() && site_pulse_expense_report_for_date( $user_id, $date ) ) {
		wp_send_json_error( [ 'code' => 'period_locked', 'message' => 'This pay period has been submitted for approval and can no longer be edited. Ask your supervisor to send it back if you need to change it.' ] );
	}

	$amount = round( (float) ( $_POST['amount'] ?? 0 ), 2 );
	if ( $amount <= 0 ) wp_send_json_error( [ 'message' => 'Enter an amount greater than zero.' ] );

	$now  = current_time( 'mysql' );
	$data = [
		'user_id'          => $user_id,
		'section'          => $section,
		'expense_date'     => $date,
		'category'         => $category,
		// wp_unslash() before sanitizing: WordPress slash-escapes $_POST, so without it an
		// apostrophe ("Wendy's") gets stored with a literal backslash ("Wendy\'s").
		'description'      => sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) ),
		'place'            => sanitize_text_field( wp_unslash( $_POST['place'] ?? '' ) ),
		'business_purpose' => sanitize_text_field( wp_unslash( $_POST['business_purpose'] ?? '' ) ),
		'attendees'        => sanitize_text_field( wp_unslash( $_POST['attendees'] ?? '' ) ),
		'store_number'     => sanitize_text_field( wp_unslash( $_POST['store_number'] ?? '' ) ),
		// Sections with a fixed category list derive the GL account from the category; sections
		// without one (E) take the per-line account the user entered.
		'account_code'     => $sections[ $section ]['categories']
			? site_pulse_expense_account( $section, $category )
			: sanitize_text_field( wp_unslash( $_POST['account_code'] ?? '' ) ),
		'amount'           => $amount,
		// Business Meals only: 'business' or 'personal'. Personal meals have the tip removed from the
		// reimbursed amount client-side (tip isn't reimbursed); stored for the record + report.
		'meal_type'        => in_array( $_POST['meal_type'] ?? '', [ 'business', 'personal' ], true ) ? sanitize_text_field( $_POST['meal_type'] ) : null,
		'updated_at'       => $now,
	];

	$is_admin = site_pulse_user_can( $user_id, 'manage_mileage' ) || site_pulse_god_can_override();
	$old_receipt = '';
	if ( $id ) {
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, receipt_path FROM " . site_pulse_table('expenses') . " WHERE id = %d", $id ), ARRAY_A );
		if ( ! $existing ) wp_send_json_error( [ 'message' => 'Expense not found.' ] );
		if ( (int) $existing['user_id'] !== $user_id && ! $is_admin ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
		$old_receipt = (string) ( $existing['receipt_path'] ?? '' );
	}

	// Receipt REQUIRED on every expense (accounting policy). The row must end up with a receipt:
	// either a new photo in this request, or (on edit) an existing one that isn't being removed.
	// Server-side backstop for the client check, so a receiptless expense can't be saved via the API.
	$has_new_receipt      = ! empty( $_POST['receipt'] );
	$keeps_existing_receipt = $id && $old_receipt !== '' && empty( $_POST['receipt_remove'] );
	if ( ! $has_new_receipt && ! $keeps_existing_receipt ) {
		wp_send_json_error( [ 'code' => 'receipt_required', 'message' => 'A receipt photo is required for every expense. Please attach one before saving.' ] );
	}

	// A NEWLY uploaded receipt must belong to the CURRENT pay period (no old receipts). Checks the
	// date the scanner read off the receipt (when it read one) and the expense date. Existing
	// receipts on edits aren't re-checked. Skipped when no pay period is configured; god can override.
	if ( $has_new_receipt && ! site_pulse_god_can_override() && ( $period = site_pulse_current_expense_period() ) ) {
		$receipt_date = sanitize_text_field( wp_unslash( $_POST['receipt_date'] ?? '' ) );
		foreach ( [ $receipt_date, $date ] as $d ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) continue;
			if ( $d < $period['start'] || $d > $period['end'] ) {
				wp_send_json_error( [ 'code' => 'receipt_out_of_period', 'message' => sprintf(
					'Only receipts from the current pay period (%s – %s) can be submitted. This one is dated %s.',
					date_i18n( 'M j, Y', strtotime( $period['start'] ) ),
					date_i18n( 'M j, Y', strtotime( $period['end'] ) ),
					date_i18n( 'M j, Y', strtotime( $d ) )
				) ] );
			}
		}
	}

	// Duplicate-receipt guard: on a NEW line (not an edit), block one that exactly matches an expense
	// this user already has in the same section — same date AND amount — which is almost always the
	// same receipt entered twice. The client offers a one-tap "add anyway" that resubmits with
	// allow_duplicate=1. Runs BEFORE the receipt image is saved so a rejected dupe leaves no orphan file.
	if ( ! $id && empty( $_POST['allow_duplicate'] ) ) {
		$dupe = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, place FROM " . site_pulse_table('expenses') . "
			 WHERE user_id = %d AND section = %s AND expense_date = %s AND amount = %f
			 ORDER BY id DESC LIMIT 1",
			$user_id, $section, $date, $amount
		), ARRAY_A );
		if ( $dupe ) {
			$sec_label = $sections[ $section ]['label'] ?? '';
			$where     = ! empty( $dupe['place'] ) ? ' at ' . $dupe['place'] : '';
			wp_send_json_error( [
				'code'        => 'duplicate',
				'existing_id' => (int) $dupe['id'],
				'message'     => sprintf(
					'You already logged a%s expense for %s totaling $%s%s. This looks like the same receipt entered twice. Add it anyway?',
					$sec_label !== '' ? ' ' . $sec_label : '',
					$date,
					number_format( $amount, 2 ),
					$where
				),
			] );
		}
	}

	// Receipt image: a new base64 photo replaces; receipt_remove clears; otherwise the existing
	// one is left untouched (receipt_path simply omitted from $data on update).
	if ( ! empty( $_POST['receipt'] ) ) {
		$saved = site_pulse_save_receipt_image( $user_id, (string) $_POST['receipt'] );
		if ( $saved !== '' ) {
			$data['receipt_path'] = $saved;
			if ( $old_receipt !== '' && $old_receipt !== $saved ) site_pulse_delete_receipt_file( $old_receipt );
		}
	} elseif ( ! empty( $_POST['receipt_remove'] ) ) {
		$data['receipt_path'] = '';
		if ( $old_receipt !== '' ) site_pulse_delete_receipt_file( $old_receipt );
	}

	if ( $id ) {
		$wpdb->update( site_pulse_table('expenses'), $data, [ 'id' => $id ] );
	} else {
		$data['created_at'] = $now;
		$wpdb->insert( site_pulse_table('expenses'), $data );
		$id = (int) $wpdb->insert_id;
	}

	// Remember this user's Charge To as the sticky default for their next expense/mileage form.
	if ( '' !== (string) $data['store_number'] ) update_user_meta( $user_id, '_sp_last_charge_to', (string) $data['store_number'] );

	wp_send_json_success( [ 'id' => $id, 'receipt_url' => site_pulse_receipt_url( $data['receipt_path'] ?? $old_receipt ) ] );
}

/* ============================================================================
   Forms library — upload / list / replace / delete (uploads/sp-forms/<random>.<ext>)
   View gated on 'view_forms'; create gated on 'upload_forms'; delete/replace limited
   to the uploader or a god. Forms are shared company-wide, filed under a repository
   (training / kitchen / foh / misc).
   ============================================================================ */

// The repositories a brand-new install starts with. Editable via Settings → Forms.
function site_pulse_form_default_categories(): array {
	return [ 'training' => 'Training', 'kitchen' => 'Kitchen', 'foh' => 'FOH', 'misc' => 'Misc' ];
}

// The live repositories (key => label), ordered. Stored as a JSON [{key,label},…] setting so
// admins can add / rename / delete them; falls back to the defaults when unset. Per-request cached.
function site_pulse_form_categories(): array {
	static $cache = null;
	if ( $cache !== null ) return $cache;

	$raw = site_pulse_get_setting( 'form_categories', '' );
	if ( $raw !== '' ) {
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			$out = [];
			foreach ( $decoded as $c ) {
				if ( ! is_array( $c ) ) continue;
				$key   = sanitize_key( (string) ( $c['key'] ?? '' ) );
				$label = trim( (string) ( $c['label'] ?? '' ) );
				if ( $key !== '' && $label !== '' ) $out[ $key ] = $label;
			}
			if ( $out ) { $cache = $out; return $cache; }
		}
	}
	$cache = site_pulse_form_default_categories();
	return $cache;
}

// The full nested structure: [ catKey => [ 'label' => …, 'children' => [ subKey => subLabel ] ] ].
// Children come from each stored category's optional `children` array; categories without
// sub-folders get an empty children list. Drives the 3-level nav + sub-folder pickers/filters.
function site_pulse_form_category_tree(): array {
	$flat = site_pulse_form_categories();             // top-level key => label (validated, ordered)
	$raw  = site_pulse_get_setting( 'form_categories', '' );
	$kids = [];
	$vis  = [];
	if ( $raw !== '' ) {
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			foreach ( $decoded as $c ) {
				if ( ! is_array( $c ) ) continue;
				$ckey = sanitize_key( (string) ( $c['key'] ?? '' ) );
				if ( $ckey === '' ) continue;
				$children = [];
				foreach ( (array) ( $c['children'] ?? [] ) as $sub ) {
					if ( ! is_array( $sub ) ) continue;
					$skey   = sanitize_key( (string) ( $sub['key'] ?? '' ) );
					$slabel = trim( (string) ( $sub['label'] ?? '' ) );
					if ( $skey !== '' && $slabel !== '' ) $children[ $skey ] = $slabel;
				}
				$kids[ $ckey ] = $children;
				$vis[ $ckey ]  = ! array_key_exists( 'visible', $c ) || ! empty( $c['visible'] ); // default ON
			}
		}
	}
	$tree = [];
	foreach ( $flat as $key => $label ) {
		$tree[ $key ] = [ 'label' => $label, 'children' => $kids[ $key ] ?? [], 'visible' => $vis[ $key ] ?? true ];
	}
	return $tree;
}

// Sub-folder map [subKey => subLabel] for one category (empty if it has none).
function site_pulse_form_subfolders( string $category ): array {
	$tree = site_pulse_form_category_tree();
	return $tree[ $category ]['children'] ?? [];
}

// Allowed upload extensions → the friendly "Format" family shown in the list.
function site_pulse_form_formats(): array {
	return [
		'pdf'  => 'PDF',
		'doc'  => 'Word',  'docx' => 'Word',
		'xls'  => 'Excel', 'xlsx' => 'Excel', 'csv' => 'Excel',
		'ppt'  => 'PowerPoint', 'pptx' => 'PowerPoint',
		'txt'  => 'Text',
		'png'  => 'Image', 'jpg' => 'Image', 'jpeg' => 'Image', 'gif' => 'Image', 'webp' => 'Image',
	];
}

function site_pulse_forms_basedir(): array {
	$up  = wp_upload_dir();
	$dir = trailingslashit( $up['basedir'] ) . 'sp-forms';
	if ( ! file_exists( $dir ) ) wp_mkdir_p( $dir );
	return [ 'dir' => $dir, 'url' => trailingslashit( $up['baseurl'] ) . 'sp-forms' ];
}

function site_pulse_form_url( string $path ): string {
	if ( $path === '' ) return '';
	$up = wp_upload_dir();
	return trailingslashit( $up['baseurl'] ) . ltrim( $path, '/' );
}

function site_pulse_delete_form_file( string $path ): void {
	if ( $path === '' ) return;
	$up   = wp_upload_dir();
	$base = trailingslashit( $up['basedir'] ) . 'sp-forms/';
	$full = trailingslashit( $up['basedir'] ) . ltrim( $path, '/' );
	if ( strpos( $full, $base ) === 0 && is_file( $full ) ) @unlink( $full );
}

// Validate + store an uploaded $_FILES entry. Returns ['path','name','format','size'] on success
// or a string error message on failure.
function site_pulse_save_form_file( int $user_id, array $file ) {
	if ( ! isset( $file['error'] ) || $file['error'] !== UPLOAD_ERR_OK ) return 'The file failed to upload.';
	if ( ! is_uploaded_file( $file['tmp_name'] ) ) return 'Invalid upload.';
	$size = (int) ( $file['size'] ?? 0 );
	if ( $size <= 0 ) return 'The file is empty.';
	if ( $size > 25 * 1024 * 1024 ) return 'The file is too large (25 MB max).';

	$orig = (string) ( $file['name'] ?? 'form' );
	$ext  = strtolower( pathinfo( $orig, PATHINFO_EXTENSION ) );
	$formats = site_pulse_form_formats();
	if ( ! isset( $formats[ $ext ] ) ) return 'Unsupported file type. Allowed: PDF, Word, Excel, PowerPoint, images, text.';

	// Cross-check the real type so a renamed executable can't sneak in.
	$check = wp_check_filetype_and_ext( $file['tmp_name'], $orig );
	if ( empty( $check['ext'] ) && ! in_array( $ext, [ 'csv', 'txt' ], true ) ) return 'The file type could not be verified.';

	$base = site_pulse_forms_basedir();
	$name = 'f' . $user_id . '-' . time() . '-' . wp_generate_password( 10, false, false ) . '.' . $ext;
	$dest = trailingslashit( $base['dir'] ) . $name;
	if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) return 'Could not save the file.';

	return [
		'path'   => 'sp-forms/' . $name,
		'name'   => sanitize_file_name( $orig ),
		'format' => $formats[ $ext ],
		'size'   => $size,
	];
}

// Shape a DB row for the client. `can_edit` = uploader (with upload_forms) or god.
function site_pulse_form_present( array $r, int $user_id, bool $is_god, bool $can_upload ): array {
	$ts       = ! empty( $r['created_at'] ) ? strtotime( $r['created_at'] ) : 0;
	$can_edit = $is_god || ( $can_upload && (int) $r['uploaded_by'] === $user_id );
	$cats     = site_pulse_form_categories();
	$catkey   = (string) $r['category'];
	$subkey   = (string) ( $r['sub_category'] ?? '' );
	$subs     = $subkey !== '' ? site_pulse_form_subfolders( $catkey ) : [];
	return [
		'id'             => (int) $r['id'],
		'name'           => (string) $r['name'],
		'category'       => $catkey,
		'category_label' => $cats[ $catkey ] ?? $catkey,
		'sub_category'   => $subkey,
		'sub_label'      => $subs[ $subkey ] ?? '',
		'type_label' => (string) ( $r['type_label'] ?? '' ),
		'format'     => (string) ( $r['file_format'] ?? '' ),
		'file_name'  => (string) ( $r['file_name'] ?? '' ),
		'size'       => (int) ( $r['file_size'] ?? 0 ),
		'url'        => site_pulse_form_url( (string) $r['file_path'] ),
		'date'       => $ts ? date( 'Y-m-d', $ts ) : '',
		'date_label' => $ts ? date_i18n( 'M j, Y', $ts ) : '',
		'can_edit'   => $can_edit,
	];
}

// Fetch + present one form for the acting user (used after upload/replace).
function site_pulse_form_row( int $id, int $user_id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('forms') . " WHERE id = %d", $id ), ARRAY_A );
	if ( ! $row ) return null;
	$is_god     = site_pulse_god_can_override();
	$can_upload = $is_god || site_pulse_user_can( $user_id, 'upload_forms' );
	return site_pulse_form_present( $row, $user_id, $is_god, $can_upload );
}

add_action( 'wp_ajax_site_pulse_get_forms', 'site_pulse_ajax_get_forms' );
function site_pulse_ajax_get_forms(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$is_god  = site_pulse_god_can_override();
	if ( ! $user_id || ! ( $is_god || site_pulse_user_can( $user_id, 'view_forms' ) || site_pulse_user_can( $user_id, 'upload_forms' ) ) ) wp_send_json_error( [ 'message' => 'You do not have permission to view forms.' ] );
	$category = sanitize_key( $_POST['category'] ?? '' );
	$is_all   = ( $category === 'all' );   // the "All" view lists every repository's forms
	if ( ! $is_all && ! isset( site_pulse_form_categories()[ $category ] ) ) wp_send_json_error( [ 'message' => 'Unknown repository.' ] );

	// Hidden repositories are invisible to staff (those without manage_settings); admins/god still see
	// them. This applies to direct category access AND the cross-repository "All" view.
	$sees_hidden = $is_god || site_pulse_user_can( $user_id, 'manage_settings' );
	$hidden_keys = [];
	if ( ! $sees_hidden ) {
		foreach ( site_pulse_form_category_tree() as $hk => $hc ) if ( empty( $hc['visible'] ) ) $hidden_keys[] = $hk;
	}
	if ( ! $is_all && in_array( $category, $hidden_keys, true ) ) wp_send_json_error( [ 'message' => 'Unknown repository.' ] );

	global $wpdb;
	$tbl = site_pulse_table('forms');
	if ( $is_all ) {
		if ( $hidden_keys ) {
			$ph   = implode( ',', array_fill( 0, count( $hidden_keys ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $tbl WHERE category NOT IN ($ph) ORDER BY created_at DESC", ...$hidden_keys ), ARRAY_A ) ?: [];
		} else {
			$rows = $wpdb->get_results( "SELECT * FROM $tbl ORDER BY created_at DESC", ARRAY_A ) ?: [];
		}
	} else {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $tbl WHERE category = %s ORDER BY created_at DESC", $category ), ARRAY_A ) ?: [];
	}
	$can_upload = $is_god || site_pulse_user_can( $user_id, 'upload_forms' );
	$forms = array_map( fn( $r ) => site_pulse_form_present( $r, $user_id, $is_god, $can_upload ), $rows );
	wp_send_json_success( [ 'forms' => $forms, 'can_upload' => $can_upload ] );
}

add_action( 'wp_ajax_site_pulse_upload_form', 'site_pulse_ajax_upload_form' );
function site_pulse_ajax_upload_form(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	if ( ! $user_id || ! ( site_pulse_god_can_override() || site_pulse_user_can( $user_id, 'upload_forms' ) ) ) wp_send_json_error( [ 'message' => 'You do not have permission to upload forms.' ] );

	$name         = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
	$category     = sanitize_key( $_POST['category'] ?? '' );
	$sub_category = sanitize_key( $_POST['sub_category'] ?? '' );
	$type_label   = sanitize_text_field( wp_unslash( $_POST['type_label'] ?? '' ) );
	if ( $name === '' ) wp_send_json_error( [ 'message' => 'Please give the form a name.' ] );
	if ( ! isset( site_pulse_form_categories()[ $category ] ) ) wp_send_json_error( [ 'message' => 'Choose a repository.' ] );
	// A sub-folder is optional, but if given it must belong to the chosen repository.
	if ( $sub_category !== '' && ! isset( site_pulse_form_subfolders( $category )[ $sub_category ] ) ) $sub_category = '';
	if ( empty( $_FILES['file'] ) ) wp_send_json_error( [ 'message' => 'Please choose a file to upload.' ] );

	$saved = site_pulse_save_form_file( $user_id, $_FILES['file'] );
	if ( is_string( $saved ) ) wp_send_json_error( [ 'message' => $saved ] );

	global $wpdb;
	$now = current_time( 'mysql' );
	$wpdb->insert( site_pulse_table('forms'), [
		'name'         => $name,
		'category'     => $category,
		'sub_category' => $sub_category ?: null,
		'type_label'   => $type_label,
		'file_path'   => $saved['path'],
		'file_name'   => $saved['name'],
		'file_format' => $saved['format'],
		'file_size'   => $saved['size'],
		'uploaded_by' => $user_id,
		'created_at'  => $now,
		'updated_at'  => $now,
	] );
	$id = (int) $wpdb->insert_id;
	if ( ! $id ) { site_pulse_delete_form_file( $saved['path'] ); wp_send_json_error( [ 'message' => 'Could not save the form.' ] ); }
	wp_send_json_success( [ 'form' => site_pulse_form_row( $id, $user_id ) ] );
}

add_action( 'wp_ajax_site_pulse_replace_form', 'site_pulse_ajax_replace_form' );
function site_pulse_ajax_replace_form(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$id      = (int) ( $_POST['id'] ?? 0 );

	global $wpdb;
	$tbl = site_pulse_table('forms');
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $tbl WHERE id = %d", $id ), ARRAY_A );
	if ( ! $row ) wp_send_json_error( [ 'message' => 'Form not found.' ] );

	$is_god = site_pulse_god_can_override();
	$owner  = (int) $row['uploaded_by'];
	if ( ! ( $is_god || ( site_pulse_user_can( $user_id, 'upload_forms' ) && $owner === $user_id ) ) ) wp_send_json_error( [ 'message' => 'You can only replace forms you uploaded.' ] );

	$update = [ 'updated_at' => current_time( 'mysql' ) ];
	if ( isset( $_POST['name'] ) ) {
		$n = sanitize_text_field( wp_unslash( $_POST['name'] ) );
		if ( $n === '' ) wp_send_json_error( [ 'message' => 'The name cannot be empty.' ] );
		$update['name'] = $n;
	}
	if ( isset( $_POST['type_label'] ) ) $update['type_label'] = sanitize_text_field( wp_unslash( $_POST['type_label'] ) );
	// Allow moving the form into / out of a sub-folder of its repository on edit.
	if ( isset( $_POST['sub_category'] ) ) {
		$sub = sanitize_key( $_POST['sub_category'] );
		$update['sub_category'] = ( $sub !== '' && isset( site_pulse_form_subfolders( (string) $row['category'] )[ $sub ] ) ) ? $sub : null;
	}

	// A new file is optional — replace just the name/type if none is sent.
	if ( ! empty( $_FILES['file'] ) && isset( $_FILES['file']['error'] ) && $_FILES['file']['error'] === UPLOAD_ERR_OK ) {
		$saved = site_pulse_save_form_file( $user_id, $_FILES['file'] );
		if ( is_string( $saved ) ) wp_send_json_error( [ 'message' => $saved ] );
		site_pulse_delete_form_file( (string) $row['file_path'] );
		$update['file_path']   = $saved['path'];
		$update['file_name']   = $saved['name'];
		$update['file_format'] = $saved['format'];
		$update['file_size']   = $saved['size'];
	}

	$wpdb->update( $tbl, $update, [ 'id' => $id ] );
	wp_send_json_success( [ 'form' => site_pulse_form_row( $id, $user_id ) ] );
}

add_action( 'wp_ajax_site_pulse_delete_form', 'site_pulse_ajax_delete_form' );
function site_pulse_ajax_delete_form(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$id      = (int) ( $_POST['id'] ?? 0 );

	global $wpdb;
	$tbl = site_pulse_table('forms');
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $tbl WHERE id = %d", $id ), ARRAY_A );
	if ( ! $row ) wp_send_json_error( [ 'message' => 'Form not found.' ] );

	$is_god = site_pulse_god_can_override();
	$owner  = (int) $row['uploaded_by'];
	if ( ! ( $is_god || ( site_pulse_user_can( $user_id, 'upload_forms' ) && $owner === $user_id ) ) ) wp_send_json_error( [ 'message' => 'You can only delete forms you uploaded.' ] );

	site_pulse_delete_form_file( (string) $row['file_path'] );
	$wpdb->delete( $tbl, [ 'id' => $id ] );
	wp_send_json_success( [ 'id' => $id ] );
}

// Read a posted id list that may arrive as ids[] or as a JSON string.
function site_pulse_form_ids_param(): array {
	$raw = $_POST['ids'] ?? '';
	if ( is_string( $raw ) ) $raw = json_decode( wp_unslash( $raw ), true );
	if ( ! is_array( $raw ) ) return [];
	return array_values( array_unique( array_filter( array_map( 'intval', $raw ) ) ) );
}

// Bulk delete selected forms. Needs upload_forms; only deletes forms you own (god deletes any).
add_action( 'wp_ajax_site_pulse_bulk_delete_forms', 'site_pulse_ajax_bulk_delete_forms' );
function site_pulse_ajax_bulk_delete_forms(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$is_god  = site_pulse_god_can_override();
	if ( ! $user_id || ! ( $is_god || site_pulse_user_can( $user_id, 'upload_forms' ) ) ) wp_send_json_error( [ 'message' => 'You do not have permission to delete forms.' ] );

	$ids = site_pulse_form_ids_param();
	if ( ! $ids ) wp_send_json_error( [ 'message' => 'No forms selected.' ] );

	global $wpdb;
	$tbl = site_pulse_table('forms');
	$deleted = 0; $skipped = 0;
	foreach ( $ids as $id ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, uploaded_by, file_path FROM $tbl WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) continue;
		if ( ! ( $is_god || (int) $row['uploaded_by'] === $user_id ) ) { $skipped++; continue; }
		site_pulse_delete_form_file( (string) $row['file_path'] );
		$wpdb->delete( $tbl, [ 'id' => (int) $id ] );
		$deleted++;
	}
	wp_send_json_success( [ 'deleted' => $deleted, 'skipped' => $skipped ] );
}

// Bulk move selected forms to another repository (optionally a sub-folder of it). Needs
// upload_forms; only moves forms you own (god moves any). Sub-folders don't carry across, so a
// move clears sub_category unless a valid sub-folder of the destination is given.
add_action( 'wp_ajax_site_pulse_move_forms', 'site_pulse_ajax_move_forms' );
function site_pulse_ajax_move_forms(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$is_god  = site_pulse_god_can_override();
	if ( ! $user_id || ! ( $is_god || site_pulse_user_can( $user_id, 'upload_forms' ) ) ) wp_send_json_error( [ 'message' => 'You do not have permission to move forms.' ] );

	$category = sanitize_key( $_POST['category'] ?? '' );
	if ( ! isset( site_pulse_form_categories()[ $category ] ) ) wp_send_json_error( [ 'message' => 'Choose a destination repository.' ] );
	$sub = sanitize_key( $_POST['sub_category'] ?? '' );
	if ( $sub !== '' && ! isset( site_pulse_form_subfolders( $category )[ $sub ] ) ) $sub = '';

	$ids = site_pulse_form_ids_param();
	if ( ! $ids ) wp_send_json_error( [ 'message' => 'No forms selected.' ] );

	global $wpdb;
	$tbl = site_pulse_table('forms');
	$now = current_time( 'mysql' );
	$moved = 0; $skipped = 0;
	foreach ( $ids as $id ) {
		$owner = $wpdb->get_var( $wpdb->prepare( "SELECT uploaded_by FROM $tbl WHERE id = %d", $id ) );
		if ( $owner === null ) continue;
		if ( ! ( $is_god || (int) $owner === $user_id ) ) { $skipped++; continue; }
		$wpdb->update( $tbl, [ 'category' => $category, 'sub_category' => $sub ?: null, 'updated_at' => $now ], [ 'id' => (int) $id ] );
		$moved++;
	}
	wp_send_json_success( [ 'moved' => $moved, 'skipped' => $skipped ] );
}

// Bulk download — zip the selected forms and stream the archive. Open to any forms viewer.
add_action( 'wp_ajax_site_pulse_download_forms', 'site_pulse_ajax_download_forms' );
function site_pulse_ajax_download_forms(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$is_god  = site_pulse_god_can_override();
	if ( ! $user_id || ! ( $is_god || site_pulse_user_can( $user_id, 'view_forms' ) || site_pulse_user_can( $user_id, 'upload_forms' ) ) ) wp_send_json_error( [ 'message' => 'You do not have permission to download forms.' ] );

	$ids = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_values( array_unique( array_filter( array_map( 'intval', $_POST['ids'] ) ) ) ) : [];
	if ( ! $ids ) wp_send_json_error( [ 'message' => 'No forms selected.' ] );
	if ( ! class_exists( 'ZipArchive' ) ) wp_send_json_error( [ 'message' => 'Zip downloads are not available on this server.' ] );

	global $wpdb;
	$place = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('forms') . " WHERE id IN ($place)", $ids ), ARRAY_A ) ?: [];
	if ( ! $rows ) wp_send_json_error( [ 'message' => 'Forms not found.' ] );

	$up   = wp_upload_dir();
	$base = trailingslashit( $up['basedir'] ) . 'sp-forms/';
	$tmp  = wp_tempnam( 'sp-forms-zip' );
	$zip  = new ZipArchive();
	if ( $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) { @unlink( $tmp ); wp_send_json_error( [ 'message' => 'Could not create the archive.' ] ); }

	$used = [];
	$count = 0;
	foreach ( $rows as $r ) {
		$full = trailingslashit( $up['basedir'] ) . ltrim( (string) $r['file_path'], '/' );
		if ( strpos( $full, $base ) !== 0 || ! is_file( $full ) ) continue;   // stay inside sp-forms/
		$name = sanitize_file_name( $r['file_name'] ?: basename( (string) $r['file_path'] ) );
		if ( $name === '' ) $name = 'form-' . (int) $r['id'];
		$ext = strtolower( pathinfo( (string) $r['file_path'], PATHINFO_EXTENSION ) );
		if ( $ext && strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) !== $ext ) $name .= '.' . $ext;
		$entry = $name; $i = 2;
		while ( isset( $used[ strtolower( $entry ) ] ) ) {
			$b = pathinfo( $name, PATHINFO_FILENAME ); $e = pathinfo( $name, PATHINFO_EXTENSION );
			$entry = $b . ' (' . $i . ')' . ( $e ? '.' . $e : '' ); $i++;
		}
		$used[ strtolower( $entry ) ] = true;
		if ( $zip->addFile( $full, $entry ) ) $count++;
	}
	$zip->close();

	if ( ! $count ) { @unlink( $tmp ); wp_send_json_error( [ 'message' => 'None of the selected forms could be downloaded.' ] ); }

	nocache_headers();
	header( 'Content-Type: application/zip' );
	header( 'Content-Disposition: attachment; filename="forms-' . date( 'Y-m-d' ) . '.zip"' );
	header( 'Content-Length: ' . filesize( $tmp ) );
	readfile( $tmp );
	@unlink( $tmp );
	exit;
}

// Settings → Forms: the repository list with each one's form count.
add_action( 'wp_ajax_site_pulse_get_form_settings', 'site_pulse_ajax_get_form_settings' );
function site_pulse_ajax_get_form_settings(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_form_repositories' ) ) return;

	global $wpdb;
	$counts = [];
	$rows = $wpdb->get_results( "SELECT category, COUNT(*) AS c FROM " . site_pulse_table('forms') . " GROUP BY category", ARRAY_A ) ?: [];
	foreach ( $rows as $r ) $counts[ (string) $r['category'] ] = (int) $r['c'];

	$cats = [];
	foreach ( site_pulse_form_category_tree() as $key => $cat ) {
		$kids = [];
		foreach ( $cat['children'] as $sk => $sl ) $kids[] = [ 'key' => $sk, 'label' => $sl ];
		$cats[] = [ 'key' => $key, 'label' => $cat['label'], 'count' => $counts[ $key ] ?? 0, 'children' => $kids, 'visible' => ! empty( $cat['visible'] ) ];
	}
	wp_send_json_success( [ 'categories' => $cats ] );
}

// Settings → Forms: save the repository list (add / rename / delete / reorder). Existing rows keep
// their key (so their forms stay linked); new rows get a slug from the label. Deleting a repository
// reassigns its forms to the first remaining one — nothing is orphaned.
add_action( 'wp_ajax_site_pulse_save_form_categories', 'site_pulse_ajax_save_form_categories' );
function site_pulse_ajax_save_form_categories(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_form_repositories' ) ) return;

	$raw = json_decode( (string) wp_unslash( $_POST['categories'] ?? '' ), true );
	if ( ! is_array( $raw ) ) wp_send_json_error( [ 'message' => 'Invalid data.' ] );

	$old_tree = site_pulse_form_category_tree();   // pre-change state (for sub-folder cleanup)

	$final    = [];   // key => label, in submitted order
	$children = [];   // catKey => [ subKey => subLabel ]
	$visible  = [];   // catKey => bool
	foreach ( $raw as $c ) {
		if ( ! is_array( $c ) ) continue;
		$label = trim( (string) ( $c['label'] ?? '' ) );
		if ( $label === '' ) continue;
		$key = sanitize_key( (string) ( $c['key'] ?? '' ) );
		if ( $key === '' ) $key = sanitize_title( $label );
		if ( $key === '' ) $key = 'cat';
		$base = $key; $i = 2;
		while ( isset( $final[ $key ] ) ) { $key = $base . '-' . $i; $i++; }
		$final[ $key ]   = $label;
		$visible[ $key ] = ! array_key_exists( 'visible', $c ) || ! empty( $c['visible'] ); // default ON

		// Optional sub-folders for this repository.
		$subs = [];
		foreach ( (array) ( $c['children'] ?? [] ) as $s ) {
			if ( ! is_array( $s ) ) continue;
			$slabel = trim( (string) ( $s['label'] ?? '' ) );
			if ( $slabel === '' ) continue;
			$skey = sanitize_key( (string) ( $s['key'] ?? '' ) );
			if ( $skey === '' ) $skey = sanitize_title( $slabel );
			if ( $skey === '' ) $skey = 'sub';
			$sbase = $skey; $si = 2;
			while ( isset( $subs[ $skey ] ) ) { $skey = $sbase . '-' . $si; $si++; }
			$subs[ $skey ] = $slabel;
		}
		$children[ $key ] = $subs;
	}
	if ( empty( $final ) ) wp_send_json_error( [ 'message' => 'Keep at least one repository.' ] );

	global $wpdb;
	$ftbl     = site_pulse_table('forms');
	$new_keys = array_keys( $final );

	// Reassign forms from any deleted repository to the first remaining one (sub-folder cleared).
	$deleted = array_diff( array_keys( $old_tree ), $new_keys );
	$moved   = 0;
	if ( $deleted ) {
		$target = $new_keys[0];
		foreach ( $deleted as $dk ) {
			$moved += (int) $wpdb->query( $wpdb->prepare(
				"UPDATE $ftbl SET category = %s, sub_category = NULL WHERE category = %s", $target, $dk
			) );
		}
	}
	// For surviving repositories, move forms out of any REMOVED sub-folder back to the repo root.
	foreach ( $new_keys as $ck ) {
		$gone = array_diff( array_keys( $old_tree[ $ck ]['children'] ?? [] ), array_keys( $children[ $ck ] ?? [] ) );
		foreach ( $gone as $sk ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE $ftbl SET sub_category = NULL WHERE category = %s AND sub_category = %s", $ck, $sk
			) );
		}
	}

	$store = [];
	foreach ( $final as $k => $l ) {
		$kids = [];
		foreach ( $children[ $k ] as $sk => $sl ) $kids[] = [ 'key' => $sk, 'label' => $sl ];
		$store[] = [ 'key' => $k, 'label' => $l, 'visible' => ! empty( $visible[ $k ] ), 'children' => $kids ];
	}
	site_pulse_set_setting( 'form_categories', wp_json_encode( $store ) );

	wp_send_json_success( [
		'categories' => $store,
		'moved'      => $moved,
		'moved_to'   => $moved ? $final[ $new_keys[0] ] : '',
	] );
}

/* ---- Receipt image storage (uploads/sp-receipts/<unguessable>.jpg; row keeps the relative path) ---- */
function site_pulse_receipts_basedir(): array {
	$up  = wp_upload_dir();
	$dir = trailingslashit( $up['basedir'] ) . 'sp-receipts';
	if ( ! file_exists( $dir ) ) wp_mkdir_p( $dir );
	return [ 'dir' => $dir, 'url' => trailingslashit( $up['baseurl'] ) . 'sp-receipts' ];
}

function site_pulse_receipt_url( string $path ): string {
	if ( $path === '' ) return '';
	$up = wp_upload_dir();
	return trailingslashit( $up['baseurl'] ) . ltrim( $path, '/' );
}

// Decode a base64 data-URL receipt photo, save it, return its relative path (or '' on failure).
function site_pulse_save_receipt_image( int $user_id, string $data_url ): string {
	if ( ! preg_match( '#^data:image/(jpe?g|png);base64,#i', $data_url, $m ) ) return '';
	$b64 = substr( $data_url, strpos( $data_url, ',' ) + 1 );
	if ( strlen( $b64 ) > 13 * 1024 * 1024 ) return '';            // ~9MB binary cap
	$bytes = base64_decode( $b64, true );
	if ( $bytes === false || strlen( $bytes ) < 64 ) return '';
	$ext  = ( stripos( $m[1], 'png' ) === 0 ) ? 'png' : 'jpg';
	$base = site_pulse_receipts_basedir();
	$name = 'r' . $user_id . '-' . time() . '-' . wp_generate_password( 10, false, false ) . '.' . $ext;
	if ( ! file_put_contents( trailingslashit( $base['dir'] ) . $name, $bytes ) ) return '';
	return 'sp-receipts/' . $name;
}

function site_pulse_delete_receipt_file( string $path ): void {
	if ( $path === '' ) return;
	$up   = wp_upload_dir();
	$base = trailingslashit( $up['basedir'] ) . 'sp-receipts/';
	$full = trailingslashit( $up['basedir'] ) . ltrim( $path, '/' );
	if ( strpos( $full, $base ) === 0 && is_file( $full ) ) @unlink( $full );
}

add_action( 'wp_ajax_site_pulse_delete_expense', 'site_pulse_ajax_delete_expense' );
function site_pulse_ajax_delete_expense(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$id      = (int) ( $_POST['id'] ?? 0 );

	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . site_pulse_table('expenses') . " WHERE id = %d", $id ), ARRAY_A );
	if ( ! $row ) wp_send_json_error( [ 'message' => 'Expense not found.' ] );
	$owner = (int) $row['user_id'];

	$is_admin = site_pulse_user_can( $user_id, 'manage_mileage' ) || site_pulse_god_can_override();
	if ( $owner !== $user_id && ! $is_admin ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );

	// Locked-period guard — can't delete a line out of a submitted/approved report. God can override.
	if ( ! site_pulse_god_can_override() && site_pulse_expense_report_for_date( $owner, (string) $row['expense_date'] ) ) {
		wp_send_json_error( [ 'code' => 'period_locked', 'message' => 'This pay period has been submitted for approval and can no longer be edited.' ] );
	}

	$wpdb->delete( site_pulse_table('expenses'), [ 'id' => $id ] );
	wp_send_json_success();
}

/**
 * Reusable receipt scanner: takes a receipt photo (base64 data URL) + a section, asks Claude
 * vision to read it, and returns {category, amount, description, date} pre-filled against THAT
 * section's category list. Every expense module (B–F) reuses this — pass its own section.
 */
add_action( 'wp_ajax_site_pulse_scan_receipt', 'site_pulse_ajax_scan_receipt' );
function site_pulse_ajax_scan_receipt(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$section  = sanitize_text_field( $_POST['section'] ?? 'B' );
	if ( ! site_pulse_can_expense_section( $user_id, $section ) ) wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	if ( ! site_pulse_get_api_key() ) {
		wp_send_json_error( [ 'message' => 'No Claude API key set. Add one under Settings → API Keys first.' ] );
	}

	$sections = site_pulse_expense_sections();
	if ( ! isset( $sections[ $section ] ) ) wp_send_json_error( [ 'message' => 'Unknown expense section.' ] );

	// Accept a data URL or bare base64; the client always sends a resized JPEG.
	$image      = (string) ( $_POST['image'] ?? '' );
	$media_type = 'image/jpeg';
	if ( preg_match( '#^data:(image/[a-zA-Z0-9.+-]+);base64,#', $image, $m ) ) {
		$media_type = $m[1];
		$image      = substr( $image, strlen( $m[0] ) );
	}
	$image = preg_replace( '/\s+/', '', $image );
	if ( $image === '' || base64_decode( $image, true ) === false ) {
		wp_send_json_error( [ 'message' => 'No valid image was received.' ] );
	}
	if ( strlen( $image ) > 9 * 1024 * 1024 ) {
		wp_send_json_error( [ 'message' => 'That image is too large — try a smaller photo.' ] );
	}

	$cats      = $sections[ $section ]['categories'];
	$cat_lines = '';
	foreach ( $cats as $key => $c ) $cat_lines .= "- \"$key\": {$c['label']}\n";

	$system = 'You read photos of purchase receipts and extract structured expense data. Reply with ONLY a single JSON object — no prose, no markdown code fences.';

	$prompt  = "This is a photo of a receipt for a business " . strtolower( $sections[ $section ]['label'] ) . " expense. Extract:\n";
	$prompt .= "- \"category\": the single best-fit key from this list (closest match):\n" . $cat_lines;
	$prompt .= "- \"amount\": the TOTAL amount actually paid INCLUDING any tip/gratuity, as a plain number with no \$ or commas (e.g. 42.18)\n";
	$prompt .= "- \"tip\": the tip / gratuity amount on the receipt as a plain number (a written-in tip, an auto-gratuity, or a 'Tip'/'Gratuity' line), or 0 if there is no tip. This is used to exclude the tip from personal meals — read it carefully.\n";
	$prompt .= "- \"place\": the vendor / merchant / restaurant / store name EXACTLY as printed on the receipt (e.g. \"Olive Garden\", \"Shell\"). Read it from the receipt itself — do NOT guess, infer from a logo you're unsure of, or invent a name. If no vendor name is clearly legible on the receipt, return an empty string.\n";
	$prompt .= "- \"description\": a short label, max ~60 characters. If a vendor name IS legible, use \"<vendor> — <item>\" (e.g. \"Shell — fuel\", \"Discount Tire — trailer tire\"); if NO vendor is legible, use just the item (e.g. \"fuel\") and do NOT invent a vendor name.\n";
	$prompt .= "- \"date\": the receipt date as YYYY-MM-DD if visible, otherwise an empty string\n";
	$prompt .= "- \"corners\": the four corners of the RECEIPT PAPER itself (ignore table/hand/background), as percentages of the image, ordered top-left, top-right, bottom-right, bottom-left. Format each as [x,y] where x and y are 0–100 (x across the width, y down the height). ALWAYS give four corners. If part of the receipt runs off the edge of the photo (cut off), use the spot where its edge meets the image border as that corner — clamp that coordinate to 0 or 100 (the last visible spot). Return an empty array [] ONLY if you truly cannot locate the receipt at all.\n";
	$prompt .= "If a field can't be read, use an empty string (or 0 for amount). Pick the most likely category even if unsure.\n";
	$prompt .= 'Return ONLY: {"category":"<key>","amount":0,"tip":0,"description":"","place":"","date":"","corners":[[x,y],[x,y],[x,y],[x,y]]}';

	$debug = null;
	$resp  = site_pulse_call_claude_vision( $image, $media_type, $prompt, $system, [ 'max_tokens' => 400, 'timeout' => 45 ], $debug );
	if ( $resp === null ) wp_send_json_error( [ 'message' => 'Could not read the receipt' . ( $debug ? ": $debug" : '.' ) ] );

	$json = trim( $resp );
	if ( preg_match( '/\{.*\}/s', $json, $mm ) ) $json = $mm[0];
	$parsed = json_decode( $json, true );
	if ( ! is_array( $parsed ) ) wp_send_json_error( [ 'message' => 'The receipt could not be read clearly — please enter it manually.' ] );

	$cat = sanitize_text_field( (string) ( $parsed['category'] ?? '' ) );
	if ( ! isset( $cats[ $cat ] ) ) $cat = '';
	$date = sanitize_text_field( (string) ( $parsed['date'] ?? '' ) );
	if ( $date !== '' && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) $date = '';

	// Receipt corners (top-left, top-right, bottom-right, bottom-left) as 0–1 fractions, for the
	// client to deskew + crop. Only pass through 4 in-range points; anything else → [] (no warp).
	$corners = [];
	if ( isset( $parsed['corners'] ) && is_array( $parsed['corners'] ) && count( $parsed['corners'] ) === 4 ) {
		$ok = true;
		foreach ( $parsed['corners'] as $pt ) {
			if ( ! is_array( $pt ) || count( $pt ) < 2 ) { $ok = false; break; }
			$x = (float) $pt[0] / 100; $y = (float) $pt[1] / 100;
			if ( $x < -0.1 || $x > 1.1 || $y < -0.1 || $y > 1.1 ) { $ok = false; break; }
			$corners[] = [ max( 0, min( 1, $x ) ), max( 0, min( 1, $y ) ) ];
		}
		if ( ! $ok ) $corners = [];
	}

	wp_send_json_success( [
		'category'      => $cat,
		'amount'        => round( (float) ( $parsed['amount'] ?? 0 ), 2 ),
		'tip'           => max( 0, round( (float) ( $parsed['tip'] ?? 0 ), 2 ) ),
		'description'   => sanitize_text_field( (string) ( $parsed['description'] ?? '' ) ),
		'place'         => sanitize_text_field( (string) ( $parsed['place'] ?? '' ) ),
		'date'          => $date,
		'corners'       => $corners,
	] );
}

add_action( 'wp_ajax_site_pulse_get_mileage_entry', 'site_pulse_ajax_get_mileage_entry' );
function site_pulse_ajax_get_mileage_entry(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id  = site_pulse_effective_user_id();
	$entry_id = (int) ( $_POST['entry_id'] ?? 0 );

	global $wpdb;
	$entry = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d", $entry_id
	), ARRAY_A );
	if ( ! $entry ) wp_send_json_error( [ 'message' => 'Entry not found.' ] );

	$is_admin = site_pulse_user_can( $user_id, 'manage_mileage' ) || site_pulse_god_can_override();
	if ( (int) $entry['user_id'] !== $user_id && ! $is_admin ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$legs = $wpdb->get_results( $wpdb->prepare(
		"SELECT l.*, lf.name AS from_name, lf.status AS from_status, lt.name AS to_name, lt.status AS to_status
		 FROM " . site_pulse_table('mileage_legs') . " l
		 LEFT JOIN " . site_pulse_table('mileage_locations') . " lf ON lf.id = l.from_location_id
		 LEFT JOIN " . site_pulse_table('mileage_locations') . " lt ON lt.id = l.to_location_id
		 WHERE l.entry_id = %d
		 ORDER BY l.leg_order, l.id",
		$entry_id
	), ARRAY_A ) ?: [];

	$user = get_userdata( (int) $entry['user_id'] );
	wp_send_json_success( [
		'entry'      => $entry,
		'legs'       => $legs,
		'user_name'  => $user ? $user->display_name : '',
		'user_email' => $user ? $user->user_email : '',
	] );
}

// Per-leg mileage adjustment. A driver can nudge one leg's miles (detour, road closure,
// accident) without touching the computed base distance — the delta is stored in
// miles_adjust and surfaced as "+7.8" in the report. Recalc cascades to the day + grand total.
add_action( 'wp_ajax_site_pulse_save_mileage_leg_adjust', 'site_pulse_ajax_save_mileage_leg_adjust' );
function site_pulse_ajax_save_mileage_leg_adjust(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id  = site_pulse_effective_user_id();
	$entry_id = (int) ( $_POST['entry_id'] ?? 0 );
	$leg_id   = (int) ( $_POST['leg_id'] ?? 0 );
	$adjust   = max( -2000, min( 2000, round( (float) ( $_POST['adjust'] ?? 0 ), 2 ) ) );
	$reason   = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );

	global $wpdb;
	$entry = $wpdb->get_row( $wpdb->prepare(
		"SELECT user_id FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d", $entry_id
	), ARRAY_A );
	if ( ! $entry ) wp_send_json_error( [ 'message' => 'Entry not found.' ] );

	$is_admin = site_pulse_user_can( $user_id, 'manage_mileage' ) || site_pulse_god_can_override();
	if ( (int) $entry['user_id'] !== $user_id && ! $is_admin ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	// The leg must belong to this entry and have a computed base distance to adjust.
	$leg = $wpdb->get_row( $wpdb->prepare(
		"SELECT id, miles FROM " . site_pulse_table('mileage_legs') . " WHERE id = %d AND entry_id = %d",
		$leg_id, $entry_id
	), ARRAY_A );
	if ( ! $leg ) wp_send_json_error( [ 'message' => 'Leg not found.' ] );
	if ( $leg['miles'] === null ) wp_send_json_error( [ 'message' => 'This trip has no distance yet.' ] );
	// Don't let an adjustment drive the leg negative.
	if ( (float) $leg['miles'] + $adjust < 0 ) wp_send_json_error( [ 'message' => 'Adjusted miles cannot be negative.' ] );

	// Clearing the adjustment (back to 0) drops the reason with it.
	$wpdb->update( site_pulse_table('mileage_legs'),
		[
			'miles_adjust'        => ( $adjust == 0.0 ? null : $adjust ),
			'miles_adjust_reason' => ( $adjust == 0.0 || $reason === '' ? null : $reason ),
		],
		[ 'id' => $leg_id ]
	);
	site_pulse_mileage_recalc_entry( $entry_id );

	$totals = $wpdb->get_row( $wpdb->prepare(
		"SELECT total_miles, reimbursement_amount, total_tolls, total_trailer FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d", $entry_id
	), ARRAY_A );
	wp_send_json_success( [ 'adjust' => $adjust, 'entry' => $totals ] );
}

add_action( 'wp_ajax_site_pulse_save_mileage_entry', 'site_pulse_ajax_save_mileage_entry' );
function site_pulse_ajax_save_mileage_entry(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();

	if ( ! site_pulse_user_can( $user_id, 'submit_mileage' ) && ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$entry_id    = (int) ( $_POST['entry_id'] ?? 0 );
	$entry_date  = sanitize_text_field( $_POST['entry_date'] ?? '' );
	// The form no longer collects a notes/summary; only touch the column when notes are sent, so
	// editing a day never wipes a note saved before the field was removed.
	$has_notes   = isset( $_POST['notes'] );
	$notes       = $has_notes ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';
	$auto_return  = isset( $_POST['auto_return_home'] ) ? ( (int) $_POST['auto_return_home'] ? 1 : 0 ) : 1;
	$stops_raw    = $_POST['stops'] ?? [];
	$purposes_raw = wp_unslash( $_POST['purposes'] ?? [] );   // unslash so O'Brien's isn't stored as O\'Brien\'s
	$tolls_raw    = $_POST['tolls'] ?? [];
	$trailers_raw = $_POST['trailers'] ?? [];
	$charge_raw   = $_POST['charge_to'] ?? [];   // per-stop "Charge To" store number (or '99' = Misc)
	$notes_raw    = wp_unslash( $_POST['line_notes'] ?? [] );   // per-stop free-text note (e.g. who you met)
	// Toll / trailer flags + charge-to for the final leg home (the auto-appended END bookend).
	$end_toll     = ! empty( $_POST['end_toll'] ) ? 1 : 0;
	$end_trailer  = ! empty( $_POST['end_trailer'] ) ? 1 : 0;
	$end_charge   = sanitize_text_field( $_POST['end_charge'] ?? '' );
	// Optional END-location override: most days end back at Home (a round trip), but the driver can
	// click the locked END and pick a different final destination for the rare non-round-trip day.
	// 0 (default) = end at Home.
	$end_location = (int) ( $_POST['end_location'] ?? 0 );
	if ( ! is_array( $stops_raw ) )    $stops_raw = [];
	if ( ! is_array( $purposes_raw ) ) $purposes_raw = [];
	if ( ! is_array( $tolls_raw ) )    $tolls_raw = [];
	if ( ! is_array( $trailers_raw ) ) $trailers_raw = [];
	if ( ! is_array( $charge_raw ) )   $charge_raw = [];
	if ( ! is_array( $notes_raw ) )    $notes_raw = [];

	// Keep stops with their per-stop purposes, toll + trailer flags, charge-to, and note aligned, dropping empty picks.
	$stops          = [];
	$stop_purposes  = [];
	$stop_tolls     = [];
	$stop_trailers  = [];
	$stop_charge    = [];
	$stop_notes     = [];
	foreach ( array_values( $stops_raw ) as $idx => $sid ) {
		$sid = (int) $sid;
		if ( $sid <= 0 ) continue;
		$stops[]         = $sid;
		$stop_purposes[] = sanitize_text_field( $purposes_raw[ $idx ] ?? '' );
		$stop_tolls[]    = ! empty( $tolls_raw[ $idx ] ) ? 1 : 0;
		$stop_trailers[] = ! empty( $trailers_raw[ $idx ] ) ? 1 : 0;
		$stop_charge[]   = sanitize_text_field( $charge_raw[ $idx ] ?? '' );
		$stop_notes[]    = sanitize_textarea_field( $notes_raw[ $idx ] ?? '' );
	}

	if ( ! $entry_date ) wp_send_json_error( [ 'message' => 'Date is required.' ] );

	// Build the full stop sequence. When the driver has a home base configured, the
	// client posts only the MIDDLE stops; the server authoritatively bookends with the
	// home location — locked start, optional return — matching the prototype's
	// ['home', ...stops, 'home'] chain and preventing the client from spoofing the start.
	// $seq_purposes[i] = business purpose for ARRIVING at $seq[i]. The origin and any
	// home bookend carry no purpose; each middle stop carries its own.
	$home_id = site_pulse_user_home_location_id( $user_id );
	if ( $home_id ) {
		if ( count( $stops ) < 1 ) wp_send_json_error( [ 'message' => 'Add at least one stop.' ] );
		$seq          = array_merge( [ $home_id ], $stops );
		$seq_purposes = array_merge( [ '' ], $stop_purposes );
		$seq_tolls    = array_merge( [ 0 ], $stop_tolls );
		$seq_trailers = array_merge( [ 0 ], $stop_trailers );
		$seq_charge   = array_merge( [ '' ], $stop_charge );
		$seq_notes    = array_merge( [ '' ], $stop_notes );
		if ( $auto_return ) {
			// Final destination is Home, unless the driver overrode the END with another location.
			$final_id = ( $end_location > 0 && $end_location !== $home_id ) ? $end_location : $home_id;
			$seq[] = $final_id; $seq_purposes[] = ''; $seq_tolls[] = $end_toll; $seq_trailers[] = $end_trailer; $seq_charge[] = $end_charge; $seq_notes[] = '';
		}
	} else {
		if ( count( $stops ) < 2 ) wp_send_json_error( [ 'message' => 'At least two stops are required.' ] );
		$seq          = $stops;
		$seq_purposes = $stop_purposes;
		$seq_tolls    = $stop_tolls;
		$seq_trailers = $stop_trailers;
		$seq_charge   = $stop_charge;
		$seq_notes    = $stop_notes;
		$auto_return  = 0;
	}
	if ( count( $seq ) < 2 ) wp_send_json_error( [ 'message' => 'At least two stops are required.' ] );

	global $wpdb;
	$now = current_time( 'mysql' );

	if ( $entry_id ) {
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d", $entry_id
		), ARRAY_A );
		if ( ! $existing || (int) $existing['user_id'] !== $user_id ) {
			wp_send_json_error( [ 'message' => 'Entry not found or not yours.' ] );
		}
		$entry_update = [
			'entry_date'       => $entry_date,
			'auto_return_home' => $auto_return,
			'updated_at'       => $now,
		];
		if ( $has_notes ) $entry_update['notes'] = $notes;
		$wpdb->update( site_pulse_table('mileage_entries'), $entry_update, [ 'id' => $entry_id ] );
		$wpdb->delete( site_pulse_table('mileage_legs'), [ 'entry_id' => $entry_id ] );
		// Legs are about to be rebuilt with fresh ids, so any toll charges previously matched
		// to this day's legs are now dangling — reset them to unprocessed so the driver can
		// re-reconcile against the new route. ('no_trip' rows are for other days; leave them.)
		$wpdb->query( $wpdb->prepare(
			"UPDATE " . site_pulse_table('mileage_toll_transactions') . "
			 SET allocation_status = 'unprocessed', allocation_leg_id = NULL, allocation_note = NULL, updated_at = %s
			 WHERE user_id = %d AND allocation_entry_id = %d AND allocation_status != 'no_trip'",
			$now, $user_id, $entry_id
		) );
	} else {
		// One trip per day: block a second entry for a date this driver already logged (they usually
		// forgot they already entered it). They should edit the existing day instead of duplicating it.
		$existing_day = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM " . site_pulse_table('mileage_entries') . " WHERE user_id = %d AND entry_date = %s LIMIT 1",
			$user_id, $entry_date
		) );
		if ( $existing_day ) {
			wp_send_json_error( [
				'code'        => 'duplicate_day',
				'existing_id' => $existing_day,
				'message'     => sprintf( 'You already have mileage logged for %s. Open that day to edit it instead of adding a second entry.', $entry_date ),
			] );
		}
		$wpdb->insert( site_pulse_table('mileage_entries'), [
			'user_id'          => $user_id,
			'entry_date'       => $entry_date,
			'auto_return_home' => $auto_return,
			'notes'            => $notes,
			'created_at'       => $now,
			'updated_at'       => $now,
		] );
		$entry_id = (int) $wpdb->insert_id;
	}

	for ( $i = 0; $i < count( $seq ) - 1; $i++ ) {
		$from = (int) $seq[ $i ];
		$to   = (int) $seq[ $i + 1 ];
		// JIT computes via Distance Matrix if both endpoints are approved
		// but the cache is empty. Returns null if either endpoint is pending.
		$miles = site_pulse_mileage_ensure_distance( $from, $to );

		// Tolls are no longer estimated at save. They're filled in later by AI toll
		// reconciliation against the driver's uploaded toll-authority CSV, which sets
		// has_toll / toll_cost / toll_estimate per leg. New legs start with no toll.
		$wpdb->insert( site_pulse_table('mileage_legs'), [
			'entry_id'         => $entry_id,
			'leg_order'        => $i,
			'from_location_id' => $from,
			'to_location_id'   => $to,
			'miles'            => $miles,
			'purpose'          => $seq_purposes[ $i + 1 ] ?? '',
			'charge_to'        => $seq_charge[ $i + 1 ] ?? '',
			'note'             => $seq_notes[ $i + 1 ] ?? '',
			'has_toll'         => 0,
			'toll_cost'        => null,
			'has_trailer'      => ! empty( $seq_trailers[ $i + 1 ] ) ? 1 : 0,
			'created_at'       => $now,
		] );
	}

	site_pulse_mileage_recalc_entry( $entry_id );

	// Remember this driver's last Charge To (drive-home, else the last stop) as the sticky default.
	$last_charge = $end_charge;
	if ( '' === $last_charge ) { foreach ( array_reverse( $stop_charge ) as $c ) { if ( '' !== (string) $c ) { $last_charge = (string) $c; break; } } }
	if ( '' !== $last_charge ) update_user_meta( $user_id, '_sp_last_charge_to', $last_charge );

	wp_send_json_success( [ 'entry_id' => $entry_id ] );
}

add_action( 'wp_ajax_site_pulse_delete_mileage_entry', 'site_pulse_ajax_delete_mileage_entry' );
function site_pulse_ajax_delete_mileage_entry(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id  = site_pulse_effective_user_id();
	$entry_id = (int) ( $_POST['entry_id'] ?? 0 );

	global $wpdb;
	$entry = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_entries') . " WHERE id = %d", $entry_id
	), ARRAY_A );
	if ( ! $entry ) wp_send_json_error( [ 'message' => 'Entry not found.' ] );
	if ( (int) $entry['user_id'] !== $user_id && ! site_pulse_god_can_override() ) {
		wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	}

	$wpdb->delete( site_pulse_table('mileage_legs'),    [ 'entry_id' => $entry_id ] );
	$wpdb->delete( site_pulse_table('mileage_entries'), [ 'id'       => $entry_id ] );
	wp_send_json_success();
}

add_action( 'wp_ajax_site_pulse_email_mileage_log', 'site_pulse_ajax_email_mileage_log' );
function site_pulse_ajax_email_mileage_log(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$user_id = site_pulse_effective_user_id();
	$user    = get_userdata( $user_id );

	$to      = sanitize_email( $_POST['to'] ?? ( $user ? $user->user_email : '' ) );
	$start   = sanitize_text_field( $_POST['start'] ?? '' );
	$end     = sanitize_text_field( $_POST['end']   ?? '' );

	if ( ! is_email( $to ) ) wp_send_json_error( [ 'message' => 'Valid email required.' ] );

	global $wpdb;
	$where  = "WHERE e.user_id = %d";
	$values = [ $user_id ];
	if ( $start ) { $where .= " AND e.entry_date >= %s"; $values[] = $start; }
	if ( $end )   { $where .= " AND e.entry_date <= %s"; $values[] = $end; }

	$entries = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_entries') . " e $where ORDER BY e.entry_date ASC",
		...$values
	), ARRAY_A ) ?: [];

	if ( empty( $entries ) ) wp_send_json_error( [ 'message' => 'No entries to email.' ] );

	$total_miles = 0.0;
	$total_amt   = 0.0;
	$rows_html   = '';
	foreach ( $entries as $e ) {
		$legs = $wpdb->get_results( $wpdb->prepare(
			"SELECT l.miles, lf.name AS from_name, lt.name AS to_name
			 FROM " . site_pulse_table('mileage_legs') . " l
			 LEFT JOIN " . site_pulse_table('mileage_locations') . " lf ON lf.id = l.from_location_id
			 LEFT JOIN " . site_pulse_table('mileage_locations') . " lt ON lt.id = l.to_location_id
			 WHERE l.entry_id = %d ORDER BY l.leg_order, l.id",
			(int) $e['id']
		), ARRAY_A ) ?: [];

		$path = '';
		if ( $legs ) {
			$path .= esc_html( $legs[0]['from_name'] ?? '?' );
			foreach ( $legs as $leg ) $path .= ' &rarr; ' . esc_html( $leg['to_name'] ?? '?' );
		}

		$total_miles += (float) $e['total_miles'];
		$total_amt   += (float) $e['reimbursement_amount'];

		$rows_html .= '<tr>';
		$rows_html .= '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;">' . esc_html( $e['entry_date'] ) . '</td>';
		$rows_html .= '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;">' . $path . '</td>';
		$rows_html .= '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:right;">' . number_format( (float) $e['total_miles'], 2 ) . '</td>';
		$rows_html .= '<td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:right;">$' . number_format( (float) $e['reimbursement_amount'], 2 ) . '</td>';
		$rows_html .= '</tr>';
	}

	$range_label = ( $start || $end )
		? trim( ( $start ?: '...' ) . ' to ' . ( $end ?: '...' ) )
		: 'All entries';

	$body  = '<h2 style="font-family:sans-serif;">Mileage Log — ' . esc_html( $user ? $user->display_name : '' ) . '</h2>';
	$body .= '<p style="font-family:sans-serif;color:#475569;">' . esc_html( $range_label ) . '</p>';
	$body .= '<table style="border-collapse:collapse;font-family:sans-serif;font-size:14px;width:100%;">';
	$body .= '<thead><tr style="background:#f1f5f9;text-align:left;"><th style="padding:8px 10px;">Date</th><th style="padding:8px 10px;">Path</th><th style="padding:8px 10px;text-align:right;">Miles</th><th style="padding:8px 10px;text-align:right;">$</th></tr></thead><tbody>';
	$body .= $rows_html;
	$body .= '<tr style="font-weight:bold;background:#f8fafc;"><td style="padding:8px 10px;" colspan="2">Total</td>';
	$body .= '<td style="padding:8px 10px;text-align:right;">' . number_format( $total_miles, 2 ) . '</td>';
	$body .= '<td style="padding:8px 10px;text-align:right;">$' . number_format( $total_amt, 2 ) . '</td></tr>';
	$body .= '</tbody></table>';

	$subject = 'Mileage Log — ' . ( $user ? $user->display_name : '' ) . ' — ' . $range_label;
	$headers = [ 'Content-Type: text/html; charset=UTF-8' ];

	$sent = wp_mail( $to, $subject, $body, $headers );
	if ( ! $sent ) wp_send_json_error( [ 'message' => 'Email failed to send.' ] );

	wp_send_json_success( [ 'sent' => true, 'to' => $to ] );
}


/*--------------------------------------------------------------
# Mileage — Admin AJAX
--------------------------------------------------------------*/

function site_pulse_mileage_admin_check(): bool {
	$uid = site_pulse_effective_user_id();                     // impersonation: the viewed person's caps only
	if ( ! site_pulse_is_impersonating() && in_array( 'administrator', (array) wp_get_current_user()->roles, true ) ) return true;
	if ( site_pulse_user_can( $uid, 'manage_mileage' ) ) return true;
	if ( site_pulse_god_can_override() ) return true;
	wp_send_json_error( [ 'message' => 'Not authorized.' ] );
	return false;
}

// Backfill coordinates for approved destinations that have none — typically the seeded
// restaurants, which were inserted without geocoding, so they never appeared on the map.
// Geocode only (fast); leg distances still compute lazily when a day is saved.
add_action( 'wp_ajax_site_pulse_admin_geocode_missing', 'site_pulse_ajax_admin_geocode_missing' );
function site_pulse_ajax_admin_geocode_missing(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	global $wpdb;
	// Cap the batch so a long list can't blow the PHP timeout; the caller can run it again.
	$rows = $wpdb->get_results(
		"SELECT id, address FROM " . site_pulse_table('mileage_locations') . "
		 WHERE status = 'approved' AND ( lat IS NULL OR lng IS NULL )
		 ORDER BY id LIMIT 60",
		ARRAY_A
	) ?: [];

	$now = current_time( 'mysql' );
	$geocoded = 0; $failed = 0;
	foreach ( $rows as $row ) {
		$geo = $row['address'] ? site_pulse_mileage_geocode( $row['address'] ) : null;
		if ( $geo ) {
			$wpdb->update( site_pulse_table('mileage_locations'),
				[ 'lat' => $geo['lat'], 'lng' => $geo['lng'], 'updated_at' => $now ],
				[ 'id' => (int) $row['id'] ]
			);
			$geocoded++;
		} else {
			$failed++;
		}
	}

	$remaining = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM " . site_pulse_table('mileage_locations') . "
		 WHERE status = 'approved' AND ( lat IS NULL OR lng IS NULL )"
	);

	$msg = $geocoded . ' location' . ( $geocoded === 1 ? '' : 's' ) . ' geocoded.';
	if ( $failed )    $msg .= ' ' . $failed . ' could not be geocoded — check the address.';
	if ( $remaining ) $msg .= ' ' . $remaining . ' still need it — run again.';
	if ( ! $geocoded && ! $failed ) $msg = 'All destinations already have map coordinates.';

	site_pulse_log( 'mileage_geocode_backfill', sprintf( 'Geocoded %d, failed %d, remaining %d', $geocoded, $failed, $remaining ) );
	wp_send_json_success( [ 'message' => $msg, 'geocoded' => $geocoded, 'failed' => $failed, 'remaining' => $remaining ] );
}

add_action( 'wp_ajax_site_pulse_admin_get_mileage_locations', 'site_pulse_ajax_admin_get_mileage_locations' );
function site_pulse_ajax_admin_get_mileage_locations(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	global $wpdb;
	// The global destination database. Shared destinations (is_private = 0) and genuine
	// home-base residences belong here; a driver's personal "don't share" destination does
	// not — it's theirs alone, surfaced only on their own entries, never the global list.
	$rows = $wpdb->get_results(
		"SELECT ml.*, u.display_name AS created_by_name
		 FROM " . site_pulse_table('mileage_locations') . " ml
		 LEFT JOIN {$wpdb->users} u ON u.ID = ml.created_by
		 WHERE ml.is_private = 0
		    OR ml.id IN ( SELECT mileage_home_location_id FROM " . site_pulse_table('user_profiles') . " WHERE mileage_home_location_id IS NOT NULL )
		 ORDER BY FIELD(ml.status,'pending','approved'), ml.location_type, ml.name",
		ARRAY_A
	) ?: [];

	wp_send_json_success( [
		'locations'        => $rows,
		'rate'             => site_pulse_mileage_rate(),
		'trailer_rate'     => site_pulse_mileage_trailer_rate(),
		'purposes'         => site_pulse_mileage_purposes(),
		'require_approval' => site_pulse_get_setting( 'mileage_require_approval', '1' ) === '1',
		'marker_icons'     => site_pulse_mileage_marker_icons(),
		// Expense config editors (Chart of Accounts + Categories + mileage→account map).
		'expense_accounts'         => site_pulse_expense_accounts(),
		'expense_categories'       => site_pulse_expense_sections(),
		'expense_mileage_accounts' => site_pulse_expense_mileage_accounts(),
		'expense_ap_email'         => site_pulse_get_setting( 'expense_ap_email', '' ),
		'period_length'    => (int) site_pulse_get_setting( 'mileage_period_length', '0' ),
		'period_anchor'    => site_pulse_get_setting( 'mileage_period_anchor', '' ),
		'reminders' => [
			'enabled' => site_pulse_get_setting( 'mileage_reminders_enabled', '0' ) === '1',
			'hour'    => (int) site_pulse_get_setting( 'mileage_reminder_hour', '7' ),
		],
		'toll' => [
			'key_set'      => site_pulse_tollguru_key() !== '',
			'mode'         => site_pulse_toll_mode(),
			'vehicle_type' => site_pulse_toll_vehicle_type(),
			'cost_basis'   => site_pulse_toll_cost_basis(),
		],
	] );
}

add_action( 'wp_ajax_site_pulse_admin_save_mileage_approval', 'site_pulse_ajax_admin_save_mileage_approval' );
function site_pulse_ajax_admin_save_mileage_approval(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$require = ! empty( $_POST['require_approval'] ) ? '1' : '0';
	site_pulse_set_setting( 'mileage_require_approval', $require );
	wp_send_json_success( [ 'require_approval' => $require === '1' ] );
}

// Pay-period config for the report's "Jump to period" menu. Length 0 (or no anchor)
// falls back to calendar months. The client extrapolates all periods from these two values.
add_action( 'wp_ajax_site_pulse_admin_save_mileage_periods', 'site_pulse_ajax_admin_save_mileage_periods' );
function site_pulse_ajax_admin_save_mileage_periods(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$length = max( 0, min( 366, (int) ( $_POST['period_length'] ?? 0 ) ) );
	$anchor = sanitize_text_field( $_POST['period_anchor'] ?? '' );
	// Keep only a valid Y-m-d anchor; anything else clears it (falls back to calendar months).
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $anchor ) ) $anchor = '';

	site_pulse_set_setting( 'mileage_period_length', (string) $length );
	site_pulse_set_setting( 'mileage_period_anchor', $anchor );

	wp_send_json_success( [ 'period_length' => $length, 'period_anchor' => $anchor ] );
}

add_action( 'wp_ajax_site_pulse_admin_save_mileage_reminders', 'site_pulse_ajax_admin_save_mileage_reminders' );
function site_pulse_ajax_admin_save_mileage_reminders(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$enabled = ! empty( $_POST['enabled'] ) ? '1' : '0';
	$hour    = max( 0, min( 23, (int) ( $_POST['hour'] ?? 7 ) ) );
	site_pulse_set_setting( 'mileage_reminders_enabled', $enabled );
	site_pulse_set_setting( 'mileage_reminder_hour', (string) $hour );
	site_pulse_reschedule_mileage_reminder();

	wp_send_json_success( [ 'enabled' => $enabled === '1', 'hour' => $hour, 'next' => wp_next_scheduled( 'site_pulse_mileage_reminder' ) ] );
}

add_action( 'wp_ajax_site_pulse_admin_update_mileage_location', 'site_pulse_ajax_admin_update_mileage_location' );
function site_pulse_ajax_admin_update_mileage_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid id.' ] );

	global $wpdb;
	$fields = [ 'updated_at' => current_time( 'mysql' ) ];
	// wp_unslash() before sanitizing so apostrophes (arriving as \') aren't stored as Babe\'s.
	if ( isset( $_POST['name'] ) )          $fields['name']          = sanitize_text_field( wp_unslash( $_POST['name'] ) );
	if ( isset( $_POST['location_type'] ) ) $fields['location_type'] = sanitize_text_field( wp_unslash( $_POST['location_type'] ) );
	if ( isset( $_POST['category'] ) )      $fields['category']      = sanitize_text_field( wp_unslash( $_POST['category'] ) );
	// Store number / accounting code for this destination (optional).
	if ( isset( $_POST['code'] ) )          $fields['code']          = sanitize_text_field( wp_unslash( $_POST['code'] ) );
	if ( isset( $_POST['is_business'] ) )   $fields['is_business']   = (int) $_POST['is_business'] ? 1 : 0;
	if ( isset( $_POST['is_active'] ) )     $fields['is_active']     = (int) $_POST['is_active'] ? 1 : 0;
	if ( isset( $_POST['notes'] ) )         $fields['notes']         = sanitize_textarea_field( wp_unslash( $_POST['notes'] ) );
	// Per-location marker image override (empty clears it → falls back to the per-type default).
	if ( isset( $_POST['marker_icon'] ) )   $fields['marker_icon']   = esc_url_raw( trim( (string) $_POST['marker_icon'] ) );

	if ( isset( $_POST['pinned_purposes'] ) ) {
		$pp = wp_unslash( $_POST['pinned_purposes'] );
		if ( ! is_array( $pp ) ) $pp = [];
		$pp = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $pp ) ) ) );
		$fields['pinned_purposes'] = wp_json_encode( $pp );
	}

	// Address change → re-geocode so cached distances and the map stay correct.
	if ( isset( $_POST['address'] ) ) {
		$address = sanitize_text_field( wp_unslash( $_POST['address'] ) );
		$fields['address'] = $address;
		$geo = site_pulse_mileage_geocode( $address );
		if ( $geo ) { $fields['lat'] = $geo['lat']; $fields['lng'] = $geo['lng']; }
	}

	$wpdb->update( site_pulse_table('mileage_locations'), $fields, [ 'id' => $id ] );
	wp_send_json_success();
}

add_action( 'wp_ajax_site_pulse_admin_add_mileage_location', 'site_pulse_ajax_admin_add_mileage_location' );
function site_pulse_ajax_admin_add_mileage_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	// wp_unslash() before sanitizing so apostrophes (arriving as \') aren't stored as Babe\'s.
	$name    = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
	$address = sanitize_text_field( wp_unslash( $_POST['address'] ?? '' ) );
	if ( ! $name || ! $address ) wp_send_json_error( [ 'message' => 'Name and address are required.' ] );

	$type        = sanitize_text_field( wp_unslash( $_POST['location_type'] ?? 'vendor' ) );
	$category    = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
	$code        = sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) );
	$is_business = isset( $_POST['is_business'] ) ? ( (int) $_POST['is_business'] ? 1 : 0 ) : 1;
	$notes       = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );

	global $wpdb;
	$now = current_time( 'mysql' );
	$wpdb->insert( site_pulse_table('mileage_locations'), [
		'name'          => $name,
		'address'       => $address,
		'location_type' => in_array( $type, [ 'restaurant', 'vendor', 'other' ], true ) ? $type : 'vendor',
		'category'      => $category,
		'code'          => ( $code === '' ? null : $code ),
		'is_business'   => $is_business,
		'notes'         => $notes,
		'status'        => 'pending',
		'created_by'    => get_current_user_id(),
		'created_at'    => $now,
		'updated_at'    => $now,
	] );
	$id = (int) $wpdb->insert_id;

	// Admin-added destinations skip the approval queue entirely — approved on the spot,
	// geocoded and distance-priced immediately.
	$res = site_pulse_mileage_approve_location( $id, get_current_user_id() );
	site_pulse_log( 'mileage_location_added', sprintf( 'Admin added location: %s', $name ), [ 'location_id' => $id ] );

	wp_send_json_success( [ 'id' => $id, 'distances_added' => $res['distances_added'] ?? 0 ] );
}

add_action( 'wp_ajax_site_pulse_admin_delete_mileage_location', 'site_pulse_ajax_admin_delete_mileage_location' );
function site_pulse_ajax_admin_delete_mileage_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid id.' ] );

	global $wpdb;
	$loc = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d", $id
	), ARRAY_A );
	if ( ! $loc ) wp_send_json_error( [ 'message' => 'Not found.' ] );

	// Entries whose legs reference this location must be recalculated once it's gone.
	$affected_entries = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT entry_id FROM " . site_pulse_table('mileage_legs') . " WHERE from_location_id = %d OR to_location_id = %d",
		$id, $id
	) ) ?: [];

	$wpdb->delete( site_pulse_table('mileage_legs'), [ 'from_location_id' => $id ] );
	$wpdb->delete( site_pulse_table('mileage_legs'), [ 'to_location_id'   => $id ] );
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM " . site_pulse_table('mileage_distances') . " WHERE from_id = %d OR to_id = %d", $id, $id
	) );
	// The directional toll cache and any driver based here point at this id too — left behind, the
	// home-base pointer dangles and that driver silently loses their Home bookend.
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM " . site_pulse_table('mileage_toll_routes') . "
		 WHERE from_location_id = %d OR to_location_id = %d", $id, $id
	) );
	$wpdb->update( site_pulse_table('user_profiles'),
		[ 'mileage_home_location_id' => 0 ],
		[ 'mileage_home_location_id' => $id ]
	);
	$wpdb->delete( site_pulse_table('mileage_locations'), [ 'id' => $id ] );

	foreach ( $affected_entries as $eid ) {
		site_pulse_mileage_recalc_entry( (int) $eid );
	}

	site_pulse_log( 'mileage_location_deleted',
		sprintf( 'Deleted location: %s', $loc['name'] ),
		[ 'name' => $loc['name'], 'address' => $loc['address'], 'entries_affected' => count( $affected_entries ) ]
	);

	wp_send_json_success( [ 'entries_affected' => count( $affected_entries ) ] );
}

/**
 * Promote a mileage location to "approved": geocode if needed, flip status, then compute its
 * distances and finalize any pending legs that reference it. Shared by the admin approve action
 * and the auto-approve path used when admin approval is turned off. Returns the location row plus
 * the distance/entry counts, or null if the id doesn't exist.
 */
function site_pulse_mileage_approve_location( int $id, int $approver_id ): ?array {
	global $wpdb;
	$loc = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d", $id
	), ARRAY_A );
	if ( ! $loc ) return null;

	if ( $loc['lat'] === null || $loc['lng'] === null ) {
		$geo = site_pulse_mileage_geocode( (string) $loc['address'] );
		if ( $geo ) {
			$wpdb->update( site_pulse_table('mileage_locations'),
				[ 'lat' => $geo['lat'], 'lng' => $geo['lng'] ],
				[ 'id' => $id ]
			);
		}
	}

	$now = current_time( 'mysql' );
	$wpdb->update( site_pulse_table('mileage_locations'),
		[
			'status'      => 'approved',
			'approved_by' => $approver_id,
			'approved_at' => $now,
			'updated_at'  => $now,
		],
		[ 'id' => $id ]
	);

	$distances_added = site_pulse_mileage_compute_distances_for( $id );
	$entries_updated = site_pulse_mileage_finalize_legs_for_location( $id );

	return [
		'loc'             => $loc,
		'distances_added' => count( $distances_added ),
		'entries_updated' => count( $entries_updated ),
	];
}

add_action( 'wp_ajax_site_pulse_admin_approve_mileage_location', 'site_pulse_ajax_admin_approve_mileage_location' );
function site_pulse_ajax_admin_approve_mileage_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid id.' ] );

	$res = site_pulse_mileage_approve_location( $id, get_current_user_id() );
	if ( ! $res ) wp_send_json_error( [ 'message' => 'Not found.' ] );

	$loc = $res['loc'];
	if ( (int) $loc['created_by'] ) {
		site_pulse_dispatch_notification( 'mileage_approved', (int) $loc['created_by'],
			sprintf( 'Your mileage location was approved: %s', $loc['name'] ),
			$id, 'mileage_location'
		);
	}
	site_pulse_log( 'mileage_location_approved',
		sprintf( 'Approved location: %s', $loc['name'] ),
		[ 'location_id' => $id, 'distances_added' => $res['distances_added'], 'entries_updated' => $res['entries_updated'] ]
	);

	wp_send_json_success( [
		'distances_added' => $res['distances_added'],
		'entries_updated' => $res['entries_updated'],
	] );
}

add_action( 'wp_ajax_site_pulse_admin_reject_mileage_location', 'site_pulse_ajax_admin_reject_mileage_location' );
function site_pulse_ajax_admin_reject_mileage_location(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$id = (int) ( $_POST['id'] ?? 0 );
	if ( ! $id ) wp_send_json_error( [ 'message' => 'Invalid id.' ] );

	global $wpdb;
	$loc = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM " . site_pulse_table('mileage_locations') . " WHERE id = %d AND status = 'pending'", $id
	), ARRAY_A );
	if ( ! $loc ) wp_send_json_error( [ 'message' => 'Not found or already approved.' ] );

	$affected_entries = $wpdb->get_col( $wpdb->prepare(
		"SELECT DISTINCT entry_id FROM " . site_pulse_table('mileage_legs') . " WHERE from_location_id = %d OR to_location_id = %d",
		$id, $id
	) ) ?: [];

	$wpdb->delete( site_pulse_table('mileage_legs'), [ 'from_location_id' => $id ] );
	$wpdb->delete( site_pulse_table('mileage_legs'), [ 'to_location_id'   => $id ] );
	$wpdb->delete( site_pulse_table('mileage_locations'), [ 'id' => $id ] );

	foreach ( $affected_entries as $eid ) {
		site_pulse_mileage_recalc_entry( (int) $eid );
	}

	if ( (int) $loc['created_by'] ) {
		site_pulse_dispatch_notification( 'mileage_rejected', (int) $loc['created_by'],
			sprintf( 'Your mileage location was rejected: %s — affected legs were removed from your entries.', $loc['name'] ),
			0, 'mileage_location'
		);
	}
	site_pulse_log( 'mileage_location_rejected',
		sprintf( 'Rejected location: %s', $loc['name'] ),
		[ 'name' => $loc['name'], 'address' => $loc['address'], 'entries_affected' => count( $affected_entries ) ]
	);

	wp_send_json_success( [ 'entries_affected' => count( $affected_entries ) ] );
}

add_action( 'wp_ajax_site_pulse_admin_save_mileage_rate', 'site_pulse_ajax_admin_save_mileage_rate' );
function site_pulse_ajax_admin_save_mileage_rate(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$rate = (float) ( $_POST['rate'] ?? 0 );
	if ( $rate <= 0 || $rate > 5 ) wp_send_json_error( [ 'message' => 'Rate must be between 0 and $5/mi.' ] );

	site_pulse_set_setting( 'mileage_rate', (string) $rate );

	// Optional trailer surcharge rate ($/mile added on trailer legs). 0 disables it.
	if ( isset( $_POST['trailer_rate'] ) ) {
		$trailer = (float) $_POST['trailer_rate'];
		if ( $trailer < 0 || $trailer > 5 ) wp_send_json_error( [ 'message' => 'Trailer rate must be between 0 and $5/mi.' ] );
		site_pulse_set_setting( 'mileage_trailer_rate', (string) $trailer );
	}

	wp_send_json_success( [ 'rate' => $rate, 'trailer_rate' => site_pulse_mileage_trailer_rate() ] );
}

add_action( 'wp_ajax_site_pulse_admin_get_mileage_purposes', 'site_pulse_ajax_admin_get_mileage_purposes' );
function site_pulse_ajax_admin_get_mileage_purposes(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;
	wp_send_json_success( [ 'purposes' => site_pulse_mileage_purposes() ] );
}

add_action( 'wp_ajax_site_pulse_admin_save_mileage_purposes', 'site_pulse_ajax_admin_save_mileage_purposes' );
function site_pulse_ajax_admin_save_mileage_purposes(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	// Sent as a JSON string of { label, requires_note } objects (spAjax can't serialize an
	// array of objects via FormData). Decode, dedupe by label, and store.
	$raw = json_decode( (string) wp_unslash( $_POST['purposes'] ?? '' ), true );
	if ( ! is_array( $raw ) ) $raw = [];
	$clean = [];
	$seen  = [];
	foreach ( $raw as $item ) {
		if ( is_array( $item ) ) {
			$label = sanitize_text_field( (string) ( $item['label'] ?? '' ) );
			$req   = ! empty( $item['requires_note'] ) && $item['requires_note'] !== 'false';
		} else {
			$label = sanitize_text_field( (string) $item );
			$req   = false;
		}
		if ( $label === '' ) continue;
		$key = strtolower( $label );
		if ( isset( $seen[ $key ] ) ) continue;
		$seen[ $key ] = true;
		$clean[] = [ 'label' => $label, 'requires_note' => (bool) $req ];
	}
	site_pulse_set_setting( 'mileage_purposes', wp_json_encode( $clean ) );
	wp_send_json_success( [ 'purposes' => $clean ] );
}

// Chart of accounts — the master GL account list ([{number, description}]) that feeds the Section E
// account dropdown and the category editor. Posted as a JSON string; deduped by number.
add_action( 'wp_ajax_site_pulse_admin_save_expense_accounts', 'site_pulse_ajax_admin_save_expense_accounts' );
function site_pulse_ajax_admin_save_expense_accounts(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$raw = json_decode( (string) wp_unslash( $_POST['accounts'] ?? '' ), true );
	if ( ! is_array( $raw ) ) $raw = [];
	$clean = [];
	$seen  = [];
	foreach ( $raw as $item ) {
		if ( ! is_array( $item ) ) continue;
		$num = sanitize_text_field( (string) ( $item['number'] ?? '' ) );
		if ( $num === '' || isset( $seen[ $num ] ) ) continue;
		$seen[ $num ] = true;
		$clean[] = [
			'number'      => $num,
			'category'    => sanitize_text_field( (string) ( $item['category'] ?? '' ) ),
			'description' => sanitize_text_field( (string) ( $item['description'] ?? '' ) ),
		];
	}
	site_pulse_set_setting( 'expense_accounts', wp_json_encode( $clean ) );
	wp_send_json_success( [ 'accounts' => $clean ] );
}

// Per-section expense categories ({ B:[{key,label,account}], C:[…], D:[…], E:[…], F:[…] }). Existing
// keys are preserved (so stored account_codes + receipt-scan snapping stay stable); a row with no key
// (a newly added category) gets a slug from its label. Only the fixed sections are accepted.
add_action( 'wp_ajax_site_pulse_admin_save_expense_categories', 'site_pulse_ajax_admin_save_expense_categories' );
function site_pulse_ajax_admin_save_expense_categories(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$raw = json_decode( (string) wp_unslash( $_POST['categories'] ?? '' ), true );
	if ( ! is_array( $raw ) ) $raw = [];

	$out = [];
	foreach ( array_keys( site_pulse_expense_sections_defaults() ) as $sec ) {
		$rows  = ( isset( $raw[ $sec ] ) && is_array( $raw[ $sec ] ) ) ? $raw[ $sec ] : [];
		$clean = [];
		$seen  = [];
		foreach ( $rows as $c ) {
			if ( ! is_array( $c ) ) continue;
			$label = sanitize_text_field( (string) ( $c['label'] ?? '' ) );
			if ( $label === '' ) continue;
			$key = sanitize_key( (string) ( $c['key'] ?? '' ) );
			if ( $key === '' ) $key = sanitize_key( sanitize_title( $label ) );
			if ( $key === '' || isset( $seen[ $key ] ) ) continue;
			$seen[ $key ] = true;
			$clean[] = [
				'key'     => $key,
				'label'   => $label,
				'account' => sanitize_text_field( (string) ( $c['account'] ?? '' ) ),
			];
		}
		$out[ $sec ] = $clean;
	}
	site_pulse_set_setting( 'expense_categories', wp_json_encode( $out ) );
	wp_send_json_success( [ 'categories' => site_pulse_expense_sections() ] );
}

// Which GL accounts mileage posts to (reimbursement / tolls / trailer), so Section A joins the
// dynamic Summary of Expenses. Posted as a JSON string.
add_action( 'wp_ajax_site_pulse_admin_save_mileage_accounts', 'site_pulse_ajax_admin_save_mileage_accounts' );
function site_pulse_ajax_admin_save_mileage_accounts(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$raw = json_decode( (string) wp_unslash( $_POST['mileage_accounts'] ?? '' ), true );
	if ( ! is_array( $raw ) ) $raw = [];
	$out = [];
	foreach ( [ 'reimbursement', 'tolls', 'trailer' ] as $k ) {
		$out[ $k ] = sanitize_text_field( (string) ( $raw[ $k ] ?? '91310' ) );
		if ( $out[ $k ] === '' ) $out[ $k ] = '91310';
	}
	site_pulse_set_setting( 'expense_mileage_accounts', wp_json_encode( $out ) );
	wp_send_json_success( [ 'mileage_accounts' => $out ] );
}

// Bulk-add reviewed destination candidates (from a Timeline/MileIQ import) as approved
// locations. `items` is a JSON string of {name, address, lat, lng} objects.
add_action( 'wp_ajax_site_pulse_admin_bulk_add_mileage_locations', 'site_pulse_ajax_admin_bulk_add_mileage_locations' );
function site_pulse_ajax_admin_bulk_add_mileage_locations(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$items = json_decode( wp_unslash( $_POST['items'] ?? '[]' ), true );
	if ( ! is_array( $items ) || ! $items ) wp_send_json_error( [ 'message' => 'Nothing to import.' ] );

	global $wpdb;
	$now = current_time( 'mysql' );
	$uid = get_current_user_id();
	$added = 0;
	foreach ( $items as $it ) {
		$name = sanitize_text_field( $it['name'] ?? '' );
		if ( $name === '' ) continue;
		$address = sanitize_text_field( $it['address'] ?? '' );
		$lat = ( isset( $it['lat'] ) && $it['lat'] !== '' ) ? (float) $it['lat'] : null;
		$lng = ( isset( $it['lng'] ) && $it['lng'] !== '' ) ? (float) $it['lng'] : null;
		if ( ( $lat === null || $lng === null ) && $address ) {
			$geo = site_pulse_mileage_geocode( $address );
			if ( $geo ) { $lat = $geo['lat']; $lng = $geo['lng']; }
		}
		$wpdb->insert( site_pulse_table('mileage_locations'), [
			'name'          => $name,
			'address'       => $address,
			'lat'           => $lat,
			'lng'           => $lng,
			'location_type' => 'vendor',
			'is_business'   => 1,
			'is_active'     => 1,
			'status'        => 'approved',
			'created_by'    => $uid,
			'approved_by'   => $uid,
			'approved_at'   => $now,
			'created_at'    => $now,
			'updated_at'    => $now,
		] );
		$added++;
	}
	wp_send_json_success( [ 'added' => $added ] );
}

// Full distance matrix for the admin grid: every approved location + every stored pair.
add_action( 'wp_ajax_site_pulse_admin_get_mileage_matrix', 'site_pulse_ajax_admin_get_mileage_matrix' );
function site_pulse_ajax_admin_get_mileage_matrix(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	global $wpdb;
	$locs = $wpdb->get_results(
		"SELECT id, name FROM " . site_pulse_table('mileage_locations') . "
		 WHERE status = 'approved' ORDER BY name",
		ARRAY_A
	) ?: [];

	$rows = $wpdb->get_results(
		"SELECT from_id, to_id, miles, source FROM " . site_pulse_table('mileage_distances'),
		ARRAY_A
	) ?: [];

	// Key each pair as "lo-hi" (distances are symmetric / normalized).
	$dist = [];
	foreach ( $rows as $r ) {
		$dist[ (int) $r['from_id'] . '-' . (int) $r['to_id'] ] = [
			'miles'  => (float) $r['miles'],
			'source' => $r['source'],
		];
	}

	wp_send_json_success( [ 'locations' => $locs, 'distances' => $dist ] );
}

// Candidate duplicate destinations for review. Read-only — nothing merges until the admin says so.
add_action( 'wp_ajax_site_pulse_admin_find_mileage_duplicates', 'site_pulse_ajax_admin_find_mileage_duplicates' );
function site_pulse_ajax_admin_find_mileage_duplicates(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$groups = site_pulse_mileage_duplicate_groups();
	wp_send_json_success( [
		'groups' => $groups,
		'count'  => count( $groups ),
	] );
}

// Fold the picked duplicates into the survivor. Destructive, so the survivor is always chosen
// explicitly by the admin — there is deliberately no "merge everything automatically" path.
add_action( 'wp_ajax_site_pulse_admin_merge_mileage_locations', 'site_pulse_ajax_admin_merge_mileage_locations' );
function site_pulse_ajax_admin_merge_mileage_locations(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$survivor = (int) ( $_POST['survivor_id'] ?? 0 );
	$losers   = array_map( 'intval', (array) ( $_POST['loser_ids'] ?? [] ) );
	if ( ! $survivor || ! $losers ) wp_send_json_error( [ 'message' => 'Pick which destination to keep and at least one to merge into it.' ] );

	$res = site_pulse_mileage_merge_locations( $survivor, $losers );
	if ( ! $res ) wp_send_json_error( [ 'message' => 'Those destinations no longer exist — refresh and try again.' ] );

	wp_send_json_success( $res );
}

// Manual override of a single pair (forces the value, bypassing the keep-larger rule).
add_action( 'wp_ajax_site_pulse_admin_save_mileage_distance', 'site_pulse_ajax_admin_save_mileage_distance' );
function site_pulse_ajax_admin_save_mileage_distance(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$a     = (int) ( $_POST['from_id'] ?? 0 );
	$b     = (int) ( $_POST['to_id'] ?? 0 );
	$miles = round( (float) ( $_POST['miles'] ?? 0 ), 2 );
	if ( ! $a || ! $b || $a === $b ) wp_send_json_error( [ 'message' => 'Invalid pair.' ] );
	if ( $miles < 0 ) wp_send_json_error( [ 'message' => 'Miles must be 0 or more.' ] );

	[ $lo, $hi ] = site_pulse_mileage_normalize_pair( $a, $b );
	global $wpdb;
	$exists = $wpdb->get_var( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table('mileage_distances') . " WHERE from_id = %d AND to_id = %d",
		$lo, $hi
	) );
	if ( $exists ) {
		$wpdb->update( site_pulse_table('mileage_distances'),
			[ 'miles' => $miles, 'source' => 'manual' ],
			[ 'from_id' => $lo, 'to_id' => $hi ]
		);
	} else {
		$wpdb->insert( site_pulse_table('mileage_distances'), [
			'from_id'    => $lo,
			'to_id'      => $hi,
			'miles'      => $miles,
			'source'     => 'manual',
			'created_at' => current_time( 'mysql' ),
		] );
	}

	// Fill any pending (uncomputed) legs that were waiting on this pair. Already-finalized
	// legs keep their logged miles — we don't silently rewrite history.
	site_pulse_mileage_finalize_legs_for_location( $lo );
	wp_send_json_success( [ 'miles' => $miles ] );
}

add_action( 'wp_ajax_site_pulse_admin_get_toll_settings', 'site_pulse_ajax_admin_get_toll_settings' );
function site_pulse_ajax_admin_get_toll_settings(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	$key = site_pulse_tollguru_key();
	wp_send_json_success( [
		'key_set'      => $key !== '',
		'key_preview'  => $key ? substr( $key, 0, 4 ) . '…' . substr( $key, -4 ) : '',
		'mode'         => site_pulse_toll_mode(),
		'vehicle_type' => site_pulse_toll_vehicle_type(),
		'cost_basis'   => site_pulse_toll_cost_basis(),
	] );
}

add_action( 'wp_ajax_site_pulse_admin_save_toll_settings', 'site_pulse_ajax_admin_save_toll_settings' );
function site_pulse_ajax_admin_save_toll_settings(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	// Only overwrite the key when a non-empty value is posted, so re-saving the
	// settings panel without re-typing the key doesn't wipe it.
	if ( isset( $_POST['tollguru_api_key'] ) && $_POST['tollguru_api_key'] !== '' ) {
		site_pulse_set_setting( 'tollguru_api_key', sanitize_text_field( $_POST['tollguru_api_key'] ) );
	}
	if ( isset( $_POST['vehicle_type'] ) && $_POST['vehicle_type'] !== '' ) {
		site_pulse_set_setting( 'toll_vehicle_type', sanitize_text_field( $_POST['vehicle_type'] ) );
	}
	if ( isset( $_POST['cost_basis'] ) ) {
		site_pulse_set_setting( 'toll_cost_basis', $_POST['cost_basis'] === 'tag' ? 'tag' : 'cash' );
	}
	if ( isset( $_POST['mode'] ) ) {
		site_pulse_set_setting( 'toll_mode', $_POST['mode'] === 'ntta_csv' ? 'ntta_csv' : 'tollguru' );
	}
	wp_send_json_success( [
		'mode'         => site_pulse_toll_mode(),
		'vehicle_type' => site_pulse_toll_vehicle_type(),
		'cost_basis'   => site_pulse_toll_cost_basis(),
	] );
}

add_action( 'wp_ajax_site_pulse_admin_test_toll_api', 'site_pulse_ajax_admin_test_toll_api' );
function site_pulse_ajax_admin_test_toll_api(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	// Match the sibling save-toll-settings gate: a mileage admin (manage_mileage) can test the API too, not only god.
	if ( ! site_pulse_mileage_admin_check() ) return;

	$key = site_pulse_tollguru_key();
	if ( ! $key ) {
		wp_send_json_success( [ 'error' => 'No TollGuru API key set — enter it in the toll settings above and save first.' ] );
	}

	// Price a real toll via the basic Toll API (origin-destination). $0 is a valid result —
	// it just means that route has no tolls; the key still works. $debug captures TollGuru's
	// raw status/body. Admin can pick a specific From/To pair; otherwise the two lowest-id.
	global $wpdb;
	$from_id = (int) ( $_POST['from'] ?? 0 );
	$to_id   = (int) ( $_POST['to'] ?? 0 );

	if ( $from_id && $to_id ) {
		if ( $from_id === $to_id ) {
			wp_send_json_success( [ 'error' => 'Pick two different locations to test.' ] );
		}
		$found = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, name FROM " . site_pulse_table('mileage_locations') . "
			 WHERE id IN (%d, %d) AND lat IS NOT NULL AND lng IS NOT NULL",
			$from_id, $to_id
		), ARRAY_A ) ?: [];
		$by = [];
		foreach ( $found as $l ) $by[ (int) $l['id'] ] = $l;
		if ( ! isset( $by[ $from_id ], $by[ $to_id ] ) ) {
			wp_send_json_success( [ 'error' => 'Both locations must be geocoded (have map coordinates) to test.' ] );
		}
		$locs = [ $by[ $from_id ], $by[ $to_id ] ];   // preserve From → To direction
	} else {
		$locs = $wpdb->get_results(
			"SELECT id, name FROM " . site_pulse_table('mileage_locations') . "
			 WHERE status = 'approved' AND lat IS NOT NULL AND lng IS NOT NULL
			 ORDER BY id ASC LIMIT 2", ARRAY_A ) ?: [];
		if ( count( $locs ) < 2 ) {
			wp_send_json_success( [ 'error' => 'Need at least two approved, geocoded mileage locations to run a test.' ] );
		}
	}

	$debug = [];
	$toll  = site_pulse_tollguru_compute_toll( (int) $locs[0]['id'], (int) $locs[1]['id'], $debug );

	if ( $toll === null ) {
		wp_send_json_success( [
			'error'        => 'TollGuru rejected the request. See the raw response below.',
			'key_preview'  => substr( $key, 0, 4 ) . '…' . substr( $key, -4 ),
			'vehicle_type' => site_pulse_toll_vehicle_type(),
			'attempts'     => [ [ 'endpoint' => 'origin-destination-waypoints', 'status' => $debug['status'] ?? '?', 'body' => $debug['body'] ?? '' ] ],
		] );
	}

	wp_send_json_success( [
		'ok'           => true,
		'endpoint'     => 'origin-destination-waypoints',
		'key_preview'  => substr( $key, 0, 4 ) . '…' . substr( $key, -4 ),
		'from'         => $locs[0]['name'],
		'to'           => $locs[1]['name'],
		'vehicle_type' => site_pulse_toll_vehicle_type(),
		'tag'          => $toll['tag'],
		'cash'         => $toll['cash'],
		'plaza_count'  => $toll['plaza_count'],
		'plazas'       => $toll['plaza_sequence'] ? ( json_decode( $toll['plaza_sequence'], true ) ?: [] ) : [],
		// Diagnostic: the raw route-level costs + a sample plaza, so we can see exactly
		// where (if anywhere) TollGuru put the dollar amounts.
		'raw_costs'    => $debug['costs'] ?? null,
		'sample_toll'  => $debug['sample_toll'] ?? null,
	] );
}

/**
 * Probe whether this TollGuru key may use the POLYLINE endpoint
 * (complete-polyline-from-mapping-service) — i.e. price tolls along the EXACT Google route
 * instead of letting TollGuru re-route from from/to. Builds the Google polyline for the
 * chosen pair, POSTs it to the polyline endpoint, and reports authorization + result so we
 * can tell, definitively, whether the plan already includes it or an upgrade is needed.
 * God-only, read-only (no caching, no DB writes).
 */
add_action( 'wp_ajax_site_pulse_admin_test_toll_polyline', 'site_pulse_ajax_admin_test_toll_polyline' );
function site_pulse_ajax_admin_test_toll_polyline(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	// Match the sibling save-toll-settings gate: a mileage admin (manage_mileage) can test the API too, not only god.
	if ( ! site_pulse_mileage_admin_check() ) return;

	$key = site_pulse_tollguru_key();
	if ( ! $key ) {
		wp_send_json_success( [ 'error' => 'No TollGuru API key set — enter it in Site Settings and save first.' ] );
	}

	global $wpdb;
	$from_id = (int) ( $_POST['from'] ?? 0 );
	$to_id   = (int) ( $_POST['to'] ?? 0 );

	if ( $from_id && $to_id ) {
		if ( $from_id === $to_id ) wp_send_json_success( [ 'error' => 'Pick two different locations to test.' ] );
		$found = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, name FROM " . site_pulse_table('mileage_locations') . "
			 WHERE id IN (%d, %d) AND lat IS NOT NULL AND lng IS NOT NULL",
			$from_id, $to_id
		), ARRAY_A ) ?: [];
		$by = [];
		foreach ( $found as $l ) $by[ (int) $l['id'] ] = $l;
		if ( ! isset( $by[ $from_id ], $by[ $to_id ] ) ) wp_send_json_success( [ 'error' => 'Both locations must be geocoded to test.' ] );
		$locs = [ $by[ $from_id ], $by[ $to_id ] ];
	} else {
		$locs = $wpdb->get_results(
			"SELECT id, name FROM " . site_pulse_table('mileage_locations') . "
			 WHERE status = 'approved' AND lat IS NOT NULL AND lng IS NOT NULL
			 ORDER BY id ASC LIMIT 2", ARRAY_A ) ?: [];
		if ( count( $locs ) < 2 ) wp_send_json_success( [ 'error' => 'Need at least two approved, geocoded locations to run a test.' ] );
	}

	// 1) Build the exact Google route polyline for this pair (this part uses the Google key).
	$polyline = site_pulse_mileage_compute_route( (int) $locs[0]['id'], (int) $locs[1]['id'] );
	if ( ! $polyline ) {
		wp_send_json_success( [ 'error' => 'Could not build a Google route polyline for this pair — check the Google Routes API key / quota (see mileage error log).' ] );
	}

	// 2) Send that exact geometry to TollGuru's polyline endpoint.
	$body = [
		'source'   => 'google',           // the mapping service that produced the polyline
		'polyline' => $polyline,
		'vehicle'  => [ 'type' => site_pulse_toll_vehicle_type() ],
	];
	$response = wp_remote_post( 'https://apis.tollguru.com/toll/v2/complete-polyline-from-mapping-service', [
		'timeout' => 25,
		'headers' => [ 'Content-Type' => 'application/json', 'x-api-key' => $key ],
		'body'    => wp_json_encode( $body ),
	] );

	if ( is_wp_error( $response ) ) {
		wp_send_json_success( [ 'error' => 'Request failed: ' . $response->get_error_message() ] );
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$raw  = (string) wp_remote_retrieve_body( $response );
	$data = json_decode( $raw, true );
	$route = is_array( $data ) ? ( $data['routes'][0] ?? null ) : null;

	// Verdict: 200 with a route = the key already allows the polyline endpoint. 401/403 (or a
	// plan/authorization message) = it's gated and an upgrade is needed.
	$authorized = ( $code === 200 && $route );
	$gated      = in_array( $code, [ 401, 402, 403 ], true );

	$plazas = [];
	$tag = $cash = null;
	if ( $route ) {
		$costs = $route['costs'] ?? [];
		$tag   = isset( $costs['tag'] )  ? (float) $costs['tag']  : null;
		$cash  = isset( $costs['cash'] ) ? (float) $costs['cash'] : null;
		$tolls = is_array( $route['tolls'] ?? null ) ? $route['tolls'] : [];
		$plazas = array_values( array_filter( array_map( fn( $t ) => $t['name'] ?? null, $tolls ) ) );
	}

	wp_send_json_success( [
		'authorized'   => $authorized,
		'gated'        => $gated,
		'status'       => $code,
		'endpoint'     => 'complete-polyline-from-mapping-service',
		'key_preview'  => substr( $key, 0, 4 ) . '…' . substr( $key, -4 ),
		'from'         => $locs[0]['name'],
		'to'           => $locs[1]['name'],
		'vehicle_type' => site_pulse_toll_vehicle_type(),
		'polyline_len' => strlen( $polyline ),
		'tag'          => $tag,
		'cash'         => $cash,
		'plazas'       => $plazas,
		'message'      => is_array( $data ) ? ( $data['message'] ?? ( $data['error'] ?? null ) ) : null,
		'body'         => mb_substr( $raw, 0, 800 ),   // raw response for diagnosis
	] );
}

add_action( 'wp_ajax_site_pulse_admin_test_mileage_api', 'site_pulse_ajax_admin_test_mileage_api' );
function site_pulse_ajax_admin_test_mileage_api(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	// Match the sibling save-mileage/toll gate: a mileage admin (manage_mileage) can test the API too, not only god.
	if ( ! site_pulse_mileage_admin_check() ) return;

	$key = site_pulse_mileage_google_key();

	$key_source = 'NOT SET';
	if ( site_pulse_get_setting( 'google_api_key', '' ) ) {
		$key_source = 'Site Settings → Google API Key';
	} elseif ( defined( '_PLACES_API' ) && _PLACES_API ) {
		$key_source = '_PLACES_API constant (wp-config: BP_PLACES_KEY)';
	} elseif ( get_option( 'bp_places_api', '' ) ) {
		$key_source = 'wp option: bp_places_api';
	}

	$result = [
		'key_source'      => $key_source,
		'key_preview'     => $key ? substr( $key, 0, 6 ) . '...' . substr( $key, -4 ) : '(empty)',
		'geocode'         => null,
		'distance_matrix' => null,
	];

	if ( ! $key ) {
		$result['error'] = "No API key found. Enter a Google API Key in Site Settings, or define('BP_PLACES_KEY', 'AIza...') in wp-config.php.";
		wp_send_json_success( $result );
	}

	// Geocode test
	$geo_url = add_query_arg( [
		'address' => 'Arlington, TX',
		'key'     => $key,
	], 'https://maps.googleapis.com/maps/api/geocode/json' );

	$resp = wp_remote_get( $geo_url, [ 'timeout' => 15 ] );
	if ( is_wp_error( $resp ) ) {
		$result['geocode'] = [ 'ok' => false, 'error' => 'wp_remote_get: ' . $resp->get_error_message() ];
	} else {
		$body = wp_remote_retrieve_body( $resp );
		$data = json_decode( $body, true );
		$status = $data['status'] ?? 'UNKNOWN';
		$err    = $data['error_message'] ?? '';
		if ( $status === 'OK' && ! empty( $data['results'][0]['geometry']['location'] ) ) {
			$loc = $data['results'][0]['geometry']['location'];
			$result['geocode'] = [
				'ok'     => true,
				'status' => $status,
				'result' => round( $loc['lat'], 4 ) . ',' . round( $loc['lng'], 4 ),
			];
		} else {
			$result['geocode'] = [
				'ok'     => false,
				'status' => $status,
				'error'  => $err ?: 'No geometry in response',
			];
		}
	}

	// Routes API test (Compute Route Matrix — replaces legacy Distance Matrix)
	$routes_body = [
		'origins'           => [ [ 'waypoint' => [ 'address' => 'Arlington, TX' ] ] ],
		'destinations'      => [ [ 'waypoint' => [ 'address' => 'Burleson, TX' ] ] ],
		'travelMode'        => 'DRIVE',
		'routingPreference' => 'TRAFFIC_UNAWARE',
	];

	$resp = wp_remote_post( 'https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix', [
		'timeout' => 25,
		'headers' => [
			'Content-Type'     => 'application/json',
			'X-Goog-Api-Key'   => $key,
			'X-Goog-FieldMask' => 'originIndex,destinationIndex,distanceMeters,condition',
		],
		'body'    => wp_json_encode( $routes_body ),
	] );

	if ( is_wp_error( $resp ) ) {
		$result['distance_matrix'] = [ 'ok' => false, 'error' => 'wp_remote_post: ' . $resp->get_error_message() ];
	} else {
		$raw     = wp_remote_retrieve_body( $resp );
		$code    = wp_remote_retrieve_response_code( $resp );
		$data    = json_decode( $raw, true );
		$preview = substr( $raw, 0, 600 );

		// Routes API can wrap an error either at the top level or in the first array element
		$err_obj = $data['error'] ?? ( isset( $data[0]['error'] ) ? $data[0]['error'] : null );

		if ( $err_obj ) {
			$result['distance_matrix'] = [
				'ok'             => false,
				'status'         => $err_obj['status'] ?? 'ERROR',
				'element_status' => 'N/A',
				'http_code'      => $code,
				'error'          => $err_obj['message'] ?? 'Unknown error',
				'raw'            => $preview,
			];
		} elseif ( is_array( $data ) && ! empty( $data ) ) {
			// Element may live at $data[0] (array form) or $data itself (single-object form)
			$el = isset( $data[0] ) && is_array( $data[0] ) ? $data[0] : $data;
			$cond  = $el['condition'] ?? '';
			$dist  = $el['distanceMeters'] ?? null;

			if ( $dist !== null ) {
				// Distance present → treat as successful even if condition was omitted
				$miles = (float) $dist / 1609.344;
				$result['distance_matrix'] = [
					'ok'             => true,
					'status'         => 'OK',
					'element_status' => $cond ?: 'ROUTE_EXISTS (assumed)',
					'http_code'      => $code,
					'miles'          => round( $miles, 2 ),
				];
			} else {
				$result['distance_matrix'] = [
					'ok'             => false,
					'status'         => 'OK',
					'element_status' => $cond ?: 'NO_DISTANCE',
					'http_code'      => $code,
					'error'          => 'Response had no distanceMeters. Raw: ' . $preview,
					'raw'            => $preview,
				];
			}
		} else {
			$result['distance_matrix'] = [
				'ok'             => false,
				'status'         => 'EMPTY',
				'element_status' => 'N/A',
				'http_code'      => $code,
				'error'          => 'Empty/non-JSON response',
				'raw'            => $preview,
			];
		}
	}

	wp_send_json_success( $result );
}

add_action( 'wp_ajax_site_pulse_get_pending_mileage_count', 'site_pulse_ajax_get_pending_mileage_count' );
function site_pulse_ajax_get_pending_mileage_count(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	$uid = site_pulse_effective_user_id();
	if ( ! site_pulse_user_can( $uid, 'manage_mileage' ) && ! site_pulse_god_can_override() ) {
		wp_send_json_success( [ 'count' => 0 ] );
		return;
	}
	global $wpdb;
	$count = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM " . site_pulse_table('mileage_locations') . " WHERE status = 'pending'"
	);
	wp_send_json_success( [ 'count' => $count ] );
}

add_action( 'wp_ajax_site_pulse_admin_recompute_mileage_distances', 'site_pulse_ajax_admin_recompute_mileage_distances' );
function site_pulse_ajax_admin_recompute_mileage_distances(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_mileage_admin_check() ) return;

	// Batched on purpose. Each location costs two Routes API round trips (plus a geocode when it has no
	// coordinates), so a full destination list ran ~70 sequential HTTPS calls inside ONE admin-ajax
	// request and hit the PHP time limit part-way through — silently, leaving a half-filled matrix and
	// no error to explain it. The browser now walks the list a few stops at a time and shows progress.
	$offset = max( 0, (int) ( $_POST['offset'] ?? 0 ) );
	$batch  = 4;

	global $wpdb;
	$total = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM " . site_pulse_table('mileage_locations') . " WHERE status = 'approved'"
	);
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT id FROM " . site_pulse_table('mileage_locations') . "
		 WHERE status = 'approved' ORDER BY id LIMIT %d OFFSET %d",
		$batch, $offset
	) ) ?: [];

	$added = 0; $geocoded = 0; $failed = 0; $error = '';
	foreach ( $ids as $id ) {
		$res    = site_pulse_mileage_prepare_location( (int) $id );
		$added += $res['distances'];
		if ( $res['geocoded'] ) $geocoded++;
		if ( $res['error'] !== '' ) { $failed++; $error = $res['error']; }
	}

	$processed = $offset + count( $ids );
	wp_send_json_success( [
		'distances_added'     => $added,
		'geocoded'            => $geocoded,
		'locations_processed' => count( $ids ),
		'failed'              => $failed,
		'error'               => $error,
		'next_offset'         => $processed,
		'total'               => $total,
		'done'                => ( ! $ids || $processed >= $total ),
	] );
}


/*--------------------------------------------------------------
# Short URLs: /sp-login and /sp-admin → /site-pulse-login/ (301)
--------------------------------------------------------------*/

add_action( 'parse_request', 'site_pulse_short_url_redirect', 0 );
function site_pulse_short_url_redirect(): void {
	if ( is_admin() || wp_doing_ajax() ) return;
	$path = strtolower( trim( (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' ) );
	$base = strtolower( trim( (string) parse_url( home_url(), PHP_URL_PATH ), '/' ) );
	if ( $base !== '' && strpos( $path, $base . '/' ) === 0 ) $path = substr( $path, strlen( $base ) + 1 );
	if ( ! in_array( $path, [ 'sp-login', 'sp-admin' ], true ) ) return;
	wp_redirect( home_url( '/site-pulse-login/' ), 301 );
	exit;
}


/*--------------------------------------------------------------
# Auth Guard
--------------------------------------------------------------*/

add_action( 'template_redirect', 'site_pulse_auth_guard' );
function site_pulse_auth_guard(): void {
	global $post;
	if ( ! $post || $post->post_name === 'site-pulse-login' ) return;

	$sp_slugs = [ 'site-pulse-dashboard' ];
	if ( ! in_array( $post->post_name, $sp_slugs, true ) ) return;

	if ( ! is_user_logged_in() ) {
		wp_safe_redirect( home_url( '/site-pulse-login/' ) );
		exit;
	}

	$current_user = wp_get_current_user();
	$is_wp_admin  = in_array( 'administrator', (array) $current_user->roles, true );
	$profile      = site_pulse_get_user_profile( $current_user->ID );

	if ( ! $is_wp_admin && ( ! $profile || $profile['status'] !== 'active' ) ) {
		wp_logout();
		wp_safe_redirect( home_url( '/site-pulse-login/?error=inactive' ) );
		exit;
	}
}

add_shortcode('get-google-alerts', function($atts){
    $a = shortcode_atts(['keywords' => '', 'max' => 10], $atts);
    if (empty($a['keywords'])) return '';

    $query    = urlencode('"' . $a['keywords'] . '"');   // exact-phrase match
    $feed_url = "https://news.google.com/rss/search?q={$query}&hl=en-US&gl=US&ceid=US:en";

    $feed = fetch_feed($feed_url);
    if (is_wp_error($feed)) return '';

    $items = $feed->get_items(0, (int)$a['max']);
    if (!$items) return '<p>No recent results.</p>';

    $out = '<ul class="ga-feed">';
    foreach ($items as $item) {
        $link = esc_url($item->get_permalink());

        // Google News supplies the publisher in an RSS <source url="...">Name</source>
        // element. SimplePie's get_source() is Atom-only, so read the raw tag instead.
        $pub    = '';
        $domain = '';
        $src_tags = $item->get_item_tags('', 'source');
        if (!empty($src_tags[0])) {
            $pub = isset($src_tags[0]['data']) ? trim($src_tags[0]['data']) : '';
            if (!empty($src_tags[0]['attribs']['']['url'])) {
                $domain = wp_parse_url($src_tags[0]['attribs']['']['url'], PHP_URL_HOST);
            }
        }

        // Google News titles read "Headline - Publication" — drop the trailing source.
        $title = $item->get_title();
        if ($pub && substr($title, -strlen(' - ' . $pub)) === ' - ' . $pub) {
            $title = rtrim(substr($title, 0, -strlen(' - ' . $pub)));
        }

        // Option A: publisher favicon via Google's favicon service (no per-article fetch).
        $favicon = $domain
            ? 'https://www.google.com/s2/favicons?domain=' . rawurlencode($domain) . '&sz=64'
            : '';

        $out .= '<li class="ga-item">';

        // Title
        $out .= '<a class="ga-title" href="' . $link . '" target="_blank" rel="noopener">' . esc_html($title) . '</a>';

        // Meta row: ICON | Publication · Date. (The whole item is the link — see .ga-title::after.)
        $out .= '<div class="ga-meta">';
        if ($favicon) {
            $out .= '<img class="ga-favicon" src="' . esc_url($favicon) . '" width="20" height="20" alt="" loading="lazy">';
        }
        if ($pub) {
            $out .= '<span class="ga-pub">' . esc_html($pub) . '</span>';
            $out .= '<span class="ga-sep">&middot;</span>';
        }
        $out .= '<span class="ga-date">' . esc_html($item->get_date('M j, Y')) . '</span>';
        $out .= '</div>';

        $out .= '</li>';
    }
    return $out . '</ul>';
});




add_filter( 'battleplan_icon_map', 'battleplan_addSitePulseIcons' );
function battleplan_addSitePulseIcons( $icons ) {
	$icons['speedometer'] = [ '<g transform="translate(0 180)"><path d="m260.46 74.85-23.52.14-.22-50.91c-52 2.84-100.31 23.01-138.35 57.43 11.78 13.07 22.73 23.1 35.26 35.13-4.18 6.6-10.12 11.45-16.49 17.31L81.37 98.69c-34.74 38.44-54.72 86.8-57.4 138.22l66.51.02-.09 23.13-90.13.27C-6.26 116.82 108.46.01 248.72 0c140-.01 255.18 116.86 248.38 260.24l-89.35.07c-2.03-7.55-1.22-14.78-.82-23.42l66.48-.18c-2.72-51.1-22.61-99.62-57.36-138.02l-35.8 35.3-16.84-16.69 35.58-35.72c-38.11-34.34-86.17-54.95-138.26-57.33l-.28 50.61Z"/><path d="M273.65 246.11c-4.81 12.15-6.59 22.94-19.71 25.58-11.55 2.32-23.4-4.27-27.49-14.76-3.94-12.55.83-24.49 12.63-30.36l75.29-83.44z"/></g>' ];

	$icons['car'] = [ '<g transform="translate(0 260)"><path d="m352.53 165.24-210.83.5c3.93-22.08-4.87-43.11-21.89-55.05-18.32-12.86-42.17-13.06-60.6-.66-18.16 12.2-27.45 33.55-22.58 56.17l-20.44-.41c-8.13-.16-15.67-8.16-15.9-16.3-.54-19.28-.59-38.3 2.23-56.69 5.72-37.23 44.52-29.44 76.62-45.54l42.62-27.76c45.87-29.88 130.38-20.9 184.64-3.01 30.01 9.89 55.07 26.42 79.47 46.66 31.29 6.05 83.1 9.84 102.13 30.2 13.09 14 14.31 51.82 5.72 72.24l-35.61.04c6.31-34.94-18.87-64.33-52-64.64-32.54-.3-59.05 27.36-53.57 64.27ZM221.44 61.72l-5.29-43.12c-39.9.41-83.85 10.71-108.75 41.7zm132.04 4.65c-6.42-11.32-14.06-13.99-22.12-19.81-28.9-16.75-60.12-25.56-94.76-27.63l5.97 43.73 110.92 3.71Z"/><circle cx="88.96" cy="154.56" r="41.52"/><circle cx="405.45" cy="154.53" r="41.52"/></g>' ];

	$icons['toll'] = [ '<g transform="translate(0 150)"><path d="m333.83 59.73 25.72.05L380.57.35 410.39 0l-21.6 59.7 28.66.34L438.89.23l24.69.88c2.98.11 9.55 4.26 9.65 7.36.48 15.19.65 28.9-.15 43.91-.28 5.24-9.33 9.29-13.98 9.29l-57.04-.04h-53.13l-61.94-.1-222.03-.33c-5.11 0-11.63-3.45-13.64-7.42-.38-15.16-.6-29.28.2-44.27.35-6.53 10.35-9.1 15.39-9.14L99.34.11l54.33-.04 26.03.44-20.82 59.03c9.93.47 18.14.53 28.54.33L208.72.2l29.46.27-21.02 59.11c9.73.5 18.94.55 28.6.06l19.07-52.93c.52-1.44.57-3.94.52-6.25l31.37-.12-21.22 59.27 28.68.33L325.32.43 354.7.37l-20.87 59.35ZM116.07 100.14l.1 182.44c12.17 4.66 18.13 15.97 15.94 28.21H.47c-2.21-12.33 3.38-23.96 15.73-27.82l-.07-178.58c0-11.35 6.51-20.66 18.69-20.78l10.04-.1.1 56.06 38.94-.04.15-55.48c15.21-3.01 32 1.92 32 16.08Z"/><path d="M77.88 102.76c.5 13.7 2.32 31.62-4.65 31.67l-16.36.11c-2.77.02-5.37-2.73-5.89-6.01l.03-55.31c0-2.72 2.73-5.2 4.64-5.2l16.78.02c2.97 0 5.4 2.8 5.41 6.45z"/></g>' ];

	$icons['dollar-bill'] = [ '<g transform="translate(0 200)"><path d="M0 0h484.82v263.66H0zm22.99 23.86v215.98H461.8V23.86z"/><path d="m195.21 225.6-158.08.09-.02-187.71h158.31c-35.46 18.93-57.4 53.93-57.68 93.06-.29 39.85 21.83 75.43 57.47 94.56M447.71 225.6l-157.95-.02c36.48-19.98 57.51-55.28 57.3-94.57-.2-39.07-22.29-74.2-57.63-92.99l158.25-.13.03 187.7Z"/><path d="M332.98 131.84c0 50.03-40.56 90.58-90.58 90.58s-90.58-40.56-90.58-90.58 40.56-90.58 90.58-90.58 90.58 40.56 90.58 90.58m-84.19 61.93c12.18-1.57 22.73-4.92 30.94-13.17 9.79-9.84 12.4-25.68 6.69-38.39-4.02-8.94-13.06-14.8-21.91-17.38l-15.85-4.62-.24-26.73c8.59.32 13.97 2.21 20.13 6.81l16.17-19.9c-10.62-7.93-21.47-10.02-35.08-10.48l-1.54-12.04-10.47-.12-.76 12c-10.64 2-20.13 5.08-27.88 12.37-12.13 11.41-14.54 32.27-3.16 44.94 8.06 8.98 20.11 11.04 31.41 14.7l.12 28.16c-9.51.53-18.3-3.08-23.96-9.97l-17.91 20.11c11.22 10.58 26.4 13.26 41.56 13.96l.43 11.97 10.88-.13.4-12.09Z"/><path d="M261.45 151.94c2.54 2.78 1.39 10.66-1.27 12.89s-6.18 3.76-11.6 5.42l-.07-25.45c5.46 1.77 9.3 3.15 12.94 7.13ZM237.41 94.4l-.05 22.66c-7.56-.03-12.38-5.12-12.27-12.43.09-6.02 6.1-10.61 12.32-10.23"/></g>' ];

	$icons['dollar-sign'] = [ '<g transform="translate(60 20)"><path d="M149.95 476.58h-34.52c-5.3.01-10.31-4.74-10.34-10.17l-.21-43.02c-31.39-3.37-59.13-14.35-80.26-36.22C7.61 369.55 1.19 345.95.02 321.68c-.32-6.74 3.43-11.69 10.29-11.69h50.85c6.68-.01 10.74 4.72 10.98 11.09.83 21.38 12.99 38.58 33.58 44.66 13.25 3.91 27.7 4.23 41.12.66 18.44-4.89 28.53-21.15 29.17-39.58 1.34-38.5-29.61-50.34-64.16-62.71-21.84-7.81-42.16-17.43-60.95-30.65-18.12-12.75-30.6-29.9-35.42-51.68-9.79-44.22 2.45-86.95 41.68-110.94 14.7-8.99 30.69-13.7 47.85-16.58l.02-44.1c0-5.46 5.16-10.15 10.37-10.15l34.53-.02c5.34.03 10.56 4.5 10.56 10.19l.02 45.5c49.27 7.65 84.77 46.01 86.49 95.95.21 6.2-1.12 13.23-9.3 13.24l-51.98.06c-6.72 0-10.11-5.66-10.61-11.69-1.36-16.33-8.55-31.87-23.55-39.41-15.12-7.59-35.18-7.16-49.64 1.69-20.19 12.37-25.81 56.74 1.81 75.27 33.8 22.67 66.93 23.35 107.71 53.71 31.93 23.78 41.21 60.33 35.33 99.23-6.74 44.6-43.1 70.63-86.25 78.46v44.21c0 5.53-5.31 10.17-10.57 10.17Z"/></g>' ];

	$icons['trailer'] = [ '<g transform="translate(0 300)"><path d="m29.1 91.99-.39 44.25c6.25 2.06 8.09 2.64 13.11 5.55-12.45 2.82-18.89 2.59-31.69.93 3.67-4.73 5.76-5.09 12.32-6.39l-.08-44.05L0 90.55l13.07-20.74c5.87-4.05 20.73-5.15 28.25-.78l-19.68 5.54c-1.94.55-3.64 3.83-4.17 7.73l141.28-4.14.19-78.16 308.8.03.22 79.27 8.12 6.04-1.04 23.88c-4.7 1.19-13.45 1.51-15.67-1.1s-2.45-9.25-2.48-16.07l-75.85-.18-1.04 13.24c-.13 1.72-3.72 4.75-5.42 5.22-2.12.59-5.6-4.51-5.42-6.92 2.5-33.38-23.13-59.77-54.56-60.5-32.57-.75-59.79 26.39-56.92 60.42.2 2.4-3.48 7.46-5.69 7.15s-5.48-4.57-5.6-6.92l-.6-11.58-216.71-.02Z"/><path d="M358.46 98.85c0 24.9-20.19 45.09-45.09 45.09s-45.09-20.19-45.09-45.09 20.19-45.09 45.09-45.09 45.09 20.19 45.09 45.09m-24.36.01c0-11.43-9.26-20.69-20.69-20.69s-20.69 9.26-20.69 20.69 9.26 20.69 20.69 20.69 20.69-9.26 20.69-20.69"/><circle cx="313.4" cy="98.75" r="9.75"/></g>' ];

	$icons['warning'] = [ '<g transform="translate(80 110)"><path d="m396.15 384.87-357.89.02c-13.52 0-24.59-5.18-31.63-15.49s-9.31-25.08-2.5-36.85l183.36-317.4C193.41 4.9 206.15.04 216.34 0c10.76-.04 23.82 4.52 29.97 15.15l183.36 317.4c6.6 11.42 4.81 25.64-2.06 36.18s-17.41 16.15-31.45 16.15Zm.51-28.62c3.02 0 5.99-1.35 6.99-2.9 1.18-1.82 1.73-5.62.41-7.91L224.14 33.78c-1.98-3.43-4.23-5.49-7.75-5.31-2.86.15-4.98 2.23-6.75 5.31L29.71 345.44c-1.3 2.26-.75 6.13.42 7.91 1.01 1.53 4 2.9 7 2.9z"/><path d="M226.61 252.4c-.53 5.51-5.13 8.76-9.25 9.07-3.22.24-9.51-3.1-9.96-7.72l-11.3-116.04c-.77-7.87.25-16.58 5.81-22.02 8.05-7.87 22.82-7.74 30.53.6 4.95 5.35 5.97 13.96 5.25 21.42L226.6 252.39Z"/><circle cx="216.47" cy="301.77" r="21.2"/></g>' ];

	$icons['food'] = [ '<g transform="translate(20 160)"><path d="M352.57 315.16c-75.04 10.86-150.19 10.63-224.61-.64-33.06-5.01-75.04-14.29-103.52-30.14-14.7-8.18-29.48-21.93-22.79-38.23 2.51-6.13 6.86-11.01 11.51-15.76 7.09-5.81 14.3-10.73 22.3-15.5C50.1 129.13 116.8 61.02 202.26 44.37 199.73 20.33 218.66.32 241.95 0c23.62-.32 42.96 20.04 40.54 44.36 85.5 16.57 152.02 84.97 166.8 170.67 7.13 3.95 13.5 8.34 19.95 13.39 4.23 3.87 8.11 7.99 11.23 12.7 6.63 9.99 5.08 21.9-3.31 30.36-5.77 5.82-12.32 10.59-19.79 14.43-29.72 15.29-70.47 24.29-104.8 29.26ZM266.54 41.67c.39-14.89-11.27-25.54-24.63-25.39-13.43.16-24.3 11.55-23.7 25.51 16.34-1.85 31.93-1.64 48.33-.13Zm-24.63 47.16c5.36-.06 8.41-3.83 8.38-8.17s-3.35-7.91-8.14-7.9c-12.94.03-25.51 1.5-38.2 4.06-4.92.99-7.72 4.84-6.95 9.8.58 3.71 4.73 7.04 9.27 6.14 11.65-2.33 23.15-3.78 35.65-3.92ZM88.84 218.9c8.6-45.1 34.44-84.53 73.26-108.39 4.26-2.62 6.06-7.16 3.6-11.44-1.98-3.45-7-5.26-11.01-2.87-43.49 25.95-72.36 70.79-81.81 120.32-.9 4.74 2.4 8.67 6.41 9.38 4.41.78 8.53-1.71 9.54-7.01Zm366.1 50.01c4.36-2.44 8.16-5.52 11.42-9.16 6.71-7.5-5.14-17.27-14.31-23.92l.26 20.93c-138.14 34.14-281.96 34.07-419.97 0l.3-20.92c-9.75 7.24-21.12 16.09-13.93 24.51 5.29 5.14 11.41 9.23 18.3 12.46 37.62 17.64 89.38 26.62 131.25 30.61 56.42 5.38 112.68 4.74 168.96-2.32 37.04-4.65 85.89-14.36 117.73-32.18Z"/></g>' ];

	$icons['store'] = [ '<g transform="translate(80 110)"><path d="M26 0h348.95v37.13H26zM107.34 51.27h83.01v36.19h-83.01zM210.2 87.46V51.28h82.96v36.18zM391.29 87.38l-78.3-.03V51.26l70.73-.02c3.76 9.35 9.66 17.58 16.65 25.99 1.55 1.86 1.25 5.07 0 6.91s-5.28 3.13-9.09 3.25ZM10.8 87.46C6.23 87.36 3.39 86.67.32 85c-.75-3.07-.15-5.82 1.6-8.67l15.37-24.99 69.68-.14.11 36.14-76.29.11ZM336.16 165.1l-125.5-.05c-2.45 0-6.25 1.52-7.78 2.68-1.66 1.26-2.46 5.17-2.87 8.18v127.74H12.6l.06-200.22h375.17l.07 200-41.77.27V175.84c0-5.29-3.13-10.74-9.96-10.74ZM155.28 274.09c5.24-.01 9.02-8.05 9.01-12.07l-.19-85.82c0-3.1-2.3-7.45-4.1-9.22-2.12-2.09-6.63-2.18-10.08-2.18l-84.01.15c-6.05.01-12.2 4.36-12.19 11.5l.16 86.53c.01 6.74 4.24 11.32 10.98 11.3l90.42-.21ZM346.1 325.57h41.8v25.74h-41.8z"/><path d="M221.35 351.3V186.06H325.5V351.3zM12.39 323.8h187.77v27.32H12.39zM75.16 186.01h67.45v68.09H75.16z"/></g>' ];

	$icons['items'] = [ '<g transform="translate(80 50)"><path d="m374.71 72.25 10.47 167.55-186.54 198.6c-5.2 5.54-12.66 7.29-18.61 1.7L4.9 275.5c-5.71-5.37-6.82-12.87-1.21-18.85L190.81 57.72l115.59-.17c-11.99 22.32-21.75 44.8-30.74 69.08-16.78 5.26-24.81 22.63-19.11 37.42 6.41 16.61 25.03 22.79 39.27 15.22 15.65-8.31 20.03-27.01 9.81-42.14 10.65-28.1 22.62-53.14 37.66-79.06l17.92-.65c8.57.72 12.92 5.43 13.51 14.83Zm-200.64 69.77-5.98 6.38 129.63 121.62 5.98-6.38zm-39.59 180.81 11.59-10.21c11.61 8.29 24.7 7.41 34.03-.28s11.08-19.07 6.15-30.83l-8.82-21.01c-.77-1.84.36-6.61 1.75-7.99 6.3-6.27 19.3 5.33 26.52 20.69l14.61-8.87-11.98-17.81 7.96-9.06-10.16-9.92-10.23 10.22c-10.7-7.1-22.32-7.97-31.96-.58-8.05 6.16-11.58 17.72-6.81 28.83l9.13 21.28c1.07 2.5-.1 7.85-1.77 9.78-6.62 7.62-23.52-6-29.42-24.57l-15.32 9.81c4.33 7.95 7.95 13.51 13.71 21.27l-8.96 9.54 10.01 9.72Z"/><path d="M388.77 19.92c-9.04-2.17-18.29-1.15-25.18 4.73-32.32 27.59-56.93 89.27-71.29 131.68-1.8 5.32-7.05 8.47-12.31 6.84-4.69-1.45-7.51-7.74-5.63-13.33C291.4 99.07 333.4-11.94 391.43 1.05c23.35 5.23 37.66 25.09 33.44 49.64-4.6 26.75-20.32 49.39-40.89 67.91l-1.57-25.7c12.98-13.98 21.85-29.66 23.84-47.92 1.33-12.26-4.96-22.05-17.47-25.05Z"/></g>' ];

	$icons['fuel'] = [ '<g transform="translate(110 50)"><path d="M280.28 413.16H.08c.04-9.57-.38-18.76.36-28.44.32-4.14 5.91-9.44 9.53-10.8 5.75-2.16 11.39-1.34 17.49-1.57l.27-358.53c0-5.68 6.81-11.29 11.25-13.03l77.81-.74L239.67 0c5.37 2.36 9.05 5.84 12.18 10.92l.81 360.79 11.64.97c8.39.7 15.72 6.85 15.79 15.77zm-66.83-369.5H66.87v83.63h146.58z"/><path d="M256.36 251.94c24.32.78 43.52 12.39 43.33 38.03l-.31 41.27c-.07 9.11 2.54 18.3 9.01 24.82 7.6 7.67 20.17 8.88 29.35 3.47 8.35-4.93 11.47-14.9 9.11-24.12-1.93-7.54-4.69-14.36-7.6-21.64l-21.53-53.87c-11.29-28.25-17.33-57.38-19.59-88.04-7.85 1.36-14.14-3.22-15.44-10.72-1.22-7.05-1.58-14.13-1.95-21.39l-.64-34.86 11.19-27.25-34.42-10.62c-.36-7.38-.49-14.31-.15-21.91l52.35 17.64c5.33 2.01 9.52 6.4 9.42 12.62l-1.1 66.35c-.22 13.27-.92 25.72.43 38.98 2.93 28.63 10.21 55.89 21.03 82.42l17.87 43.79c3.06 7.5 6.6 14.69 7.92 22.81 1.18 7.24 1.76 15.78.14 22.95-3.5 15.52-17.27 25.85-32.45 28.24-19.18 3.02-37-6.39-45.66-23.39-4.5-8.84-5.51-17.84-5.6-27.85l-.36-42.85c-.1-12.48-12.21-14.83-24.33-16.66zm41.34-90.26-3.57-45.11-9.12-.49c.79 14.54 1.53 27.21 3.36 40.96.23 1.71 1.96 4.15 3.14 4.93 1.47.97 4.19.9 6.19-.3Z"/></g>' ];

	$icons['wash'] = [ '<g transform="translate(110 100)"><path d="M326.48 351.3c.25 6.52-3.98 11.84-10.53 11.83l-42.23-.07c-5.01 0-9.18-4.39-9.38-9.09l-.38-8.77H64.54l-.25 8.35c-.14 4.83-4.29 9.5-9.52 9.51l-42.28.07c-5.32 0-10.1-4.29-10.15-9.59l-.28-26.35-1.94-35.9c-.49-9.06.56-17.69 2.56-26.45 3.33-14.57 11.48-27 24.46-35.15-9.16-5.27-20.17-11.41-20.35-21.61 3.24-8.29 14.7-8.6 23.94-8.38l6.62 12.3 15.1-46.29c2-6.14 5.17-11.68 8.92-16.71 5.34-7.16 13.01-10.79 21.89-10.83l25.18-.12 2.95-15.42c.66-3.44 4.02-5.35 7.16-5 2.82.31 5.93 3.34 5.33 6.75l-2.43 13.7 34.12-.03.59-5.9c.33-3.3 2.69-5.25 5.81-5.5 2.43-.19 5.84 1.12 6.43 4.38.37 2.03.2 4.54.07 6.96h41.03l-2.43-12.4c-.63-3.21 1.19-6.12 3.84-7.16s7.05-.4 8.07 2.98c1.65 5.45 2.49 11.12 3.12 16.56l35.31.16c15.81.07 26.55 14.83 30.23 29.41l10.84 42.91 5.95-10.75 9.69.22c3.67.08 7.29 1.35 10.37 3.25 3.73 2.29 4.78 6.81 2.56 10.74-1.99 3.53-5.05 7.01-8.65 9.18l-12.9 7.76c1.78 2.56 3.3 5.76 5.28 7.85 9.52 10.07 15.3 22.01 16.7 36.01 2.65 26.54-1.99 50.34-.98 76.57Zm-43.03-129.9-9.82-41.01c-1.27-5.82-3.3-11.11-6.52-15.97-3.83-5.55-9.15-8.83-16.1-9.77H86.48c-4.97.75-8.95 2.47-12.18 5.99-.65 2.74-2.24 4.8-4.86 5.98-2.8 5.22-4.73 10.46-6.43 16.17l-11.5 38.63h231.93ZM95.79 298.37c2.67-5.88-3.8-18.67-14.54-20.05l-39.2-5.04c-2.18-.28-5.52.61-6.82 2.18-1.43 1.73-1.11 4.98-.36 6.88l4 10.12c2.5 6.32 8.13 9.27 14.73 9.33l19.23.17c8.86.08 20.63 1.57 22.97-3.58Zm178.86 3.42c6.2-.05 12.03-2.27 14.32-8.02l5.14-12.89c.62-1.55-.04-4.91-1.16-5.84-1.02-.85-3.62-2.05-5.26-1.84l-39.95 5c-12.25 1.53-18.22 16.03-14.51 21 .98 1.31 3.91 2.88 6.04 2.87l35.39-.26ZM229.92 68.62H97.94c-2.02 0-3.3-2.08-3.3-3.71V53.83c.08-1.84 1.59-3.43 3.55-3.44l22.12-.1c2.55-21.6 16.03-37.68 36.71-42.36L157-.01h14.51v7.37c22.9 2.93 36.95 20.17 41.87 42.89l17.61.14c1.61.01 3.01 1.86 3 3.35l-.02 11.1c0 2.3-1.57 3.76-4.03 3.76ZM248.67 92.05c1.6 3.28-.64 6.61-3.08 7.99-2.69 1.52-7.06.55-8.5-2.49l-6.19-13.11c-1.37-2.9 1.01-6.34 3.3-7.46 2.67-1.3 6.73-.77 8.25 2.34z"/><path d="M84.44 133.89c-1.3 3.38-5.52 4.3-8.35 3.13-2.58-1.06-4.68-4.5-3.49-7.65l4.76-12.55c1.33-3.52 5.17-4.84 8.3-3.59s4.85 4.84 3.52 8.31l-4.73 12.34ZM98.08 98.07c-1.33 3.32-5.31 4.13-8.04 3.05-2.41-.96-4.89-4.33-3.71-7.46l4.92-13.05c1.21-3.2 5.38-4.32 8.19-3.08 3.04 1.34 4.88 4.93 3.5 8.38l-4.87 12.16ZM214.5 96.67c.81 4.2-1.67 7.65-5.27 8.04-3.97.43-6.68-1.91-7.43-5.98l-2.1-11.45c-.69-3.77 1.61-6.84 5.17-7.45 3.27-.56 6.66 1.5 7.39 5.24zM170.15 107.28c-.21 4.09-3.91 6.53-7.01 6.12-3.73-.49-5.97-3.7-5.75-7.53.26-4.46.44-8.93 1.06-13.16.49-3.31 4.4-4.98 6.88-4.6 2.8.43 5.63 3.01 5.46 6.4l-.65 12.78ZM129.1 98.91c-.77 4.07-3.57 6.17-7.25 5.76-3.13-.35-6.13-3.4-5.45-7.17l2.05-11.4c.74-4.1 3.4-6.57 7.36-6.05 3.66.48 6.15 3.84 5.39 7.86l-2.08 11ZM264.65 124.18c1.9 3.69 1.5 7-1.64 9.4-2.5 1.91-7.24 1.65-8.89-1.79l-6.01-12.48c-1.53-3.17.59-6.55 3.25-7.77 2.45-1.13 6.44-.7 7.95 2.25l5.35 10.39Z"/></g>' ];

	$icons['parking'] = [ '<g transform="translate(80 180)"><path d="M327.46 202.97c-1.4-14-7.18-25.94-16.7-36.01-1.98-2.09-3.5-5.29-5.28-7.85l12.9-7.76c3.6-2.17 6.65-5.64 8.65-9.18 2.22-3.93 1.17-8.45-2.56-10.74-3.08-1.89-6.7-3.16-10.37-3.25l-9.69-.22-5.95 10.75-10.84-42.91c-3.68-14.58-14.42-29.33-30.23-29.41l-174.14.03c-8.88.04-16.55 3.67-21.89 10.83-3.75 5.03-6.92 10.57-8.92 16.71l-15.1 46.29-6.62-12.3c-9.24-.22-20.7.08-23.94 8.38.18 10.2 11.2 16.34 20.35 21.61C14.15 166.09 6 178.52 2.67 193.09c-2 8.76-3.05 17.39-2.56 26.45l1.95 35.89.28 26.35c.06 5.3 4.83 9.6 10.15 9.59l42.28-.07c5.23 0 9.37-4.68 9.52-9.51l.25-8.35h199.42l.38 8.77c.2 4.7 4.37 9.08 9.38 9.09l42.23.07c6.55.01 10.78-5.3 10.53-11.83-1.01-26.23 3.64-50.03.98-76.57M63.02 111.01c1.7-5.71 3.62-10.95 6.43-16.17 2.61-1.18 4.21-3.24 4.86-5.98 3.23-3.51 7.21-5.24 12.18-5.99h164.52c6.95.94 12.27 4.22 16.1 9.77 3.22 4.86 5.26 10.16 6.52 15.97l9.82 41.01H51.52L63.02 111Zm32.77 115.6c-2.34 5.15-14.11 3.66-22.97 3.58l-19.23-.17c-6.6-.06-12.23-3.01-14.73-9.33l-4-10.12c-.75-1.9-1.06-5.15.36-6.88 1.3-1.57 4.64-2.46 6.82-2.18l39.2 5.04c10.74 1.38 17.21 14.18 14.54 20.05Zm198.33-17.5L288.98 222c-2.29 5.75-8.12 7.98-14.32 8.02l-35.39.26c-2.13.02-5.06-1.55-6.04-2.87-3.71-4.96 2.26-19.47 14.51-21l39.95-5c1.65-.21 4.24.99 5.26 1.84 1.12.93 1.78 4.29 1.16 5.84Z"/><path d="m365.3 104.35-.02 153.96c0 3.6-3.99 5.93-6.6 5.87-3.44-.08-6.76-2.75-6.76-6.85V104.3l-24.78.11c-10.29.04-19.01-5.73-20.62-16.27l.16-71.42C306.7 6.78 315.91 0 325.07 0l68.14.07c8.93 0 17.42 7.43 17.44 16.61l.16 71.47c-1.67 11.05-10.99 16.3-21.66 16.27l-23.85-.06Zm-.29-42.79c4.53-.15 10.48-2.67 13.29-6.03 6.69-7.99 6.84-20.41.31-28.64-3.09-3.9-9.66-6.19-14.56-6.25l-26.1-.36c-1.63-.02-3.87 2.3-3.86 4.05l.1 58.64c4.88 1.6 9.09 1.54 13.73.09l.39-20.96z"/><path d="M366.27 47.87c-5.93 2.67-11.2 2.16-17.98 1.93l-.09-17.34c10.7-.68 19.8-1.46 21.05 6.71.34 2.25-.4 7.53-2.98 8.69ZM351.98 200.23v85.55c0 4.1 3.33 6.77 6.77 6.85 2.6.06 6.6-2.27 6.6-5.87v-86.54h-13.37Z"/></g>' ];

	$icons['car-repairs'] = [ '<g transform="translate(60 200)"><path d="M341.98 353.66c5.05-7.19 9.78-13.83 12.2-22.08 2.92-9.95 1.98-20.44-4.29-28.64-7.77-10.15-20.78-13.43-32.36-7.97-12.98 6.11-20.08 19-25.22 32.61-15.04-22.76-12.66-48.24 4.69-68.27l8-7.84 18.58-14.8c6.34-5.05 10.92-11.76 13.02-19.86l23.62-90.95c5-19.24-12.14-42.1-15.49-64.86-4.74-32.21 24.08-58.76 55.26-60.98-9.78 12.3-16.04 24.41-13.38 39.09 1.56 8.63 7.24 15.7 13.82 19.09 8.83 4.54 18.43 3.84 26.21-.73l7.28-5.49c7.35-7.2 11.6-16.02 15.41-26.07 12.63 19.49 13.47 40.9 1.19 60.42-6.53 10.37-15.79 18.28-26.1 24.82-10.84 6.88-17.85 15.65-21.04 28.32l-21.79 86.49c-2.16 8.58-2.11 16.41.93 24.75l9.59 26.3c6.86 18.8 7.35 35.43-4.77 51.97-10.37 14.16-26.78 23.06-45.37 24.7Z"/><path d="M100.13 209.71c-22.67 9.84-33.45 30.64-35.37 54.76-.91 11.46.45 22.61 2.21 34.26l-47.04-.12c-6.76-.02-12.29-3.62-15.2-9.56-2.49-5.07-4.16-10.9-4.41-16.82-.47-11.19-.3-21.99-.15-33.35.06-4.08 2.09-8.66 4.29-11.87 3.28-4.78 8.65-6.51 14.39-7.19-1.8-22.92 9.04-40.23 30.42-48.32 8.12-3.07 16.22-3.88 24.91-5.48 37.69-6.95 75.2-11.49 113.47-12.14l6.62-4.85-19.57-19.18-21.1-20.48-22.75-22.01-20.39-19.92c-15.04-14.7-29.44-9.15-40.23-11.03-8.36-1.46-13.75-9.23-15.71-16.83-.91-3.53-2.66-7-2.01-10.51.93-5.04 5.22-8.53 9.76-10.43 5.85-2.45 12.06-2.65 18.44-3.08 6.39-.43 12.81.38 18.93 2.11 9.5 2.69 16.18 8.84 22.77 15.88l93.19 99.58c28.78-19.62 58.19-36.72 89.51-51.2 7.66-3.55 15.59-5.74 23.67-7.04l1.82 13.69c-7.81 1.21-15.34 3.37-22.66 6.93-15.82 7.7-30.79 16.01-45.59 25.55l-23.77 15.31-9.73 6.82.04 23.16h109.76l-15.29 58.45-10.41 8.71c-22.69 15.08-37.59 37.25-43.68 64.28h-72.41c2.45-11.66 3.8-22.87 2.71-34.46-1.25-12.14-4.54-23.38-11.38-33.46-19.87-27.91-57.78-33.28-88.06-20.13Z"/><path d="M185.51 272.84c0 29.29-23.75 53.04-53.04 53.04s-53.04-23.75-53.04-53.04 23.75-53.04 53.04-53.04 53.04 23.75 53.04 53.04m-59.13-6.18-.3-19.2c-9.98 2.82-16.5 10.1-18.74 19.16zm31.38-.3c-2.81-10.15-9.97-16.4-19.06-18.95l-.03 19.27zm-31.49 12.4-19.14.06c2.41 9.5 9.39 17.04 19.1 19.14l.04-19.19Zm31.45.06-19.1-.08.2 19.28c10.08-2.59 16.61-9.85 18.91-19.19Z"/></g>' ];

	$icons['paper-clip'] = [ '<g transform="translate(0 0)"><path d="m35.34 241.32 187.8-188c4.23-4.23 3.03-11.41-.34-14.44s-9.93-3.9-13.95.12L21.7 226.2c-5.98 5.98-9.43 13.13-13.18 20.16-13.02 24.45-10.87 59.42 4.68 82.73 31.74 47.57 95.29 49.42 127.07 17.69l240.21-239.9c9.26-9.25 12.31-23.71 13.48-35.18 4.09-39.75-28.5-73.92-69.02-71.59-12.89.74-28.73 4.92-38.9 15.1L91.92 209.39c-18.02 18.03-14.07 48.63 2.57 64.77 18.04 17.48 47.33 18.53 65.42.45L303.3 131.33c4.08-4.08 2.02-10.54-1.68-13.32-3.13-2.35-9.51-3.46-13.36.39l-143.9 143.65c-10.06 10.05-34.09 7.32-41.83-10.24-4.07-9.23-3.62-21.08 4-28.68L299.56 30.51c16.78-16.74 45.87-12.77 61.03 2.32 17.55 16.87 18.61 42.55 4.2 62.1L126.72 332.29c-20.46 20.4-54.78 20.22-77.35 5.54-23.98-15.6-35.31-44.98-27.07-72.43 2.65-8.82 5.91-16.92 13.04-24.06Z"/><path d="M35.34 241.32c-7.14 7.14-10.4 15.24-13.04 24.06-8.24 27.45 3.09 56.83 27.07 72.43 22.58 14.69 56.89 14.86 77.35-5.54L364.79 94.91c14.41-19.55 13.35-45.23-4.2-62.1-15.16-15.09-44.26-19.06-61.03-2.32L106.53 223.12c-7.62 7.61-8.07 19.45-4 28.68 7.73 17.56 31.76 20.29 41.83 10.24l143.9-143.65c3.86-3.85 10.23-2.74 13.36-.39 3.7 2.78 5.76 9.24 1.68 13.32L159.91 274.6c-18.09 18.08-47.38 17.03-65.42-.45-16.65-16.13-20.59-46.74-2.57-64.77L286.04 15.21C296.21 5.04 312.05.85 324.94.11c40.52-2.33 73.11 31.84 69.03 71.58-1.18 11.47-4.23 25.94-13.48 35.18l-240.21 239.9c-31.78 31.74-95.32 29.89-127.07-17.69-15.55-23.3-17.7-58.28-4.68-82.73 3.74-7.03 7.19-14.18 13.18-20.16L208.85 39.01c4.02-4.02 10.67-3.06 13.95-.12s4.57 10.2.34 14.44z"/></g>' ];

	// Contact icons used by the Company Directory (and available app-wide), kept in sync with the
	// framework set in functions-icons.php. Only added if not already provided, so a site override wins.
	if ( empty( $icons['email'] ) ) {
		$icons['email'] = [ '<path d="M22 399V190c8 8 17 16 27 23l32 22a2548 2548 0 0 1 135 92c13 9 27 13 41 13h1c14 0 28-4 41-13a513 513 0 0 0 69-47 4030 4030 0 0 0 66-45l33-22 26-23v209c0 11-4 21-13 29s-18 12-29 12H63c-11 0-21-4-29-12s-12-18-12-29zm15-244c-10-13-15-25-15-38s3-23 10-33 18-14 31-14h388c11 0 21 4 29 12s13 19 13 33-5 26-14 38c-9 13-19 23-30 31l-32 22-23 16-38 26-30 21-33 23-35 14h-1c-11 0-22-5-35-14l-34-23a4004 4004 0 0 1-60-42l-31-21-30-21-30-30z"/>' ];
	}
	if ( empty( $icons['phone'] ) ) {
		$icons['phone'] = [ '<path d="M375 503c-26 1-50-8-73-18-68-32-126-78-175-134-44-50-81-104-110-164-13-27-14-54-7-82 9-34 26-63 48-90 6-7 14-7 23-5 8 2 15 6 21 12l72 73c7 6 12 14 15 23 3 8 2 14-4 20l-34 36a39 39 0 0 0-8 48c21 42 51 77 86 108a356 356 0 0 0 89 61c6 3 12 2 18-3 12-9 22-20 31-33l9-14c6-10 11-13 23-11 8 2 14 5 20 10l74 74 9 10c6 8 6 17 0 25a83 83 0 0 1-40 34c-24 10-49 16-75 20h-12z"/>' ];
	}
	if ( empty( $icons['phone-cell'] ) ) {
		$icons['phone-cell'] = [ '<path d="M398 258v220c0 22-7 29-29 29H142c-22 0-29-7-29-29V37c0-22 7-29 29-29h229c20 0 27 7 27 27v223zM137 429h237V85H137v344zm120 16c-14 0-25 10-25 23-1 13 9 24 23 25 13 0 24-10 25-23 0-13-10-24-23-25zm0-403h27c2 0 4-3 6-4-2-2-4-6-6-6h-56c-2 0-5 3-7 5 2 2 5 5 7 5h29z"/><path d="M160 208c0-9 1-17 5-25s10-14 19-17l13-5c5-1 8 0 10 5l18 46c2 4 1 8-2 11l-12 12c-5 5-5 8-2 13 14 24 32 42 56 56 5 3 8 2 12-2l13-12c3-4 7-4 11-3l46 19c4 2 6 4 5 9l-4 11c-5 16-17 24-33 26-17 3-34-1-49-8a185 185 0 0 1-105-124l-1-12z"/>' ];
	}

	return $icons;
}


