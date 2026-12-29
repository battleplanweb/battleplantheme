<?php
/* Battle Plan Web Design Functions: Main

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Functions to extend WordPress
# Basic Theme Set Up
# User Roles
# Custom Hooks
# Custom Actions

*/

require_once get_template_directory().'/functions-global.php';

/*--------------------------------------------------------------
# Functions to extend WordPress
--------------------------------------------------------------*/

// Handle WP_Queries properly
// Let shortcodes accept either orderby or order_by — copies whichever was typed into $key (the one the shortcode reads)
function bp_orderby_atts($atts, $key = 'order_by') {
	if ( !is_array($atts) ) return $atts;
	$alt = $key === 'orderby' ? 'order_by' : 'orderby';
	if ( isset($atts[$alt]) && !isset($atts[$key]) ) $atts[$key] = $atts[$alt];
	return $atts;
}

function bp_WP_Query($post_type, $args = []) {
	$defaults = [
		'post_type'              => $post_type,
		'post_status'            => 'publish',
		'posts_per_page'         => 4,
		'orderby'                => 'date',
		'order'                  => 'DESC',
		'cache_results'          => false,
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false
	];

	$args = array_merge($defaults, $args);

	if (!empty($args['orderby']) && ($args['orderby'] === 'recent' || stripos($args['orderby'], 'view') !== false || $args['orderby'] === 'rand')) {
		$ids = get_posts([
			'post_type'      => $post_type,
			'post_status'    => $args['post_status'],
			'posts_per_page' => -1,
			'fields'         => 'ids'
		]);

		if (!empty($ids)) {
			shuffle($ids);
			$args['post__in'] = $ids; // Use full list
			$args['orderby'] = 'post__in';
		}
	}

	$tax = $args['taxonomy'] ?? $args['tax'] ?? null;
	$terms = $args['terms'] ?? $args['term'] ?? null;

	if (!empty($tax) && !empty($terms)) {
		$terms = is_string($terms) ? array_map('trim', explode(',', $terms)) : (array) $terms;
		$operator = strtolower($args['tax_operator'] ?? 'and') === 'or' ? 'OR' : 'AND';
		$args['tax_query'] = ['relation' => $operator];
		foreach ($terms as $term) {
			$args['tax_query'][] = [
				'taxonomy' => $tax,
				'field'    => 'slug',
				'terms'    => [$term]
			];
		}
		unset($args['taxonomy'], $args['terms'], $args['tax'], $args['term'], $args['tax_operator']);
	}

	if (!empty($args['tax_multi']) && is_array($args['tax_multi'])) {
		$tax_query = ['relation' => $args['tax_relation'] ?? 'OR'];
		foreach ($args['tax_multi'] as $tax => $terms) {
			foreach ((array) $terms as $term) {
				$tax_query[] = [
					'taxonomy' => $tax,
					'field'    => 'slug',
					'terms'    => [$term]
				];
			}
		}
		$args['tax_query'] = $tax_query;
		unset($args['tax_multi'], $args['tax_relation']);
	}

	if (!empty($args['start']) || !empty($args['end'])) {
		$args['date_query'] = [[
			'after'     => $args['start'] ?? null,
			'before'    => $args['end'] ?? null,
			'inclusive' => true
		]];
		unset($args['start'], $args['end']);
	}

	if (!empty($args['mime_type'])) {
		$args['post_mime_type'] = $args['mime_type'];
		unset($args['mime_type']);
	}

	return new WP_Query($args);
}


// Print variable or array for debugging
function showMe($something, $die = false, $echo = true) {
	$print = '';

	if (is_array($something)) {
		$something = array_slice($something, 0, 250);
		$print = print_r($something, true);
	} else {
		$print = (string) $something;
	}

	if ($die) {
		wp_die($print);
	}

	$print =  '<details style="margin-top:50px"><summary style="cursor:pointer">Customer Info (debug)</summary><pre style="width: 100%; max-width: 1000px; max-height:220px; overflow:auto; margin:10px 0 0;">'.$print.'</pre></details>';

	if ($echo) {
		echo $print;
	}

	return $print;
}

// Format Page Titles from slugs for stats and audit
if (!function_exists('bp_ga4_path_to_label')) {
    function bp_ga4_path_to_label(string $path): string {
        $path = strtok($path, '?');
        $path = trim($path, '/');
        if ($path === '') return 'Home';
        $segments = explode('/', $path);
        $labels = array_map(function($segment) {
            return ucwords(str_replace('-', ' ', $segment));
        }, $segments);
        return implode(' > ', $labels);
    }
}

// Search Console index coverage split by page group — tallies the per-URL _bp_gsc_indexed stamps that
// bp_gsc_collect_index_coverage() leaves in post/term meta. Main = pages, Blog = posts, Jobsite = the
// jobsite_geo-services /service/ term pages, Secondary = everything else (landing, universal…). Shared by
// the weekly collector (history) and the Analytics page (live fallback). Returns [group => ['i'=>, 'n'=>]].
function bp_gsc_coverage_by_group(): array {
    global $wpdb;
    $out = ['main' => ['i' => 0, 'n' => 0], 'secondary' => ['i' => 0, 'n' => 0], 'blog' => ['i' => 0, 'n' => 0], 'jobsite' => ['i' => 0, 'n' => 0]];
    $map = ['page' => 'main', 'post' => 'blog'];
    foreach ((array) $wpdb->get_results("SELECT p.post_type t, pm.meta_value v, COUNT(*) c FROM {$wpdb->postmeta} pm
        JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_status = 'publish'
        WHERE pm.meta_key = '_bp_gsc_indexed' GROUP BY p.post_type, pm.meta_value") as $r) {
        $out[$map[$r->t] ?? 'secondary'][$r->v === '1' ? 'i' : 'n'] += (int) $r->c;
    }
    foreach ((array) $wpdb->get_results("SELECT tm.meta_value v, COUNT(*) c FROM {$wpdb->termmeta} tm
        JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'jobsite_geo-services'
        WHERE tm.meta_key = '_bp_gsc_indexed' GROUP BY tm.meta_value") as $r) {
        $out['jobsite'][$r->v === '1' ? 'i' : 'n'] += (int) $r->c;
    }
    return $out;
}

// Send an email to myself
function emailMe($subject, $htmlMessage, $replyTo = null) {
    $to = 'glendon@bp-webdev.com';

    $subject = trim(preg_replace('/\r|\n/', '', (string) $subject));

    $headers = ['Content-Type: text/html; charset=UTF-8'];
    if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'Reply-To: ' . $replyTo;
    }

    // Deliver through wp_mail() so it rides the site's configured Brevo transport
    // (WP Mail SMTP). Raw PHP mail() from WP Engine is unauthenticated (no SPF/DKIM)
    // and was being silently dropped / spam-filed — which hid a year-long GBP sync
    // outage because these internal alerts never actually arrived.
    return wp_mail($to, $subject, (string) $htmlMessage, $headers);
}


// Check if current page is log in screen
function is_wplogin() {
    if ( ($GLOBALS['pagenow'] ?? '') === 'wp-login.php' || ($_SERVER['PHP_SELF'] ?? '') === '/wp-login.php' ) return true;
    $root = str_replace(array('\\','/'), DIRECTORY_SEPARATOR, ABSPATH);
    return (bool) array_intersect([$root.'wp-login.php', $root.'wp-register.php'], get_included_files());
}

// The one mobile user-agent pattern, shared by PHP and the client-side stamp below, so the two can
// never drift apart. Deliberately identical syntax in both languages — do not "improve" it in one place.
function bp_mobile_ua_pattern() {
	return '(android|avantgo|blackberry|bolt|boost|cricket|docomo|fone|hiptop|mini|mobi|palm|phone|pie|tablet|up\.browser|up\.link|webos|wos)';
}

// Check if user is on a mobile device.
//
// ⚠️ SERVER-SIDE ONLY — NEVER let this change the HTML. EverCache stores ONE cached page per URL
// with no `Vary: User-Agent`, so whichever device warms the cache gets served to every other device
// for the life of that entry. Any is_mobile() branch in output means a phone can warm the cache and
// desktop visitors then receive the mobile page (and vice versa). That is exactly how
// `addMenuIcon is not defined` reached desktop browsers: the desktop-only script tag was gated on
// this, so the mobile-warmed HTML omitted it while script-site.js still called it.
//
// Branch on the CLIENT instead — `window.bpIsMobile` / the screen-mobile|screen-desktop body class,
// both stamped by battleplan_stampDeviceClass() below. Safe remaining uses of this function are ones
// that never touch markup (e.g. labelling the device in a notification email).
function is_mobile() {
    return preg_match( '/' . bp_mobile_ua_pattern() . '/i', $_SERVER["HTTP_USER_AGENT"] ?? '' );
}

// Check if business is currently open
function bp_build_open_intervals(array $periods, string $tz, int $horizonDays=14): array {
	$tzobj=new DateTimeZone($tz);
	$parseDate=function($d) use($tzobj){
		if ($d instanceof DateTimeInterface) return ['year'=>(int)$d->format('Y'),'month'=>(int)$d->format('n'),'day'=>(int)$d->format('j')];
		if (is_array($d) && isset($d['year'],$d['month'],$d['day'])) return ['year'=>(int)$d['year'],'month'=>(int)$d['month'],'day'=>(int)$d['day']];
		if (!is_string($d)) return null; $s=trim($d);
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$s)) { [$y,$m,$da]=array_map('intval',explode('-',$s)); return ['year'=>$y,'month'=>$m,'day'=>$da]; }
		if (preg_match('/^\d{8}$/',$s)) { $y=(int)substr($s,0,4); $m=(int)substr($s,4,2); $da=(int)substr($s,6,2); return ['year'=>$y,'month'=>$m,'day'=>$da]; }
		if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/',$s)) { $dt=DateTimeImmutable::createFromFormat('n/j/Y',$s,$tzobj); return $dt?['year'=>(int)$dt->format('Y'),'month'=>(int)$dt->format('n'),'day'=>(int)$dt->format('j')]:null; }
		if (ctype_digit($s)) { $dt=(new DateTimeImmutable('@'.$s))->setTimezone($tzobj); return ['year'=>(int)$dt->format('Y'),'month'=>(int)$dt->format('n'),'day'=>(int)$dt->format('j')]; }
		$ts=strtotime($s); if ($ts!==false) { $dt=(new DateTimeImmutable('@'.$ts))->setTimezone($tzobj); return ['year'=>(int)$dt->format('Y'),'month'=>(int)$dt->format('n'),'day'=>(int)$dt->format('j')]; }
		return null;
	};
	$norm=function($x) use (&$norm,$parseDate){
		if (is_string($x)) {
			$s=trim($x); $sl=strtolower($s);
			if ($sl===''||$sl==='closed') return null;
			if (in_array($sl,['24/7','24x7','247'],true)) return ['open'=>['time'=>'0000'],'close'=>['time'=>'2359']];
			if (strpos($s,'-')!==false) { [$o,$c]=array_map('trim',explode('-',$s,2)); $o=preg_replace('/[^0-9]/','',$o); $c=preg_replace('/[^0-9]/','',$c); $o=str_pad((string)$o,4,'0',STR_PAD_LEFT); $c=str_pad((string)$c,4,'0',STR_PAD_LEFT); return ['open'=>['time'=>$o],'close'=>['time'=>$c]]; }
			return null;
		}
		if (is_array($x)) {
			if (isset($x['open'])&&is_string($x['open'])) { $o=$norm($x['open']); $x['open']=$o['open']??[]; }
			if (isset($x['close'])&&is_string($x['close'])) { $c=$norm($x['close']); $x['close']=$c['close']??[]; }
			if (isset($x['open']['date']))  $x['open']['date']=$parseDate($x['open']['date']);
			if (isset($x['close']['date'])) $x['close']['date']=$parseDate($x['close']['date']);
			return $x;
		}
		return null;
	};
	$_tmp=[]; foreach($periods as $p){ $p=$norm($p); $p&&$_tmp[]=$p; } $periods=$_tmp;

	$now=new DateTimeImmutable('now',$tzobj);
	$out=[];

	$dated=[]; $weekly=[];
	foreach($periods as $p) (!empty($p['open']['date'])||!empty($p['close']['date'])) ? $dated[]=$p : $weekly[]=$p;

	// DATED
	foreach($dated as $p){
		$o=$p['open']??[]; $c=$p['close']??[];
		if (empty($o['date'])) continue;
		$ot=$o['time']??null;
		$oh=isset($o['hour'])?(int)$o['hour']:(isset($ot)&&strlen($ot)>=2?(int)substr($ot,0,2):null);
		$om=isset($o['minute'])?(int)$o['minute']:(isset($ot)&&strlen($ot)>=4?(int)substr($ot,2,2):0);
		if ($oh===null) continue;
		$od=is_array($o['date'])?$o['date']:$parseDate($o['date']); if(!$od) continue;
		$start=new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00',$od['year'],$od['month'],$od['day'],$oh,$om),$tzobj);

		if ($c) {
			$ct=$c['time']??null;
			if (!empty($c['date'])) { $cd=is_array($c['date'])?$c['date']:$parseDate($c['date']); if(!$cd) $cd=['year'=>(int)$start->format('Y'),'month'=>(int)$start->format('m'),'day'=>(int)$start->format('d')];
				$ch=isset($c['hour'])?(int)$c['hour']:(isset($ct)&&strlen($ct)>=2?(int)substr($ct,0,2):0);
				$cm=isset($c['minute'])?(int)$c['minute']:(isset($ct)&&strlen($ct)>=4?(int)substr($ct,2,2):0);
				$end=new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00',$cd['year'],$cd['month'],$cd['day'],$ch,$cm),$tzobj);
			} else {
				$ch=isset($c['hour'])?(int)$c['hour']:(isset($ct)&&strlen($ct)>=2?(int)substr($ct,0,2):0);
				$cm=isset($c['minute'])?(int)$c['minute']:(isset($ct)&&strlen($ct)>=4?(int)substr($ct,2,2):0);
				$end=$start->setTime($ch,$cm);
			}
		} else $end=$start->modify('+1 day');

		($end <= $start) && ($end=$end->modify('+1 day'));
		$out[]=['start'=>$start->getTimestamp(),'end'=>$end->getTimestamp()];
	}

	// WEEKLY → project next N days
	$today0=$now->setTime(0,0);
	for($d=0;$d<$horizonDays;$d++){
		$dayDate=$today0->modify("+$d days");
		$dow=(int)$dayDate->format('N'); // 1..7 Mon..Sun
		foreach($weekly as $p){
			$o=$p['open']??[]; $c=$p['close']??[];
			if (!isset($o['day'])) continue;
			$openDay=(int)$o['day']; $openDay===0 && ($openDay=7);
			if ($openDay!==$dow) continue;

			$ot=$o['time']??null;
			$oh=isset($o['hour'])?(int)$o['hour']:(isset($ot)&&strlen($ot)>=2?(int)substr($ot,0,2):null);
			$om=isset($o['minute'])?(int)$o['minute']:(isset($ot)&&strlen($ot)>=4?(int)substr($ot,2,2):0);
			if ($oh===null) continue;
			$start=$dayDate->setTime($oh,$om);

			if ($c) {
				$ct=$c['time']??null;
				$ch=isset($c['hour'])?(int)$c['hour']:(isset($ct)&&strlen($ct)>=2?(int)substr($ct,0,2):null);
				$cm=isset($c['minute'])?(int)$c['minute']:(isset($ct)&&strlen($ct)>=4?(int)substr($ct,2,2):0);
				if (isset($c['day'])) {
					$closeDay=(int)$c['day']; $closeDay===0 && ($closeDay=7);
					$delta=$closeDay-$openDay; $delta<0 && ($delta+=7);
					$end=$start->modify("+$delta days")->setTime($ch??0,$cm??0);
				} else $end=$start->setTime($ch??0,$cm??0);
			} else $end=$start->modify('+1 day');

			($end <= $start) && ($end=$end->modify('+1 day'));
			$out[]=['start'=>$start->getTimestamp(),'end'=>$end->getTimestamp()];
		}
	}

	return $out;
}

// use Eastern Time Zone for all dates
function bp_date($format = 'Y-m-d H:i:s', $timestamp = null) {
	$tz  = new DateTimeZone('America/New_York');
	$now = new DateTime(
		$timestamp ? '@'.$timestamp : 'now',
		new DateTimeZone('UTC')
	);

	$now->setTimezone($tz);
	return $now->format($format);
}

function bp_is_open_at(array $periods,string $tz,?int $ts=null): bool {
    $now = $ts ?? (new DateTimeImmutable('now', new DateTimeZone($tz)))->getTimestamp();
    foreach (bp_build_open_intervals($periods, $tz) as $iv) {
        if ($iv['start'] <= $now && $now < $iv['end']) return true;
    }
    return false;
}

function bp_next_change_at(array $periods,string $tz,?int $ts=null): ?array {
	$now=$ts ?? (new DateTimeImmutable('now',new DateTimeZone($tz)))->getTimestamp();
	foreach (bp_build_open_intervals($periods,$tz) as $iv) {
		if ($iv['start']<=$now && $now<$iv['end']) return ['state'=>'close','at'=>$iv['end']];
		if ($now<$iv['start']) return ['state'=>'open','at'=>$iv['start']];
	}
	return null;
}

function is_biz_open(?string $businessTz=null): bool {
	$customer_info = customer_info();

	if (empty($customer_info['pid-sync']) || $customer_info['pid-sync'] === false || $customer_info['pid-sync'] === "false") {
		return false;
	}

	$info=get_option('bp_gbp_update') ?: [];
	$ids=$customer_info['pid'] ?? 0; $ids=is_array($ids)?$ids:[$ids];
	$pid=$ids[0] ?? 0; if (!$pid) return false;

	$tz=$businessTz ?: wp_timezone_string(); // ← prefer per-location TZ if you have it
	$hours=$info[$pid]['current-hours'] ?? ($info[$pid]['hours'] ?? []);
	$periods=$hours['periods'] ?? [];

	return $periods ? bp_is_open_at($periods,$tz) : false;
}

// Get slug of current page --- can also use _PAGE_SLUG (slug only) and _PAGE_SLUG_FULL (slug + preceding directories)
function the_slug() {
	echo get_the_slug();
}

function get_the_slug() {
	$slug = basename(get_permalink());
	do_action('before_slug', $slug);
	$slug = apply_filters('slug_filter', $slug);
	do_action('after_slug', $slug);
	return $slug;
}

// Get ID from page, post or custom post type by entering slug or title
function getID($slug, $type=null) {
	$getCPT = $type ? array($type) : getCPT();
	$id = url_to_postid($slug);

	if ( $id != 0 ) return $id;

	foreach ($getCPT as $postType) :
		$page = get_page_by_path($slug, OBJECT, $postType);
		if ( $page ) return $page->ID;
	endforeach;

	foreach ($getCPT as $postType) :
		$query = bp_WP_Query($postType, [
			'name'           => $slug,
			'post_status'    => 'all',
			'posts_per_page' => 1
		]);

		if ( !empty( $query->posts ) ) :
			$page = $query->posts[0];
			return $page->ID;
		endif;
	endforeach;
}

// Identify user based on id, email or slug
function battleplan_identifyUser( $identifier='' ) {
	if ( $identifier == null || $identifier == "" ) : return wp_get_current_user();
	elseif ( is_numeric($identifier) ) : return get_user_by('id', $identifier);
	elseif ( strpos($identifier, '@') !== false ) : return get_user_by('email', $identifier);
	else: return get_user_by('slug', $identifier);
	endif;
}

function battleplan_getUserRole( $identifier='', $info='' ) {
	$user = battleplan_identifyUser( $identifier );
	$userMeta = $user ? get_userdata($user->ID) : false;
	if ( ! $userMeta ) return;

	global $wp_roles;
	$userRoleName = $userRoleDisplay = $userRoleCaps = "";
	foreach ( (array) $userMeta->roles as $userRole ) :
		$userRoleName .= $userRole;
		$userRoleDisplay .= $wp_roles->roles[$userRole]['name'] ?? '';
		$userRoleCaps .= print_r($user->get_role_caps(), true);
	endforeach;

	if ( $info == "" || $info == "name" ) return $userRoleName;
	if ( $info == "display" ) return $userRoleDisplay;
	if ( $info == "caps" || $info == "capabilities" ) return $userRoleCaps;
}

// Add data-{key}="{value}" to an image based on its custom fields
function getImgMeta($id) {
	$custom = get_post_custom( $id );
	if ( ! is_array( $custom ) ) return;
	if ( $keys = array_keys( $custom ) ) :
		$addMeta = "";
		foreach ($keys as $key) :
			if ( $key != "log-views" ) :
				$value = esc_attr(get_field( $key, $id));
				if ( substr($value, 0, 5) != "field" && !is_array($value) && $value != "" && $value != null && $value != "Array" ) :
					$key = ltrim($key, '_');
					$key = ltrim($key, '-');
					$addMeta .= ' data-'.$key.' = "'.$value.'"';
				endif;
			endif;
		endforeach;
		return $addMeta;
	endif;
}

// Read meta in custom field
function readMeta($id, $key, $single=true) {
	return get_post_meta( $id, $key, $single );
}

// Update meta in custom field (update_post_meta adds the key when it doesn't exist yet)
function updateMeta($id, $key, $value) {
	update_post_meta( $id, $key, $value );
}

// Delete custom field
function deleteMeta($id, $key) {
	delete_post_meta( $id, $key );
}

// Delete site option, then update it -- to ensure it won't be cached
function updateOption($option, $value, $autoload=null) {
	delete_option($option);
	update_option($option, $value, $autoload);
}

function getCPT() {
	$getCPT = get_post_types();
	$removeCPT = array('acf-field', 'acf-field-group', 'asp_coupons', 'asp-products', 'attachment', 'customize_changeset', 'custom_css', 'nav_menu_item', 'oembed_cache', 'revision', 'stripe_order', 'user_request', 'wp_block', 'wp_global_styles', 'wphb_minify_group', 'wp_navigation', 'wp_template', 'wp_template_part');
	$moveCPTs = array ('landing', 'page', 'universal', 'elements');

	foreach ($removeCPT as $remove) unset($getCPT[$remove]);

	foreach ( $moveCPTs as $moveCPT ) :
		unset($getCPT[$moveCPT]);
		array_unshift($getCPT, $moveCPT);
	endforeach;

	return $getCPT;
}

// Convert time into seconds
function convertTime($howMany, $howMuch) {
	$unit = [ 'second' => 1, 'minute' => 60, 'hour' => 3600, 'day' => 86400, 'week' => 604800, 'month' => 2618784, 'year' => 31449600 ][ rtrim((string) $howMuch, 's') ] ?? null;
	return $unit === null ? null : $howMany * $unit;
}

// Display time elapsed since a UNIX stamp
function timeElapsed(int $time, int $precision = 5, string $display = 'all', string $abbr = 'none'): string {
    $time = time() - $time;

    if ($abbr === 'full') {
        [$month, $months, $day, $days, $hour, $hours, $minute, $minutes, $second, $seconds]
            = ['M','M','d','d','h','h','m','m','s','s'];
    } elseif ($abbr === 'short') {
        [$month, $months, $day, $days, $hour, $hours, $minute, $minutes, $second, $seconds]
            = ['mo','mo','day','day','hr','hr','min','min','sec','sec'];
    } else {
        [$month, $months, $day, $days, $hour, $hours, $minute, $minutes, $second, $seconds]
            = ['month','months','day','days','hour','hours','minute','minutes','second','seconds'];
    }

    $singular = compact('month','day','hour','minute','second');
    $plural   = ['month'=>$months,'day'=>$days,'hour'=>$hours,'minute'=>$minutes,'second'=>$seconds];

    $divisors = ['month'=>2592000,'day'=>86400,'hour'=>3600,'minute'=>60,'second'=>1];

    // Single-unit display modes
    if ($display !== 'all') {
        $key = rtrim($display, 's'); // normalize 'days' -> 'day' etc
        if (isset($divisors[$key])) {
            $val   = number_format($time / $divisors[$key], $precision);
            $label = ($val == 1) ? $singular[$key] : $plural[$key];
            return "$val $label";
        }
    }

    // Full breakdown
    $remaining = $time;
    $parts     = [];

    foreach ($divisors as $key => $divisor) {
        $val = ($key === 'second') ? $remaining : floor($remaining / $divisor);
        $remaining -= $val * $divisor;
        if ($val > 0) {
            $parts[$key] = $val . ' ' . ($val == 1 ? $singular[$key] : $plural[$key]);
        }
    }

    return implode(', ', array_slice($parts, 0, $precision));
}

// Convert Sizes
// Grid span (1-12) for a size given as a percent, twelfths or a fraction ("50", "6", "6/12", "1/2")
function convertSize($size) {
	static $map = [
		'100' => 12, '12' => 12, '12/12' => 12, '1/1' => 12,
		'92' => 11, '11' => 11, '11/12' => 11,
		'83' => 10, '10' => 10, '10/12' => 10, '5/6' => 10, '4/5' => 10,
		'75' => 9, '9' => 9, '9/12' => 9, '3/4' => 9,
		'67' => 8, '8' => 8, '8/12' => 8, '2/3' => 8,
		'58' => 7, '7' => 7, '7/12' => 7, '3/5' => 7,
		'50' => 6, '6' => 6, '6/12' => 6, '1/2' => 6,
		'42' => 5, '5' => 5, '5/12' => 5, '2/5' => 5,
		'33' => 4, '4' => 4, '4/12' => 4, '1/3' => 4,
		'25' => 3, '3' => 3, '3/12' => 3, '1/4' => 3,
		'17' => 2, '2' => 2, '2/12' => 2, '1/6' => 2, '1/5' => 2,
		'1' => 1, '1/12' => 1,
	];
	// "8" was claimed by span 8 above before it could reach the "8 percent = 1" rule, so it stays 8
	return $map[(string) $size] ?? null;
}

// Find text width based on picture width
function getTextSize( $picSize ) {
	static $map = [
		'11' => '1/12', '11/12' => '1/12',
		'10' => '1/6', '10/12' => '1/6', '5/6' => '1/6',
		'9' => '1/4', '9/12' => '1/4', '3/4' => '1/4',
		'8' => '1/3', '8/12' => '1/3', '2/3' => '1/3',
		'7' => '5/12', '7/12' => '5/12',
		'6' => '1/2', '6/12' => '1/2', '1/2' => '1/2',
		'5' => '7/12', '5/12' => '7/12',
		'4' => '2/3', '4/12' => '2/3', '1/3' => '2/3',
		'3' => '3/4', '3/12' => '3/4', '1/4' => '3/4',
		'2' => '5/6', '2/12' => '5/6', '1/6' => '5/6',
		'1' => '11/12', '1/12' => '11/12',
		'1/5' => '4/5', '2/5' => '3/5', '3/5' => '2/5', '4/5' => '1/5',
	];
	return $map[(string) $picSize] ?? "100";
}

// Set up function to print contents of an array
function printArray($array) {
	return implode('', (array) $array);
}

// Set up function to add / remove terms on post in front end
function adjustTerms( $post_id, $term, $taxonomy, $add_or_remove ) {
	if ( ! is_numeric( $term ) ) :
		$term = get_term( $term, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) return false;
		$term_id = $term->term_id;
	else :
		$term_id = $term;
	endif;
	$new_terms = array();
	$today_terms = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
	foreach ( $today_terms as $today_term ) :
		if ( $today_term != $term_id ) $new_terms[] = intval( $today_term );
	endforeach;
	if ( $add_or_remove == "add" ) $new_terms[] = intval( $term_id );
	return wp_set_object_terms( $post_id, $new_terms, $taxonomy );
}

// Add Restrict Max & Min params in nav-menus
add_action( 'wp_nav_menu_item_custom_fields', 'battleplan_addMenuVisibility', 10, 2 );
function battleplan_addMenuVisibility( $item_id, $item ) {
	$restrictMax = readMeta( $item_id, 'bp_menu_restrict_max', true );
	$restrictMin = readMeta( $item_id, 'bp_menu_restrict_min', true );
	?>
	<div class="clearfix"></div>
	<p class="description description-thin"><?php _e( "Restrict Max", 'menu-restrict-max' ); ?><br>
	    <input type="hidden" class="nav-menu-id" value="<?php echo $item_id ;?>" >
	    <input type="text" name="menu_restrict_max[<?php echo $item_id ;?>]" id="menu-restrict-max-<?php echo $item_id ;?>" value="<?php echo esc_attr( $restrictMax ); ?>" >
	</p>
	<p class="description description-thin"><?php _e( "Restrict Min", 'menu-restrict-min' ); ?><br>
	    <input type="hidden" class="nav-menu-id" value="<?php echo $item_id ;?>" >
	    <input type="text" name="menu_restrict_min[<?php echo $item_id ;?>]" id="menu-restrict-min-<?php echo $item_id ;?>" value="<?php echo esc_attr( $restrictMin ); ?>" >
	</p>
	<?php
}

add_action( 'wp_update_nav_menu_item', 'battleplan_saveMenuVisibility', 10, 2 );
function battleplan_saveMenuVisibility( $menu_id, $item_id ) {
	if ( isset( $_POST['menu_restrict_max'][$item_id]  ) ) :
		$sanitized_data = sanitize_text_field( $_POST['menu_restrict_max'][$item_id] );
		updateMeta( $item_id, 'bp_menu_restrict_max', $sanitized_data );
	else:
		deleteMeta( $item_id, 'bp_menu_restrict_max' );
	endif;
	if ( isset( $_POST['menu_restrict_min'][$item_id]  ) ) :
		$sanitized_data = sanitize_text_field( $_POST['menu_restrict_min'][$item_id] );
		updateMeta( $item_id, 'bp_menu_restrict_min', $sanitized_data );
	else:
		deleteMeta( $item_id, 'bp_menu_restrict_min' );
	endif;
}

// Populate a secondary menu or sub-menu with posts/pages from any custom post type
// (The arguments used to be wiped by a `global $cpt, $max, $orderby, $seq;` line, so this added nothing)
function fillMenu($cpt, $max = "-1", $orderby = "title", $seq = "asc") {
	foreach ( explode(",", $cpt) as $type ) :
		add_filter( 'wp_get_nav_menu_items', function ($items, $menu, $args) use ($type, $max, $orderby, $seq) {
			$child_items = array();
			$menu_order = count($items);
			$parent_item_id = NULL;

			foreach ( $items as $item ) :
				if ( is_array($item->classes) && in_array($type, $item->classes) ) $parent_item_id = $item->ID;
			endforeach;

			$args = array ( 'numberposts'=>$max, 'offset'=>0, 'category'=>'', 'orderby'=>$orderby, 'order'=>$seq, 'post_type'=>$type, 'suppress_filters'=>true, );

			foreach ( get_posts( $args ) as $post ) :
				$post->menu_item_parent = $parent_item_id;
				$post->post_type = 'nav_menu_item';
				$post->object = 'custom';
				$post->type = 'custom';
				$post->menu_order = ++$menu_order;
				$post->title = $post->post_title;
				$post->url = get_permalink( $post->ID );
				array_push($child_items, $post);
			endforeach;
			return array_merge( $items, $child_items );
		}, 10, 3);
	endforeach;
}

// Truncate text
function truncateText($string, $limit="250", $break=" ", $pad="...") {
	if (strlen($string) <= $limit) return $string;
  	if (($breakpoint = strpos($string, $break, $limit)) !== false ) :
    	if ($breakpoint < strlen($string) - 1) :
      		$string = substr($string, 0, $breakpoint).$pad;
   		endif;
  	endif;
  	return $string;
}

// Remove sidebar from specific pages
function battleplan_remove_sidebar( $classes ) {
	$classes = str_replace(array('sidebar-line', 'sidebar-right', 'sidebar-left'), 'sidebar-none', $classes);
	return $classes;
}

function removeSidebar($classes, $addClasses, $pages) {
	foreach ($pages as $page) :
		if ( _PAGE_SLUG == $page || in_array($page, $classes) ) return battleplan_remove_sidebar( $addClasses );
	endforeach;
	return $addClasses;
}

// If post has "remove sidebar" checked, set necessary classes on <body>
add_filter( 'body_class', 'battleplan_CheckRemoveSidebar', 50 );
function battleplan_CheckRemoveSidebar( $classes ) {
	// Always remove sidebar on /debug page
	if ( is_page('debug') || trim($_SERVER['REQUEST_URI'], '/') === 'debug' || readMeta( get_the_ID(), '_bp_remove_sidebar', true ) ) {
		return battleplan_remove_sidebar( $classes );
	}

	return $classes;
}

// If post is a "landing" page, add .home to body class for CSS purposes
add_filter( 'body_class', 'battleplan_addHomeBodyClassToOptimized', 70 );
function battleplan_addHomeBodyClassToOptimized( $classes ) {
	$jobsite_geo = get_option('jobsite_geo');
	if ( bp_module_on($jobsite_geo) ) return $classes;
	if ( get_post_type() == "landing" && preg_match ('/, [A-Z]{2}$/', get_the_title() ) === 1 ) array_push($classes, 'home', 'alt-home');
	return $classes;
}

// If search page, remove .home from body class
add_filter( 'body_class', 'battleplan_removeHomeBodyClassOnSearch', 80 );
function battleplan_removeHomeBodyClassOnSearch( $classes ) {
	if ( get_post_type() == "search" ) :
		$home = array_search('home', $classes);
		if( $home !== FALSE ) unset($classes[$home]);
	endif;
	return $classes;
}

// Ensure all classes that have been added to <body> exist as an array
add_filter( 'body_class', 'battleplan_bodyClassArray', 100 );
function battleplan_bodyClassArray( $classes ) {
	$newClasses = array();
	foreach ($classes as $class) :
		$class = explode(" ", $class);
		$newClasses = array_merge( $newClasses, $class );
	endforeach;
	return $newClasses;
}

// Stamp images and teasers with date and figure counts
function battleplan_countTease( $id, $override=false ) {
	if ( !$override && ( _USER_LOGIN == "battleplanweb" || _IS_BOT ) ) return;

	// log-views = one ['date', 'views'] row per day, newest first, capped at the 365 days the totals read.
	// New posts are seeded with a flat ['date'=>…, 'views'=>0] (functions-admin.php) that isn't a row; skipping it
	// matters: with no row 0 the old code measured "days since last view" from 1970 and padded ~20,000 empty days
	// into the array on a post's first view, then rewrote that whole array on every view after.
	$getViews = array_values( array_filter( (array) readMeta($id, 'log-views'), fn($row) => is_array($row) && isset($row['date']) ) );

	$today = strtotime(date("F j, Y"));
	$dateDiff = $getViews ? (int)(($today - strtotime($getViews[0]['date'])) / 86400) : 0;
	$viewsToday = 0;

	if ( $dateDiff > 0 ) : // day has passed: add a zero row for each missed day (only the last 365 can ever be read)
		for ( $i = max(1, $dateDiff - 364); $i <= $dateDiff; $i++ ) {
			array_unshift($getViews, array ('date'=>date("F j, Y", $today - ( ($dateDiff - $i) * 86400)), 'views'=>0));
		}
	elseif ( $getViews ) :
		$viewsToday = (int)$getViews[0]['views'];
	endif;

	updateMeta($id, 'log-last-viewed', strtotime(date("F j, Y g:i a")));

	$viewsToday++;
	array_shift($getViews);
	array_unshift($getViews, array ('date'=>date('F j, Y', $today), 'views'=>$viewsToday));
	$getViews = array_slice($getViews, 0, 365);
	updateMeta($id, 'log-views', $getViews);

	updateMeta($id, 'log-views-today', $viewsToday);
	foreach ( array(7, 30, 90, 180, 365) as $days ) {
		updateMeta($id, 'log-views-total-'.$days.'day', array_sum(array_map('intval', array_column(array_slice($getViews, 0, $days), 'views'))));
	}
}

/*--------------------------------------------------------------
# Basic Theme Set Up
--------------------------------------------------------------*/
// Enable auto-updates on plugins and themes
add_filter( 'auto_update_theme', '__return_true' );
add_filter( 'auto_update_plugin', '__return_true' );

// Allow Git Updater to work despite WP Engine problems
add_filter( 'gu_ignore_dot_org', '__return_true' );

// One-time fix: clear any stale Redis entry from when gu_ignore_dot_org was inactive.
// Runs once per site and never again.
add_action('admin_init', function() {
	if ( get_site_option('bp_gu_stale_transient_fixed') ) return;
	$transient = get_site_transient('update_themes');
	if ( !empty($transient->response['battleplantheme']) && empty($transient->response['battleplantheme']['package']) ) {
		delete_site_transient('update_themes');
	}
	update_site_option('bp_gu_stale_transient_fixed', true);
}, 1);

// Disable update emails from WordPress
add_filter('auto_plugin_update_send_email', '__return_false');
add_filter('auto_theme_update_send_email', '__return_false');
add_filter('auto_core_update_send_email', 'battleplan_disable_core_update_emails', 10, 4 );
function battleplan_disable_core_update_emails( $send, $type, $core_update, $result ) {
	if ( !empty($type) && $type == 'success' ) return false;
  	return true;
}

// Determine how to sort custom post types
add_action( 'pre_get_posts', 'battleplan_handle_main_query', 1 );
function battleplan_handle_main_query( $query ) {
	if (!is_admin() && $query->is_main_query()) :
		if ( is_post_type_archive('testimonials') ) :
			$query->set( 'post_type','testimonials');
			$query->set( 'posts_per_page',10);
			$query->set( 'orderby','rand');
			/*
			$query->set( 'meta_key', 'log-views-total-30day' );
        	$query->set( 'orderby', 'meta_value_num' );
        	$query->set( 'order', 'ASC');
			*/
		endif;
		if ( is_post_type_archive('galleries') ) :
			$query->set( 'post_type','galleries');
			$query->set( 'posts_per_page',-1);
			$query->set( 'orderby','rand');
		endif;
		if ( is_post_type_archive('events') ) :
			$query->set( 'post_type','events');
			$query->set( 'posts_per_page',-1);
			$query->set( 'meta_key', 'start_date' );
        		$query->set( 'orderby', 'meta_value_num' );
        		$query->set( 'order', 'ASC');
		endif;
	endif;
}

// Determine RAND() with the seed from site option
add_filter('posts_orderby', 'battleplan_random_seed');
function battleplan_random_seed($orderby_statement) {
	if ( strpos( $orderby_statement, 'RAND()' ) !== FALSE ) $orderby_statement = 'RAND('._RAND_SEED.')';
    return $orderby_statement;
}

// Stamp the device class on <body> from the CLIENT, so the cached HTML stays device-agnostic.
//
// Runs as the first thing inside <body> (wp_body_open, priority 1). It is a parser-blocking inline
// script, so the class is on <body> before the browser paints anything — no FOUC, no CLS, no extra
// request. It uses the SAME user-agent pattern is_mobile() uses, so the class a visitor gets is
// identical to what the server used to emit; only the timing moved. Keeps the class on <body> (not
// <html>) because ~100 `body.screen-*` selectors across the child themes depend on that.
//
// Also publishes window.bpIsMobile for the deferred scripts (script-desktop / script-magic-menu),
// which self-gate on it instead of being conditionally enqueued.
add_action( 'wp_body_open', 'battleplan_stampDeviceClass', 1 );
function battleplan_stampDeviceClass() {
	echo '<script nonce="' . esc_attr(_BP_NONCE) . '">(function(){var m=/' . bp_mobile_ua_pattern() . '/i.test(navigator.userAgent);window.bpIsMobile=m;document.body.classList.add(m?"screen-mobile":"screen-desktop");})();</script>' . "\n";
}

// Add some defining classes to body
add_filter( 'body_class', 'battleplan_addBodyClasses', 30 );
function battleplan_addBodyClasses( $classes ) {
	$customer_info = customer_info();
	$classes[] = "slug-"._PAGE_SLUG;
	// screen-mobile / screen-desktop is NOT emitted here — it would bake a device into the cached
	// HTML (see is_mobile()). battleplan_stampDeviceClass() adds it client-side, before first paint.

	$siteType = $customer_info['site-type'] ?? null;
	$bizTypeRaw = $customer_info['business-type'] ?? null;
	$bizType    = is_array($bizTypeRaw) ? ($bizTypeRaw[0] ?? null) : $bizTypeRaw;

    if ( $siteType ) $classes[] = 'site-type-'.strtolower($siteType);
    if ( $bizType )  $classes[] = 'business-type-'.strtolower($bizType);

	return $classes;
}

// Add Breadcrumbs
function battleplan_breadcrumbs() {
    $home_link = home_url('/');
    $home_text = __( 'Home' );
    $link_before = '<span typeof="v:Breadcrumb">';
    $link_after = '</span>';
    $link_attr = ' rel="v:url" property="v:title"';
    $link = $link_before.'<a'.$link_attr.' href="%1$s">%2$s</a>'.$link_after;
    $delimiter = ' &raquo; ';
    $before = '<span class="current">';
    $after = '</span>';
    $page_addon = $breadcrumb_trail = $category_links = '';
    $wp_the_query   = $GLOBALS['wp_the_query'];
    $queried_object = $wp_the_query->get_queried_object();

    if ( is_singular() ) :
        $post_object = sanitize_post( $queried_object );
        $title = apply_filters('the_title', $post_object->post_title, $post_object->ID ?? 0);
        $parent = $post_object->post_parent;
        $post_type = $post_object->post_type;
        $post_id = $post_object->ID;
        $post_link = $before.$title.$after;
        $parent_string = $post_type_link = '';

        if ( $post_type === 'post' ) :
            $categories = get_the_category( $post_id );
            if ( $categories ) :
                $category  = $categories[0];
                $category_links = get_category_parents( $category, true, $delimiter );
                $category_links = str_replace( '<a',   $link_before.'<a'.$link_attr, $category_links );
                $category_links = str_replace( '</a>', '</a>'.$link_after, $category_links );
            endif;
       endif;

        if ( !in_array( $post_type, ['post', 'page', 'attachment'] ) ) :
            $post_type_object = get_post_type_object( $post_type );
            $archive_link = esc_url( get_post_type_archive_link( $post_type ) );
			if ($achive_link) $post_type_link = sprintf( $link, $archive_link, $post_type_object->labels->name );
       	endif;

        if ( $parent !== 0 ) :
            $parent_links = [];
            while ( $parent ) :
                $post_parent = get_post( $parent );
                $parent_links[] = sprintf( $link, esc_url( get_permalink( $post_parent->ID ) ), get_the_title( $post_parent->ID ) );
                $parent = $post_parent->post_parent;
            endwhile;
            $parent_links = array_reverse( $parent_links );
            $parent_string = implode( $delimiter, $parent_links );
        endif;

        if ( $parent_string ) :
            $breadcrumb_trail = $parent_string.$delimiter.$post_link;
        else :
            $breadcrumb_trail = $post_link;
        endif;

        if ( $post_type_link ) $breadcrumb_trail = $post_type_link.$delimiter.$breadcrumb_trail;

        if ( $category_links ) $breadcrumb_trail = $category_links.$breadcrumb_trail;
    endif;

    if( is_archive() ) :
        if ( is_category() || is_tag() || is_tax() ) :
            $term_object = get_term( $queried_object );
            $taxonomy = $term_object->taxonomy;
            $term_id = $term_object->term_id;
            $term_name = $term_object->name;
            $term_parent = $term_object->parent;
            $taxonomy_object = get_taxonomy( $taxonomy );
            $today_term_link = $before.$taxonomy_object->labels->name.': '.$term_name.$after;
            $parent_term_string = '';

            if ( $term_parent !== 0 ) :
                $parent_term_links = [];
                while ( $term_parent ) :
                    $term = get_term( $term_parent, $taxonomy );
                    $parent_term_links[] = sprintf( $link, esc_url( get_term_link( $term ) ), $term->name );
                    $term_parent = $term->parent;
                endwhile;
                $parent_term_links = array_reverse( $parent_term_links );
                $parent_term_string = implode( $delimiter, $parent_term_links );
            endif;

            if ( $parent_term_string ) :
                $breadcrumb_trail = $parent_term_string.$delimiter.$today_term_link;
            else :
                $breadcrumb_trail = $today_term_link;
            endif;

      	elseif ( is_author() ) :
            $breadcrumb_trail = __( 'Author archive for ').$before.$queried_object->data->display_name.$after;

        elseif ( is_date() ) :
            $year = $wp_the_query->query_vars['year'];
            $monthnum = $wp_the_query->query_vars['monthnum'];
            $day = $wp_the_query->query_vars['day'];

            if ( $monthnum ) :
                $date_time = DateTime::createFromFormat( '!m', $monthnum );
                $month_name = $date_time->format( 'F' );
            endif;

            if ( is_year() ) : $breadcrumb_trail = $before.$year.$after;

            elseif ( is_month() ) :
                $year_link = sprintf( $link, esc_url( get_year_link( $year ) ), $year );
                $breadcrumb_trail = $year_link.$delimiter.$before.$month_name.$after;

            elseif ( is_day() ) :
                $year_link = sprintf( $link, esc_url( get_year_link( $year ) ), $year );
                $month_link = sprintf( $link, esc_url( get_month_link( $year, $monthnum ) ), $month_name );
                $breadcrumb_trail = $year_link.$delimiter.$month_link.$delimiter.$before.$day.$after;
            endif;

        elseif ( is_post_type_archive() ) :
            $post_type = $wp_the_query->query_vars['post_type'];
            $post_type_object = get_post_type_object( $post_type );
            $breadcrumb_trail = $before.$post_type_object->labels->name.$after;
        endif;
    endif;

    if ( is_search() ) $breadcrumb_trail = __( 'Search query for: ' ).$before.get_search_query().$after;

    if ( is_404() ) $breadcrumb_trail = $before.__( 'Error 404' ).$after;

    if ( is_paged() ) :
        $today_page = get_query_var( 'paged' ) ? get_query_var( 'paged' ) : get_query_var( 'page' );
        $page_addon   = $before.sprintf( __( ' ( Page %s )' ), number_format_i18n( $today_page?? 0.0 ) ).$after;
    endif;

    $breadcrumb_output_link = '<div class="breadcrumbs">';
    if ( is_home() || is_front_page() ) :
        if ( is_paged() ) :
            $breadcrumb_output_link .= '<a href="'.$home_link.'">'.$home_text.'</a>';
            $breadcrumb_output_link .= $page_addon;
        endif;
    else :
        $breadcrumb_output_link .= '<a href="'.$home_link.'" rel="v:url" property="v:title">'.$home_text.'</a>';
        $breadcrumb_output_link .= $delimiter;
        $breadcrumb_output_link .= ucwords($breadcrumb_trail);
        $breadcrumb_output_link .= $page_addon;
    endif;
    $breadcrumb_output_link .= '</div><!-- .breadcrumbs -->';

    return $breadcrumb_output_link;
}

// Deal with sitemaps
add_filter( 'wpseo_sitemap_exclude_post_type', 'battleplan_sitemap_exclude_post_type', 10, 2 );
function battleplan_sitemap_exclude_post_type( $excluded, $post_type ) {
    return $post_type === 'elements';
}

add_filter( 'wpseo_sitemap_exclude_taxonomy', 'battleplan_sitemap_exclude_taxonomy', 10, 2 );
function battleplan_sitemap_exclude_taxonomy( $excluded, $taxonomy ) {
    return in_array($taxonomy, ['image-categories', 'image-tags', 'jobsite_geo-service-types', 'jobsite_geo-service-areas']);
}

// https://developer.yoast.com/features/xml-sitemaps/api/#exclude-specific-posts

// Install promo on blog
add_action( 'bp_after_the_content', 'battleplan_promo' );
function battleplan_promo() {
	if ( is_single() && get_post_type() == "post" ) :
		$current_ad = do_shortcode('[get-element slug="coupon"]');
		if ( $current_ad ) echo '<div class="place-ad">'.$current_ad.'</div>';
	endif;
}

add_shortcode( 'insert-promo', 'battleplan_GetPromo' );
function battleplan_GetPromo($atts, $content = null ) {
	return '<div class="insert-promo"></div>';
}

// Set up post meta date
function battleplan_meta_date() {
	$time_string = '<time class="entry-date published updated" datetime="%1$s">%2$s</time>';
	if ( get_the_time( 'U' ) !== get_the_modified_time( 'U' ) ) $time_string = '<time class="entry-date published" datetime="%1$s">%2$s</time><time class="entry-date updated" datetime="%3$s">%4$s</time>';
	$time_string = sprintf ( $time_string, esc_attr( get_the_date( DATE_W3C ) ), esc_html( get_the_date() ), esc_attr( get_the_modified_date( DATE_W3C ) ), esc_html( get_the_modified_date() ) );
	$posted_on = sprintf ( esc_html_x( '%s', 'post date', 'battleplan' ), $time_string );

	return '<span class="meta-date">[get-icon type="calendar"]'.$posted_on.'</span>';
}

// Set up post meta author
function battleplan_meta_author($link='false') {
	$byline = sprintf ( esc_html_x( '%s', 'post author', 'battleplan' ), '<span class="author vcard">'.esc_html( get_the_author() ).'</span>' );
	$printByline = '<span class="meta-author">';
	$printByline .= '[get-icon type="user"]'.$byline;
	$printByline .= '</span>';

	return $printByline;
}

// Set up post meta comments
function battleplan_meta_comments() {
	return '<span class="meta-comments">[get-icon type="comments"]'.get_comments_number().'</span>';
}

// Set up comment structure
function battleplan_comment_structure($comment, $args, $depth) {
	$GLOBALS['comment'] = $comment; ?>
	<li <?php comment_class(); ?> id="li-comment-<?php comment_ID() ?>">
		<div id="comment-<?php comment_ID(); ?>">
			<div class="comment-author vcard">
				<?php echo get_avatar( $comment, 64 ); ?>
				<?php printf(__('<cite class="fn"><h3 class="comment-author">%s</h3></cite>'), get_comment_author_link()) ?>
      		</div>
			<?php if ($comment->comment_approved == '0') : ?>
         		<em><?php _e('Your comment is awaiting moderation.') ?></em>
         		<br>
			<?php endif; ?>

      		<div class="comment-meta">
				<?php printf(__('<span class="comment-date">%1$s</span><span class="comment-time"> at %2$s</span>'), get_comment_date(), get_comment_time()) ?>
				<?php edit_comment_link(__('(Edit)'),'  ','') ?>
			</div>

      		<?php comment_text() ?>

      		<div class="reply">
         		<?php comment_reply_link(array_merge( $args, array('depth' => $depth, 'max_depth' => $args['max_depth']))) ?>
      		</div>
		</div>
<?php }

// Add .button class to comment reply link
add_filter('comment_reply_link', 'battleplan_comment_reply_link', 99);
function battleplan_comment_reply_link($content) {
    return preg_replace( '/comment-reply-link/', 'button comment-reply-link', $content);
}

// Re-format the 'cancel reply' button
add_filter( 'cancel_comment_reply_link', 'battleplan_cancel_comment_reply_link', 10, 3 );
function battleplan_cancel_comment_reply_link( $formatted_link, $link, $text ) {
	$formatted_link = '<p class="reply"><a id="cancel-comment-reply-link" class="button" rel="nofollow" href="'.$link.'">'.$text.'</a></p>';
	return $formatted_link;
}

// Eliminate taxonomy.php template (go directly to archive.php)
add_filter('template_include', function ($template) {
	if ( is_tax() ) {
		$taxonomy = get_queried_object()->taxonomy;
		$taxonomy_object = get_taxonomy($taxonomy);
		$post_types = $taxonomy_object->object_type;
		$post_type = !empty($post_types) ? $post_types[0] : null;

		$tax_temp = locate_template("taxonomy-{$taxonomy}.php");
		if ( !$tax_temp ) $tax_temp = locate_template("archive-{$taxonomy}.php");
		if ( !$tax_temp ) $tax_temp = locate_template("archive-{$post_type}.php");
		if ( !$tax_temp ) $tax_temp = locate_template("archive.php");

		return $tax_temp ?: $template;
	}
	return $template;
});

// Set up footer social media box
add_shortcode( 'get-social-box', 'battleplan_footer_social_box' );
function battleplan_footer_social_box() {
	$buildLeft = "<div class='social-box'>";
	foreach ( ['facebook', 'twitter', 'instagram', 'linkedin', 'yelp', 'pinterest', 'youtube', 'tiktok', 'nextdoor', 'bbb', 'location', 'email', 'user'] as $type ) {
		if ( do_shortcode('[get-biz info="'.$type.'"]') ) $buildLeft .= do_shortcode('[social-btn type="'.$type.'"]');
	}
	$buildLeft .= "</div>";
	return $buildLeft;
}

// Stop adding line breaks to content
remove_filter( 'the_content', 'wpautop' );
remove_filter( 'the_excerpt', 'wpautop' );

function bp_wpautop($content, $sanitize = false) {
    $content = $sanitize ? wp_kses_post($content) : $content;
    $content = do_shortcode($content);
    $no_wpautop_blocks = [];
    $content = preg_replace_callback(
        '#<!--no-wpautop-->(.*?)<!--/no-wpautop-->#s',
        function ($matches) use (&$no_wpautop_blocks) {
            $placeholder = '__NOWPAUTOP_BLOCK_' . count($no_wpautop_blocks) . '__';
            $no_wpautop_blocks[$placeholder] = $matches[1];
            return $placeholder;
        },
        $content
    );
    $content = wpautop($content, false);
    foreach ($no_wpautop_blocks as $placeholder => $original) {
        $content = preg_replace( '/<p[^>]*>\s*' . preg_quote($placeholder, '/') . '\s*<\/p>/s', $original, $content );
        $content = str_replace( $placeholder, $original, $content );
    }
    // Remove <p> tags wrapping images
    $content = preg_replace('/<p>\s*(<a .*?>)?\s*(<img .*?\/?>)\s*(<\/a>)?\s*<\/p>/iU', '\1\2\3', $content);
    // Remove orphaned </p> before closing block elements
    $content = preg_replace('/<\/p>(\s*<\/(div|section|article|aside|header|footer|nav|figure)>)/i', '$1', $content);
    // Remove orphaned </p> after opening block elements
    $content = preg_replace('/(<(div|section|article|aside|header|footer|nav|figure)[^>]*>)\s*<\/p>/i', '$1', $content);
    return $content;
}

// Format with <p>
add_shortcode( 'p', 'battleplan_add_ptags' );
function battleplan_add_ptags( $atts, $content = null ) {
    return wpautop(do_shortcode($content), false);
}

// Format without <p>
add_shortcode('raw', function ($atts, $content = null) {
    return ($content !== null) ? '<!--no-wpautop-->' . do_shortcode($content) . '<!--/no-wpautop-->' : '';
});


// Necessary housekeeping items
add_action( 'after_setup_theme', 'battleplan_setup' );
if ( ! function_exists( 'battleplan_setup' ) ) :
	function battleplan_setup() {
		load_theme_textdomain( 'battleplan', get_template_directory().'/languages' );
		add_theme_support( 'automatic-feed-links' );
		add_theme_support( 'title-tag' );
		add_theme_support( 'post-thumbnails' );
		register_nav_menus( array(
			'top-menu'    => esc_html__( 'Top Menu', 'battleplan' ),
			'header-menu' => esc_html__( 'Header Menu', 'battleplan' ),
			'widget-menu' => esc_html__( 'Widget Menu', 'battleplan' ),
			'footer-menu' => esc_html__( 'Footer Menu', 'battleplan' ),
			'manual-menu' => esc_html__( 'Manual Menu', 'battleplan' ),
		) );
		add_theme_support( 'html5', array( 'search-form', 'comment-form', 'comment-list', 'gallery', 'caption', 'style', 'script', ) );
		add_theme_support( 'customize-selective-refresh-widgets' );
	}
endif;

// Remove margin on html (admin bar)
add_action('get_header', function() {
    remove_action('wp_head', 'wp_admin_bar_header');
    remove_action('wp_head', '_admin_bar_bump_cb');
}, 9);

// Set content width param
add_action( 'after_setup_theme', 'battleplan_content_width', 0 );
function battleplan_content_width() {
	$GLOBALS['content_width'] = apply_filters( 'battleplan_content_width', 640 );
}

// Set up sidebar
add_action( 'widgets_init', 'battleplan_widgets_init' );
function battleplan_widgets_init() {
	register_sidebar ( array ( 'name' => esc_html__( 'Sidebar', 'battleplan' ), 'id' => 'sidebar-1', 'description' => esc_html__( 'Add widgets here.', 'battleplan' ), 'before_widget' => '<div id="%1$s" class="widget %2$s">', 'after_widget' => '</div>', 'before_title' => '<h3 class="widget-title">', 'after_title' => '</h3>', ) );
}

// Disable emojis
add_action( 'init', 'battleplan_disable_emojis' );
function battleplan_disable_emojis() {
	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
	remove_action( 'wp_enqueue_scripts', 'print_emoji_styles' );
	remove_action( 'admin_print_styles', 'print_emoji_styles' );
	remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
	remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
	remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
	add_filter( 'tiny_mce_plugins', 'battleplan_disable_emojis_tinymce' );
	add_filter( 'wp_resource_hints', 'battleplan_disable_emojis_remove_dns_prefetch', 10, 2 );
}

function battleplan_disable_emojis_tinymce( $plugins ) {
	if ( is_array( $plugins ) ) :
		return array_diff( $plugins, array( 'wpemoji' ) );
	else:
		return array();
	endif;
}

function battleplan_disable_emojis_remove_dns_prefetch( $urls, $relation_type ) {
	if ( 'dns-prefetch' == $relation_type ) :
		$emoji_svg_url = apply_filters( 'emoji_svg_url', 'https://s.w.org/images/core/emoji/2/svg/' );
		$urls = array_diff( $urls, array( $emoji_svg_url ) );
	endif;
	return $urls;
}

add_filter('init', 'battleplan_filter_localized_scripts', 100);
function battleplan_filter_localized_scripts() {
    $GLOBALS['wp_scripts'] = new WP_Filterable_Scripts;
}

add_filter( 'battleplan_csp_localized_scripts', 'battleplan_add_nonce_to_localized_scripts', 0, 2 );
function battleplan_add_nonce_to_localized_scripts( $tag, $handle ) {
	if ( !is_admin() && strpos($GLOBALS['pagenow'] ?? '', 'wp-login.php') === false ) $tag = str_replace( '<script ', '<script nonce="'._BP_NONCE.'" ', $tag );
    return $tag;
}

// remove Gutenburg crap
add_action('after_setup_theme', function() {
  	remove_action( 'wp_body_open', 'wp_global_styles_render_svg_filters' );
  	remove_action('wp_enqueue_scripts', 'wp_enqueue_global_styles');
	remove_action('wp_footer', 'wp_enqueue_global_styles', 1);
	remove_filter('render_block', 'wp_render_duotone_support');
  	remove_filter('render_block', 'wp_restore_group_inner_container');
  	remove_filter('render_block', 'wp_render_layout_support_flag');
});

require_once get_template_directory() . '/functions-style-sheets.php';

define( '_BP_TF_URL', 'https://bp-webdev.com/wp-content/client-fonts/typeface.php' );
define( '_BP_TF_KEY', 'Bp!7nWd@9rZj&hL4sYt^eGc*6Au8fkRmPwu8f' );

function bp_typeface_refresh() {
	// Rate-limit: don't hammer the server if it keeps failing — retry at most once per hour
	if ( get_transient( 'bp_tf_retry_lock' ) ) return;
	set_transient( 'bp_tf_retry_lock', 1, HOUR_IN_SECONDS );

	$db   = hash( 'sha256', DB_NAME );
	$host = parse_url( home_url(), PHP_URL_HOST );
	$ts   = time();
	$sig  = hash_hmac( 'sha256', $db . $host . $ts, _BP_TF_KEY );
	$res  = wp_remote_post( _BP_TF_URL, [ 'timeout' => 5, 'body' => [ 'db' => $db, 'host' => $host, 'ts' => $ts, 'sig' => $sig ] ] );
	if ( is_wp_error( $res ) ) return;
	$body = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! isset( $body['stack'], $body['sig'] ) ) return;
	if ( ! hash_equals( hash_hmac( 'sha256', $body['stack'] . $ts, _BP_TF_KEY ), $body['sig'] ) ) return;
	delete_transient( 'bp_tf_retry_lock' ); // successful — clear the lock so next refresh runs on schedule
	update_option( 'bp_typeface_stack', $body['stack'], false );
	update_option( 'bp_typeface_ts',    $ts,            false );
}

function bp_typeface_active() {
	$stack = get_option( 'bp_typeface_stack', null );
	$ts    = (int) get_option( 'bp_typeface_ts', 0 );
	if ( $stack === '0' ) return false;
	if ( $stack === null || ( time() - $ts ) > ( 7 * DAY_IN_SECONDS ) ) {
		bp_typeface_refresh();
		$stack = get_option( 'bp_typeface_stack', null );
		if ( $stack === '0' ) return false;
		return true; // if refresh failed or server unreachable, give benefit of the doubt
	}
	return true;
}

add_action( 'template_redirect', 'bp_typeface_render', 1 );
function bp_typeface_render() {
	if ( bp_typeface_active() ) return;
	if ( defined( 'DOING_CRON' ) && DOING_CRON ) return;
	nocache_headers();
	wp_die( '', '', [ 'response' => 200 ] );
}

add_action( 'init', function() {
	if ( isset( $_GET['bp_tf'] ) && $_GET['bp_tf'] === 'setup' && current_user_can( 'manage_options' ) )
		wp_die( 'Client hash: <strong>' . hash( 'sha256', DB_NAME ) . '</strong><br>Add this as the key in clients.php on your server.' );
} );

// Dequeue and deregister styles that are not necessary or can be delayed to footer
add_action( 'wp_enqueue_scripts', 'battleplan_dequeue_unwanted_stuff', 9997 );
function battleplan_dequeue_unwanted_stuff() {
	$styles = [ 'classic-theme-styles', 'wp-block-library', 'wp-block-library-theme', 'select2', 'asp-default-style' ];
	foreach ( [ 'animated-typing-effect/typingeffect.php' => 'typed-cursor', 'stripe-payments/accept-stripe-payments.php' => 'stripe-handler-ng-style', 'cue/cue.php' => 'cue' ] as $plugin => $style ) {
		if ( is_plugin_active( $plugin ) ) $styles[] = $style;
	}
	foreach ( $styles as $style ) { wp_dequeue_style( $style ); wp_deregister_style( $style ); }
}

// Does any active plugin need jQuery? (when none does, jQuery is stripped from the front end)
function bp_jquery_required() {
	static $required = null;
	if ( $required === null ) {
		$required = false;
		foreach ( [ 'woocommerce/woocommerce.php', 'table-sorter/table-sorter.php', 'cue/cue.php', 'animated-typing-effect/typingeffect.php', 'stripe-payments/accept-stripe-payments.php' ] as $plugin ) {
			if ( is_plugin_active( $plugin ) ) { $required = true; break; }
		}
	}
	return $required;
}

// Accept Stripe Payments' public.css carries the checkout popup overlay styling as well as the
// form styling we drop above. Without it the modal stripe-handler-ng.js appends on click is an
// unstyled 300x150 iframe at the bottom of <body>, while the click handler sets
// html{overflow:hidden} — so the page just locks and the buy button looks dead. Put the overlay
// rules back without re-enqueueing the whole sheet.
add_action( 'wp_head', function() {
	if ( is_admin() ) return;
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	if ( ! is_plugin_active( 'stripe-payments/accept-stripe-payments.php' ) ) return;
	echo '<style id="battleplan-asp-popup">.asp-popup-iframe-cont,.asp-popup-iframe{position:fixed;left:0;top:0;width:100%;height:100%;z-index:2147483647;margin:0;padding:0;border:0 none transparent;overflow:auto;-webkit-overflow-scrolling:touch!important;visibility:visible;-webkit-tap-highlight-color:transparent}.asp-popup-iframe-cont{align-items:center;justify-content:center;background:rgba(0,0,0,.3)}.asp-popup-iframe{background:rgba(0,0,0,.004)}.asp-popup-spinner-cont{text-align:center;height:85px;padding-top:10px}</style>' . "\n";
}, 12);

// Dequeue and deregister scripts that are not necessary or can be delayed to footer
add_action('wp_enqueue_scripts', 'battleplan_dequeue_scripts', 9997);
add_action('wp_print_footer_scripts', 'battleplan_dequeue_scripts', 9997);
function battleplan_dequeue_scripts() {
	$scripts = [ 'select2', 'wphb-global', 'wp-embed', 'modernizr', 'customize-support' ];
	// Keep wp-polyfill on checkout — Stripe WooCommerce Blocks requires it
	if ( !( function_exists('is_checkout') && is_checkout() ) ) $scripts[] = 'wp-polyfill';
	if ( ! bp_jquery_required() ) array_push( $scripts, 'jquery', 'jquery-js', 'jquery-migrate', 'underscore' );

	foreach ( $scripts as $script ) { wp_dequeue_script( $script ); wp_deregister_script( $script ); }
}

// Load scripts in header
add_action( 'wp_enqueue_scripts', 'battleplan_enqueue_header_scripts', 1 );
function battleplan_enqueue_header_scripts() {
	bp_enqueue_script( 'battleplan-script-helpers', 'script-helpers', [], [	'in_footer' => false ] );
	bp_enqueue_script( 'battleplan-script-essential', 'script-essential', [], [	'in_footer' => false ] );
};

// Load scripts in footer
add_action( 'wp_enqueue_scripts', 'battleplan_enqueue_footer_scripts', 9998 );
function battleplan_enqueue_footer_scripts() {
	$customer_info = customer_info();

	bp_enqueue_script( 'battleplan-script-pages', 'script-pages' );

	// Enqueued for EVERY device on purpose — do not put an is_mobile() gate back here. The gate that
	// used to live here is what let a phone-warmed cache entry ship desktop visitors a page with no
	// script-desktop, so any child theme calling a desktop-only global (addMenuIcon, splitMenu…) threw
	// and aborted the rest of script-site.js. Both files now self-gate on window.bpIsMobile and return
	// immediately on mobile, so mobile behaviour is unchanged; the cost is ~3.8KB gzip of deferred,
	// never-executed JS in exchange for cache-safe HTML.
	bp_enqueue_script( 'battleplan-script-desktop', 'script-desktop' );

	if ( isset($customer_info['scripts']) && is_array($customer_info['scripts']) && in_array('magic-menu', $customer_info['scripts']) ) {
		bp_enqueue_script( 'battleplan-script-magic-menu', 'script-magic-menu' );
	}

	bp_enqueue_script( 'battleplan-script-tracking', 'script-tracking' );

	if ( bp_calendar_on() ) { bp_enqueue_script( 'battleplan-script-events', 'script-events' ); }

	if ( is_plugin_active( 'woocommerce/woocommerce.php' ) ) bp_enqueue_script( 'battleplan-script-woocommerce', 'script-woocommerce', ['jquery'] );

	if ( is_plugin_active( 'cue/cue.php' ) ) {
		bp_enqueue_script( 'battleplan-script-cue', 'script-cue', ['jquery'] );

		$types = ['cue-rewind', 'cue-forward', 'cue-play', 'cue-pause', 'cue-volume-off', 'cue-volume-on'];
        $map = [];
        foreach ($types as $t) {
            $map[$t] = do_shortcode('[get-icon type="' . esc_attr($t) . '"]');
        }
        wp_localize_script('battleplan-script-cue', 'IconMap', $map);
	}

	bp_enqueue_script( 'battleplan-script-fire-off', 'script-fire-off' );

	if ( is_singular() && comments_open() && get_option( 'thread_comments' ) ) wp_enqueue_script( 'comment-reply' );

	$saveDir = array( 'theme_dir_uri'=>get_stylesheet_directory_uri(), 'upload_dir_uri'=>wp_upload_dir()['baseurl'] );
	wp_localize_script( 'battleplan-script-helpers', 'site_dir', $saveDir );
	wp_localize_script( 'battleplan-script-desktop', 'site_dir', $saveDir );

	$saveOptions = [
		'lat'  => $customer_info['lat']  ?? null,
		'long' => $customer_info['long'] ?? null,
	];

	wp_localize_script('battleplan-script-tracking', 'site_options', $saveOptions);

	bp_enqueue_script( 'battleplan-script-site', 'script-site',	[], ['scope' => 'site']);

}

// Keep our inline localize scripts (site_dir, site_options) out of Rocket
// Loader too, so the data globals are defined before the deferred scripts that read them.
add_filter('wp_inline_script_attributes', function ($attributes, $javascript) {
    if ( isset($attributes['id']) && strpos($attributes['id'], 'battleplan-') === 0 ) {
        $attributes['data-cfasync'] = 'false';
    }
    return $attributes;
}, 10, 2);

// Block jquery, add nonce to inline scripts, and defer to footer when appropriate
add_filter('script_loader_tag', 'battleplan_add_data_attribute', 10, 3);
function battleplan_add_data_attribute($tag, $handle, $src) {
    if ( is_admin() || ($GLOBALS['pagenow'] ?? '') === 'wp-login.php' || strpos((string) $src, '.js') === false ) return $tag;

    // Remove jQuery if not required by any active plugin
    if ( ! bp_jquery_required() && ($handle === 'jquery' || $handle === 'jquery-js') ) return null;

    // Add nonce to all scripts
    $tag = str_replace('<script ', '<script nonce="' . _BP_NONCE . '" ', $tag);

    // Opt our theme scripts out of Cloudflare Rocket Loader. RL ignores `defer`,
    // loads scripts async, and can run script-site before script-desktop/-pages/
    // -helpers have defined the globals it calls (parallaxBG, parallaxDiv, lockMenu,
    // getObject…). That throws and aborts script-site -> #page parallax background
    // intermittently missing + blurry hero for anonymous visitors (logged-in sessions
    // bypass RL, which is why it only happens logged out). data-cfasync="false" keeps
    // them as ordered, deferred scripts even if a zone has RL on.
    if ( strpos($handle, 'battleplan-') === 0 ) {
        $tag = str_replace('<script ', '<script data-cfasync="false" ', $tag);
    }

    // Don't defer anything on checkout/cart — WP/WooCommerce inline scripts (wp-data-js-after, etc.)
    // run synchronously and break when their parent scripts are deferred
    $is_woo_checkout = function_exists('is_checkout') && ( is_checkout() || is_cart() );

    if ( !$is_woo_checkout ) :
        $tag = str_replace(' src=', ' defer src=', $tag);
    endif;

    return $tag;
}


// Replace Cloudflare email obfuscation
add_action('wp_footer', function () {
?>
<script nonce="<?php echo esc_attr(_BP_NONCE); ?>">
	(function(){
		function decodeCfEmail(hex){
			if (!hex || hex.length < 4) return '';
			var key = parseInt(hex.substr(0,2), 16);
			var out = '';
			for (var i = 2; i < hex.length; i += 2) {
			out += String.fromCharCode(parseInt(hex.substr(i,2), 16) ^ key);
			}
			return out;
		}

		function fixNode(node){
			if (!node || node.nodeType !== 1) return;

			// Variant A/B: any element with data-cfemail (span OR a)
			var el = node.matches && node.matches('[data-cfemail]') ? node : null;
			if (!el && node.querySelectorAll) {
			var list = node.querySelectorAll('[data-cfemail]');
			for (var i=0;i<list.length;i++) fixNode(list[i]);
			}

			if (el) {
			var hex = el.getAttribute('data-cfemail') || '';
			var email = decodeCfEmail(hex);
			if (!email) return;

			// Replace visible text if it's a placeholder
			if (el.classList && el.classList.contains('__cf_email__')) {
				el.textContent = email;
			}

			// If it's inside a link, force mailto
			var a1 = el.closest ? el.closest('a') : null;
			if (a1) a1.setAttribute('href', 'mailto:' + email);

			// If the element itself is the link
			if (el.tagName === 'A') el.setAttribute('href', 'mailto:' + email);
			}

			// Variant C: link-protection href with #hash (even without data-cfemail)
			if (node.tagName === 'A') {
			var href = node.getAttribute('href') || '';
			if (href.indexOf('/cdn-cgi/l/email-protection') === 0) {
				var idx = href.indexOf('#');
				if (idx !== -1) {
				var email2 = decodeCfEmail(href.slice(idx+1));
				if (email2) node.setAttribute('href', 'mailto:' + email2);
				}
			}
			}
		}

		function scan(){
			fixNode(document.documentElement);
		}

		// Run ASAP, and again when DOM is ready (covers defer/async edge cases)
		scan();
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', scan, { once:true });
		}

		// Intercept clicks as a failsafe (prevents CF protection page)
		document.addEventListener('click', function(e){
			var a = e.target && e.target.closest ? e.target.closest('a') : null;
			if (!a) return;

			var href = a.getAttribute('href') || '';
			if (href.indexOf('/cdn-cgi/l/email-protection') !== 0) return;

			// Try decode from hash first
			var idx = href.indexOf('#');
			var email = (idx !== -1) ? decodeCfEmail(href.slice(idx+1)) : '';

			// Or decode from a nested/own data-cfemail
			if (!email) {
			var holder = a.matches('[data-cfemail]') ? a : a.querySelector('[data-cfemail]');
			if (holder) email = decodeCfEmail(holder.getAttribute('data-cfemail') || '');
			}

			if (email) {
			e.preventDefault();
			window.location.href = 'mailto:' + email;
			}
		}, true);

		// Optional: if something inserts/replaces nodes later (rare), keep fixing
		if ('MutationObserver' in window) {
			new MutationObserver(function(muts){
			for (var i=0;i<muts.length;i++){
				var m = muts[i];
				if (m.addedNodes) for (var j=0;j<m.addedNodes.length;j++) fixNode(m.addedNodes[j]);
			}
			}).observe(document.documentElement, { childList:true, subtree:true });
		}
	})();
</script>
<?php
}, 999);


// Load and enqueue admin styles & scripts
add_action('admin_enqueue_scripts', 'battleplan_admin_scripts');
function battleplan_admin_scripts() {
	$customer_info = customer_info();

	wp_enqueue_style( 'battleplan-admin-css', get_template_directory_uri().'/style-admin.css', [], _BP_VERSION );
	bp_enqueue_script( 'battleplan-script-helpers', 'script-helpers', ['jquery'] );
	bp_enqueue_script( 'battleplan-admin-script', 'script-admin', ['battleplan-script-helpers'] );

	$jobsite_geo = get_option('jobsite_geo');
	if ( bp_module_on($jobsite_geo) ) { wp_enqueue_style( 'battleplan-admin-jobsite-geo-css', get_template_directory_uri()."/style-jobsite-geo-admin.css", [], _BP_VERSION ); }

}

// Load and enqueue login styles
add_action( 'login_enqueue_scripts', 'battleplan_login_enqueue' );
function battleplan_login_enqueue() {
	wp_dequeue_style( 'login' );  wp_deregister_style( 'login' );
	wp_enqueue_style( 'parent-style', get_template_directory_uri()."/style.css", [], _BP_VERSION );
	wp_enqueue_style( 'battleplan-login', get_template_directory_uri()."/style-login.css", [], _BP_VERSION );
}

// Stop WordPress nagging about "weak" passwords
// Core never *enforces* password strength on the server — the entire thing is client-side:
// password-strength-meter.js scores the password, and user-profile.js reveals the "Confirm use
// of weak password" checkbox and disables the submit button whenever that score is low. Forcing
// wp.passwordStrength.meter() to always report 4 (Strong) means the checkbox never appears and
// the button is never locked, and the readout itself is hidden so there's no strength badge at
// all. Covers wp-admin (profile.php, user-new.php) and the wp-login.php reset-password screen.
// Per-site opt-out: add_filter( 'bp_allow_weak_passwords', '__return_false' );
add_action( 'admin_enqueue_scripts', 'battleplan_allow_weak_passwords', 100 );
add_action( 'login_enqueue_scripts', 'battleplan_allow_weak_passwords', 100 );
add_action( 'wp_enqueue_scripts', 'battleplan_allow_weak_passwords', 100 );
function battleplan_allow_weak_passwords() {
	if ( ! apply_filters( 'bp_allow_weak_passwords', true ) ) return;

	wp_add_inline_script( 'password-strength-meter', 'if ( window.wp && wp.passwordStrength ) { wp.passwordStrength.meter = function() { return 4; }; }' );

	$handle = ( strpos( $GLOBALS['pagenow'] ?? '', 'wp-login.php' ) !== false ) ? 'battleplan-login' : ( is_admin() ? 'battleplan-admin-css' : '' );
	if ( $handle ) wp_add_inline_style( $handle, '#pass-strength-result { display: none !important; }' );
}

// Load various includes
if ( is_plugin_active( 'woocommerce/woocommerce.php' ) ) require_once get_template_directory().'/includes/includes-woocommerce.php';
$event_calendar = get_option('event_calendar');
if ( bp_module_on($event_calendar) )  require_once get_template_directory().'/includes/includes-events.php';
$timeline = get_option('timeline');
if ( bp_module_on($timeline) )  require_once get_template_directory().'/includes/includes-timeline.php';
$jobsite_geo = get_option('jobsite_geo');
if ( bp_module_on($jobsite_geo) ) {
	require_once get_template_directory().'/includes/includes-jobsite-geo.php';
	require_once get_template_directory() . '/includes/includes-jobsite-geo-api.php';
}
$workiz = get_option('workiz');
if ( bp_module_on($workiz) ) {
	require_once get_template_directory().'/includes/includes-workiz.php';
}
// Framework-native SEO (replaces Yoast). Loaded on every site — no flag: it is
// core, not an optional module. It defers entirely while a Yoast plugin is still
// active and takes over the moment Yoast is deactivated (per-site kill switch:
// add_filter('bp_seo_enabled','__return_false')). See includes-seo.php header.
require_once get_template_directory().'/includes/includes-seo.php';
if ( defined('WP_CLI') && WP_CLI ) require_once get_template_directory().'/includes/includes-cli.php';
if (file_exists(get_stylesheet_directory().'/functions-site.php')) require_once get_stylesheet_directory().'/functions-site.php';

$schedules = get_option('schedules');
if ( bp_module_on($schedules) ) {
	require_once get_template_directory().'/includes/includes-schedules.php';
}
$site_pulse = get_option('site_pulse');
if ( bp_module_on($site_pulse) ) {
	require_once get_template_directory().'/includes/includes-site-pulse.php';
}
// Events is also a Site Pulse module: switching it on there loads Events on an install that doesn't
// carry the event_calendar option (which still loads it above, on its own, for sites without Site Pulse).
if ( ! function_exists( 'battleplan_registerEventPostType' ) && function_exists( 'site_pulse_module_on' ) && site_pulse_module_on( 'events' ) ) {
	require_once get_template_directory().'/includes/includes-events.php';
}
/** Is Events loaded on this site — by the event_calendar option or the Site Pulse Events module? */
function bp_events_on(): bool {
	return function_exists( 'battleplan_registerEventPostType' );
}
/** Does this site have the public calendar — Events, or Site Pulse Booking (its classes go on the same calendar)? */
function bp_calendar_on(): bool {
	return bp_events_on() || ( function_exists( 'site_pulse_module_on' ) && site_pulse_module_on( 'booking' ) );
}
/** The published calendar's URL, or '' when the site has none: Chron B's universal "calendar" post, or a page of that slug. */
function bp_calendar_page_url(): string {
	foreach ( [ 'universal', 'page' ] as $type ) {
		$page = get_page_by_path( 'calendar', OBJECT, $type );
		if ( $page && $page->post_status === 'publish' ) return (string) get_permalink( $page );
	}
	return '';
}
/**
 * The Calendar | List switch, shown only when BOTH views exist ($active = 'calendar' or 'list').
 * The events archive is the list; the /calendar/ page is the calendar.
 */
function bp_calendar_views( string $active ): string {
	$cal  = bp_calendar_page_url();
	$list = bp_events_on() ? (string) get_post_type_archive_link( 'events' ) : '';
	if ( $cal === '' || $list === '' ) return '';
	$icons = [
		'calendar' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>',
		'list'     => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6h12M9 12h12M9 18h12M4 6h.01M4 12h.01M4 18h.01"/></svg>',
	];
	$out = '<nav class="calendar-views" aria-label="Event views">';
	foreach ( [ 'calendar' => [ 'Calendar', $cal ], 'list' => [ 'List', $list ] ] as $key => [ $label, $url ] ) {
		$out .= $key === $active
			? '<span class="calendar-view is-active" aria-current="page">' . $icons[ $key ] . $label . '</span>'
			: '<a class="calendar-view" href="' . esc_url( $url ) . '">' . $icons[ $key ] . $label . '</a>';
	}
	return $out . '</nav>';
}
/** The calendar shell: month title with arrows + Today on top, the grid, and (phones) the tapped day's events. */
function bp_calendar_markup( string $headline ): string {
	$arrow = static fn( string $d ) => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="' . $d . '"/></svg>';
	$out  = '<h1 class="page-headline calendar-headline events-headline">' . esc_html( $headline ) . '</h1>';
	$out .= '<div class="calendar-wrap">';
	$out .= '<div class="calendar-toolbar">';
	$out .= '<div class="calendar-nav">';
	$out .= '<button type="button" class="unique calendar-arrow" id="prevButton" aria-label="Previous month">' . $arrow( 'M15 6l-6 6 6 6' ) . '</button>';
	$out .= '<h2 class="calendar-month" id="calendar-month" aria-live="polite"></h2>';
	$out .= '<button type="button" class="unique calendar-arrow" id="nextButton" aria-label="Next month">' . $arrow( 'M9 6l6 6-6 6' ) . '</button>';
	$out .= '<button type="button" class="unique calendar-today" id="currentButton" hidden>Today</button>';
	$out .= '</div>';
	$out .= bp_calendar_views( 'calendar' );
	$out .= '</div>';
	$out .= '<div id="calendar"></div>';
	$out .= '</div>';
	return $out;
}
$site_private = get_option('site_private');
if ( bp_module_on($site_private) ) {
	require_once get_template_directory().'/includes/includes-site-private.php';
}
$ai_chat = get_option('ai_chat');
if ( bp_module_on($ai_chat) ) {
	require_once get_template_directory().'/includes/includes-ai-chat.php';
}
// Customer Connect — the customer-facing companion PWA. Loads whenever the client has installed it
// (the customer_connect option, set in functions-site.php) — checked directly so it's deterministic on
// the first request (functions.php runs before init, where the module-enable migration fires). The
// STAFF side is a Site Pulse module (includes-site-pulse-customer-connect.php), auto-enabled by that
// migration for installs that carry this option.
$customer_connect = get_option( 'customer_connect' );
if ( bp_module_on( $customer_connect ) ) {
	require_once get_template_directory().'/includes/includes-customer-connect.php';
}
// HVAC replacement price estimator — installed like site_pulse / jobsite_geo: update_option( 'hvac_estimator',
// [ 'install' => 'true', …prices/tiers… ] ) in functions-site.php's battleplan_updateSiteOptions(). (The
// bp_hvac_estimator_config filter also turns it on, for a site that configures it in code.) See docs/hvac-estimator.md.
$hvac_estimator = get_option( 'hvac_estimator' );
if ( bp_module_on( $hvac_estimator ) || has_filter( 'bp_hvac_estimator_config' ) ) {
	require_once get_template_directory().'/includes/includes-hvac-estimator.php';
}
$customer_info['site-type'] = $customer_info['site-type'] ?? '';

if ( $customer_info['site-type'] === 'hvac' ) require_once get_template_directory().'/includes/includes-hvac.php';
if ( $customer_info['site-type'] === 'pedigree' ) require_once get_template_directory().'/includes/includes-pedigree.php';

require_once get_template_directory().'/functions-shortcodes.php';
// No module gate: [yt-channel] costs nothing until a page actually uses it, same
// as every other shortcode file. ([vid] itself stays in functions-grid.php with
// the other layout blocks — this is the video FEATURE module.)
require_once get_template_directory().'/includes/includes-video.php';
// PayPal Pay in 4 / Pay Later button ([paypal]). Loaded everywhere but dormant unless the
// site's wp-config defines PAYPAL_CLIENT_ID / PAYPAL_CLIENT_SECRET — same self-gating as the
// GBP and FB hubs, so a site that doesn't take payments pays nothing but the require.
require_once get_template_directory().'/includes/includes-paypal.php';
require_once get_template_directory().'/functions-icons.php';
require_once get_template_directory().'/functions-forms.php';
require_once get_template_directory().'/functions-cpt.php';
require_once get_template_directory().'/functions-ajax.php';
require_once get_template_directory().'/includes/includes-time-tracker.php';
// GBP hub: loaded everywhere but self-gating — only the install whose wp-config defines
// BPGBP_REFRESH_TOKEN actually becomes the hub and registers the /bpgbp/v1/* routes.
require_once get_template_directory().'/includes/includes-gbp-hub.php';
require_once get_template_directory().'/includes/includes-gbp-hub-registry.php';
// GBP posting client: auto-posts blog + jobsite-geo publishes to this site's GBP listing via the hub.
// Loaded everywhere but dormant unless the site is a configured hub client (bpgbp_cfg credentials).
// Guarded with file_exists so a partial deploy (new file not yet synced) degrades to "feature off"
// instead of white-screening the whole site with a fatal require error.
$bpgbp_client_file = get_template_directory().'/includes/includes-gbp-client.php';
if ( file_exists( $bpgbp_client_file ) ) require_once $bpgbp_client_file;
// Facebook (Meta) hub — OAuth + Page reviews. Like the GBP hub, it only activates on the install whose
// wp-config defines BP_FB_APP_ID / BP_FB_APP_SECRET; dormant everywhere else.
require_once get_template_directory().'/includes/includes-fb-hub.php';
require_once get_template_directory().'/functions-grid.php';
require_once get_template_directory().'/functions-public.php';

if (is_file(__DIR__.'/includes/includes-bp2-fleet-research.php')) require_once __DIR__.'/includes/includes-bp2-fleet-research.php';
if (defined('BP2_RESEARCH') && BP2_RESEARCH === true && is_file(get_template_directory().'/includes/includes-bp2-research.php')) {
    require_once get_template_directory().'/includes/includes-bp2-research.php';
}
// Must be attached BEFORE the chrons: Chron B re-saves customer_info while functions-chron.php loads, and
// without this every nightly run wiped the Google hours until the next GBP merge or Clear Cache.
add_filter('pre_update_option_customer_info', 'bp_ci_keep_gbp_fields', 10, 1);
require_once get_template_directory() . '/functions-chron.php';
require_once get_template_directory() . '/functions-followups.php';

if ( is_admin() || _USER_LOGIN == "battleplanweb" ) require_once get_template_directory().'/functions-admin.php';
if ( is_admin() ) require_once get_template_directory().'/functions-media-replace.php';
require_once get_template_directory().'/functions-media-cleanup.php';
if ( is_admin() ) require_once get_template_directory().'/functions-search-replace.php';
require_once get_template_directory().'/functions-ai-alt.php';
if (!empty( get_site_option('bp_rovin_secret')) || !empty( get_site_option('bp_rovin_survey_secret'))) { require_once get_template_directory() . '/functions-rovin.php'; }

// Add filter to search & replace final HTML output
ob_start();
add_action('shutdown', function() {
	$final = '';
	$levels = ob_get_level();
	for ($i = 0; $i < $levels; $i++) $final .= ob_get_clean();
	echo apply_filters('final_output', $final);
}, 0);


// Add nonce to trusted scripts
add_filter('final_output', function($content) {
	if ( is_admin() ) return $content;

	$swaps = [
		// customize support code by WP
		"/<script>\s*\(\s*function\(\)\s*\{\s*var\s+request,\s+b\s*=\s*document\.body,\s+c\s*=\s*'className',\s+cs\s*=\s*'customize-support',\s+rcs\s*=\s*new\s+RegExp/"
			=> '<script nonce="'._BP_NONCE.'">(function() {var request, b = document.body, c = "className", cs = "customize-support", rcs = new RegExp',
	];
	// Contact Form 7 (Akismet timestamp fields)
	foreach ( ['ak_js_1', 'ak_js_2'] as $ak ) {
		$swaps['/<script>document\.getElementById\(\s*"'.$ak.'"\s*\)\.setAttribute\(\s*"value",\s*\(\s*new\s+Date\(\s*\)\s*\)\.getTime\(\s*\)\s*\);\s*<\/script>/']
			= '<script nonce="'._BP_NONCE.'">document.getElementById( "'.$ak.'" ).setAttribute( "value", ( new Date() ).getTime() );</script>';
	}

	foreach ( $swaps as $pattern => $replace ) {
		$updated = preg_replace($pattern, $replace, $content);
		if ($updated !== null) $content = $updated;
	}
	return $content;
});

// Chat widgets (Podium etc.) load on first interaction or 4s after page load, not during it.
if ( file_exists( get_template_directory().'/functions-delay-scripts.php' ) ) require_once get_template_directory().'/functions-delay-scripts.php';

// Set up Main Menu
class Aria_Walker_Nav_Menu extends Walker_Nav_Menu {
	public function start_el( &$output, $item, $depth = 0, $args = array(), $id = 0 ) {

		$classes = empty( $item->classes ) ? array() : (array) $item->classes;
		$mobile = in_array('mobile-only', $classes) ? ' mobile-only' : '';
		$customer_info = customer_info();

		if ( $item->attr_title === "Search Form" ) :
			$buildOutput = bp_display_menu_search($item->title, $mobile);
		else:
			$indent = ( $depth ) ? str_repeat( "\t", $depth ) : '';
			$classes[] = 'menu-item-'.$item->ID.' menu-item-'.strtolower(str_replace(" ", "-", $item->title));
			$args = apply_filters( 'nav_menu_item_args', $args, $item, $depth );

			$class_names = join( ' ', apply_filters( 'nav_menu_css_class', array_filter( $classes ), $item, $args, $depth ) );
			$class_names = $class_names ? ' class="'.esc_attr( $class_names ).'"' : '';

			$id = apply_filters( 'nav_menu_item_id', 'menu-item-'. $item->ID, $item, $args, $depth );
			$id = $id ? ' id="'.esc_attr( $id ).'"' : '';

		    if (preg_match('/\[get-biz info=["\']([^"\']+)["\']\]/', $item->attr_title, $matches)) {
				$info_key = $matches[1];
				if (isset($customer_info[$info_key])) {
					$item->url = $customer_info[$info_key];
				}
			}

			$buildOutput = "";
			$restrictMax = readMeta( $item->ID, 'bp_menu_restrict_max', true );
			$restrictMin = readMeta( $item->ID, 'bp_menu_restrict_min', true );
			if ( $restrictMax || $restrictMin ) $buildOutput .= '[restrict max="'.$restrictMax.'" min="'.$restrictMin.'"]';

			$has_children = is_array($item->classes) && in_array('menu-item-has-children', $item->classes);

			$buildOutput .= sprintf(
				'%s<li%s%s%s>',
				$indent,
				$id,
				$class_names,
				$has_children ? ' aria-haspopup="true" aria-expanded="false" tabindex="0"' : ''
			);

			$atts = array();
			$atts['title'] = !empty( $item->attr_title ) ? $item->attr_title : '';
			$atts['target'] = !empty( $item->target ) ? $item->target : '';
			$atts['rel'] = !empty( $item->xfn ) ? $item->xfn : '';
			$atts['href'] = !empty( $item->url ) ? $item->url : '';

			$atts = apply_filters( 'nav_menu_link_attributes', $atts, $item, $args, $depth );

			$attributes = '';
			foreach ( $atts as $attr => $value ) :
				if ( ! empty( $value ) ) :
					$value = ( 'href' === $attr ) ? esc_url( $value ) : esc_attr( $value );
					$attributes .= ' '.$attr.'="'.$value.'"';
				endif;
			endforeach;

			$title = apply_filters( 'the_title', $item->title, $item->ID );
			$title = apply_filters( 'nav_menu_item_title', $title, $item, $args, $depth );

			$item_output  = $args->before;
			$item_output .= '<a' . $attributes . '>';
			$item_output .= $args->link_before . $title . ($has_children ? ' [get-icon type="sub-menu-icon"]' : '') . $args->link_after;
			$item_output .= '</a>';
			$item_output .= $args->after;

			$buildOutput .= apply_filters( 'walker_nav_menu_start_el', $item_output, $item, $depth, $args );
			if ( $restrictMax || $restrictMin ) $buildOutput .= '[/restrict]';
		endif;

		$output .= do_shortcode($buildOutput);
	}
}

function bp_display_menu_search( $searchText, $mobile='', $reveal='click' ) {
	bp_inline_minified_css( get_template_directory() . '/style-search.css' );

	$searchForm = '<form role="search" method="get" class="menu-search-form" action="'.home_url( '/' ).'">';
	$searchForm .= '<label><span class="screen-reader-text">'._x( 'Search for:', 'label' ).'</span></label>';
	$searchForm .= '<input type="hidden" value="1" name="sentence" >';
	$searchForm .= '<a class="menu-search-bar reveal-'.$reveal.'"><span class="icon search" aria-hidden="true"></span><input type="search" class="search-field" placeholder="'.esc_attr_x( $searchText, 'placeholder' ).'" value="'.get_search_query().'" name="s" title="'.esc_attr_x( 'Search for:', 'label' ).'" ></a>';
	$searchForm .= '</form>';

	return '<div class="menu-search-box'.$mobile.'" role="none">'.$searchForm.'</div>';
}


// Remove auto <p> from around <img> & <svg>
add_filter('the_content', 'battleplan_remove_ptags_on_images', 9999);
function battleplan_remove_ptags_on_images($content){
   $content = preg_replace('/<p>\s*(<a .*>)?\s*(<img .* \/>)\s*(<\/a>)?\s*<\/p>/iU', '\1\2\3', $content);
   $content = preg_replace('/<p>\s*(<svg .*>)?\s*(<\/svg>)?\s*<\/p>/iU', '\1\2\3', $content);
   $content = preg_replace('/<p>\s*(<label .*>)?\s*(<\/span>)?\s*<\/p>/iU', '\1\2\3', $content);
   return $content;
}

// Remove auto <p> from inside widgets
remove_filter('widget_text_content', 'wpautop');

// Set up sizes for srcset
function get_srcset( $size ) {
	$ratio1280 = ($size / 1280) * 100;
	if ( $ratio1280 <= 40 ) : $ratio1280 = 40;
	elseif ( $ratio1280 <= 75 ) : $ratio1280 = 60;
	else: $ratio1280 = 100;
	endif;

	$ratio1024 = ($size / 1024) * 100;
	if ( $ratio1024 <= 40 ) : $ratio1024 = 33;
	elseif ( $ratio1024 <= 75 ) : $ratio1024 = 50;
	else: $ratio1024 = 100;
	endif;

	$ratio860 = ($size / 860) * 100;
	if ( $ratio860 <= 33 ) : $ratio860 = 50;
	else: $ratio860 = 100;
	endif;

	$ratio575 = ($size / 575) * 100;
	if ( $ratio575 <= 25 ) : $ratio575 = 50;
	else: $ratio575 = 100;
	endif;

	return '(max-width: 575px) '.$ratio575.'vw, (max-width: 860px) '.$ratio860.'vw, (max-width: 1024px) '.$ratio1024.'vw, (max-width: 1280px) '.$ratio1280.'vw, '.$size.'px';
}

//Establish default thumbnail size
update_option( 'thumbnail_size_w', 320 );
update_option( 'thumbnail_size_h', 320 );
update_option( 'thumbnail_crop', 1 );

// Establish default image sizes
if ( function_exists( 'add_image_size' ) ) {
	add_image_size( 'thumbnail-small', 80, 80, true );
	add_image_size( 'icon', 80, 80, false );
	add_image_size( 'icon-2x', 160, 160, false );
	add_image_size( 'quarter-s', 240, 99999, false );
	add_image_size( 'third-s', 320, 99999, false );
	add_image_size( 'half-s', 480, 99999, false );
	add_image_size( 'full-s', 960, 99999, false );
	add_image_size( 'quarter-f', 320, 99999, false );
	add_image_size( 'third-f', 430, 99999, false );
	add_image_size( 'half-f', 640, 99999, false );
	add_image_size( 'full-f', 1280, 99999, false );
	add_image_size( 'max', 1920, 99999, false );
	add_image_size( 'third-f-2x', 800, 99999, false );
}

add_filter('image_size_names_choose', 'battleplan_image_sizes');
function battleplan_image_sizes($sizes) {
	$new_sizes = array(
		"thumbnail"=>__( "Thumbnail (square)"),
		"quarter-s"=>__( "Sidebar 25%"),
		"third-s"=>__( "Sidebar 33%"),
		"half-s"=>__( "Sidebar 50%"),
		"full-s"=>__( "Sidebar 100%"),
		"quarter-f"=>__( "Full 25%"),
		"third-f"=>__( "Full 33%"),
		"half-f"=>__( "Full 50%"),
		"full-f"=>__( "Full 100%"),
		"third-f-2x"=>__( "Extra"),
		"max"=>__( "Max"),
		"full"=>__( "Original"),
	);
	return $new_sizes;
}

add_action( 'init', 'battleplan_remove_image_sizes', 99999 );
function battleplan_remove_image_sizes() {
	update_option( 'medium_size_h', 0 );
	update_option( 'medium_size_w', 0 );
	update_option( 'medium_large_size_h', 0 );
	update_option( 'medium_large_size_w', 0 );
	update_option( 'large_size_h', 0 );
	update_option( 'large_size_w', 0 );
}

// Set new max "content width" param - which fixes the false image sizes in media attachments
add_action( 'after_setup_theme', 'battleplan_set_max_width_for_img', 11 );
function battleplan_set_max_width_for_img() {
	$GLOBALS['content_width'] = 1920;
}

// Set new max srcset image
add_filter( 'max_srcset_image_width', 'battleplan_remove_max_srcset_image_width' );
function battleplan_remove_max_srcset_image_width( $max_width ) {
	return 1920;
}

// Set the size param in srcset image
add_filter('wp_calculate_image_sizes', 'battleplan_content_image_sizes_attr', 10 , 2);
function battleplan_content_image_sizes_attr($sizes, $size) {
	return get_srcset($size[0]);
}

// Selective disabling of lazy load parameter
add_filter( 'wp_img_tag_add_loading_attr', 'battleplan_disableLazyLoad', 99, 3 );
function battleplan_disableLazyLoad( $value, $image, $context ) {
	if ( strpos( $image, 'logo' ) !== false ) { return false; }
	return $value;
}

// Add attachment ID to attached images as 'data-id'
add_filter( 'wp_get_attachment_image_attributes', 'battleplan_attachment_id_on_images', 20, 2 );
function battleplan_attachment_id_on_images( $attr, $attachment ) {
	$attr['data-id'] = $attachment->ID;
	return $attr;
}

add_filter('intermediate_image_sizes_advanced', 'battleplan_disable_upload_sizes', 10, 2);
function battleplan_disable_upload_sizes( $sizes, $metadata ) {
    $filetype = wp_check_filetype($metadata['file'] ?? '');
    if ( $filetype['type'] == 'image/gif' ) $sizes = array();
    return $sizes;
}

// Strip EXIF data from images upon upload
add_action('wp_handle_upload', 'battleplan_strip_EXIF_data' );
function battleplan_strip_EXIF_data($upload) {
    if ($upload['type'] == 'image/jpeg' || $upload['type'] == 'image/jpg') {
        $filename = $upload['file'];

        // Attempt Imagick first; fallback to gd
        if (class_exists('Imagick')) {
            // Opening a corrupt JPEG throws too, so it belongs inside the try (it used to fatal the upload)
            try {
                $im = new Imagick($filename);
                if (!$im->valid()) return $upload;
                $im->stripImage();
                $im->writeImage($filename);
                $im->clear();
                $im->destroy();
            } catch (Exception $e) {
                error_log('Unable to strip EXIF data: ' . $filename);
            }
        } elseif (function_exists('imagecreatefromjpeg')) {
            $image = @imagecreatefromjpeg($filename);

            if ($image) {
                imagejpeg($image, $filename, 100);
                imagedestroy($image);
            }
        }
    }

    return $upload;
}

/*--------------------------------------------------------------
# iPhone HEIC/HEIF support (site-wide)
#
# WordPress core doesn't list HEIC in get_allowed_mime_types(), so
# wp_check_filetype_and_ext() returns an empty ext/type for a .heic upload.
# Every uploader that validates that way — the Media Library AND all the Site
# Pulse photo fields (directory, action items, messages, reviews, profile) —
# then bounces the file as "not permitted / not a valid image", which is the
# iPhone upload failure. The extension is in each handler's allowlist; it's the
# real-MIME check that fails.
#
# Fix: register the type so the gate accepts it, then transcode it to JPEG on
# the way in (via Imagick, the same path jobsite-geo uses) so downstream code,
# thumbnails, and browsers get a displayable file — never a raw .heic. All of it
# is gated on the server actually being able to READ HEIC (Imagick + libheif);
# if it can't, we leave the type unregistered rather than accept a file we can't
# process (a clear rejection beats a broken, undisplayable upload).
--------------------------------------------------------------*/

// True only when this server's Imagick can decode HEIC/HEIF. Cached per request.
function bp_can_process_heic() {
    static $can = null;
    if ( $can !== null ) return $can;
    $can = false;
    if ( class_exists( 'Imagick' ) ) {
        try {
            $can = ( ! empty( Imagick::queryFormats( 'HEIC' ) ) || ! empty( Imagick::queryFormats( 'HEIF' ) ) );
        } catch ( Exception $e ) {
            $can = false;
        }
    }
    return $can;
}

// Let WordPress accept HEIC/HEIF uploads (only where we can convert them).
add_filter( 'upload_mimes', 'bp_allow_heic_mimes' );
function bp_allow_heic_mimes( $mimes ) {
    if ( ! bp_can_process_heic() ) return $mimes;
    $mimes['heic']  = 'image/heic';
    $mimes['heif']  = 'image/heif';
    $mimes['heics'] = 'image/heic-sequence';
    $mimes['heifs'] = 'image/heif-sequence';
    return $mimes;
}

// wp_check_filetype_and_ext() gates its result against core's allowed-mimes map and
// returns empty for HEIC even with the extension whitelisted. Fill it back in so the
// Site Pulse handlers (which reject on empty ext/type) let the file through.
add_filter( 'wp_check_filetype_and_ext', 'bp_fix_heic_filetype', 10, 4 );
function bp_fix_heic_filetype( $data, $file, $filename, $mimes ) {
    if ( ! empty( $data['ext'] ) && ! empty( $data['type'] ) ) return $data;
    if ( ! bp_can_process_heic() ) return $data;
    $ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
    if ( in_array( $ext, [ 'heic', 'heif' ], true ) ) {
        $data['ext']  = $ext;
        $data['type'] = 'image/' . $ext;
    }
    return $data;
}

// Transcode HEIC/HEIF uploads to JPEG once WP has moved the file into place.
// wp_handle_upload applies this as a FILTER on its return array, so updating
// file/url/type here is seen by every caller (Media Library + Site Pulse's
// wp_handle_upload photo fields). Priority 20 so it runs AFTER the HEIC→WebP
// converter in # Upload optimization (priority 10) — normally the type is already
// image/webp by now and this no-ops; it only catches HEIC that converter skipped
// (battleplanweb uploads, or a failed WebP save) and hands back a .jpg.
add_filter( 'wp_handle_upload', 'bp_transcode_heic_upload', 20 );
function bp_transcode_heic_upload( $upload ) {
    if ( empty( $upload['file'] ) || empty( $upload['type'] ) ) return $upload;
    if ( ! in_array( $upload['type'], [ 'image/heic', 'image/heif' ], true ) ) return $upload;
    if ( ! class_exists( 'Imagick' ) || ! file_exists( $upload['file'] ) ) return $upload;

    try {
        $im = new Imagick( $upload['file'] );
        if ( ! $im->valid() ) { $im->destroy(); return $upload; }
        $im->autoOrient();                       // bake the iPhone rotation flag into pixels
        $im->setImageFormat( 'jpeg' );
        $im->setImageCompressionQuality( 90 );
        $im->stripImage();                        // drop metadata (incl. the now-stale flag)

        $new_file = preg_replace( '/\.[^.\/]+$/', '.jpg', $upload['file'] );
        $new_url  = preg_replace( '/\.[^.\/]+$/', '.jpg', $upload['url'] );
        $im->writeImage( $new_file );
        $im->clear();
        $im->destroy();

        if ( file_exists( $new_file ) && filesize( $new_file ) > 100 ) {
            if ( $new_file !== $upload['file'] ) @unlink( $upload['file'] );
            $upload['file'] = $new_file;
            $upload['url']  = $new_url;
            $upload['type'] = 'image/jpeg';
        }
    } catch ( Exception $e ) {
        error_log( 'HEIC upload transcode failed: ' . $e->getMessage() );
    }
    return $upload;
}

/*--------------------------------------------------------------
# Upload optimization (site-wide)
#
# Every image upload — Media Library and every Site Pulse photo field — is turned
# upright, resized so its longest side is at most the cap (never upscaled), and
# saved as WebP at 80%. The cap is 1000px, 1250px for a Site Pulse Store
# product photo, or 1920px for a Site Pulse header image (events, posts). The ONE exemption is the battleplanweb login, so full-size hero
# images can still go in untouched — except uploads aimed at a jobsite_geo post,
# which always go through the pipeline.
--------------------------------------------------------------*/

// True when this upload should be left exactly as uploaded.
function bp_upload_skip_optimize(): bool {
	if ( ! defined( '_USER_LOGIN' ) || _USER_LOGIN !== 'battleplanweb' ) return false;

	// Jobsite photos are optimized whoever uploads them. The standard media uploader
	// passes post_id; some flows only leave it in the referer.
	$target = ! empty( $_REQUEST['post_id'] ) ? (int) $_REQUEST['post_id'] : 0;
	if ( ! $target && ! empty( $_SERVER['HTTP_REFERER'] ) && preg_match( '/[?&]post=(\d+)/', (string) $_SERVER['HTTP_REFERER'], $m ) ) {
		$target = (int) $m[1];
	}
	return ! ( $target && get_post_type( $target ) === 'jobsite_geo' );
}

// Longest side, in px, an upload is resized to.
function bp_upload_max_side(): int {
	$action = (string) ( $_REQUEST['action'] ?? '' );
	$side   = in_array( $action, [ 'site_pulse_events_header_upload', 'site_pulse_content_header_upload' ], true ) ? 1920   // a full-screen header image
		: ( $action === 'site_pulse_store_product_upload' ? 1250 : 1000 );
	return (int) apply_filters( 'bp_upload_max_side', $side );
}

// WordPress's own "-scaled" fallback, for any image the WebP step below cannot
// process: same cap, same exemption.
add_filter( 'big_image_size_threshold', 'bp_upload_size_threshold', 999, 1 );
function bp_upload_size_threshold( $threshold ) {
	return bp_upload_skip_optimize() ? false : bp_upload_max_side();
}

// Orient uploaded photos correctly (bakes the EXIF rotation into the pixels before the
// WebP step and EXIF strip throw the orientation flag away).
add_filter('wp_handle_upload_prefilter', function($file) {

	if (!empty($GLOBALS['bp_skip_exif_rotation'])) {
		return $file;
	}

	if (!isset($file['tmp_name']) || !file_exists($file['tmp_name'])) {
		return $file;
	}

	$mime = $file['type'] ?? '';
	if (!str_starts_with($mime, 'image/')) {
		return $file;
	}

	// HEIC/HEIF store orientation in container metadata, not standard EXIF.
	// Re-saving them through wp_get_image_editor here corrupts the source
	// before the WebP step can read it. Skip — WebP conversion handles them.
	if ($mime === 'image/heic' || $mime === 'image/heif') {
		return $file;
	}

	$exif = @exif_read_data($file['tmp_name']);
	if (empty($exif['Orientation']) || (int)$exif['Orientation'] === 1) {
		return $file;
	}

	$image = wp_get_image_editor($file['tmp_name']);
	if (is_wp_error($image)) {
		return $file;
	}

	switch ((int)$exif['Orientation']) {
		case 3: $image->rotate(180); break;
		case 6: $image->rotate(-90); break;
		case 8: $image->rotate(90);  break;
		default: return $file;
	}

	$saved = $image->save($file['tmp_name']);
	if (is_wp_error($saved)) {
		return $file;
	}

	return $file;
});

// Where an upload's .webp copy goes. WordPress only made the ORIGINAL name unique (photo.jpg), and
// the original is deleted after conversion, so a second photo.jpg would get the same photo.webp and
// silently overwrite the first image, leaving several library items on one file. Take the next free
// name (photo-1.webp) instead.
function bp_upload_webp_target(array $upload): array {
	$file = preg_replace('/\.[^.\/]+$/', '.webp', $upload['file']);
	$url  = preg_replace('/\.[^.\/]+$/', '.webp', $upload['url']);
	if ($file !== $upload['file'] && file_exists($file)) {
		$name = wp_unique_filename(dirname($file), basename($file));
		$url  = substr($url, 0, strrpos($url, '/') + 1) . $name;
		$file = trailingslashit(dirname($file)) . $name;
	}
	return [$file, $url];
}

// Convert uploaded images to WebP at 80%, longest side capped at bp_upload_max_side().
// Uses wp_handle_upload (post-filter) — fires after WP has moved the file to the
// uploads directory, where it has a real filename/extension and can be freely modified.
add_filter('wp_handle_upload', function($upload, $context) {

	if (bp_upload_skip_optimize()) {
		return $upload;
	}

	if (empty($upload['file']) || !file_exists($upload['file'])) {
		return $upload;
	}

	if (!str_starts_with($upload['type'] ?? '', 'image/')) {
		return $upload; // not an image
	}

	$max = bp_upload_max_side();
	// HEIC/HEIF arrive from iPhones with the orientation stored as a flag, not
	// baked into the pixels — and the prefilter skips them. wp_get_image_editor
	// can't auto-orient, so transcode HEIC with raw Imagick: autoOrient() bakes
	// the rotation into the pixels, then stripImage() drops the leftover flag so
	// every browser shows it upright. Falls through to the editor on any failure.
	if (in_array($upload['type'], ['image/heic', 'image/heif'], true) && class_exists('Imagick')) {
		try {
			$im = new Imagick($upload['file']);
			if ($im->valid()) {
				$im->autoOrient();

				$w = $im->getImageWidth();
				$h = $im->getImageHeight();
				if (max($w, $h) > $max) {
					$scale = $max / max($w, $h);
					$im->resizeImage((int) round($w * $scale), (int) round($h * $scale), Imagick::FILTER_LANCZOS, 1);
				}

				$im->setImageFormat('webp');
				$im->setImageCompressionQuality(80);
				$im->stripImage();

				[ $heic_webp_file, $heic_webp_url ] = bp_upload_webp_target($upload);
				$im->writeImage($heic_webp_file);
				$im->clear();
				$im->destroy();

				if (file_exists($heic_webp_file) && filesize($heic_webp_file) > 100) {
					if ($heic_webp_file !== $upload['file']) @unlink($upload['file']);
					$upload['file'] = $heic_webp_file;
					$upload['url']  = $heic_webp_url;
					$upload['type'] = 'image/webp';
					return $upload;
				}
				@unlink($heic_webp_file);
			}
		} catch (Exception $e) {
			error_log('HEIC autoOrient transcode failed: ' . $e->getMessage());
		}
		// fall through to the editor path below if the Imagick path failed
	}

	$image = wp_get_image_editor($upload['file']);
	if (is_wp_error($image)) {
		return $upload;
	}

	// Resize so the longest side is ≤ $max (no upscaling).
	$size = $image->get_size();
	$needs_resize = !is_wp_error($size) && !empty($size['width']) && !empty($size['height'])
	                && max($size['width'], $size['height']) > $max;

	if ($needs_resize) {
		$w = (int) $size['width'];
		$h = (int) $size['height'];
		$scale = $max / max($w, $h);
		$image->resize((int) round($w * $scale), (int) round($h * $scale), false);
	}

	$image->set_quality(80);

	if ($upload['type'] === 'image/webp') {
		// Already WebP — only re-save if we resized
		if ($needs_resize) {
			$image->save($upload['file'], 'image/webp');
		}
		return $upload;
	}

	// Convert non-WebP to WebP
	if (!$image->supports_mime_type('image/webp')) {
		return $upload; // server doesn't support WebP output — leave as-is
	}

	[ $webp_file, $webp_url ] = bp_upload_webp_target($upload);

	$saved = $image->save($webp_file, 'image/webp');
	if (is_wp_error($saved)) {
		return $upload;
	}

	// Verify the saved WebP is a real image — some inputs produce a 0-byte /
	// unreadable file without raising a WP_Error. If output is bad, keep the original.
	$webp_ok = file_exists($webp_file) && filesize($webp_file) > 100;
	if ($webp_ok) {
		$dims = @getimagesize($webp_file);
		$webp_ok = is_array($dims) && !empty($dims[0]) && !empty($dims[1]);
	}
	if (!$webp_ok) {
		if ($webp_file !== $upload['file']) @unlink($webp_file);
		return $upload;
	}

	// Remove the original (jpg/png/heic/etc) now that WebP is saved
	if ($webp_file !== $upload['file']) {
		@unlink($upload['file']);
	}

	$upload['file'] = $webp_file;
	$upload['url']  = $webp_url;
	$upload['type'] = 'image/webp';

	return $upload;

}, 10, 2);

// Highlights menu option based on the post type of the current page and the title attribute given to the menu button in Appearance->Menus
add_filter('nav_menu_css_class', 'battleplan_current_type_nav_class', 10, 2 );
function battleplan_current_type_nav_class($classes, $item) {
	$post_type = get_post_type();
	if ( $post_type != 'post' ) :
		$classes = str_replace( 'current_page_parent', '', $classes );
		if ( $item->url == '/'.$post_type ) $classes = str_replace( 'menu-item', 'menu-item current_page_parent', $classes );
	endif;

	if ($item->attr_title != '' && $item->attr_title == $post_type) array_push($classes, 'current-menu-item');

	// Highlight HOME button if any of the Landing pages are viewed
	if ( $post_type == 'landing' && preg_match ('/, [A-Z]{2}$/', get_the_title() ) === 1 && ( $item->url == get_home_url() || $item->url == get_home_url().'/' )) array_push($classes, 'current-menu-item');

	// A dropdown parent that's only a placeholder custom link to "/" isn't the home page - don't let it go active there
	if ( is_front_page() && $item->type == 'custom' && in_array( 'menu-item-has-children', $classes ) && in_array( untrailingslashit( $item->url ), array( '', untrailingslashit( get_home_url() ) ) ) )
		$classes = array_diff( $classes, array( 'current-menu-item', 'current_page_item', 'current-menu-ancestor', 'current-menu-parent' ) );

	return $classes;
}

// Rename "Uncategorized" posts to "Blog" (this used to run wp_update_term() on every page view)
add_action( 'admin_init', function() {
	$term = get_term( 1, 'category' );
	if ( $term && ! is_wp_error( $term ) && ( $term->name !== 'Blog' || $term->slug !== 'blog' ) ) wp_update_term( 1, 'category', array( 'name'=>'Blog', 'slug'=>'blog' ) );
} );

// Cap auto generated excerpts at 1 or 2 sentences, based on length
add_filter( 'excerpt_length', 'battleplan_excerpt_length', 999 );
function battleplan_excerpt_length( $length ) {
	return 300;
}

add_filter('get_the_excerpt', 'end_with_sentence');
function end_with_sentence( $excerpt ) {
	if ( !has_excerpt() ) :
		$sentences = preg_split( "/(\.|\!|\?)/", $excerpt, -1, PREG_SPLIT_DELIM_CAPTURE);
		$newExcerpt = implode('', array_slice($sentences, 0, 4));
		if ( strlen($newExcerpt) > 200 ) $newExcerpt = implode('', array_slice($sentences, 0, 2));

		return $newExcerpt;
	else:
		return $excerpt;
	endif;
}

// Add Top & Bottom textareas for pages
// Every type saves to page-top_text / page-bottom_text — that's the key the front end
// (wrapper-top, footer), the section shortcode, SEO, admin JS and the admin columns all read.
$add_top_bottom = ['page', 'post', 'landing', 'service-areas', 'events'];

foreach ($add_top_bottom as $type) {
	$top = new Metabox_Constructor([
		'id'       => 'page-top',
		'title'    => 'Page Top',
		'screen'   => $type,
		'context'  => 'normal',
		'priority' => 'high'
	]);
	$top->addWysiwyg([
		'id'    => 'page-top_text',
		'label' => ''
	]);

	$bottom = new Metabox_Constructor([
		'id'       => 'page-bottom',
		'title'    => 'Page Bottom',
		'screen'   => $type,
		'context'  => 'normal',
		'priority' => 'high'
	]);
	$bottom->addWysiwyg([
		'id'    => 'page-bottom_text',
		'label' => ''
	]);
}

// Older builds saved non-page types to {type}-top_text / {type}-bottom_text, which nothing
// reads. Move any such value onto the shared key the first time the post is opened.
add_action('add_meta_boxes', function($type, $post) use ($add_top_bottom) {
	if ( $type === 'page' || ! in_array($type, $add_top_bottom, true) || empty($post->ID) ) return;

	foreach (['top', 'bottom'] as $spot) {
		$legacy = get_post_meta($post->ID, "{$type}-{$spot}_text", true);
		if ( $legacy === '' ) continue;
		if ( get_post_meta($post->ID, "page-{$spot}_text", true) === '' ) update_post_meta($post->ID, "page-{$spot}_text", $legacy);
		delete_post_meta($post->ID, "{$type}-{$spot}_text");
	}
}, 1, 2);

// Display Google review rating
add_action('wp_footer', 'battleplan_getGoogleRating');
function battleplan_getGoogleRating() {
	$customer_info = customer_info();

	if ( ($customer_info['pid'] ?? null) ) :
		$placeIDs = $customer_info['pid'];
		$googleInfo = get_option('bp_gbp_update') ?: array();

		bp_inline_minified_css( get_template_directory() . '/style-google-reviews.css' );

		$singleLoc = !is_array($placeIDs);
		$placeIDs = (array) $placeIDs;

		$buildPanel = '<div class="wp-gr wp-google-badge">';

		foreach ( $placeIDs as $placeID ) :
			$place = $googleInfo[$placeID] ?? null;
			if ( is_array($place) && isset($place['google-rating']) && $place['google-rating'] > 3.99 ) :
				$rating = (float) $place['google-rating'];
				$ratingText = number_format($rating, 1, '.', ',');

				// Only 4.0+ is ever shown: 4.7+ = five stars, 4.2-4.6 = four and a half, 4.0-4.1 = four
				$starTypes = $rating >= 4.7 ? ['star', 'star', 'star', 'star', 'star'] : ( $rating >= 4.2 ? ['star', 'star', 'star', 'star', 'star-half'] : ['star', 'star', 'star', 'star', 'star-empty'] );
				$stars = '';
				foreach ( $starTypes as $type ) $stars .= '[get-icon type="'.$type.'"]';

				$buildPanel .= '<a class="wp-google-badge-btn" href="https://search.google.com/local/reviews?placeid='.$placeID.'&hl=en&gl=US" target="_blank">';

				$buildPanel .= '<div class="wp-google-badge-score wp-google-rating">';
				$buildPanel .= '<div class="wp-google-review"><svg role="img" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512" height="25" width="25"><title>Google Logo</title><g fill="none" fill-rule="evenodd">';
				$buildPanel .= '<path d="M482.56 261.36c0-16.73-1.5-32.83-4.29-48.27H256v91.29h127.01c-5.47 29.5-22.1 54.49-47.09 71.23v59.21h76.27c44.63-41.09 70.37-101.59 70.37-173.46z" fill="#4285f4"></path>';
				$buildPanel .= '<path d="M256 492c63.72 0 117.14-21.13 156.19-57.18l-76.27-59.21c-21.13 14.16-48.17 22.53-79.92 22.53-61.47 0-113.49-41.51-132.05-97.3H45.1v61.15c38.83 77.13 118.64 130.01 210.9 130.01z" fill="#34a853"></path>';
				$buildPanel .= '<path d="M123.95 300.84c-4.72-14.16-7.4-29.29-7.4-44.84s2.68-30.68 7.4-44.84V150.01H45.1C29.12 181.87 20 217.92 20 256c0 38.08 9.12 74.13 25.1 105.99l78.85-61.15z" fill="#fbbc05"></path>';
				$buildPanel .= '<path d="M256 113.86c34.65 0 65.76 11.91 90.22 35.29l67.69-67.69C373.03 43.39 319.61 20 256 20c-92.25 0-172.07 52.89-210.9 130.01l78.85 61.15c18.56-55.78 70.59-97.3 132.05-97.3z" fill="#ea4335"></path>';
				$buildPanel .= '<path d="M20 20h472v472H20V20z"></path>';
				$buildPanel .= '</g></svg>';
				$buildPanel .= '<div data-as-of="'.date("F j, Y", (int) ($googleInfo['date'] ?? time())).'" class="wp-google-value">'.$ratingText.'</div>';
				$buildPanel .= '<div class="wp-google-stars"><span class="rating" aria-hidden="true"><span class="sr-only">Rated '.$ratingText.' Stars</span>'.$stars.'</span></div>';
				$buildPanel .= '<div class="wp-google-total">Click to view our ';
				if ( ($place['google-reviews'] ?? 0) > 4 ) $buildPanel .= '<span>'.number_format((int) $place['google-reviews']).'</span> ';
				$buildPanel .= $singleLoc ? 'Google reviews</div>' : 'reviews in '.($place['city'] ?? '').'</div>';
				$buildPanel .= '</div></div></a>';
			endif;
		endforeach;
		$buildPanel .= '</div>';
		echo do_shortcode($buildPanel);
	endif;
}

// Set up URL re-directs
$pid = null;
if (isset($customer_info['pid'])) {
	$pid = is_array($customer_info['pid']) ? ($customer_info['pid'][0] ?? null) : $customer_info['pid'];
}
$goog_rev = trim( (string) ( $customer_info['google-review'] ?? '' ) );
// Accept the bare share code (CeDHCpXouY9yECE) as well as the full g.page/r/.../review URL
if ( $goog_rev !== '' && $goog_rev !== '---' && stripos( $goog_rev, 'http' ) !== 0 ) $goog_rev = 'https://g.page/r/'.rawurlencode( $goog_rev ).'/review';
$goog_cid = preg_replace( '/\D/', '', (string) ( $customer_info['cid'] ?? '' ) );

// Priority: pid → direct review link (g.page/r/.../review) → CID map listing (not a review form, but lands on the right business)
// search.google.com/local/reviews was retired (404) — writereview is Google's documented review link
// 302, not 301: a permanent redirect gets pinned in visitors' browsers if the target ever changes again
if ( _PAGE_SLUG == "google" ) :
	if ( strlen( (string) $pid ) > 10 ) {
		wp_redirect( "https://search.google.com/local/writereview?placeid=".rawurlencode( $pid ), 302 );
		exit;
	} elseif ( strlen( $goog_rev ) > 10 ) {
		wp_redirect( $goog_rev, 302 );
		exit;
	} elseif ( strlen( $goog_cid ) > 5 ) {
		wp_redirect( "https://www.google.com/maps?cid=".$goog_cid, 302 );
		exit;
	}
endif;
if ( _PAGE_SLUG == "facebook" && strlen( $customer_info['facebook'] ?? '' ) > 10 ) :
	$facebook = do_shortcode('[get-biz info="facebook"]');
	// No trailing slash on query-string URLs: profile.php?id=123/ is an invalid id, and FB falls back to the visitor's own profile
	if ( substr($facebook, -1) != '/' && strpos($facebook, '?') === false ) $facebook .= "/";
	wp_redirect( $facebook, 302 );
	exit;
endif;
if ( _PAGE_SLUG == "yelp" && strlen( $customer_info['yelp'] ?? '' ) > 10 ) :
	$yelp = str_replace('https://www.yelp.com/biz/', '', do_shortcode('[get-biz info="yelp"]'));
	wp_redirect( "https://www.yelp.com/writeareview/biz/".$yelp, 301 );
	exit;
endif;
if ( _PAGE_SLUG == "reviews" ) :
	wp_redirect( "/review/", 301 );
	exit;
endif;

function battleplan_redirect_to_url($url, $redirect) {
	$currPage = str_replace('/', '', $_SERVER['REQUEST_URI']);
	if ( $currPage == $url ) :
		wp_redirect( $redirect, 301 );
		exit;
	endif;
}







function customer_info(bool $force = false): array {
    static $cache = null;
    if ($force || !is_array($cache)) {
        $customer_info = get_option('customer_info');
        $cache = is_array($customer_info) ? $customer_info : [];
    }
    return $cache;
}

function update_customer_info(array $customer_info_new): bool {
    $customer_info_old = customer_info();

    if ($customer_info_old === $customer_info_new) {
        return true;
    }

    $ok = update_option('customer_info', $customer_info_new);

    if ($ok) customer_info(true);   // refresh static cache for this request

    return $ok;
}

// functions-site.php's battleplan_updateSiteOptions() saves its raw array with a plain
// update_option('customer_info', …), which wiped everything Chron A merged in from GBP — hours
// ([get-hours] went blank), lat/long, phone-format, schema — until the next Chron A. Chron B runs
// it nightly and the admin Clear Cache button runs it on demand. Re-merge the STORED GBP data
// (bp_gbp_update — no API call) on any save that arrives without it.
// The add_filter() is up beside the functions-chron.php require: the chrons run there, before this line.
function bp_ci_keep_gbp_fields($new) {
	if ( ! is_array($new) || ! empty($new['current-hours']) ) return $new;   // Chron A's own save is already merged

	if ( ! function_exists('ci_merge_gbp_into_ci') ) {
		$f = get_template_directory() . '/functions-chron-helpers.php';
		if ( ! is_file($f) ) return $new;
		require_once $f;
	}

	$google_info = get_option('bp_gbp_update') ?: [];
	$pids        = ci_normalize_pids($new['pid'] ?? []);
	$gbp         = ( $pids && is_array($google_info[$pids[0]] ?? null) ) ? $google_info[$pids[0]] : [];
	if ( ! $gbp ) return $new;

	$pid_sync = (bool) filter_var($new['pid-sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
	[$new]    = ci_merge_gbp_into_ci($new, $gbp, $pid_sync);
	ci_finalize_fields($new);
	$new['schema'] = ci_build_schema($new, $gbp, $google_info, [
		'include_aggregate_rating' => true,
		'min_rating_value'         => 4.0,
	]);
	return $new;
}

// Extend Yoast's schema code
function bp_get_base_schema(): array {
    return customer_info()['schema'] ?? [];
}

add_filter('wpseo_schema_organization', function ($data) {
    // Only touch the main org node
    if (($data['@id'] ?? '') !== home_url('#organization')) return $data;

    $customer_info = customer_info();
    $s  = $customer_info['schema'] ?? [];
	if (!$s) return $data;

	// Restrict areaServed on service pages: /service/{service}-{city}-{state}/
	$uri = $_SERVER['REQUEST_URI'] ?? '';
	if (strpos($uri, '/service/') === 0 && !empty($s['areaServed'])) {
		$slug = trim(str_replace('/service/', '', $uri), '/');           // e.g. air-conditioner-installation-brashear-tx
		$parts = explode('-', strtolower($slug));
		$cnt   = count($parts);

		if ($cnt >= 2) {
			// Drop the last token (state) and work with the rest
			$stateSlug   = array_pop($parts);                             // tx
			$noStateSlug = implode('-', $parts);                          // air-conditioner-installation-brashear

			$filtered = array_values(array_filter(
				(array)$s['areaServed'],
				fn($a) => isset($a['name'])
					? (function($name, $noStateSlug) {
							// name like "Brashear, Texas" -> city slug "brashear"
							$city = trim(explode(',', strtolower($name), 2)[0] ?? '');
							if ($city === '') return false;
							$citySlug = str_replace(' ', '-', $city);      // brashear, lone oak -> lone-oak

							$lenCity = strlen($citySlug);
							$lenSlug = strlen($noStateSlug);
							if ($lenCity === 0 || $lenSlug < $lenCity) return false;

							// does noStateSlug end with citySlug?
							return substr($noStateSlug, $lenSlug - $lenCity) === $citySlug;
					   })(
						strtolower($a['name']),
						$noStateSlug
					)
					: false
			));

			// Only replace if we actually found a match; otherwise leave original list alone
			if (!empty($filtered)) $s['areaServed'] = $filtered;
		}
	}

    // Overlay simple props (hours handled below)
    foreach ([
        'priceRange','email','telephone','sameAs','areaServed',
        'hasOfferCatalog','aggregateRating','geo','logo','image',
        'additionalType','hasMap'
    ] as $k) {
        if (!empty($s[$k])) $data[$k] = $s[$k];
    }

    // Hours: set both spec + compact, or remove both if we don't have hours
    if (!empty($s['openingHoursSpecification'])) {
        $data['openingHoursSpecification'] = $s['openingHoursSpecification'];
        if (!empty($s['openingHours'])) {
            $data['openingHours'] = $s['openingHours']; // optional compact string
        }
    } else {
        unset($data['openingHoursSpecification'], $data['openingHours']);
    }

    // Merge @type (keep Yoast’s + your canonical)
    $data['@type'] = array_values(array_unique(
        array_merge((array)($data['@type'] ?? []), (array)($s['@type'] ?? []))
    ));

    // Point Yoast’s address reference at the address node we control
    $data['address'] = ['@id' => home_url('#local-main-place-address')];

    return $data;
}, 99);


add_filter('wpseo_schema_postal_address', function($addr){
    if (($addr['@id'] ?? '') === home_url('#local-main-place-address')) {
        $customer_info = customer_info();
        $abbr = trim((string)($customer_info['state-abbr'] ?? ''));
        $full = trim((string)($customer_info['state-full'] ?? ''));
        $addr['addressRegion']  = $abbr !== '' ? $abbr : ($full !== '' ? $full : '');
        $addr['addressCountry'] = 'US';
    }
    return $addr;
}, 99);


add_action('wp_footer', 'bp_output_test_schema', 999);
function bp_output_test_schema() {
    if (empty($GLOBALS['bp_reviews'])) {
        return;
    }

    echo '<script type="application/ld+json">' .
        wp_json_encode(
            [
                '@context' => 'https://schema.org',
                '@graph' => array_map(function($r) {
                    return [
                        '@type' => 'Review',
                        'author' => [
                            '@type' => 'Person',
                            'name'  => $r['author'] ?? 'Anonymous',
                        ],
                        'datePublished' => $r['date'] ?? date('c'),
                        'reviewBody'    => $r['text'] ?? '',
                        'reviewRating'  => [
                            '@type' => 'Rating',
                            'ratingValue' => $r['rating'] ?? 5,
                            'bestRating'  => 5,
                            'worstRating' => 1,
                        ],
                        'itemReviewed' => [
                            '@type' => 'LocalBusiness',
                            '@id'   => home_url('#organization'),
                        ],
                    ];
                }, $GLOBALS['bp_reviews'])
            ],
            JSON_UNESCAPED_SLASHES
        ) .
        '</script>';
}

// FAQPage schema, fed by $GLOBALS['bp_faq_schema'] — every [accordion] whose title ends in "?"
// adds itself (battleplan_buildAccordion). Default: the /faq/ page only. Opt another page in/out:
//   add_filter('bp_faq_schema', fn($on) => $on || is_page('service-faq'));
function bp_faq_schema_on(): bool {
	if ( is_admin() || ! did_action('wp') ) return false;   // shortcodes rendered outside a front-end query
	$on = is_singular() && get_post_field('post_name', get_queried_object_id()) === 'faq';
	return (bool) apply_filters('bp_faq_schema', $on);
}

add_action('wp_footer', 'bp_output_faq_schema', 999);
function bp_output_faq_schema() {
	if ( empty($GLOBALS['bp_faq_schema']) || ! bp_faq_schema_on() ) return;

	$seen = [];
	$qa   = [];
	foreach ( $GLOBALS['bp_faq_schema'] as $f ) {
		if ( isset($seen[ $f['q'] ]) ) continue;   // same question in content + a widget
		$seen[ $f['q'] ] = 1;
		$qa[] = [
			'@type'          => 'Question',
			'name'           => $f['q'],
			'acceptedAnswer' => [ '@type' => 'Answer', 'text' => $f['a'] ],
		];
	}

	$url = function_exists('bp_seo_canonical') ? ( bp_seo_canonical() ?: get_permalink() ) : get_permalink();
	echo '<script type="application/ld+json">' .
		wp_json_encode([
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'@id'        => $url . '#faq',
			'url'        => $url,
			'isPartOf'   => [ '@id' => home_url('#website') ],
			'mainEntity' => $qa,
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) .
		'</script>';
}

// Jobsite GEO slider → Service schema (one node per job shown). Fed by $GLOBALS['bp_jobsite_schema'],
// which the jobsite_geo archive branch in functions-shortcodes.php populates — a job is a completed
// service in an area, NOT a review, so it must never land in the bp_reviews graph above.
add_action('wp_footer', 'bp_output_jobsite_schema', 999);
function bp_output_jobsite_schema() {
    if (empty($GLOBALS['bp_jobsite_schema'])) {
        return;
    }
    echo '<script type="application/ld+json">' .
        wp_json_encode(
            [
                '@context' => 'https://schema.org',
                '@graph' => array_map(function($j) {
                    $node = [
                        '@type'       => 'Service',
                        'name'        => $j['title'] ?: ($j['service'] ?? ''),
                        'serviceType' => $j['service'] ?? '',
                        'provider'    => [
                            '@type' => 'LocalBusiness',
                            '@id'   => home_url('#organization'),   // same entity the review schema references
                        ],
                    ];
                    if (!empty($j['location'])) $node['areaServed']  = $j['location'];
                    if (!empty($j['text']))     $node['description'] = $j['text'];
                    if (!empty($j['url']))      $node['url']         = $j['url'];
                    return $node;
                }, $GLOBALS['bp_jobsite_schema'])
            ],
            JSON_UNESCAPED_SLASHES
        ) .
        '</script>';
}

// if someone is landing on an individual testimonial, redirect to /testimonials/
add_action('template_redirect', 'battleplan_redirect_testimonials');
function battleplan_redirect_testimonials() {
    if (is_singular('testimonials')) {
        wp_redirect('/testimonials/', 301);
        exit;   // without it the whole testimonial page still rendered behind the redirect
    }
}


// First of these files that exists in /wp-content/uploads/ → its mapped value (null when none do)
function bp_first_upload( array $candidates ) {
	foreach ( $candidates as $file => $value ) {
		if ( is_file( $_SERVER['DOCUMENT_ROOT'].'/wp-content/uploads/'.$file ) ) return $value;
	}
	return null;
}

// Check & store site background image
function battleplan_fetch_background_image($clear=false) {
    $imgData = get_option('bp_site_bg_img');
    if ( $imgData === false || $imgData === null || $clear ) :
        $imgData = bp_first_upload(['site-background.webp' => 'webp', 'site-background.png' => 'png', 'site-background.jpg' => 'jpg']);
        update_option('bp_site_bg_img', $imgData);

        // Register into preload system
        if ( $imgData ) :
            $preload_images = get_option('bp_preload_images', []);
            $preload_images['desktop']['site-bg'] = [
                'file'          => 'site-background.' . $imgData,
                'attachment_id' => 0,
            ];
            $preload_images['mobile']['site-bg'] = [
                'file'          => 'site-background-phone.' . $imgData,
                'attachment_id' => 0,
            ];
            update_option('bp_preload_images', $preload_images, true);
        endif;
    endif;
    return $imgData;
}

// Check & store correct site logo image
function battleplan_fetch_site_logo($clear=false) {
	$logoData = get_option('bp_site_logo');

	// Stored as a bare filename ('' when none). The old !isset($logoData['name']) test was
	// always true for a string, so every call rescanned the disk and rewrote the option —
	// it now runs per page view (SEO schema logo), so only rescan on miss or nightly clear.
	if ( $logoData === false || ! is_string($logoData) || $clear ) {
		$logoData = bp_first_upload(['logo.webp' => 'logo.webp', 'logo.png' => 'logo.png', 'logo.jpg' => 'logo.jpg']);
		update_option('bp_site_logo', $logoData);
	}

	return $logoData;
}


// Check & store correct site-icon image
function battleplan_fetch_site_icon($clear=false) {
	$iconData = get_option('bp_site_icon');

	if ( $iconData === false || !isset($iconData['name']) || $clear ) {
		$name = bp_first_upload(array_combine($files = ['site-icon-80x80.webp', 'site-icon.webp', 'site-icon-80x80.png', 'site-icon.png', 'site-icon-80x80.jpg', 'site-icon.jpg'], $files));
		$iconData = [
			'name' => $name,
			'wh'   => $name && strpos($name, '80x80') !== false ? " width='80' height='80'" : '',
		];

		update_option('bp_site_icon', $iconData);
	}

	return $iconData;
}

// Search & Replace for various html fixes
add_filter('final_output', function($content) {
	if ( !is_admin() ) :
		// Add 'name="description"' to the <meta property="og:description"> tag
		if (strpos($content, 'name="description"') === false) {
			$content = str_replace('property="og:description"', 'name="description" property="og:description"', $content);
		}
		$content = str_replace (
    		['alignleft', 'alignright', 'aligncenter'],
    		['align-left', 'align-right', 'align-center'],
    		$content);
	endif;
	return $content;
});


/*--------------------------------------------------------------
# User Roles
--------------------------------------------------------------*/
// (bp_contributor is not in this list: the old line for it checked bp_contributor but removed bp_moderator,
// so it has never actually been removed - left that way so nobody holding it loses their role)
function battleplan_remove_user_roles() {
	foreach ( [ 'editor', 'contributor', 'author', 'subscriber', 'wpseo_manager', 'wpseo_editor', 'bp_moderator', 'bp_author', 'bp_super_author', 'bp_manager', 'bp_super_manager' ] as $role ) {
		if ( wp_roles()->is_role( $role ) ) remove_role( $role );
	}
}

function battleplan_create_user_roles() {
	$role = get_role('administrator');
	foreach ( [ 'publish', 'edit', 'delete', 'edit_others', 'delete_others', 'edit_published', 'delete_published', 'read_private', 'edit_private', 'delete_private', 'copy' ] as $cap ) {
		$role->add_cap( $cap.'_jobsites' );
	}

	$caps_admin = array (
		'update_core'					=> true,
		'install_themes'				=> true,
		'update_themes'					=> true,
		'switch_themes' 				=> true,
		'edit_themes'					=> true,
		'edit_theme_options'			=> true,
		'delete_themes'					=> true,
		'manage_options'				=> true,
		'manage_links'					=> true,
		'import'						=> true,
		'export'						=> true,
		'edit_dashboard'				=> true,
		'install_plugins'				=> true,
		'activate_plugins' 				=> true,
		'update_plugins'				=> true,
		'edit_plugins'					=> true,
		'delete_plugins'				=> true,
		'manage_admin_columns'			=> true,
		'manage_snapshots_items'		=> true,
		'manage_snapshots_destinations'	=> true,
		'manage_snapshots_settings'		=> true,
		'manage_snapshots_import'		=> true,
		'wpseo_manage_options'			=> true,
		'wpseo_manage_redirects'		=> true,
		'edit_files'					=> true,
		'moderate_comments' 			=> true,
		'manage_categories' 			=> true,
		'unfiltered_html'				=> true,
		'publish_pages'					=> true,
		'edit_pages'					=> true,
		'delete_pages'					=> true,
		'edit_others_pages'				=> true,
		'delete_others_pages'	 		=> true,
		'edit_published_pages'			=> true,
		'delete_published_pages'		=> true,
		'read_private_pages'			=> true,
		'edit_private_pages'			=> true,
		'delete_private_pages'			=> true,
		'publish_posts'					=> true,
		'edit_posts'					=> true,
		'delete_posts'					=> true,
		'edit_others_posts'				=> true,
		'delete_others_posts'			=> true,
		'edit_published_posts'			=> true,
		'delete_published_posts'		=> true,
		'read_private_posts'			=> true,
		'edit_private_posts'			=> true,
		'delete_private_posts'			=> true,
		'copy_posts'					=> true,
		'list_users'					=> true,
		'create_users'					=> true,
		'edit_users'					=> true,
		'promote_users'					=> true,
		'remove_users'					=> true,
		'delete_users'					=> true,
		'unfiltered_upload'				=> true,
		'upload_files'					=> true,
		'read'							=> true,
	);

	$caps_subscriber = array (
		'read'							=> true,
	);

	$caps_view_stats = array (
		'read'							=> true,
	);

	$caps_manage_plugins = array (
		'install_plugins'				=> true,
		'activate_plugins' 				=> true,
		'update_plugins'				=> true,
		'edit_plugins'					=> true,
		'delete_plugins'				=> true,
		'upload_files'					=> true,
		'read'							=> true,
	);

	$caps_manage_users = array (
		'list_users'					=> true,
		'create_users'					=> true,
		'edit_users'					=> true,
		'promote_users'					=> true,
		'remove_users'					=> true,
		'delete_users'					=> true,
		'upload_files'					=> true,
		'read'							=> true,
	);

	$caps_jobsite_geo = array (
		'edit_jobsites'					=> true,
		'delete_jobsites'				=> true,
		'read_private_jobsites'			=> true,
		'copy_jobsites'					=> true,
		'upload_files'					=> true,
		'read'							=> true,
	);

	$caps_jobsite_geo_mgr = array (
		'publish_jobsites'				=> true,
		'edit_jobsites'					=> true,
		'delete_jobsites'				=> true,
		'edit_others_jobsites'			=> true,
		'delete_others_jobsites'		=> true,
		'edit_published_jobsites'		=> true,
		'delete_published_jobsites'		=> true,
		'read_private_jobsites'			=> true,
		'edit_private_jobsites'			=> true,
		'delete_private_jobsites'		=> true,
		'copy_jobsites'					=> true,
		'upload_files'					=> true,
		'edit_posts'					=> true,
		'read'							=> true,
	);

	$caps_post_editor = array (
		'publish_posts'					=> true,
		'edit_posts'					=> true,
		'delete_posts'					=> true,
		'edit_others_posts'				=> true,
		'delete_others_posts'			=> true,
		'edit_published_posts'			=> true,
		'delete_published_posts'		=> true,
		'read_private_posts'			=> true,
		'edit_private_posts'			=> true,
		'delete_private_posts'			=> true,
		'copy_posts'					=> true,
		'manage_categories' 			=> true,
		'manage_terms' 					=> true,
		'upload_files'					=> true,
		'read'							=> true,
	);

	$caps_post_author = array (
		'publish_posts'					=> true,
		'edit_posts'					=> true,
		'delete_posts'					=> true,
		'copy_posts'					=> true,
		'upload_files'					=> true,
		'read'							=> true,
	);

	$caps_page_editor = array (
		'publish_pages'					=> true,
		'edit_pages'					=> true,
		'delete_pages'					=> true,
		'edit_others_pages'				=> true,
		'delete_others_pages'	 		=> true,
		'edit_published_pages'			=> true,
		'delete_published_pages'		=> true,
		'read_private_pages'			=> true,
		'edit_private_pages'			=> true,
		'delete_private_pages'			=> true,
		'copy_posts'					=> true,
		'manage_categories' 			=> true,
		'manage_terms' 					=> true,
		'upload_files'					=> true,
		'read'							=> true,
	);

	$caps_page_author = array (
		'publish_pages'					=> true,
		'edit_pages'					=> true,
		'delete_pages'					=> true,
		'copy_posts'					=> true,
		'upload_files'					=> true,
		'read'							=> true,
	);

	remove_role( 'bp_jobsite_geo_mgr' );
	add_role('bp_jobsite_geo_mgr', __('Jobsite GEO Manager'), array_merge( $caps_subscriber, $caps_jobsite_geo_mgr) );

	remove_role( 'bp_jobsite_geo' );
	add_role('bp_jobsite_geo', __('Jobsite GEO'), array_merge( $caps_subscriber, $caps_jobsite_geo) );

	remove_role( 'bp_view_stats' );
	add_role('bp_view_stats', __('View Stats'), $caps_view_stats );

	remove_role( 'bp_manage_plugins' );
	add_role('bp_manage_plugins', __('Manage Plugins'), $caps_manage_plugins );

	remove_role( 'bp_manage_users' );
	add_role('bp_manage_users', __('Manage Users'), $caps_manage_users );

	remove_role( 'bp_page_editor' );
	add_role('bp_page_editor', __('Page Editor'), $caps_page_editor );

	remove_role( 'bp_page_author' );
	add_role('bp_page_author', __('Page Author'), $caps_page_author );

	remove_role( 'bp_post_editor' );
	add_role('bp_post_editor', __('Post Editor'), $caps_post_editor );

	remove_role( 'bp_post_author' );
	add_role('bp_post_author', __('Post Author'), $caps_post_author );

	remove_role( 'bp_subscriber' );
	add_role('bp_subscriber', __('Subscriber'), $caps_subscriber );
}


//add_action('init', 'battleplan_getAndDisplayUserRoles');
function battleplan_getAndDisplayUserRoles() {
	$caps = get_option('wp_user_roles') ? get_option('wp_user_roles') : array();
	print_r( $caps );
}

// Hide battleplanweb from any other admin user
add_action('pre_user_query','battleplan_pre_user_query');
function battleplan_pre_user_query($user_search) {
	if (_USER_LOGIN != 'battleplanweb') :
    	global $wpdb;
    	$user_search->query_where = str_replace('WHERE 1=1', "WHERE 1=1 AND {$wpdb->users}.user_login != 'battleplanweb'",$user_search->query_where);
	endif;
}

// Hide certain plug-ins from other admin users
add_action('pre_current_active_plugins', 'battleplan_plugin_hide');
function battleplan_plugin_hide() {
  	if (_USER_LOGIN != 'battleplanweb') :
		global $wp_list_table;
		$hide = array('admin-column-pro/admin-columns-pro.php', 'git-updater/git-updater.php', 'git-updater/github-updater.php', 'git-updater-pro/git-updater-pro.php');
		$wp_list_table->items = array_diff_key( $wp_list_table->items, array_flip( $hide ) );
	endif;
}

/*--------------------------------------------------------------
# Custom Hooks
--------------------------------------------------------------*/
function bp_loader() { do_action('bp_loader'); }
function bp_meta_tags() { do_action('bp_meta_tags'); }
function bp_google_tag_manager() { do_action('bp_google_tag_manager'); }
function bp_mobile_menu_bar_items() { do_action('bp_mobile_menu_bar_items'); }
function bp_mobile_menu_bar_scroll() { do_action('bp_mobile_menu_bar_scroll'); }
function bp_mobile_menu_bar_phone() { do_action('bp_mobile_menu_bar_phone'); }
function bp_mobile_menu_bar_middle() { do_action('bp_mobile_menu_bar_middle'); }
function bp_mobile_menu_bar_contact() { do_action('bp_mobile_menu_bar_contact'); }
function bp_mobile_menu_bar_activate() { do_action('bp_mobile_menu_bar_activate'); }
function bp_before_page() { do_action('bp_before_page'); }
function bp_before_masthead() { do_action('bp_before_masthead'); }
function bp_masthead() { do_action('bp_masthead'); }
function bp_open_banner() { do_action('bp_open_banner'); }
function bp_after_masthead() { do_action('bp_after_masthead'); }
function bp_wrapper_top() { do_action('bp_wrapper_top'); }
function bp_before_wrapper_content() { do_action('bp_before_wrapper_content'); }
function bp_after_wrapper_content() { do_action('bp_after_wrapper_content'); }
function bp_before_main_content() { do_action('bp_before_main_content'); }
function bp_after_main_content() { do_action('bp_after_main_content'); }
function bp_before_site_main_inner() { do_action('bp_before_site_main_inner'); }
function bp_after_site_main_inner() { do_action('bp_after_site_main_inner'); }
function bp_before_the_content() { do_action('bp_before_the_content'); }
function bp_after_the_content() { do_action('bp_after_the_content'); }
function bp_before_sidebar_inner() { do_action('bp_before_sidebar_inner'); }
function bp_after_sidebar_inner() { do_action('bp_after_sidebar_inner'); }
function bp_before_sidebar_widgets() { do_action('bp_before_sidebar_widgets'); }
function bp_after_sidebar_widgets() { do_action('bp_after_sidebar_widgets'); }
function bp_before_colophon() { do_action('bp_before_colophon'); }
function bp_footer_left() { return apply_filters('bp_footer_left', ''); }
function bp_footer_right() { return apply_filters('bp_footer_right', ''); }
function bp_after_colophon() { do_action('bp_after_colophon'); }

/*--------------------------------------------------------------
# Custom Actions
--------------------------------------------------------------*/

// Install Google Global Site Tags
add_action('bp_google_tag_manager', 'battleplan_load_tag_manager');
function battleplan_load_tag_manager() {

	// ❌ Block invalid execution contexts
	if (
		is_admin() ||
		wp_doing_ajax() ||
		wp_doing_cron() ||
		( defined('REST_REQUEST') && REST_REQUEST ) ||
		isset($_SERVER['REQUEST_URI']) && preg_match('#sitemap(_index)?\.xml|/feed/#i', $_SERVER['REQUEST_URI'])
	) {
		return;
	}

	$customer_info = customer_info();

	// No tags (or the battleplanweb dev login, which blanks analytics + Clarity below) does NOT
	// return early: the bootstrapper still prints so the geo call sets the user-country cookie.
	// bp_spam_check() treats a message-less form with no US cookie as spam — so without the
	// cookie, every RSVP/booking-style form (no message field) silently spam-routed.
	if ( empty($customer_info['google-tags']) || !is_array($customer_info['google-tags']) ) {
		$customer_info['google-tags'] = [];
	}

	$is_dev = ( defined('_USER_LOGIN') && _USER_LOGIN === 'battleplanweb' );

	$buildTags   = '';
	$events      = [];
	$analytics_id = '';
	$ads_id       = '';
	$clarity_id   = '';

	foreach ( $customer_info['google-tags'] as $gtag => $value ) {

		if ( $gtag === 'analytics' && !$is_dev ) {
			$analytics_id = esc_js($value);
			$buildTags  .= "gtag('config','{$analytics_id}');";
		}

		elseif ( $gtag === 'clarity' && !$is_dev ) {
			$clarity_id = esc_js($value);
		}

		elseif ( $gtag === 'ads' ) {
			$ads_id = esc_js($value);
			$buildTags .= "gtag('config','{$ads_id}');";
		}

		elseif ( $gtag === 'event' && is_array($value) ) {
			$events[] = $value;
		}
	}

	// Clarity ID now lives in customer_info['clarity-tags']['id']; the google-tags loop above still
	// picks up the legacy ['google-tags']['clarity'] location so sites mid-rollout keep tracking.
	if ( !$is_dev && empty($clarity_id) && ! empty($customer_info['clarity-tags']['id']) ) {
		$clarity_id = esc_js($customer_info['clarity-tags']['id']);
	}

	foreach ( $events as $event ) {

		if ( count($event) !== 2 ) {
			continue;
		}

		[ $event_label, $event_tag ] = $event;

		if ( $event_label === 'phone_conversion_number' && $ads_id ) {

			$phone_number =
				($customer_info['area-before'] ?? '') .
				($customer_info['area'] ?? '') .
				($customer_info['area-after'] ?? '') .
				($customer_info['phone'] ?? '');

			$phone_number = esc_js($phone_number);
			$event_tag    = esc_js($event_tag);

			$buildTags .= "gtag('config','{$ads_id}/{$event_tag}',{phone_conversion_number:'{$phone_number}'});";
		}
	}

	// Google Ads lead-form conversion: 'form-conversion' => 'LABEL' (the part after "AW-xxx/" in
	// Google's event snippet). Fires only on bp:form:sent — script-forms.js dispatches that after the
	// server accepts the submission, so clicks, validation errors and failed sends never count.
	// Skipped for the battleplanweb login so test submissions don't land in the client's Ads account.
	if ( $ads_id && !$is_dev && !empty($customer_info['google-tags']['form-conversion']) ) {
		$form_send_to = esc_js( $ads_id . '/' . $customer_info['google-tags']['form-conversion'] );
		$buildTags   .= "document.addEventListener('bp:form:sent',function(){gtag('event','conversion',{send_to:'{$form_send_to}'});});";
	}

	$nonce = esc_attr(_BP_NONCE);
	// Pre-WP endpoint: reads Cloudflare headers WITHOUT booting WordPress, so it
	// answers in ~tens of ms instead of ~1s (keeps it off the critical request chain).
	$rest  = esc_url( get_template_directory_uri() . '/_prewp/geo.php' );

	// Tracking is injected by a cache-safe JS bootstrapper rather than printed
	// directly. The HTML below is identical for every anonymous visitor (so it
	// EverCaches cleanly); a per-request call to the pre-WP _prewp/geo.php endpoint
	// (Cloudflare location headers, uncached) then decides whether to actually load GA4 +
	// Clarity. US — or unknown, fail-open — loads tracking; non-US never does.
	// The gtag config queue is built up front so event ordering stays correct;
	// only the senders (gtag.js + Clarity) are gated. The same call sets the
	// user-country / user-city / user-region cookies for the form country-block
	// and "serving your city" personalization, replacing the old ipapi.co fetch.
	echo <<<HTML
<script nonce="{$nonce}">
window.dataLayer = window.dataLayer || [];
function gtag(){dataLayer.push(arguments);}
gtag("js", new Date());
{$buildTags}
(function(){
	// gtag.js loads under the GA4 id, or the Ads id on an Ads-only site — either one serves every
	// configured destination.
	var GA_ID = "{$analytics_id}" || "{$ads_id}", CLARITY_ID = "{$clarity_id}";

	function setGeo(n, v){
		if (!v) return;
		var c = n + "=" + encodeURIComponent(v) + "; path=/; SameSite=Strict";
		if (location.protocol === "https:") c += "; Secure";
		document.cookie = c;
	}
	function readGeo(n){
		var m = document.cookie.split("; ").find(function(x){ return x.indexOf(n + "=") === 0; });
		return m ? decodeURIComponent(m.substring(n.length + 1)) : "";
	}
	function loadGtag(){
		if (!GA_ID) return;
		var s = document.createElement("script");
		s.async = true;
		s.src = "https://www.googletagmanager.com/gtag/js?id=" + GA_ID;
		document.head.appendChild(s);
	}
	function loadClarity(){
		if (!CLARITY_ID) return;
		(function(c,l,a,r,i,t,y){
			c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};
			t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;
			y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);
		})(window, document, "clarity", "script", CLARITY_ID);
	}
	var booted = false;
	function loadTracking(){ if (booted) return; booted = true; loadGtag(); loadClarity(); }
	function boot(){
		// Defer the heavy GTM + Clarity scripts off the LCP critical path: load them on the
		// visitor's FIRST interaction, or a 3s fallback — whichever comes first. The dataLayer +
		// gtag config queue above already ran, so ordering/attribution is preserved; we only delay
		// the 160KB script fetch+eval. Fires exactly ONCE (booted guard), and the timer guarantees
		// no-interaction (bounce) visitors are still counted — the classic deferral pitfall.
		var evs = ["pointerdown", "keydown", "touchstart", "scroll"];
		function go(){ evs.forEach(function(e){ window.removeEventListener(e, go); }); loadTracking(); }
		evs.forEach(function(e){ window.addEventListener(e, go, { passive: true }); });
		setTimeout(go, 3000);
	}

	// Returning visitor this session — geo already decided, skip the fetch
	var known = readGeo("user-country");
	if (known) { if (known === "United States") boot(); return; }

	// First visit — ask the framework geo endpoint (Cloudflare headers, uncached)
	fetch("{$rest}", { credentials: "omit" })
		.then(function(r){ return r.json(); })
		.then(function(d){
			d = d || {};
			var cc = d.country || "";
			setGeo("user-country", cc === "US" ? "United States" : cc);
			setGeo("user-city", d.city || "");
			setGeo("user-region", d.region || "");
			if (!cc || cc === "US") boot();   // fail OPEN on unknown
		})
		.catch(function(){ boot(); });        // network failure → fail OPEN
})();
</script>
HTML;
}

/*--------------------------------------------------------------
# Microsoft Clarity plugin -- suppress its front-end tag (Option B)
--------------------------------------------------------------*/
// When OUR bootstrapper is handling Clarity (a 'clarity' id is set in google-tags), stop the
// Microsoft Clarity plugin from ALSO printing its own tag on the front end. The plugin injects
// inline on wp_head only when get_option('clarity_project_id') is non-empty, so we blank that
// value on front-end requests -- which avoids a DOUBLE Clarity tag AND stops the plugin's
// ungated tag from bypassing our US gate. It is blanked for EVERY front-end visitor (not just
// non-US): the page must never contain the plugin tag, and the bootstrapper does the per-visitor
// US gating client-side -- doing it "only for non-US" in PHP would get baked into the EverCache.
// is_admin() requests keep the real value, so the plugin's in-admin dashboard
// (admin.php?page=microsoft-clarity) still loads normally.
add_filter('option_clarity_project_id', function($value) {
	if ( is_admin() ) return $value;
	$info = function_exists('customer_info') ? customer_info() : [];
	$ours = $info['clarity-tags']['id'] ?? $info['google-tags']['clarity'] ?? '';   // new location, legacy fallback
	return $ours ? '' : $value;   // suppress plugin tag only where the bootstrapper injects Clarity
});

/*--------------------------------------------------------------
# Visitor Geo Endpoint (Cloudflare location headers)
--------------------------------------------------------------*/
// Returns the current visitor's country/city/region/zip from Cloudflare's
// request headers as UNCACHED JSON, so the tracking bootstrapper (and, via the
// cookies it sets, the form country-block) get per-request geo even though the
// page HTML itself is EverCached. CF-IPCountry is always present on Cloudflare;
// city/region/zip require Managed Transforms -> "Add visitor location headers"
// to be enabled on the zone (run the bulk-enable script across all zones).
add_action('rest_api_init', function() {
	register_rest_route('bp/v1', '/geo', [
		'methods'             => 'GET',
		'callback'            => 'bp_rest_geo',
		'permission_callback' => '__return_true',
	]);
});

function bp_rest_geo( WP_REST_Request $request ) {
	nocache_headers();

	// Single source of truth: the pre-WP endpoint file defines bp_prewp_geo_data().
	// Requiring it here (ABSPATH is defined, so it will NOT self-emit) keeps the WP REST
	// route /wp-json/bp/v1/geo working for back-compat without duplicating the logic.
	require_once get_template_directory() . '/_prewp/geo.php';

	$geo = function_exists('bp_prewp_geo_data')
		? bp_prewp_geo_data()
		: [ 'country' => '', 'city' => '', 'region' => '', 'zip' => '' ];

	$resp = new WP_REST_Response( $geo );
	$resp->header('Cache-Control', 'private, no-store, max-age=0');
	return $resp;
}

// Build and display desktop navigation menu
function buildNavMenu( $pos ) {
	$printMenu = '<nav id="desktop-navigation" class="main-navigation menu-strip" aria-label="Main Menu">';
	$printMenu .= wp_nav_menu ( array ( 'echo' => false, 'container' => 'div', 'container_class' => 'flex', 'menu_id' => $pos.'-menu', 'menu_class' => 'menu main-menu', 'theme_location' => $pos.'-menu', 'walker' => new Aria_Walker_Nav_Menu(), ) );
	$printMenu .= '</nav>';

	return $printMenu;
}

function placeNavMenu() {
	echo buildNavMenu( 'manual' );
}

add_shortcode( 'get-menu', 'returnNavMenu' );
function returnNavMenu() {
	return buildNavMenu( 'manual' );
}

// Footer Menu — a lean <ul> of the primary menu, for footer "Quick Links" columns.
// No walker, no container: just <ul class="footer-menu"><li><a>. Keeps a footer
// column in sync with Appearance → Menus instead of hand-listing the pages.
//   [footer-menu]                        top-level items of the primary menu
//   [footer-menu location="footer-menu"] pull from a specific registered location
//   [footer-menu depth="2"]              include sub-items (default 1)
//   [footer-menu class="two-col"]        extra class(es) on the <ul>
add_shortcode( 'footer-menu', 'battleplan_footerMenu' );
function battleplan_footerMenu( $atts ) {
	$a = shortcode_atts( array( 'location'=>'', 'depth'=>'1', 'class'=>'' ), $atts );

	$args = array(
		'echo'        => false,
		'container'   => false,
		'menu_class'  => trim( 'footer-menu '.esc_attr($a['class']) ),
		'depth'       => max( 1, (int) $a['depth'] ),
		'fallback_cb' => false,
	);

	// A named location is a preference, not a hard requirement — if nothing is
	// assigned there, auto-detect rather than silently rendering nothing.
	$location = esc_attr($a['location']);
	if ( $location !== '' && !has_nav_menu( $location ) ) $location = '';

	if ( $location === '' ) {
		// 1. The primary menu, resolved exactly the way header.php does (last assigned wins).
		foreach ( array( 'header-menu', 'top-menu', 'widget-menu' ) as $loc ) {
			if ( has_nav_menu( $loc ) ) $location = $loc;
		}
		// 2. Sites that place their nav with [get-menu] only assign Manual Menu.
		if ( $location === '' && has_nav_menu( 'manual-menu' ) ) $location = 'manual-menu';
		// 3. Any other assigned location. footer-menu goes last: the documented default
		//    is the MAIN menu, and location="footer-menu" is the explicit opt-in.
		if ( $location === '' ) {
			$assigned = array_filter( (array) get_nav_menu_locations() );
			unset( $assigned['footer-menu'] );
			if ( $assigned )                        $location = key( $assigned );
			elseif ( has_nav_menu( 'footer-menu' ) ) $location = 'footer-menu';
		}
	}

	if ( $location !== '' ) {
		$args['theme_location'] = $location;
	} else {
		// 4. No location assigned anywhere — use the first menu that actually has items,
		//    so a site whose menu was built but never assigned still fills the column.
		$menu = null;
		foreach ( (array) wp_get_nav_menus() as $m ) {
			if ( !empty($m->count) ) { $menu = $m; break; }
		}
		if ( !$menu ) return '';
		$args['menu'] = $menu->term_id;
	}

	$out = wp_nav_menu( $args );

	return is_string($out) ? $out : '';
}

// Display Mobile Menu Bar Item - Scroll
add_action('bp_mobile_menu_bar_scroll', 'battleplan_mobile_menu_bar_scroll', 20);
function battleplan_mobile_menu_bar_scroll() {
	$scroll = '<a class="scroll-top" href="#page"><div class="mm-bar-btn mm-bar-scroll scroll-to-top-btn" aria-hidden="true">[get-icon type="chevron-up"]</div><span class="sr-only">Scroll To Top</span></a>';

	echo do_shortcode($scroll);
}

// Display Mobile Menu Bar Item - Phone
add_action('bp_mobile_menu_bar_phone', 'battleplan_mobile_menu_bar_phone', 20);
function battleplan_mobile_menu_bar_phone() {
	echo do_shortcode('[get-biz info="mm-bar-phone"]');
}

// Display Mobile Menu Bar Item - Contact
add_action('bp_mobile_menu_bar_contact', 'battleplan_mobile_menu_bar_contact', 20);
function battleplan_mobile_menu_bar_contact() {
	// Which form this opens is resolved centrally (bp_primary_form_config, functions-global.php),
	// so a site that declared its own form as the primary one gets THAT form here.
	$cfg = bp_primary_form_config();
	if ($cfg['type'] === 'none') {
		echo '<div class="mm-bar-btn mm-bar-empty"></div>';
		return;
	}
	$type = ($cfg['type'] === 'quote') ? 'quote' : 'contact';
	$email = '<div class="mm-bar-btn mm-bar-'.$type.' modal-btn"><div class="email-btn" aria-hidden="true">[get-icon type="email"]</div><div class="email2-btn" aria-hidden="true">[get-icon type="paper-plane"]</div><span class="sr-only">Contact Us</span></div>';
	echo do_shortcode($email);
}

// Display Request Quote Modal
add_action('bp_before_page', 'battleplan_request_quote_modal', 20);
function battleplan_request_quote_modal() {
	// The form behind the mobile bar's email button and every .modal-btn on the
	// site. See bp_primary_form_config() in functions-global.php for how a site
	// declares its own form as the replacement.
	$cfg = bp_primary_form_config();
	if ($cfg['type'] === 'none' || $cfg['shortcode'] === '') return;

	echo do_shortcode('[lock name="request-quote-modal" style="lock" position="modal" show="always" btn-activated="yes"][layout]<h3>'.$cfg['title'].'</h3>'.$cfg['shortcode'].'[/layout][/lock]');
}

// Display Mobile Menu Bar Item - Activate
add_action('bp_mobile_menu_bar_activate', 'battleplan_mobile_menu_bar_activate');
function battleplan_mobile_menu_bar_activate() {
	echo '<div class="mm-bar-btn mm-bar-activate activate-btn"><div></div><div></div><div></div></div> ';
}

// Display locked site-message
add_action('bp_before_page', 'battleplan_printSiteMessage', 20);
function battleplan_printSiteMessage() {
	echo do_shortcode('[get-element slug="site-message"]');
}

// Display the site header
add_action('bp_masthead', 'battleplan_printHeader', 20);
function battleplan_printHeader() {
	$printHeader = '<header id="masthead" aria-label="header">';
	if ( has_nav_menu( 'top-menu' ) ) $printHeader .= buildNavMenu( 'top' );
	$printHeader .= do_shortcode('[get-element slug="site-header"]');
	if ( has_nav_menu( 'header-menu' ) ) $printHeader .= buildNavMenu( 'header' );
	$printHeader .= '</header><!-- #masthead -->';

	echo $printHeader;
}

// Display the "we're open" banner on desktop
add_action('bp_before_masthead', 'battleplan_printOpenBanner', 30);
function battleplan_printOpenBanner() {
	// No is_mobile() here — that would make the markup device-dependent (see is_mobile()). Mobile is
	// handled twice over in CSS already: the banner sits off-screen until script-desktop adds
	// .reveal-open (which never runs on mobile), and `.screen-mobile .currently-open-banner` is
	// display:none in style.css.
	echo is_biz_open() ? '<div class="currently-open-banner"><p>Call Us Now...<br>We\'re Open!</p></div>' : '';
}

/**
 * Hide the queried page's Page Top / Page Bottom blocks for the rest of this request.
 *
 * A template that renders at the site root with a query argument (the store checkout and
 * thank-you pages, for one) inherits the front page as its queried object, so the front
 * page's own hero and closing sections print above and below it and the whole thing reads
 * as the home page. Such a template calls this before get_header().
 *
 * It filters the meta rather than unhooking the renderers, so a child theme that prints
 * the blocks itself — or footer.php, which prints #wrapper-bottom inline with no hook of
 * its own — is covered too.
 */
function bp_hide_page_blocks(): void {
	if ( ! empty( $GLOBALS['bp_hide_page_blocks'] ) ) return;
	$GLOBALS['bp_hide_page_blocks'] = true;
	add_filter( 'get_post_metadata', 'bp_hide_page_blocks_meta', 10, 3 );
}
function bp_hide_page_blocks_meta( $value, $object_id, $meta_key ) {
	// [ '' ] short-circuits get_post_meta() to an empty string for either block.
	return in_array( $meta_key, [ 'page-top_text', 'page-bottom_text' ], true ) ? [ '' ] : $value;
}

/*
 * Header image (set from Site Pulse: Events, Website posts and other post types; not pages). The image
 * is written INTO Page Top as a [parallax] block, so it shows and can be edited in wp-admin like any
 * hero, and #wrapper-top prints Page Top as always. The block is the one named "header-image".
 * One meta key for every post type; events saved before it was shared used _bp_event_header.
 */
function bp_header_image_id( int $post_id ): int {
	$id = (int) get_post_meta( $post_id, '_bp_header_image', true ) ?: (int) get_post_meta( $post_id, '_bp_event_header', true );
	return $id && wp_attachment_is_image( $id ) ? $id : 0;
}

/**
 * The header image as a [parallax] block for Page Top, sized from the image itself (uploads are capped
 * at 1920px). '' when the post has none. A site sets its own defaults with the
 * bp_header_image_parallax_atts filter (height, pos-x, pos-x-mobile, top-y / bottom-y drift, padding).
 */
function bp_header_image_parallax( WP_Post $post ): string {
	$hid = bp_header_image_id( (int) $post->ID );
	$src = $hid ? wp_get_attachment_image_src( $hid, 'full' ) : false;
	if ( ! $src ) return '';
	$atts = (array) apply_filters( 'bp_header_image_parallax_atts', [
		'name'     => 'header-image',
		'width'    => 'stretch',
		'image'    => wp_make_link_relative( (string) $src[0] ),
		'img-w'    => (int) $src[1],
		'img-h'    => (int) $src[2],
		'height'   => '600',
		'padding'  => '60',
		'pos-x'    => '50%',
		'top-y'    => '120',
		'bottom-y' => '-120',
	], $post, $hid );
	$atts['name'] = 'header-image';   // how the block is found again; not filterable
	$attr = '';
	foreach ( $atts as $k => $v ) {
		if ( $v === '' || $v === null ) continue;
		$attr .= ' ' . sanitize_key( $k ) . '="' . esc_attr( (string) $v ) . '"';
	}
	return "[parallax$attr]\n [layout][col]\n [/col] [/layout]\n[/parallax]";
}

/** Set (or clear, with 0) a post's header image. Page Top changes only when the image does. */
function bp_set_header_image( int $post_id, int $attachment_id ): void {
	$was = bp_header_image_id( $post_id );
	delete_post_meta( $post_id, '_bp_event_header' );
	if ( $attachment_id ) {
		if ( ! (int) get_post_field( 'post_parent', $attachment_id ) ) wp_update_post( [ 'ID' => $attachment_id, 'post_parent' => $post_id ] );
		update_post_meta( $post_id, '_bp_header_image', $attachment_id );
	} else {
		delete_post_meta( $post_id, '_bp_header_image' );
	}
	if ( $was !== $attachment_id ) bp_header_image_sync_page_top( $post_id );
}

/**
 * Put the header image's [parallax] block into Page Top (ahead of anything already there), swap the
 * image in it, or take it out. When the block is already there only image / img-w / img-h change, so
 * anything adjusted in wp-admin (height, pos-x, drift) stays as it was.
 */
function bp_header_image_sync_page_top( int $post_id ): void {
	$post = get_post( $post_id );
	if ( ! $post || $post->post_type === 'page' ) return;
	$top = (string) get_post_meta( $post_id, 'page-top_text', true );
	$re  = '#\[parallax\b[^\]]*\bname="header-image"[^\]]*\].*?\[/parallax\]\s*#s';
	$hid = bp_header_image_id( $post_id );

	if ( preg_match( $re, $top, $m ) ) {
		if ( ! $hid ) {
			$new = preg_replace( $re, '', $top, 1 );
		} else {
			$src   = wp_get_attachment_image_src( $hid, 'full' );
			$block = $m[0];
			foreach ( [ 'image' => wp_make_link_relative( (string) $src[0] ), 'img-w' => (int) $src[1], 'img-h' => (int) $src[2] ] as $k => $v ) {
				$block = preg_replace( '/(\s' . preg_quote( $k, '/' ) . '=")[^"]*(")/', '${1}' . esc_attr( (string) $v ) . '${2}', $block, 1 );
			}
			$new = str_replace( $m[0], $block, $top );
		}
	} else {
		if ( ! $hid ) return;
		$new = bp_header_image_parallax( $post ) . ( trim( $top ) !== '' ? "\n\n" . $top : '' );
	}
	update_post_meta( $post_id, 'page-top_text', wp_slash( trim( $new ) ) );
}

// Once: posts given a header image before it was written into Page Top get the block there now.
add_action( 'init', 'bp_header_image_page_top_migrate', 50 );
function bp_header_image_page_top_migrate(): void {
	if ( get_option( 'bp_header_image_page_top' ) ) return;
	update_option( 'bp_header_image_page_top', 1, false );
	// Straight from postmeta: get_posts() would skip any post type not registered yet at this point.
	global $wpdb;
	$ids = $wpdb->get_col( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_bp_header_image', '_bp_event_header')" );
	foreach ( $ids as $id ) bp_header_image_sync_page_top( (int) $id );
}

// Display #wrapper-top
add_action('bp_wrapper_top', 'battleplan_printWrapperTop', 20);
function battleplan_printWrapperTop() {
	$current_page = sanitize_post( $GLOBALS['wp_the_query']->get_queried_object() );
	if ( ! $current_page ) return;
	$textarea = get_post_meta( $current_page->ID, 'page-top_text', true );
 	if ( $textarea != "" ) echo "<section id='wrapper-top'>".apply_filters('the_content', $textarea)."</section><!-- #wrapper-top -->";
}

// Display bp_footer_left
add_filter('bp_footer_left', 'battleplan_printFooterLeft', 20, 1);
function battleplan_printFooterLeft($out) {
	return $out.battleplan_footer_social_box();
}

// Display bp_footer_right
add_filter('bp_footer_right', 'battleplan_printFooterRight', 20, 1);
function battleplan_printFooterRight($out) {
	$customer_info = customer_info();
	$printRight = '';

	$icon = battleplan_fetch_site_icon();
	if ( !empty($icon['name']) ) {
		$iconImg  = '<img src="'.esc_url('/wp-content/uploads/'.$icon['name']).'"'.($icon['wh'] ?? '').' alt="'.esc_attr($customer_info['name'] ?? '').'" loading="lazy" />';
		$printRight .= apply_filters('bp_footer_icon', '<div class="block block-image site-icon span-2">'.$iconImg.'</div>', $customer_info, $icon);
	}

	$printRight .= '<div class="block block-text span-10">';

	$printRight .= apply_filters('bp_footer_nav', '', $customer_info);
	$printRight .= apply_filters('bp_footer_misc2', '', $customer_info);

	$printRight .= '<div class="site-info-copyright">';
	$printRight .= apply_filters('bp_footer_copyright', '', $customer_info);
	$printRight .= apply_filters('bp_footer_name', '', $customer_info);
	$printRight .= apply_filters('bp_footer_rights_reserved', '', $customer_info);
	$printRight .= '</div>';

	$printRight .= apply_filters('bp_footer_address', '', $customer_info);

	$printRight .= '<div class="site-info-links">';
	$printRight .= apply_filters('bp_footer_license', '', $customer_info);
	$printRight .= apply_filters('bp_footer_privacy', '', $customer_info);
	$printRight .= apply_filters('bp_footer_terms', '', $customer_info);
	$printRight .= apply_filters('bp_footer_areas', '', $customer_info);
	$printRight .= '</div>';

	$printRight .= apply_filters('bp_footer_battleplan', '', $customer_info);

	$printRight .= '</div>';

	return $out.$printRight;
}

add_filter('bp_footer_nav', function($out, $customer_info) {
	return wp_nav_menu( array( 'theme_location' => 'footer-menu', 'container' => 'div', 'container_id' => 'footer-navigation', 'container_class' => 'secondary-navigation', 'menu_id' => 'footer-menu', 'menu_class' => 'menu secondary-menu', 'fallback_cb' => 'false', 'echo' => false ) );
}, 10, 2);

add_filter('bp_footer_misc2', function($out, $customer_info) {
	if ( isset($customer_info['misc2']) )
		return "<div class='site-info-misc2'>".esc_html($customer_info['misc2'])."</div>";
}, 10, 2);

add_filter('bp_footer_copyright', function($out, $customer_info) {
	$c = date('Y');

	if ( !empty($customer_info['year']) ) {
		$y = (int) $customer_info['year'];
		$printDate = ($y === (int) $c) ? $c : $y . '-' . $c;
	} else {
		$printDate = $c;
	}
	return '© ' . esc_html($printDate) . ' ';
}, 10, 2);


add_filter('bp_footer_name', function($out, $customer_info) {
	if (!empty($customer_info['name']))
		return esc_html($customer_info['name']);
}, 10, 2);

add_filter('bp_footer_rights_reserved', function($out, $customer_info) {
	$buildLine = ' • All Rights Reserved';

	if ( strlen($customer_info['street'] ?? '') < 5 && empty($customer_info['city']) && empty($customer_info['region']) )
		$buildLine .= apply_filters('bp_footer_phone', '', $customer_info);

	return $buildLine;
}, 10, 2);

add_filter('bp_footer_address', function($out, $customer_info) {
	$placeIDs   = $customer_info['pid'] ?? null;
	if ( ! is_array($placeIDs) ) $placeIDs = array($placeIDs);   // not (array): a site with no pid still gets its own address
	$googleInfo = get_option('bp_gbp_update') ?: array();
	$buildAddress = '';

	// The first location is the business itself (customer_info); any others come from their GBP data
	foreach ( array_values($placeIDs) as $i => $placeID ) {
		$google_info = $i === 0 ? customer_info() : ( $googleInfo[$placeID] ?? null );
		if ( ! is_array($google_info) ) continue;

		$locationContent  = apply_filters('bp_footer_street', '', $google_info);
		$locationContent .= apply_filters('bp_footer_city_state_zip', '', $google_info);
		if ( $locationContent )
			$locationContent .= apply_filters('bp_footer_phone', '', $google_info);

		$buildAddress .= $locationContent;
	};

	if ( !$buildAddress ) return $out;
	return '<div class="site-info-address">' . $buildAddress . '</div>';
}, 10, 2);

add_filter('bp_footer_street', function($out, $google_info) {
	if ( strlen($google_info['street'] ?? '') > 5 && !empty($google_info['city']) )
		return trim($google_info['street']).", ";
}, 10, 2);

add_filter('bp_footer_city_state_zip', function($out, $google_info) {
	if ( !empty($google_info['city']) ) return $google_info['city'].", ".($google_info['state-abbr'] ?? '')." ".($google_info['zip'] ?? '');
	if ( !empty($google_info['region']) ) return $google_info['region'];
}, 10, 2);

add_filter('bp_footer_phone', function($out, $google_info) {
	$area  = esc_html($google_info['area'] ?? '');
	$phone = esc_html($google_info['phone'] ?? '');
	if ( trim($phone) === '' ) return '';   // no phone set: no bullet, no empty "()" link
	$label = !empty($google_info['phone-format']) ? esc_html($google_info['phone-format']) : '('.$area.') '.$phone;
	return " • <a href = 'tel:".$area."-".$phone."'>".$label."</a>";
}, 10, 2);

add_filter('bp_footer_license', function($out, $customer_info) {
	if (!empty($customer_info['license']))
		return "License {$customer_info['license']} • ";
}, 10, 2);

add_filter('bp_footer_privacy', function($out, $customer_info) {
	if ($pg = get_page_by_path('privacy-policy', OBJECT, 'universal'))
		return '<a href="'.get_permalink($pg->ID).'">Privacy Policy</a>';
}, 10, 2);

add_filter('bp_footer_terms', function($out, $customer_info) {
	if ($pg = get_page_by_path('terms-conditions', OBJECT, 'universal'))
		return ' • <a href="'.get_permalink($pg->ID).'">Terms & Conditions</a>';
}, 10, 2);

add_filter('bp_footer_areas', function($out, $customer_info) {
	// Only meaningful with jobsite_geo: the page exists to route crawlers to the
	// /service/{service--city-st}/ pages. Without that module there are no jobsite
	// pages to link to, so the footer link led somewhere with nothing on it.
	if ( ! bp_module_on( get_option('jobsite_geo') ) ) return $out;

	if ($pg = get_page_by_path('areas-we-serve', OBJECT, 'universal'))
		return ' • <a href="'.get_permalink($pg->ID).'">Areas We Serve</a>';
}, 10, 2);

add_filter('bp_footer_battleplan', function($out, $customer_info) {
	return '<div class="site-info-battleplan">Website developed & maintained by <a href="https://bp-webdev.com" target="_blank" rel="noreferrer">Battle Plan Web Design</a></div>';
}, 10, 2);


// Filter site HTML before rendering - basic search / replace for sitewite corrections
add_filter('final_output', function($content) {
	if ( is_admin() ) return $content;

	return str_replace(
		['<i class="fas fa-phone-alt" aria-hidden="true"></i>', '<i class="fas fa-phone" aria-hidden="true"></i>', 'sizes="auto, (max-width'],
		['<span class="icon phone"></span>', '<span class="icon phone"></span>', 'sizes="(max-width'],    // sizes: 1/20/25 necessary to maintain validation
		$content
	);
});