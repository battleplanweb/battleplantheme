<?php defined( 'ABSPATH' ) || exit; /* The template for displaying archive pages for "jobsite_geo" post type */

bp_inline_minified_css( get_template_directory() . '/style-posts.css' );
bp_inline_minified_css( get_template_directory() . '/style-jobsite_geo.css' );
bp_enqueue_script( 'battleplan-script-jobsite_geo', 'script-jobsite_geo', [], ['strategy' => 'defer'] );
bp_enqueue_script( 'battleplan-script-lightbox', 'script-lightbox', ['battleplan-script-pages'] );
bp_inline_minified_css( get_template_directory() . '/style-lightbox.css' );

get_header(); ?>

<div id="primary" class="site-main" role="main" aria-label="main content">

	<?php bp_before_site_main_inner(); ?>

	<div class="site-main-inner">

		<?php bp_before_the_content(); ?>

		<?php if ( have_posts() ) :
			$grid = "1";
			$valign = "start";
			$showThumb = "false";
			$picSize = "1/4";
			$testimonialImg = "left";
			$sectionWidth = "default";

			$buildUpdate = "";
			$lat_lng = array();
			$projects = array();
			$linkedServices = array();
			$townServiceUrls = is_tax('jobsite_geo-services') ? bp_geo_town_service_urls() : array();
			$pageUrl = is_tax() ? get_term_link( get_queried_object() ) : get_post_type_archive_link( 'jobsite_geo' );
			if ( is_wp_error( $pageUrl ) || ! $pageUrl ) $pageUrl = home_url( '/' );

			if ( function_exists( 'overrideArchive' ) ) { overrideArchive( get_post_type() ); }

			$testImgOrder = $testimonialImg == "left" ? 2 : 0;

		// Build Archive
			while ( have_posts() ) : the_post();
				$name = trim(get_the_title(), ' ');
				$address = trim(esc_attr(get_field( "address" )), ' ');
				$city = trim(esc_attr(get_field( "city" )), ' ');
				$state = trim(strtoupper(esc_attr(get_field( "state" ))), ' ');
				$location = bp_format_location($city.'-'.$state);
				$imgs[0] = esc_attr(get_field( "jobsite_photo_1"));
				$imgs[1] = esc_attr(get_field( "jobsite_photo_2"));
				$imgs[2] = esc_attr(get_field( "jobsite_photo_3"));
				$imgs[3]= esc_attr(get_field( "jobsite_photo_4"));
				$alt[0] = get_field( "jobsite_photo_1_alt");
				$alt[1] = get_field( "jobsite_photo_2_alt");
				$alt[2] = get_field( "jobsite_photo_3_alt");
				$alt[3] = get_field( "jobsite_photo_4_alt");
				$imgs = array_filter($imgs);
				$imgNum = count($imgs);
				$alt = array_filter($alt);
				$jobDesc = wp_kses_post( bp_fix_entities( get_the_content() ) );
				$review = esc_attr(get_field( "review"));
				$geocode = get_post_meta(get_the_ID(), 'geocode');
				if ( $geocode ) $lat_lng[] = $geocode[0]['lat'].', '.$geocode[0]['lng'];

				if ( $review == '' ) :
					$query = bp_WP_Query('testimonials', [
						'posts_per_page' => -1,
						'post_status'    => 'publish'
					]);

					if ($query->have_posts()) : while ($query->have_posts()) : $query->the_post();
						if (get_the_title() === $name) :
							$review = get_the_ID();
							break;
						endif;
					endwhile; endif;

					wp_reset_postdata();
				endif;

				$buildUpdate .= '[section width="'.$sectionWidth.'" name="jobsite-'.get_the_ID().'" class="archive-content archive-'.get_post_type().$addTags.$addClass.'"][layout grid="'.$grid.'" valign="'.$valign.'"]';

				$buildUpdate .= '[col]';
				$buildUpdate .= '<div class="jobsite-entry count-'.$imgNum.'">';
				$buildUpdate .= '<div class="jobsite-description'.( $imgNum >= 3 ? ' span-all' : '' ).'">';
				$headline   = trim( (string) get_post_meta( get_the_ID(), BP_GEO_FIELD_HEADLINE, true ) );
				$linkPhrase = trim( (string) get_post_meta( get_the_ID(), BP_GEO_FIELD_LINK_PHRASE, true ) );
				if ( bp_geo_job_needs_card_data( get_the_ID() ) ) bp_geo_queue_headline( get_the_ID() );

				$typeSlugs   = wp_get_post_terms( get_the_ID(), 'jobsite_geo-service-types', array( 'fields' => 'slugs' ) );
				$typeSlug    = ( ! is_wp_error( $typeSlugs ) && $typeSlugs ) ? $typeSlugs[0] : '';
				$serviceName = $typeSlug ? bp_format_service( $typeSlug ) : '';
				$serviceUrl  = bp_geo_job_service_url( get_the_ID(), $typeSlug );
				if ( $serviceUrl && $linkPhrase !== '' && ! isset( $linkedServices[ $serviceUrl ] ) ) {
					$linkedDesc = bp_geo_link_phrase( $jobDesc, $linkPhrase, $serviceUrl );
					if ( $linkedDesc !== $jobDesc ) {
						$jobDesc = $linkedDesc;
						$linkedServices[ $serviceUrl ] = true;
					}
				}

				if ( $townServiceUrls ) {
					foreach ( bp_geo_parse_mentions( get_post_meta( get_the_ID(), BP_GEO_FIELD_MENTIONS, true ) ) as $mention ) {
						$mentionUrl = $townServiceUrls[ $mention['service'] ] ?? '';
						if ( ! $mentionUrl || isset( $linkedServices[ $mentionUrl ] ) ) continue;
						$linkedDesc = bp_geo_link_phrase( $jobDesc, $mention['phrase'], $mentionUrl );
						if ( $linkedDesc !== $jobDesc ) {
							$jobDesc = $linkedDesc;
							$linkedServices[ $mentionUrl ] = true;
						}
					}
				}

				if ( $headline !== '' ) $buildUpdate .= '<h3 class="jobsite_geo-job_headline">'.esc_html($headline).'</h3>';
				$buildUpdate .= '<div class="jobsite_geo-job_meta"><p>'.( $serviceName !== '' ? esc_html($serviceName).' · ' : '' ).$location.'</p></div>';
				// bp_wpautop, not a hand-wrapped <p>: the framework removes wpautop from
				// the_content globally (functions.php), so a multi-paragraph description
				// arrives as one blob of newlines and collapsed into a single paragraph.
				// Same pattern as the intro content below — built here, do_shortcode'd
				// once more when the whole $buildUpdate renders at the bottom of the file.
				$buildUpdate .= bp_wpautop( $jobDesc ).'</div>';
				$cleanedJobDesc = trim( bp_decode_text( wp_strip_all_tags( $jobDesc ) ) );
				$img = $imgs ? wp_get_attachment_image_src( reset($imgs), 'full' ) : array('');

				// Each job is a completed piece of work, not an event or a check-in: a CreativeWork
				// (project record) whose subject is the Service and whose creator is the business.
				// Locality only — the street address and exact coordinates are a customer's home.
				// Only emit a property when it's present and the right type (Google flags blanks).
				$zip        = trim( (string) get_field( 'zip' ) );
				$rawDate    = get_field( 'job_date' );
				$jobIsoDate = $rawDate ? date( 'Y-m-d', strtotime( $rawDate ) ) : '';

				$placeAddr = array( '@type' => 'PostalAddress', 'addressCountry' => 'US' );
				if ( $city !== '' )  $placeAddr['addressLocality'] = bp_decode_text( $city );
				if ( $state !== '' ) $placeAddr['addressRegion']   = $state;
				if ( $zip !== '' )   $placeAddr['postalCode']      = $zip;

				$project = array(
					'@type'           => 'CreativeWork',
					'@id'             => $pageUrl . '#jobsite-' . get_the_ID(),
					'name'            => $headline !== '' ? $headline : trim( ( $serviceName ? $serviceName.' in ' : '' ).$location ),
					'description'     => $cleanedJobDesc,
					'contentLocation' => array( '@type' => 'Place', 'address' => $placeAddr ),
					'creator'         => array( '@id' => home_url('#organization') ),
				);
				if ( $serviceName !== '' ) {
					$project['about'] = array( '@type' => 'Service', 'serviceType' => $serviceName, 'provider' => array( '@id' => home_url('#organization') ) );
					if ( $serviceUrl ) $project['about']['url'] = $serviceUrl;
				}
				if ( $jobIsoDate )      $project['dateCreated'] = $jobIsoDate;
				if ( ! empty($img[0]) ) $project['image']       = $img[0];
				$projects[] = $project;


				// Card grid: the description sits in the 1fr column and each photo
				// gets its own equal column beside it (content + pic + pic …). Photos
				// crop to a uniform 2:3 tile via CSS object-fit — same width/height
				// regardless of source, no thumbnail regeneration — and the full-size
				// original opens in the shared lightbox. .jobsite-photos is
				// display:contents so each <figure> is a direct grid item of
				// .jobsite-entry. Caption = the photo's alt text.
				$buildUpdate .= '<div class="jobsite-photos lightbox">';
				// The tile is a SQUARE (aspect-ratio 1/1, capped at 320px) filled with
				// object-fit:cover, and it grows another 6% on hover — so the image has to cover
				// 320x320, not merely be 320 WIDE. 'third-s'/'half-s' are width-constrained and
				// UNCROPPED (320x99999 / 480x99999), so a 16:9 photo came back 320x180 and the
				// browser stretched it 1.78x to fill the square. 'thumbnail' is a 320x320 hard
				// crop, already generated on every attachment, so it fills the tile exactly.
				$thumbSize = 'thumbnail';
				foreach ( $imgs as $k => $imgId ) :
					$thumb = wp_get_attachment_image_src( $imgId, $thumbSize );
					$full  = wp_get_attachment_image_src( $imgId, 'full' );
					if ( ! $thumb ) continue;
					$thisAlt = isset($alt[$k]) ? trim((string)$alt[$k]) : '';

					// Smart crop: AI-detected subject position (CSS object-position).
					// Falls back to the CSS default (centered) when no focus is stored.
					$focus = get_post_meta( $imgId, '_bp_focus_position', true );
					$focusStyle = $focus ? ' style="object-position:'.esc_attr($focus).'"' : '';

					// Anchor mirrors [get-gallery] exactly (link-archive link-gallery +
					// data-gallery + data-effect/zoomable/draggable, img-gallery) so the
					// same proprietary lightbox/slider binds to these photos. data-gallery
					// is per-job so the slider cycles only that job's photos.
					$buildUpdate .= '<figure class="jobsite-photo">';
					$buildUpdate .=   '<a class="link-archive link-gallery jobsite-photo-link" data-gallery="jobsite-'.get_the_ID().'" href="'.esc_url($full[0]).'" data-effect="fade" data-zoomable="true" data-draggable="true">';
					$buildUpdate .=     '<img class="img-gallery jobsite-photo-thumb wp-image-'.intval($imgId).'" loading="lazy" src="'.esc_url($thumb[0]).'" width="'.intval($thumb[1]).'" height="'.intval($thumb[2]).'" alt="'.esc_attr($thisAlt).'"'.$focusStyle.'>';
					$buildUpdate .=   '</a>';
					if ( $thisAlt !== '' ) $buildUpdate .= '<p class="jobsite-photo-caption">'.esc_html($thisAlt).'</p>';
					$buildUpdate .= '</figure>';
				endforeach;
				$buildUpdate .= '</div>'; // .jobsite-photos
				$buildUpdate .= '</div>'; // .jobsite-entry

				if ( $review ) :
					bp_inline_minified_css( get_template_directory() . '/style-testimonials.css' );

					// Sized off 'thumbnail' because that is what the <img> below actually renders.
					// This read $meta['sizes'][$size], but $size is never set in this template — so it
					// was $meta['sizes'][null], always undefined, and every avatar shipped
					// style="aspect-ratio:/" (invalid, silently dropped by the browser).
					//
					// 'thumbnail' is a 320x320 HARD CROP and WP never upscales, so an avatar whose
					// source is smaller than 320 in either dimension has no 'thumbnail' entry at all
					// and get_the_post_thumbnail() falls back to the original. Fall back to the full
					// size's own dimensions here to match it.
					$meta   = wp_get_attachment_metadata( get_post_thumbnail_id( $review ) );
					$thumbW = $meta['sizes']['thumbnail']['width']  ?? ( $meta['width']  ?? 0 );
					$thumbH = $meta['sizes']['thumbnail']['height'] ?? ( $meta['height'] ?? 0 );

					$testimonialName = get_the_title($review);
					$testimonialPlatform = strtolower(esc_attr(get_post_field( 'testimonial_platform', $review )));
					$testimonialContent = wp_kses_post( bp_fix_entities( get_post_field('post_content', $review) ) );
					$testimonialRate = esc_attr(get_post_field( 'testimonial_rating', $review ));
					$testimonialStars = '';
					for ($i = 1; $i <= 5; $i++) {
						$testimonialStars .= $testimonialRate >= $i ? '[get-icon type="star"]' : ($testimonialRate >= $i - 0.5 ? '[get-icon type="star-half"]' : '[get-icon type="star-empty"]');
					}

					$buildCredentials = "<div class='testimonials-credential testimonials-name'>".$testimonialName."</div>";
					if ( $testimonialRate ) $buildCredentials .= "<div class='testimonials-credential testimonials-rating'>".$testimonialStars."</div>";

					$buildUpdate .= '<div class="jobsite-review">';
					$buildUpdate .= '<h4 class="jobsite-review-label">Homeowner Review</h4>';

					if ( $meta ) :
						$buildUpdate .= '[img order="1" size="'.$picSize.'" class="image-testimonials"]'.get_the_post_thumbnail( $review, 'thumbnail', array( 'loading' => 'lazy', 'class'=>'img-archive img-testimonials', 'style'=>'aspect-ratio:'.$thumbW.'/'.$thumbH )).'[/img]';
					else:
						$buildUpdate .= "[img size='".$picSize."' class='image-testimonials testimonials-generic-icon']<svg version='1.1' class='anonymous-icon' xmlns='http://www.w3.org/2000/svg' xmlns:xlink='http://www.w3.org/1999/xlink' x='0px' y='0px' viewBox='0 0 400 400' xml:space='preserve'><g><path class='user-icon' d='M332,319c-34.9,30-80.2,48.2-129.8,48.4h-1.7c-49.7-0.2-95.2-18.5-130.1-48.7c12.6-69,51.6-123.1,100.6-139c-27.6-11.8-46.9-39.1-46.9-71c0-42.6,34.5-77.1,77-77.1s77.1,34.5,77.1,77.1c0,31.9-19.3,59.2-46.9,71C276.7,195,315.7,249,332,319z'/></g></svg>[/img]";
					endif;

					$buildUpdate .= '<div style="order: '.$testImgOrder.'" class="block block-group span-'.convertSize(getTextSize( $picSize )).'">[txt class="testimonials-quote"][p]'.$testimonialContent.'[/p][/txt][txt size="11/12" class="testimonials-credentials"]'.$buildCredentials.'[/txt][txt size="1/12" class="testimonials-platform testimonials-platform-'.$testimonialPlatform.'"][/txt]</div>';

					// Shown for trust only — no Review markup. Reviews of the business hosted on its own
					// site are self-serving and can't earn LocalBusiness review stars.
					$buildUpdate .= '</div>';
				endif;

				$buildUpdate .= '[/col][/layout][/section]';

			endwhile;

			if ( $projects ) :
				$projectList = array(
					'@context'        => 'https://schema.org',
					'@type'           => 'ItemList',
					'name'            => $GLOBALS['jobsite_geo-bottom-headline'] ?? '',
					'itemListElement' => array(),
				);
				foreach ( $projects as $i => $project ) $projectList['itemListElement'][] = array( '@type' => 'ListItem', 'position' => $i + 1, 'item' => $project );
		?>
				<script nonce="<?php echo _BP_NONCE; ?>" type="application/ld+json">
				<?php echo wp_json_encode( $projectList, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); ?>
				</script>
		<?php
			endif;

			// One shared lightbox overlay for the whole archive. Every job's photo
			// grid carries the .lightbox class; the JS scopes prev/next to the grid
			// that was clicked, so navigation stays within a single job.
			$buildUpdate .= "<div class='lightbox-overlay'>";
			$buildUpdate .= "<img class='lightbox-image' src='' alt=''>";
			$buildUpdate .= "<div class='lightbox-counter'></div>";
			$buildUpdate .= "<button class='closeBtn' aria-label='close'>[get-icon type='x-large']<span class='sr-only'>Close Gallery</span></button>";
			$buildUpdate .= "<div class='block block-button button-prev'><button aria-label='Previous Photo'>[get-icon type='chevron-left']<span class='sr-only'>Previous Photo</span></button></div>";
			$buildUpdate .= "<div class='block block-button button-next'><button aria-label='Next Photo'>[get-icon type='chevron-right']<span class='sr-only'>Next Photo</span></button></div>";
			$buildUpdate .= "</div>";

		$GLOBALS['mapPins'] = json_encode($lat_lng);

		// The archive map is decorative — pins on a basemap, no directions, no panning.
		// A Static Maps <img> bills at $2/1,000 against $7/1,000 for a Dynamic (JS) map,
		// ships no JavaScript at all, and renders above the fold as a plain image. Set
		// this filter to false on a site that genuinely needs the interactive map back.
		$useStaticMap = (bool) apply_filters('bp_jobsite_static_map', true);

		// Set up javascript to build map (interactive fallback only)
		if ( ! $useStaticMap ) add_action('wp_footer', 'battleplan_googleMapsAPI');

		if ( ! function_exists('bp_jobsite_static_map_url') ) :
		/**
		 * Google Static Maps URL for the jobsite pin map.
		 *
		 * Omitting center/zoom lets Static Maps auto-fit the marker bounds — the same job
		 * fitBounds() did on the JS map. Two cases can't auto-fit: no pins (nothing to fit,
		 * so centre on the business) and one pin (auto-fit zooms to maximum, so pin the
		 * zoom at 14, matching the old maxZoom cap).
		 *
		 * The marker icon MUST be PNG/JPEG/GIF — Static Maps rejects WebP — and is drawn at
		 * its natural pixel size regardless of scale=2, so export the PNG at the size it
		 * should appear on a retina render.
		 *
		 * Returns '' with no key, so the caller can skip the <img> rather than emit a broken one.
		 */
		function bp_jobsite_static_map_url( array $lat_lng, int $size = 550 ): string {
			if ( ! defined('_JOBSITE_API') || ! _JOBSITE_API ) return '';

			$opt  = get_option('jobsite_geo') ?: [];
			$pinX = isset($opt['pin_anchor_x']) ? (int) $opt['pin_anchor_x'] : 0;
			$pinY = isset($opt['pin_anchor_y']) ? (int) $opt['pin_anchor_y'] : 0;

			// Google caps the whole URL at 16,384 chars (~18 per pin). Cap well short of it —
			// an over-length URL returns an error image, not a partial map.
			$pins = array_slice($lat_lng, 0, (int) apply_filters('bp_jobsite_static_map_max_pins', 600));
			$pins = array_map(fn($p) => str_replace(' ', '', (string) $p), $pins);
			$pins = array_values(array_filter($pins));

			$args = [
				'size'    => $size . 'x' . $size,
				'scale'   => 2,
				'format'  => 'png',
				'maptype' => 'roadmap',
				// Hide POI labels, matching the styles[] block the JS map used.
				'style'   => 'feature:poi|element:labels|visibility:off',
			];

			if ( $pins ) {
				// Custom icon only when the PNG actually exists. Static Maps returns an ERROR
				// image (not a map) for an unreachable icon URL, so a site that hasn't had the
				// PNG uploaded yet must fall back to Google's default markers rather than
				// render a broken map. Checked on disk, not over HTTP — no request per view.
				//
				// Every site ships its pin as jobsite_geo-pin.WEBP — that is what the interactive
				// map has always used — so requiring a hand-uploaded PNG here silently dropped the
				// custom pin back to Google's default red markers the moment static maps became the
				// default. Derive the PNG from the webp once and reuse it. The failure transient
				// stops a GD build without WebP support from retrying the conversion on every view.
				$up   = wp_upload_dir();
				$icon = '';
				if ( empty($up['error']) ) {
					$pinDir  = trailingslashit($up['basedir']);
					$pinPng  = $pinDir . 'jobsite_geo-pin.png';
					$pinWebp = $pinDir . 'jobsite_geo-pin.webp';

					if ( ! file_exists($pinPng) && file_exists($pinWebp) && ! get_transient('bp_jobsite_pin_png_failed') ) {
						$editor = wp_get_image_editor($pinWebp);
						if ( is_wp_error($editor) ) {
							set_transient('bp_jobsite_pin_png_failed', 1, DAY_IN_SECONDS);
						} else {
							// Static Maps caps a custom icon at 4096px of area (64x64 square) and returns
							// an ERROR image — not a map — for anything bigger, so shrink to fit. The
							// anchor is in natural pixels, so remember the factor and shrink it too.
							$sz    = $editor->get_size();
							$max   = max( (int) $sz['width'], (int) $sz['height'] );
							$scale = ( $max > 64 ) ? 64 / $max : 1;
							if ( $scale < 1 ) $editor->resize( (int) round($sz['width'] * $scale), (int) round($sz['height'] * $scale), false );

							$saved = $editor->save($pinPng, 'image/png');
							if ( is_wp_error($saved) ) set_transient('bp_jobsite_pin_png_failed', 1, DAY_IN_SECONDS);
							else update_option('bp_jobsite_pin_png_scale', $scale, false);
						}
					}

					if ( file_exists($pinPng) ) {
						// Absent on a site whose PNG was hand-uploaded rather than derived — anchors
						// there are already in that PNG's own pixels, so leave them alone.
						$pinScale = (float) get_option('bp_jobsite_pin_png_scale', 1);
						if ( $pinScale <= 0 ) $pinScale = 1;
						$icon = 'anchor:' . (int) round($pinX * $pinScale) . ',' . (int) round($pinY * $pinScale)
						      . '|icon:' . trailingslashit($up['baseurl']) . 'jobsite_geo-pin.png|';
					}
				}

				$args['markers'] = $icon . implode('|', $pins);
				if ( count($pins) === 1 ) $args['zoom'] = 14;
			} else {
				$ci = customer_info();
				$args['center'] = ( isset($ci['lat']) && is_numeric($ci['lat']) ? (float) $ci['lat'] : 32.7767 )
				                . ',' . ( isset($ci['long']) && is_numeric($ci['long']) ? (float) $ci['long'] : -96.7970 );
				$args['zoom']   = 10;
			}

			$args['key'] = _JOBSITE_API;

			$query = [];
			foreach ( $args as $k => $v ) $query[] = $k . '=' . rawurlencode((string) $v);

			return 'https://maps.googleapis.com/maps/api/staticmap?' . implode('&', $query);
		}
		endif;
		function battleplan_googleMapsAPI() {
			// Fallback centre for when no jobsite geocoded — without it the map
			// falls back to {0,0} (Null Island, off West Africa) instead of the
			// business. Defaults to Dallas if the business has no coords set.
			$ci = customer_info();
			$homeLat = ( isset($ci['lat'])  && is_numeric($ci['lat']) )  ? (float) $ci['lat']  : 32.7767;
			$homeLng = ( isset($ci['long']) && is_numeric($ci['long']) ) ? (float) $ci['long'] : -96.7970;
			?>
			<script defer nonce="<?php echo _BP_NONCE; ?>">
				var addresses = <?php echo $GLOBALS['mapPins']; ?>;
				var mapHome = { lat: <?php echo $homeLat; ?>, lng: <?php echo $homeLng; ?> };
				// No Geocoder here on purpose: addresses are geocoded server-side on save
				// (includes-jobsite-geo.php) and cached to the `geocode` post meta, so the
				// browser only ever plots pre-computed lat/lng. This key needs Maps JS only.
				var map, totalDis = 0, midLat = 0, midLng = 0, maxLat = 0, minLat = 0, maxLng = 0, minLng = 0, totalPins = addresses.length;
				var pinX = <?php echo get_option('jobsite_geo')['pin_anchor_x']; ?>;
				var pinY = <?php echo get_option('jobsite_geo')['pin_anchor_y']; ?>;
				var pinSize = 60;
				var sizeFactor = 1;

				if ( totalPins > 10 ) {
					sizeFactor = 0.6;
				} else if ( totalPins > 5) {
					sizeFactor = 0.8;
				}

				pinSize = pinSize * sizeFactor;
				pinX = pinX * sizeFactor;
				pinY = pinY * sizeFactor;

				function initMap() {
					const bounds = new google.maps.LatLngBounds();

					map = new google.maps.Map(document.getElementById('map'), {
						center: mapHome,
						zoom: 8,
						styles: [
						  {
							featureType: 'poi',
							elementType: 'labels',
							stylers: [{ visibility: 'off' }] // Hide points of interest labels
						  },
						]
					});

					for (var i = 0; i < totalPins; i++) {
						var coords = addresses[i].split(', ');
						if (coords.length === 2) {
							var lat = parseFloat(coords[0]);
							var lng = parseFloat(coords[1]);

							var customMarkerIcon = {
								url: '<?php echo site_url() ?>/wp-content/uploads/jobsite_geo-pin.webp',
								scaledSize: new google.maps.Size(pinSize, pinSize),
								origin: new google.maps.Point(0, 0),
								anchor: new google.maps.Point(pinX, pinY)
							};

							if (!isNaN(lat) && !isNaN(lng)) {
								var marker = new google.maps.Marker({
									map: map,
									position: new google.maps.LatLng(lat, lng),
        							icon: customMarkerIcon
								});

								bounds.extend(marker.getPosition());
							}
						}
					}
					// fitBounds() on an empty LatLngBounds is a no-op, which would leave
					// the map wherever it initialised. Only fit when we actually have pins.
					if ( !bounds.isEmpty() ) {
						map.fitBounds(bounds);

						const listener = google.maps.event.addListenerOnce(map, 'bounds_changed', function () {
							const maxZoom = 14;
							if (map.getZoom() > maxZoom) map.setZoom(maxZoom);
						});
					}
				}
			</script>

			<script async defer nonce="<?php echo _BP_NONCE; ?>" src="https://maps.googleapis.com/maps/api/js?key=<?php echo _JOBSITE_API; ?>&&callback=initMap"></script>
		<?php }


		// Display Archive
			$displayHeader = '<header class="archive-header header-'.get_post_type().'">';
				$displayHeader .= '<h1 class="page-headline archive-headline '.get_post_type().'-headline">'.$GLOBALS['jobsite_geo-headline'].'</h1>';
				$displayHeader .= '<div class="archive-description archive-intro '.get_post_type().'-intro">'.$archiveIntro.'</div>';
			$displayHeader .= '</header><!-- .archive-header-->';

			$buildIntro = '[col class="jobsite_geo_content"][txt]'.bp_wpautop($GLOBALS['jobsite_geo-content']).'[/txt][/col]';

			$mapInner = '';
			if ( $useStaticMap ) {
				$staticSrc = bp_jobsite_static_map_url($lat_lng);
				if ( $staticSrc ) {
					$mapInner = '<img src="'.esc_url($staticSrc).'" width="550" height="550" alt="'
					          . esc_attr(sprintf(__('Map of recent %s job locations', 'battleplan'), bp_business_name()))
					          . '" loading="eager" decoding="async">';
				}
			}
			$buildIntro .= '[col class="jobsite_geo_map_holder"][txt class="jobsite_geo_map"]<div id="map" class="map-'.get_post_type().'">'.$mapInner.'</div><div class="map-jobsite_geo-caption">'.$GLOBALS['jobsite_geo-map-caption'].'</div>[/txt][/col]';

			$displayHeader .= do_shortcode('[section width="inline" class="'.get_post_type().'-content '.get_post_type().'-intro"][layout grid="'.$GLOBALS['mapGrid'].'"]'.$buildIntro.'[/layout][/section]');

			$displayFooter = '<footer class="archive-footer">';
				$displayFooter .= get_the_posts_pagination( array( 'mid_size' => 2, 'prev_text' => _x( '<span class="icon chevron-left" aria-hidden="true"></span>', 'Previous set of posts' ), 'next_text' => _x( '<span class="icon chevron-right" aria-hidden="true"></span>', 'Next set of posts' ), ));
			$displayFooter .= '</footer><!-- .archive-footer-->';

			echo $displayHeader;

		else :

			get_template_part( 'template-parts/content', 'none' );

		endif;
		?>

		<?php bp_after_the_content(); ?>

	</div><!-- .site-main-inner -->

	<?php bp_after_site_main_inner(); ?>

</div><!-- #primary .site-main -->

</div><!-- #main-content -->
</main><!-- #wrapper-content -->

<main id="wrapper-bottom">
	<div>
		<?php echo do_shortcode($buildUpdate); ?>

		<?php if ( function_exists('bp_geo_cta_html') ) : ?>
		<section class="section section-default archive-content archive-jobsite_geo-cta"><div class="flex grid-1 valign-start"><div class="col"><div class="col-inner"><?php echo do_shortcode( bp_geo_cta_html() ); ?></div></div></div></section>
		<?php endif; ?>

		<?php // Cross-links to the sibling /service/ pages — these landing pages are otherwise
		      // one inbound link deep, which is what keeps them out of the index.
		// function_exists guard: this template lives in the theme root, but the helper lives in
		// includes-jobsite-geo.php, which only loads when the jobsite_geo module is on. Without
		// the guard a module toggle — or a partial deploy — fatals the whole page.
		if ( is_tax('jobsite_geo-services') && function_exists('bp_geo_related_services_html')
		     && ( $bp_geo_related = bp_geo_related_services_html() ) ) : ?>
		<section class="section section-default archive-content archive-jobsite_geo-related"><div class="flex grid-1 valign-start"><div class="col"><div class="col-inner"><?php echo $bp_geo_related; ?></div></div></div></section>
		<?php endif; ?>

		<?php echo $displayFooter; ?>

		<?php get_footer();