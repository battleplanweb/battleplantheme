<?php
// FleetPilot: agency baseline stays on the hub. Clients receive only their own historical totals.
defined( 'ABSPATH' ) || exit;

if (defined('BP2_DFS') && BP2_DFS===true && is_file(__DIR__.'/includes-bp2-dfs.php')) require_once __DIR__.'/includes-bp2-dfs.php';
final class BP2_Marketing {
	const STORE  = 'bp2_fleet_baseline_v1';
	const LOCAL  = 'bp2_private_summary_v2_';
	const PERIOD = 'Dec 2025 through Nov 2026';
	const LABELS = [
		'calls'   => 'Profile call clicks',
		'web'     => 'Profile website clicks',
		'views'   => 'Profile impressions',
		'clicks'  => 'Google search clicks',
		'search'  => 'Google search impressions',
		'organic' => 'Organic sessions',
	];

	private static function host( $url ): string {
		if ( ! is_string( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) return '';
		$parts = parse_url( $url );
		if ( ( $parts['scheme'] ?? '' ) !== 'https' || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| isset( $parts['query'] ) || isset( $parts['fragment'] ) || ( $parts['port'] ?? 443 ) !== 443 ) return '';
		return preg_replace( '/^www\./', '', strtolower( $parts['host'] ?? '' ) );
	}

	private static function metrics( $values ): ?array {
		if ( ! is_array( $values ) ) return null;
		$clean = [];
		foreach ( self::LABELS as $name => $label ) {
			if ( ! array_key_exists( $name, $values ) ) return null;
			$value = $values[ $name ];
			if ( null !== $value && ( ! is_int( $value ) || $value < 0 ) ) return null;
			$clean[ $name ] = $value;
		}
		return $clean;
	}

	// Also used by the offline agency importer. Never pass the source row through to a client.
	public static function summary( $rows, $key, $url ): ?array {
		$domain = self::host( $url );
		$row = $rows[ $domain ] ?? null;
		if ( ! $domain || ! is_string( $key ) || '' === $key || true !== ( $row['verified'] ?? false )
			|| ( $row['key'] ?? null ) !== $key ) return null;
		$metrics = self::metrics( $row['metrics'] ?? null );
		if ( ! $metrics || null === $metrics['calls'] ) return null;
		return [ 'domain' => $domain, 'key' => $key, 'period' => self::PERIOD, 'metrics' => $metrics ];
	}

	public static function receive( $packet, $key, $url ): ?array {
		$domain = self::host( $url );
		if ( ! $domain || ! is_string( $key ) || '' === $key || ! is_array( $packet )
			|| ( $packet['key'] ?? null ) !== $key || ( $packet['domain'] ?? null ) !== $domain
			|| ( $packet['period'] ?? null ) !== self::PERIOD ) return null;
		$metrics = self::metrics( $packet['metrics'] ?? null );
		if ( ! $metrics || null === $metrics['calls'] || $metrics !== $packet['metrics']  ) return null;
		$check = $packet;
		if (array_key_exists('offers',$packet)) {
			if (!self::work_ready() || !is_array($packet['offers']) || count($packet['offers'])>2 || array_values($packet['offers'])!==$packet['offers']) return null;
			foreach ($packet['offers'] as $offer) if (!BP2_Work::valid_offer($offer)) return null;
			if (count(array_unique(array_column($packet['offers'],'id')))!==count($packet['offers'])) return null;
			unset($check['offers']);
		}
		if ( array_key_exists('recent',$packet) ) {
			if (!self::valid_roll($packet['recent'],time(),4)) return null;
			unset($check['recent']);
		}
		if ( array_key_exists('months',$packet) ) {
			if ( count($check) !== 5 || !self::valid_history($packet['months'],$metrics) ) return null;
		} elseif ( count($check) !== 4 ) return null;
		return $packet;
	}

	// The signed Fleet body includes a fresh random challenge. Bind the reply to that exact
	// request, with a separate HMAC prefix so request and response signatures cannot be swapped.
	private static function signature( $summary, $request_sig, $secret ): string {
		return hash_hmac( 'sha256', 'bp2-reply-v1.' . $request_sig . '.' . wp_json_encode( $summary ), $secret );
	}

	public static function reply( WP_REST_Request $request, $key, $payload ): ?array {
		global $wpdb;
		$url = $payload['site']['url'] ?? null;
		$nonce = $payload['bp2_nonce'] ?? null;
		if ( ! sp_fleet_is_hub() || ! is_ssl() || ! is_string( $nonce ) || ! preg_match( '/^[a-f0-9]{32}$/D', $nonce )
			|| ! self::host( $url ) || $key !== $request->get_header( 'x-bpgbp-site' )
			|| isset( bpgbp_registry_blocked_sites()[ $key ] ) ) return null;

		// Read the active pairing BEFORE Fleet refreshes the registry URL from this report.
		$pair = $wpdb->get_row( $wpdb->prepare(
			'SELECT site_key, site_url, secret FROM ' . bpgbp_registry_table() . ' WHERE site_key = %s AND status = %s',
			$key, 'active'
		), ARRAY_A );
		if ( ! $pair || $pair['site_key'] !== $key || empty( $pair['secret'] )
			|| self::host( $pair['site_url'] ) !== self::host( $url ) ) return null;
		$ts = (string) $request->get_header( 'x-bpgbp-timestamp' );
		$sig = hash_hmac( 'sha256', $ts . '.' . $request->get_body(), $pair['secret'] );
		if ( abs( time() - (int) $ts ) > BP_FLEET_MAX_SKEW || ! hash_equals( $sig, (string) $request->get_header( 'x-bpgbp-signature' ) ) ) return null;
		$summary = self::summary( get_option( self::STORE, [] ), $key, $url );
		if ( ! $summary ) return null;
		// Ignore caller-supplied objects unless the signed request contains the exact same payload.
		if (isset($payload['bp2_dfs']) && class_exists('BP2_DFS',false) && BP2_DFS::enabled()
            && json_decode($request->get_body(),true)===$payload) {
            BP2_DFS::store($summary['domain'],$key,$payload['bp2_dfs']);
        }
        if (isset($payload['bp2_pages']) && self::search_enabled() && class_exists('BP2_Pages',false)
            && json_decode($request->get_body(),true)===$payload) {
            BP2_Pages::store($summary['domain'],$key,$payload['bp2_pages']);
        }
        if (isset($payload['bp2_search']) && self::search_enabled() && json_decode($request->get_body(),true)===$payload) {
			BP2_Search::store($summary['domain'],$key,$payload['bp2_search']);
		}
		if ( self::rolling_enabled() && isset($payload['bp2_recent']) && json_decode($request->get_body(),true)===$payload
			&& self::valid_roll($payload['bp2_recent'],time())) {
			$option=self::rolling_key($summary['domain'],$key);
			$old=get_option($option,null);
			if (!self::valid_roll($old,time(),4) || $old['end']<=$payload['bp2_recent']['end']) {
				$summary['recent']=$payload['bp2_recent'];
				update_option($option,$summary['recent'],false);
			}
		}
		if ( 1 === ($payload['bp2_months'] ?? null) ) {
			$history = self::monthly($summary['domain'],$key,$summary['metrics']);
			if ( $history ) $summary['months'] = $history;
		}
		if (self::work_ready() && json_decode($request->get_body(),true)===$payload) {
			$ack=$payload['bp2_work']??null;
			$compatible=is_array($ack) && array_values($ack)===$ack && count($ack)<=2;
			if ($compatible) foreach ($ack as $token) {
				if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D',$token)) $compatible=false;
			}
			$offers=BP2_Work::nightly($summary,$compatible?$ack:[],time());
			if ($offers && $compatible) $summary['offers']=$offers;
		}
		return [ 'summary' => $summary, 'signature' => self::signature( $summary, $sig, $pair['secret'] ) ];
	}

	public static function secure_pair(): bool {
		return bp_fleet_client_can_push() && self::host( bp_fleet_hub_url() ) && self::host( home_url() );
	}

	private static function cache_key(): string {
		$scope = [ get_current_blog_id(), home_url(), bp_fleet_hub_url(), bpgbp_cfg( 'SITE_KEY' ) ];
		return self::LOCAL . hash_hmac( 'sha256', wp_json_encode( $scope ), bpgbp_cfg( 'SITE_SECRET' ) );
	}

	public static function accept( $answer, $request_sig ): void {
		if ( ! self::secure_pair() ) return;
		$key = bpgbp_cfg( 'SITE_KEY' );
		$packet = $answer['bp2'] ?? null;
		$summary = self::receive( $packet['summary'] ?? null, $key, home_url() );
		$sig = $packet['signature'] ?? null;
		if ( ! $summary || true !== ( $answer['ok'] ?? null ) || ( $answer['site_key'] ?? null ) !== $key
			|| ! is_string( $sig ) || ! hash_equals( self::signature( $summary, $request_sig, bpgbp_cfg( 'SITE_SECRET' ) ), $sig ) ) {
			delete_transient( self::cache_key() );
			return;
		}
		set_transient( self::cache_key(), $summary, 3 * DAY_IN_SECONDS );
	}

	public static function search_enabled(): bool {
		if (!defined('BP2_SEARCH') || BP2_SEARCH !== true || !self::rolling_enabled()
			|| !is_file(__DIR__.'/includes-bp2-search.php')) return false;
		require_once __DIR__.'/includes-bp2-search.php';
		return true;
	}

	public static function rolling_enabled(): bool {
		return defined( 'BP2_MARKETING' ) && BP2_MARKETING === true
			&& defined( 'BP2_ROLLING' ) && BP2_ROLLING === true;
	}

	// Chron C's legacy options can contain default zeroes. Keep only measured values
	// from the same requests in separate, non-autoloaded, pairing-scoped options.
	private const SOURCES = [
		'bp_gbp_perf_history' => ['calls'=>'calls','website'=>'web','impressions'=>'views'],
		'bp_gsc_totals_history' => ['clicks'=>'search_clicks','impressions'=>'search_views'],
		'bp_ga4_daily_clean' => ['sessions'=>'sessions'],
	];

	private static function source_scope( string $store ): string {
		$property = $store === 'bp_ga4_daily_clean' ? ( customer_info()['google-tags']['prop-id'] ?? '' ) : '';
		return hash( 'sha256', self::cache_key() . '|' . $store . '|' . $property );
	}

	public static function observedDate($store){
        $cache=get_option('bp2_observed_'.$store,[]);
        if(($cache['scope']??null)!==self::source_scope($store))return '';
        $date=(string)array_key_last($cache['days']??[]);
        return preg_match('/^[0-9]{8}$/D',$date)?substr($date,0,4).'-'.substr($date,4,2).'-'.substr($date,6):'';
    }
    public static function record_days( string $store, array $rows ): void {
		if ( ! self::rolling_enabled() || ! isset( self::SOURCES[ $store ] ) || ! self::secure_pair() ) return;
		$days = [];
		foreach ( $rows as $date => $row ) {
			if ( ! preg_match( '/^[0-9]{8}$/D', (string) $date ) || ! is_array( $row ) ) continue;
			foreach ( self::SOURCES[ $store ] as $field => $label ) {
				$value = $row[ $field ] ?? null;
				if ( is_string( $value ) && preg_match( '/^[0-9]{1,9}$/D', $value ) ) $value = (int) $value;
				// Search Console can serialize whole counts as JSON doubles.
				if ( is_float( $value ) && $value >= 0 && $value <= 100000000 && floor( $value ) === $value ) $value = (int) $value;
				if ( is_int( $value ) && $value >= 0 && $value <= 100000000 ) $days[ $date ][ $field ] = $value;
			}
		}
		ksort( $days );
		// Replace rather than merge so a corrected or omitted day cannot inherit an old value.
		update_option( 'bp2_observed_' . $store, [
			'scope' => self::source_scope( $store ),
			'days'  => array_slice( $days, -70, null, true ),
		], false );
	}

	public static function rolling( ?int $now = null ): array {
		$end = intdiv($now ?? time(),86400) - 4;
		$result = ['end'=>gmdate('Y-m-d',$end*86400),'data'=>[]];
		foreach (self::SOURCES as $store=>$fields) {
			$cache = get_option( 'bp2_observed_' . $store, [] );
			$days = ( $cache['scope'] ?? null ) === self::source_scope( $store ) ? ( $cache['days'] ?? [] ) : [];
			foreach ($fields as $field=>$label) {
				$series=[];
				foreach ([0,28] as $offset) {
					$total=0; $count=0;
					for ($i=0;$i<28;$i++) {
						$date=($end-$i-$offset)*86400;
						$row=$days[gmdate('Ymd',$date)] ?? $days[gmdate('Y-m-d',$date)] ?? null;
						$value=$row[$field] ?? null;
						if (!is_int($value) || $value<0 || $value>100000000) continue;
						$total+=$value;
						++$count;
					}
					$series[]=[$count,$count===28?$total:null];
				}
				$result['data'][$label]=$series;
			}
		}
		return $result;
	}

	public static function valid_roll($r, int $now, int $age=1): bool {
		if (!is_array($r) || array_keys($r)!==['end','data'] || !is_string($r['end']) || !is_array($r['data'])) return false;
		$valid=false;
		for ($i=0;$i<=$age;$i++) if ($r['end']===gmdate('Y-m-d',$now-(4+$i)*86400)) $valid=true;
		if (!$valid || count($r['data'])!==6) return false;
		foreach (self::SOURCES as $fields) foreach ($fields as $name) {
			$series=$r['data'][$name]??null;
			if (!is_array($series) || array_keys($series)!==[0,1]) return false;
			foreach ($series as $pair) {
				if (!is_array($pair) || array_keys($pair)!==[0,1]) return false;
				[$days,$value]=$pair;
				if (!is_int($days) || $days<0 || $days>28) return false;
				if ($days!==28 ? $value!==null : (!is_int($value) || $value<0 || $value>2800000000)) return false;
			}
		}
		return true;
	}

	private static function rolling_key($domain,$key): string {
		return 'bp2_recent_v1_'.hash('sha256',$domain.'|'.$key);
	}

	private static function rolling_html($r): string {
		if (!self::valid_roll($r,time(),4)) return '<p>Recent results are awaiting a fresh site report.</p>';
		$date=strtotime($r['end'].' UTC');
		$range=static fn($a,$b)=>gmdate('M j, Y',$date-86400*$a).' – '.gmdate('M j, Y',$date-86400*$b);
		$html='<h3>How you’re doing</h3><p>'.$range(27,0).' compared with '.$range(55,28).'. We leave out the latest days while Google finishes reporting.</p><ul>';
		$labels=['calls'=>'Call taps on your primary Google listing','web'=>'Website clicks from your primary listing','views'=>'Primary listing appearances','search_clicks'=>'US clicks from Google search results','search_views'=>'US appearances in search results','sessions'=>'US website sessions after geographic filtering'];
		foreach ($labels as $name=>$label) {
			[[$days,$current],[$prior_days,$prior]]=$r['data'][$name];
			if ($current===null) $text="awaiting data ($days of 28 days)";
			elseif ($prior===null) $text=number_format($current)." (previous period has $prior_days of 28 days)";
			elseif ($prior===$current) $text='held steady at '.number_format($current);
			else $text=($current>$prior?'rose':'fell').' from '.number_format($prior).' to '.number_format($current);
			$html.='<li>'.$label.' — '.$text.'</li>';
		}
		$html.='</ul><p>Search clicks and website visits can overlap. Check your phone log to confirm which call taps led to conversations or jobs.</p>';
		return $html;
	}


	private static function viewer( bool $client = false ): bool {
		global $post;
		// The offline importer can load this class independently of the dashboard hooks.
		if ( ! defined( 'BP2_MARKETING' ) || BP2_MARKETING !== true ) return false;
		$id = get_current_user_id();
		if ( ! $id || $id !== site_pulse_effective_user_id()
			|| ! is_ssl() || ! defined( 'DONOTCACHEPAGE' ) || ! DONOTCACHEPAGE
			|| ( $post->post_name ?? '' ) !== 'site-pulse-dashboard' || ! is_singular( [ 'universal', 'page' ] )
			|| get_queried_object_id() !== (int) $post->ID
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) return false;
		$profile = site_pulse_get_user_profile( $id );
		if ( $profile && ( $profile['status'] ?? '' ) !== 'active' ) return false;
		if ( current_user_can( 'manage_options' ) ) return true;
		return $client && $profile && site_pulse_user_can( $id, 'view_marketing' );
	}

	private static function card( $metrics ): string {
		$html = '<dl>';
		foreach ( self::LABELS as $name => $label ) {
			$value = isset( $metrics[ $name ] ) ? number_format( $metrics[ $name ] ) : 'Unavailable';
			$html .= '<dt>' . $label . '</dt><dd>' . $value . '</dd>';
		}
		return $html . '</dl><small>Clicks can repeat. They do not confirm calls or jobs.</small>';
	}

	// Monthly history is optional. The annual import remains a separate immutable baseline.
	public static function valid_history( $history, $totals ): bool {
		if ( ! is_array( $history ) || count( $history ) !== 12 ) return false;
		$sums = array_fill_keys( array_keys( self::LABELS ), 0 );
		$index = 0;
		foreach ( $history as $i => $values ) {
			if ( $i !== gmdate( 'Y-m', strtotime( '2025-12-01 UTC +' . $index . ' months' ) ) ) return false;
			++$index;
			if ( ! is_array( $values ) || self::metrics( $values ) !== $values ) return false;
			foreach ( $values as $metric => $v ) {
				if ( null === $v || null === $sums[$metric] ) $sums[$metric] = null;
				else $sums[$metric] += $v;
			}
		}
		return $sums === self::metrics( $totals );
	}

	public static function history_key( $domain, $key ): string {
		return 'bp2_months_v1_' . hash( 'sha256', $domain . '|' . $key );
	}

	private static function monthly( $domain, $key, $metrics ): array {
		$history = get_option( self::history_key( $domain, $key ), [] );
		return self::valid_history( $history, $metrics ) ? $history : [];
	}

	public static function explain( array $history ): string {
		if ( ! $history ) return '';
		$a = $history['2026-10'];
		$b = $history['2026-11'];
		$text = '';
		foreach ( [ 'views'=>'Times your listing appeared on Google', 'calls'=>'Taps on the Call button', 'web'=>'Clicks to your website from the listing', 'clicks'=>'Clicks from unpaid Google search results', 'organic'=>'Website visits from unpaid search engines' ] as $k=>$label ) {
			if ( ! isset( $a[$k], $b[$k] ) ) continue;
			$old = number_format( $a[$k] );
			$new = number_format( $b[$k] );
			$change = $a[$k] === $b[$k] ? "stayed at $new" : ( $a[$k] < $b[$k] ? 'rose' : 'fell' ) . " from $old to $new";
			$text .= '<li>' . $label . ' ' . $change . '.</li>';
		}
		if ( ! $text ) return '<p>Two complete months are needed to compare activity.</p>';
		$hint = 'Compare these clicks with your phone log and bookings. One person can click several times.';
		if ( isset($a['views'],$b['views'],$a['calls'],$b['calls']) && $b['views'] < $a['views'] && $b['calls'] > $a['calls'] )
			$hint = 'People tapped Call more often even though your listing appeared less often. Check your phone log to see how many calls led to booked work.';
		return '<h3>How you’re doing</h3><p>October to November 2026</p><ul>' . $text . '</ul><p>' . $hint . '</p>';
	}

	private static function history_table( array $history ): string {
		$html = '<details><summary>Monthly breakdown</summary><div style="overflow:auto"><table class="sp-table"><thead><tr><th>Month</th>';
		foreach ( self::LABELS as $label ) $html .= '<th>' . $label . '</th>';
		$html .= '</tr></thead><tbody>';
		foreach ( $history as $month => $values ) {
			$html .= '<tr><th scope="row">' . esc_html( $month ) . '</th>';
			foreach ( $values as $v ) $html .= '<td>' . ( null === $v ? 'Unavailable' : number_format($v) ) . '</td>';
			$html .= '</tr>';
		}
		return $html . '</tbody></table></div><small>Website traffic filtering changed in June 2026. Compare earlier visits with caution.</small></details>';
	}

	private static function guidance(): string {
		// Site-local, reviewed completion entries only. Never copy internal tasks or notes.
		$html = '';
		$entries = get_option( 'bp2_published_work_v1', [] );
		if ( is_array( $entries ) ) foreach ( array_slice( $entries, 0, 3 ) as $entry ) {
			if ( ! is_array($entry) || true !== ($entry['approved'] ?? null) || ($entry['domain'] ?? '') !== self::host(home_url())
				|| ($entry['site_key'] ?? '') !== bpgbp_cfg('SITE_KEY') || ! is_string($entry['text'] ?? null)
				|| ! is_string($entry['date'] ?? null) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D',$entry['date'])
				|| $entry['date'] > gmdate('Y-m-d') || gmdate('Y-m-d',strtotime($entry['date'])) !== $entry['date'] ) continue;
			$html .= '<li>' . $entry['date'] . ' · ' . str_replace('[','&#91;',esc_html($entry['text'])) . '</li>';
		}
		if ( $html ) $html = '<h3>What we’ve done for you</h3><ul>' . $html . '</ul>';
		else $html = '<h3>What we’re working on</h3><p>No work updates have been shared yet.</p>';
		$html .= '<h3>How you can help</h3>';
		$id = get_current_user_id();
		if ( function_exists('sp_jobsites_ready') && sp_jobsites_ready() && ( site_pulse_user_can($id,'add_jobsites') || site_pulse_user_can($id,'manage_jobsites') ) )
			$html .= '<p>Open Jobsite GEO in Site Pulse after your next job. Describe the problem and repair so local homeowners can see what you do. Keep private details out of public descriptions and photos.</p>';
		return $html;
	}


	public static function client(string &$brief = ''): string {
		$brief = '';
		if ( sp_fleet_is_hub() || ! self::viewer(true) ) return '';
		// Chron E normally loads this file only during the nightly push.
		if ( ! is_file( __DIR__ . '/includes-fleet-pulse-client.php' ) ) return '';
		require_once __DIR__ . '/includes-fleet-pulse-client.php';
		if ( ! self::secure_pair() ) return '';
		$summary = self::receive( get_transient( self::cache_key() ), bpgbp_cfg( 'SITE_KEY' ), home_url() );
		if ( ! $summary ) return '';
		$work = self::work_ready() ? BP2_Work::customer($summary,self::cache_key()) : '';
		return $work . self::report($summary,$brief);
	}

	private static function insight(array $pairs): string {
		[$now,$old]=$pairs['calls'];
		[$views,$before]=$pairs['views'];
		if ($now===null) return 'Call button activity is incomplete. Check the other measures below.';
		$line=number_format($now).($now===1?' tap':' taps').' on Call from your Google listing';
		if ($old!==null) $line.=$now===$old?' · unchanged':' · '.number_format(abs($now-$old)).($now>$old?' more':' fewer');
		if ($old!==null && $views!==null && $before!==null && $now>$old && $views<$before)
			$line.=' despite fewer listing appearances';
		return $line.'.';
	}

	private static function report(array $summary,string &$brief): string {
		$history=$summary['months']??[];
		$roll=self::rolling_enabled()?($summary['recent']??null):null;
		$period=self::PERIOD;
		$headline='Your marketing history is available.';
		$body='';
		if (self::valid_roll($roll,time(),4)) {
			$end=strtotime($roll['end'].' UTC');
			$date=static fn($days)=>gmdate('M j, Y',$end-$days*86400);
			$period=$date(27).' – '.$date(0);
			$pairs=[];
			$tiles='';
			$names=['calls'=>'Call button taps','web'=>'Website clicks','views'=>'Impressions','search_clicks'=>'Clicks','search_views'=>'Impressions','sessions'=>'US website visits after filtering'];
			foreach ($names as $key=>$name) {
				$heading = '';
				[[$days,$current],[$priorDays,$prior]]=$roll['data'][$key];
				$pairs[$key]=[$current,$prior];
				$value=$current===null?'Pending':number_format($current);
				if ($current===null) $delta="Reported on $days of 28 days";
				elseif ($prior===null) $delta="Previous period incomplete ($priorDays of 28 days)";
				elseif ($prior===$current) $delta='No change';
				else $delta=($current>$prior?'Up':'Down').' from '.number_format($prior).' ('.number_format(abs($current-$prior)).($current>$prior?' more':' fewer').')';
				if ($key !== 'sessions') {
					$search = in_array($key, ['search_clicks','search_views'], true);
					$source = $search ? 'Google Organic Search' : 'Google Business Profile';
					$heading = '<span><b>'.$source.'</b></span>';
					if ($current !== null && $prior !== null && $current !== $prior) {
						$diff = abs($current-$prior);
						$up = $current > $prior;
						$delta = ($up ? '▲ ' : '▼ ').number_format($diff);
						if ($prior > 0) {
							$pct = 100*$diff/$prior;
							$delta .= ' ('.($up ? '+' : '-').($pct < 0.5 ? '&lt;1' : number_format($pct)).'%)';
						} else $delta .= ' (from 0)';
					}
				}
				$tiles.='<div>'.$heading.'<span>'.$name.'</span><strong>'.$value.'</strong><small>'.$delta.'</small></div>';
			}
			$headline=self::insight($pairs);
			$body='<section class="sp-card"><h3>How you’re doing</h3><p>'.$period.' compared with '.$date(55).' – '.$date(28).'. We allow time for Google to finish reporting.</p><p><b>'.$headline.'</b> Compare your phone log with bookings to see which calls led to work.</p><div class="bp2-grid">'.$tiles.'</div><p>Organic search figures cover US results. Clicks and visits can overlap. A tap on Call does not confirm a conversation or a booking.</p></section>';
		} elseif (self::rolling_enabled()) $body='<p>Recent results are awaiting a fresh site report.</p>';
		$brief='<div class="sp-card bp2-brief"><div><b>Marketing</b> · '.$period.'<br>'.$headline.'</div><button type="button" class="unique sp-link" data-nav="marketing">View marketing &rarr;</button></div>';
		$notes=self::guidance();
		$notes.='<p>After a completed job, invite the customer to leave an honest Google review.</p>';
		$body.='<section class="sp-card">'.$notes.'</section>';
		$help=['calls'=>'Taps on Call from your Google listing.','web'=>'Clicks from your listing to your website.','views'=>'Times your listing appeared on Search or Maps.','clicks'=>'Clicks from unpaid Google results to your site.','search'=>'Times your site appeared in Google results.','organic'=>'Visits from unpaid search engines.'];
		$tiles=$charts=$options=$rules='';
		foreach (self::LABELS as $key=>$label) {
			$n=$summary['metrics'][$key];
			$tiles.='<div><span>'.$label.'</span><strong>'.($n===null?'Unavailable':number_format($n)).'</strong><small>'.$help[$key].'</small></div>';
			if (!$history) continue;
			$options.='<option value="'.$key.'">'.$label.'</option>';
			$rules.='.bp2-trends:has(option[value="'.$key.'"]:checked) .bp2-'.$key.'{display:block}';
			$peak=max(1,max(array_column($history,$key)));
			$charts.='<div class="bp2-series bp2-'.$key.'"><b>'.$label.'</b>';
			foreach ($history as $month=>$row) {
				$v=$row[$key];
				$width=(int)round(1000*($v??0)/$peak)/10;
				$charts.='<div class="bp2-bar"><span>'.gmdate('M Y',strtotime($month.'-01 UTC')).'</span><span aria-hidden="true"><i style="width:'.$width.'%"></i></span><span>'.($v===null?'N/A':number_format($v)).'</span></div>';
			}
			$charts.='</div>';
		}
		$body.='<section class="sp-card"><h3>Marketing history · '.self::PERIOD.'</h3><p>Full-year totals</p><div class="bp2-grid">'.$tiles.'</div>';
		if ($history) {
			$a=$history['2026-10']; $b=$history['2026-11'];
			$body.='<h3>October to November 2026</h3><p>'.self::insight(['calls'=>[$b['calls'],$a['calls']],'views'=>[$b['views'],$a['views']]]).'</p>';
			if ($a['views']>0 && $b['views']>0 && isset($a['calls'],$b['calls']))
				$body.='<p>Call taps per 100 listing appearances went from '.number_format(100*$a['calls']/$a['views'],2).' to '.number_format(100*$b['calls']/$b['views'],2).'.</p>';
			$search=array_column($history,'search');
			if (count($search)===12 && !in_array(null,$search,true) && $b['search']>max(array_slice($search,0,11)))
				$body.='<p>Your site appeared '.number_format($b['search']).' times in Google search results in November, the highest monthly total in this report.</p>';
			$body.='<div class="bp2-trends"><label>Monthly trend <select class="sp-select">'.$options.'</select></label>'.$charts.'</div><p>The recent visits figure includes channels beyond unpaid search.</p>'.self::history_table($history);
		}
		return '<style>
.bp2-brief{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
#sp-panel-marketing .sp-card{min-width:0;max-width:100%;grid-template-columns:minmax(0,1fr);overflow-wrap:anywhere}
#sp-panel-marketing .sp-card>h3{width:auto;padding-inline:0}
.bp2-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,225px),1fr));gap:12px;margin:14px 0}
@media(min-width:1100px){.bp2-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
.bp2-grid>div{padding:16px;background:var(--sp-brand-soft,#eff4f7);border-radius:12px;display:flex;flex-direction:column;gap:6px}
.bp2-grid strong{font-size:var(--sp-text-xl,24px);line-height:1.15;font-variant-numeric:tabular-nums}
.bp2-grid small{color:var(--sp-ink-2,inherit);font-size:.9em}
.bp2-trends{margin:18px 0;max-width:850px}
.bp2-trends select{width:auto;max-width:100%;font:inherit;padding:6px}
.bp2-series{margin-top:12px}
.bp2-bar{display:grid;grid-template-columns:5.5em 1fr 5em;align-items:center;gap:6px;padding:4px 0;font-size:.9em;font-variant-numeric:tabular-nums}
.bp2-bar span:last-child{text-align:right}
.bp2-bar span:nth-child(2){background:var(--sp-line,#eee);border-radius:6px}
.bp2-bar i{display:block;background:var(--sp-ink,#162342);height:10px;border-radius:6px}
@supports selector(:has(*)){.bp2-trends .bp2-series{display:none}'.$rules.'}
</style>'.$body.'</section>';
	}

	// Agency only. Reuse the same signed summaries as the Fleet reports below.
	public static function work_ready(): bool {
		if (!defined('BP2_WORK') || BP2_WORK!==true || !is_file(__DIR__.'/includes-bp2-work.php')) return false;
		require_once __DIR__.'/includes-bp2-work.php';
		return BP2_Work::enabled();
	}
	public static function receipts(): array {
		$packet=self::receive(get_transient(self::cache_key()),bpgbp_cfg('SITE_KEY'),home_url());
		$ids=[];
		foreach ($packet['offers']??[] as $item) {
			if (get_option(BP2_Work::receipt_key(self::cache_key(),$item['id']))) $ids[]=$item['id'];
		}
		return $ids;
	}
	public static function work_submit(): void {
		if (!self::work_ready() || !is_ssl() || !is_user_logged_in()) wp_die('Access denied', '', ['response'=>403]);
		$id=$_POST['bp2_case']??'';
		$version=$_POST['bp2_version']??null;
		$v=is_string($version) ? (int)$version : -1;
		$op=$_POST['bp2_op']??'';
		if ($v<0 || (string)$v!==$version || !is_string($id) || !preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{64})$/D',$id)
			|| !is_string($op) || !is_string($_POST['bp2_note']??'') || !is_string($_POST['bp2_proof']??'')
			|| !wp_verify_nonce($_POST['bp2_proof']??'','bp2:'.$id.':'.$v)) wp_die('Refresh the dashboard.', '', ['response'=>403]);
		try {
			if (sp_fleet_is_hub()) {
				if (!self::viewer() || !sp_fleet_can_manage()) throw new RuntimeException();
				$rows=get_option(self::STORE,[]);
				$recent=[];
				foreach ($rows as $domain=>$row) {
					if (!empty($row['verified']) && !empty($row['key'])) $recent[$domain]=get_option(self::rolling_key($domain,$row['key']),null);
				}
				$list=BP2_Work::candidates(self::screen($rows,$recent,time()),$rows);
				if (!isset($list[$id])) throw new RuntimeException();
				$issue=$list[$id][0];
				BP2_Work::transition($id,$issue,$v,$op,sanitize_textarea_field(wp_unslash($_POST['bp2_note']??'')),$recent[$issue[0]]??null,time());
			} else {
				if ($op!=='claim' || !self::viewer(true)) throw new RuntimeException();
				require_once __DIR__.'/includes-fleet-pulse-client.php';
				if (!self::secure_pair()) throw new RuntimeException();
				$packet=self::receive(get_transient(self::cache_key()),bpgbp_cfg('SITE_KEY'),home_url());
				$found=false;
				foreach ($packet['offers']??[] as $item) if ($item['id']===$id) {
					BP2_Work::claim($item,self::cache_key());
					$found=true;
				}
				if (!$found) throw new RuntimeException();
			}
		} catch (Throwable $error) {
			wp_die('Unable to save. Refresh the dashboard and check permissions and current status.', '', ['response'=>409]);
		}
		wp_safe_redirect(get_permalink(get_queried_object_id()),303);
		exit;
	}


	private static function opportunity_queue( array $rows, array $recent ): string {
		if ( ! defined( 'BP2_OPPORTUNITIES' ) || BP2_OPPORTUNITIES !== true || ! self::rolling_enabled()
			|| ! sp_fleet_is_hub() || ! self::viewer() || ! sp_fleet_can_manage() ) return '';
		$sets=self::screen($rows,$recent,time());
		if (!self::work_ready()) return self::queue_html($sets);
		return BP2_Work::render($sets,$rows) . self::queue_html(['Data checks'=>$sets['Data checks']]);
	}

	private static function screen( array $rows, array $recent, int $now ): array {
		$sets = [ 'Review now' => [], 'Local comparisons' => [], 'Data checks' => [] ];
		$issues = [];
		$sources = [
			'calls' => 'profile', 'views' => 'profile', 'web' => 'profile',
			'search_clicks' => 'Search Console', 'search_views' => 'Search Console', 'sessions' => 'GA4',
		];
		// Numerator, denominator, source, label, minimum prior clicks, minimum impressions.
		$rules = [
			[ 'calls', 'views', 'profile', 'Call taps', 15, 100 ],
			[ 'search_clicks', 'search_views', 'Search Console', 'US search clicks', 30, 500 ],
		];
		foreach ( $rows as $domain => $row ) {
			$flag = $row['flag'] ?? '';
			$verified = true === ( $row['verified'] ?? false ) && is_string( $row['key'] ?? null ) && '' !== $row['key'];
			if ( 'Partial review history' === $flag ) {
				$issues['Review history was incomplete during the study. Reconcile review counts before comparing trends.'][] = $domain;
			}
			if ( ! $verified ) {
				$reason = 'Check permissions' === $flag
					? 'Google denied performance access during the study. Verify profile permissions before retrying.'
					: 'Confirm the registered domain, location ID and time zone.';
				$issues[ $reason ][] = $domain;
				continue;
			}
			if ( 'Review profile engagement' === $flag && is_string( $row['context'] ?? null ) ) {
				$sets['Local comparisons'][] = [ $domain, 0, 'Historical review · ' . self::PERIOD,
					$row['context'], 'Check current service areas, listing categories and contact links before making changes.' ];
			}
			$report = $recent[ $domain ] ?? null;
			if ( ! self::valid_roll( $report, $now, 4 ) ) {
				$reason = null === $report ? 'Awaiting a signed report. Confirm pilot enrollment first.'
					: 'No usable recent report. Check the last successful Fleet sync.';
				$issues[ $reason ][] = $domain;
				continue;
			}
			$data = $report['data'];
			$missing = [];
			foreach ( $sources as $metric => $source ) {
				if ( $data[ $metric ][0][0] < 28 || $data[ $metric ][1][0] < 28 ) $missing[ $source ] = true;
			}
			if ( $missing ) {
				$reason = 'Incomplete periods for ' . implode( ', ', array_keys( $missing ) ) . '. Check source dates. Missing days are excluded.';
				$issues[ $reason ][] = $domain;
			}
			$signals = [];
			$weight = 0;
			foreach ( $rules as [ $clicks, $views, $source, $label, $minimum, $floor ] ) {
				if ( isset( $missing[ $source ] ) ) continue;
				$current = $data[ $clicks ][0][1];
				$prior = $data[ $clicks ][1][1];
				$exposure = $data[ $views ][0][1];
				$previous = $data[ $views ][1][1];
				if ( $prior < $minimum || $previous < $floor ) continue;
				if ( ! $exposure || ! $current ) {
					$issues[ "$label or impressions dropped to zero. Confirm the source and tracking before drawing conclusions." ][] = $domain;
					continue;
				}
				if ( $exposure < $floor || $prior - $current < 10 || 10 * $current > 7 * $prior ) continue;
				// Compare before rounding so an exact 30% decline qualifies.
				$ratio = ( $current * $previous ) / ( $prior * $exposure );
				if ( $ratio > 0.70 ) continue;
				$decline = 100 * ( 1 - $ratio );
				$weight = max( $weight, $decline );
				$signals[ $source ] = "$label fell from $prior to $current while impressions went from $previous to $exposure. Clicks per impression fell " . round( $decline ) . '%.';
			}
			if ( $signals ) {
				$action = 'Check local seasonality and query mix first.';
				if ( isset( $signals['profile'] ) ) $action .= ' Check the listing phone number, hours and missed calls.';
				if ( isset( $signals['Search Console'] ) ) $action .= ' Review search positions and landing pages.';
				$sets['Review now'][] = [ $domain, $weight, '28 days ending ' . $report['end'] . ' vs previous 28 days', implode( ' ', $signals ), $action ];
			}
		}
		foreach ( $issues as $reason => $sites ) {
			sort( $sites );
			$count = count( $sites );
			$sets['Data checks'][] = [ $count . ( 1 === $count ? ' site' : ' sites' ), $count, 'Coverage', $reason, implode( ', ', $sites ) ];
		}
		foreach ( $sets as &$items ) usort( $items, static fn( $a, $b ) => ( $b[1] <=> $a[1] ) ?: strcmp( $a[0], $b[0] ) );
		unset( $items );
		return $sets;
	}

	private static function queue_html( array $sets ): string {
		$safe = static fn( $value ) => str_replace( '[', '&#91;', esc_html( (string) $value ) );
		$chevron = '<svg class="sp-icon sp-icon--sm" aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 15l6-6 6 6"/></svg>';
		$html = '<section class="sp-card"><h3>Marketing opportunities</h3><p>Each company is compared with its own previous 28 days. Check seasonal changes and booking records before drawing conclusions about lost jobs.</p><div class="sp-section">';
		foreach ( $sets as $label => $items ) {
			$html .= '<details class="sp-group"' . ( 'Review now' === $label ? ' open' : '' ) . '><summary class="sp-group__head">'
				. $safe( $label ) . ' · ' . count( $items ) . $chevron . '</summary><div class="sp-group__body sp-list">';
			if ( ! $items ) $html .= '<p class="sp-row">No qualifying entries.</p>';
			foreach ( $items as [ $domain, $weight, $period, $evidence, $action ] ) {
				$html .= '<div class="sp-row"><div class="sp-row__main"><strong class="sp-row__title">' . $safe( $domain )
					. '</strong><small>' . $safe( $period ) . '</small><p class="sp-prose">' . $safe( $evidence ) . '</p>';
				if ( 'Data checks' === $label ) {
					$html .= '<details><summary>Show affected sites</summary><p class="sp-prose">' . $safe( $action ) . '</p></details>';
				} elseif ( '' !== $action ) {
					$html .= '<p class="sp-prose"><b>Next step</b> ' . $safe( $action ) . '</p>';
				}
				$html .= '</div></div>';
			}
			$html .= '</div></details>';
		}
		return $html . '</div><details><summary>How these checks work</summary>'
			. '<p>Both periods need complete data for the source. Profile checks require 15 prior call taps and 100 impressions per period. Search checks require 30 prior clicks and 500 impressions per period.</p>'
			. '<p>Clicks and clicks per impression must both fall at least 30%, with at least 10 fewer clicks. The largest rate decline appears first. A drop to zero goes to Data checks for verification.</p>'
			. '<p>Local comparisons use historical geographic peer groups. Confirm current conditions before acting.</p></details></section>';
	}

	public static function fleet(): string {
		if ( ! sp_fleet_is_hub() || ! self::viewer() || ! sp_fleet_can_manage() ) return '';
		$rows = get_option( self::STORE, [] );
		if(!is_array($rows))$rows=[];
		uasort( $rows, static fn( $a, $b ) => ( $b['priority'] ?? 0 ) <=> ( $a['priority'] ?? 0 ) );
		$reports = [];
		$html = '<details class="sp-card"><summary>Marketing reports · ' . count( $rows ) . ' domains</summary>';
		foreach ( $rows as $domain => $row ) {
			$metrics = self::metrics( $row['metrics'] ?? null );
			if ( ! $metrics || ! is_string( $row['flag'] ?? null ) || ! is_string( $row['context'] ?? null ) ) continue;
			// The universal page runs do_shortcode() over the assembled dashboard.
			$title = esc_html( $domain . ' · ' . $row['flag'] );
			$context = esc_html( $row['context'] );
			$recent = '';
			if ( self::rolling_enabled() && true === ( $row['verified'] ?? false ) && is_string( $row['key'] ?? null ) && '' !== $row['key'] ) {
				$reports[ $domain ] = get_option( self::rolling_key( $domain, $row['key'] ), null );
				$recent = self::rolling_html( $reports[ $domain ] );
			}
			$html .= '<details><summary>' . str_replace( '[', '&#91;', $title ) . '</summary>' . $recent
				. '<h3>Historical baseline · '.self::PERIOD.'</h3>' . self::card( $metrics )
				. self::explain(self::monthly($domain,$row['key'] ?? '',$metrics))
				. '<p>' . str_replace( '[', '&#91;', $context ) . '</p></details>';
		}
		$legacy = (class_exists("BP2_DFS",false) && BP2_DFS::enabled() ? BP2_DFS::fleetForActiveSites($rows) : "");
        $seoRows=$rows;$controls='';
        if(class_exists('BP2_Fleet_Research',false)){
            $controls=BP2_Fleet_Research::panel();
            foreach(BP2_Fleet_Research::registry() as $id=>$site){
                $d=$site['host'];
                if(!$site['reason'] && get_option('bp2_pref_'.$id,[]) && get_option('bp2_seen_'.$id,[]) && !self::summary($rows,$site['key'],'https://'.$d))
                    $seoRows[$d]=['verified'=>true,'key'=>$site['key']];
            }
        }
        $search = self::search_enabled() ? (class_exists('BP2_Pages',false) ? BP2_Pages::fleet($seoRows) : '') . BP2_Search::panel($seoRows) : '';
        if($controls && is_callable(['BP2_Pages','network']) && self::search_enabled())$controls.=BP2_Pages::network($seoRows);
        $history = self::opportunity_queue( $rows, $reports ) . $html . '</details>';
        $file = __DIR__ . '/bp2-seo.js';
        if ((!$search && !$controls) || !is_readable($file)) return $legacy . $search . $history;
        $nonce = defined('_BP_NONCE') ? ' nonce="'.esc_attr(_BP_NONCE).'"' : '';
        return '<div class="sp-section sp-seo">'.$controls.'<div class="bp-search-data">'.$search.'</div>'
            .'<div class="bp-extra-data">'.$legacy.$history.'</div>'
            .'<script'.$nonce.'>'.file_get_contents($file).'</script></div>';
	}
}
