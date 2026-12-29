<?php
/* Battle Plan Web Design — Delay third-party widgets
 *
 * Chat bubbles, pixels and review widgets download a lot of JavaScript the visitor doesn't need while the
 * page is loading, and PageSpeed flags them ("lazy load third-party resources"). Matching scripts are
 * disarmed in the final HTML (type="bp/delay") and re-armed, in page order and in their original spot,
 * on the visitor's first scroll / tap / mouse move / key, or 4s after the page finishes loading, whichever
 * comes first. So the widget always shows, it just never competes with the page itself. Site files need
 * no change: tags in functions-site.php stay exactly as pasted.
 *
 *  - bp_delay_script_hosts():  <script src="…"> tags, matched by host (or host + path prefix)
 *  - bp_delay_inline_markers(): inline <script>…</script> loaders, matched by text inside the code
 *
 * Never add:
 *  - analytics / tag managers / call tracking (GTM, GA, CallRail, ServiceTitan DNI): early bounces go uncounted, wrong numbers show
 *  - booking buttons, forms that render on load, payments, maps, captcha, page content (Momence schedule): blank or dead on early click
 */

if ( ! defined( 'ABSPATH' ) ) exit;

function bp_delay_script_hosts() {
	return [
		'connect.podium.com',                         // Podium chat
		'widgets.leadconnectorhq.com',                // GoHighLevel chat
		'chat.housecallpro.com',                      // Housecall Pro chat bubble (not their booking button)
		'nowl.ink',                                   // Zyratalk chat
		'embed.tawk.to',                              // Tawk.to
		'widget.intercom.io',                         // Intercom
		'code.tidio.co',                              // Tidio
		'js.driftt.com',                              // Drift
		'static.klaviyo.com',                         // Klaviyo pop-ups / signup forms
		's3.amazonaws.com/downloads.mailchimp.com/',  // Mailchimp mc-validate.js (only needed on submit)
		'connect.facebook.net',                       // Facebook pixel / SDK, if ever pasted as a src tag
		'app.realworklabs.com',                       // RealWork Labs, if ever pasted as a src tag
	];
}

function bp_delay_inline_markers() {
	return [
		'connect.facebook.net/en_US/fbevents.js',     // Facebook pixel snippet (defines fbq + loads fbevents.js)
		'app.realworklabs.com/static/plugin/loader',  // RealWork Labs loader snippet
	];
}

/* ---- Site Pulse: no website widgets at all ----
 * Site Pulse is a back-end work app that happens to run inside the client's theme, so whatever a site
 * pastes into its footer (Podium, other chat bubbles, pixels, review/booking widgets, visitor trackers)
 * came along with it. On a Site Pulse page those tags are taken out of the HTML entirely, not delayed:
 * staff should never see a chat bubble, and their clicks should never count as website visitors.
 * The framework's own GA4/Clarity bootstrap is not touched (it is inline JS that loads gtag itself).
 * Same matching as the delay lists: hosts (or host + path prefix) for src/href, text markers for inline code.
 */
function bp_site_pulse_blocked_hosts() {
	return array_merge( bp_delay_script_hosts(), [
		'www.googletagmanager.com/gtm.js',            // a site's own GTM container (not the framework's gtag.js)
		'www.googletagmanager.com/ns.html',           // ...and its <noscript> iframe
		'www.facebook.com/tr',                        // Facebook pixel <noscript> image
		'go.servicetitan.com',                        // ServiceTitan DNI (swaps phone numbers)
		'embed.scheduler.servicetitan.com',           // ServiceTitan booking widget
		'online-booking.housecallpro.com',            // Housecall Pro booking button
		'd3ey4dbjkt2f6s.cloudfront.net',              // Jobber work-request embed
		'app.workiz.com',                             // Workiz web form
		'momence.com',                                // Momence schedule / lead form
		'www.clickcease.com', 'monitor.clickcease.com', // ClickCease
		'www.webtraxs.com',                           // WebTraxs
		'services.thomasnet.com',                     // Thomasnet ROI tracker
		'connect.universalads.com',                   // Universal Ads pixel
		'www.rapidscansecure.com', 'rapidscansecure.com', // RapidScan site seal
	] );
}

function bp_site_pulse_blocked_markers() {
	return array_merge( bp_delay_inline_markers(), [
		'googletagmanager.com/gtm.js',                // GTM container snippet
		'connect.podium.com',                         // Podium, if loaded by an inline snippet
		'leadconnectorhq.com',                        // GoHighLevel
		'embed.tawk.to', 'code.tidio.co', 'widget.intercom.io', 'js.driftt.com',
		'clickcease.com/monitor',                     // ClickCease loader
		'webtraxs.com/wt.php',                        // WebTraxs loader
	] );
}

add_filter( 'final_output', 'bp_site_pulse_strip_widgets', 19 );   // before bp_delay_scripts (20)
function bp_site_pulse_strip_widgets( $html ) {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) return $html;
	if ( ! function_exists( 'bp_is_site_pulse_page' ) || ! bp_is_site_pulse_page() ) return $html;
	if ( ! is_string( $html ) || stripos( $html, '</body>' ) === false ) return $html;

	$hosts   = bp_site_pulse_blocked_hosts();
	$markers = bp_site_pulse_blocked_markers();
	$url_hit = function ( $tag ) use ( $hosts ) {
		if ( ! preg_match_all( '/\s(?:src|href|data-bp-src)\s*=\s*(["\'])(.*?)\1/i', $tag, $m ) ) return false;
		foreach ( $m[2] as $u ) {
			if ( strpos( $u, '//' ) === 0 ) $u = 'https:' . $u;
			if ( bp_delay_src_matches( $u, $hosts ) ) return true;
		}
		return false;
	};

	// <script> tags: by src, or by text inside an inline loader
	$out = preg_replace_callback( '/<script\b([^>]*)>(.*?)<\/script>/is', function ( $m ) use ( $url_hit, $markers ) {
		if ( $url_hit( '<script' . $m[1] . '>' ) ) return '';
		foreach ( $markers as $mk ) if ( stripos( $m[2], $mk ) !== false ) return '';
		return $m[0];
	}, $html );

	// <noscript> fallbacks (pixel images, GTM iframe), and the widgets' own stylesheets / iframes
	if ( $out !== null ) $out = preg_replace_callback( '/<noscript\b[^>]*>(.*?)<\/noscript>/is', function ( $m ) use ( $url_hit ) {
		return $url_hit( $m[1] ) ? '' : $m[0];
	}, $out );
	if ( $out !== null ) $out = preg_replace_callback( '/<(?:link|iframe)\b[^>]*>(?:\s*<\/iframe>)?/i', function ( $m ) use ( $url_hit ) {
		return $url_hit( $m[0] ) ? '' : $m[0];
	}, $out );

	return $out === null ? $html : $out;
}

// Is this script URL on the list? Entries are a host (subdomains match too) or host + path prefix.
// $list defaults to the delay list; Site Pulse passes its own (bp_site_pulse_blocked_hosts).
function bp_delay_src_matches( $url, $list = null ) {
	$url  = html_entity_decode( $url );
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	if ( $host === '' ) return false;
	$hp = $host . (string) wp_parse_url( $url, PHP_URL_PATH );
	foreach ( $list ?? bp_delay_script_hosts() as $h ) {
		$h = strtolower( $h );
		if ( strpos( $h, '/' ) !== false ) { if ( strpos( $hp, $h ) === 0 ) return true; continue; }
		if ( $host === $h || substr( $host, -strlen( '.' . $h ) ) === '.' . $h ) return true;
	}
	return false;
}

add_filter( 'final_output', 'bp_delay_scripts', 20 );
function bp_delay_scripts( $html ) {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() ) return $html;
	if ( ! is_string( $html ) || stripos( $html, '</body>' ) === false ) return $html; // HTML pages only

	$markers = bp_delay_inline_markers();
	$delayed = 0;

	$out = preg_replace_callback( '/<script\b([^>]*)>(.*?)<\/script>/is', function ( $m ) use ( $markers, &$delayed ) {
		$attrs = $m[1];
		$code  = $m[2];

		// Only real JavaScript: leave JSON-LD, templates and already-delayed tags alone.
		if ( preg_match( '/\stype\s*=\s*(["\']?)([^"\'\s>]+)\1/i', $attrs, $t )
			&& ! preg_match( '#^(?:text/javascript|application/javascript|module)$#i', $t[2] ) ) return $m[0];

		// Drop type/async/defer/nonce; everything else (id, data-*, custom attrs) is kept for the widget.
		$strip = function ( $a, $also = '' ) {
			$a = preg_replace( '/\s(?:type|nonce' . $also . ')\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $a );
			return preg_replace( '/\s(?:async|defer)(?=[\s>\/]|$)(?!\s*=)/i', '', $a );
		};
		$module = ! empty( $t[2] ) && strtolower( $t[2] ) === 'module' ? ' data-bp-type="module"' : '';

		if ( preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/i', $attrs, $src ) ) {
			if ( ! bp_delay_src_matches( $src[2] ) ) return $m[0];
			$delayed++;
			return '<script type="bp/delay" data-bp-src="' . esc_attr( html_entity_decode( $src[2] ) ) . '"' . $module . $strip( $attrs, '|src' ) . '>' . $code . '</script>';
		}

		foreach ( $markers as $mk ) {
			if ( stripos( $code, $mk ) !== false ) {
				$delayed++;
				return '<script type="bp/delay"' . $module . $strip( $attrs ) . '>' . $code . '</script>';
			}
		}
		return $m[0];
	}, $html );

	if ( $out === null || ! $delayed ) return $html;

	$loader = '<script nonce="' . _BP_NONCE . '">(function(){'
		. 'var n=document.currentScript&&document.currentScript.nonce,ev=["scroll","pointerdown","pointermove","touchstart","keydown"],done=false;'
		. 'function go(){if(done)return;done=true;ev.forEach(function(e){window.removeEventListener(e,go);});'
		. 'document.querySelectorAll(\'script[type="bp/delay"]\').forEach(function(o){'
		. 'var s=document.createElement("script"),src=o.getAttribute("data-bp-src"),ty=o.getAttribute("data-bp-type");'
		. 'for(var i=0;i<o.attributes.length;i++){var a=o.attributes[i];if(a.name!=="type"&&a.name!=="data-bp-src"&&a.name!=="data-bp-type")s.setAttribute(a.name,a.value);}'
		. 'if(ty)s.type=ty;if(n)s.nonce=n;'
		. 'if(src){s.async=false;s.src=src;}else{s.text=o.text;}'
		. 'o.parentNode.replaceChild(s,o);});}'
		. 'ev.forEach(function(e){window.addEventListener(e,go,{passive:true});});'
		. 'function later(){setTimeout(go,4000);}'
		. 'if(document.readyState==="complete")later();else window.addEventListener("load",later);'
		. '})();</script>';

	$pos = strripos( $out, '</body>' );
	return substr( $out, 0, $pos ) . $loader . substr( $out, $pos );
}
