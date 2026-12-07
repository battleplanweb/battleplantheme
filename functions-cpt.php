<?php defined( 'ABSPATH' ) || exit;
/* Battle Plan Web Design Functions: Custom Post Types

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Register Custom Post Types
# Import Advanced Custom Fields

/*--------------------------------------------------------------
# Testimonials archive SEO
--------------------------------------------------------------*/
// The /testimonials/ archive is dynamically generated, so there's no editor field to set its
// title or meta description — it would otherwise ship with a bare auto-title and no description
// on every site. Supply framework defaults built from customer_info via [get-biz] shortcodes, so
// each site gets accurate, specific meta with zero per-site setup. Uses the SEO module's own
// title-template + pre-description hooks (same mechanism the jobsite_geo /service/ archives use).

add_filter( 'bp_seo_title_template', function ( $tpl ) {
	return is_post_type_archive( 'testimonials' )
		? 'Reviews & Testimonials %%sep%% %%sitename%%'
		: $tpl;
} );

add_filter( 'bp_seo_pre_description', function ( $desc ) {
	// Respect any earlier hook, and only act on the testimonials archive.
	if ( $desc !== '' || ! is_post_type_archive( 'testimonials' ) || ! function_exists( 'bp_seo_render_value' ) ) {
		return $desc;
	}

	// Business-type gated: only HVAC sites get HVAC wording; every other type gets a generic
	// descriptor so the copy is never wrong for whatever site is using it.
	$ci   = function_exists( 'customer_info' ) ? (array) customer_info() : [];
	$verb = ( strtolower( (string) ( $ci['site-type'] ?? '' ) ) === 'hvac' ) ? 'HVAC ' : '';

	$raw = 'See why [get-biz info="city"], [get-biz info="state-abbr"] customers trust '
		. '[get-biz info="name"] for honest, reliable ' . $verb . 'service. Read real reviews '
		. 'and ratings, then call [get-biz info="phone-notrack"].';

	return bp_seo_render_value( $raw );
} );


/*--------------------------------------------------------------
# Register Custom Post Types
--------------------------------------------------------------*/

add_action( 'init', 'battleplan_registerPostTypes', 0 );
function battleplan_registerPostTypes() {
	register_post_type( 'testimonials', array (
		'label'=>__( 'testimonials', 'battleplan' ),
		'labels'=>array(
			'name'=>_x( 'Testimonials', 'Post Type General Name', 'battleplan' ),
			'singular_name'=>_x( 'Testimonial', 'Post Type Singular Name', 'battleplan' ),
		),
		'public'=>true,
		'publicly_queryable'=>true,
		'exclude_from_search'=>true,
		'show_in_nav_menus'=>false,
		'supports'=>array( 'title', 'editor', 'thumbnail' ),
		'hierarchical'=>false,
		'menu_position'=>20,
		'menu_icon'=>'dashicons-format-quote',
		'has_archive'=>true,
		'capability_type'=>'page',
	));
	register_post_type( 'galleries', array (
		'label'=>__( 'galleries', 'battleplan' ),
		'labels'=>array(
			'name'=>_x( 'Galleries', 'Post Type General Name', 'battleplan' ),
			'singular_name'=>_x( 'Gallery', 'Post Type Singular Name', 'battleplan' ),
		),
		'public'=>true,
		'publicly_queryable'=>true,
		'exclude_from_search'=>false,
		'supports'=>array( 'title', 'editor', 'thumbnail', 'page-attributes', 'custom-fields', 'comments' ),
		'hierarchical'=>false,
		'menu_position'=>20,
		'menu_icon'=>'dashicons-images-alt',
		'has_archive'=>true,
		'capability_type'=>'page',
	));
	register_taxonomy( 'gallery-type', array( 'galleries' ), array(
		'labels'=>array(
			'name'=>_x( 'Gallery Type', 'Taxonomy General Name', 'text_domain' ),
			'singular_name'=>_x( 'Gallery Type', 'Taxonomy Singular Name', 'text_domain' ),
		),
		'hierarchical'=>true,
		'show_ui'=>true,
        'show_admin_column'=>true,
	));
	register_taxonomy( 'gallery-tags', array( 'galleries' ), array(
		'labels'=>array(
			'name'=>_x( 'Gallery Tags', 'Taxonomy General Name', 'text_domain' ),
			'singular_name'=>_x( 'Gallery Tag', 'Taxonomy Singular Name', 'text_domain' ),
		),
		'hierarchical'=>false,
		'show_ui'=>true,
        'show_admin_column'=>true,
	));
	register_taxonomy( 'image-categories', array( 'attachment' ), array(
		'labels'=>array(
			'name'=>_x( 'Image Categories', 'Taxonomy General Name', 'text_domain' ),
			'singular_name'=>_x( 'Image Category', 'Taxonomy Singular Name', 'text_domain' ),
		),
        	'rewrite'				=>true,
        	'show_admin_column'		=>true,
		'exclude_from_search'	=>true,
		'show_in_nav_menus'		=>false,
		'public'       		=> true,
		'show_ui'      		=> true,
		'show_in_rest' 		=> true,
		'hierarchical' 		=> true,
		'query_var'    		=> true,
	));
	register_taxonomy( 'image-tags', array( 'attachment' ), array(
		'labels'=>array(
			'name'=>_x( 'Image Tags', 'Taxonomy General Name', 'text_domain' ),
			'singular_name'=>_x( 'Image Tag', 'Taxonomy Singular Name', 'text_domain' ),
		),
		'rewrite'				=>true,
		'show_admin_column'		=>true,
		'exclude_from_search'	=>true,
		'show_in_nav_menus'		=>false,
		'public'       		=> true,
		'show_ui'      		=> true,
		'show_in_rest' 		=> true,
		'hierarchical' 		=> false,
		'query_var'    		=> true,
	));
	register_post_type( 'landing', array (
		'label'=>__( 'landing', 'battleplan' ),
		'labels'=>array(
			'name'=>_x( 'Landing', 'Post Type General Name', 'battleplan' ),
			'singular_name'=>_x( 'Landing', 'Post Type Singular Name', 'battleplan' ),
		),
		'public'=>true,
		'publicly_queryable'=>true,
		'exclude_from_search'=>false,
		'show_in_nav_menus'=>false,
		'supports'=>array( 'title', 'editor', 'thumbnail', 'page-attributes', 'custom-fields' ),
		'hierarchical'=>false,
		'menu_position'=>20,
		'menu_icon'=>'dashicons-edit-page',
		'has_archive'=>false,
		'capability_type' => 'page',
	));
	register_post_type( 'elements', array (
		'label'=>__( 'elements', 'battleplan' ),
		'labels'=>array(
			'name'=>_x( 'Elements', 'Post Type General Name', 'battleplan' ),
			'singular_name'=>_x( 'Element', 'Post Type Singular Name', 'battleplan' ),
		),
		'public'=>true,
		'publicly_queryable'=>false,
		'exclude_from_search'=>true,
		'show_in_nav_menus'=>false,
		'supports'=>array( 'title', 'editor' ),
		'hierarchical'=>false,
		'menu_position'=>20,
		'menu_icon'=>'dashicons-block-default',
		'has_archive'=>false,
		'capability_type'=>'page',
	));
	register_post_type( 'universal', array (
		'label'=>__( 'universal', 'battleplan' ),
		'labels'=>array(
			'name'=>_x( 'Universal', 'Post Type General Name', 'battleplan' ),
			'singular_name'=>_x( 'Universal', 'Post Type Singular Name', 'battleplan' ),
		),
		'public'=>true,
		'publicly_queryable'=>true,
		'exclude_from_search'=>false,
		'show_in_nav_menus'=>false,
		'supports'=>array( 'title', 'editor', 'thumbnail' ),
		'hierarchical'=>false,
		'menu_position'=>20,
		'menu_icon'=>'dashicons-admin-site-alt3',
		'has_archive'=>false,
		'capability_type' => 'page',
		'capabilities' => array(
			'create_posts' => false,
		),
		'map_meta_cap' => true,
	));
}

// The two built-in gallery types (wp_insert_term() used to run for both on every page view)
add_action( 'admin_init', function() {
	foreach ( array( 'Auto Generated', 'Shortcode' ) as $type ) {
		if ( ! term_exists( $type, 'gallery-type' ) ) wp_insert_term( $type, 'gallery-type' );
	}
} );

// Core only prints the "Permalink: … [Edit]" line under the title for viewable post types, so
// CPTs like Elements (publicly_queryable false) have no way to change their slug up top.
// Print the same box for every other post type; core's post.js + sample-permalink AJAX drive it,
// and the slug saves through the (hidden) Slug meta box's #post_name like any page.
add_action( 'edit_form_before_permalink', function( $post ) {
	$type = get_post_type_object( $post->post_type );
	if ( ! $type || is_post_type_viewable( $type ) ) return;
	if ( ! post_type_supports( $post->post_type, 'title' ) ) return;
	if ( $post->post_status === 'pending' && ! current_user_can( $type->cap->publish_posts ) ) return;

	list( $permalink ) = get_sample_permalink( $post->ID );
	if ( ! str_contains( $permalink, '%pagename%' ) && ! str_contains( $permalink, '%postname%' ) ) return;

	// Unsaved posts get an empty box, as core does; post.js fills it once a title is typed.
	$html = $post->post_status === 'auto-draft' ? '' : get_sample_permalink_html( $post->ID );
	echo '<div class="inside"><div id="edit-slug-box" class="hide-if-no-js">' . $html . '</div></div>';
} );

// Unregister 'landing' CPT if jobsite_geo is installed (it replaces the same function)
add_action('init', function() {
	$jobsite_geo = get_option('jobsite_geo');
	if ( bp_module_on($jobsite_geo) || post_type_exists('jobsite_geo')) {
		unregister_post_type('landing');
	}
}, 20);

// Remove 'landing', 'universal', and 'elements' from the url so that pages look like regular pages
add_filter( 'post_type_link', 'battleplan_remove_cpt_slug', 10, 2 );
function battleplan_remove_cpt_slug( $post_link, $post ) {
	if ( in_array( $post->post_type, array( 'universal', 'landing', 'elements' ), true ) ) $post_link = str_replace( '/' . $post->post_type . '/', '/', $post_link );
	return $post_link;
}

// Add certain post types to the main query, along with pages and posts
add_action( 'pre_get_posts', 'battleplan_add_cpt_to_main_query' );
function battleplan_add_cpt_to_main_query( $query ) {
	if ( !$query->is_main_query() ) return;
	if ( !isset( $query->query['page'] ) || 2 !== count( $query->query ) ) return;
	if ( empty( $query->query['name'] ) ) return;
	$query->set( 'post_type', array( 'post', 'page', 'landing', 'universal', 'jobsite_geo' ) );
}

/*--------------------------------------------------------------
# Import Advanced Custom Fields
--------------------------------------------------------------*/
add_action('acf/init', 'battleplan_add_acf_fields');
function battleplan_add_acf_fields() {
	acf_add_local_field_group(array(
		'key' => 'group_7df6f4843vdfg',
		'title' => 'Reference',
		'fields' => array(
			array(
				'key' => 'field_reference',
				'label' => 'Reference #',
				'name' => 'reference',
				'type' => 'text',
				'required' => 0,
				'conditional_logic' => 0,
			),
		),
		'location' => array(
			array(
				array(
					'param' => 'post_type',
					'operator' => '==',
					'value' => 'post',
				),
			),
		),
		'menu_order' => 1,
		'position' => 'acf_after_title',
		'style' => 'seamless',
		'label_placement' => 'top',
		'active' => true,
		'description' => '',
	));

	acf_add_local_field_group(array(
		'key' => 'group_5bd6f6743bbfe',
		'title' => 'Testimonials',
		'fields' => array(
			array(
				'key' => 'field_testimonial-rating',
				'label' => 'Rating',
				'name' => 'testimonial_rating',
				'type' => 'radio',
				'instructions' => 'Enter the testimonial\'s rating on a scale of 1 to 5.',
				'required' => 0,
				'conditional_logic' => 0,
				'choices' => array(
					0 => 'Unrated',
					1 => '1',
					2 => '2',
					3 => '3',
					4 => '4',
					5 => '5',
				),
				'other_choice' => 0,
				'save_other_choice' => 0,
				'default_value' => 0,
				'layout' => 'horizontal',
				'allow_null' => 0,
				'return_format' => 'value',
			),
			array(
				'key' => 'field_testimonial-quality',
				'label' => '',
				'name' => 'testimonial_quality',
				'type' => 'checkbox',
				'required' => 0,
				'conditional_logic' => 0,
				'choices' => array(
					1 => 'Quality Review',
				),
				'other_choice' => 0,
				'save_other_choice' => 0,
				'default_value' => 0,
				'layout' => 'horizontal',
				'allow_null' => 0,
				'return_format' => 'value',
			),
			array(
				'key' => 'field_platform',
				'label' => 'Platform',
				'name' => 'testimonial_platform',
				'type' => 'radio',
				'instructions' => 'What platform did this testimonial come from?',
				'required' => 0,
				'conditional_logic' => 0,
				'choices' => array(
					'None' => 'None',
					'Google' => 'Google',
					'Facebook' => 'Facebook',
					'Yelp' => 'Yelp',
					'YP' => 'YP',
					'Jobber' => 'Jobber',
					'Nextdoor' => 'Nextdoor',
					'BBB' => 'BBB',
					'Angi' => 'Angi',
					'Home_advisor' => 'Home Advisor',
					'Housecall_pro' => 'House Call Pro',
					'Houzz' => 'Houzz',
					'Fiverr' => 'Fiverr',
					'Chamber_of_commerce' => 'Chamber of Commerce',
				),
				'other_choice' => 0,
				'save_other_choice' => 0,
				'default_value' => 0,
				'layout' => 'horizontal',
				'allow_null' => 0,
				'return_format' => 'value',
			),
			array(
				'key' => 'field_location',
				'label' => 'Location',
				'name' => 'testimonial_location',
				'type' => 'text',
				'instructions' => 'Enter the location of the person giving the testimonial.',
				'required' => 0,
				'conditional_logic' => 0,
				'formatting' => 'html',
			),
			array(
				'key' => 'field_business-name',
				'label' => 'Business Name',
				'name' => 'testimonial_biz',
				'type' => 'text',
				'instructions' => 'Enter the business name of the person giving the testimonial.',
				'required' => 0,
				'conditional_logic' => 0,
				'formatting' => 'html',
			),
			array(
				'key' => 'field_business-website',
				'label' => 'Business Website',
				'name' => 'testimonial_website',
				'type' => 'text',
				'instructions' => 'Enter the website of the person giving the testimonial (include http:// or https://).',
				'required' => 0,
				'conditional_logic' => 0,
				'formatting' => 'html',
			),
		),
		'location' => array(
			array(
				array(
					'param' => 'post_type',
					'operator' => '==',
					'value' => 'testimonials',
				),
			),
		),
		'menu_order' => 0,
		'position' => 'normal',
		'style' => 'seamless',
		'label_placement' => 'top',
		'instruction_placement' => 'label',
		'hide_on_screen' => array(
			0 => 'custom_fields',
			1 => 'discussion',
			2 => 'comments',
			3 => 'revisions',
			4 => 'slug',
			5 => 'author',
			6 => 'format',
			7 => 'categories',
			8 => 'tags',
			9 => 'send-trackbacks',
		),
		'active' => true,
		'description' => '',
	));
}


// ---------------------------------------------------------
// # Daily "new reviews" digest to the client
// ---------------------------------------------------------
// Companion to the jobsite digest (includes-jobsite-geo.php): each morning (~9am)
// email the client any newly-added testimonials, so collecting reviews has a
// visible payoff. Lives here (always-loaded) because testimonials exist on every
// site, not just jobsite_geo ones.
//
// NOTIFY-ONCE model (not a time window): each testimonial is emailed exactly one
// time, ever — tracked by a _bp_reviews_notified flag on the post. We dropped the
// old "published in the last 24h" window because it silently missed real additions
// (back-dated reviews fall outside it, and a just-deployed cron's first run rarely
// lines up with when a batch was added).
//
// FLOOR GUARD: bp_reviews_notify_floor() — never reach back past this cutoff, so
// turning the digest on for a site with 100 existing testimonials doesn't blast all
// of them. Defaults to "now" the first time the digest runs (nothing pre-existing is
// emailed); set the bp_reviews_notify_since option (or BP_REVIEWS_NOTIFY_SINCE
// constant / bp_reviews_notify_since filter) to an earlier date to catch a recent
// batch on first enable.
//
// Opt-OUT per site, controlled by the bp_reviews_digest option:
//   'false'            -> off (don't send)
//   'email@domain.com' -> send to that specific address
//   'true' or absent   -> send to customer_info['email'] (default)

add_action( 'init', 'bp_reviews_schedule_daily_digest' );
function bp_reviews_schedule_daily_digest() {
	$setting = get_option('bp_reviews_digest');

	if ( $setting === 'false' ) {
		wp_clear_scheduled_hook('bp_reviews_daily_digest');
		return;
	}

	if ( ! wp_next_scheduled('bp_reviews_daily_digest') ) {
		$tz   = wp_timezone();
		$next = new DateTime('today 09:00', $tz);   // ~9am site-local (jobsite digest is 7am)
		if ( $next <= new DateTime('now', $tz) ) $next->modify('+1 day');
		wp_schedule_event( $next->getTimestamp(), 'daily', 'bp_reviews_daily_digest' );
	}
}

add_action( 'bp_reviews_daily_digest', 'bp_reviews_send_daily_digest' );
function bp_reviews_send_daily_digest() {
	$setting = get_option('bp_reviews_digest');
	if ( $setting === 'false' ) return;

	// Recipient: a specific address if set, else the client's own email.
	$customer = customer_info();
	$to =( is_string($setting) && $setting !== '' && $setting !== 'true' && is_email($setting) )
		? $setting
		: ( ! empty($customer['email']) && is_email($customer['email']) ? $customer['email'] : '' );
	if ( ! $to ) return;

	// New testimonials = published, not yet flagged as notified, and not older than
	// the floor (so we never blast a site's pre-existing back catalog).
	$floor   = bp_reviews_notify_floor();
	$reviews = get_posts([
		'post_type'      => 'testimonials',
		'post_status'    => 'publish',
		'posts_per_page' => 50,
		'orderby'        => 'date',
		'order'          => 'DESC',
		'date_query'     => [[ 'column' => 'post_date', 'after' => date('Y-m-d H:i:s', $floor), 'inclusive' => true ]],
		'meta_query'     => [[ 'key' => '_bp_reviews_notified', 'compare' => 'NOT EXISTS' ]],
	]);
	if ( empty($reviews) ) return; // nothing new — no empty digests

	$site_name = bp_business_name();
	$domain    = parse_url( home_url(), PHP_URL_HOST );
	$logos     = get_template_directory_uri() . '/common/logos/';
	$count     = count($reviews);

	$cards = '';
	foreach ($reviews as $r) {
		$name = get_the_title($r);
		$body = trim( wp_strip_all_tags( $r->post_content ) );
		if ( mb_strlen($body) > 500 ) $body = mb_substr($body, 0, 500) . '…';

		$thumb = get_the_post_thumbnail_url($r->ID, 'thumbnail');

		// Rating -> gold unicode stars (supports halves).
		$rate  = (float) get_post_meta($r->ID, 'testimonial_rating', true);
		$stars = '';
		if ( $rate > 0 ) {
			$full  = (int) floor($rate);
			$half  = ( $rate - $full ) >= 0.5;
			$stars = str_repeat('★', $full) . ( $half ? '½' : '' ) . str_repeat('☆', max(0, 5 - $full - ( $half ? 1 : 0 )));
		}

		// Platform -> hosted logo file (lowercased value; housecall_pro is the one exception).
		$platform = strtolower( trim( (string) get_post_meta($r->ID, 'testimonial_platform', true) ) );
		$pfile    = ( $platform === '' || $platform === 'none' )
			? ''
			: ( $platform === 'housecall_pro' ? 'housecallpro' : $platform );

		$cards .= '<div style="border:1px solid #e2e2e2;border-radius:8px;padding:16px 18px;margin:0 0 16px;">';
		$cards .= '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:0 0 10px;"><tr>';
		if ( $thumb ) {
			$cards .= '<td style="width:64px;vertical-align:middle;"><img src="' . esc_url($thumb) . '" width="52" height="52" alt="" style="border-radius:50%;display:block;object-fit:cover;"></td>';
		}
		$cards .= '<td style="vertical-align:middle;">';
		$cards .= '<p style="margin:0;font-size:15px;font-weight:bold;">' . esc_html($name) . '</p>';
		$meta = '';
		if ( $stars ) $meta .= '<span style="color:#e7a400;font-size:16px;letter-spacing:1px;">' . $stars . '</span>';
		if ( $pfile ) $meta .= ' <img src="' . esc_url($logos . $pfile . '.webp') . '" alt="' . esc_attr($platform) . '" height="16" style="height:16px;width:auto;vertical-align:middle;margin-left:4px;">';
		if ( $meta ) $cards .= '<p style="margin:4px 0 0;">' . $meta . '</p>';
		$cards .= '</td></tr></table>';
		$cards .= '<p style="margin:0;line-height:1.5;color:#333;">' . esc_html($body) . '</p>';
		$cards .= '</div>';
	}

	// Closing encouragement — randomized so every email reads a little differently.
	$notes = [
		'Happy customers are your best marketing — keep asking for reviews!',
		'Every review builds trust with the next customer searching for you. Keep them coming!',
		'Fresh reviews help you stand out in local search — keep requesting them!',
		'Nothing sells like a happy customer\'s words. Keep gathering those reviews!',
		'More reviews mean more confidence for future customers. Keep it up!',
	];
	$note = $notes[ array_rand($notes) ];

	// Opening line — randomized greeting + section + phrasing so every email reads a little differently.
	$greetings = [ 'Good morning!', 'Hello!', 'Hey there!', 'Good news!' ];
	$sections  = [ '&ldquo;What Our Customers Say&rdquo; scroller', 'reviews section', 'Testimonials page' ];
	$greeting  = $greetings[ array_rand($greetings) ];
	$section   = $sections[ array_rand($sections) ];

	$one = ( $count === 1 );
	$intros = [
		$greeting . ' We have added ' . ( $one ? 'a recent review' : 'some recent reviews' ) . ' to the ' . $section . ' on your website.',
		$greeting . ' Found ' . ( $one ? 'a new customer review, and we&rsquo;ve added it' : 'some new customer reviews, and we&rsquo;ve added them' ) . ' to the ' . $section . ' of your website.',
		$greeting . ' Some new customer feedback is in. We added the following to the ' . $section . ' of your website.',
	];
	$intro = $intros[ array_rand($intros) ];

	// Subject — randomized + count-aware, same spirit as the body.
	$reviews_word = _n('review','reviews',$count);
	$subjects = [
		sprintf( 'You got %d new %s on your website!', $count, $reviews_word ),
		sprintf( '%d new customer %s just went live!', $count, $reviews_word ),
		sprintf( '%s on your website', $one ? 'A fresh review is up' : $count . ' fresh reviews are up' ),
		sprintf( '%s for your business', $one ? 'New customer feedback' : $count . ' new customer reviews' ),
		$one ? 'A happy customer left you a review!' : sprintf( '%d happy customers left you reviews!', $count ),
	];
	$subject = $subjects[ array_rand($subjects) ];

	$message  = '<div style="max-width:600px;margin:0 auto;font-family:Arial,Helvetica,sans-serif;color:#222;">';
	$message .= '<p style="font-size:16px;">' . $intro . '</p>';
	// Encouragement sits ABOVE the cards so it isn't missed if the reader never scrolls down.
	$message .= '<p style="font-size:15px;font-weight:bold;color:#1a7f37;margin:0 0 22px;">' . $note . '</p>';
	$message .= $cards;
	$message .= '</div>';

	$headers = [
		'Content-Type: text/html; charset=UTF-8',
		'From: ' . $site_name . ' <noreply@' . $domain . '>',
		'Reply-To: noreply@' . $domain,
		'Bcc: email@bp-webdev.com',   // copy battleplanweb so we see exactly what the client sees (matches the jobsite digest)
	];

	wp_mail($to, $subject, $message, $headers);

	// Flag every testimonial in this digest so it is never emailed again. We flag
	// regardless of the wp_mail() return: re-including a backlog on the next run is a
	// worse failure than a one-off missed send (which is visible via the Bcc anyway).
	foreach ($reviews as $r) {
		update_post_meta($r->ID, '_bp_reviews_notified', current_time('mysql'));
	}
}

// The "don't reach back past here" cutoff for the reviews digest. Resolution order:
//   1. BP_REVIEWS_NOTIFY_SINCE constant / bp_reviews_notify_since filter (explicit override)
//   2. bp_reviews_notify_since option (persisted)
//   3. first run -> seed the option to "now" and use it (so a site's existing
//      testimonials are never blasted; only ones added afterward get emailed)
// To catch an already-added recent batch when first enabling, set #1 or #2 to an
// earlier date, e.g. update_option('bp_reviews_notify_since', '2026-06-02 00:00:00').
function bp_reviews_notify_floor(): int {
	$override = apply_filters( 'bp_reviews_notify_since',
		defined('BP_REVIEWS_NOTIFY_SINCE') ? BP_REVIEWS_NOTIFY_SINCE : null );
	if ( $override ) return is_numeric($override) ? (int) $override : (int) strtotime($override);

	$stored = get_option('bp_reviews_notify_since');
	if ( $stored ) return is_numeric($stored) ? (int) $stored : (int) strtotime($stored);

	$now = current_time('timestamp');
	update_option('bp_reviews_notify_since', date('Y-m-d H:i:s', $now));
	return $now;
}