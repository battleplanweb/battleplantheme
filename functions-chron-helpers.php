<?php defined( 'ABSPATH' ) || exit;
/* Battle Plan Web Design Functions: Chron Helpers
 *
 * Shared helper functions used across chron files.
 * Included automatically by functions-chron.php before any chron runs.
 */


/*--------------------------------------------------------------
# Data Normalization
--------------------------------------------------------------*/

function ci_normalize_pids($raw): array {
	$pid = is_array($raw) ? $raw : (($raw === null || $raw === false) ? [] : [$raw]);
	$pid = array_map('strval', $pid);
	$pid = array_map('trim', $pid);
	$pid = array_filter($pid, fn($x) => $x !== '' && strlen($x) > 10);
	return array_values(array_unique($pid));
}


/** Area code + phone reduced to one digit string, for comparing customer_info against GBP. */
function ci_phone_digits($area, $phone): string {
	return preg_replace('/\D+/', '', (string)$area . (string)$phone);
}


/*--------------------------------------------------------------
# Email Diff Helpers
--------------------------------------------------------------*/

/**
 * Make values readable in diff emails.
 */
function _fmt_email_val($v): string {
	if (is_array($v)) {
		return rtrim(print_r($v, true));
	}

	$s = trim((string)$v);

	// Normalize fancy punctuation
	$s = strtr($s, [
		"\xE2\x80\x89" => ' ',  // thin space
		"\xE2\x80\x93" => '-',  // en dash
		"\xE2\x80\x94" => '-',  // em dash
	]);

	// If this looks like weekday hours, split at pipes to new lines
	if (preg_match('/\b(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\b/i', $s)) {
		$s = preg_replace('/\s*\|\s*/', "\n            ", $s);
	}

	return $s;
}


/*--------------------------------------------------------------
# Search Console
--------------------------------------------------------------*/

function bp_get_google_access_token(array $credentials, array $scopes): ?string {

    if (empty($credentials['client_email']) || empty($credentials['private_key'])) return null;

    // JWTs are base64url (RFC 7515), not plain base64
    $b64url = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $now    = time();

    $toSign = $b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64url(json_encode([
        'iss'   => $credentials['client_email'],
        'scope' => implode(' ', $scopes),
        'aud'   => 'https://oauth2.googleapis.com/token',
        'exp'   => $now + 3600,
        'iat'   => $now,
    ]));

    if (!openssl_sign($toSign, $signature, $credentials['private_key'], 'SHA256')) return null;
    $jwt = $toSign . '.' . $b64url($signature);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => 'https://oauth2.googleapis.com/token',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
        CURLOPT_TIMEOUT        => 10,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    $data = is_string($response) ? json_decode($response, true) : null;
    return $data['access_token'] ?? null;
}



/*--------------------------------------------------------------
# GBP vs CI Diff + Notify
--------------------------------------------------------------*/

/**
 * True when the GBP record's "name" is really an address: the Place ID points at an address
 * pin, not the business listing, so Google's displayName is the street ("2121 13th St Ne").
 * Two checks:
 *  - `is_business` === false: the place's `types` has no establishment / point_of_interest
 *    (set at fetch time by Chron A; null on records fetched before `types` was requested).
 *  - The name matches the street, or the start of the formatted address. This one works on
 *    old stored records too, so affected sites heal on the next customer_info save, no API call.
 */
function bp_gbp_name_is_address(array $gbp): bool {
	if (($gbp['is_business'] ?? null) === false) return true;

	$squash = fn($v) => preg_replace('/[^a-z0-9]/', '', strtolower((string)$v));
	$name   = $squash($gbp['name'] ?? '');
	if ($name === '') return false;

	foreach (['street', 'street_line1'] as $k) {
		if ($name === $squash($gbp[$k] ?? '')) return true;
	}

	// formattedAddress = "2121 13th St NE, Jamestown, ND 58401, USA": compare its first part.
	$adr = (string) ($gbp['adr_address'] ?? '');
	return $adr !== '' && $name === $squash(strtok($adr, ','));
}

function gbp_diff_vs_ci_and_notify(array $ci, array $google_info, array $placeIDs): void {
	$primePID    = $placeIDs[0] ?? null;
	$gbp_primary = $primePID ? ($google_info[$primePID] ?? []) : [];

	// An address-type Place ID: don't report its street as a "name" difference. Report the
	// Place ID itself, since it's what needs fixing (the merge already keeps the site's name).
	$pidIsAddress = $gbp_primary && bp_gbp_name_is_address($gbp_primary);
	if ($pidIsAddress) unset($gbp_primary['name']);

	$norm = fn($v, $mode) => match ($mode) {
		'str'   => strtolower(trim(preg_replace('/\s+/', ' ', (string)$v))),
		'upper' => strtoupper(trim((string)$v)),
		default => trim((string)$v),
	};

	$diffs = [];
	foreach (['name' => 'str', 'street' => 'str', 'city' => 'str', 'state-abbr' => 'upper', 'state-full' => 'str', 'zip' => 'raw'] as $label => $mode) {
		$ciV  = $ci[$label] ?? null;
		$gbpV = $gbp_primary[$label] ?? null;
		$gbpN = $norm($gbpV, $mode);
		if ($gbpN !== '' && $norm($ciV, $mode) !== $gbpN) $diffs[$label] = ['current' => $ciV, 'gbp' => $gbpV];
	}

	$ciPhone  = ci_phone_digits($ci['area'] ?? '', $ci['phone'] ?? '');
	$gbpPhone = ci_phone_digits($gbp_primary['area'] ?? '', $gbp_primary['phone'] ?? '');
	if ($gbpPhone !== '' && $ciPhone !== $gbpPhone) {
		$diffs['phone_full'] = [
			'current' => trim(($ci['area'] ?? '') . ' ' . ($ci['phone'] ?? '')),
			'gbp'     => trim(($gbp_primary['area'] ?? '') . ' ' . ($gbp_primary['phone'] ?? '')),
		];
	}

	if ($pidIsAddress) {
		$diffs['place_id'] = [
			'current' => $primePID . ' resolves to an ADDRESS, not a business listing (Google name: "'
			           . ($google_info[$primePID]['name'] ?? '') . '"). Site name kept. Replace the pid '
			           . 'with the business\'s own Place ID (search the business name, not the address).',
			'gbp'     => implode(', ', (array)($google_info[$primePID]['types'] ?? [])) ?: '(types not fetched yet)',
		];
	}

	if (!$diffs) return;

	$hash = md5(json_encode($diffs));
	if ($hash === get_option('bp_diffhash_gbp_vs_ci')) return;
	update_option('bp_diffhash_gbp_vs_ci', $hash, false);

	$NL  = "<br>\n";
	$msg = "GBP vs customer_info differences for " . ($ci['name'] ?? '(site)') . ":" . $NL . $NL;

	foreach ($diffs as $k => $v) {
		$label = strtoupper(str_replace('_', ' ', $k));
		$cur   = _fmt_email_val($v['current'] ?? '');
		$gbp   = _fmt_email_val($v['gbp'] ?? '');
		$msg  .= "• {$label}{$NL}"
			  .  "  current: {$cur}{$NL}"
			  .  "  gbp:     {$gbp}{$NL}{$NL}";
	}

	if (function_exists('emailMe')) emailMe('GBP/customer_info discrepancy - ' . ($ci['name'] ?? ''), $msg);
}


/*--------------------------------------------------------------
# CI Merge + Finalize
--------------------------------------------------------------*/

function ci_merge_gbp_into_ci(array $ci, array $gbp_primary, bool $pid_sync): array {
	$map = [
		'name' => 'name', 'area' => 'area', 'phone' => 'phone',
		'street' => 'street', 'city' => 'city', 'state-abbr' => 'state-abbr',
		'state-full' => 'state-full', 'zip' => 'zip', 'lat' => 'lat', 'long' => 'long',
	];

	// Never take the name from an address-type Place ID: it's the street, and with pid-sync on it
	// renamed the site (Site Title = "2121 13th St Ne"). gbp_diff_vs_ci_and_notify() reports it.
	if (bp_gbp_name_is_address($gbp_primary)) unset($map['name']);

	$diffs = [];
	$new   = $ci;

	foreach ($map as $ck => $gk) {
		$gv = $gbp_primary[$gk] ?? null;
		if ($gv === null || $gv === '') continue;

		$cv_exists = array_key_exists($ck, $new) && $new[$ck] !== '' && $new[$ck] !== null;
		if (!$cv_exists) { $new[$ck] = $gv; continue; }

		$different = ($ck === 'state-abbr')
			? (strtoupper(trim((string)$new[$ck])) !== strtoupper(trim((string)$gv)))
			: (($ck === 'lat' || $ck === 'long')
				? (abs((float)$new[$ck] - (float)$gv) > 0.001)
				: (strtolower(trim((string)$new[$ck])) !== strtolower(trim((string)$gv)))
			  );

		if ($different) {
			$diffs[$ck] = ['current' => $new[$ck], 'gbp' => $gv];
			if ($pid_sync) $new[$ck] = $gv;
		}
	}

	// Phone as a combined comparison/overlay
	$ci10   = ci_phone_digits($new['area'] ?? '', $new['phone'] ?? '');
	$gbp10  = ci_phone_digits($gbp_primary['area'] ?? '', $gbp_primary['phone'] ?? '');

	if ($gbp10 !== '' && $ci10 !== $gbp10) {
		$diffs['phone_full'] = [
			'current' => trim(($new['area'] ?? '') . ' ' . ($new['phone'] ?? '')),
			'gbp'     => trim(($gbp_primary['area'] ?? '') . ' ' . ($gbp_primary['phone'] ?? '')),
		];
		if ($pid_sync) { $new['area'] = $gbp_primary['area']; $new['phone'] = $gbp_primary['phone']; }
	}

	// Hours: fill if missing; overwrite if pid_sync and different
	$ciHoursDesc  = is_array($new['current-hours'] ?? null) ? implode(' | ', (array)$new['current-hours']) : (string)($new['current-hours'] ?? '');
	$gbpHoursDesc = !empty($gbp_primary['current-hours']['weekdayDescriptions'])
		? implode(' | ', (array)$gbp_primary['current-hours']['weekdayDescriptions'])
		: '';

	if ($gbpHoursDesc !== '' && trim($ciHoursDesc) !== trim($gbpHoursDesc)) {
		$diffs['hours'] = ['current' => $ciHoursDesc, 'gbp' => $gbpHoursDesc];
		if ($pid_sync) {
			if (!empty($gbp_primary['hours']))         $new['hours'] = $gbp_primary['hours'];
			if (!empty($gbp_primary['current-hours'])) $new['current-hours'] = $gbp_primary['current-hours']['weekdayDescriptions'] ?? $gbp_primary['current-hours'];
		}
	} else {
		if (!isset($new['hours']) && !empty($gbp_primary['hours'])) $new['hours'] = $gbp_primary['hours'];
		if (!isset($new['current-hours']) && !empty($gbp_primary['current-hours']['weekdayDescriptions']))
			$new['current-hours'] = $gbp_primary['current-hours']['weekdayDescriptions'];
	}

	// Ensure hours always get seeded into CI at least once
	if (empty($new['hours']) && !empty($gbp_primary['hours'])) {
		$new['hours'] = $gbp_primary['hours'];
	}

	if (empty($new['current-hours'])) {
		if (!empty($gbp_primary['current-hours']['weekdayDescriptions'])) {
			$new['current-hours'] = $gbp_primary['current-hours']['weekdayDescriptions'];
		} elseif (!empty($gbp_primary['current-hours']) && is_array($gbp_primary['current-hours'])) {
			$new['current-hours'] = $gbp_primary['current-hours'];
		}
	}

	return [$new, $diffs];
}

function ci_finalize_fields(array &$ci): void {
	$a = preg_replace('/\D+/', '', (string)($ci['area'] ?? ''));
	$p = preg_replace('/\D+/', '', (string)($ci['phone'] ?? ''));

	if (strlen($a) === 3 && strlen($p) === 7) {
		$ci['phone-format'] = sprintf('(%s) %s-%s', $a, substr($p, 0, 3), substr($p, 3));
	} else {
		unset($ci['phone-format']);
	}

	$city = trim((string)($ci['city'] ?? ''));
	$st   = trim((string)($ci['state-abbr'] ?? ''));
	if ($city !== '' && $st !== '') $ci['default-loc'] = "$city, $st";
	else unset($ci['default-loc']);

	// Prune trivial empties
	foreach ($ci as $k => $v) {
		if ($v === null) { unset($ci[$k]); continue; }
		if (is_string($v) && trim($v) === '') { unset($ci[$k]); continue; }
		if (is_array($v)) {
			$trimmed = array_filter(
				array_map(fn($x) => is_string($x) ? trim($x) : $x, $v),
				fn($x) => $x !== '' && $x !== null && $x !== []
			);
			if ($trimmed === []) unset($ci[$k]);
		}
	}
}


/*--------------------------------------------------------------
# Hours Builder
--------------------------------------------------------------*/

function ci_build_hours($periods, $wkdesc): array {
	$res   = ['compact' => '', 'openingHoursSpecification' => []];
	$byDay = array_fill(0, 7, []);

	$fmtTime = function(array $node): ?string {
		if (isset($node['time']) && preg_match('/^\d{3,4}$/', $node['time'])) {
			$t = str_pad($node['time'], 4, '0', STR_PAD_LEFT);
			return substr($t, 0, 2) . ':' . substr($t, 2, 2);
		}
		if (isset($node['hour'])) {
			$h = (int)$node['hour'];
			$m = isset($node['minute']) ? (int)$node['minute'] : 0;
			return sprintf('%02d:%02d', $h, $m);
		}
		return null;
	};

	if (is_array($periods)) {
		foreach ($periods as $p) {
			if (!isset($p['open'])) continue;
			$od = isset($p['open']['day']) ? (int)$p['open']['day'] : null;
			$ot = $fmtTime($p['open']);
			if ($od === null || $ot === null) continue;
			if (!isset($p['close'])) { $byDay[$od][] = ['00:00', '23:59']; continue; }
			$cd = isset($p['close']['day']) ? (int)$p['close']['day'] : $od;
			$ct = $fmtTime($p['close']);
			if ($ct === null) continue;
			if ($cd === $od) $byDay[$od][] = [$ot, $ct];
			else { $byDay[$od][] = [$ot, '23:59']; $byDay[$cd][] = ['00:00', $ct]; }
		}
	}

	if (!array_filter($byDay)) return $res;

	$abbrs       = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];
	$days        = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
	$groups      = [];
	$schemaParts = [];

	// Google numbers days Sunday = 0; walk them Monday-first
	foreach ([1, 2, 3, 4, 5, 6, 0] as $i => $gDay) {
		if (empty($byDay[$gDay])) continue;
		[$from, $to] = $byDay[$gDay][0];
		$groups["$from-$to"][] = $days[$i];
		$schemaParts[]         = $abbrs[$i] . ' ' . $from . '-' . $to;
	}

	foreach ($groups as $range => $dows) {
		[$opens, $closes] = explode('-', $range);
		$res['openingHoursSpecification'][] = [
			'@type'      => 'OpeningHoursSpecification',
			'dayOfWeek'  => $dows,
			'opens'      => $opens,
			'closes'     => $closes,
		];
	}

	$res['compact'] = implode(' ', $schemaParts);
	return $res;
}


/*--------------------------------------------------------------
# Schema Builder
--------------------------------------------------------------*/

/**
 * Map a customer_info['business-type'] value onto a REAL schema.org type.
 *
 * business-type was authored as a loose, lowercase site-category label ("restaurant",
 * "tattooshop", "electrician") and was previously passed straight through as the JSON-LD
 * @type. schema.org types are case-sensitive and finite, so "restaurant" is not a type at
 * all — Google can't classify the node, which kills the LocalBusiness rich result AND any
 * aggregateRating stars hanging off it. A fleet survey found 57 of 75 sites in that state.
 *
 * Anything already a valid type passes through unchanged (case-insensitively canonicalised).
 * Anything unrecognised falls back to LocalBusiness, which is always valid and always
 * accepted — deliberately preferred over guessing a narrower type wrong.
 */
function bp_schema_type_map(): array {
	return apply_filters('bp_schema_type_map', [
		// case-only fixes
		'restaurant'    => 'Restaurant',
		'electrician'   => 'Electrician',
		'plumber'       => 'Plumber',
		'physician'     => 'Physician',
		'motel'         => 'Motel',
		'resort'        => 'Resort',
		'clothingstore' => 'ClothingStore',
		'bookstore'     => 'BookStore',
		'localbusiness' => 'LocalBusiness',
		'organization'  => 'Organization',
		// label -> nearest real type
		'tattooshop'    => 'TattooParlor',
		'professional'  => 'ProfessionalService',
		'realestate'    => 'RealEstateAgent',
		'automotive'    => 'AutomotiveBusiness',
		'autobody'      => 'AutoBodyShop',
		'government'    => 'GovernmentOffice',
		'fitness'       => 'HealthClub',
		'musician'      => 'MusicGroup',
		'chiropractor'  => 'MedicalBusiness',
		'landscaper'    => 'HomeAndConstructionBusiness',
		'stone'         => 'HomeAndConstructionBusiness',
		'industrial'    => 'LocalBusiness',
		'agriculture'   => 'LocalBusiness',
		'animals'       => 'LocalBusiness',
		'firesafety'    => 'LocalBusiness',
		'publicfigure'  => 'Organization',
		// LearningResource is a CreativeWork, not an org — wrong node entirely
		'learningresource' => 'EducationalOrganization',
	]);
}

/** Known-good schema.org types we accept as-is (canonical casing). */
function bp_schema_valid_types(): array {
	return apply_filters('bp_schema_valid_types', [
		'LocalBusiness', 'Organization', 'ProfessionalService', 'GeneralContractor',
		'HomeAndConstructionBusiness', 'HVACBusiness', 'RoofingContractor', 'Electrician',
		'Plumber', 'HousePainter', 'Locksmith', 'MovingCompany', 'SelfStorage',
		'Restaurant', 'FoodEstablishment', 'CafeOrCoffeeShop', 'BarOrPub', 'Bakery',
		'Store', 'ClothingStore', 'BookStore', 'PetStore', 'HardwareStore',
		'AutomotiveBusiness', 'AutoBodyShop', 'AutoRepair', 'AutoDealer',
		'HealthAndBeautyBusiness', 'TattooParlor', 'BeautySalon', 'HairSalon', 'DaySpa',
		'MedicalBusiness', 'Physician', 'Dentist', 'VeterinaryCare',
		'SportsClub', 'HealthClub', 'ExerciseGym',
		'RealEstateAgent', 'LegalService', 'Attorney', 'AccountingService',
		'Motel', 'Hotel', 'Resort', 'LodgingBusiness',
		'EntertainmentBusiness', 'ChildCare', 'EducationalOrganization',
		'GovernmentOffice', 'MusicGroup', 'TravelAgency', 'Florist',
	]);
}

/** Normalise any business-type label to a valid schema.org type (LocalBusiness fallback). */
function bp_schema_normalize_type($type): string {
	$type = preg_replace('/\s+/', '', (string) $type);
	if ($type === '') return 'LocalBusiness';

	$lc = strtolower($type);

	// Already a valid type (any casing) — return the canonical form.
	foreach (bp_schema_valid_types() as $valid) {
		if (strtolower($valid) === $lc) return $valid;
	}

	$map = bp_schema_type_map();
	if (isset($map[$lc])) return $map[$lc];

	return 'LocalBusiness';
}

function ci_build_schema(array $ci, array $gbp_primary = [], array $google_info = [], array $opts = []): array {
	$opts += [
		'include_aggregate_rating' => true,
		'min_rating_value'         => 4.0,
	];

	$url  = get_bloginfo('url');
	$name = bp_decode_text( $ci['name'] ?? get_bloginfo('name') );
	$bt   = $ci['business-type'] ?? '';
	$type = is_array($bt) ? ($bt[0] ?? '') : $bt;
	$type = bp_schema_normalize_type($type);

	if (!empty($ci['site-type']) && strtolower((string)$ci['site-type']) === 'hvac') {
		$type = 'HVACBusiness';
	}

	$email  = $ci['email'] ?? null;
	$digits = fn($v) => preg_replace('/\D+/', '', (string)$v);
	$a      = $digits($ci['area'] ?? '');
	$p      = $digits($ci['phone'] ?? '');
	if ($a === '' && strlen($p) === 10) { $a = substr($p, 0, 3); $p = substr($p, 3); }
	$telephone = (strlen($a) === 3 && strlen($p) === 7) ? ('+1' . $a . $p) : (($a . $p) ? '+1' . $a . $p : null);

	$addr = array_filter([
		'streetAddress'   => $ci['street']     ?? '',
		'addressLocality' => $ci['city']       ?? '',
		'addressRegion'   => $ci['state-abbr'] ?? ($ci['state-full'] ?? ''),
		'postalCode'      => $ci['zip']        ?? '',
		'addressCountry'  => 'US',
	], fn($v) => $v !== '');
	$addressNode = $addr ? (['@type' => 'PostalAddress'] + $addr) : null;

	$geo = (isset($ci['lat'], $ci['long']) && $ci['lat'] !== '' && $ci['long'] !== '')
		? ['@type' => 'GeoCoordinates', 'latitude' => (float)$ci['lat'], 'longitude' => (float)$ci['long']]
		: null;

	$hours = ci_build_hours($ci['hours']['periods'] ?? null, $ci['current-hours'] ?? null);

	$same = [];
	foreach (['facebook', 'instagram', 'linkedin', 'twitter', 'youtube', 'pinterest'] as $s) {
		if (!empty($ci[$s])) $same[] = $ci[$s];
	}

	$areaServed = [];
	if (!empty($ci['service-areas']) && is_array($ci['service-areas'])) {
		$seen = [];
		$ci['service-areas'][] = [$ci['city'] ?? null, $ci['state-full'] ?? null];
		foreach ($ci['service-areas'] as $city) {
			if (!isset($city[0], $city[1])) continue;
			$c     = preg_replace('/\s+/', ' ', trim((string)$city[0]));
			$st    = preg_replace('/\s+/', ' ', trim((string)$city[1]));
			if ($c === '' || $st === '') continue;
			$label = "$c, $st";
			if (isset($seen[$label])) continue;
			$seen[$label]  = 1;
			$citySlug      = rawurlencode(str_replace(' ', '_', $c));
			$stateSlug     = rawurlencode(str_replace(' ', '_', $st));
			$areaServed[]  = [
				'@type'  => 'AdministrativeArea',
				'name'   => $label,
				'sameAs' => "https://en.wikipedia.org/wiki/{$citySlug},_{$stateSlug}",
			];
		}
	}

	$catalogName = 'Our Services';
	if (!empty($ci['site-type']) && strtolower((string)$ci['site-type']) === 'hvac') {
		$catalogName = 'HVAC Services';
	} elseif (is_array($bt) && !empty($bt[1])) {
		$catalogName = trim((string)$bt[1]);
	}

	$serviceNames = array_values(array_unique(array_filter(array_map('trim', (array)($ci['service-names'] ?? [])))));
	if (empty($serviceNames)) $serviceNames = [$catalogName];

	$offers = [];
	foreach ($serviceNames as $svc) {
		if ($svc === '') continue;
		$offers[] = [
			'@type'       => 'Offer',
			'itemOffered' => [
				'@type'    => 'Service',
				'name'     => $svc,
				'provider' => ['@id' => home_url('#organization')],
			],
		];
	}
	$hasOfferCatalog = $offers ? [
		'@type'           => 'OfferCatalog',
		'@id'             => home_url('#offer-catalog'),
		'name'            => $catalogName,
		'itemListElement' => $offers,
	] : null;

	$logo = null;
	if (!empty($ci['logo'])) {
		$logo = is_array($ci['logo']) ? $ci['logo'] : ['@type' => 'ImageObject', 'url' => $ci['logo']];
	}

	$additionalType = '';
	if (function_exists('ci_additional_type_url')) {
		$friendly       = is_array($bt) ? ($bt[1] ?? '') : (string)$bt;
		$additionalType = ci_additional_type_url($type, $friendly, $ci['site-type'] ?? '');
	}

	if (empty($google_info)) {
		$google_info = get_option('bp_gbp_update') ?: [];
	}
	$aggregateRating = null;
	if ($opts['include_aggregate_rating'] && !empty($ci['pid'])) {
		$pids  = is_array($ci['pid']) ? $ci['pid'] : [$ci['pid']];
		$prime = $pids[0] ?? null;
		if ($prime && isset($google_info[$prime])) {
			$rv = (float)($google_info[$prime]['google-rating']  ?? 0);
			$rc = (int)  ($google_info[$prime]['google-reviews'] ?? 0);
			if ($rc > 0 && $rv >= $opts['min_rating_value']) {
				$aggregateRating = [
					'@type'       => 'AggregateRating',
					'ratingValue' => round($rv, 1),
					'bestRating'  => 5,
					'worstRating' => 1,
					'ratingCount' => $rc,
				];
			}
		}
	}

	$priceRange = $ci['price-range'] ?? '$$';
	$hasMap     = (!empty($ci['cid'])) ? ('https://maps.google.com/?cid=' . rawurlencode((string)$ci['cid'])) : null;

	$schema = [
		'@context'   => 'https://schema.org',
		'@type'      => $type,
		'name'       => $name,
		'url'        => $url,
		'priceRange' => $priceRange,
	];

	if ($email)           $schema['email']     = $email;
	if ($telephone)       $schema['telephone'] = $telephone;
	if ($addressNode)     $schema['address']   = $addressNode;
	if ($geo)             $schema['geo']       = $geo;

	if (!empty($hours['openingHoursSpecification'])) {
		$schema['openingHoursSpecification'] = $hours['openingHoursSpecification'];
		if (!empty($hours['compact'])) $schema['openingHours'] = $hours['compact'];
	}

	if ($same)            $schema['sameAs']          = $same;
	if ($areaServed)      $schema['areaServed']      = $areaServed;
	if ($hasOfferCatalog) $schema['hasOfferCatalog'] = $hasOfferCatalog;
	if ($aggregateRating) $schema['aggregateRating'] = $aggregateRating;
	if ($logo)            $schema['logo']            = $logo;
	if ($additionalType)  $schema['additionalType']  = $additionalType;
	if ($hasMap)          $schema['hasMap']          = $hasMap;

	return $schema;
}

function bp_ymd_to_ts(string $ymd): int {
    $dt = DateTime::createFromFormat('Ymd', $ymd);
    return $dt ? $dt->getTimestamp() : 0;
}