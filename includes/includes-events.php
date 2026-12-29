<?php
/* Battle Plan Web Design Event Calendar

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Setup
# Setup Custom Events + Fields
# Shortcodes
--------------------------------------------------------------*/

// Custom ACF field types: non-consecutive date ranges + the recurrence builder.
require_once get_template_directory() . '/includes/includes-acf-field-date-blocks.php';
require_once get_template_directory() . '/includes/includes-acf-field-event-recurrence.php';

// Load the recurrence editor JS on the events edit screen (specific-vs-recurring
// toggle + the recurrence field's show/hide + layout). Uses admin_enqueue_scripts
// rather than the field type's input_admin_enqueue_scripts, which wasn't firing here.
add_action( 'admin_enqueue_scripts', 'bp_event_recurrence_admin_assets' );
function bp_event_recurrence_admin_assets( $hook ) {
	if ( $hook !== 'post.php' && $hook !== 'post-new.php' ) return;
	$screen = get_current_screen();
	if ( ! $screen || $screen->post_type !== 'events' ) return;
	wp_enqueue_script(
		'bp-event-recurrence',
		get_template_directory_uri() . '/js/script-acf-event-recurrence.min.js',
		array(),
		defined('_BP_VERSION') ? _BP_VERSION : false,
		true
	);
}

// Return an event's date blocks: [ ['s_date','e_date','s_time','e_time'], ... ].
// Falls back to the legacy single start/end range for events created before the
// date_blocks field existed, so old and new events both render with no migration.
function bp_event_date_blocks( $post_id ) {
	$blocks = get_field( 'event_dates', $post_id );
	// Without ACF's field-reference meta (_event_dates), get_field() can't tell this is a date_blocks
	// field and hands back the raw JSON string — decode it rather than fall through to the legacy span.
	if ( is_string($blocks) && $blocks !== '' ) {
		$decoded = json_decode( $blocks, true );
		if ( is_array($decoded) ) $blocks = $decoded;
	}
	if ( ! empty($blocks) && is_array($blocks) ) return $blocks;

	$s = get_post_meta( $post_id, 'start_date', true ); // legacy ACF date_picker (Ymd)
	if ( ! $s ) return array();
	$e = get_post_meta( $post_id, 'end_date', true );
	return array( array(
		's_date' => $s,
		'e_date' => $e ?: $s,
		's_time' => get_post_meta( $post_id, 'start_time', true ),
		'e_time' => get_post_meta( $post_id, 'end_time', true ),
	) );
}

// Date blocks for DISPLAY: back-to-back days with the same times become one range, so a four-day
// retreat booked as four dates reads "May 13-16", not four lines. Only a block starting the day after
// the last one ends is joined; a gap or a different time stays its own line.
function bp_event_merge_days( array $blocks ) {
	$rows = array();
	foreach ( $blocks as $b ) {
		$s = strtotime( (string) ( $b['s_date'] ?? '' ) );
		if ( ! $s ) continue;
		$e = ! empty( $b['e_date'] ) ? strtotime( (string) $b['e_date'] ) : $s;
		$b['s_date'] = date( 'Y-m-d', $s );
		$b['e_date'] = date( 'Y-m-d', max( $s, $e ?: $s ) );
		$rows[] = $b;
	}
	usort( $rows, function( $a, $b ) { return strcmp( $a['s_date'].( $a['s_time'] ?? '' ), $b['s_date'].( $b['s_time'] ?? '' ) ); } );

	$out = array();
	foreach ( $rows as $b ) {
		$i = count( $out ) - 1;
		if ( $i >= 0
			&& $b['s_date'] === date( 'Y-m-d', strtotime( $out[$i]['e_date'].' +1 day' ) )
			&& ( $b['s_time'] ?? '' ) === ( $out[$i]['s_time'] ?? '' )
			&& ( $b['e_time'] ?? '' ) === ( $out[$i]['e_time'] ?? '' ) ) {
			$out[$i]['e_date'] = $b['e_date'];
		} else {
			$out[] = $b;
		}
	}
	return $out;
}

// The event's next date as a timestamp (midnight): the first date block that hasn't ended —
// today while one is under way. 0 when it has no dates. Sorts the list and dates its badge.
function bp_event_next_date( $post_id ) {
	$today = strtotime( 'today' );
	$first = 0;
	foreach ( bp_event_date_blocks( $post_id ) as $block ) {
		$s = strtotime( $block['s_date'] ?? '' );
		if ( ! $s ) continue;
		$e = ! empty( $block['e_date'] ) ? strtotime( $block['e_date'] ) : $s;
		if ( $e >= $today && ( ! $first || $s < $first ) ) $first = $s;
	}
	if ( $first ) return max( $first, $today );
	foreach ( bp_event_date_blocks( $post_id ) as $block ) {
		$s = strtotime( $block['s_date'] ?? '' );
		if ( $s && ( ! $first || $s < $first ) ) $first = $s;
	}
	return $first;
}

// Seed the date_blocks field from the legacy single start/end fields when an event
// created before this feature is opened or read. Makes old events show their existing
// date in the new field (and persist to the new format on next save) with no migration
// step. Lives here (not in the generic field type) so the field type stays uncoupled.
add_filter( 'acf/load_value/name=event_dates', 'bp_event_dates_legacy_seed', 10, 3 );
function bp_event_dates_legacy_seed( $value, $post_id, $field ) {
	if ( ! empty($value) ) return $value;

	$s = get_post_meta( $post_id, 'start_date', true );
	if ( ! $s ) return $value;
	$st = strtotime( $s );
	if ( ! $st ) return $value;

	$e  = get_post_meta( $post_id, 'end_date', true );
	$et = strtotime( (string) $e );
	$sTime = get_post_meta( $post_id, 'start_time', true );
	$eTime = get_post_meta( $post_id, 'end_time', true );

	return wp_json_encode( array( array(
		's_date' => date( 'Y-m-d', $st ),
		'e_date' => $et ? date( 'Y-m-d', $et ) : date( 'Y-m-d', $st ),
		's_time' => $sTime ? date( 'H:i', strtotime($sTime) ) : '',
		'e_time' => $eTime ? date( 'H:i', strtotime($eTime) ) : '',
	) ) );
}

// Keep the legacy start_date/end_date/start_time/end_time meta in sync from the
// date blocks (earliest start, latest end) so admin columns, sorting, the archive
// ordering, and [event_teasers] all keep working unchanged. Stored in ACF's legacy
// formats (Ymd / H:i:s) for byte-compatibility with existing events.
add_action( 'acf/save_post', 'bp_event_sync_span', 20 );
function bp_event_sync_span( $post_id ) {
	if ( get_post_type( $post_id ) !== 'events' ) return;

	$raw    = get_post_meta( $post_id, 'event_dates', true );
	$blocks = $raw ? json_decode( $raw, true ) : array();
	if ( empty($blocks) || ! is_array($blocks) ) return;

	$minStart = null; $maxEnd = null; $startTime = ''; $endTime = '';
	foreach ( $blocks as $b ) {
		$s = strtotime( $b['s_date'] ?? '' );
		if ( ! $s ) continue;
		$e = ! empty($b['e_date']) ? strtotime( $b['e_date'] ) : $s;
		if ( $minStart === null || $s < $minStart ) {
			$minStart  = $s;
			$startTime = ! empty($b['s_time']) ? date('H:i:s', strtotime($b['s_time'])) : '';
			$endTime   = ! empty($b['e_time']) ? date('H:i:s', strtotime($b['e_time'])) : '';
		}
		if ( $maxEnd === null || $e > $maxEnd ) $maxEnd = $e;
	}
	if ( $minStart === null ) return;

	update_post_meta( $post_id, 'start_date', date('Ymd', $minStart) );
	update_post_meta( $post_id, 'end_date',   date('Ymd', $maxEnd) );
	update_post_meta( $post_id, 'start_time', $startTime );
	update_post_meta( $post_id, 'end_time',   $endTime );
}


/*--------------------------------------------------------------
# Recurrence (a rule that GENERATES date blocks; rendering is unchanged)
--------------------------------------------------------------*/

// Assemble the recurrence rule from the event's ACF fields, or null if the event
// isn't set to recurring (then its manual date_blocks are used as-is).
function bp_event_recurrence_rule( $post_id ) {
	if ( get_field('date_type', $post_id) !== 'recurring' ) return null;

	$r = get_field('event_recurrence', $post_id);
	if ( ! is_array($r) || empty($r['start']) ) return null;

	return array(
		'freq'      => $r['freq'] ?? 'weekly',
		'interval'  => max( 1, (int) ( $r['interval'] ?? 1 ) ),
		'weekdays'  => array_map( 'strtolower', (array) ( $r['weekdays'] ?? array() ) ),
		'monthmode' => $r['monthmode'] ?? 'weekday',
		'nth'       => $r['nth'] ?? 'first',
		'weekday'   => $r['weekday'] ?? 'sunday',
		'monthday'  => (int) ( $r['monthday'] ?? 1 ),
		'month'     => (int) ( $r['month'] ?? 1 ),
		'start'     => $r['start'],
		'until'     => $r['until'] ?? '',
		's_time'    => $r['s_time'] ?? '',
		'e_time'    => $r['e_time'] ?? '',
	);
}

// Compute the single occurrence date (timestamp) in a given year+month for a
// monthly/yearly rule — Nth/last weekday, or a fixed day-of-month. 0 if none.
function bp_event_month_occurrence( $rule, $year, $month ) {
	if ( $rule['monthmode'] === 'monthday' ) {
		$day = min( max( 1, (int) $rule['monthday'] ), (int) date('t', mktime(0,0,0,$month,1,$year)) );
		return mktime( 0,0,0, $month, $day, $year );
	}
	// weekday mode — strtotime understands "third saturday of May 2026" / "last ...".
	$monthName = date( 'F', mktime(0,0,0,$month,1,$year) );
	$ts = strtotime( $rule['nth'].' '.$rule['weekday'].' of '.$monthName.' '.$year );
	if ( ! $ts ) return 0;
	if ( (int) date('n', $ts) !== (int) $month ) return 0; // e.g. a 5th weekday that overflowed
	return $ts;
}

// Expand a rule into single-day date blocks within [windowStart, end]. windowStart
// trims past clutter; end is the rule's "until" date or the rolling horizon.
function bp_event_generate_recurrence( $rule, $windowStartTs, $horizonTs ) {
	$startTs = strtotime( $rule['start'] );
	if ( ! $startTs ) return array();

	$endTs = $rule['until'] ? strtotime( $rule['until'] ) : $horizonTs;
	if ( ! $endTs ) $endTs = $horizonTs;
	$endTs = min( $endTs, strtotime('+10 years', $startTs) ); // safety ceiling

	$startMid = strtotime( date('Y-m-d', $startTs) );
	$from     = max( $startMid, strtotime( date('Y-m-d', $windowStartTs) ) );
	$interval = max( 1, (int) $rule['interval'] );
	$cap      = 800;
	$dates    = array();

	if ( $rule['freq'] === 'weekly' ) {
		if ( ! $rule['weekdays'] ) return array();
		// Week phase measured from the Sunday of the anchor week, so "every N weeks" holds.
		$anchorWeek = $startMid - ( (int) date('w', $startMid) ) * 86400;
		for ( $d = $from; $d <= $endTs && count($dates) < $cap; $d = strtotime('+1 day', $d) ) {
			if ( $d < $startMid ) continue;
			if ( ! in_array( strtolower( date('l', $d) ), $rule['weekdays'], true ) ) continue;
			$weekIndex = (int) floor( ( $d - $anchorWeek ) / ( 7 * 86400 ) );
			if ( $weekIndex % $interval !== 0 ) continue;
			$dates[] = $d;
		}
	} else { // monthly | yearly
		$step   = ( $rule['freq'] === 'yearly' ) ? '+'.$interval.' years' : '+'.$interval.' months';
		$cursor = strtotime( date('Y-m-01', $startMid) );
		while ( $cursor <= $endTs && count($dates) < $cap ) {
			$year  = (int) date('Y', $cursor);
			$month = ( $rule['freq'] === 'yearly' ) ? (int) $rule['month'] : (int) date('n', $cursor);
			$occ   = bp_event_month_occurrence( $rule, $year, $month );
			if ( $occ && $occ >= $from && $occ >= $startMid && $occ <= $endTs ) $dates[] = $occ;
			$cursor = strtotime( $step, $cursor );
		}
	}

	sort( $dates );
	$dates = array_unique( $dates );

	$blocks = array();
	foreach ( $dates as $ts ) {
		$blocks[] = array(
			's_date' => date('Y-m-d', $ts),
			'e_date' => date('Y-m-d', $ts),
			's_time' => $rule['s_time'],
			'e_time' => $rule['e_time'],
		);
	}
	return $blocks;
}

// Regenerate a recurring event's date blocks (current month → rolling horizon, or
// the rule's "until"). No-op for non-recurring events, so their manual blocks survive.
function bp_event_regenerate( $post_id ) {
	$rule = bp_event_recurrence_rule( $post_id );
	if ( ! $rule ) return false;

	$blocks = bp_event_generate_recurrence( $rule, strtotime( date('Y-m-01') ), strtotime('+24 months') );
	update_post_meta( $post_id, 'event_dates', wp_json_encode( $blocks ) );
	return true;
}

// On save: generate blocks from the rule BEFORE bp_event_sync_span (pri 20) derives
// the span. Runs after ACF has stored the recurrence fields (pri 10).
add_action( 'acf/save_post', 'bp_event_apply_recurrence', 15 );
function bp_event_apply_recurrence( $post_id ) {
	if ( get_post_type( $post_id ) !== 'events' ) return;
	bp_event_regenerate( $post_id );
}

// Nightly top-up: roll the horizon forward and prune past occurrences for every
// published recurring event. Called from the housekeeping cron.
function bp_event_topup_recurrences() {
	$q = bp_WP_Query('events', [
		'posts_per_page' => -1,
		'post_status'    => 'publish',
		'fields'         => 'ids',
		'meta_query'     => [ [ 'key' => 'date_type', 'value' => 'recurring' ] ],
	]);
	foreach ( (array) $q->posts as $p ) {
		$pid = is_object( $p ) ? $p->ID : (int) $p;
		if ( bp_event_regenerate( $pid ) ) bp_event_sync_span( $pid );
	}
	wp_reset_postdata();
}



/*--------------------------------------------------------------
# Setup
--------------------------------------------------------------*/
// Set up javascript param with all events + expire old events
add_action( 'wp_head', 'battleplan_createEventLog', 0 );
function battleplan_createEventLog() {
	$eventData = array();
	$query = bp_WP_Query('events', [
		'posts_per_page' => -1
	]);

	if ($query->have_posts()) :
		while ($query->have_posts()) :
			$query->the_post();

			$tag = '';
			$eventTags = wp_get_post_terms(get_the_ID(), 'event-tags', array('field' => 'slug'));
			$eventSlugs = wp_list_pluck($eventTags, 'slug');
			foreach ($eventSlugs as $eventSlug ) :
				$tag .= ' event-'.$eventSlug;
			endforeach;

			// $suffix tags a period event's first/last day ("Begins" / "Ends") after the title.
			$buildHtml = function( $suffix = '' ) use ( $tag ) {
				$label = $suffix ? ' <span class="event-period-label">'.$suffix.'</span>' : '';
				return '<div class="event'.$tag.'"><a href="'. get_permalink().'">'.get_the_post_thumbnail(get_the_ID(), "thumbnail", array( 'class' => 'calendar-event-icon' )).'<span class="event-title">'.get_the_title().$label.'</span></a></div>';
			};
			$eventHtml = $buildHtml();

			// "Ending on" events (sign-up windows etc.) aren't happening every day of their range —
			// they go on the calendar only on the first day ("Begins") and the last day ("Ends").
			$isPeriod = get_post_meta( get_the_ID(), 'date_type', true ) === 'period';

			// Expand each (possibly non-consecutive) date block into its own run of days.
			$overallEnd = 0;
			foreach ( bp_event_date_blocks(get_the_ID()) as $block ) :
				$eventStart = strtotime($block['s_date'] ?? '');
				if ( ! $eventStart ) continue;
				$eventEnd = ! empty($block['e_date']) ? strtotime($block['e_date']) : $eventStart;
				$overallEnd = max($overallEnd, $eventEnd);
				$days = round(($eventEnd - $eventStart) / 86400) + 1;

				if ( $isPeriod && $days > 1 ) :
					$eventData[] = array('date' => date('j, n, Y', $eventStart), 'event' => apply_filters( 'bp_event_log_block_html', $buildHtml('Begins'), get_the_ID(), $block ));
					$eventData[] = array('date' => date('j, n, Y', $eventEnd),   'event' => $buildHtml('Ends'));
					continue;
				endif;

				// The block's first day can carry extra markup — a bookable event's Book button
				// (includes-site-pulse-booking-public.php) — so it shows once per block, not per day.
				$firstHtml = apply_filters( 'bp_event_log_block_html', $eventHtml, get_the_ID(), $block );

				for ($i=0; $i<$days; $i++) :
					$eventDate = date('j, n, Y', strtotime("+$i days", $eventStart));
					$eventData[] = array('date' => $eventDate, 'event' => $i === 0 ? $firstHtml : $eventHtml);
				endfor;
			endforeach;

			// Once an event's last day has fully passed, tag it expired and set it to
			// draft — gone from the live calendar/archive, still in the admin. Compared
			// against the start of today so an event still shows through its final day.
			if ( $overallEnd && $overallEnd < strtotime('today') ) {
				wp_set_object_terms(get_the_ID(), 'expired', 'event-tags', false);
				wp_update_post(array( 'ID' => get_the_ID(), 'post_status' => 'draft' ));
			}

	  	endwhile;
	endif;

	wp_reset_postdata();

	// Other calendar sources (booking sessions) add their entries here.
	$eventData = apply_filters( 'bp_event_log', $eventData );

	// json_encode the bool: echoing a raw false printed "var abbr_days = ;" — a syntax error that
	// took eventLog (same <script>) down with it.
	$abbr_days = ! empty( get_option('event_calendar')['abbr_days'] );

	?><script nonce="<?php echo _BP_NONCE; ?>">var eventLog = <?php echo wp_json_encode($eventData); ?>; var abbr_days = <?php echo wp_json_encode($abbr_days); ?>;</script><?php
}


/*--------------------------------------------------------------
# Setup Custom Events + Fields
--------------------------------------------------------------*/
/** What the site calls its events, from the post type's labels ("Events" / "Event" by default). A site
 *  renames them with register_post_type_args (e.g. Retreats), and the public headlines follow. */
function bp_events_label( bool $many = true ): string {
	$obj = get_post_type_object( 'events' );
	if ( ! $obj ) return $many ? 'Events' : 'Event';
	return (string) ( $many ? $obj->labels->name : $obj->labels->singular_name );
}

add_action( 'init', 'battleplan_registerEventPostType', 0 );
function battleplan_registerEventPostType() {
	register_post_type( 'events', array (
		'label'=>				__( 'events', 'battleplan' ),
		'labels'=>array(
			'name'=>			_x( 'Events', 'Post Type General Name', 'battleplan' ),
			'singular_name'=>	_x( 'Event', 'Post Type Singular Name', 'battleplan' ),
		),
		'public'=>			true,
		'publicly_queryable'=>	true,
		'exclude_from_search'=>	false,
		'show_in_nav_menus'=>	true,
		'supports'=>			array( 'title', 'editor', 'comments', 'author', 'excerpt', 'page-attributes', 'thumbnail', 'custom-fields', 'post-formats' ),
		'hierarchical'=>		false,
		'menu_position'=>		20,
		'menu_icon'=>			'dashicons-calendar-alt',
		'has_archive'=>			true,
		'capability_type'=>		'post',
	));

	register_taxonomy( 'event-cats', array( 'events' ), array(
		'labels'=>array(
			'name'=>			_x( 'Event Categories', 'Taxonomy General Name', 'text_domain' ),
			'singular_name'=>	_x( 'Event Category', 'Taxonomy Singular Name', 'text_domain' ),
		),
		'hierarchical'=>		true,
		'show_ui'=>			true,
        	'show_admin_column'=>	true,
	));

	register_taxonomy( 'event-tags', array( 'events' ), array(
		'labels'=>array(
			'name'=>			_x( 'Event Tags', 'Taxonomy General Name', 'text_domain' ),
			'singular_name'=>	_x( 'Event Tag', 'Taxonomy Singular Name', 'text_domain' ),
		),
		'hierarchical'=>		false,
		'show_ui'=>			true,
        	'show_admin_column'=>	true,
	));
}

// Seed the standard event tags (admin only — wp_insert_term on every request cost three queries a hit)
add_action( 'admin_init', 'battleplan_seedEventTags' );
function battleplan_seedEventTags() {
	foreach ( array( 'upcoming', 'expired', 'featured' ) as $tag ) {
		if ( ! term_exists( $tag, 'event-tags' ) ) wp_insert_term( $tag, 'event-tags' );
	}
}

add_action('acf/init', 'battleplan_add_event_acf_fields');
function battleplan_add_event_acf_fields() {
	acf_add_local_field_group( array(
		'key' => 'group_6478d57ca3a2e',
		'title' => 'Events',
		'fields' => array(
			array(
				'key' => 'field_bp_date_type',
				'label' => 'Date Type',
				'name' => 'date_type',
				'type' => 'radio',
				'instructions' => 'Specific dates = list exact date ranges. Recurring = a repeating rule (e.g. every 3rd Saturday). Ending on = a period like a sign-up window; the calendar shows it only on its first day ("Begins") and last day ("Ends").',
				'choices' => array( 'specific' => 'Specific dates', 'recurring' => 'Recurring', 'period' => 'Ending on' ),
				'default_value' => 'specific',
				'layout' => 'horizontal',
				'required' => 0,
				'conditional_logic' => 0,
				'wrapper' => array( 'width' => '100%', 'class' => '', 'id' => '' ),
			),
			array(
				'key' => 'field_bp_event_dates',
				'label' => 'Event Dates',
				'name' => 'event_dates',
				'aria-label' => '',
				'type' => 'date_blocks',
				'instructions' => 'Add one block per date range. Use multiple blocks for non-consecutive dates (e.g. June 10–12, June 15–18, June 23–26). Each block has its own start/end time.',
				'required' => 0,
				'conditional_logic' => 0,
				'wrapper' => array(
					'width' => '100%',
					'class' => '',
					'id' => '',
				),
			),
			array(
				'key' => 'field_bp_event_recurrence',
				'label' => 'Recurrence',
				'name' => 'event_recurrence',
				'type' => 'event_recurrence',
				'instructions' => '',
				'required' => 0,
				'conditional_logic' => 0,
				'wrapper' => array(
					'width' => '100%',
					'class' => '',
					'id' => '',
				),
			),
			array(
				'key' => 'field_6478d5ds03gwk',
				'label' => 'Venue',
				'name' => 'venue',
				'aria-label' => '',
				'type' => 'text',
				'instructions' => '',
				'required' => 0,
				'conditional_logic' => 0,
				'wrapper' => array(
					'width' => '33%',
					'class' => '',
					'id' => '',
				),
			),
			array(
				'key' => 'field_6478d5eg35acx',
				'label' => 'Location',
				'name' => 'location',
				'aria-label' => '',
				'type' => 'text',
				'instructions' => '',
				'required' => 0,
				'conditional_logic' => 0,
				'wrapper' => array(
					'width' => '33%',
					'class' => '',
					'id' => '',
				),
			),
			array(
				'key' => 'field_6478d5hr36erd',
				'label' => 'Venue Link',
				'name' => 'venue_link',
				'aria-label' => '',
				'type' => 'url',
				'instructions' => '',
				'required' => 0,
				'conditional_logic' => 0,
				'wrapper' => array(
					'width' => '33%',
					'class' => '',
					'id' => '',
				),
			),
		),
		'location' => array(
			array(
				array(
					'param' => 'post_type',
					'operator' => '==',
					'value' => 'events',
				),
			),
		),
		'menu_order' => 0,
		'position' => 'normal',
		'style' => 'default',
		'label_placement' => 'top',
		'instruction_placement' => 'label',
		'hide_on_screen' => '',
		'active' => true,
		'description' => '',
		'show_in_rest' => 0,
	));
}


/*--------------------------------------------------------------
# Shortcodes
--------------------------------------------------------------*/

// Build the event calendar
add_shortcode( 'get-event-calendar', 'battleplan_getEventCalendar' );
function battleplan_getEventCalendar($atts, $content = null ) {
	// (On a site with Booking but no Events, includes-site-pulse-booking-public.php supplies this shortcode.)
	echo bp_calendar_markup( 'Upcoming ' . bp_events_label() );
}

// Display teasers of upcoming events
add_shortcode( 'event_teasers', 'battleplan_event_teasers' );
function battleplan_event_teasers( $atts, $content = null ) {
	// Layout works like [get-post-slider] / [build-archive]:
	//   size      = WP image size of the photo (thumbnail, half-s, full-f…)
	//   pic_size  = width of the photo column. "100" = stacked (photo, then text, then button);
	//               anything smaller ("1/3", "1/4", "5/12"…) = side by side, photo left, text + button right.
	//   text_size = width of the text column; blank = the rest of the row (getTextSize).
	// pic_size defaults to "100" so every existing teaser keeps its stacked look.
	$a = shortcode_atts( array( 'name'=>'', 'style'=>'1', 'width'=>'default', 'grid'=>'1-1-1', 'tag'=>'featured', 'max'=>'3', 'offset'=>'0', 'start'=>'today', 'end'=>'1 year', 'valign'=>'stretch', 'show_btn'=>'true', 'btn_text'=>'Read More', 'link'=>'false', 'excerpt'=>'true', 'include_section'=>'true', 'size'=>'thumbnail', 'pic_size'=>'100', 'text_size'=>'' ), $atts );
	$start = date('Y-m-d', strtotime(esc_attr($a['start'])));
	$end = date('Y-m-d', strtotime(esc_attr($a['end'])));
	$link = esc_attr($a['link']);
	$size = esc_attr($a['size']);
	$picSize = esc_attr($a['pic_size']) !== '' ? esc_attr($a['pic_size']) : '100';
	$textSizeAtt = esc_attr($a['text_size']);
	$layoutClass = getTextSize($picSize) === '100' ? 'event-teaser-stacked' : 'event-teaser-side';
	$includeSection = esc_attr($a['include_section']);
	$buildEvents = "";

	$query = bp_WP_Query('events', [
		'posts_per_page' => esc_attr($a['max']),
		'offset'         => esc_attr($a['offset']),
		'taxonomy'       => 'event-tags',
		'terms'          => esc_attr($a['tag']),
		'meta_key'       => 'start_date',
		'orderby'        => 'meta_value_num',
		'order'          => 'ASC',
		'meta_query'     => [
			'relation' => 'AND',
			[
				'key'     => 'start_date',
				'value'   => $start,
				'compare' => '>=',
				'type'    => 'DATE'
			],
			[
				'key'     => 'start_date',
				'value'   => $end,
				'compare' => '<=',
				'type'    => 'DATE'
			]
		]
	]);

	if ($query->have_posts()) :
		while ($query->have_posts()) :
			$query->the_post();

			$permalink = esc_url(get_the_permalink());
			$thumb = has_post_thumbnail() ? get_the_post_thumbnail( get_the_ID(), $size, array( 'class' => 'img-archive img-events', 'loading' => 'lazy' ) ) : '';

			// No photo → the text takes the full row; otherwise text_size, or whatever pic_size leaves.
			if ( $thumb === '' ) $textSize = '100';
			else $textSize = $textSizeAtt !== '' ? $textSizeAtt : getTextSize($picSize);

			$buildEvents .= '[col class="event-teaser '.$layoutClass.'"]';
			if ( $thumb !== '' ) :
				$imgLink = $link == "true" ? ' link="'.$permalink.'"' : '';
				// The photo duplicates the button / title link, so keep it out of the tab order.
				$imgADA = $link == "true" && esc_attr($a['show_btn']) == "true" ? ' ada-hidden="true"' : '';
				$buildEvents .= '[img size="'.$picSize.'" class="image-events"'.$imgLink.$imgADA.']'.$thumb.'[/img]';
			endif;
			$buildEvents .= '[group size="'.$textSize.'" class="group-events"]';
			$buildEvents .= '[txt class="text-events"]<h3>'.get_the_title().'</h3>';
			// The element returns its markup — or nothing when there are no dates/venue, in which
			// case include() returns 1, which used to print a stray "1".
			$meta = include get_template_directory().'/elements/element-events-meta.php';
			if ( is_string($meta) ) $buildEvents .= $meta;
			if ( esc_attr($a['excerpt']) == "true" ) $buildEvents.= '<p>'.get_the_excerpt().'</p>';
			$buildEvents .= '[/txt]';
			if ( esc_attr($a['show_btn']) == "true" ) $buildEvents .= '[btn link="'.$permalink.'"]'.esc_attr($a['btn_text']).'[/btn]';
			$buildEvents .= '[/group]';
			$buildEvents .= '[/col]';
	  	endwhile;
	endif;

	wp_reset_postdata();

	$buildList = "";

	if ( $buildEvents ) :
		if ($includeSection === 'true') $buildList .= '[section name="'.esc_attr($a['name']).'" style="'.esc_attr($a['style']).'" width="'.esc_attr($a['width']).'" class="event-teasers"]';
		if ($includeSection === 'true') $buildList .= '[layout grid="'.esc_attr($a['grid']).'" valign="'.esc_attr($a['valign']).'"]';
		$buildList .= $buildEvents;
		if ($includeSection === 'true') $buildList .= '[/layout][/section]';
	endif;
	return do_shortcode($buildList);
}
?>