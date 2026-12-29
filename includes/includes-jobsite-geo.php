<?php
require_once get_template_directory() . '/prompts/prompts-jobsite-geo.php';

if ( is_file( __DIR__ . '/includes-geo-review.php' ) ) require_once __DIR__ . '/includes-geo-review.php';

/* Battle Plan Web Design Jobsite GEO */

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Admin
# Register Custom Post Types
# Setup Advanced Custom Fields
# Basic Site Setup
# Shortcodes
# Setup Re-directs
# AI Integration
--------------------------------------------------------------*/

/*--------------------------------------------------------------
# Admin
--------------------------------------------------------------*/

function bp_cleanup_duplicate_attachments($delete = false) {

	// Get all jobsite_geo post IDs
	$jobsite_ids = get_posts([
		'post_type'      => 'jobsite_geo',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	]);

	if (!$jobsite_ids) {
		error_log('No jobsite_geo posts found');
		return;
	}

	// Get only attachments attached to jobsite_geo posts
	$attachments = get_posts([
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_parent__in'=> $jobsite_ids,
		'posts_per_page' => -1,
		'fields'         => 'ids',
	]);

	$hash_map = [];

	foreach ($attachments as $aid) {

		$file = get_attached_file($aid);
		if (!$file || !file_exists($file)) continue;

		$hash = md5_file($file);

		if (!isset($hash_map[$hash])) {
			$hash_map[$hash] = $aid;
			continue;
		}

		$keep = $hash_map[$hash];
		$kill = $aid;

		error_log("DUPLICATE JOBSITE IMAGE FOUND");
		error_log("KEEP: " . get_attached_file($keep) . " (ID {$keep})");
		error_log("KILL: " . get_attached_file($kill) . " (ID {$kill})");

		if ($delete) {
			wp_delete_attachment($kill, true);
			error_log("DELETED attachment {$kill}");
		}
	}
}

if ( get_option('bp_jobsite_photos_housekeeping_2026_01_30') !=="completed" ) :
	bp_cleanup_duplicate_attachments(true);
	updateOption( 'bp_jobsite_photos_housekeeping_2026_01_30', 'completed', false );
endif;

// Format location
function bp_format_location($location) {
	$splitLoc = explode('-', $location);
	$townParts = array_slice($splitLoc, 0, -1);
	$jobsite_town = ucwords(implode(' ', $townParts));

	$jobsite_town = preg_replace_callback('/\bMc[a-z]/i', function($matches) {
		return 'Mc' . strtoupper($matches[0][2]);
	}, $jobsite_town);

	$jobsite_state = strtoupper(end($splitLoc));

	return $jobsite_town . ', ' . $jobsite_state;
}

// Format service
function bp_format_service($service) {
	$jobsite_service = ucwords(str_replace('-', ' ', $service));
	$jobsite_service = str_replace('Hvac', 'HVAC', $jobsite_service);
	$jobsite_service = $jobsite_service === "Service Area" ? "Recent Jobsites" : $jobsite_service;
	return $jobsite_service;
}

// Match up reviews and jobsites
function bp_match_key_from_title($title) {
	$key = sanitize_title(trim((string)$title));
	return $key ?: '';
}

// Upload orientation, WebP conversion and the size cap live in functions.php
// (# Upload optimization) so they run on every site, not only jobsite sites.


function bp_jobsite_setup($post_id, $user) {
	$current_type = get_post_type($post_id);
	if (!in_array($current_type, ['jobsite_geo', 'testimonials'], true)) return;

	static $processed = [];
	if (isset($processed[$post_id])) return;
	$processed[$post_id] = true;

	static $geo_opts = null;
	$geo_opts ??= get_option('jobsite_geo');

	$customer_info = customer_info();
	$current_user  = wp_get_current_user();

	$location    = '';
	$new_address = '';

	// Always recompute match key from current title — prevents stale meta from
	// matching the wrong post after a title change, and keeps the index in sync.
	$key = bp_match_key_from_title(get_the_title($post_id));
	if (!$key) return; // bail if title produces no usable match key
	if (get_post_meta($post_id, '_bp_match_key', true) !== $key) {
		update_post_meta($post_id, '_bp_match_key', $key);
	}

	// Sync jobs with reviews when saving a testimonial, then exit
	if ($current_type === 'testimonials') {
		$jobsites = get_posts([
			'post_type'      => 'jobsite_geo',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'meta_query'     => [[
				'key'   => '_bp_match_key',
				'value' => $key,
			]],
		]);
		foreach ($jobsites as $j) {
			// Verify the live title still produces the same key — guards against stale meta
			if (bp_match_key_from_title($j->post_title) === $key) {
				update_post_meta($j->ID, 'review', $post_id);
			}
		}
		return;
	}

	// Link jobsite back to matching testimonial (publish drafts on match)
	$match = get_posts([
		'post_type'      => 'testimonials',
		'post_status'    => ['publish', 'draft'],
		'posts_per_page' => 1,
		'meta_query'     => [[
			'key'   => '_bp_match_key',
			'value' => $key,
		]],
	]);
	// Verify the live testimonial title still produces the same key — guards against stale meta
	if (!empty($match) && bp_match_key_from_title($match[0]->post_title) === $key) {
		update_post_meta($post_id, 'review', $match[0]->ID);
		if ($match[0]->post_status === 'draft') {
			wp_update_post(['ID' => $match[0]->ID, 'post_status' => 'publish']);
		}
	}

	// Find lat/lng based on customer address
     // ── Geocoding: use GPS coords from app if available, else Google API ──
     $address = trim((string) get_field('address', $post_id));
     $city    = trim((string) get_field('city', $post_id));
     $state   = strtoupper(trim((string) get_field('state', $post_id)));
     $zip     = trim((string) get_field('zip', $post_id));

     $stateAbbrs = [
          "Alabama" => "AL", "Alaska" => "AK", "Arizona" => "AZ", "Arkansas" => "AR", "California" => "CA",
          "Colorado" => "CO", "Connecticut" => "CT", "Delaware" => "DE", "Florida" => "FL", "Georgia" => "GA",
          "Hawaii" => "HI", "Idaho" => "ID", "Illinois" => "IL", "Indiana" => "IN", "Iowa" => "IA", "Kansas" => "KS",
          "Kentucky" => "KY", "Louisiana" => "LA", "Maine" => "ME", "Maryland" => "MD", "Massachusetts" => "MA",
          "Michigan" => "MI", "Minnesota" => "MN", "Mississippi" => "MS", "Missouri" => "MO", "Montana" => "MT",
          "Nebraska" => "NE", "Nevada" => "NV", "New Hampshire" => "NH", "New Jersey" => "NJ", "New Mexico" => "NM",
          "New York" => "NY", "North Carolina" => "NC", "North Dakota" => "ND", "Ohio" => "OH", "Oklahoma" => "OK",
          "Oregon" => "OR", "Pennsylvania" => "PA", "Rhode Island" => "RI", "South Carolina" => "SC",
          "South Dakota" => "SD", "Tennessee" => "TN", "Texas" => "TX", "Utah" => "UT", "Vermont" => "VT",
          "Virginia" => "VA", "Washington" => "WA", "West Virginia" => "WV", "Wisconsin" => "WI", "Wyoming" => "WY",
          "Tex" => "TX", "Calif" => "CA", "Penn" => "PA"
     ];
     foreach ($stateAbbrs as $name => $abbreviation) {
          if ($state === strtoupper($name)) $state = $abbreviation;
     }

     // Check if GPS coordinates came from the Battle Plan app
     $bp_lat = get_post_meta($post_id, 'bp_geo_lat', true);
     $bp_lon = get_post_meta($post_id, 'bp_geo_lon', true);

     if ($bp_lat && $bp_lon) {
          // ── GPS coords from app — skip Google API entirely ────────
          update_post_meta($post_id, 'geocode', [
               'lat' => (float) $bp_lat,
               'lng' => (float) $bp_lon,
          ]);
          $new_address = $address . ', ' . $city . ', ' . $state . ' ' . $zip;
          update_post_meta($post_id, '_last_geocode_address', $new_address);

     } elseif ($address !== '' && $city !== '' && $state !== '') {
          // ── No GPS — fall back to Google API as before ────────────
          // ZIP is NOT required: street + city + state geocodes cleanly, and
          // requiring it silently skipped every jobsite whose zip field was blank.
          $new_address  = trim($address . ', ' . $city . ', ' . $state . ' ' . $zip);
          $last_address = get_post_meta($post_id, '_last_geocode_address', true);

          // A recent failure for this address skips only the geocode — it used to `return` from the whole
          // setup, which also skipped the service-area tag, photo alt text and the featured image.
          $fail_key = 'geocode_fail_' . md5($new_address);
          if ($new_address !== $last_address && defined('_PLACES_API') && _PLACES_API && !get_transient($fail_key)) {

               $googleAPI = 'https://maps.googleapis.com/maps/api/geocode/json?address=' . urlencode($new_address) . '&key=' . _PLACES_API;
               $response  = wp_remote_get($googleAPI, ['timeout' => 10]);

               if (is_wp_error($response)) {
                    $email_label = bp_decode_text( $customer_info['name'] ?? get_bloginfo('name') );
                    emailMe('Geocoding HTTP Error - ' . $email_label, $response->get_error_message());
                    set_transient($fail_key, true, HOUR_IN_SECONDS * 6);
               } else {
                    $http_code = wp_remote_retrieve_response_code($response);
                    $body      = wp_remote_retrieve_body($response);
                    $data      = json_decode($body, true);

                    if ($http_code !== 200 || !is_array($data)) {
                         $html = 'HTTP ' . $http_code . '<br><br>Raw body:<br><pre>' . esc_html($body) . '</pre>';
                         $email_label = bp_decode_text( $customer_info['name'] ?? get_bloginfo('name') );
                         emailMe('Geocoding Bad Response - ' . $email_label, $html);
                         set_transient($fail_key, true, HOUR_IN_SECONDS * 6);
                    } elseif (($data['status'] ?? '') === 'OK') {
                         update_post_meta($post_id, 'geocode', $data['results'][0]['geometry']['location']);
                         update_post_meta($post_id, '_last_geocode_address', $new_address);
                         delete_transient($fail_key);
                    } else {
                         $err  = ($data['error_message'] ?? 'No error_message returned.');
                         $html = $new_address . '<br><br>Status: ' . esc_html($data['status']) . '<br>Error: ' . esc_html($err);
                         $email_label = bp_decode_text( $customer_info['name'] ?? get_bloginfo('name') );
                         emailMe('Geocoding API Error - ' . $email_label, $html);
                         set_transient($fail_key, true, HOUR_IN_SECONDS * 6);
                    }
               }
          }
     }

	// Add city-state as location tag (jobsite_geo-service-areas)
	if ($city && $state) {
		$location = sanitize_title(ucwords($city) . '-' . strtoupper($state));

		$term = term_exists($location, 'jobsite_geo-service-areas');
		if (empty($term)) $term = wp_insert_term($location, 'jobsite_geo-service-areas');
		if (!is_wp_error($term)) wp_set_post_terms($post_id, [$location], 'jobsite_geo-service-areas', false);
	}

	// NOTE: jobsite_geo-services taxonomy is now handled exclusively by the AI
	// integration (bp_geo_assign_taxonomy_term). The legacy keyword-based
	// classifier has been removed to prevent conflicts.

	// Handle photos uploaded to the jobsite.
	// Alt-text priority: manual ACF alt field > AI-generated > post title fallback.
	// AI runs async via WP-Cron so it doesn't block the save handler. Cron
	// dedups by hook+args so re-saves of the same post don't re-queue work.
	foreach ([
		'jobsite_photo_1' => 'jobsite_photo_1_alt',
		'jobsite_photo_2' => 'jobsite_photo_2_alt',
		'jobsite_photo_3' => 'jobsite_photo_3_alt',
		'jobsite_photo_4' => 'jobsite_photo_4_alt',
	] as $img => $cap) {
		$aid = (int) get_field($img, $post_id);
		if (!$aid) continue;

		$manual_alt = trim((string) get_field($cap, $post_id));
		if ($manual_alt !== '') {
			update_post_meta($aid, '_wp_attachment_image_alt', $manual_alt);
			// Manual caption skips the AI alt-text call (which captures the crop
			// focus point for free), so run a focus-only pass once so square
			// thumbnails still frame the subject rather than the center.
			if (function_exists('bp_ai_alt_available') && bp_ai_alt_available() && !get_post_meta($aid, '_bp_focus_position', true)) {
				wp_schedule_single_event(time() + 5, 'bp_ai_focus_generate_cron', [$aid]);
			}
			continue;
		}

		$current_alt = trim((string) get_post_meta($aid, '_wp_attachment_image_alt', true));
		$title       = get_the_title($post_id);

		// No caption yet → queue AI to write one. The jobsite caption cron writes the
		// AI result to BOTH the visible ACF caption field and the attachment alt (and
		// captures the crop focus point), so new jobs get a visible caption — not just
		// an attachment alt the archive never shows. The title placeholder fills the
		// attachment alt until the AI pass completes.
		if ($current_alt === '' || $current_alt === $title) {
			if ($current_alt === '') update_post_meta($aid, '_wp_attachment_image_alt', $title);
			if (function_exists('bp_ai_alt_available') && bp_ai_alt_available()) {
				wp_schedule_single_event(time() + 5, 'bp_geo_caption_cron', [$post_id, $img, $cap]);
			}
		}
	}

	// Set first uploaded pic as jobsite thumbnail
	$thumb_id = (int) get_field('jobsite_photo_1', $post_id);
	$thumb_id ? set_post_thumbnail($post_id, $thumb_id) : null;

	// Notification email is now sent from bp_geo_run_ai_rewrite() after the AI
	// finishes — not here — so that only fully-completed posts trigger a notification.
}

// Jobsite caption cron — writes the AI caption to the visible ACF caption field
// AND the attachment alt, and captures the crop focus point in the same call.
// (The generic bp_ai_alt_generate_cron only writes attachment alt, which the
// jobsite archive never displays — it reads the ACF jobsite_photo_N_alt field.)
add_action('bp_geo_caption_cron', function($post_id, $img_field, $cap_field) {
	$post_id = (int) $post_id;
	if (get_post_type($post_id) !== 'jobsite_geo') return;
	if (!function_exists('bp_ai_generate_alt_text')) return;

	$aid = (int) get_field($img_field, $post_id);
	if (!$aid) return;

	$alt = bp_ai_generate_alt_text($aid, $post_id); // also stores _bp_focus_position
	if (is_wp_error($alt) || $alt === '') return;

	update_field($cap_field, $alt, $post_id);                 // visible caption (ACF)
	update_post_meta($aid, '_wp_attachment_image_alt', $alt); // attachment alt
}, 10, 3);

// ---------------------------------------------------------
// # Bridge: parented photo uploads → ACF jobsite_photo_N fields
// ---------------------------------------------------------
// EVERYTHING about jobsite photos (archive display, AI alt text, crop focus,
// featured thumbnail, ranking score) reads the ACF jobsite_photo_1..4 fields.
// Those are only populated by bp_geo_submit(), from IDs the app sends in the
// submit payload after uploading through the custom /upload endpoint. When a
// photo instead arrives *parented* to the post (uploaded via /wp/v2/media with a
// post id, or added in the editor's media modal) nothing writes it into the ACF
// fields, so it uploads and shows in "Attachments" but is invisible everywhere
// the customer looks — and the alt-text/focus crons never fire because they're
// gated on those same empty fields. This bridges the gap: it drops each parented
// image into the next empty slot and schedules the same caption cron the normal
// save path uses. Idempotent — filled slots and already-mapped images are left
// alone, so it never fights bp_geo_submit or the Company Cam / HCP ingest.
function bp_geo_map_children_to_acf($post_id) {
	$post_id = (int) $post_id;
	if (get_post_type($post_id) !== 'jobsite_geo') return 0;

	$slots = [
		'jobsite_photo_1' => 'jobsite_photo_1_alt',
		'jobsite_photo_2' => 'jobsite_photo_2_alt',
		'jobsite_photo_3' => 'jobsite_photo_3_alt',
		'jobsite_photo_4' => 'jobsite_photo_4_alt',
	];

	$used  = [];
	$empty = [];
	foreach ($slots as $img => $cap) {
		$val = (int) get_field($img, $post_id);
		if ($val) $used[$val] = true; else $empty[$img] = $cap;
	}
	if (empty($empty)) return 0;

	$children = get_children([
		'post_parent'    => $post_id,
		'post_type'      => 'attachment',
		'post_mime_type' => 'image',
		'orderby'        => 'date',
		'order'          => 'ASC',
		'numberposts'    => -1,
	]);
	if (empty($children)) return 0;

	$filled = 0;
	foreach ($empty as $img => $cap) {
		foreach ($children as $child) {
			$aid = (int) $child->ID;
			if (isset($used[$aid])) continue;   // already in another slot

			update_field($img, $aid, $post_id);
			$used[$aid] = true;
			$filled++;

			// Queue AI caption/alt/focus, mirroring bp_jobsite_setup's photo loop.
			if (trim((string) get_field($cap, $post_id)) === '') {
				if (trim((string) get_post_meta($aid, '_wp_attachment_image_alt', true)) === '') {
					update_post_meta($aid, '_wp_attachment_image_alt', get_the_title($post_id));
				}
				if (function_exists('bp_ai_alt_available') && bp_ai_alt_available()) {
					wp_schedule_single_event(time() + 5, 'bp_geo_caption_cron', [$post_id, $img, $cap]);
				}
			}
			break;
		}
	}

	if ($filled) {
		$thumb = (int) get_field('jobsite_photo_1', $post_id);
		if ($thumb && !has_post_thumbnail($post_id)) set_post_thumbnail($post_id, $thumb);
	}
	return $filled;
}

// New photo parented to a jobsite post (REST /wp/v2/media, editor media modal) —
// bridge it immediately. Fires with post_parent already set on the insert.
add_action('add_attachment', function($attachment_id) {
	$parent = (int) get_post_field('post_parent', $attachment_id);
	if ($parent && get_post_type($parent) === 'jobsite_geo') {
		bp_geo_map_children_to_acf($parent);
	}
});

// Editor "Update" re-saves the (often empty) photo form fields; re-bridge after
// ACF's own save so a plain Update repairs a post whose photos are parent-only.
add_action('acf/save_post', function($post_id) {
	if (!is_numeric($post_id)) return;
	if (get_post_type($post_id) !== 'jobsite_geo') return;
	bp_geo_map_children_to_acf((int) $post_id);
}, 20);

// ---------------------------------------------------------
// # Removed photos are deleted, not just unslotted
// ---------------------------------------------------------
// Clicking X on a photo in the editor only empties the ACF slot — the attachment
// stays in the library, still parented to the post, and the bridge above drops it
// straight back into the next empty slot on the following Update (removed photos
// "reappear"). Snapshot the slots before ACF saves (priority 5), then after it
// (15, ahead of the bridge at 20) fully delete anything that fell out of every
// slot — gone from the post AND the media library, same as deleting it there.
function bp_geo_photo_slot_ids($post_id) {
	$ids = [];
	foreach (['jobsite_photo_1', 'jobsite_photo_2', 'jobsite_photo_3', 'jobsite_photo_4'] as $f) {
		$ids[$f] = (int) get_post_meta($post_id, $f, true);
	}
	return $ids;
}

// Only delete a photo this jobsite owns: parented here (or unattached, as GEO app
// uploads are) and not used anywhere else on the site (bp_media_in_use, from
// functions-media-cleanup.php — the same check the Clean Up Library tool uses).
// The automatic 'Jobsite GEO' image category doesn't count as a use — every
// jobsite photo has it, so counting it made every photo undeletable.
function bp_geo_photo_is_deletable($aid, $post_id) {
	if (get_post_type($aid) !== 'attachment') return false;
	$parent = (int) get_post_field('post_parent', $aid);
	if ($parent && $parent !== (int) $post_id) return false;
	return !bp_media_in_use($aid, $post_id, ['Jobsite GEO']);
}

// Close the gaps a removed photo leaves: later photos (and their captions) move up,
// so deleting #3 makes #4 the new #3 and the empty slots are always at the end.
function bp_geo_compact_photo_slots($post_id) {
	$post_id = (int) $post_id;
	$slots   = ['jobsite_photo_1', 'jobsite_photo_2', 'jobsite_photo_3', 'jobsite_photo_4'];

	$photos = [];
	foreach ($slots as $slot) {
		$aid = (int) get_post_meta($post_id, $slot, true);
		if ($aid) $photos[] = [$aid, (string) get_field($slot . '_alt', $post_id)];
	}

	foreach ($slots as $i => $slot) {
		$want     = $photos[$i] ?? [0, ''];
		$have_aid = (int) get_post_meta($post_id, $slot, true);
		if ($have_aid === $want[0] && (string) get_field($slot . '_alt', $post_id) === $want[1]) continue;
		update_field($slot, $want[0] ?: '', $post_id);
		update_field($slot . '_alt', $want[1], $post_id);
	}
}

// A photo removed from every slot: delete it, or — when something else still uses
// it — at least detach it, or the bridge drops it straight back into an empty slot.
function bp_geo_drop_photo($aid, $post_id) {
	if (bp_geo_photo_is_deletable($aid, $post_id)) {
		wp_delete_attachment($aid, true);
	} elseif ((int) get_post_field('post_parent', $aid) === (int) $post_id) {
		wp_update_post(['ID' => $aid, 'post_parent' => 0]);
	}
}

add_action('acf/save_post', function($post_id) {
	if (!is_numeric($post_id) || get_post_type($post_id) !== 'jobsite_geo') return;
	$GLOBALS['bp_geo_photo_snapshot'][(int) $post_id] = bp_geo_photo_slot_ids((int) $post_id);
}, 5);

add_action('acf/save_post', function($post_id) {
	if (!is_numeric($post_id)) return;
	$post_id = (int) $post_id;
	$before  = $GLOBALS['bp_geo_photo_snapshot'][$post_id] ?? null;
	if ($before === null) return;
	unset($GLOBALS['bp_geo_photo_snapshot'][$post_id]);

	$after = bp_geo_photo_slot_ids($post_id);

	// An emptied slot keeps its old caption in the form — clear it so whatever
	// lands there next gets its own (AI) caption instead of the removed photo's.
	foreach ($after as $slot => $aid) {
		if (!$aid && $before[$slot]) update_field($slot . '_alt', '', $post_id);
	}

	$removed = array_diff(array_filter($before), array_filter($after));
	foreach (array_unique($removed) as $aid) bp_geo_drop_photo($aid, $post_id);

	if ($removed) {
		bp_geo_compact_photo_slots($post_id);
		$after = bp_geo_photo_slot_ids($post_id);
	}

	$thumb = $after['jobsite_photo_1'];
	if ($thumb && $thumb !== $before['jobsite_photo_1']) set_post_thumbnail($post_id, $thumb);
}, 15);

// Permanently deleting a jobsite takes its photos with it (slotted + anything
// parented to it), unless another post still uses them. Runs before WP re-parents
// the attachments, so post_parent still points here.
add_action('before_delete_post', function($post_id) {
	if (get_post_type($post_id) !== 'jobsite_geo') return;
	$post_id = (int) $post_id;

	$ids = array_filter(bp_geo_photo_slot_ids($post_id));
	$ids = array_merge($ids, get_children([
		'post_parent' => $post_id,
		'post_type'   => 'attachment',
		'fields'      => 'ids',
		'numberposts' => -1,
	]));

	foreach (array_unique(array_map('intval', $ids)) as $aid) {
		if (bp_geo_photo_is_deletable($aid, $post_id)) wp_delete_attachment($aid, true);
	}
});

// One-time reconciliation: repair existing posts whose photos are parented but
// never reached the ACF fields (invisible until now, no alt text).
add_action('admin_init', function() {
	if (get_option('bp_geo_photo_acf_bridge_2026_07_23') === 'completed') return;
	$posts = get_posts([
		'post_type'      => 'jobsite_geo',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	]);
	foreach ($posts as $pid) bp_geo_map_children_to_acf($pid);
	delete_transient('bp_geo_health');
	updateOption('bp_geo_photo_acf_bridge_2026_07_23', 'completed', false);
});

// One-time reconciliation: jobsites that never geocoded because the ZIP was blank
// (the app had no zip field, so techs typed it onto the street line). Splits the
// trailing ZIP back out and re-runs setup. Without this, existing posts stay
// pinless until someone re-saves each one by hand, and the map sits on {0,0}.
add_action('admin_init', function() {
	if (get_option('bp_geo_zip_backfill_2026_08_01') === 'completed') return;

	$posts = get_posts([
		'post_type'      => 'jobsite_geo',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_query'     => [[ 'key' => 'geocode', 'compare' => 'NOT EXISTS' ]],
	]);

	foreach ($posts as $pid) {
		$address = trim((string) get_field('address', $pid));
		$zip     = trim((string) get_field('zip', $pid));

		if ($zip === '' && preg_match('/[\s,]+(\d{5}(?:-\d{4})?)\.?$/', $address, $m)) {
			$prefix = substr($address, 0, strrpos($address, $m[0]));
			if (!preg_match('/\b(?:box|apt|ste|suite|unit|#)\s*$/i', $prefix)) {
				update_field('zip', $m[1], $pid);
				update_field('address', rtrim($prefix, " \t,"), $pid);
			}
		}

		// Force a re-geocode — the cached address string is what gates the API call.
		delete_post_meta($pid, '_last_geocode_address');
		bp_jobsite_setup($pid, wp_get_current_user());
	}

	delete_transient('bp_geo_health');
	updateOption('bp_geo_zip_backfill_2026_08_01', 'completed', false);
});

// ---------------------------------------------------------
// # Health check — surface silent jobsite-photo/SEO failures
// ---------------------------------------------------------
// Every failure in this system is invisible until someone looks at a live client
// page: photos that never reached the ACF fields, photos with no AI alt text, or
// jobs with no /service/ page. This scans published jobsites and shows an admin
// notice so drift is caught in wp-admin the same day, not on a client site weeks
// later. Result cached 1h (busted by the reconciliation) — 2 queries + a light
// per-post loop, so the scan stays cheap even on large fleets.
function bp_geo_health_scan() {
	$cached = get_transient('bp_geo_health');
	if (is_array($cached)) return $cached;

	$out = ['no_photo_map' => [], 'no_alt' => [], 'no_service' => []];

	$ids = get_posts([
		'post_type'      => 'jobsite_geo',
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	]);
	if (!$ids) { set_transient('bp_geo_health', $out, HOUR_IN_SECONDS); return $out; }

	// One query: which jobsite posts have parented image children.
	$children = get_posts([
		'post_type'       => 'attachment',
		'post_mime_type'  => 'image',
		'post_status'     => 'inherit',
		'post_parent__in' => $ids,
		'posts_per_page'  => -1,
		'fields'          => 'id=>parent',
	]);
	$has_child = array_flip(array_values($children)); // parent id => true

	foreach ($ids as $pid) {
		$photo1 = (int) get_field('jobsite_photo_1', $pid);

		// Photos uploaded (parented) but never mapped into the ACF fields.
		if (!$photo1 && isset($has_child[$pid])) $out['no_photo_map'][] = $pid;

		// Mapped photo but no caption/alt (alt cron or API key broken).
		if ($photo1) {
			$cap   = trim((string) get_field('jobsite_photo_1_alt', $pid));
			$alt   = trim((string) get_post_meta($photo1, '_wp_attachment_image_alt', true));
			$title = get_the_title($pid);
			if ($cap === '' && ($alt === '' || $alt === $title)) $out['no_alt'][] = $pid;
		}

		// No service-type term = no /service/ page (default_service unset / AI failing).
		$types = wp_get_post_terms($pid, 'jobsite_geo-service-types', ['fields' => 'ids']);
		if (is_wp_error($types) || empty($types)) $out['no_service'][] = $pid;
	}

	set_transient('bp_geo_health', $out, HOUR_IN_SECONDS);
	return $out;
}

add_action('admin_notices', function() {
	$screen = get_current_screen();
	if (!$screen || !in_array($screen->id, ['edit-jobsite_geo', 'dashboard'], true)) return;
	if (!current_user_can('edit_others_posts')) return;
	if (!function_exists('bp_module_on') || !bp_module_on(get_option('jobsite_geo'))) return;

	$h = bp_geo_health_scan();
	$msgs = [];
	if ($h['no_photo_map']) $msgs[] = count($h['no_photo_map']) . ' job(s) with uploaded photos not attached to the page';
	if ($h['no_alt'])       $msgs[] = count($h['no_alt']) . ' job photo(s) missing AI alt text';
	if ($h['no_service'])   $msgs[] = count($h['no_service']) . ' job(s) with no service page (missing service type)';
	if (!$msgs) return;

	printf(
		'<div class="notice notice-warning"><p><strong>Jobsite GEO health:</strong> %s. <a href="%s">Review jobsites</a></p></div>',
		esc_html(implode(' &middot; ', $msgs)),
		esc_url(admin_url('edit.php?post_type=jobsite_geo'))
	);
});

// Save important info to meta data upon publishing or updating post
add_action('save_post', 'battleplan_saveJobsite', 10, 3);
function battleplan_saveJobsite($post_id, $post, $update) {

	if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
	if (defined('DOING_AJAX') && DOING_AJAX) return;
	if (!in_array(get_post_type($post_id), ['jobsite_geo', 'testimonials'], true)) return;

	if (!empty($GLOBALS['bp_jobsite_setup_running'])) return;

	bp_jobsite_setup($post_id, 'user');

	if ( get_option('bp_setup_2025_09_29') !== "completed" ) {
		$testimonials = get_posts(['post_type' => 'testimonials', 'posts_per_page' => -1, 'post_status' => 'publish']);
		$t_index = [];
		foreach ($testimonials as $t) {
			$key = bp_match_key_from_title($t->post_title);
			update_post_meta($t->ID, '_bp_match_key', $key);
			$t_index[$key] = $t->ID;
		}

		$jobsites = get_posts(['post_type' => 'jobsite_geo', 'posts_per_page' => -1, 'post_status' => 'publish']);

		foreach ($jobsites as $j) {
			$key = bp_match_key_from_title($j->post_title);
			update_post_meta($j->ID, '_bp_match_key', $key);
			isset($t_index[$key]) ? update_post_meta($j->ID, 'review', $t_index[$key]) : null;
		}

		foreach ($jobsites as $jid) {
			$pairs = [
				'jobsite_photo_1' => 'jobsite_photo_1_alt',
				'jobsite_photo_2' => 'jobsite_photo_2_alt',
				'jobsite_photo_3' => 'jobsite_photo_3_alt',
				'jobsite_photo_4' => 'jobsite_photo_4_alt',
			];
			foreach ($pairs as $img => $cap) {
				$aid = (int) ( function_exists('get_field') ? get_field($img, $jid) : get_post_meta($jid, $img, true) );
				if (!$aid) continue;

				$current_alt = (string) get_post_meta($aid, '_wp_attachment_image_alt', true);
				if (stripos($current_alt, 'Jobsite Geo') === 0) {
					$alt = trim((string) ( function_exists('get_field') ? get_field($cap, $jid) : get_post_meta($jid, $cap, true) ));
					update_post_meta($aid, '_wp_attachment_image_alt', $alt ?: get_the_title($jid));
				}
			}
		}

		updateOption( 'bp_setup_2025_09_29', 'completed', false );
	}
}

// Add drop-down to view specific landing pages
add_action('restrict_manage_posts', 'battleplan_view_jobsite_geo_pages');
function battleplan_view_jobsite_geo_pages() {
	global $typenow;

	if ($typenow === 'jobsite_geo') {
		$terms = get_terms([
			'taxonomy'   => 'jobsite_geo-services',
			'hide_empty' => false,
		]);
		$selected_value = isset($_GET['view_jobsite_geo_pages']) ? $_GET['view_jobsite_geo_pages'] : '';
		?>
		<select name="view_jobsite_geo_pages" id="view_jobsite_geo_pages">
			<option value=""><?php _e('View Jobsite GEO Pages', 'battleplan'); ?></option>
			<?php foreach ($terms as $term) {
				$parts = explode('--', bp_geo_service_term_key($term));
				if (count($parts) === 2) {
					$service_part  = bp_format_service($parts[0]);
					$location_part = bp_format_location($parts[1]);
					$formatted_title = $service_part . ' in ' . $location_part;
				} else {
					$formatted_title = $term->name;
				} ?>
				<option value="<?php echo esc_url(get_term_link($term)); ?>"><?php echo $formatted_title; ?></option>
			<?php } ?>
		</select>
		<?php
	}
}


/*--------------------------------------------------------------
# Register Custom Post Types
--------------------------------------------------------------*/
add_action( 'init', 'battleplan_registerJobsiteGEOPostType', 0 );
function battleplan_registerJobsiteGEOPostType() {
	register_post_type( 'jobsite_geo', [
		'label'   => __( 'jobsite_geo', 'battleplan' ),
		'labels'  => [
			'name'          => _x( 'Jobsites', 'Post Type General Name', 'battleplan' ),
			'singular_name' => _x( 'Jobsite', 'Post Type Singular Name', 'battleplan' ),
		],
		'public'             => true,
		'publicly_queryable' => true,
		'exclude_from_search'=> false,
		'show_in_nav_menus'  => true,
		'supports'           => [ 'title', 'editor', 'thumbnail', 'custom-fields', 'post-formats' ],
		'hierarchical'       => false,
		'menu_position'      => 20,
		'menu_icon'          => 'dashicons-location',
		'has_archive'        => true,
		'capability_type'    => 'post',
		'capabilities'       => [ 'create_posts' => 'publish_jobsites' ],
		'map_meta_cap'       => true,
		'rewrite'            => [ 'slug' => 'jobsites', 'with_front' => false ],
		'show_in_rest' 	 => true,
		'rest_base'    	 => 'jobsite_geo',
	]);

	$taxonomies = [
		'jobsite_geo-service-types'  => ['Service Types',  'Service Type',  'service-type'],
		'jobsite_geo-service-areas'  => ['Service Areas',  'Service Area',  'service-area'],
		'jobsite_geo-services'       => ['Services',       'Service',       'service'],
	];

	foreach ($taxonomies as $slug => [$plural, $singular, $rewrite]) {
		register_taxonomy($slug, ['jobsite_geo'], [
			'labels' => [
				'name'          => _x($plural, 'Taxonomy General Name', 'text_domain'),
				'singular_name' => _x($singular, 'Taxonomy Singular Name', 'text_domain'),
				'menu_name'     => $plural,
			],
			'public'            => true,
			'show_ui'           => true,
			'show_admin_column' => true,
			'hierarchical'      => false,
			'rewrite'           => ['slug' => $rewrite, 'with_front' => false],
		]);
	}
}

add_filter( 'register_post_type_args', 'battleplan_changeJobsiteGEOCaps', 10, 2 );
function battleplan_changeJobsiteGEOCaps( $args, $post_type ) {
	if ( $post_type !== 'jobsite_geo' ) return $args;

	$args['capabilities'] = [
		'publish_posts'         => 'publish_jobsites',
		'edit_posts'            => 'edit_jobsites',
		'delete_posts'          => 'delete_jobsites',
		'edit_others_posts'     => 'edit_others_jobsites',
		'delete_others_posts'   => 'delete_others_jobsites',
		'edit_published_posts'  => 'edit_published_jobsites',
		'delete_published_posts'=> 'delete_published_jobsites',
		'read_private_posts'    => 'read_private_jobsites',
		'edit_private_posts'    => 'edit_private_jobsites',
		'delete_private_posts'  => 'delete_private_jobsites',
		'copy_posts'            => 'copy_jobsites',
	];

	return $args;
}


/*--------------------------------------------------------------
# Setup Advanced Custom Fields
--------------------------------------------------------------*/
add_action('acf/init', 'battleplan_add_jobsite_geo_acf_fields');
function battleplan_add_jobsite_geo_acf_fields() {
	$get_jobsite_geo = get_option('jobsite_geo');
	$media_library   = $get_jobsite_geo['media_library'] == 'limited' ? 'uploadedTo' : 'all';
	$default_state   = $get_jobsite_geo['default_state'] != '' ? $get_jobsite_geo['default_state'] : '';

	acf_add_local_field_group([
		'key'   => 'group_jobsite_details',
		'title' => 'Jobsite Details',
		'fields' => [
			[
				'key'          => 'field_jobsite_headline',
				'label'        => 'Project Headline',
				'name'         => 'jobsite_headline',
				'type'         => 'text',
				'required'     => 0,
				'instructions' => 'Written by AI with the description. Edit freely — shown as the H3 on the /service/ page.',
				'wrapper'      => ['width' => '60%', 'class' => '', 'id' => ''],
			],
			[
				'key'          => 'field_jobsite_link_phrase',
				'label'        => 'Service Link Phrase',
				'name'         => 'jobsite_link_phrase',
				'type'         => 'text',
				'required'     => 0,
				'instructions' => 'Words from the description linked to the service page. Must match the description exactly.',
				'wrapper'      => ['width' => '40%', 'class' => '', 'id' => ''],
			],
			[
				'key'           => 'field_jobsite_link_page',
				'label'         => 'Service Link Page',
				'name'          => 'jobsite_link_page',
				'type'          => 'post_object',
				'post_type'     => ['page'],
				'post_status'   => ['publish'],
				'return_format' => 'id',
				'multiple'      => 0,
				'allow_null'    => 1,
				'ui'            => 1,
				'required'      => 0,
				'instructions'  => 'The service page the link phrase points to. Picked by AI from the "Our Services" menu.',
			],
			[
				'key'          => 'field_jobsite_also_mentions',
				'label'        => 'Other Services Mentioned',
				'name'         => 'jobsite_also_mentions',
				'type'         => 'textarea',
				'rows'         => 2,
				'new_lines'    => '',
				'required'     => 0,
				'instructions' => 'One per line: service-slug | exact words from the description. Linked to that service\'s page in the same town, if one exists.',
			],
			[
				'key'            => 'field_date',
				'label'          => 'Date',
				'name'           => 'job_date',
				'type'           => 'date_picker',
				'required'       => 1,
				'wrapper'        => ['width' => '15%', 'class' => '', 'id' => ''],
				'display_format' => 'Y-m-d',
				'return_format'  => 'Y-m-d',
				'first_day'      => 0,
			],
			[
				'key'      => 'field_address',
				'label'    => 'Address',
				'name'     => 'address',
				'type'     => 'text',
				'required' => 1,
				'wrapper'  => ['width' => '45%', 'class' => '', 'id' => ''],
			],
			[
				'key'      => 'field_city',
				'label'    => 'City',
				'name'     => 'city',
				'type'     => 'text',
				'required' => 1,
				'wrapper'  => ['width' => '23%', 'class' => '', 'id' => ''],
			],
			[
				'key'           => 'field_state',
				'label'         => 'State',
				'name'          => 'state',
				'type'          => 'text',
				'required'      => 1,
				'default_value' => $default_state,
				'wrapper'       => ['width' => '7%', 'class' => '', 'id' => ''],
			],
			[
				'key'      => 'field_zip',
				'label'    => 'Zip Code',
				'name'     => 'zip',
				'type'     => 'text',
				'required' => 1,
				'wrapper'  => ['width' => '10%', 'class' => '', 'id' => ''],
			],
			[
				'key'          => 'field_photo_1',
				'label'        => 'Photo #1',
				'name'         => 'jobsite_photo_1',
				'type'         => 'image',
				'required'     => 0,
				'return_format'=> 'id',
				'library'      => $media_library,
				'preview_size' => 'third-s',
			],
			[
				'key'          => 'field_photo_2',
				'label'        => 'Photo #2',
				'name'         => 'jobsite_photo_2',
				'type'         => 'image',
				'required'     => 0,
				'return_format'=> 'id',
				'library'      => $media_library,
				'preview_size' => 'third-s',
			],
			[
				'key'          => 'field_photo_3',
				'label'        => 'Photo #3',
				'name'         => 'jobsite_photo_3',
				'type'         => 'image',
				'required'     => 0,
				'return_format'=> 'id',
				'library'      => $media_library,
				'preview_size' => 'third-s',
			],
			[
				'key'          => 'field_photo_4',
				'label'        => 'Photo #4',
				'name'         => 'jobsite_photo_4',
				'type'         => 'image',
				'required'     => 0,
				'return_format'=> 'id',
				'library'      => $media_library,
				'preview_size' => 'third-s',
			],
			[
				'key'      => 'field_caption_1',
				'label'    => 'Caption #1',
				'name'     => 'jobsite_photo_1_alt',
				'type'     => 'text',
				'required' => 0,
			],
			[
				'key'      => 'field_caption_2',
				'label'    => 'Caption #2',
				'name'     => 'jobsite_photo_2_alt',
				'type'     => 'text',
				'required' => 0,
			],
			[
				'key'      => 'field_caption_3',
				'label'    => 'Caption #3',
				'name'     => 'jobsite_photo_3_alt',
				'type'     => 'text',
				'required' => 0,
			],
			[
				'key'      => 'field_caption_4',
				'label'    => 'Caption #4',
				'name'     => 'jobsite_photo_4_alt',
				'type'     => 'text',
				'required' => 0,
			],
			[
				'key'          => 'field_priority_job',
				'label'        => 'Prioritize this job in listings.',
				'name'         => 'is_priority_job',
				'type'         => 'checkbox',
				'required'     => 0,
				'choices'      => ['1' => 'High Priority Job'],
				'default_value'=> [],
				'allow_custom' => 0,
				'save_custom'  => 0,
				'toggle'       => 0,
				'return_format'=> 'value',
			],
			[
				'key'          => 'field_review_link',
				'label'        => 'Link To Review',
				'name'         => 'review',
				'type'         => 'post_object',
				'required'     => 0,
				'post_type'    => ['testimonials'],
				'post_status'  => ['publish', 'draft'],
				'return_format'=> 'id',
				'multiple'     => 0,
				'allow_null'   => 1,
				'ui'           => 0,
			],
		],
		'location' => [
			[[ 'param' => 'post_type', 'operator' => '==', 'value' => 'jobsite_geo' ]],
		],
		'menu_order'          => 0,
		'position'            => 'normal',
		'style'               => 'default',
		'label_placement'     => 'top',
		'instruction_placement'=> 'label',
		'active'              => true,
		'show_in_rest'        => 0,
	]);
}

add_filter('acf/validate_value', function($valid, $value, $field, $input) {
	$caption_fields = [
		'field_caption_1' => 'field_photo_1',
		'field_caption_2' => 'field_photo_2',
		'field_caption_3' => 'field_photo_3',
		'field_caption_4' => 'field_photo_4',
	];

	if (!isset($caption_fields[$field['key']])) return $valid;

	$photo_key = $caption_fields[$field['key']];
	$photo_val = $_POST['acf'][$photo_key] ?? '';

	if ($photo_val && trim((string)$value) === '') {
		return 'Caption is required when a photo is provided.';
	}

	return $valid;
}, 10, 4);

add_action('add_attachment', function($attachment_id) {
	$post = get_post($attachment_id);
	if (!$post || $post->post_type !== 'attachment') return;

	$parent = (int) $post->post_parent;
	if (!$parent || get_post_type($parent) !== 'jobsite_geo') return;

	$taxonomy  = 'image-categories';
	$term_name = 'Jobsite GEO';
	$term      = term_exists($term_name, $taxonomy);
	if (!$term) $term = wp_insert_term($term_name, $taxonomy);

	if (!is_wp_error($term)) {
		wp_set_object_terms($attachment_id, (int)$term['term_id'], $taxonomy, true);
	}
});

add_action('admin_enqueue_scripts', function($hook) {
	if ($hook !== 'post.php' && $hook !== 'post-new.php') return;

	$screen = get_current_screen();
	if ($screen && $screen->post_type !== 'jobsite_geo') return;

	bp_enqueue_script( 'battleplan-jobsite-geo-admin', 'script-jobsite_geo-admin' );

	wp_localize_script('battleplan-jobsite-geo-admin', 'bpRotate', [
		'ajaxurl' => admin_url('admin-ajax.php'),
		'nonce'   => wp_create_nonce('bp_rotate_image'),
	]);

	wp_add_inline_script('battleplan-jobsite-geo-admin', '
		document.addEventListener("DOMContentLoaded", function() {

			// Move AI Description meta box to just below the Publish box
			var aiBox      = document.getElementById("bp_geo_ai_rewrite");
			var publishBox = document.getElementById("submitdiv");
			if (aiBox && publishBox && publishBox.parentNode) {
				publishBox.parentNode.insertBefore(aiBox, publishBox.nextSibling);
			}

			// Insert Customer First & Last Name label inside #titlewrap
			var titleWrap = document.getElementById("titlewrap");
			if (titleWrap) {
				var label = document.createElement("div");
				label.className = "jobsite_geo-title";
				label.textContent = "Jobsite Customer (First & Last Name)";
				titleWrap.insertBefore(label, titleWrap.firstChild);
			}

			// Insert prompts above the editor
			var contentWrap = document.getElementById("wp-content-wrap");
			if (contentWrap) {
				var prompts = document.createElement("div");
				prompts.className = "jobsite_geo-prompts";
				prompts.innerHTML =
					"<span>Why did the customer call?</span>" +
					"<span>What was the problem?</span>" +
					"<span>How did you fix it?</span>";
				contentWrap.parentNode.insertBefore(prompts, contentWrap);

				// Voice to text button — inserted at top of #wp-content-wrap (sits in padding-top space)
				var voiceBtn = document.createElement("button");
				voiceBtn.type      = "button";
				voiceBtn.id        = "bp-geo-voice-btn";
				voiceBtn.className = "button";
				voiceBtn.textContent = "Voice to Text";
				contentWrap.insertBefore(voiceBtn, contentWrap.firstChild);

				var SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
				if (SpeechRec) {
					var recognition = new SpeechRec();
					recognition.continuous      = true;
					recognition.interimResults  = false;
					recognition.lang            = "en-US";
					var listening = false;

					recognition.onresult = function(event) {
						var transcript = "";
						for (var i = event.resultIndex; i < event.results.length; i++) {
							if (event.results[i].isFinal) {
								transcript += event.results[i][0].transcript + " ";
							}
						}
						var editor = typeof tinymce !== "undefined" && tinymce.get("content");
						if (editor && !editor.isHidden()) {
							editor.insertContent(transcript);
						} else {
							var ta = document.getElementById("content");
							if (ta) {
								var pos = ta.selectionStart;
								ta.value = ta.value.slice(0, pos) + transcript + ta.value.slice(pos);
								ta.selectionStart = ta.selectionEnd = pos + transcript.length;
							}
						}
					};

					recognition.onerror = function() {
						voiceBtn.textContent = "Voice to Text";
						voiceBtn.classList.remove("bp-geo-voice-active");
						listening = false;
					};

					recognition.onend = function() {
						if (listening) recognition.start();
					};

					voiceBtn.addEventListener("click", function() {
						if (!listening) {
							recognition.start();
							listening = true;
							voiceBtn.textContent = "Stop Listening";
							voiceBtn.classList.add("bp-geo-voice-active");
						} else {
							recognition.stop();
							listening = false;
							voiceBtn.textContent = "Voice to Text";
							voiceBtn.classList.remove("bp-geo-voice-active");
						}
					});
				} else {
					voiceBtn.disabled = true;
					voiceBtn.title    = "Speech recognition not supported in this browser";
				}
			}

			// Confirm before removing a photo — on Update it is deleted from the media library
			// too. Capture phase so a "Cancel" stops the click before the ACF remove handler sees it.
			// (No apostrophes in this block: it sits inside a single-quoted PHP string.)
			document.addEventListener("click", function(e) {
				var btn = e.target.closest(".acf-field[data-name^=\"jobsite_photo_\"] a[data-name=\"remove\"]");
				if (!btn) return;
				if (!confirm("Delete this photo?\n\nWhen you click Update it will be permanently deleted from this jobsite and the media library, and the photos after it will move up a slot.")) {
					e.preventDefault();
					e.stopImmediatePropagation();
				}
			}, true);

		});
	');
});

add_action('wp_ajax_bp_rotate_image', function() {
	check_ajax_referer('bp_rotate_image', 'nonce');

	$attachment_id = (int) ($_POST['attachment_id'] ?? 0);
	if (!$attachment_id) wp_send_json_error('Missing attachment ID');

	$file = get_attached_file($attachment_id);
	if (!file_exists($file)) wp_send_json_error('File missing');

	$image = wp_get_image_editor($file);
	if (is_wp_error($image)) wp_send_json_error('Image editor error');

	$GLOBALS['bp_skip_exif_rotation'] = true;
	$image->rotate(-90);

	$saved = $image->save($file);
	if (is_wp_error($saved)) wp_send_json_error('Save failed');

	wp_update_attachment_metadata($attachment_id, wp_generate_attachment_metadata($attachment_id, $file));

	wp_send_json_success(['filename' => basename($file)]);
});


/*--------------------------------------------------------------
# Basic Site Setup
--------------------------------------------------------------*/

add_filter( 'body_class', function( $classes ) {
	if ( is_post_type_archive('jobsite_geo') || is_tax('jobsite_geo-service-areas') || is_tax('jobsite_geo-services') ) {
		$classes = str_replace(['sidebar-line', 'sidebar-right', 'sidebar-left'], 'sidebar-none', $classes);
		return array_merge( $classes, ['jobsite_geo'] );
	}
	return $classes;
}, 30);

add_action( 'pre_get_posts', 'battleplan_override_jobsite_query', 10 );
function battleplan_override_jobsite_query( $query ) {
	if (!is_admin() && $query->is_main_query()) {
		if ( is_post_type_archive('jobsite_geo') || is_tax('jobsite_geo-service-areas') || is_tax('jobsite_geo-services') ) {
			$query->set( 'post_type', 'jobsite_geo' );
			$query->set( 'posts_per_page', 30 );
			$query->set( 'meta_key', 'job_date' );
			$query->set( 'orderby', 'meta_value' );
			$query->set( 'order', 'DESC' );
		}
	}
}

add_filter('template_include', 'battleplan_jobsite_template');
function battleplan_jobsite_template($template) {
	if ( is_tax('jobsite_geo-service-areas') || is_tax('jobsite_geo-services') ) {
		$template = get_template_directory() . '/archive-jobsite_geo.php';
		// Match the site-wide SEO separator so these titles look consistent in SERPs.
		$sep = function_exists('bp_seo_sep') ? ' ' . bp_seo_sep() . ' ' : ' · ';
		$jobsite_term = get_queried_object();
		$GLOBALS['jobsite_geo-service'] = get_option('jobsite_geo')['default_service'];

		if ($jobsite_term) {
			$jobsite_service  = '';
			$jobsite_location = $jobsite_term->slug;

			if (is_tax('jobsite_geo-services')) {
				// Look up service-type and service-area directly from a tagged post —
				// avoids parsing the slug, which WordPress sanitizes and may alter.
				$sample = get_posts([
					'post_type'      => 'jobsite_geo',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'tax_query'      => [['taxonomy' => 'jobsite_geo-services', 'terms' => $jobsite_term->term_id]],
				]);
				if ($sample) {
					$type_terms = wp_get_post_terms($sample[0], 'jobsite_geo-service-types', ['fields' => 'slugs']);
					$area_terms = wp_get_post_terms($sample[0], 'jobsite_geo-service-areas', ['fields' => 'slugs']);
					if (!empty($type_terms)) $jobsite_service  = $type_terms[0];
					if (!empty($area_terms))  $jobsite_location = $area_terms[0];
				}

				if (strpos($jobsite_location, '--') !== false) {
					[$slug_service, $jobsite_location] = explode('--', $jobsite_location, 2);
					if (!$jobsite_service) $jobsite_service = $slug_service;
				}

				if ($jobsite_service) {
					$GLOBALS['jobsite_geo-service'] = bp_format_service($jobsite_service);
				}
			}

			$GLOBALS['jobsite_geo-city-state'] = bp_format_location($jobsite_location);
			$splitLoc = explode(', ', $GLOBALS['jobsite_geo-city-state']);
			$GLOBALS['jobsite_geo-city']  = $splitLoc[0];
			$GLOBALS['jobsite_geo-state'] = $splitLoc[1];
		}

		if ( is_tax('jobsite_geo-service-areas') || is_tax('jobsite_geo-services') ) {
			$GLOBALS['jobsite_geo-headline']   = $GLOBALS['jobsite_geo-service'] . ' in ' . $GLOBALS['jobsite_geo-city-state'];
			$GLOBALS['jobsite_geo-page_title'] = $GLOBALS['jobsite_geo-headline'] . $sep . get_bloginfo('name');

			$service_full = [
				"Air Conditioner Installation",
				"Heating Installation",
				"Air Conditioner Repair",
				"Heating Repair",
				"HVAC Maintenance",
				"Air Duct Cleaning",
				"Indoor Air Quality",
				"Plumbing Services",
			];
			$service_short = [
				"Recent air conditioner replacements in the " . $GLOBALS['jobsite_geo-city'] . " area.",
				$GLOBALS['jobsite_geo-city'] . " homes where we recently installed new heating equipment.",
				"We have recently repaired air conditioners for these " . $GLOBALS['jobsite_geo-city'] . " customers.",
				"Recent heating system repairs for customers living in " . $GLOBALS['jobsite_geo-city'] . ".",
				$GLOBALS['jobsite_geo-city'] . " customers that recently trusted us with their HVAC service.",
				"Homes in " . $GLOBALS['jobsite_geo-city'] . " where we recently cleaned and/or repaired air ducts.",
				"We've improved the indoor air quality for these " . $GLOBALS['jobsite_geo-city'] . " customers.",
				"Plumbing issues we have recently solved for " . $GLOBALS['jobsite_geo-city'] . " homes.",
			];

			$_meta_caption = $jobsite_term ? get_term_meta( $jobsite_term->term_id, 'bp_geo_map_caption', true ) : '';
			if ( $_meta_caption ) {
				$GLOBALS['jobsite_geo-map-caption'] = esc_html( bp_decode_text( $_meta_caption ) );
			} elseif (in_array($GLOBALS['jobsite_geo-service'], $service_full)) {
				$index = array_search($GLOBALS['jobsite_geo-service'], $service_full);
				$GLOBALS['jobsite_geo-map-caption'] = $service_short[$index];
			} else {
				$GLOBALS['jobsite_geo-map-caption'] = "Recent " . $GLOBALS['jobsite_geo-service'] . " in " . $GLOBALS['jobsite_geo-city'] . ", " . $GLOBALS['jobsite_geo-state'];
			}

			$plural = ( stripos($GLOBALS['jobsite_geo-service'], 'services') === false && stripos($GLOBALS['jobsite_geo-service'], 'maintenance') === false && stripos($GLOBALS['jobsite_geo-service'], 'air quality') === false ) ? 's' : '';

			$GLOBALS['jobsite_geo-bottom-headline'] = "Recent " . $GLOBALS['jobsite_geo-service'] . $plural . " In " . $GLOBALS['jobsite_geo-city'];

			$term_desc = get_term_meta( $jobsite_term->term_id, 'bp_geo_service_intro', true );
			if ( $term_desc ) {
				$GLOBALS['jobsite_geo-content']   = do_shortcode( wp_kses_post( bp_fix_entities( $term_desc ) ) );
				$GLOBALS['mapGrid']               = '3-2';
			} else {
				$GLOBALS['jobsite_geo-content'] = '';
				$GLOBALS['mapGrid']             = '1';
			}
			$GLOBALS['jobsite_geo-page_desc'] = bp_geo_meta_desc( $jobsite_term, $GLOBALS['jobsite_geo-service'], $GLOBALS['jobsite_geo-city-state'] );
			$GLOBALS['jobsite_geo-page_title'] = $GLOBALS['jobsite_geo-service'] . ' in ' . $GLOBALS['jobsite_geo-city'] . ', ' . $GLOBALS['jobsite_geo-state'] . $sep . get_bloginfo( 'name' );

		}

		add_filter('wpseo_title', function($title) {
			return !empty($GLOBALS['jobsite_geo-page_title']) ? $GLOBALS['jobsite_geo-page_title'] : $title;
		}, 20);

		add_filter('wpseo_metadesc', function($description) {
			return isset($GLOBALS['jobsite_geo-page_desc']) && $GLOBALS['jobsite_geo-page_desc'] !== '' ? $GLOBALS['jobsite_geo-page_desc'] : $description;
		}, 20);

		// The two filters above only fire while Yoast is active. With the framework SEO
		// module driving titles instead, these archives fell back to the raw term name —
		// "air-conditioner-repair--sunnyvale-tx • Admirable Air • Mesquite, TX" — even
		// though a properly formatted headline was already being built for the <h1>.
		// Priority 30 so this lands after bp_seo_document_title() at 20.
		add_filter('pre_get_document_title', function($title) {
			return !empty($GLOBALS['jobsite_geo-page_title']) ? $GLOBALS['jobsite_geo-page_title'] : $title;
		}, 30);

		add_filter('bp_seo_pre_description', function($description) {
			return !empty($GLOBALS['jobsite_geo-page_desc']) ? $GLOBALS['jobsite_geo-page_desc'] : $description;
		}, 20);
	}

	return $template;
}

// Rename files for jobsite geo images
add_filter('wp_handle_upload_prefilter', 'battleplan_handle_jobsite_geo_image_upload');
function battleplan_handle_jobsite_geo_image_upload($file) {
	$current_user = wp_get_current_user();
	$post   = null;
	$post_id = 0;

	if (isset($_REQUEST['post_id'])) {
		$post_id = (int) $_REQUEST['post_id'];
		$post    = get_post($post_id);
	}

	if (($post && $post->post_type === 'jobsite_geo') || in_array('bp_jobsite_geo_mgr', $current_user->roles, true) || in_array('bp_jobsite_geo', $current_user->roles, true)) {
		if ($post_id) $file['name'] = 'jobsite_geo-' . $post_id . '--' . $file['name'];
	}

	return $file;
}

// Remove empty service tags (both services and service-types)
add_action('save_post_jobsite_geo', 'bp_cleanup_empty_service_tags');
add_action('deleted_post', 'bp_cleanup_empty_service_tags');
function bp_cleanup_empty_service_tags() {
    $protected = class_exists('BP_Geo_Review',false) ? BP_Geo_Review::protectedTerms() : [];
	foreach (['jobsite_geo-services', 'jobsite_geo-service-types'] as $taxonomy) {
		$terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);
		if (is_wp_error($terms) || empty($terms)) continue;
		foreach ($terms as $term) {
			$count = get_posts([
				'post_type'      => 'jobsite_geo',
				'post_status'    => ['publish', 'draft', 'pending'],
				'tax_query'      => [['taxonomy' => $taxonomy, 'field' => 'term_id', 'terms' => $term->term_id]],
				'fields'         => 'ids',
				'posts_per_page' => 1,
			]);
			if (empty($count) && empty($protected[$taxonomy][$term->term_id])) wp_delete_term($term->term_id, $taxonomy);
		}
	}
}

/**
 * Rebuild jobsite_geo-services (combined terms) from jobsite_geo-service-types × jobsite_geo-service-areas.
 * Called on save and can be called manually for bulk migration.
 */
function bp_geo_sync_services_from_types( $post_id ) {
	$type_slugs = wp_get_post_terms( $post_id, 'jobsite_geo-service-types', ['fields' => 'slugs'] );
	$area_slugs = wp_get_post_terms( $post_id, 'jobsite_geo-service-areas', ['fields' => 'slugs'] );

	if ( is_wp_error($type_slugs) || is_wp_error($area_slugs) || empty($type_slugs) || empty($area_slugs) ) return;

    if (class_exists('BP_Geo_Review',false)) {
        foreach ($type_slugs as $type) foreach ($area_slugs as $area) {
            if (!BP_Geo_Review::guard($post_id,$type,$area)) return false;
        }
    }
	$service_slugs = [];
	foreach ( $type_slugs as $type ) {
		foreach ( $area_slugs as $area ) {
			$slug = $type . '--' . $area;
			if ( ! term_exists( $slug, 'jobsite_geo-services' ) ) {
				wp_insert_term( $slug, 'jobsite_geo-services' );
			}
			$service_slugs[] = $slug;
		}
	}

	$assigned = wp_set_post_terms( $post_id, $service_slugs, 'jobsite_geo-services', false );
    if (!is_wp_error($assigned) && class_exists('BP_Geo_Review',false)) BP_Geo_Review::clearHold($post_id,$service_slugs);
}

// Rebuild services when service-types or service-areas are changed on a manual save
add_action('save_post_jobsite_geo', function($post_id, $post, $update) {
	if ( wp_is_post_revision($post_id) || wp_is_post_autosave($post_id) ) return;
	if ( ! empty($GLOBALS['bp_jobsite_setup_running']) ) return; // AI flow handles its own assignment
	bp_geo_sync_services_from_types($post_id);
}, 25, 3);

add_filter('wpseo_schema_organization', function ($data) {
	$city = $GLOBALS['jobsite_geo-city'] ?? '';
	if (!$city) return $data;

	$parts = explode('-', sanitize_title($city));

	if (!empty($data['areaServed']) && is_array($data['areaServed'])) {
		$data['areaServed'] = array_values(array_filter(
			$data['areaServed'],
			function ($area) use ($parts) {
				if (empty($area['name'])) return false;
				$nameSlug = sanitize_title($area['name']);
				return isset($parts[0]) && strpos($nameSlug, $parts[0]) !== false;
			}
		));
	}

	return $data;
});


/*--------------------------------------------------------------
# Shortcodes
--------------------------------------------------------------*/

add_shortcode( 'get-jobsite', 'battleplan_getJobsiteCityState' );
function battleplan_getJobsiteCityState($atts, $content = null) {
	$a    = shortcode_atts(['type' => ''], $atts);
	$type = esc_attr($a['type']);

	if ( $type == 'city'  ) return trim($GLOBALS['jobsite_geo-city']);
	if ( $type == 'state' ) return trim($GLOBALS['jobsite_geo-state']);
}

add_shortcode( 'get-service', 'battleplan_getService' );
function battleplan_getService($atts, $content = null) {
	foreach ($atts as $key => $value) {
		if (sanitize_key($key) === sanitize_title($GLOBALS['jobsite_geo-service'])) return wp_kses_post($value);
	}
	return isset($atts['default']) ? wp_kses_post($atts['default']) : $GLOBALS['jobsite_geo-service'];
}


/*--------------------------------------------------------------
# Setup Re-directs
--------------------------------------------------------------*/

// Resolve the most-populated /service/{service--city-st}/ term for a given
// service-area slug. The '-'.$area suffix matches both the canonical
// double-dash slug and any legacy single-dash slug.
function bp_geo_best_service_for_area( $area_slug ) {
	$services = get_terms( [
		'taxonomy'   => 'jobsite_geo-services',
		'hide_empty' => true,
		'orderby'    => 'count',
		'order'      => 'DESC',
	] );
	if ( is_wp_error( $services ) ) return null;

	$suffix = '-' . $area_slug;
	foreach ( $services as $t ) {
		if ( substr( $t->slug, -strlen( $suffix ) ) === $suffix ) return $t;
	}
	return null;
}

// URL a city/area request should land on: its best service page, falling back
// to the jobsites archive.
function bp_geo_area_redirect_url( $area_slug ) {
	$service = bp_geo_best_service_for_area( $area_slug );
	if ( $service ) {
		$link = get_term_link( $service );
		if ( ! is_wp_error( $link ) ) return $link;
	}
	return get_post_type_archive_link( 'jobsite_geo' ) ?: home_url( '/' );
}

// Busiest /service/{service--city-st}/ page site-wide — the term with the most jobs on it.
// Used wherever a jobsite_geo element needs a generic "see more work" destination: sending
// people to /areas-we-serve/ (a list of towns) after they clicked View More under a project
// photo is not what that button promises, and the deepest service page is both the most
// populated and the one worth the internal link.
function bp_geo_top_service_url() {
	static $url = null;
	if ( $url !== null ) return $url;

	$url   = '';
	$terms = get_terms( [
		'taxonomy'   => 'jobsite_geo-services',
		'hide_empty' => true,
		'orderby'    => 'count',
		'order'      => 'DESC',
	] );
	foreach ( ( is_wp_error( $terms ) ? [] : (array) $terms ) as $t ) {
		$link = get_term_link( $t );
		if ( is_wp_error( $link ) ) continue;   // skip a term whose page won't resolve, take the next busiest
		$url = $link;
		break;
	}
	return $url;
}

// Cached list of jobsite_geo-service-areas slugs that look like 'city-…-st', longest first,
// so a multi-word city ('dripping-springs-tx') is matched before any shorter tail ('springs-tx').
function bp_geo_area_slugs_by_length() {
	static $slugs = null;
	if ( $slugs !== null ) return $slugs;

	$terms = get_terms( [ 'taxonomy' => 'jobsite_geo-service-areas', 'hide_empty' => false, 'fields' => 'slugs' ] );
	$slugs = [];
	foreach ( ( is_wp_error( $terms ) ? [] : (array) $terms ) as $slug ) {
		$slug  = strtolower( trim( (string) $slug ) );
		$parts = explode( '-', $slug );
		if ( count( $parts ) < 2 || strlen( end( $parts ) ) !== 2 ) continue;
		$slugs[] = $slug;
	}
	usort( $slugs, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
	return $slugs;
}

// WordPress collapses '--' to '-' in every term slug (sanitize_title runs on pre_term_slug, even for
// an explicit slug), so /service/ URLs are always single-dash. The canonical 'service--city-st' lives
// in the term NAME — parse that when it has the '--', the slug otherwise.
function bp_geo_service_term_key( $term ) {
	$name = strtolower( trim( (string) ( $term->name ?? '' ) ) );
	return strpos( $name, '--' ) !== false ? $name : (string) ( $term->slug ?? '' );
}

// Split a jobsite_geo-services term slug into {service, city, state}. Three tiers, because
// slug format varies by site age and this runs on the FRONT END, where the keyword module
// (and its equivalent parser) is not loaded:
//   1. canonical 'service--city-st'  — the '--' is unambiguous
//   2. legacy 'service-city-st'      — resolved against real service-area slugs, longest first
//   3. no matching area term         — assume the last segment is a 2-letter state and the one
//      before it is a single-word city. This is the only tier that can be wrong on a multi-word
//      city, but tier 2 already caught every multi-word city that has an area term. Without it,
//      a services term whose area term is missing parses as nothing and its page stays orphaned.
function bp_geo_parse_service_slug( $slug ) {
	$blank = [ 'service' => '', 'city' => '', 'state' => '' ];
	$slug  = strtolower( trim( (string) $slug ) );
	if ( $slug === '' ) return $blank;

	$build = function ( $service_slug, $city_words, $state ) use ( $blank ) {
		$service = trim( str_replace( '-', ' ', $service_slug ) );
		$city    = trim( implode( ' ', $city_words ) );
		$state   = strtolower( $state );
		return ( $service && $city && $state ) ? compact( 'service', 'city', 'state' ) : $blank;
	};

	// 1. Canonical double-dash.
	if ( strpos( $slug, '--' ) !== false ) {
		list( $service_slug, $location_slug ) = array_pad( explode( '--', $slug, 2 ), 2, '' );
		$words = array_values( array_filter( explode( '-', $location_slug ) ) );
		if ( ! $words ) return $blank;
		$state = array_pop( $words );
		return $build( $service_slug, $words, $state );
	}

	// 2. Legacy single-dash — strip a known 'city-…-st' suffix.
	foreach ( bp_geo_area_slugs_by_length() as $area ) {
		$suffix = '-' . $area;
		if ( substr( $slug, -strlen( $suffix ) ) !== $suffix ) continue;
		$service_slug = substr( $slug, 0, -strlen( $suffix ) );
		$loc_words    = explode( '-', $area );
		$state        = array_pop( $loc_words );
		$parsed       = $build( $service_slug, $loc_words, $state );
		if ( $parsed['service'] ) return $parsed;
	}

	// 3. No area term exists for this city — fall back to 'state is the last segment'.
	$words = array_values( array_filter( explode( '-', $slug ) ) );
	if ( count( $words ) < 3 ) return $blank;
	$state = array_pop( $words );
	if ( strlen( $state ) !== 2 ) return $blank;
	$city = array_pop( $words );
	return $build( implode( '-', $words ), [ $city ], $state );
}

// Cross-link the /service/ landing pages to each other. Without this each one is reachable
// only from the [get-service-areas] list — a single inbound link, which is why they sit
// unindexed. Renders two groups: other services in this town, and this service nearby.
function bp_geo_related_services_html( $current = null, $limit = 8 ) {
	if ( ! $current ) $current = get_queried_object();
	if ( ! $current || empty( $current->term_id ) ) return '';

	$terms = get_terms( [ 'taxonomy' => 'jobsite_geo-services', 'hide_empty' => true ] );
	if ( is_wp_error( $terms ) || count( $terms ) < 2 ) return '';

	$here = bp_geo_parse_service_slug( bp_geo_service_term_key( $current ) );
	if ( ! $here['service'] || ! $here['city'] ) return '';

	$same_service = $same_city = [];
	foreach ( $terms as $t ) {
		if ( (int) $t->term_id === (int) $current->term_id ) continue;
		$p = bp_geo_parse_service_slug( bp_geo_service_term_key( $t ) );
		if ( ! $p['service'] || ! $p['city'] ) continue;

		$link = get_term_link( $t );
		if ( is_wp_error( $link ) ) continue;

		$label = ucwords( $p['service'] ) . ' in ' . ucwords( $p['city'] ) . ', ' . strtoupper( $p['state'] );
		$li    = '<li><a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a></li>';

		if ( $p['city'] === $here['city'] && $p['state'] === $here['state'] ) {
			if ( count( $same_city ) < $limit ) $same_city[] = $li;
		} elseif ( $p['service'] === $here['service'] ) {
			if ( count( $same_service ) < $limit ) $same_service[] = $li;
		}
	}
	if ( ! $same_service && ! $same_city ) return '';

	$here_city = ucwords( $here['city'] ) . ', ' . strtoupper( $here['state'] );
	$out = '<div class="jobsite_geo-related">';
	if ( $same_city ) {
		$out .= '<h2>Other services in ' . esc_html( $here_city ) . '</h2><ul>' . implode( '', $same_city ) . '</ul>';
	}
	if ( $same_service ) {
		$out .= '<h2>' . esc_html( ucwords( $here['service'] ) ) . ' in nearby areas</h2><ul>' . implode( '', $same_service ) . '</ul>';
	}
	return $out . '</div>';
}

// The site's own service page for a service-type slug (e.g. /air-conditioner-repair/), matched on
// page slug at any depth. Sites whose page slug differs from the service-type slug map it with the
// bp_geo_service_page_url filter. '' when there is no such page — the caller then skips the link.
function bp_geo_service_page_url( $type_slug ) {
	static $cache = [];
	$type_slug = sanitize_title( (string) $type_slug );
	if ( $type_slug === '' ) return '';
	if ( isset( $cache[ $type_slug ] ) ) return $cache[ $type_slug ];

	$url  = '';
	$page = get_posts( [
		'post_type'      => 'page',
		'name'           => $type_slug,
		'post_status'    => 'publish',
		'posts_per_page' => 1,
		'fields'         => 'ids',
	] );
	if ( $page ) $url = get_permalink( $page[0] );

	return $cache[ $type_slug ] = (string) apply_filters( 'bp_geo_service_page_url', $url, $type_slug );
}

// The site's own service pages — the page children of any top-level menu item with "service" in its
// title (the "Our Services" dropdown), from every assigned menu location. [ page_id => title ]
function bp_geo_site_service_pages() {
	static $pages = null;
	if ( $pages !== null ) return $pages;

	$pages = [];
	foreach ( array_unique( array_filter( (array) get_nav_menu_locations() ) ) as $menu_id ) {
		$items = wp_get_nav_menu_items( $menu_id );
		if ( ! $items ) continue;
		$parents = [];
		foreach ( $items as $item ) {
			if ( ! (int) $item->menu_item_parent && stripos( $item->title, 'service' ) !== false ) $parents[ (int) $item->ID ] = true;
		}
		foreach ( $items as $item ) {
			if ( isset( $parents[ (int) $item->menu_item_parent ] ) && $item->object === 'page' && get_post_status( (int) $item->object_id ) === 'publish' ) {
				$pages[ (int) $item->object_id ] = wp_strip_all_tags( $item->title );
			}
		}
	}
	return $pages = (array) apply_filters( 'bp_geo_service_pages', $pages );
}

// "slug — Title" lines for the AI prompts.
function bp_geo_service_pages_prompt_str() {
	$lines = [];
	foreach ( bp_geo_site_service_pages() as $id => $title ) $lines[] = get_post_field( 'post_name', $id ) . ' — ' . $title;
	return $lines ? implode( "\n", $lines ) : '';
}

// AI-returned page slug → page ID, only if it is one of the site's service pages.
function bp_geo_service_page_id_from_slug( $slug ) {
	$slug = sanitize_title( (string) $slug );
	if ( $slug === '' ) return 0;
	foreach ( bp_geo_site_service_pages() as $id => $title ) {
		if ( get_post_field( 'post_name', $id ) === $slug ) return (int) $id;
	}
	return 0;
}

// Where a job's in-text service link points: the page the AI picked for it, else a page whose slug
// matches the job's service type.
function bp_geo_job_service_url( $post_id, $type_slug = '' ) {
	$page = (int) get_post_meta( $post_id, BP_GEO_FIELD_LINK_PAGE, true );
	if ( $page && get_post_status( $page ) === 'publish' ) return get_permalink( $page );
	return $type_slug ? bp_geo_service_page_url( $type_slug ) : '';
}

function bp_geo_contact_url() {
	$url = '';
	foreach ( [ 'contact-us', 'contact' ] as $path ) {
		$page = get_page_by_path( $path );
		if ( $page && $page->post_status === 'publish' ) { $url = get_permalink( $page ); break; }
	}
	return (string) apply_filters( 'bp_geo_contact_url', $url );
}

// Inspection / contact call-to-action shown after the project examples on /service/ pages.
function bp_geo_cta_html() {
	$service = $GLOBALS['jobsite_geo-service'] ?? '';
	$city    = $GLOBALS['jobsite_geo-city'] ?? '';
	$contact = bp_geo_contact_url();

	$headline = ( $service && $city && $service !== 'Recent Jobsites' )
		? 'Need ' . $service . ' in ' . $city . '?'
		: 'Want Results Like These at Your Home?';

	$out  = '<div class="jobsite_geo-cta">';
	$out .= '<h2>' . esc_html( $headline ) . '</h2>';
	$out .= '<p>Tell us what is going on and we will schedule a visit to inspect it, explain what we find, and give you a clear price before any work begins.</p>';
	if ( $contact ) $out .= '[btn link="' . esc_url( $contact ) . '" class="jobsite_geo-cta-btn"]Schedule an Inspection[/btn]';
	$out .= '<p class="jobsite_geo-cta-phone">Prefer to talk? Call <strong>[get-biz info="phone-link"]</strong></p>';
	$out .= '</div>';

	return apply_filters( 'bp_geo_cta_html', $out, $service, $city );
}

// Regex for a link phrase inside description HTML: case-insensitive, any run of whitespace between
// words, and straight/curly/entity apostrophes and quotes treated alike.
function bp_geo_phrase_regex( $phrase ) {
	$words = preg_split( '/\s+/u', trim( bp_decode_text( (string) $phrase ) ) );
	$words = array_filter( $words, 'strlen' );
	if ( ! $words ) return '';

	$parts = [];
	foreach ( $words as $w ) {
		$w = preg_quote( $w, '/' );
		$w = preg_replace( "/['’‘]/u", "(?:'|’|‘|&#8217;|&#8216;|&rsquo;|&lsquo;|&#039;)", $w );
		$w = preg_replace( '/["“”]/u', '(?:"|“|”|&#8220;|&#8221;|&ldquo;|&rdquo;|&quot;)', $w );
		$parts[] = $w;
	}
	return '/' . implode( '\s+', $parts ) . '/iu';
}

function bp_geo_find_phrase( $html, $phrase ) {
	$re = bp_geo_phrase_regex( $phrase );
	return $re !== '' && preg_match( $re, wp_strip_all_tags( (string) $html ) );
}

// Wrap the first occurrence of $phrase in $html with a link — text nodes only, never inside an
// existing <a>. Returns $html unchanged when the phrase isn't there.
function bp_geo_link_phrase( $html, $phrase, $url ) {
	$re = bp_geo_phrase_regex( $phrase );
	if ( $re === '' || ! $url ) return $html;

	$chunks = preg_split( '/(<[^>]+>)/', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE );
	$inLink = false;
	foreach ( $chunks as $i => $chunk ) {
		if ( $chunk === '' ) continue;
		if ( $chunk[0] === '<' ) {
			if ( preg_match( '/^<a\b/i', $chunk ) ) $inLink = true;
			elseif ( preg_match( '/^<\/a>/i', $chunk ) ) $inLink = false;
			continue;
		}
		if ( $inLink ) continue;
		$linked = preg_replace( $re, '<a href="' . esc_url( $url ) . '">$0</a>', $chunk, 1, $count );
		if ( $count ) {
			$chunks[ $i ] = $linked;
			return implode( '', $chunks );
		}
	}
	return $html;
}

// Backfill for jobs rewritten before headlines / link phrases existed. The /service/ template queues
// this for any listed job missing either; the card shows the old location label and no in-text link
// until it lands. Fills only what's missing, so a hand-edited headline or phrase is never replaced.
function bp_geo_generate_headline( $post_id ) {
	$post_id = (int) $post_id;
	if ( get_post_type( $post_id ) !== BP_GEO_CPT ) return new WP_Error( 'invalid_post', 'Not a jobsite_geo post.' );
	if ( ! defined( 'BP_ANTHROPIC_API_KEY' ) || empty( BP_ANTHROPIC_API_KEY ) ) return new WP_Error( 'no_api_key', 'BP_ANTHROPIC_API_KEY is not defined.' );

	$has_headline = (string) get_post_meta( $post_id, BP_GEO_FIELD_HEADLINE, true ) !== '';
	$has_phrase   = (string) get_post_meta( $post_id, BP_GEO_FIELD_LINK_PHRASE, true ) !== '';
	$has_mentions = trim( (string) get_post_meta( $post_id, BP_GEO_FIELD_MENTIONS, true ) ) !== '';
	$has_page     = ! bp_geo_site_service_pages() || (int) get_post_meta( $post_id, BP_GEO_FIELD_LINK_PAGE, true );
	if ( $has_headline && $has_phrase && $has_mentions && $has_page ) return '';

	$content     = get_post_field( 'post_content', $post_id );
	$description = trim( bp_decode_text( wp_strip_all_tags( $content ) ) );
	if ( $description === '' ) return new WP_Error( 'empty_content', 'Job has no description.' );

	$types     = wp_get_post_terms( $post_id, 'jobsite_geo-service-types', [ 'fields' => 'slugs' ] );
	$type_slug = ( ! is_wp_error( $types ) && $types ) ? $types[0] : '';
	$service   = $type_slug ? bp_format_service( $type_slug ) : '';
	$city      = (string) get_post_meta( $post_id, BP_GEO_FIELD_CITY, true );
	$state     = strtoupper( (string) get_post_meta( $post_id, BP_GEO_FIELD_STATE, true ) );
	$all_types = get_terms( [ 'taxonomy' => 'jobsite_geo-service-types', 'hide_empty' => false, 'fields' => 'slugs' ] );
	$types_str = ( ! is_wp_error( $all_types ) && $all_types ) ? implode( ', ', $all_types ) : 'No existing slugs.';

	$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
		'timeout' => 30,
		'headers' => [
			'Content-Type'      => 'application/json',
			'x-api-key'         => BP_ANTHROPIC_API_KEY,
			'anthropic-version' => '2023-06-01',
		],
		'body' => wp_json_encode( [
			'model'      => BP_GEO_AI_MODEL,
			'max_tokens' => 400,
			'messages'   => [ [ 'role' => 'user', 'content' => bp_geo_prompt_headline( $service, $city, $state, $description, $types_str, bp_geo_service_pages_prompt_str(), $has_phrase ? (string) get_post_meta( $post_id, BP_GEO_FIELD_LINK_PHRASE, true ) : '' ) ] ],
		] ),
	] );
	if ( is_wp_error( $response ) ) {
		error_log( "bp_geo_generate_headline: post={$post_id} " . $response->get_error_message() );
		return $response;
	}

	$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
	$status  = (int) wp_remote_retrieve_response_code( $response );
	if ( $status !== 200 ) {
		$msg = "Anthropic API error ({$status}): " . ( $decoded['error']['message'] ?? 'Unknown API error.' );
		error_log( "bp_geo_generate_headline: post={$post_id} {$msg}" );
		if ( function_exists( 'bp_ai_model_alert' ) ) bp_ai_model_alert( $status, $decoded, BP_GEO_AI_MODEL, 'Jobsite GEO headline' );
		return new WP_Error( 'api_error', $msg );
	}
	$text    = trim( $decoded['content'][0]['text'] ?? '' );
	$text    = preg_replace( '/^```(?:json)?\s*/i', '', $text );
	$text    = preg_replace( '/\s*```$/', '', $text );
	$parsed  = json_decode( $text, true );

	if ( ! is_array( $parsed ) ) {
		error_log( "bp_geo_generate_headline: post={$post_id} unparseable response: " . substr( $text, 0, 200 ) );
		return new WP_Error( 'parse_error', 'Could not parse JSON from API: ' . substr( $text, 0, 200 ) );
	}
	update_post_meta( $post_id, BP_GEO_FIELD_CARD_RAN, 1 );

	$headline = sanitize_text_field( bp_decode_text( $parsed['headline'] ?? '' ) );
	if ( ! $has_headline && $headline !== '' ) update_post_meta( $post_id, BP_GEO_FIELD_HEADLINE, $headline );

	$phrase = sanitize_text_field( bp_decode_text( $parsed['link_phrase'] ?? '' ) );
	if ( ! $has_phrase && $phrase !== '' && bp_geo_find_phrase( $content, $phrase ) ) update_post_meta( $post_id, BP_GEO_FIELD_LINK_PHRASE, $phrase );

	if ( ! $has_mentions ) update_post_meta( $post_id, BP_GEO_FIELD_MENTIONS, bp_geo_clean_mentions( $parsed['also_mentions'] ?? [], $content, $type_slug ) );

	if ( ! $has_page && ( $page = bp_geo_service_page_id_from_slug( $parsed['link_page'] ?? '' ) ) ) update_post_meta( $post_id, BP_GEO_FIELD_LINK_PAGE, $page );

	return $headline;
}

// AI also_mentions → stored text, one "service-slug | phrase" per line (editable as a plain textarea).
// Drops the job's own service, duplicates, and any phrase that isn't really in the description.
function bp_geo_clean_mentions( $mentions, $content, $own_type = '' ) {
	$lines = [];
	$seen  = [];
	foreach ( is_array( $mentions ) ? $mentions : [] as $m ) {
		$svc    = sanitize_title( (string) ( $m['service'] ?? '' ) );
		$phrase = trim( str_replace( '|', ' ', sanitize_text_field( bp_decode_text( (string) ( $m['phrase'] ?? '' ) ) ) ) );
		if ( $svc === '' || $phrase === '' || $svc === $own_type || isset( $seen[ $svc ] ) ) continue;
		if ( ! bp_geo_find_phrase( $content, $phrase ) ) continue;
		$seen[ $svc ] = true;
		$lines[]      = $svc . ' | ' . $phrase;
		if ( count( $lines ) >= 3 ) break;
	}
	return implode( "\n", $lines );
}

function bp_geo_parse_mentions( $raw ) {
	$out = [];
	foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
		$parts = array_map( 'trim', explode( '|', $line, 2 ) );
		if ( count( $parts ) !== 2 || $parts[0] === '' || $parts[1] === '' ) continue;
		$out[] = [ 'service' => sanitize_title( $parts[0] ), 'phrase' => $parts[1] ];
	}
	return $out;
}

// Other /service/ pages in the SAME town as $current: [ service-type slug => url ]. Only pages that
// exist (hide_empty), so a mention never points at — or implies — a page without real jobs behind it.
function bp_geo_town_service_urls( $current = null ) {
	static $cache = [];
	if ( ! $current ) $current = get_queried_object();
	if ( ! $current || empty( $current->term_id ) ) return [];
	if ( isset( $cache[ $current->term_id ] ) ) return $cache[ $current->term_id ];

	$here = bp_geo_parse_service_slug( bp_geo_service_term_key( $current ) );
	$urls = [];
	if ( $here['city'] ) {
		$terms = get_terms( [ 'taxonomy' => 'jobsite_geo-services', 'hide_empty' => true ] );
		foreach ( ( is_wp_error( $terms ) ? [] : $terms ) as $t ) {
			if ( (int) $t->term_id === (int) $current->term_id ) continue;
			$p = bp_geo_parse_service_slug( bp_geo_service_term_key( $t ) );
			if ( $p['city'] !== $here['city'] || $p['state'] !== $here['state'] ) continue;
			$link = get_term_link( $t );
			if ( ! is_wp_error( $link ) ) $urls[ sanitize_title( $p['service'] ) ] = $link;
		}
	}
	return $cache[ $current->term_id ] = $urls;
}

add_action( 'bp_geo_headline_cron', 'bp_geo_generate_headline' );

// Published jobs still missing card data. Returns [ ids to do (capped at $limit), total missing ].
function bp_geo_backfill_todo( $limit = 0 ) {
	$ids  = get_posts( [ 'post_type' => BP_GEO_CPT, 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids' ] );
	$todo = [];
	foreach ( $ids as $id ) {
		if ( get_post_meta( $id, BP_GEO_FIELD_CARD_RAN, true ) ) continue;
		if ( ! bp_geo_job_needs_card_data( $id ) ) continue;
		$todo[] = $id;
	}
	return [ $limit ? array_slice( $todo, 0, $limit ) : $todo, count( $todo ) ];
}

function bp_geo_job_needs_card_data( $id ) {
	return get_post_meta( $id, BP_GEO_FIELD_HEADLINE, true ) === ''
		|| get_post_meta( $id, BP_GEO_FIELD_LINK_PHRASE, true ) === ''
		|| ! metadata_exists( 'post', $id, BP_GEO_FIELD_MENTIONS )
		|| ( bp_geo_site_service_pages() && ! (int) get_post_meta( $id, BP_GEO_FIELD_LINK_PAGE, true ) );
}

// Run the backfill on $ids now. Rows for display + the service types that have no service page.
function bp_geo_backfill_run( array $ids ) {
	$rows   = [];
	$noPage = [];
	foreach ( $ids as $id ) {
		$res    = bp_geo_generate_headline( $id );
		$rows[] = [
			'id'       => $id,
			'job'      => get_the_title( $id ),
			'result'   => is_wp_error( $res ) ? 'ERROR: ' . $res->get_error_message() : 'ok',
			'headline' => (string) get_post_meta( $id, BP_GEO_FIELD_HEADLINE, true ),
			'phrase'   => (string) get_post_meta( $id, BP_GEO_FIELD_LINK_PHRASE, true ),
			'page'     => ( $p = (int) get_post_meta( $id, BP_GEO_FIELD_LINK_PAGE, true ) ) ? get_the_title( $p ) : '',
			'mentions' => str_replace( "\n", '; ', (string) get_post_meta( $id, BP_GEO_FIELD_MENTIONS, true ) ),
		];
		$types = wp_get_post_terms( $id, 'jobsite_geo-service-types', [ 'fields' => 'slugs' ] );
		$slug  = ( ! is_wp_error( $types ) && $types ) ? $types[0] : '';
		if ( ! bp_geo_job_service_url( $id, $slug ) ) $noPage[ $slug ?: '(no service type)' ] = true;
	}
	return [ $rows, array_keys( $noPage ) ];
}

function bp_geo_queue_headline( $post_id ) {
	if ( get_post_meta( $post_id, BP_GEO_FIELD_CARD_RAN, true ) ) return;
	if ( ! wp_next_scheduled( 'bp_geo_headline_cron', [ (int) $post_id ] ) ) {
		wp_schedule_single_event( time() + 30, 'bp_geo_headline_cron', [ (int) $post_id ] );
	}
}

// Meta description for a /service/ page: an AI summary of the jobs listed there + a fixed call to
// action. Until the summary exists (queued on first view), a clean templated sentence stands in.
define( 'BP_GEO_META_SUMMARY', 'bp_geo_meta_summary' );
define( 'BP_GEO_META_RAN', 'bp_geo_meta_summary_ran' );

function bp_geo_meta_desc_cta() {
	return (string) apply_filters( 'bp_geo_meta_desc_cta', 'Contact ' . bp_business_name() . ' to schedule an inspection.' );
}

function bp_geo_meta_desc( $term, $service, $city_state ) {
	$summary = ( $term && ! empty( $term->term_id ) ) ? trim( (string) get_term_meta( $term->term_id, BP_GEO_META_SUMMARY, true ) ) : '';
	if ( $summary === '' ) {
		if ( $term && ! empty( $term->term_id ) && $term->taxonomy === 'jobsite_geo-services' ) bp_geo_queue_meta_summary( $term->term_id );
		if ( ! $service || ! $city_state || $service === 'Recent Jobsites' ) return '';
		$summary = 'Explore recent ' . $service . ' projects in ' . $city_state . '.';
	}
	return $summary . ' ' . bp_geo_meta_desc_cta();
}

function bp_geo_generate_meta_summary( $term_id ) {
	$term_id = (int) $term_id;
	if ( ! defined( 'BP_ANTHROPIC_API_KEY' ) || empty( BP_ANTHROPIC_API_KEY ) ) return new WP_Error( 'no_api_key', 'BP_ANTHROPIC_API_KEY is not defined.' );
	$term = get_term( $term_id, 'jobsite_geo-services' );
	if ( ! $term || is_wp_error( $term ) ) return new WP_Error( 'invalid_term', 'Term not found.' );

	$parsed_slug = bp_geo_parse_service_slug( bp_geo_service_term_key( $term ) );
	if ( ! $parsed_slug['city'] ) return new WP_Error( 'bad_slug', 'Could not parse service/city from ' . $term->slug );
	$service = bp_format_service( sanitize_title( $parsed_slug['service'] ) );
	$city    = ucwords( $parsed_slug['city'] );
	$state   = strtoupper( $parsed_slug['state'] );

	$ids  = get_posts( [
		'post_type'   => BP_GEO_CPT,
		'post_status' => 'publish',
		'numberposts' => 8,
		'fields'      => 'ids',
		'tax_query'   => [ [ 'taxonomy' => 'jobsite_geo-services', 'terms' => $term_id ] ],
	] );
	$jobs = [];
	foreach ( $ids as $i => $id ) {
		$text = trim( preg_replace( '/\s+/', ' ', bp_decode_text( wp_strip_all_tags( get_post_field( 'post_content', $id ) ) ) ) );
		if ( $text !== '' ) $jobs[] = ( $i + 1 ) . '. ' . mb_substr( $text, 0, 700 );
	}
	if ( ! $jobs ) return new WP_Error( 'no_jobs', 'No published jobs with descriptions.' );

	$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
		'timeout' => 30,
		'headers' => [
			'Content-Type'      => 'application/json',
			'x-api-key'         => BP_ANTHROPIC_API_KEY,
			'anthropic-version' => '2023-06-01',
		],
		'body' => wp_json_encode( [
			'model'      => BP_GEO_AI_MODEL,
			'max_tokens' => 200,
			'messages'   => [ [ 'role' => 'user', 'content' => bp_geo_prompt_meta_summary( $service, $city, $state, implode( "\n\n", $jobs ) ) ] ],
		] ),
	] );
	if ( is_wp_error( $response ) ) {
		error_log( "bp_geo_generate_meta_summary: term={$term_id} " . $response->get_error_message() );
		return $response;
	}

	$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
	$status  = (int) wp_remote_retrieve_response_code( $response );
	if ( $status !== 200 ) {
		$msg = "Anthropic API error ({$status}): " . ( $decoded['error']['message'] ?? 'Unknown API error.' );
		error_log( "bp_geo_generate_meta_summary: term={$term_id} {$msg}" );
		if ( function_exists( 'bp_ai_model_alert' ) ) bp_ai_model_alert( $status, $decoded, BP_GEO_AI_MODEL, 'Jobsite GEO meta description' );
		return new WP_Error( 'api_error', $msg );
	}
	$text   = trim( $decoded['content'][0]['text'] ?? '' );
	$text   = preg_replace( '/^```(?:json)?\s*/i', '', $text );
	$text   = preg_replace( '/\s*```$/', '', $text );
	$parsed = json_decode( $text, true );
	update_term_meta( $term_id, BP_GEO_META_RAN, 1 );

	$summary = trim( sanitize_text_field( bp_decode_text( $parsed['summary'] ?? '' ) ) );
	if ( $summary === '' ) {
		error_log( "bp_geo_generate_meta_summary: term={$term_id} unparseable response: " . substr( $text, 0, 200 ) );
		return new WP_Error( 'parse_error', 'Could not parse JSON from API: ' . substr( $text, 0, 200 ) );
	}
	if ( ! preg_match( '/[.!?]$/', $summary ) ) $summary .= '.';
	update_term_meta( $term_id, BP_GEO_META_SUMMARY, $summary );
	return $summary;
}
add_action( 'bp_geo_meta_summary_cron', 'bp_geo_generate_meta_summary' );

function bp_geo_queue_meta_summary( $term_id ) {
	if ( get_term_meta( $term_id, BP_GEO_META_RAN, true ) ) return;
	if ( ! wp_next_scheduled( 'bp_geo_meta_summary_cron', [ (int) $term_id ] ) ) {
		wp_schedule_single_event( time() + 30, 'bp_geo_meta_summary_cron', [ (int) $term_id ] );
	}
}

// Legacy bare-city URLs (/plano-tx/) → straight to the best service page.
add_action('template_redirect', 'battleplan_jobsite_geo_intercept');
function battleplan_jobsite_geo_intercept() {
	$uri_path = strtok($_SERVER['REQUEST_URI'], '?');
	$uri_path = trim($uri_path, '/');

	if ($uri_path === '') return;

	$parts    = explode('/', $uri_path);
	$uri_slug = $parts[0] ?? '';

	if (!$uri_slug) return;

	$term = get_term_by('slug', $uri_slug, 'jobsite_geo-service-areas');
	if ($term && !is_wp_error($term)) {
		wp_safe_redirect(bp_geo_area_redirect_url($uri_slug), 301);
		exit;
	}
}

// /service-area/{city-st}/ archives don't target a specific service, so they
// shouldn't rank. 301 them to the best matching service page. (Sitemap
// exclusion + noindex for this taxonomy are already handled in functions.php
// and the housekeeping Yoast settings.)
add_action('template_redirect', function () {
	if ( ! is_tax( 'jobsite_geo-service-areas' ) ) return;

	$term = get_queried_object();
	if ( ! $term || is_wp_error( $term ) ) return;

	wp_safe_redirect( bp_geo_area_redirect_url( $term->slug ), 301 );
	exit;
}, 5);

// Most-populated /service/ term for a given service-type slug (matches the
// service half of the canonical service--city-st slug exactly).
function bp_geo_best_service_for_type( $type_slug ) {
	$services = get_terms( [
		'taxonomy'   => 'jobsite_geo-services',
		'hide_empty' => true,
		'orderby'    => 'count',
		'order'      => 'DESC',
	] );
	if ( is_wp_error( $services ) ) return null;

	foreach ( $services as $t ) {
		if ( explode( '--', bp_geo_service_term_key( $t ) )[0] === $type_slug ) return $t;
	}
	return null;
}

// /service-type/{service}/ archives are a service with no location — too vague
// to rank. 301 them to the best matching /service/{service--city-st}/ page.
add_action('template_redirect', function () {
	if ( ! is_tax( 'jobsite_geo-service-types' ) ) return;

	$term = get_queried_object();
	if ( ! $term || is_wp_error( $term ) ) return;

	$service = bp_geo_best_service_for_type( $term->slug );
	$url = ( $service && ! is_wp_error( get_term_link( $service ) ) )
		? get_term_link( $service )
		: ( get_post_type_archive_link( 'jobsite_geo' ) ?: home_url( '/' ) );

	wp_safe_redirect( $url, 301 );
	exit;
}, 5);

// /jobsites/{slug}/ singles are raw job records that only exist to feed the /service/ landing pages —
// they shouldn't rank or be landed on directly. 301 each to its own service+town page: the
// jobsite_geo-services term it's tagged with IS the canonical /service/{service--city-st}/ combo, so
// no guessing. Falls back to its city's best service page, then the archive. (The jobsite_geo
// noindex in includes-seo.php is the belt-and-suspenders if none of these resolve.)
add_action('template_redirect', function () {
	if ( ! is_singular( 'jobsite_geo' ) ) return;

	$id = get_queried_object_id();

	// Redirect EVERYONE, logged-in editors included — a jobsite single has no meaningful public
	// page (it only feeds the /service/ landing pages), so no one needs the bare view. Editing is
	// unaffected: it happens in wp-admin (post.php?action=edit), which template_redirect never fires on.

	// 1) the job's own service+town term (most-populated one if it carries more than one)
	$services = get_the_terms( $id, 'jobsite_geo-services' );
	if ( ! empty( $services ) && ! is_wp_error( $services ) ) {
		usort( $services, function ( $a, $b ) { return $b->count <=> $a->count; } );
		$link = get_term_link( $services[0] );
		if ( ! is_wp_error( $link ) ) { wp_safe_redirect( $link, 301 ); exit; }
	}

	// 2) fallback: best /service/ for the job's city (via its service-areas term)
	$areas = get_the_terms( $id, 'jobsite_geo-service-areas' );
	if ( ! empty( $areas ) && ! is_wp_error( $areas ) ) {
		wp_safe_redirect( bp_geo_area_redirect_url( $areas[0]->slug ), 301 );
		exit;
	}

	// 3) last resort: the jobsite archive
	wp_safe_redirect( get_post_type_archive_link( 'jobsite_geo' ) ?: home_url( '/' ), 301 );
	exit;
}, 5);


/*--------------------------------------------------------------
# Jobsite GEO Scoring System
--------------------------------------------------------------*/

function bp_jobsite_runtime_score($post_id, &$notes = []) {
	$points = 0;

	if (get_field('review', $post_id)) {
		$points += 25;
		$notes[] = '25-review';
	}

	if (get_field('is_priority_job', $post_id)) {
		$points += 25;
		$notes[] = '25-priority';
	}

	$desc = trim(strip_tags(get_post_field('post_content', $post_id)));
	$len  = strlen($desc);

	if ($len >= 300)      { $points += 15; $notes[] = '15-desc300+'; }
	elseif ($len >= 150)  { $points += 10; $notes[] = '10-desc150+'; }
	elseif ($len >= 75)   { $points += 5;  $notes[] = '5-desc75+'; }
	else                  { $points -= 10; $notes[] = '-10-descTooShort'; }

	$keywords = ['repair', 'replace', 'install', 'service', 'inspection', 'maintenance'];
	$kw_score = 0;
	foreach ($keywords as $kw) {
		if (stripos($desc, $kw) !== false) $kw_score += 2;
	}
	$kw_score = min($kw_score, 10);
	if ($kw_score > 0) $notes[] = "{$kw_score}-keywords";
	$points += $kw_score;

	$photo_points = 0;
	foreach (['jobsite_photo_1', 'jobsite_photo_2', 'jobsite_photo_3', 'jobsite_photo_4'] as $ph) {
		if (get_field($ph, $post_id)) $photo_points += 10;
	}
	if ($photo_points > 0) $notes[] = "{$photo_points}-photos";
	$points += $photo_points;

	$days = floor((time() - get_post_time('U', true, $post_id)) / DAY_IN_SECONDS);
	$age_bonus =
		($days <= 3  ? 50 :
		($days <= 7  ? 25 :
		($days <= 30 ? 10 : 0)));

	if ($age_bonus > 0) $notes[] = "{$age_bonus}-age({$days}days)";
	$points += $age_bonus;

	return $points;
}

add_filter('the_posts', function($posts, $query) {
	if (is_admin() || !$query->is_main_query()) return $posts;

	if (
		is_post_type_archive('jobsite_geo') ||
		is_tax('jobsite_geo-service-areas') ||
		is_tax('jobsite_geo-services')
	) {
		foreach ($posts as $p) {
			$notes = [];
			$score = bp_jobsite_runtime_score($p->ID, $notes);

			$p->bp_score         = $score;
			$p->bp_score_notes   = implode('; ', $notes);
			$p->bp_score_comment = '// ' . implode('; ', $notes);
		}

		usort($posts, function($a, $b) {
			return ($b->bp_score ?? 0) <=> ($a->bp_score ?? 0);
		});
	}

	return $posts;
}, 10, 2);


/*--------------------------------------------------------------
# Consolidated Jobsite Taxonomy Cleanup
# One sweep to bring a site up to date: refresh jobsite tags, then
# canonicalize + merge the three jobsite_geo taxonomies. Idempotent;
# honors $dry_run (no writes when true). New posts are generated in
# canonical form, so this is normally a one-time migration per site.
--------------------------------------------------------------*/

// Location-slug lookup (longest-first) built from all service-area terms.
// Maps both 'allen-tx' and city-only 'allen' → the canonical area slug 'allen-tx'.
function bp_geo_area_slug_map() {
	$areas = get_terms( [ 'taxonomy' => 'jobsite_geo-service-areas', 'hide_empty' => false ] );
	$map = [];
	if ( ! is_wp_error( $areas ) ) {
		foreach ( $areas as $at ) {
			$map[ $at->slug ] = $at->slug;
			$city_only = preg_replace( '/-[a-z]{2}$/', '', $at->slug );
			if ( $city_only !== $at->slug && ! isset( $map[ $city_only ] ) ) {
				$map[ $city_only ] = $at->slug;
			}
		}
	}
	uksort( $map, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
	return $map;
}

// Reduce any service slug to the canonical service--city-st, repairing a
// location that got doubled into the service half. Handles every observed
// form: clean (air-conditioner-repair--quitman-tx), single-dash legacy
// (air-conditioner-repair-quitman-tx), single-dash doubled
// (air-conditioner-repair-quitman-tx-quitman-tx), and double-dash doubled
// (air-conditioner-repair-quitman-tx--quitman-tx). The doubled-location
// strip runs for BOTH the legacy and double-dash paths.
function bp_geo_canonical_service_slug( $slug, $area_map ) {

	$base = null;
	$loc  = null;

	if ( strpos( $slug, '--' ) !== false ) {
		// Double-dash: service half is left of '--', location half is right.
		$parts = explode( '--', $slug, 2 );
		$base  = $parts[0];
		$loc   = isset( $area_map[ $parts[1] ] ) ? $area_map[ $parts[1] ] : $parts[1];
	} else {
		// Single-dash legacy: find the area suffix (longest match first).
		foreach ( $area_map as $needle => $full ) {
			$suffix = '-' . $needle;
			if ( substr( $slug, -strlen( $suffix ) ) === $suffix ) {
				$base = substr( $slug, 0, -strlen( $suffix ) );
				$loc  = $full;
				break;
			}
		}
		if ( $base === null ) return $slug; // service-only term, no location detected
	}

	// Strip every trailing copy of the location ('-city-st' or just '-city')
	// left clinging to the service half, so service-city-st[-city-st]…
	// collapses to a bare service. Guarded so the service half is never emptied.
	$city_only = preg_replace( '/-[a-z]{2}$/', '', $loc );
	$dups      = array_values( array_unique( array_filter( [ $loc, $city_only ] ) ) );
	$stripping = true;
	while ( $stripping ) {
		$stripping = false;
		foreach ( $dups as $dup ) {
			$suffix = '-' . $dup;
			if ( strlen( $base ) > strlen( $suffix ) && substr( $base, -strlen( $suffix ) ) === $suffix ) {
				$base      = substr( $base, 0, -strlen( $suffix ) );
				$stripping = true;
				break;
			}
		}
	}

	return $base . '--' . $loc;
}

// Canonical 'service--city-st' for a services term. Reads the name first (where the '--' survives),
// then the slug against the service-area terms, and finally — when no area term matches, which is
// what used to strand multi-word cities like bonita-springs-fl — the city/state fields on the term's
// own jobs. Returns the slug unchanged (no '--') when no location can be found.
function bp_geo_service_term_canonical( $term, $area_map ) {
	$key = bp_geo_service_term_key( $term );
	$c   = bp_geo_canonical_service_slug( $key, $area_map );
	if ( strpos( $c, '--' ) !== false ) return $c;

	$pid = get_posts( [
		'post_type'      => 'jobsite_geo',
		'post_status'    => 'any',
		'posts_per_page' => 1,
		'fields'         => 'ids',
		'tax_query'      => [ [ 'taxonomy' => 'jobsite_geo-services', 'field' => 'term_id', 'terms' => (int) $term->term_id ] ],
	] );
	if ( ! $pid ) return $c;
	$city  = sanitize_title( (string) get_post_meta( $pid[0], 'city', true ) );
	$state = bp_geo_normalize_state( (string) get_post_meta( $pid[0], 'state', true ) );
	if ( '' === $city || ! preg_match( '/^[a-z]{2}$/', (string) $state ) ) return $c;
	$loc = $city . '-' . $state;

	$c = bp_geo_canonical_service_slug( $term->slug, [ $loc => $loc, $city => $loc ] );
	return strpos( $c, '--' ) !== false ? $c : (string) $term->slug;
}

// Give every services term its 'service--city-st' NAME. Names only — never a slug, so no URL ever
// changes and nothing is merged or deleted (that stays in the manual Taxonomy Cleanup). New terms are
// created with the right name already; this catches legacy terms and anything a stray code path
// renames. A term whose canonical form would need a different slug (e.g. a doubled location) is left
// for the manual cleanup. Returns [ term_id => new name ].
function bp_geo_repair_service_names( $dry_run = false ) {
	$terms = get_terms( [ 'taxonomy' => 'jobsite_geo-services', 'hide_empty' => false ] );
	if ( is_wp_error( $terms ) || ! $terms ) return [];

	$area_map = bp_geo_area_slug_map();
	$fixed    = [];
	foreach ( $terms as $t ) {
		if ( strpos( $t->name, '--' ) !== false ) continue;
		$name = bp_geo_service_term_canonical( $t, $area_map );
		if ( strpos( $name, '--' ) === false || sanitize_title( $name ) !== $t->slug ) continue;
		if ( ! $dry_run ) wp_update_term( $t->term_id, 'jobsite_geo-services', [ 'name' => $name ] );
		$fixed[ $t->term_id ] = $name;
	}
	if ( $fixed && ! $dry_run ) error_log( 'bp_geo_repair_service_names: named ' . count( $fixed ) . ' services terms' );
	return $fixed;
}

// Run the name repair automatically: once per day on whatever request comes first. One get_terms()
// when there's nothing to fix.
add_action( 'init', function () {
	if ( ! taxonomy_exists( 'jobsite_geo-services' ) || get_transient( 'bp_geo_name_repair' ) ) return;
	set_transient( 'bp_geo_name_repair', 1, DAY_IN_SECONDS );
	bp_geo_repair_service_names();
}, 99 );

// Run the full taxonomy cleanup. Returns an array of result sections:
// [ ['title'=>, 'summary'=>, 'lines'=>[]], ... ]
function bp_geo_run_taxonomy_cleanup( $dry_run = true ) {

	$sections = [];

	/* ---- STEP 1: Refresh jobsite tags ---- */
	$jobsites = get_posts( [
		'post_type'      => 'jobsite_geo',
		'post_status'    => [ 'publish', 'draft', 'pending' ],
		'posts_per_page' => -1,
	] );
	@set_time_limit( max( 60, count( $jobsites ) * 2 ) );

	$refreshed = 0;
	$seeded    = 0;
	foreach ( $jobsites as $j ) {
		if ( ! $dry_run ) battleplan_saveJobsite( $j->ID, get_post( $j->ID ), true );

		// Seed service-types from existing services terms for un-migrated posts
		$existing_types = wp_get_post_terms( $j->ID, 'jobsite_geo-service-types', [ 'fields' => 'slugs' ] );
		if ( empty( $existing_types ) || is_wp_error( $existing_types ) ) {
			$services = wp_get_post_terms( $j->ID, 'jobsite_geo-services', [ 'fields' => 'slugs' ] );
			if ( ! is_wp_error( $services ) && $services ) {
				$type_slugs = [];
				foreach ( $services as $svc ) {
					$base = explode( '--', $svc, 2 )[0];
					if ( $base ) $type_slugs[] = $base;
				}
				$type_slugs = array_values( array_unique( $type_slugs ) );
				if ( $type_slugs ) {
					if ( ! $dry_run ) {
						foreach ( $type_slugs as $ts ) {
							if ( ! term_exists( $ts, 'jobsite_geo-service-types' ) ) wp_insert_term( $ts, 'jobsite_geo-service-types' );
						}
						wp_set_post_terms( $j->ID, $type_slugs, 'jobsite_geo-service-types', false );
					}
					$seeded++;
				}
			}
		}
		$refreshed++;
	}
	if ( ! $dry_run ) bp_cleanup_empty_service_tags();

	$sections[] = [
		'title'   => 'Refresh Jobsite Tags',
		'summary' => "{$refreshed} jobsites processed" . ( $seeded ? ", {$seeded} seeded with service-types" : '' ) . '.',
		'lines'   => [],
	];

	$area_map = bp_geo_area_slug_map();

	/* ---- STEP 2: Canonicalize jobsite_geo-services → service--city-st + merge ---- */
	$service_terms = get_terms( [ 'taxonomy' => 'jobsite_geo-services', 'hide_empty' => false ] );

	$lines   = [];
	$renamed = 0;
	$merged  = 0;
	if ( ! is_wp_error( $service_terms ) && $service_terms ) {

		$groups = [];
		foreach ( $service_terms as $t ) $groups[ bp_geo_service_term_canonical( $t, $area_map ) ][] = $t;

		foreach ( $groups as $canonical => $terms ) {

			// The slug can never hold '--' (WordPress collapses it), so the target slug is the
			// single-dash form and the '--' goes in the name. Comparing the slug to the '--' form
			// used to flag every term for a "rename" that never stuck.
			$want_slug = sanitize_title( $canonical );

			// Prefer the term already matching canonical as the keeper
			$keep = null;
			foreach ( $terms as $t ) if ( $t->slug === $want_slug ) { $keep = $t; break; }
			if ( ! $keep ) $keep = $terms[0];

			// No location could be found for this term: leave its name alone rather than
			// overwrite a good 'service--city-st' name with the single-dash slug.
			if ( strpos( $canonical, '--' ) !== false && ( $keep->slug !== $want_slug || $keep->name !== $canonical ) ) {
				if ( $keep->slug !== $want_slug ) {
					$lines[] = '<strong>RENAME</strong> [' . $keep->term_id . '] <code>' . esc_html( $keep->slug ) . '</code> → <code>' . esc_html( $want_slug ) . '</code> (URL changes)';
					if ( ! $dry_run ) wp_update_term( $keep->term_id, 'jobsite_geo-services', [ 'slug' => $want_slug, 'name' => $canonical ] );
				} else {
					$lines[] = '<strong>NAME</strong> [' . $keep->term_id . '] <code>' . esc_html( $keep->name ) . '</code> → <code>' . esc_html( $canonical ) . '</code> (URL unchanged)';
					if ( ! $dry_run ) wp_update_term( $keep->term_id, 'jobsite_geo-services', [ 'name' => $canonical ] );
				}
				$renamed++;
			}

			foreach ( $terms as $t ) {
				if ( $t->term_id === $keep->term_id ) continue;
				$lines[] = '<strong>MERGE</strong> [' . $t->term_id . '] <code>' . esc_html( $t->slug ) . '</code> → <code>' . esc_html( $canonical ) . '</code>';
				if ( ! $dry_run ) {
					$pids = get_posts( [
						'post_type' => 'any', 'posts_per_page' => -1, 'fields' => 'ids',
						'tax_query' => [ [ 'taxonomy' => 'jobsite_geo-services', 'field' => 'term_id', 'terms' => $t->term_id ] ],
					] );
					foreach ( $pids as $pid ) wp_set_post_terms( $pid, [ $keep->term_id ], 'jobsite_geo-services', true );
					wp_delete_term( $t->term_id, 'jobsite_geo-services' );
				}
				$merged++;
			}
		}
	}
	$sections[] = [
		'title'   => 'Service Slugs (canonical service--city-st + merge)',
		'summary' => "{$renamed} renamed, {$merged} merged.",
		'lines'   => $lines,
	];

	/* ---- STEP 3: Strip embedded location from jobsite_geo-service-types + merge ---- */
	$type_terms = get_terms( [ 'taxonomy' => 'jobsite_geo-service-types', 'hide_empty' => false ] );

	// Strip EVERY trailing area suffix (service types carry no location, and a
	// doubled one like air-conditioner-repair-quitman-tx-quitman-tx must lose both).
	$strip_area = function ( $slug ) use ( $area_map ) {
		$stripping = true;
		while ( $stripping ) {
			$stripping = false;
			foreach ( $area_map as $needle => $full ) {
				$suffix = '-' . $needle;
				if ( strlen( $slug ) > strlen( $suffix ) && substr( $slug, -strlen( $suffix ) ) === $suffix ) {
					$slug      = substr( $slug, 0, -strlen( $suffix ) );
					$stripping = true;
					break;
				}
			}
		}
		return $slug;
	};

	$lines     = [];
	$st_merged = 0;
	if ( ! is_wp_error( $type_terms ) && $type_terms ) {

		$groups = [];
		foreach ( $type_terms as $t ) $groups[ $strip_area( $t->slug ) ][] = $t;

		foreach ( $groups as $canonical => $terms ) {

			$geo_terms = array_filter( $terms, function ( $t ) use ( $canonical ) { return $t->slug !== $canonical; } );
			if ( empty( $geo_terms ) ) continue;

			$keep = get_term_by( 'slug', $canonical, 'jobsite_geo-service-types' );
			if ( ! $keep ) {
				$lines[] = '<strong>CREATE</strong> <code>' . esc_html( $canonical ) . '</code>';
				if ( ! $dry_run ) {
					$ins = wp_insert_term( $canonical, 'jobsite_geo-service-types', [ 'slug' => $canonical, 'name' => $canonical ] );
					if ( ! is_wp_error( $ins ) ) $keep = get_term( $ins['term_id'], 'jobsite_geo-service-types' );
				}
			}

			foreach ( $geo_terms as $g ) {
				$lines[] = '<strong>MERGE</strong> <code>' . esc_html( $g->slug ) . '</code> → <code>' . esc_html( $canonical ) . '</code>';
				if ( ! $dry_run && $keep ) {
					$pids = get_posts( [
						'post_type' => 'any', 'posts_per_page' => -1, 'fields' => 'ids',
						'tax_query' => [ [ 'taxonomy' => 'jobsite_geo-service-types', 'field' => 'term_id', 'terms' => $g->term_id ] ],
					] );
					foreach ( $pids as $pid ) wp_set_post_terms( $pid, [ $keep->term_id ], 'jobsite_geo-service-types', true );
					wp_delete_term( $g->term_id, 'jobsite_geo-service-types' );
				}
				$st_merged++;
			}
		}
	}
	$sections[] = [
		'title'   => 'Service Types (strip location + merge)',
		'summary' => "{$st_merged} merged.",
		'lines'   => $lines,
	];

	/* ---- STEP 4: Service-area term names = slug ---- */
	$area_terms = get_terms( [ 'taxonomy' => 'jobsite_geo-service-areas', 'hide_empty' => false ] );
	$lines      = [];
	$sa_updated = 0;
	if ( ! is_wp_error( $area_terms ) ) {
		foreach ( $area_terms as $t ) {
			if ( $t->name === $t->slug ) continue;
			$lines[] = '<code>' . esc_html( $t->name ) . '</code> → <code>' . esc_html( $t->slug ) . '</code>';
			if ( ! $dry_run ) wp_update_term( $t->term_id, 'jobsite_geo-service-areas', [ 'name' => $t->slug ] );
			$sa_updated++;
		}
	}
	$sections[] = [
		'title'   => 'Service Area Names (name = slug)',
		'summary' => "{$sa_updated} updated.",
		'lines'   => $lines,
	];

	return $sections;
}


/*--------------------------------------------------------------
# AI Integration
--------------------------------------------------------------*/

/*
 * TABLE OF CONTENTS
 * ---------------------------------------------------------
 * # Constants & Config
 * # Auto-trigger on first publish
 * # Manual "Re-run AI" button in post editor
 * # Core rewrite function
 * # Anthropic API call
 * # State name normalizer
 * # Taxonomy helper (match or create term)
 * ---------------------------------------------------------
 */


// ---------------------------------------------------------
// # Constants & Config
// ---------------------------------------------------------

// Store your Anthropic API key in wp-config.php:
// define( 'BP_ANTHROPIC_API_KEY', 'sk-ant-...' );

define( 'BP_GEO_AI_MODEL',       'claude-sonnet-4-6' ); // was claude-sonnet-4-20250514 (now 404s — retired)
define( 'BP_GEO_AI_MAX_TOKENS',  4096 ); // 1024 was too low: long rewrites truncated before service_category, orphaning the post
define( 'BP_GEO_FIELD_ORIGINAL', 'bp_geo_original_description' ); // client's raw text, saved once on first publish
define( 'BP_GEO_FIELD_AI_RAN',   'bp_geo_ai_ran' );               // timestamp of last AI run
define( 'BP_GEO_TAXONOMY',       'jobsite_geo-services' );
define( 'BP_GEO_CPT',            'jobsite_geo' );

// Meta field keys used by your Jobsite GEO posts
define( 'BP_GEO_FIELD_ADDRESS',  'address' );
define( 'BP_GEO_FIELD_CITY',     'city' );
define( 'BP_GEO_FIELD_STATE',    'state' );
define( 'BP_GEO_FIELD_ZIP',      'zip' );
define( 'BP_GEO_FIELD_JOB_DATE', 'job_date' );
define( 'BP_GEO_FIELD_HEADLINE', 'jobsite_headline' );
define( 'BP_GEO_FIELD_LINK_PHRASE', 'jobsite_link_phrase' );
define( 'BP_GEO_FIELD_MENTIONS', 'jobsite_also_mentions' );
define( 'BP_GEO_FIELD_LINK_PAGE', 'jobsite_link_page' );
define( 'BP_GEO_FIELD_CARD_RAN', 'bp_geo_card_meta_ran_v2' );         // backfill attempted — stops re-queueing every view (v2: + link page)


// ---------------------------------------------------------
// # Required-field validation — block publish if fields are missing
// ---------------------------------------------------------

// Fires at priority 20, after ACF has saved fields (priority 10 on save_post).
// Must hook save_post (not save_post_jobsite_geo) because save_post_{type} fires
// BEFORE save_post, meaning ACF hasn't written anything yet when save_post_{type} runs.
add_action( 'save_post', 'bp_geo_validate_required_fields', 20, 3 );

function bp_geo_validate_required_fields( $post_id, $post, $update ) {
	if ( $post->post_type !== 'jobsite_geo' ) return;
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
	if ( wp_is_post_revision( $post_id ) ) return;
	if ( $post->post_status !== 'publish' ) return;
	if ( ! empty( $GLOBALS['bp_geo_validation_running'] ) ) return;
	// Skip during a programmatic ingest (Company Cam cron, etc.): the importer
	// inserts the post as publish and writes the ACF fields immediately AFTER, so a
	// publish-time check here false-trips on empty city/state — and its exit would
	// abort the importer mid-loop, killing the whole cron run. (Matches the guard
	// already used by battleplan_saveJobsite and bp_geo_ai_on_first_publish.)
	if ( ! empty( $GLOBALS['bp_jobsite_setup_running'] ) ) return;
	// Never redirect+exit during a REST API request — would kill the response mid-send
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) return;

	$required = [
		'City'  => trim( (string) get_post_meta( $post_id, BP_GEO_FIELD_CITY,  true ) ),
		'State' => trim( (string) get_post_meta( $post_id, BP_GEO_FIELD_STATE, true ) ),
	];

	$missing = array_keys( array_filter( $required, fn( $v ) => $v === '' ) );

	if ( empty( $missing ) ) return;

	// Revert to draft directly in DB — avoids triggering save_post recursion
	global $wpdb;
	$GLOBALS['bp_geo_validation_running'] = true;
	$wpdb->update( $wpdb->posts, [ 'post_status' => 'draft' ], [ 'ID' => $post_id ] );
	clean_post_cache( $post_id );
	unset( $GLOBALS['bp_geo_validation_running'] );

	set_transient(
		'bp_geo_required_' . get_current_user_id(),
		implode( ', ', $missing ),
		60
	);

	wp_safe_redirect( add_query_arg(
		[ 'post' => $post_id, 'action' => 'edit' ],
		admin_url( 'post.php' )
	) );
	exit;
}

add_action( 'admin_notices', 'bp_geo_show_required_notice' );

function bp_geo_show_required_notice() {
	$screen = get_current_screen();
	if ( ! $screen || $screen->base !== 'post' ) return;

	$uid = get_current_user_id();
	$msg = get_transient( 'bp_geo_required_' . $uid );
	if ( ! $msg ) return;

	delete_transient( 'bp_geo_required_' . $uid );
	echo '<div class="notice notice-error is-dismissible"><p>'
		. '<strong>Jobsite GEO:</strong> The following required fields must be filled in before publishing: <strong>'
		. esc_html( $msg )
		. '</strong>. The post has been saved as a draft.</p></div>';
}


// ---------------------------------------------------------
// # Auto-trigger on first publish
// ---------------------------------------------------------

// Auto-trigger fires on save_post at priority 99 so ACF fields are already saved
add_action( 'save_post', 'bp_geo_ai_on_first_publish', 99, 3 );

function bp_geo_ai_on_first_publish( $post_id, $post, $update ) {
	if ( $post->post_type !== BP_GEO_CPT ) return;
	if ( $post->post_status !== 'publish' ) return;

	// Only auto-run once per post — this is the sole guard against re-running on updates
	if ( get_post_meta( $post_id, BP_GEO_FIELD_AI_RAN, true ) ) return;

	// Don't run during our own wp_update_post call
	if ( ! empty( $GLOBALS['bp_jobsite_setup_running'] ) ) return;

	error_log( 'bp_geo_ai_on_first_publish: firing for post ' . $post_id );
	bp_geo_run_ai_rewrite( $post_id );
}


// Deferred AI rewrite for INGESTED posts (Housecall Pro / Company Cam). Those
// publish with bp_jobsite_setup_running held high through the whole ingest, so
// bp_geo_ai_on_first_publish is skipped and they'd otherwise sit with the raw
// description and no service-type/service term (= no /service/ page). The
// importer + the nightly reconciliation sweep schedule this single event; it
// runs the same rewrite, which also assigns the taxonomy terms that seed the page.
add_action( 'bp_geo_ai_rewrite_cron', 'bp_geo_ai_rewrite_cron_handler' );

function bp_geo_ai_rewrite_cron_handler( $post_id ) {
	$post_id = (int) $post_id;
	if ( get_post_type( $post_id ) !== BP_GEO_CPT ) return;
	if ( get_post_status( $post_id ) !== 'publish' ) return;
	if ( get_post_meta( $post_id, BP_GEO_FIELD_AI_RAN, true ) ) return; // already rewritten
	bp_geo_run_ai_rewrite( $post_id );
}


// ---------------------------------------------------------
// # Manual "Re-run AI" button in post editor
// ---------------------------------------------------------

add_action( 'add_meta_boxes', 'bp_geo_ai_meta_box' );

function bp_geo_ai_meta_box() {
	add_meta_box(
		'bp_geo_ai_rewrite',
		'AI Description',
		'bp_geo_ai_meta_box_html',
		BP_GEO_CPT,
		'side',
		'low'
	);
}

function bp_geo_ai_meta_box_html( $post ) {
	$original = get_post_meta( $post->ID, BP_GEO_FIELD_ORIGINAL, true );
	$ai_ran   = get_post_meta( $post->ID, BP_GEO_FIELD_AI_RAN, true );
	$nonce    = wp_create_nonce( 'bp_geo_ai_rewrite_nonce' );
	?>
	<p style="margin-bottom:8px;">
		<?php if ( $ai_ran ) : ?>
			<span style="color:#2e7d32;">&#10003; AI last ran: <?php echo esc_html( $ai_ran ); ?></span>
		<?php else : ?>
			<span style="color:#999;">AI has not run on this post yet.</span>
		<?php endif; ?>
	</p>

	<?php if ( $original ) : ?>
		<div style="font-size:12px;color:#555;margin-bottom:10px;padding:8px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:3px;">
			<strong>Original (client text):</strong><br><br>
			<?php echo esc_html( $original ); ?>
		</div>
	<?php endif; ?>

	<button type="button"
	        class="button button-primary"
	        id="bp-geo-run-ai"
	        data-post-id="<?php echo esc_attr( $post->ID ); ?>"
	        data-nonce="<?php echo esc_attr( $nonce ); ?>"
	        style="width:100%;">
		AI Rewrite
	</button>
	<p style="font-size:11px;color:#888;margin-top:5px;">
		<?php if ( $ai_ran ) : ?>
			Re-running will overwrite current post content and photo captions with a fresh AI rewrite.<br>The original client text is always preserved above.
		<?php else : ?>
			Runs automatically on first publish. Use this button to run manually or re-run after editing.
		<?php endif; ?>
	</p>

	<div id="bp-geo-ai-status" style="margin-top:8px;font-size:12px;"></div>

	<script>
	(function(){
		document.getElementById('bp-geo-run-ai').addEventListener('click', function(){
			var btn    = this;
			var status = document.getElementById('bp-geo-ai-status');
			btn.disabled    = true;
			btn.textContent = 'Running...';
			status.textContent = '';

			fetch(ajaxurl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({
					action:  'bp_geo_run_ai_rewrite',
					post_id: btn.dataset.postId,
					nonce:   btn.dataset.nonce
				})
			})
			.then(r => r.json())
			.then(function(data){
				if (data.success) {
					var slots = (data.data.photos || []).slice(), total = slots.length, failed = 0;
					status.style.color = '#2e7d32';

					(function next(){
						var slot = slots.shift();
						if (!slot) {
							status.textContent = '✓ ' + data.data.message
								+ (total ? ' · ' + (total - failed) + ' of ' + total + ' captions rewritten' : '') + ' — reloading...';
							setTimeout(function(){ location.reload(); }, 1500);
							return;
						}
						status.textContent = '✓ Description rewritten. Rewriting photo captions (' + (total - slots.length) + ' of ' + total + ')...';
						fetch(ajaxurl, {
							method: 'POST',
							headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
							body: new URLSearchParams({
								action:  'bp_geo_recaption',
								post_id: btn.dataset.postId,
								slot:    slot,
								nonce:   btn.dataset.nonce
							})
						})
						.then(r => r.json())
						.then(function(c){ if (!c.success) failed++; next(); })
						.catch(function(){ failed++; next(); });
					})();
				} else {
					status.style.color  = '#c62828';
					status.textContent  = '✗ ' + (data.data || 'Unknown error');
					btn.textContent     = 'AI Rewrite';
					btn.disabled        = false;
				}
			})
			.catch(function(err){
				status.style.color = '#c62828';
				status.textContent = '✗ Request failed.';
				btn.disabled       = false;
				btn.textContent    = 'AI Rewrite';
			});
		});
	})();
	</script>
	<?php
}

// Remove taxonomy meta boxes from sidebar (AI assigns these automatically)
add_action('add_meta_boxes_jobsite_geo', function() {
	remove_meta_box('tagsdiv-jobsite_geo-service-types', 'jobsite_geo', 'side');
	remove_meta_box('tagsdiv-jobsite_geo-service-areas', 'jobsite_geo', 'side');
	remove_meta_box('tagsdiv-jobsite_geo-services',      'jobsite_geo', 'side');
});

// Display taxonomy terms below the permalink, with inline edit for Service Type and Service Area
add_action('edit_form_after_title', function($post) {
	if ($post->post_type !== 'jobsite_geo') return;

	$type_terms = wp_get_post_terms($post->ID, 'jobsite_geo-service-types', ['fields' => 'slugs']);
	$area_terms = wp_get_post_terms($post->ID, 'jobsite_geo-service-areas', ['fields' => 'slugs']);
	$svc_terms  = wp_get_post_terms($post->ID, 'jobsite_geo-services',      ['fields' => 'slugs']);

	$type         = (!is_wp_error($type_terms) && !empty($type_terms)) ? implode(', ', $type_terms) : '—';
	$area         = (!is_wp_error($area_terms) && !empty($area_terms)) ? implode(', ', $area_terms) : '—';
	$svc          = (!is_wp_error($svc_terms)  && !empty($svc_terms))  ? implode(', ', $svc_terms)  : '—';
	$all_types    = get_terms(['taxonomy' => 'jobsite_geo-service-types', 'hide_empty' => false]);
	$all_areas    = get_terms(['taxonomy' => 'jobsite_geo-service-areas', 'hide_empty' => false]);
	$type_nonce   = wp_create_nonce('bp_geo_update_service_type');
	$area_nonce   = wp_create_nonce('bp_geo_update_service_area');
	$current_type = (!is_wp_error($type_terms) && !empty($type_terms)) ? $type_terms[0] : '';
	$current_area = (!is_wp_error($area_terms) && !empty($area_terms)) ? $area_terms[0] : '';
	$btn_style    = 'font-size:11px;padding:0 6px;line-height:1.8;';
	$btn_ok_style = 'font-size:11px;padding:0 8px;line-height:1.8;';
	$sel_style    = 'font-size:13px;';
	?>
	<div id="bp-geo-taxonomy-info">

		<div><strong style="display:inline-block;width:100px;">Service Page:</strong> <span id="bp-geo-svc-display"><?php echo esc_html($svc); ?></span></div>

		<div>
			<strong style="display:inline-block;width:100px;">Service Type:</strong>
			<span id="bp-geo-type-display"><?php echo esc_html($type); ?></span>
			&nbsp;
			<button type="button" class="button button-small" id="bp-geo-edit-type-btn" style="<?php echo $btn_style; ?>">Edit</button>
			<span id="bp-geo-edit-type-wrap" style="display:none;">
				<select id="bp-geo-type-select" style="<?php echo $sel_style; ?>">
					<?php if (!is_wp_error($all_types)) foreach ($all_types as $t) : ?>
						<option value="<?php echo esc_attr($t->slug); ?>" <?php selected($t->slug, $current_type); ?>><?php echo esc_html($t->slug); ?></option>
					<?php endforeach; ?>
				</select>
				&nbsp;
				<button type="button" class="button button-primary button-small" id="bp-geo-type-ok" style="<?php echo $btn_ok_style; ?>">OK</button>
				<button type="button" class="button button-small" id="bp-geo-type-cancel" style="<?php echo $btn_style; ?>">Cancel</button>
				<span id="bp-geo-type-status" style="margin-left:8px;font-size:12px;"></span>
			</span>
		</div>

		<div>
			<strong style="display:inline-block;width:100px;">Service Area:</strong>
			<span id="bp-geo-area-display"><?php echo esc_html($area); ?></span>
			&nbsp;
			<button type="button" class="button button-small" id="bp-geo-edit-area-btn" style="<?php echo $btn_style; ?>">Edit</button>
			<span id="bp-geo-edit-area-wrap" style="display:none;">
				<select id="bp-geo-area-select" style="<?php echo $sel_style; ?>">
					<?php if (!is_wp_error($all_areas)) foreach ($all_areas as $a) : ?>
						<option value="<?php echo esc_attr($a->slug); ?>" <?php selected($a->slug, $current_area); ?>><?php echo esc_html($a->slug); ?></option>
					<?php endforeach; ?>
				</select>
				&nbsp;
				<button type="button" class="button button-primary button-small" id="bp-geo-area-ok" style="<?php echo $btn_ok_style; ?>">OK</button>
				<button type="button" class="button button-small" id="bp-geo-area-cancel" style="<?php echo $btn_style; ?>">Cancel</button>
				<span id="bp-geo-area-status" style="margin-left:8px;font-size:12px;"></span>
			</span>
		</div>

	</div>
	<script>
	(function(){
		var svcDisp = document.getElementById('bp-geo-svc-display');

		function makeInlineEdit(editBtnId, wrapId, cancelBtnId, okBtnId, selectId, displayId, statusId, ajaxAction, postId, nonce) {
			var editBtn   = document.getElementById(editBtnId);
			var wrap      = document.getElementById(wrapId);
			var cancelBtn = document.getElementById(cancelBtnId);
			var okBtn     = document.getElementById(okBtnId);
			var select    = document.getElementById(selectId);
			var display   = document.getElementById(displayId);
			var status    = document.getElementById(statusId);

			editBtn.addEventListener('click', function() {
				wrap.style.display    = 'inline';
				editBtn.style.display = 'none';
			});

			cancelBtn.addEventListener('click', function() {
				wrap.style.display    = 'none';
				editBtn.style.display = 'inline';
				status.textContent    = '';
			});

			okBtn.addEventListener('click', function() {
				okBtn.disabled     = true;
				status.style.color = '#555';
				status.textContent = 'Saving…';

				fetch(ajaxurl, {
					method: 'POST',
					headers: {'Content-Type': 'application/x-www-form-urlencoded'},
					body: new URLSearchParams({
						action:    ajaxAction,
						post_id:   postId,
						term_slug: select.value,
						nonce:     nonce
					})
				})
				.then(function(r){ return r.json(); })
				.then(function(data) {
					if (data.success) {
						display.textContent   = select.value;
						svcDisp.textContent   = data.data.service || '—';
						wrap.style.display    = 'none';
						editBtn.style.display = 'inline';
						status.textContent    = '';
					} else {
						status.style.color = '#c62828';
						status.textContent = '✗ ' + (data.data || 'Error');
						okBtn.disabled     = false;
					}
				})
				.catch(function() {
					status.style.color = '#c62828';
					status.textContent = '✗ Request failed.';
					okBtn.disabled     = false;
				});
			});
		}

		makeInlineEdit(
			'bp-geo-edit-type-btn', 'bp-geo-edit-type-wrap', 'bp-geo-type-cancel', 'bp-geo-type-ok',
			'bp-geo-type-select', 'bp-geo-type-display', 'bp-geo-type-status',
			'bp_geo_update_service_type', <?php echo (int) $post->ID; ?>, '<?php echo esc_js($type_nonce); ?>'
		);

		makeInlineEdit(
			'bp-geo-edit-area-btn', 'bp-geo-edit-area-wrap', 'bp-geo-area-cancel', 'bp-geo-area-ok',
			'bp-geo-area-select', 'bp-geo-area-display', 'bp-geo-area-status',
			'bp_geo_update_service_area', <?php echo (int) $post->ID; ?>, '<?php echo esc_js($area_nonce); ?>'
		);
	})();
	</script>
	<?php
});

add_action('wp_ajax_bp_geo_update_service_type', function() {
	if (!check_ajax_referer('bp_geo_update_service_type', 'nonce', false)) wp_send_json_error('Invalid nonce.');
	if (!current_user_can('edit_posts')) wp_send_json_error('Insufficient permissions.');

	$post_id   = intval($_POST['post_id']   ?? 0);
	$type_slug = sanitize_title($_POST['term_slug'] ?? '');
	if (!$post_id || !$type_slug) wp_send_json_error('Invalid data.');

	if (get_post_type($post_id)!=='jobsite_geo'||!current_user_can('edit_post',$post_id)) wp_send_json_error('Access denied.');
    if(class_exists('BP_Geo_Review',false)){
        $peers=wp_get_post_terms($post_id,'jobsite_geo-service-areas',['fields'=>'slugs']);
        if(is_wp_error($peers))wp_send_json_error('Unable to check service terms.');
        foreach($peers as $peer)if(!BP_Geo_Review::guard($post_id,$type_slug,$peer))wp_send_json_error('Possible location error. Ask the administrator to review Tools > Jobsite GEO review.');
    }
    if (!term_exists($type_slug, 'jobsite_geo-service-types')) wp_insert_term($type_slug, 'jobsite_geo-service-types');
	wp_set_post_terms($post_id, [$type_slug], 'jobsite_geo-service-types', false);
	bp_geo_sync_services_from_types($post_id);

	$svc_terms = wp_get_post_terms($post_id, 'jobsite_geo-services', ['fields' => 'slugs']);
	wp_send_json_success(['service' => (!is_wp_error($svc_terms) && !empty($svc_terms)) ? implode(', ', $svc_terms) : '']);
});

add_action('wp_ajax_bp_geo_update_service_area', function() {
	if (!check_ajax_referer('bp_geo_update_service_area', 'nonce', false)) wp_send_json_error('Invalid nonce.');
	if (!current_user_can('edit_posts')) wp_send_json_error('Insufficient permissions.');

	$post_id   = intval($_POST['post_id']   ?? 0);
	$area_slug = sanitize_title($_POST['term_slug'] ?? '');
	if (!$post_id || !$area_slug) wp_send_json_error('Invalid data.');

	if (get_post_type($post_id)!=='jobsite_geo'||!current_user_can('edit_post',$post_id)) wp_send_json_error('Access denied.');
    if(class_exists('BP_Geo_Review',false)){
        $peers=wp_get_post_terms($post_id,'jobsite_geo-service-types',['fields'=>'slugs']);
        if(is_wp_error($peers))wp_send_json_error('Unable to check service terms.');
        foreach($peers as $peer)if(!BP_Geo_Review::guard($post_id,$peer,$area_slug))wp_send_json_error('Possible location error. Ask the administrator to review Tools > Jobsite GEO review.');
    }
    if (!term_exists($area_slug, 'jobsite_geo-service-areas')) wp_insert_term($area_slug, 'jobsite_geo-service-areas');
	wp_set_post_terms($post_id, [$area_slug], 'jobsite_geo-service-areas', false);
	bp_geo_sync_services_from_types($post_id);

	$svc_terms = wp_get_post_terms($post_id, 'jobsite_geo-services', ['fields' => 'slugs']);
	wp_send_json_success(['service' => (!is_wp_error($svc_terms) && !empty($svc_terms)) ? implode(', ', $svc_terms) : '']);
});

add_action( 'wp_ajax_bp_geo_run_ai_rewrite', 'bp_geo_ajax_handler' );

function bp_geo_ajax_handler() {
	if ( ! check_ajax_referer( 'bp_geo_ai_rewrite_nonce', 'nonce', false ) ) {
		wp_send_json_error( 'Invalid nonce.' );
	}
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_send_json_error( 'Insufficient permissions.' );
	}

	$post_id = intval( $_POST['post_id'] ?? 0 );
	if ( ! $post_id ) {
		wp_send_json_error( 'Invalid post ID.' );
	}

	$result = bp_geo_run_ai_rewrite( $post_id );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( $result->get_error_message() );
	}

	$photos = [];
	foreach ( ['jobsite_photo_1', 'jobsite_photo_2', 'jobsite_photo_3', 'jobsite_photo_4'] as $slot ) {
		if ( (int) get_post_meta( $post_id, $slot, true ) ) $photos[] = $slot;
	}

	wp_send_json_success([
		'message' => 'Rewrite complete. Category: ' . ( $result['term_slug'] ?? 'n/a' ),
		'excerpt' => wp_trim_words( $result['rewritten'], 20, '...' ),
		'photos'  => $photos,
	]);
}

// Re-caption one photo slot against the freshly rewritten description. Called by
// the AI Rewrite button once per photo (one vision call per request keeps each
// well under the PHP timeout). Overwrites the caption, manual or not.
add_action( 'wp_ajax_bp_geo_recaption', function () {
	if ( ! check_ajax_referer( 'bp_geo_ai_rewrite_nonce', 'nonce', false ) ) wp_send_json_error( 'Invalid nonce.' );
	if ( ! current_user_can( 'edit_posts' ) ) wp_send_json_error( 'Insufficient permissions.' );

	$post_id = intval( $_POST['post_id'] ?? 0 );
	$slot    = sanitize_key( $_POST['slot'] ?? '' );
	if ( get_post_type( $post_id ) !== BP_GEO_CPT || ! preg_match( '/^jobsite_photo_[1-4]$/', $slot ) ) wp_send_json_error( 'Invalid request.' );

	$aid = (int) get_post_meta( $post_id, $slot, true );
	if ( ! $aid ) wp_send_json_error( 'No photo in that slot.' );
	if ( ! function_exists( 'bp_ai_generate_alt_text' ) || ! bp_ai_alt_available() ) wp_send_json_error( 'AI captions unavailable.' );

	$alt = bp_ai_generate_alt_text( $aid, $post_id );
	if ( is_wp_error( $alt ) ) wp_send_json_error( $alt->get_error_message() );
	if ( $alt === '' ) wp_send_json_error( 'Empty caption returned.' );

	update_field( $slot . '_alt', $alt, $post_id );
	update_post_meta( $aid, '_wp_attachment_image_alt', $alt );
	wp_send_json_success( [ 'caption' => $alt ] );
} );


// ---------------------------------------------------------
// # Core rewrite function
// ---------------------------------------------------------

function bp_geo_run_ai_rewrite( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || $post->post_type !== BP_GEO_CPT ) {
		return new WP_Error( 'invalid_post', 'Not a jobsite_geo post.' );
	}

	$current_content = wp_strip_all_tags( $post->post_content );
	if ( empty( trim( $current_content ) ) ) {
		return new WP_Error( 'empty_content', 'Post has no content to rewrite.' );
	}

	// Save original description once, on first AI run only
	$original_saved = get_post_meta( $post_id, BP_GEO_FIELD_ORIGINAL, true );
	if ( empty( $original_saved ) ) {
		update_post_meta( $post_id, BP_GEO_FIELD_ORIGINAL, sanitize_textarea_field( $current_content ) );
	}

	// Gather context (private — sent to API but never stored in output)
	$company_name = bp_business_name();
	$street       = get_post_meta( $post_id, BP_GEO_FIELD_ADDRESS,  true );
	$city         = get_post_meta( $post_id, BP_GEO_FIELD_CITY,     true );
	$state        = get_post_meta( $post_id, BP_GEO_FIELD_STATE,    true );
	$zip          = get_post_meta( $post_id, BP_GEO_FIELD_ZIP,      true );
	$job_date     = get_post_meta( $post_id, BP_GEO_FIELD_JOB_DATE, true );
	// Stored as Ymd (ACF native) — hand the AI a readable date.
	if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', (string) $job_date, $jd ) ) $job_date = "{$jd[1]}-{$jd[2]}-{$jd[3]}";

	$location_context = trim( $city . ', ' . $state );

	// Get all existing taxonomy terms for this site
	$terms      = get_terms([
		'taxonomy'   => BP_GEO_TAXONOMY,
		'hide_empty' => false,
		'fields'     => 'slugs',
	]);
	$terms_list = is_wp_error( $terms ) ? [] : $terms;

	// Call Anthropic API
	$api_result = bp_geo_call_anthropic([
		'raw_description' => $current_content,
		'company_name'    => $company_name,
		'city'            => $city,
		'state'           => $state,
		'location_context'=> $location_context,
		'job_date'        => $job_date,
		'street'          => $street,  // context only, never output
		'zip'             => $zip,     // context only, never output
		'existing_terms'  => $terms_list,
	]);

	if ( is_wp_error( $api_result ) ) {
		return $api_result;
	}

	$rewritten    = $api_result['rewritten_description'] ?? '';
	$base_service = $api_result['service_category'] ?? '';

	if ( empty( $rewritten ) ) {
		return new WP_Error( 'empty_rewrite', 'API returned empty rewritten description.' );
	}

	// Safety net: if the AI omitted a category, fall back to the site's default
	// service so the post still gets a service-type + combined /service/ page
	// instead of being orphaned with only its (deterministic) service-area tag.
	if ( empty( $base_service ) ) {
		$base_service = get_option( 'jobsite_geo' )['default_service'] ?? '';
		error_log( "bp_geo_run_ai_rewrite: post={$post_id} returned no service_category; falling back to default_service '{$base_service}'." );
	}

	// Write AI output directly to post_content
	// Set the global guard flag so bp_jobsite_setup() skips when save_post fires
	// from wp_update_post — otherwise it would re-attach old taxonomy terms
	$GLOBALS['bp_jobsite_setup_running'] = true;
	remove_action( 'save_post', 'bp_geo_ai_on_first_publish', 99 );

	// bp_geo_keep_text (one-shot): the description was already AI-polished — and maybe hand-tweaked — in the
	// Site Pulse form, so this run only CLASSIFIES (service terms + page below) and leaves the text alone.
	if ( get_post_meta( $post_id, 'bp_geo_keep_text', true ) ) {
		delete_post_meta( $post_id, 'bp_geo_keep_text' );
		$rewritten = $current_content;
	} else {
		wp_update_post([
			'ID'           => $post_id,
			'post_content' => wp_kses_post( bp_fix_entities( $rewritten ) ),
		]);
	}

	add_action( 'save_post', 'bp_geo_ai_on_first_publish', 99, 3 );
	unset( $GLOBALS['bp_jobsite_setup_running'] );

	// Record timestamp of last AI run
	update_post_meta( $post_id, BP_GEO_FIELD_AI_RAN, current_time( 'mysql' ) );

	$headline = sanitize_text_field( bp_decode_text( $api_result['headline'] ?? '' ) );
	if ( $headline !== '' ) update_post_meta( $post_id, BP_GEO_FIELD_HEADLINE, $headline );

	// On a keep_text run the phrase came from the AI's own rewrite, not the text that was kept — only
	// store it if it's really in there. Otherwise clear the backfill flag so the template asks again
	// against the saved description.
	$phrase = sanitize_text_field( bp_decode_text( $api_result['link_phrase'] ?? '' ) );
	if ( $phrase !== '' && bp_geo_find_phrase( get_post_field( 'post_content', $post_id ), $phrase ) ) {
		update_post_meta( $post_id, BP_GEO_FIELD_LINK_PHRASE, $phrase );
		update_post_meta( $post_id, BP_GEO_FIELD_CARD_RAN, 1 );
	} else {
		delete_post_meta( $post_id, BP_GEO_FIELD_LINK_PHRASE );
		delete_post_meta( $post_id, BP_GEO_FIELD_CARD_RAN );
	}

	$link_page = bp_geo_service_page_id_from_slug( $api_result['link_page'] ?? '' );
	$link_page ? update_post_meta( $post_id, BP_GEO_FIELD_LINK_PAGE, $link_page ) : delete_post_meta( $post_id, BP_GEO_FIELD_LINK_PAGE );

	$own_type = sanitize_title( (string) $base_service );
	update_post_meta( $post_id, BP_GEO_FIELD_MENTIONS, bp_geo_clean_mentions( $api_result['also_mentions'] ?? [], get_post_field( 'post_content', $post_id ), $own_type ) );

	// Assign taxonomy term (runs AFTER wp_update_post and guard is cleared)
	$term_slug = '';
	if ( ! empty( $base_service ) && ! empty( $city ) && ! empty( $state ) ) {
		$term_slug = bp_geo_assign_taxonomy_term( $post_id, $base_service, $city, $state, $terms_list );
	}

	// Generate the customer-facing archive intro here rather than relying on the
	// wp_after_insert_post trigger — the term is assigned via wp_set_post_terms
	// above, which does NOT fire a post-insert. Manual re-runs and the Company Cam
	// / HCP deferred-cron ingest paths would otherwise leave the term intro-less.
	if ( $term_slug ) {
		$svc_term = get_term_by( 'slug', $term_slug, 'jobsite_geo-services' );
		if ( $svc_term && ! get_term_meta( $svc_term->term_id, 'bp_geo_service_intro', true ) ) {
			bp_geo_generate_term_intro( $svc_term->term_id );
		}
	}

	// Per-publish notification removed — replaced by the daily client digest
	// (bp_geo_send_daily_digest), which also copies battleplanweb.

	return [
		'rewritten' => $rewritten,
		'term_slug' => $term_slug,
	];
}

// ---------------------------------------------------------
// # Daily "what went live" digest to the client
// ---------------------------------------------------------
// The payoff loop: techs/contractors do the data entry but never see SEO results,
// so the behavior never gets reinforced. Each morning, email the CLIENT the jobs
// that became live /service/ pages in the last 24h — address, AI description, photo
// count, and a link to the page (with its map, intro, and nearby jobs) so they can
// see the fruits of the work.
//
// Opt-OUT per site, controlled by jobsite_geo['digest']:
//   'false'            -> off (don't send)
//   'email@domain.com' -> send to that specific address
//   'true' or absent   -> send to customer_info['email'] (default)

add_action( 'init', 'bp_geo_schedule_daily_digest' );
function bp_geo_schedule_daily_digest() {
	$opts   = get_option('jobsite_geo');
	$digest = is_array($opts) ? ($opts['digest'] ?? '') : '';
	$on     = bp_module_on($opts) && $digest !== 'false';

	if ( ! $on ) {
		$ts = wp_next_scheduled('bp_geo_daily_digest');
		if ( $ts ) wp_unschedule_event($ts, 'bp_geo_daily_digest');
		return;
	}

	if ( ! wp_next_scheduled('bp_geo_daily_digest') ) {
		$tz   = wp_timezone();
		$next = new DateTime('today 07:00', $tz);   // ~7am site-local
		if ( $next <= new DateTime('now', $tz) ) $next->modify('+1 day');
		wp_schedule_event( $next->getTimestamp(), 'daily', 'bp_geo_daily_digest' );
	}
}

add_action( 'bp_geo_daily_digest', 'bp_geo_send_daily_digest' );
function bp_geo_send_daily_digest() {
	$geo_opts = get_option('jobsite_geo');
	if ( ! bp_module_on($geo_opts) ) return;

	$digest = $geo_opts['digest'] ?? '';
	if ( $digest === 'false' ) return;   // explicit opt-out

	// Recipient: a specific address if one is set, else the client's own email
	// ('true' or absent both fall through to customer_info['email']).
	$customer = get_option('customer_info');
	$to = ( $digest !== '' && $digest !== 'true' && is_email($digest) )
		? $digest
		: ( ! empty($customer['email']) && is_email($customer['email']) ? $customer['email'] : '' );
	if ( ! $to ) return;

	// Jobs whose AI rewrite finished in the last 24h — i.e. became real /service/ pages.
	$since = date( 'Y-m-d H:i:s', current_time('timestamp') - DAY_IN_SECONDS );

	// ...BUT also require the job itself to be genuinely recent. The AI-rewrite
	// timestamp is not a reliable "new job" signal on its own: the nightly
	// housekeeping back-fill (functions-chron-housekeeping.php) and re-sync
	// re-runs (includes-jobsite-geo-api.php) both stamp bp_geo_ai_ran = now onto
	// OLD jobs that were entered weeks ago. Without this post_date bound, those
	// back-filled jobs wrongly land in the client's "what you put online in the
	// last 24 hours" digest. A 2-day window keeps genuinely-new jobs (tolerating
	// AI-rewrite lag past midnight) while excluding anything older.
	$recent_after = date( 'Y-m-d H:i:s', current_time('timestamp') - ( 2 * DAY_IN_SECONDS ) );

	$jobs  = get_posts([
		'post_type'      => BP_GEO_CPT,
		'post_status'    => 'publish',
		'posts_per_page' => 50,
		'orderby'        => 'date',
		'order'          => 'DESC',
		'date_query'     => [[
			'column' => 'post_date',
			'after'  => $recent_after,
		]],
		'meta_query'     => [[
			'key'     => BP_GEO_FIELD_AI_RAN,
			'value'   => $since,
			'compare' => '>=',
			'type'    => 'DATETIME',
		]],
	]);
	if ( empty($jobs) ) return; // nothing new today — no empty digests

	$site_name = bp_business_name();
	$domain    = parse_url( home_url(), PHP_URL_HOST );
	$count     = count($jobs);

	$cards = '';
	foreach ($jobs as $job) {
		$street = trim( (string) get_post_meta($job->ID, BP_GEO_FIELD_ADDRESS, true) );
		$city   = trim( (string) get_post_meta($job->ID, BP_GEO_FIELD_CITY,    true) );
		$state  = trim( (string) get_post_meta($job->ID, BP_GEO_FIELD_STATE,   true) );
		$addr   = trim( trim("{$street}, {$city}, {$state}"), ', ' );

		$photos = 0;
		foreach (['jobsite_photo_1','jobsite_photo_2','jobsite_photo_3','jobsite_photo_4'] as $f) {
			if ( (int) get_post_meta($job->ID, $f, true) ) $photos++;
		}

		$desc = trim( wp_strip_all_tags( $job->post_content ) );
		if ( mb_strlen($desc) > 450 ) $desc = mb_substr($desc, 0, 450) . '…';

		// Link to the /service/ page this job lives on (map + intro + nearby jobs).
		$service_url = '';
		$svc = wp_get_post_terms($job->ID, 'jobsite_geo-services');
		if ( ! is_wp_error($svc) && $svc ) {
			$link = get_term_link($svc[0]);
			if ( ! is_wp_error($link) ) $service_url = $link;
		}
		if ( ! $service_url ) $service_url = get_permalink($job->ID);

		$cards .= '<div style="border:1px solid #e2e2e2;border-radius:8px;padding:16px 18px;margin:0 0 16px;">';
		$cards .= '<p style="margin:0 0 4px;font-size:15px;font-weight:bold;">' . esc_html( $addr ?: get_the_title($job) ) . '</p>';
		$cards .= '<p style="margin:0 0 10px;color:#666;font-size:13px;">' . ( $photos > 0 ? $photos . ' ' . _n('photo','photos',$photos) : 'No photos' ) . '</p>';
		$cards .= '<p style="margin:0 0 14px;line-height:1.5;">' . esc_html( bp_decode_text($desc) ) . '</p>';
		$cards .= '<a href="' . esc_url($service_url) . '" style="display:inline-block;background:#1a7f37;color:#fff;text-decoration:none;padding:9px 16px;border-radius:6px;font-weight:bold;">View the live page &rarr;</a>';
		$cards .= '</div>';
	}

	$subject = sprintf( '%d new job %s live on your website', $count, _n('page is','pages are',$count) );

	// Closing encouragement — randomized so every email reads a little differently.
	$notes = [
		'Keep posting your photos &amp; notes — every one strengthens your local SEO!',
		'Every job you log becomes another page working for you in local search. Keep them coming!',
		'More photos &amp; notes mean more pages ranking for your business. Keep posting!',
		'Each job you post makes your company easier to find locally. Keep it up!',
		'Your photos &amp; notes are doing real SEO work behind the scenes — keep feeding it!',
		'Every photo and note you add is one more way customers find you online. Keep going!',
	];
	$note = $notes[ array_rand($notes) ];

	$message  = '<div style="max-width:600px;margin:0 auto;font-family:Arial,Helvetica,sans-serif;color:#222;">';
	$message .= '<p style="font-size:16px;">Here\'s what your team put online in the last 24 hours.</p>';
	$message .= '<p style="color:#555;">Each job below is now a live page on ' . esc_html($site_name) . ', complete with a map and your other nearby jobs — out there working for you in local search. Tap to see it.</p>';
	$message .= $cards;
	$message .= '<p style="font-size:15px;font-weight:bold;color:#1a7f37;margin-top:22px;">' . $note . '</p>';
	$message .= '</div>';

	$headers   = [];
	$headers[] = 'Content-Type: text/html; charset=UTF-8';
	$headers[] = 'From: ' . $site_name . ' <noreply@' . $domain . '>';
	$headers[] = 'Reply-To: noreply@' . $domain;
	// Always copy battleplanweb so we see exactly what the client sees (this digest
	// replaces the old per-publish notification that used to come to us).
	$headers[] = 'Bcc: email@bp-webdev.com';

	wp_mail($to, $subject, $message, $headers);
}


// ---------------------------------------------------------
// # Anthropic API call
// ---------------------------------------------------------

function bp_geo_call_anthropic( $data ) {
	if ( ! defined( 'BP_ANTHROPIC_API_KEY' ) || empty( BP_ANTHROPIC_API_KEY ) ) {
		return new WP_Error( 'no_api_key', 'BP_ANTHROPIC_API_KEY is not defined in wp-config.php.' );
	}

	$existing_terms_str = ! empty( $data['existing_terms'] )
		? implode( ', ', $data['existing_terms'] )
		: 'No existing terms found.';

	$location_note = '';
	if ( ! empty( $data['city'] ) && ! empty( $data['state'] ) ) {
		$location_note = "The job took place in {$data['city']}, {$data['state']}.";
		if ( ! empty( $data['job_date'] ) ) {
			$location_note .= " Job date: {$data['job_date']}.";
		}
		$location_note .= " You may reference the city and state naturally in the writing, but DO NOT include the street address or zip code anywhere in the output.";
	}

	// Strip legal suffixes from company name — they never read naturally in prose
	$company_clean = preg_replace( '/\s*,?\s*(LLC|Inc\.?|Corp\.?|Ltd\.?|Co\.?)\.?\s*$/i', '', bp_decode_text( $data['company_name'] ) );
	$company_clean = trim( $company_clean );

	// Decide per-post whether to use the company name (50% of the time)
	$use_company_name = rand( 0, 1 ) === 1;
	$company_name_instruction = $use_company_name
		? "Use the company name '{}' naturally once in this post. Do not use it more than once."
		: "Do NOT use the company name in this post. Write entirely in first-person team voice: 'Our technician...', 'We diagnosed...', 'The team found...'";

	$prompt = bp_geo_prompt_rewrite_description( $company_clean, $company_name_instruction, $location_note, $existing_terms_str, $data['raw_description'], bp_geo_service_pages_prompt_str() );

	$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
		'timeout' => 30,
		'headers' => [
			'Content-Type'      => 'application/json',
			'x-api-key'         => BP_ANTHROPIC_API_KEY,
			'anthropic-version' => '2023-06-01',
		],
		'body' => wp_json_encode([
			'model'      => BP_GEO_AI_MODEL,
			'max_tokens' => BP_GEO_AI_MAX_TOKENS,
			'messages'   => [
				[ 'role' => 'user', 'content' => $prompt ]
			],
		]),
	]);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$status  = wp_remote_retrieve_response_code( $response );
	$body    = wp_remote_retrieve_body( $response );
	$decoded = json_decode( $body, true );

	if ( $status !== 200 ) {
		$error_msg = $decoded['error']['message'] ?? 'Unknown API error.';
		if ( function_exists( 'bp_ai_model_alert' ) ) bp_ai_model_alert( (int) $status, $decoded, BP_GEO_AI_MODEL, 'Jobsite GEO AI' );
		return new WP_Error( 'api_error', "Anthropic API error ($status): $error_msg" );
	}

	$text = $decoded['content'][0]['text'] ?? '';

	if ( empty( $text ) ) {
		return new WP_Error( 'empty_response', 'Anthropic returned an empty response.' );
	}

	// Truncation kills the trailing JSON (and historically dropped service_category,
	// orphaning the post). max_tokens was raised to 4096, but if we ever hit the
	// ceiling again, log it loudly rather than failing silently.
	if ( ( $decoded['stop_reason'] ?? '' ) === 'max_tokens' ) {
		error_log( 'bp_geo_call_anthropic: response hit max_tokens (' . BP_GEO_AI_MAX_TOKENS . ') — output likely truncated. Consider raising BP_GEO_AI_MAX_TOKENS.' );
	}

	// Strip any accidental markdown code fences
	$text = preg_replace( '/^```(?:json)?\s*/i', '', trim( $text ) );
	$text = preg_replace( '/\s*```$/', '', $text );

	$parsed = json_decode( $text, true );

	if ( json_last_error() !== JSON_ERROR_NONE || empty( $parsed['rewritten_description'] ) ) {
		return new WP_Error( 'parse_error', 'Could not parse JSON from API response: ' . substr( $text, 0, 200 ) );
	}

	return $parsed;
}


function bp_geo_fetch_wiki_summary( string $city, string $state ): string {
	$search = urlencode( "{$city}, {$state}" );
	$url    = "https://en.wikipedia.org/api/rest_v1/page/summary/{$search}";
	$res    = wp_remote_get( $url, [ 'timeout' => 8 ] );

	if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) !== 200 ) {
		return '';
	}

	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	return $data['extract'] ?? '';
}

function bp_geo_generate_term_intro( int $term_id ) {
	if ( ! defined( 'BP_ANTHROPIC_API_KEY' ) || empty( BP_ANTHROPIC_API_KEY ) ) {
		return new WP_Error( 'no_api_key', 'BP_ANTHROPIC_API_KEY is not defined.' );
	}

	$term = get_term( $term_id, 'jobsite_geo-services' );
	if ( ! $term || is_wp_error( $term ) ) {
		return new WP_Error( 'invalid_term', 'Term not found.' );
	}

	// Get service + location from a tagged post (avoids slug-parsing issues)
	$sample = get_posts( [
		'post_type'      => 'jobsite_geo',
		'post_status'    => 'any',
		'posts_per_page' => 1,
		'fields'         => 'ids',
		'tax_query'      => [ [ 'taxonomy' => 'jobsite_geo-services', 'terms' => $term_id ] ],
	] );

	$service = '';
	$city    = '';
	$state   = '';

	if ( $sample ) {
		$type_terms = wp_get_post_terms( $sample[0], 'jobsite_geo-service-types', [ 'fields' => 'slugs' ] );
		$area_terms = wp_get_post_terms( $sample[0], 'jobsite_geo-service-areas', [ 'fields' => 'slugs' ] );
		if ( ! empty( $type_terms ) ) $service = bp_format_service( $type_terms[0] );
		if ( ! empty( $area_terms ) ) {
			$loc   = bp_format_location( $area_terms[0] );
			$parts = explode( ', ', $loc );
			$city  = $parts[0] ?? '';
			$state = $parts[1] ?? '';
		}
	}

	// Fallback: parse the term slug against existing service-areas slugs.
	// Slug format is `{service-slug}-{area-slug}`; longest area-slug suffix wins
	// so multi-word cities (e.g. `fort-worth-tx`) parse correctly.
	if ( ! $service || ! $city ) {
		$area_slugs = get_terms( [
			'taxonomy'   => 'jobsite_geo-service-areas',
			'hide_empty' => false,
			'fields'     => 'slugs',
		] );
		if ( ! is_wp_error( $area_slugs ) && ! empty( $area_slugs ) ) {
			usort( $area_slugs, function( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
			foreach ( $area_slugs as $area_slug ) {
				$suffix = '-' . $area_slug;
				if ( substr( $term->slug, -strlen( $suffix ) ) === $suffix ) {
					$service_slug = substr( $term->slug, 0, -strlen( $suffix ) );
					if ( ! $service ) $service = bp_format_service( $service_slug );
					if ( ! $city ) {
						$loc   = bp_format_location( $area_slug );
						$parts = explode( ', ', $loc );
						$city  = $parts[0] ?? '';
						$state = $parts[1] ?? '';
					}
					break;
				}
			}
		}
	}

	if ( ! $service || ! $city ) {
		return new WP_Error( 'missing_data', "Could not determine service/location for term #{$term_id} ({$term->slug})." );
	}

	$company = preg_replace( '/\s*,?\s*(LLC|Inc\.?|Corp\.?|Ltd\.?|Co\.?)\.?\s*$/i', '', bp_business_name() );
	$company = trim( $company );

	$wiki = bp_geo_fetch_wiki_summary( $city, $state );
	$prompt = bp_geo_prompt_service_intro( $company, $service, $city, $state, $wiki );

	/* REPLACED — prompts moved to /prompts/prompts-jobsite-geo.php
	$opening_para = rand( 1, 7 );
	$second_para = rand( 1, 5 );
	$choose_h2 = rand( 1, 5 );
	$local_para  = rand( 1, 7 );
	$wrap_up_para  = rand( 1, 5 );
	$map_caption  = rand( 1, 5 );

	$prompt = "You are an SEO copywriter for an HVAC home services company called \"{$company}\".

Write a service page intro for:
- Company: {$company}
- Service: {$service}
- City, State: {$city}, {$state}

OPENING PARAGRAPH - ";
if ( $opening_para === 1 ) {
	$prompt .= "Start with something that goes wrong for a homeowner before they call; a symptom, a breakdown moment, a frustration.";
} elseif ( $opening_para === 2 ) {
	$prompt .= "Start with a weather or seasonal observation told from the homeowner's daily experience, not a weather report.";
} elseif ( $opening_para === 3 ) {
	$prompt .= "Start with what makes {$service} worth doing right; what's at stake if it's skipped or done poorly.";
} elseif ( $opening_para === 4 ) {
	$prompt .= "Start with a direct, confident statement about {$company} and what they do for {$city} homeowners.";
} elseif ( $opening_para === 5 ) {
	$prompt .= "Start with the financial angle; what ignoring this costs over time, in bills or repairs.";
} elseif ( $opening_para === 6 ) {
	$prompt .= "Start with a counterintuitive or surprising fact about {$service} that most homeowners don't know.";
} else {
	$prompt .= "Start with a question the homeowner is asking themselves right now about their system.";
}
$prompt .= "Introduce {$company} and {$service} naturally. Use <strong> tags around the company name on first use only. First-person plural (\"we\", \"our\") for the rest of the paragraph.

SECOND PARAGRAPH - ";
if ( $second_para === 1 ) {
	$prompt .= "Speak to the homeowner directly. What does getting {$service} right protect them from? What happens if it's ignored?";
} elseif ( $second_para === 2 ) {
	$prompt .= "Build trust by showing empathy for the homeowner's situation and confidence in the solution. Use a reassuring, conversational tone.";
} elseif ( $second_para === 3 ) {
	$prompt .= "Address a common misconception homeowners have about {$service} — what they assume vs. what's actually true.";
} elseif ( $second_para === 4 ) {
	$prompt .= "Focus on the long-term payoff; what a properly handled {$service} means over the next several years.";
} else {
	$prompt .= "Explain {$company}'s approach to {$service} in a way that makes the homeowner feel like they understand what to expect and are in good hands.";
}
$prompt .= "Two to four concrete sentences. Do not open with \"We handle\" or list service types. Make it feel like a helpful conversation, not a sales pitch. Avoid jargon and fluff.

H2 HEADING — (SEO-friendly. No filler. Standalone tag, not inside a paragraph.)";
if ( $choose_h2 === 1 ) {
	$prompt .= "Make a short declarative statement pairing {$service} and {$city}";
} elseif ( $choose_h2 === 2 ) {
	$prompt .= "Pose a question the homeowner would actually ask.";
} elseif ( $choose_h2 === 3 ) {
	$prompt .= "State the outcome the homeowner gets, not just the service or city.";
} elseif ( $choose_h2 === 4 ) {
	$prompt .= "Imply timing matters without being pushy (\"Before the Heat Hits\" type angle).";
} else {
	$prompt .= "Place-focused — names {$city} or the region in a natural, specific way.";
}

$wiki = bp_geo_fetch_wiki_summary( $city, $state );

$prompt .= "\n\nLOCAL PARAGRAPH — ";
if ( $wiki ) {
	$prompt .="Use the following information about the neighborhoods, geography, climate, and character of {$city} to infuse this paragraph with local SEO value. Do not copy any sentences verbatim:\n\n\"{$wiki}\"\n\n";
} else {
	$prompt .= "Use your training knowledge about {$city}, {$state}, to describe the regional climate and housing character. ";
}

if ( $local_para === 1 ) {
	$prompt .= "Then focus on timing: when does {$service} become urgent in {$city}? What months push systems hardest in this climate?";
} elseif ( $local_para === 2 ) {
	$prompt .= "Then focus on the homes specifically: what is the housing stock like in {$city}? Age, size, construction type, or neighborhood character.";
} elseif ( $local_para === 3 ) {
	$prompt .= "Then focus on the climate: how does the weather and climate in this region affect {$service} specifically?";
} elseif ( $local_para === 4 ) {
	$prompt .= "Focus on the growth of {$city}; new construction vs. older neighborhoods, rapid development, how that creates mixed HVAC needs across the city.";
} elseif ( $local_para === 5 ) {
	$prompt .= "Focus on a weather extreme specific to the region — ice storms, drought summers, humidity spikes — told as something that happened, not a forecast.";
} elseif ( $local_para === 6 ) {
	$prompt .= "Focus on what makes {$city} feel like home — the character of the community, how long people tend to stay, and how that investment in their home connects to keeping their HVAC system in good shape.";
} else {
	$prompt .= "Then focus on energy demands: how does the local climate drive up bills, and what that means practically for homeowners.";
}

$prompt .= "\n\nWRAP-UP PARAGRAPH — ";
if ( $wrap_up_para === 1 ) {
	$prompt .= "Describe what the homeowner experiences during a visit; what gets done, how it's handled, what they walk away with.";
} elseif ( $wrap_up_para === 2 ) {
	$prompt .= "Keep it simple: what {$company} shows up to do, stated plainly. Short sentences. No jargon.";
} elseif ( $wrap_up_para === 3 ) {
	$prompt .= "Describe the before and after; what the problem was, what's different when the job is done.";
} elseif ( $wrap_up_para === 4 ) {
	$prompt .= "Focus on communication; how the homeowner stays informed during the visit, no surprises on scope or price.";
} else {
	$prompt .= "Talk about follow-through: what the homeowner knows after the job is finished and why it was worth the call.";
}
$prompt .= "End with a sentence that leads naturally into: contact us today at <strong>[get-biz info=\"phone-link\"]</strong>!

RULES:
- Every paragraph in <p> tags. H2 is standalone, not inside <p>.
- First-person plural (\"we\", \"our\") throughout except the first sentence of the opening paragraph.
- 6th grade reading level. Mix short and longer sentences.
- 200-260 words total.
- No em-dashes. No: seamless, cutting-edge, state-of-the-art, peace of mind, look no further, dedicated team, expert, trust us.
- Output ONLY the HTML.

Also write a map_caption (~8-12 words, plain text): Should be a concise, natural-sounding sentence. If necessary, use the plural version of {$service}. Example: ";
if ( $map_caption === 1 ) {
	$prompt .= "{$service} completed by {$company} in {$city}";
} elseif ( $map_caption === 2 ) {
	$prompt .= "Recent {$service} we completed in {$city}";
} elseif ( $map_caption === 3 ) {
	$prompt .= "{$company} {$service} projects completed in {$city} area";
} elseif ( $map_caption === 4 ) {
	$prompt .= "{$service} in {$city} and surrounding areas";
} else {
	$prompt .= "{$city} homes where {$company} provided {$service} solutions.";
}
$prompt .= "No HTML tags.

Respond ONLY with valid JSON: {\"intro\": \"...html content...\", \"map_caption\": \"...plain text...\"}";
	REPLACED */

	$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
		'timeout' => 45,
		'headers' => [
			'Content-Type'      => 'application/json',
			'x-api-key'         => BP_ANTHROPIC_API_KEY,
			'anthropic-version' => '2023-06-01',
		],
		'body' => wp_json_encode( [
			'model'      => BP_GEO_AI_MODEL,
			'max_tokens' => 1024,
			'messages'   => [ [ 'role' => 'user', 'content' => $prompt ] ],
		] ),
	] );

	if ( is_wp_error( $response ) ) return $response;

	$status  = wp_remote_retrieve_response_code( $response );
	$body    = wp_remote_retrieve_body( $response );
	$decoded = json_decode( $body, true );

	if ( $status !== 200 ) {
		$error_msg = $decoded['error']['message'] ?? 'Unknown API error.';
		return new WP_Error( 'api_error', "Anthropic API error ({$status}): {$error_msg}" );
	}

	$text = $decoded['content'][0]['text'] ?? '';
	$text = preg_replace( '/^```(?:json)?\s*/i', '', trim( $text ) );
	$text = preg_replace( '/\s*```$/', '', $text );
	$parsed = json_decode( $text, true );

	if ( json_last_error() !== JSON_ERROR_NONE || empty( $parsed['intro'] ) ) {
		return new WP_Error( 'parse_error', 'Could not parse JSON from API: ' . substr( $text, 0, 200 ) );
	}

	// Store in term meta (bypasses WordPress kses stripping on term description)
	update_term_meta( $term_id, 'bp_geo_service_intro', bp_fix_entities( $parsed['intro'] ) );
	if ( ! empty( $parsed['map_caption'] ) ) {
		update_term_meta( $term_id, 'bp_geo_map_caption', sanitize_text_field( bp_decode_text( $parsed['map_caption'] ) ) );
	}

	// Email notification
	if ( function_exists( 'emailMe' ) ) {
		$caption  = sanitize_text_field( bp_decode_text( $parsed['map_caption'] ?? '' ) );
		$edit_url = get_edit_term_link( $term_id, 'jobsite_geo-services' );
		$list_url = admin_url( 'edit-tags.php?taxonomy=jobsite_geo-services' );
		$subject  = bp_business_name() . ': New Service Intro — ' . $service . ' in ' . $city . ', ' . $state;
		$body     = '
<div style="font-family:sans-serif;max-width:680px;">
<h2 style="margin:0 0 4px;">' . esc_html( $service ) . ' in ' . esc_html( $city ) . ', ' . esc_html( $state ) . '</h2>
<p style="margin:0 0 20px;color:#666;font-size:13px;"><strong>Company:</strong> ' . esc_html( bp_business_name() ) . ' &nbsp;|&nbsp; <strong>Term:</strong> ' . esc_html( $term->slug ) . '</p>

<h3 style="margin:0 0 6px;font-size:14px;color:#333;">Map Caption</h3>
<p style="margin:0 0 24px;padding:10px 14px;background:#f5f5f5;border-left:3px solid #ccc;font-size:14px;">' . esc_html( $caption ) . '</p>

<h3 style="margin:0 0 6px;font-size:14px;color:#333;">Page Intro</h3>
<div style="padding:16px;background:#fafafa;border:1px solid #e0e0e0;border-radius:4px;font-size:14px;line-height:1.6;">' . $parsed['intro'] . '</div>

<p style="margin:24px 0 0;">
  <a href="' . esc_url( $edit_url ) . '" style="display:inline-block;padding:8px 16px;background:#2271b1;color:#fff;text-decoration:none;border-radius:4px;font-size:13px;margin-right:8px;">Edit This Term</a>
  <a href="' . esc_url( $list_url ) . '" style="display:inline-block;padding:8px 16px;background:#f0f0f1;color:#2c3338;text-decoration:none;border-radius:4px;font-size:13px;">View All Service Terms</a>
</p>
</div>';
		emailMe( $subject, $body );
	}

	return $parsed['intro'];
}

// Auto-generate intro for any new jobsite_geo-services term when a post is saved
add_action( 'wp_after_insert_post', function( $post_id, $post, $update ) {
	if ( $post->post_type !== 'jobsite_geo' || $post->post_status !== 'publish' ) return;
	$terms = wp_get_post_terms( $post_id, 'jobsite_geo-services' );
	if ( is_wp_error( $terms ) ) return;
	foreach ( $terms as $term ) {
		if ( ! get_term_meta( $term->term_id, 'bp_geo_service_intro', true ) ) {
			bp_geo_generate_term_intro( $term->term_id );
		}
	}
}, 10, 3 );

// Add "Regenerate Intro" row action on the jobsite_geo-services taxonomy list
add_filter( 'jobsite_geo-services_row_actions', function( $actions, $term ) {
	$url = wp_nonce_url(
		add_query_arg( [
			'action'  => 'bp_geo_regen_intro',
			'term_id' => $term->term_id,
		], admin_url( 'edit-tags.php?taxonomy=jobsite_geo-services' ) ),
		'bp_geo_regen_intro_' . $term->term_id
	);
	$actions['regen_intro'] = '<a href="' . esc_url( $url ) . '">Regenerate Intro</a>';
	return $actions;
}, 10, 2 );

// Handle the regenerate action
add_action( 'admin_init', function() {
	if (
		! is_admin() ||
		empty( $_GET['action'] ) || $_GET['action'] !== 'bp_geo_regen_intro' ||
		empty( $_GET['term_id'] )
	) return;

	$term_id = (int) $_GET['term_id'];

	check_admin_referer( 'bp_geo_regen_intro_' . $term_id );

	if ( ! current_user_can( 'manage_categories' ) ) {
		wp_die( 'You do not have permission to do this.' );
	}

	$result = bp_geo_generate_term_intro( $term_id );

	$redirect = add_query_arg(
		[
			'taxonomy'        => 'jobsite_geo-services',
			'bp_regen_status' => is_wp_error( $result ) ? 'error' : 'success',
		],
		admin_url( 'edit-tags.php' )
	);

	wp_safe_redirect( $redirect );
	exit;
} );

// Show admin notice after regenerate
add_action( 'admin_notices', function() {
	if ( empty( $_GET['bp_regen_status'] ) ) return;
	if ( $_GET['bp_regen_status'] === 'success' ) {
		echo '<div class="notice notice-success is-dismissible"><p>Service intro regenerated.</p></div>';
	} elseif ( $_GET['bp_regen_status'] === 'error' ) {
		echo '<div class="notice notice-error is-dismissible"><p>Intro regeneration failed. Check error logs.</p></div>';
	}
} );


function bp_geo_normalize_state( $state ) {
	$state = strtolower( trim( $state ) );

	$map = [
		// Full names
		'alabama' => 'al', 'alaska' => 'ak', 'arizona' => 'az', 'arkansas' => 'ar',
		'california' => 'ca', 'colorado' => 'co', 'connecticut' => 'ct', 'delaware' => 'de',
		'florida' => 'fl', 'georgia' => 'ga', 'hawaii' => 'hi', 'idaho' => 'id',
		'illinois' => 'il', 'indiana' => 'in', 'iowa' => 'ia', 'kansas' => 'ks',
		'kentucky' => 'ky', 'louisiana' => 'la', 'maine' => 'me', 'maryland' => 'md',
		'massachusetts' => 'ma', 'michigan' => 'mi', 'minnesota' => 'mn', 'mississippi' => 'ms',
		'missouri' => 'mo', 'montana' => 'mt', 'nebraska' => 'ne', 'nevada' => 'nv',
		'new hampshire' => 'nh', 'new jersey' => 'nj', 'new mexico' => 'nm', 'new york' => 'ny',
		'north carolina' => 'nc', 'north dakota' => 'nd', 'ohio' => 'oh', 'oklahoma' => 'ok',
		'oregon' => 'or', 'pennsylvania' => 'pa', 'rhode island' => 'ri', 'south carolina' => 'sc',
		'south dakota' => 'sd', 'tennessee' => 'tn', 'texas' => 'tx', 'utah' => 'ut',
		'vermont' => 'vt', 'virginia' => 'va', 'washington' => 'wa', 'west virginia' => 'wv',
		'wisconsin' => 'wi', 'wyoming' => 'wy',
		// Common alternate spellings
		'tex' => 'tx', 'cal' => 'ca', 'cali' => 'ca', 'fla' => 'fl', 'flo' => 'fl',
		'geo' => 'ga', 'ill' => 'il', 'ind' => 'in', 'kan' => 'ks', 'ken' => 'ky',
		'lou' => 'la', 'mas' => 'ma', 'mass' => 'ma', 'mic' => 'mi', 'mich' => 'mi',
		'min' => 'mn', 'minn' => 'mn', 'mis' => 'ms', 'miss' => 'ms', 'mon' => 'mt',
		'neb' => 'ne', 'nebr' => 'ne', 'nev' => 'nv', 'ore' => 'or', 'oreg' => 'or',
		'pen' => 'pa', 'penn' => 'pa', 'tenn' => 'tn', 'vir' => 'va', 'virg' => 'va',
		'was' => 'wa', 'wash' => 'wa', 'wis' => 'wi', 'wisc' => 'wi', 'wyo' => 'wy',
	];

	// Already a valid 2-letter abbreviation
	if ( strlen( $state ) === 2 && ctype_alpha( $state ) ) {
		return $state;
	}

	return $map[ $state ] ?? sanitize_title( $state );
}


// ---------------------------------------------------------
// # Taxonomy helper — match or create term
// ---------------------------------------------------------

function bp_geo_assign_taxonomy_term( $post_id, $base_service, $city, $state, $existing_slugs ) {

	// Normalize service slug
	$base_service = sanitize_title( strtolower( $base_service ) );

	$abbreviations = [
		'/\bac\b/'  => 'air-conditioner',
		'/\ba-c\b/' => 'air-conditioner',
	];
	$base_service = preg_replace( array_keys( $abbreviations ), array_values( $abbreviations ), $base_service );

	$city_slug  = sanitize_title( strtolower( $city ) );
	$state_abbr = bp_geo_normalize_state( $state );

	// The AI's service_category sometimes arrives with the location already baked in
	// (e.g. "Air Conditioner Repair Quitman TX" → air-conditioner-repair-quitman-tx).
	// Appending the location again would double the city in both the service-type term
	// and the combined slug (air-conditioner-repair-quitman-tx--quitman-tx). Strip any
	// trailing "-{city}-{state}" / "-{city}" off the service half before using it.
	$loc_suffixes = array_filter( [ "-{$city_slug}-{$state_abbr}", "-{$city_slug}" ] );
	$stripping = true;
	while ( $stripping ) {
		$stripping = false;
		foreach ( $loc_suffixes as $suffix ) {
			if ( strlen( $base_service ) > strlen( $suffix ) && substr( $base_service, -strlen( $suffix ) ) === $suffix ) {
				$base_service = substr( $base_service, 0, -strlen( $suffix ) );
				$stripping = true;
				break;
			}
		}
	}

	// Combined services slug: {service}--{city}-{state}  e.g. air-conditioner-repair--frisco-tx
	// Double-dash separates the service from the location so multi-word cities can be parsed
	// back out (used by keyword rankings); archive pages read the terms directly.
	$target_slug = "{$base_service}--{$city_slug}-{$state_abbr}";

	if (class_exists('BP_Geo_Review',false) && !BP_Geo_Review::guard($post_id,$base_service,$city_slug.'-'.$state_abbr)) return '';

    // Assign service-type term (service only, no location)
	if ( ! term_exists( $base_service, 'jobsite_geo-service-types' ) ) {
		wp_insert_term( $base_service, 'jobsite_geo-service-types' );
	}
	wp_set_post_terms( $post_id, [ $base_service ], 'jobsite_geo-service-types', false );

	// Assign combined services term
	if ( ! term_exists( $target_slug, BP_GEO_TAXONOMY ) ) {
		wp_insert_term( $target_slug, BP_GEO_TAXONOMY );
	}
	$assigned = wp_set_post_terms( $post_id, [ $target_slug ], BP_GEO_TAXONOMY, false );
    if (!is_wp_error($assigned) && class_exists('BP_Geo_Review',false)) BP_Geo_Review::clearHold($post_id,[$target_slug]);

	error_log( "bp_geo_assign_taxonomy_term: post={$post_id} slug={$target_slug}" );

	return $target_slug;
}


/* BP JOBSITE GEO APP */

define('BP_GEO_SECRET', 'bp-geo-' . hash('sha256', DB_PASSWORD . DB_NAME));

add_action('rest_api_init', function() {
	register_rest_route('bp-geo/v1', '/login',   ['methods' => ['POST','OPTIONS'], 'callback' => 'bp_geo_login',   'permission_callback' => '__return_true']);
	register_rest_route('bp-geo/v1', '/submit',  ['methods' => ['POST','OPTIONS'], 'callback' => 'bp_geo_submit',  'permission_callback' => '__return_true']);
	register_rest_route('bp-geo/v1', '/verify',  ['methods' => ['GET','OPTIONS'],  'callback' => 'bp_geo_verify',  'permission_callback' => '__return_true']);
	register_rest_route('bp-geo/v1', '/geocode', ['methods' => ['GET','OPTIONS'],  'callback' => 'bp_geo_geocode', 'permission_callback' => '__return_true']);
	register_rest_route('bp-geo/v1', '/upload',  ['methods' => ['POST','OPTIONS'], 'callback' => 'bp_geo_upload',  'permission_callback' => '__return_true']);
});

// ── CORS ──────────────────────────────────────────────────────
add_action('init', function() {
	if (isset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']) &&
		$_SERVER['REQUEST_METHOD'] === 'OPTIONS' &&
		strpos($_SERVER['REQUEST_URI'], '/bp-geo/') !== false) {
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
		header('Access-Control-Allow-Headers: Content-Type, X-BP-Token');
		http_response_code(200);
		exit();
	}
});

add_filter('rest_pre_serve_request', function($served, $result, $request) {
	if (strpos($request->get_route(), '/bp-geo/') !== false) {
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
		header('Access-Control-Allow-Headers: Content-Type, X-BP-Token');
	}
	return $served;
}, 10, 3);

// ── Token auth for ALL REST requests (media uploads, geocode, etc.) ──
// Uses determine_current_user so WP permission checks see the authenticated
// user before the capability check on /wp/v2/media fires.
add_filter('determine_current_user', function($user_id) {
	if (!defined('REST_REQUEST') || !REST_REQUEST) return $user_id;
	if ($user_id) return $user_id; // already authenticated
	$token = $_SERVER['HTTP_X_BP_TOKEN'] ?? '';
	if (empty($token)) return $user_id;
	$user = bp_geo_verify_token($token);
	return $user ? $user->ID : $user_id;
}, 20);

// ── Token helpers ─────────────────────────────────────────────
function bp_geo_generate_token($user_id) {
	$expires = time() + (30 * 24 * 60 * 60);
	$data    = $user_id . '|' . $expires;
	$sig     = hash_hmac('sha256', $data, BP_GEO_SECRET);
	return base64_encode($data . '|' . $sig);
}

function bp_geo_verify_token($token) {
	if (empty($token)) return false;
	try {
		$decoded = base64_decode($token);
		$parts   = explode('|', $decoded);
		if (count($parts) !== 3) return false;
		[$user_id, $expires, $sig] = $parts;
		if (time() > (int)$expires) return false;
		$expected = hash_hmac('sha256', $user_id . '|' . $expires, BP_GEO_SECRET);
		if (!hash_equals($expected, $sig)) return false;
		return get_user_by('id', (int)$user_id) ?: false;
	} catch(Exception $e) { return false; }
}

// ── LOGIN ─────────────────────────────────────────────────────
function bp_geo_login(WP_REST_Request $request) {
	$body     = json_decode($request->get_body(), true);
	$username = sanitize_text_field($body['username'] ?? '');
	$password = $body['password'] ?? '';

	if (empty($username) || empty($password))
		return new WP_Error('missing_fields', 'Username and password required.', ['status' => 400]);

	$user = wp_authenticate($username, $password);
	if (is_wp_error($user))
		return new WP_Error('invalid_credentials', 'Invalid username or password.', ['status' => 401]);

	return rest_ensure_response([
		'token'        => bp_geo_generate_token($user->ID),
		'display_name' => $user->display_name,
		'site_name'    => bp_business_name(),
		'site_url'     => get_site_url(),
	]);
}

// ── VERIFY ────────────────────────────────────────────────────
function bp_geo_verify(WP_REST_Request $request) {
	$user = bp_geo_verify_token($request->get_header('X-BP-Token'));
	if (!$user)
		return new WP_Error('invalid_token', 'Token invalid or expired.', ['status' => 401]);
	return rest_ensure_response(['valid' => true, 'display_name' => $user->display_name]);
}

// ── GEOCODE ───────────────────────────────────────────────────
// Proxy to Google Maps Geocoding API using the site's _PLACES_API key.
// Fixes house number retrieval and guarantees a clean 2-letter state abbreviation.
function bp_geo_geocode(WP_REST_Request $request) {
	$user = bp_geo_verify_token($request->get_header('X-BP-Token'));
	if (!$user)
		return new WP_Error('invalid_token', 'Token invalid or expired.', ['status' => 401]);

	$lat = (float)($request->get_param('lat') ?? 0);
	$lon = (float)($request->get_param('lon') ?? 0);

	if (!$lat || !$lon)
		return new WP_Error('missing_coords', 'lat and lon parameters are required.', ['status' => 400]);

	$res = bp_geo_reverse_geocode($lat, $lon);
	return is_wp_error($res) ? $res : rest_ensure_response($res);
}

// GPS → street/city/state/zip/county via Google (the site's _PLACES_API key). Shared by the GEO app's
// /geocode route and the Site Pulse Jobsites "Use my location" button. Returns an array or WP_Error.
function bp_geo_reverse_geocode(float $lat, float $lon) {
	if (!defined('_PLACES_API') || !_PLACES_API)
		return new WP_Error('no_api_key', 'Google Maps API key not configured on this site.', ['status' => 503]);

	$url = add_query_arg([
		'latlng' => $lat . ',' . $lon,
		'key'    => _PLACES_API,
	], 'https://maps.googleapis.com/maps/api/geocode/json');

	$response = wp_remote_get($url, ['timeout' => 10]);
	if (is_wp_error($response))
		return new WP_Error('geocode_error', $response->get_error_message(), ['status' => 503]);

	$body = json_decode(wp_remote_retrieve_body($response), true);

	if (($body['status'] ?? '') !== 'OK' || empty($body['results']))
		return new WP_Error('no_results', 'No geocode results from Google Maps.', ['status' => 503]);

	$components   = $body['results'][0]['address_components'] ?? [];
	$house_number = '';
	$road         = '';
	$city         = '';
	$state        = '';
	$zip          = '';
	$county       = '';

	foreach ($components as $c) {
		$types = $c['types'] ?? [];
		if (in_array('street_number',              $types)) $house_number = $c['long_name'];
		if (in_array('route',                       $types)) $road         = $c['long_name'];
		if (in_array('locality',                    $types)) $city         = $c['long_name'];
		if (in_array('administrative_area_level_1', $types)) $state        = $c['short_name']; // always 2-letter
		if (in_array('postal_code',                 $types)) $zip          = $c['long_name'];
		if (in_array('administrative_area_level_2', $types)) $county       = $c['long_name'];
	}

	// Fallback for city — some rural areas return no locality component
	if (!$city) {
		foreach ($components as $c) {
			$types = $c['types'] ?? [];
			if (in_array('neighborhood', $types) || in_array('sublocality', $types) || in_array('administrative_area_level_3', $types)) {
				$city = $c['long_name'];
				break;
			}
		}
	}

	return [
		'house_number' => $house_number,
		'road'         => $road,
		'city'         => $city,
		'state'        => $state,
		'zip'          => $zip,
		'county'       => $county,
		'lat'          => $lat,
		'lon'          => $lon,
	];
}

// ── UPLOAD ────────────────────────────────────────────────────
// Custom photo upload endpoint — bypasses /wp/v2/media capability check
// (upload_files) which field tech accounts may not have.
function bp_geo_upload(WP_REST_Request $request) {
	$user = bp_geo_verify_token($request->get_header('X-BP-Token'));
	if (!$user)
		return new WP_Error('invalid_token', 'Token invalid or expired.', ['status' => 401]);

	if (empty($_FILES['file']))
		return new WP_Error('no_file', 'No file received.', ['status' => 400]);

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	wp_set_current_user($user->ID);

	$file = wp_handle_upload($_FILES['file'], ['test_form' => false]);

	if (!empty($file['error']))
		return new WP_Error('upload_failed', $file['error'], ['status' => 500]);

	$title = sanitize_text_field($_POST['title'] ?? basename($file['file']));

	$attach_id = wp_insert_attachment([
		'post_mime_type' => $file['type'],
		'post_title'     => $title,
		'post_content'   => '',
		'post_status'    => 'inherit',
		'post_author'    => $user->ID,
	], $file['file']);

	if (is_wp_error($attach_id))
		return new WP_Error('attach_failed', $attach_id->get_error_message(), ['status' => 500]);

	wp_update_attachment_metadata($attach_id, wp_generate_attachment_metadata($attach_id, $file['file']));

	return rest_ensure_response(['id' => $attach_id, 'url' => $file['url']]);
}

// ── SUBMIT ────────────────────────────────────────────────────
// GEO app → shared save. The app's payload shape is mapped onto bp_geo_save_jobsite(), which also backs
// the Site Pulse Jobsites module, so both paths create jobsites identically.
function bp_geo_submit(WP_REST_Request $request) {
	$user = bp_geo_verify_token($request->get_header('X-BP-Token'));
	if (!$user)
		return new WP_Error('invalid_token', 'Token invalid or expired. Please log in again.', ['status' => 401]);

	$body = json_decode($request->get_body(), true);
	$meta = $body['meta'] ?? [];

	$photos = [];
	for ($n = 1; $n <= 4; $n++) $photos[$n] = intval($meta["jobsite_photo_{$n}"] ?? 0);

	wp_set_current_user($user->ID);

	$res = bp_geo_save_jobsite([
		// The app labels the customer field bp_technician_name (historical).
		'customer'    => $body['title'] ?? ($meta['bp_technician_name'] ?? ''),
		'description' => $body['content'] ?? '',
		'address'     => $meta['address'] ?? '',
		'city'        => $meta['city'] ?? '',
		'state'       => $meta['state'] ?? '',
		'zip'         => $meta['zip'] ?? '',
		'job_date'    => $meta['job_date'] ?? '',
		'photos'      => $photos,
		'lat'         => $meta['bp_geo_lat'] ?? '',
		'lon'         => $meta['bp_geo_lon'] ?? '',
		'county'      => $meta['bp_geo_county'] ?? '',
		'source'      => 'Battle Plan GEO App',
	], 0, (int) $user->ID);

	if (is_wp_error($res)) {
		$code = $res->get_error_code() === 'missing_fields' ? 400 : 500;
		return new WP_Error($res->get_error_code(), $res->get_error_message(), ['status' => $code]);
	}

	// No 'link' on a held duplicate on purpose: a draft permalink 404s for the tech who taps it.
	// The app only checks res.ok, so this still lands on its success screen.
	if ($res['duplicate_of']) {
		return rest_ensure_response([
			'id'      => $res['id'],
			'status'  => 'draft',
			'message' => 'Jobsite saved and held for review — it looks like a repeat of a recent entry.',
		]);
	}

	return rest_ensure_response([
		'id'      => $res['id'],
		'link'    => get_permalink($res['id']),
		'status'  => $res['status'],
		'message' => 'Jobsite submitted successfully.',
	]);
}

// ── JOB DATE: ONE STORAGE FORMAT ──────────────────────────────
// ACF's native storage for a date field is Ymd (20260628) — what the editor saves. Code paths (the GEO app,
// Site Pulse, the HCP / Company Cam / Workiz importers) passed Y-m-d instead, so the meta held both, and
// anything sorting by it as a string (the archive's meta_key order, the Site Pulse list) mis-ordered them.
// Every writer goes through update_field(), so normalizing here covers them all, now and later.
add_filter( 'acf/update_value/name=job_date', 'bp_geo_normalize_job_date', 10, 1 );
function bp_geo_normalize_job_date( $value ) {
	$v = trim( (string) $value );
	if ( $v === '' || preg_match( '/^\d{8}$/', $v ) ) return $v;
	$ts = strtotime( $v );
	return $ts ? gmdate( 'Ymd', $ts ) : $v;
}

// One-time: convert the Y-m-d job dates already stored to Ymd.
add_action( 'init', function () {
	if ( get_option( 'bp_geo_job_date_ymd_v1' ) ) return;
	global $wpdb;
	$wpdb->query(
		"UPDATE {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'jobsite_geo'
		 SET pm.meta_value = REPLACE( pm.meta_value, '-', '' )
		 WHERE pm.meta_key = 'job_date' AND pm.meta_value REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'"
	);
	update_option( 'bp_geo_job_date_ymd_v1', '1' );
}, 20 );

// ── SHARED SAVE ───────────────────────────────────────────────
/**
 * Create or update a jobsite from plain values — the ONE save path behind the GEO app (bp_geo_submit) and
 * the Site Pulse Jobsites module. It works from any request type: the save_post hooks are held off with
 * $GLOBALS['bp_jobsite_setup_running'] (otherwise battleplan_saveJobsite skips under admin-ajax, and
 * bp_geo_validate_required_fields would redirect + exit mid-JSON), bp_jobsite_setup() is called directly
 * once the fields exist, and the AI rewrite is QUEUED (bp_geo_ai_rewrite_cron) rather than run inline, so
 * the save returns in a second instead of waiting on the Anthropic call.
 *
 * $data (create needs customer, address, city, description; on update only the keys present change):
 *   customer, description, address, city, state, zip, job_date (Y-m-d), priority (bool),
 *   photos   [1..4 => attachment id, 0 = clear the slot]   captions [1..4 => text, '' = let AI write it]
 *   lat, lon, county (GPS from the app), source (submission label, create only),
 *   ai (bool)      — on update: rewrite the description with AI again (create always does)
 *   keep_text (bool) — the description was already AI-polished in the form: any AI run this save queues
 *                      only classifies (service page), it doesn't overwrite the text
 *   publish (bool) — on update: publish a held draft (e.g. a reviewed possible-duplicate)
 *
 * New posts publish unless they look like a repeat of a recent entry (bp_geo_find_recent_duplicate), in
 * which case they're held as a draft and Glendon is emailed. Returns ['id','status','duplicate_of'] or
 * WP_Error ('missing_fields' | 'not_found' | 'insert_failed').
 */
function bp_geo_save_jobsite(array $data, int $post_id = 0, int $author = 0) {
	$is_new = $post_id === 0;
	if (!$is_new && get_post_type($post_id) !== 'jobsite_geo') return new WP_Error('not_found', 'Jobsite not found.');

	$txt = static function ($k) use ($data) { return array_key_exists($k, $data) ? sanitize_text_field((string) $data[$k]) : null; };
	$customer = $txt('customer');
	$address  = $txt('address');
	$city     = $txt('city');
	$state    = $txt('state');
	$zip      = $txt('zip');
	$date     = $txt('job_date');
	$desc     = array_key_exists('description', $data) ? sanitize_textarea_field((string) $data['description']) : null;

	// Older app builds (and people typing manually) put the ZIP on the end of the street line —
	// "Zoysia Ln. 75252". Split it back out so the ZIP is populated and the geocoder gets a clean street.
	if ($address !== null && (string) $zip === '' && preg_match('/[\s,]+(\d{5}(?:-\d{4})?)\.?$/', $address, $m)) {
		$prefix = substr($address, 0, strrpos($address, $m[0]));
		// Guard against "PO Box 12345" / "Unit 40506" — a box or unit number is not a ZIP.
		if (!preg_match('/\b(?:box|apt|ste|suite|unit|#)\s*$/i', $prefix)) {
			$zip     = $m[1];
			$address = rtrim($prefix, " \t,");
		}
	}
	if ($state !== null && $state !== '') $state = strtoupper(bp_geo_normalize_state($state));
	if ($date !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = '';

	// Required fields — on create from the input, on update from input-or-current.
	$geo_opts = get_option('jobsite_geo');
	if ($is_new) {
		if ((string) $state === '') $state = strtoupper((string) ($geo_opts['default_state'] ?? ''));
		if ((string) $date === '')  $date  = current_time('Y-m-d');
		if ((string) $customer === '' || (string) $address === '' || (string) $city === '' || (string) $desc === '')
			return new WP_Error('missing_fields', 'Customer name, address, city, and description are required.');
	} else {
		foreach (['customer' => $customer, 'address' => $address, 'city' => $city, 'state' => $state, 'description' => $desc] as $k => $v) {
			if ($v !== null && $v === '') return new WP_Error('missing_fields', ucfirst($k) . ' can\'t be empty.');
		}
	}

	$old_addr  = $is_new ? '' : (string) get_post_meta($post_id, 'address', true);
	$old_city  = $is_new ? '' : (string) get_post_meta($post_id, 'city', true);
	$old_state = $is_new ? '' : strtoupper((string) get_post_meta($post_id, 'state', true));
	$old_slots = $is_new ? [] : bp_geo_photo_slot_ids($post_id);

	$GLOBALS['bp_jobsite_setup_running'] = true;

	if ($is_new) {
		// Created as a draft so nothing publish-side fires before the fields exist; published below.
		$post_id = wp_insert_post([
			'post_title'   => $customer,
			'post_content' => $desc,
			'post_status'  => 'draft',
			'post_type'    => 'jobsite_geo',
			'post_author'  => $author ?: get_current_user_id(),
		], true);
		if (is_wp_error($post_id)) {
			unset($GLOBALS['bp_jobsite_setup_running']);
			return new WP_Error('insert_failed', $post_id->get_error_message());
		}
	} else {
		$upd = ['ID' => $post_id];
		if ($customer !== null) $upd['post_title'] = $customer;
		if ($desc !== null && $desc !== wp_strip_all_tags(get_post_field('post_content', $post_id))) $upd['post_content'] = $desc;
		if (count($upd) > 1) wp_update_post($upd);
	}

	// ── ACF fields (by name; update_field skips ACF's form validation, so the checks above stand in) ──
	foreach (['job_date' => $date, 'address' => $address, 'city' => $city, 'state' => $state, 'zip' => $zip] as $field => $val) {
		if ($val !== null) update_field($field, $val, $post_id);
	}
	if (array_key_exists('priority', $data)) update_field('is_priority_job', !empty($data['priority']) ? ['1'] : [], $post_id);

	// Photos: a changed or cleared slot drops its old caption so the new photo gets its own (AI) one.
	$photos   = is_array($data['photos'] ?? null) ? $data['photos'] : [];
	$captions = is_array($data['captions'] ?? null) ? $data['captions'] : [];
	for ($n = 1; $n <= 4; $n++) {
		$slot = "jobsite_photo_{$n}";
		if (array_key_exists($n, $photos)) {
			$aid = (int) $photos[$n];
			if ($aid && get_post_type($aid) !== 'attachment') $aid = 0;
			if ($aid !== (int) ($old_slots[$slot] ?? 0)) {
				update_field($slot, $aid ?: '', $post_id);
				if (!array_key_exists($n, $captions)) update_field("{$slot}_alt", '', $post_id);
			}
			// Unattached uploads (GEO app, Site Pulse) get parented here — they then count as this jobsite's
			// photos (deleted with it, never by another post) — and filed under the Jobsite GEO image category.
			if ($aid && !(int) get_post_field('post_parent', $aid)) {
				wp_update_post(['ID' => $aid, 'post_parent' => $post_id]);
				if (taxonomy_exists('image-categories')) {
					if (!term_exists('Jobsite GEO', 'image-categories')) wp_insert_term('Jobsite GEO', 'image-categories');
					wp_set_object_terms($aid, 'Jobsite GEO', 'image-categories', true);
				}
			}
		}
		if (array_key_exists($n, $captions)) update_field("{$slot}_alt", sanitize_text_field((string) $captions[$n]), $post_id);
	}

	// ── Post meta ──
	if ($is_new) {
		update_post_meta($post_id, 'bp_raw_description',   $desc);
		update_post_meta($post_id, 'bp_submission_source', sanitize_text_field((string) ($data['source'] ?? 'Battle Plan GEO App')));
	}
	if ($customer !== null) update_post_meta($post_id, 'bp_customer_name', $customer);
	if (!empty($data['lat']) && !empty($data['lon'])) {
		update_post_meta($post_id, 'bp_geo_lat',    sanitize_text_field((string) $data['lat']));
		update_post_meta($post_id, 'bp_geo_lon',    sanitize_text_field((string) $data['lon']));
		update_post_meta($post_id, 'bp_geo_county', sanitize_text_field((string) ($data['county'] ?? '')));
	} elseif (!$is_new && (($address !== null && $address !== $old_addr) || ($city !== null && strcasecmp($city, $old_city) !== 0))) {
		// Address edited by hand — the old GPS fix no longer describes it; let setup geocode the new one.
		delete_post_meta($post_id, 'bp_geo_lat');
		delete_post_meta($post_id, 'bp_geo_lon');
	}

	// Geocode, service-area tag, testimonial link, photo alt/caption crons, featured image.
	bp_jobsite_setup($post_id, '');

	// Photos that fell out of every slot are deleted, same as removing them in the editor.
	if ($old_slots) {
		$removed = array_diff(array_filter($old_slots), array_filter(bp_geo_photo_slot_ids($post_id)));
		foreach (array_unique($removed) as $aid) bp_geo_drop_photo($aid, $post_id);
		if ($removed) bp_geo_compact_photo_slots($post_id);
		$thumb = (int) get_field('jobsite_photo_1', $post_id);
		$thumb ? set_post_thumbnail($post_id, $thumb) : delete_post_thumbnail($post_id);
	}

	// ── Duplicate guard (new posts only) — hold it back instead of publishing a second page ──
	$dupe_of = 0;
	if ($is_new) {
		$dupe_of = bp_geo_find_recent_duplicate($customer, $post_id);
		if ($dupe_of) {
			unset($GLOBALS['bp_jobsite_setup_running']);
			update_post_meta($post_id, 'bp_geo_duplicate_of', $dupe_of);
			bp_geo_email_possible_duplicate($post_id, $dupe_of);
			error_log("bp_geo_save_jobsite: post {$post_id} held as a draft — looks like a repeat of {$dupe_of}.");
			return ['id' => $post_id, 'status' => 'draft', 'duplicate_of' => $dupe_of];
		}
	}

	$was_draft = get_post_status($post_id) !== 'publish';
	if ($is_new || ($was_draft && !empty($data['publish']))) {
		wp_update_post(['ID' => $post_id, 'post_status' => 'publish']);
		delete_post_meta($post_id, 'bp_geo_duplicate_of');
	}
	unset($GLOBALS['bp_jobsite_setup_running']);

	// ── AI rewrite: first publish, an explicit re-run, or a moved job (the copy and its /service/ page name
	// the city). Queued, not inline; spawn_cron() kicks it off right away instead of on the next visit.
	$status = get_post_status($post_id);
	$moved  = !$is_new && (($city !== null && strcasecmp($city, $old_city) !== 0) || ($state !== null && $state !== $old_state));
	if ($status === 'publish' && ($is_new || $was_draft || !empty($data['ai']) || $moved)) {
		if (!$is_new) delete_post_meta($post_id, BP_GEO_FIELD_AI_RAN);
		// Already AI-polished in the form (keep_text): the queued run classifies only, the text stays as saved.
		if (!empty($data['keep_text'])) update_post_meta($post_id, 'bp_geo_keep_text', '1');
		if (!wp_next_scheduled('bp_geo_ai_rewrite_cron', [$post_id])) wp_schedule_single_event(time() + 5, 'bp_geo_ai_rewrite_cron', [$post_id]);
		if (function_exists('spawn_cron')) spawn_cron();
	}

	return ['id' => $post_id, 'status' => $status, 'duplicate_of' => 0];
}

// ── DUPLICATE GUARD ───────────────────────────────────────────
// A jobsite is the worst network a phone ever sees, and the write can land while
// the response never makes it back — the tech sees "Submission failed", taps
// Submit again, and the site ends up with debbie-rollins AND debbie-rollins-2.
//
// Same customer name inside 48 hours is far more likely to be that than two real
// visits, so the second one is held as a draft and Glendon gets an email to judge
// it, rather than a duplicate page going live. A genuine repeat visit just needs
// the Publish button — the AI rewrite and taxonomy still fire on first publish.
//
// Returns the ID of the earlier post it looks like a repeat of, or 0.
function bp_geo_find_recent_duplicate(string $title, int $exclude_id = 0, int $hours = 48): int {
	$key = bp_match_key_from_title($title);
	if ($key === '') return 0;

	// Bounded by the date window, so there's no posts_per_page cap that could
	// silently scroll a duplicate out of view on a busy day.
	$recent = get_posts([
		'post_type'      => BP_GEO_CPT,
		'post_status'    => ['publish', 'draft', 'pending', 'future', 'private'],
		'posts_per_page' => -1,
		'orderby'        => 'date',
		'order'          => 'DESC',
		'date_query'     => [[ 'after' => $hours . ' hours ago' ]],
		'post__not_in'   => $exclude_id ? [$exclude_id] : [],
		'no_found_rows'  => true,
	]);

	foreach ($recent as $p) {
		if (bp_match_key_from_title($p->post_title) === $key) return (int) $p->ID;
	}

	return 0;
}

// One card per entry so the two can be compared without opening both.
function bp_geo_dupe_card($post, string $heading): string {
	$addr = trim(implode(', ', array_filter([
		(string) get_post_meta($post->ID, BP_GEO_FIELD_ADDRESS, true),
		(string) get_post_meta($post->ID, BP_GEO_FIELD_CITY,    true),
		(string) get_post_meta($post->ID, BP_GEO_FIELD_STATE,   true),
	])), ', ');

	$desc = trim(bp_decode_text(wp_strip_all_tags($post->post_content)));
	if (mb_strlen($desc) > 400) $desc = mb_substr($desc, 0, 400) . '…';

	$who    = get_the_author_meta('display_name', (int) $post->post_author);
	$photos = 0;
	foreach (['jobsite_photo_1','jobsite_photo_2','jobsite_photo_3','jobsite_photo_4'] as $f) {
		if ((int) get_post_meta($post->ID, $f, true)) $photos++;
	}

	// admin_url(), not get_edit_post_link() — that one is permission-scoped to
	// whichever tech happened to be logged in when this ran.
	$edit = admin_url('post.php?post=' . (int) $post->ID . '&action=edit');

	$html  = '<div style="border:1px solid #e2e2e2;border-radius:8px;padding:14px 16px;margin:0 0 14px;">';
	$html .= '<p style="margin:0 0 6px;font-size:12px;color:#888;text-transform:uppercase;letter-spacing:.05em;">' . esc_html($heading) . '</p>';
	$html .= '<p style="margin:0 0 4px;font-size:15px;font-weight:bold;">' . esc_html(bp_decode_text($post->post_title)) . '</p>';
	if ($addr) $html .= '<p style="margin:0 0 4px;color:#555;">' . esc_html(bp_decode_text($addr)) . '</p>';
	$html .= '<p style="margin:0 0 10px;color:#666;font-size:13px;">'
	       . esc_html(mysql2date('M j, Y g:i a', $post->post_date))
	       . ' &middot; ' . esc_html($post->post_status)
	       . ' &middot; ' . ($photos ? $photos . ' ' . _n('photo', 'photos', $photos) : 'no photos')
	       . ($who ? ' &middot; ' . esc_html($who) : '') . '</p>';
	if ($desc) $html .= '<p style="margin:0 0 12px;line-height:1.5;">' . esc_html($desc) . '</p>';
	$html .= '<a href="' . esc_url($edit) . '" style="display:inline-block;background:#2271b1;color:#fff;text-decoration:none;padding:8px 15px;border-radius:6px;font-size:13px;font-weight:bold;">Open in editor</a>';
	$html .= '</div>';

	return $html;
}

function bp_geo_email_possible_duplicate(int $post_id, int $original_id): void {
	if (!function_exists('emailMe')) return;

	$new  = get_post($post_id);
	$orig = get_post($original_id);
	if (!$new || !$orig) return;

	$secs = abs(strtotime($new->post_date_gmt) - strtotime($orig->post_date_gmt));
	if ($secs < 3600) {
		$mins = max(1, (int) round($secs / 60));
		$gap  = $mins . ' ' . _n('minute', 'minutes', $mins);
	} else {
		$gap = round($secs / 3600, 1) . ' hours';
	}

	$site = bp_business_name();

	$body  = '<div style="max-width:640px;margin:0 auto;font-family:Arial,Helvetica,sans-serif;color:#222;">';
	$body .= '<p style="font-size:16px;margin:0 0 6px;">The GEO app posted a jobsite on <strong>' . esc_html($site) . '</strong> for a customer who already had one ' . esc_html($gap) . ' earlier.</p>';
	$body .= '<p style="margin:0 0 18px;color:#555;">The new entry is <strong>held as a draft</strong> so it cannot publish a second page. If the visit was real, publish it and the usual AI rewrite runs. If the app double-submitted, trash it.</p>';
	$body .= bp_geo_dupe_card($new,  'New — held as a draft');
	$body .= bp_geo_dupe_card($orig, 'Already on the site');
	$body .= '</div>';

	emailMe($site . ': Possible duplicate jobsite — ' . bp_decode_text($new->post_title), $body);
}

// ============================================================
// END BATTLE PLAN GEO APP
// ============================================================
