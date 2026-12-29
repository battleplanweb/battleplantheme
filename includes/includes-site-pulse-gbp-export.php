<?php
/* Battle Plan - Site Pulse / agency GBP performance */
if ( ! defined( 'ABSPATH' ) ) exit;

final class SP_GBP_Export {
	const ACTION = 'sp_gbp_export';
	const CORE = [
		'BUSINESS_IMPRESSIONS_DESKTOP_MAPS', 'BUSINESS_IMPRESSIONS_MOBILE_MAPS',
		'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH', 'BUSINESS_IMPRESSIONS_MOBILE_SEARCH',
		'CALL_CLICKS', 'WEBSITE_CLICKS', 'BUSINESS_DIRECTION_REQUESTS',
	];

	public static function allowed(): bool {
		if ( ! defined( 'BPGBP_EXPORT' ) || BPGBP_EXPORT !== true || ! function_exists( 'sp_fleet_is_hub' )
			|| ! sp_fleet_is_hub() || ! bpgbp_registry_active() || ! current_user_can( 'manage_options' )
			|| ! function_exists( 'site_pulse_effective_user_id' ) ) return false;
		$id = get_current_user_id();
		return $id && $id === (int) site_pulse_effective_user_id()
			&& sp_fleet_can_manage();
	}

	public static function panel(): string {
		if ( ! self::allowed() ) return '';
		$js = '/js/site-pulse-gbp-export.js';
		$url = get_template_directory_uri() . $js . '?v=' . filemtime( get_template_directory() . $js );
		return '<section class="sp-card" id="sp-gbp-export" data-url="' . esc_url( admin_url( 'admin-ajax.php' ) )
			. '" data-nonce="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '">
			<h3 class="sp-card__title">Performance export</h3>
			<div class="sp-stack">
			<label class="sp-field">Business <select class="sp-select" data-key="business"></select></label>
			<label class="sp-field">Location <select class="sp-select" data-key="location"></select></label>
			<div class="sp-toolbar"><label class="sp-field">Study start <input class="sp-input" type="date" value="2025-12-01" data-key="start"></label>
			<label class="sp-field">Study end <input class="sp-input" type="date" value="2026-11-30" data-key="end"></label>
			<label class="sp-field">Latest 28 days ending <input class="sp-input" type="date" value="2026-12-13" data-key="compare"></label>
			</div><div class="sp-help-text" data-key="preview"></div><div class="sp-help-text">Skipped mappings <span data-key="skip"></span></div>
			<div class="sp-toolbar"><button type="button" class="unique sp-btn sp-btn--primary" data-key="run">Run selected</button>
			<button type="button" class="unique sp-btn" data-key="retry" disabled>Retry / resume</button>
			<button type="button" class="unique sp-btn" data-key="cancel" disabled>Cancel</button>
			<button type="button" class="unique sp-btn" data-key="download" disabled>Download ZIP</button></div>
			<progress data-key="progress" max="1" value="0"></progress>
			<output aria-live="polite" data-key="status"></output></div></section>
			<script defer src="' . esc_url( $url ) . '"></script>';
	}

	static function host( $url ) {
		return preg_replace( '/^www\./', '', strtolower( (string) parse_url( $url, PHP_URL_HOST ) ) );
	}

	static function mappings( $rows, $approved, $blocked ) {
		$file = __DIR__ . '/includes-site-pulse-gbp-inventory.php';
		if ( ! is_file( $file ) ) return [ [], [ 'Inventory file missing' ] ];
		$inventory = require $file;
		$counts = $owners = $skip = $ok = $seen = [];
		foreach ( $rows as $r ) {
			$domain = self::host( $r['site_url'] );
			if ( $r['status'] === 'active' ) $owners[$domain][$r['site_key']] = true;
			foreach ( (array) json_decode( (string) $r['locations'], true ) as $loc ) {
				if ( preg_match( '~/locations/([0-9]+)$~D', '/' . trim( $loc['id'] ?? '' ), $m ) )
					$counts[$m[1]] = 1 + ( $counts[$m[1]] ?? 0 );
			}
		}
		foreach ( $rows as $r ) {
			$domain = self::host( $r['site_url'] );
			$hash = hash( 'sha256', $domain );
			if ( ! isset( $inventory[$hash] ) ) continue;
			$seen[$hash] = true;
			[ $zone, $pin ] = $inventory[$hash];
			$site = $r['site_key'];
			$locs = json_decode( (string) $r['locations'], true );
			if ( ! is_array( $locs ) || ! $locs ) $skip[] = "$domain $site unmatched";
			foreach ( is_array( $locs ) ? $locs : [] as $loc ) {
				$path = trim( $loc['id'] ?? '' );
				if ( ! preg_match( '~^accounts/[0-9]+/locations/([0-9]+)$~D', $path, $m ) ) {
					$skip[] = "$domain $site invalid_account_or_location";
					continue;
				}
				$id = $m[1];
				$key = "$site/$id";
				$tz = $zone;
				if ( ( $approved[$key]['domain'] ?? '' ) === $domain ) $tz = $approved[$key]['zone'] ?? '';
				$reason = '';
				if ( $r['status'] !== 'active' ) $reason = 'inactive';
				elseif ( isset( $blocked[$site] ) ) $reason = 'blocked';
				elseif ( ! $site || count( $owners[$domain] ) !== 1 ) $reason = 'ambiguous_site';
				elseif ( $counts[$id] !== 1 ) $reason = 'duplicate_location';
				elseif ( ! in_array( $tz, timezone_identifiers_list(), true ) ) $reason = 'timezone_unverified';
				elseif ( $pin && ! in_array( $pin, array_map( static fn( $v ) => $site . '/' . basename( (string) ( $v['id'] ?? '' ) ), $locs ), true ) ) $reason = 'validation_id_changed';
				if ( $reason ) { $skip[] = "$domain $key $reason"; continue; }
				$ok[$key] = compact( 'site', 'key', 'domain', 'path', 'id' ) + [
					'zone' => $tz, 'pilot' => $domain === 'lovejoyhvac.com' && $pin === $key,
					'validation' => $pin === $key,
				];
			}
		}
		foreach ( array_diff_key( $inventory, $seen ) as $hash => $entry ) $skip[] = "inventory-$hash no_registry_domain";
		return [ $ok, $skip ];
	}

	static function url( $row, $task, $page ) {
		if ( ! preg_match( '/^[0-9]+$/D', $row['id'] ) ) throw new Exception();
		$id = 'locations/' . $row['id'];
		$base = 'https://businessprofileperformance.googleapis.com/v1/' . $id;
		if ( $task === 'verify' ) return 'https://mybusinessbusinessinformation.googleapis.com/v1/' . $id . '?readMask=name,title,websiteUri,storefrontAddress';
		[ $kind, $month ] = explode( ':', $task );
		$zone = new DateTimeZone( $row['zone'] );
		$date = new DateTimeImmutable( $month . '-01', $zone );
		$today = new DateTimeImmutable( 'today', $zone );
		if ( $date > $today ) throw new Exception( 'Future month' );
		$kw = $kind === 'keywords';
		$args = [];
		if ( $kw ) {
			$url = $base . '/searchkeywords/impressions/monthly';
			$args[] = 'pageSize=100';
			if ( $page !== '' ) $args[] = 'pageToken=' . rawurlencode( $page );
		} else {
			$url = $base . ':fetchMultiDailyMetricsTimeSeries';
			foreach ( $kind === 'bookings' ? [ 'BUSINESS_BOOKINGS' ] : self::CORE as $metric ) $args[] = 'dailyMetrics=' . $metric;
		}
		foreach ( [ 'start', 'end' ] as $side ) {
			$p = $kw ? "monthlyRange.{$side}_month." : "dailyRange.{$side}_date.";
			$args[] = $p . 'year=' . $date->format( 'Y' );
			$args[] = $p . 'month=' . $date->format( 'n' );
			if ( ! $kw ) $args[] = $p . 'day=' . ( $side === 'start' ? 1 : min( $today, $date->modify( 'last day of this month' ) )->format( 'j' ) );
		}
		return $url . '?' . implode( '&', $args );
	}

	static function identity( $row, $data, &$reason = null, $confirmed = false ) {
		$a = $data['storefrontAddress'] ?? [];
		$name = trim( $data['title'] ?? '' );
		$city = trim( $a['locality'] ?? '' );
		$state = trim( $a['administrativeArea'] ?? '' );
		$issues = [];
		if ( ( $data['name'] ?? '' ) !== 'locations/' . $row['id'] ) $issues[] = 'location_id_mismatch';
		if ( ! $name ) $issues[] = 'name_missing';
		$host = self::host( $data['websiteUri'] ?? '' );
		if ( $host !== $row['domain'] ) $issues[] = $host ? 'domain_mismatch' : 'website_missing';
		$source = 'verified';
		if ( ! $row['pilot'] && isset( $a['regionCode'] ) && $a['regionCode'] !== 'US' ) $issues[] = 'country_mismatch';
		if ( $row['pilot'] ) {
			// Phase 1D verified this exact site, domain, location and Lucas address.
			if ( $row['key'] === 'lovejoyhvac/12329106230476915540' ) $confirmed = true;
			if ( $name && ! preg_match( '/^lovejoy\s+h\.?v\.?a\.?c\.?(?:\s*,?\s+l\.?l\.?c\.?)?$/i', $name ) ) $issues[] = 'business_name_mismatch';
			if ( $city && strcasecmp( $city, 'Lucas' ) ) $issues[] = 'city_mismatch';
			if ( $state && ! in_array( strtoupper( $state ), [ 'TX', 'TEXAS' ], true ) ) $issues[] = 'state_mismatch';
			if ( ( $a['regionCode'] ?? 'US' ) !== 'US' ) $issues[] = 'country_mismatch';
			if ( $city === '' || $state === '' ) {
				// Only the known registry pair can request manual confirmation of absent fields.
				if ( ! $issues && $row['key'] === 'lovejoyhvac/12329106230476915540' && $row['domain'] === 'lovejoyhvac.com' ) {
					if ( ! $confirmed ) $issues[] = 'confirm_lucas_address';
					else {
						$city = 'Lucas';
						$state = 'TX';
						$source = 'google_id_name_domain_admin_confirmed_city_state';
					}
				} else $issues[] = 'address_incomplete';
			}
		}
		if ( $issues ) {
			$reason = implode( ', ', $issues );
			return false;
		}
		return compact( 'name', 'city', 'state', 'source' );
	}

	static function clean( $q ) {
		return preg_replace( [ '/[^\s@]+@[^\s@]+/u', '/\+?(?:\d[\s.()\-]*){7,}/u',
			'~(?:https?://|www\.)\S+~iu', '/\b\d+\s+[\w .-]+(?:street|st|road|rd|lane|ln|drive|dr|ave|blvd|court|ct|way)\b/iu' ],
			'[masked]', (string) $q );
	}

	static function normalize( $task, $data, $zone ) {
		$out = [];
		if ( $task === 'reviews' ) {
			$out['snapshot'] = gmdate( 'Y-m-d' );
			$out['localDay'] = ( new DateTimeImmutable( 'now', new DateTimeZone( $zone ) ) )->format( 'Y-m-d' );
			$out['rating'] = $data['averageRating'] ?? null;
			$out['count'] = $data['totalReviewCount'] ?? null;
			foreach ( $data['reviews'] ?? [] as $r ) {
				if ( empty( $r['createTime'] ) || empty( $r['reviewId'] ) ) { $out['invalid'] = true; continue; }
				$day = ( new DateTimeImmutable( $r['createTime'] ) )->setTimezone( new DateTimeZone( $zone ) )->format( 'Y-m-d' );
				$out['items'][] = [ hash_hmac( 'sha256', $r['reviewId'], wp_salt() ), $day, ! empty( $r['reply'] ) ];
			}
		} elseif ( str_starts_with( $task, 'keywords:' ) ) {
			foreach ( $data['searchKeywordsCounts'] ?? [] as $k ) {
				$v = $k['insightsValue'] ?? [];
				$out['items'][] = [ self::clean( $k['searchKeyword'] ?? '' ), $v['value'] ?? null, $v['threshold'] ?? null ];
			}
		} else {
			foreach ( $data['multiDailyMetricTimeSeries'] ?? [] as $wrap ) {
				foreach ( $wrap['dailyMetricTimeSeries'] ?? [] as $s ) {
					$m = $s['dailyMetric'] ?? '';
					if ( ! empty( $s['dailySubEntityType'] ) ) continue;
					$out['series'][$m] ??= [];
					foreach ( $s['timeSeries']['datedValues'] ?? [] as $v ) {
						$d = $v['date'] ?? [];
						if ( ! checkdate( $d['month'] ?? 0, $d['day'] ?? 0, $d['year'] ?? 0 ) ) continue;
						$key = sprintf( '%04d-%02d-%02d', $d['year'], $d['month'], $d['day'] );
						$point = ! array_key_exists( 'value', $v ) ? [ 0, 'implicit_zero' ] :
							( preg_match( '/^\d+$/D', (string) $v['value'] ) ? [ (int) $v['value'], (int) $v['value'] ? 'observed' : 'explicit_zero' ] : [ null, 'invalid' ] );
						$old = $out['series'][$m][$key] ?? $point;
						$out['series'][$m][$key] = $old[0] === $point[0] ? $point : [ null, 'conflict' ];
					}
				}
			}
		}
		return $out;
	}

	static function error( $e ) {
		if ( $e->getMessage() === 'Future month' ) return 'future_month';
		if ( ! preg_match( '/^Google API (\d{3}):/', $e->getMessage(), $match ) )
			return str_starts_with( $e->getMessage(), 'Token refresh' ) ? 'oauth' : 'temporary';
		return match ( (int) $match[1] ) {
			401 => 'oauth', 403 => 'permission_denied', 404 => 'unavailable', 429 => 'throttled',
			408, 500, 502, 503, 504 => 'temporary', default => 'rejected_' . $match[1],
		};
	}

	static function read( $row, $task, $page ) {
		for ( $i = 0; $i < 2; $i++ ) {
			try {
				return $task === 'reviews' ? BPGBP_Hub::fetch_reviews_for_location( $row['path'], $page, 1 )
					: BPGBP_Hub::export_read( $row, $task, $page );
			} catch ( Throwable $e ) {
				if ( $i || self::error( $e ) !== 'oauth' ) throw $e;
				delete_transient( BPGBP_Hub::TOKEN_TRANSIENT );
			}
		}
	}

	static function ajax() {
		if ( ! self::allowed() || ! check_ajax_referer( self::ACTION, 'nonce', false ) ) wp_send_json_error( 'Denied', 403 );
		global $wpdb;
		$table = bpgbp_registry_table();
		$rows = $wpdb->get_results( "SELECT site_key,site_url,locations,status FROM $table", ARRAY_A );
		if ( ! is_array( $rows ) ) wp_send_json_error( 'Registry unavailable', 503 );
		[ $map, $skip ] = self::mappings( $rows, defined( 'BPGBP_HVAC' ) ? BPGBP_HVAC : [], bpgbp_registry_blocked_sites() );
		$task = (string) ( $_POST['task'] ?? '' );
		if ( $task === 'list' ) wp_send_json_success( [ 'rows' => array_values( $map ), 'skip' => $skip, 'metrics' => self::CORE ] );
		$job = (string) ( $_POST['job'] ?? '' );
		$key = (string) ( $_POST['key'] ?? '' );
		if ( ! isset( $map[$key] ) ) wp_send_json_error( 'Mapping changed', 409 );
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $job ) ) wp_send_json_error( 'Mapping expired', 403 );
		$row = $map[$key];
		$prefix = 'spgx_' . hash( 'sha256', get_current_user_id() . $job . wp_json_encode( $row ) );
		$verified = get_transient( $prefix );
		if ( $task === 'download' ) {
			if ( ! $verified && ! get_transient( $prefix . '_failed' ) ) wp_send_json_error( 'Reverify location', 412 );
			wp_send_json_success( true );
		}
		if ( $task !== 'verify' && ! $verified ) wp_send_json_error( 'Reverify location', 412 );
		if ( ! in_array( $task, [ 'verify', 'reviews' ], true )
			&& ! preg_match( '/^(core|bookings|keywords):20\d\d-(0[1-9]|1[012])$/D', $task ) ) wp_send_json_error( 'Invalid task', 400 );
		$cursor = (string) ( $_POST['cursor'] ?? '' );
		$scope = hash( 'sha256', $prefix . $task );
		$page = $cursor === '' ? '' : get_transient( 'spgx_' . hash( 'sha256', $scope . $cursor ) );
		if ( $page === false ) wp_send_json_error( 'Page expired', 410 );
		$cache = 'spgx_page_' . hash( 'sha256', $scope . $cursor );
		if ( $task !== 'verify' && false !== ( $saved = get_transient( $cache ) ) ) wp_send_json_success( $saved );
		try {
			// Keep only known public error categories. Never persist Google messages or request headers.
			$category = '';
			$inspect = static function ( $response, $context, $transport, $args, $url ) use ( &$category ) {
				if ( $context !== 'response' || ! str_starts_with( $url, 'https://businessprofileperformance.googleapis.com/' )
					|| is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 403 ) return;
				$error = json_decode( wp_remote_retrieve_body( $response ), true )['error'] ?? [];
				foreach ( array_merge( (array) ( $error['details'] ?? [] ), (array) ( $error['errors'] ?? [] ) ) as $item ) {
					$reason = $item['reason'] ?? '';
					if ( in_array( $reason, [ 'SERVICE_DISABLED', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'CONSUMER_INVALID',
						'BILLING_DISABLED', 'IAM_PERMISSION_DENIED', 'ORG_RESTRICTION_VIOLATION', 'ACCESS_TOKEN_TYPE_UNSUPPORTED',
						'QUOTA_EXCEEDED', 'RATE_LIMIT_EXCEEDED', 'accessNotConfigured', 'insufficientPermissions', 'quotaExceeded' ], true ) ) {
						$category = $reason;
						break;
					}
				}
			};
			add_action( 'http_api_debug', $inspect, 10, 5 );
			try {
				$data = self::read( $row, $task, $page );
			} finally {
				remove_action( 'http_api_debug', $inspect, 10 );
			}
			if ( $task === 'verify' ) {
				$challenge = $prefix . '_lucas';
				$confirmed = ( $_POST['lucas'] ?? '' ) === 'yes' && get_transient( $challenge );
				$out = self::identity( $row, $data, $reason, $confirmed );
				delete_transient( $challenge );
				if ( $reason === 'confirm_lucas_address' ) set_transient( $challenge, 1, 600 );
				if ( ! $out ) {
					delete_transient( $prefix );
					$out = [ 'error' => $reason ];
				} else {
					set_transient( $prefix, 1, 6 * HOUR_IN_SECONDS );
				}
			} else {
				$out = self::normalize( $task, $data, $row['zone'] );
				if ( ! empty( $data['nextPageToken'] ) ) {
					$next = hash_hmac( 'sha256', $data['nextPageToken'], $scope . wp_salt() );
					set_transient( 'spgx_' . hash( 'sha256', $scope . $next ), $data['nextPageToken'], 6 * HOUR_IN_SECONDS );
					$out['next'] = $next;
				}
			}
		} catch ( Throwable $e ) {
			$code = self::error( $e );
			if ( $code === 'permission_denied' && ! empty( $category ) ) $code .= '_' . $category;
			$out = [ 'error' => $code ];
		}
		if ( $task === 'verify' && isset( $out['error'] ) ) {
			delete_transient( $prefix );
			set_transient( $prefix . '_failed', 1, 6 * HOUR_IN_SECONDS );
		} elseif ( $task !== 'verify' && ! isset( $out['error'] ) ) {
			set_transient( $cache, $out, 6 * HOUR_IN_SECONDS );
		}
		wp_send_json_success( $out );
	}
}
add_action( 'wp_ajax_' . SP_GBP_Export::ACTION, [ 'SP_GBP_Export', 'ajax' ] );
