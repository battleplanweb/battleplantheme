<?php defined( 'ABSPATH' ) || exit;
/* Battle Plan Web Design: Chron C — Analytics */

use Google\ApiCore\ApiException;

use Google\Analytics\Data\V1beta\BetaAnalyticsDataClient;
use Google\Analytics\Data\V1beta\DateRange;
use Google\Analytics\Data\V1beta\Dimension;
use Google\Analytics\Data\V1beta\Metric;
use Google\Analytics\Data\V1beta\OrderBy;
use Google\Analytics\Data\V1beta\OrderBy\MetricOrderBy;
use Google\Analytics\Data\V1beta\Filter;
use Google\Analytics\Data\V1beta\FilterExpression;
use Google\Analytics\Data\V1beta\FilterExpressionList;
use Google\Analytics\Data\V1beta\Filter\StringFilter;
use Google\Analytics\Data\V1beta\Filter\InListFilter;
use Google\Analytics\Data\V1beta\Filter\StringFilter\MatchType;

// Optional companion to the existing reports. No extra Google requests or new cron schedule.
function bp2_rolling_collection_enabled(): bool {
    if (!defined('BP2_MARKETING') || BP2_MARKETING !== true || !defined('BP2_ROLLING') || BP2_ROLLING !== true) return false;
    $dir = get_template_directory() . '/includes/';
    if (!is_file($dir . 'includes-bp2-marketing.php') || !is_file($dir . 'includes-fleet-pulse-client.php')) return false;
    require_once $dir . 'includes-bp2-marketing.php';
    require_once $dir . 'includes-fleet-pulse-client.php';
    return method_exists('BP2_Marketing', 'record_days') && BP2_Marketing::secure_pair();
}

function bp_run_chron_analytics(bool $force = false): void {
    // Microsoft Clarity runs independently of GA4 (own token, own API) — collect it either way.
    try {
        bp_clarity_collect_daily();
    } catch (\Throwable $e) {
        error_log('Clarity collect failed: ' . $e->getMessage());
    }

    // Core Web Vitals lab (PageSpeed) — its own 3-day self-gate; independent of GA4.
    try {
        bp_cwv_collect_lab();
    } catch (\Throwable $e) {
        error_log('CWV lab collect failed: ' . $e->getMessage());
    }

    // Audit-derived metrics (Search Console, backlinks, content counts, GBP reviews) — 3-day self-gate.
    try {
        bp_collect_audit_metrics();
    } catch (\Throwable $e) {
        error_log('Audit metrics collect failed: ' . $e->getMessage());
    }

    // Index coverage (URL Inspection) — its OWN daily, bounded sampler, deliberately NOT in the 3-day batch
    // above: it inspects a small chunk per pass instead of one timeout-prone burst. $force = manual Chron C run.
    try {
        bp_gsc_collect_index_coverage($force);
    } catch (\Throwable $e) {
        error_log('Index coverage collect failed: ' . $e->getMessage());
    }

    $ga4 = bp_ga4_client();
    if (!$ga4) return;

    try {
        bp_ga4_collect_all_clean($ga4['client'], $ga4['property']);
    } catch (\Throwable $e) {
        error_log('GA4 collect failed: ' . $e->getMessage());
    }
}

/**
 * Microsoft Clarity — daily UX-metrics collector. The Data Export API only serves the last 1–3 days
 * (rolling, UTC) and caps at 10 calls/project/day, so — exactly like bp_ga4_channel_history — we poll
 * ONCE nightly (numOfDays=1, no dimension breakdown = site totals) and APPEND yesterday's row to the
 * bp_clarity_history[YYYYMMDD] time series we build ourselves. Token = per-project JWT stored in
 * customer_info['clarity-tags']['token'] (['clarity-tags']['id'] is the tracking ID — a different thing).
 * Metric field names below are confirmed against a live response (the raw-response log is kept as a
 * one-time safety net in case Clarity changes its schema).
 */
function bp_clarity_collect_daily(): bool {
    $ci    = customer_info();
    $token = trim((string) ($ci['clarity-tags']['token'] ?? $ci['google-tags']['clarity-token'] ?? ''));
    if ($token === '') return false;

    $resp = wp_remote_get(
        'https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=1',
        ['timeout' => 20, 'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']]
    );
    if (is_wp_error($resp)) { error_log('Clarity fetch: ' . $resp->get_error_message()); return false; }

    $code = (int) wp_remote_retrieve_response_code($resp);
    $body = (string) wp_remote_retrieve_body($resp);
    if ($code !== 200) { error_log("Clarity HTTP {$code}: {$body}"); return false; }   // 401/403/400/429

    $data = json_decode($body, true);
    if (!is_array($data)) return false;

    // One-time: dump the raw response so we can confirm the exact per-metric field names.
    if (!get_option('bp_clarity_raw_logged')) {
        error_log('Clarity raw response (confirm field names): ' . $body);
        update_option('bp_clarity_raw_logged', 1, false);
    }

    // Index by metricName; a no-dimension call returns one summary row per metric.
    $byMetric = [];
    foreach ($data as $block) {
        if (isset($block['metricName'], $block['information'][0]) && is_array($block['information'][0])) {
            $byMetric[(string) $block['metricName']] = $block['information'][0];
        }
    }
    if (!$byMetric) return false;

    // Exact keys confirmed from a live response (Jul 2026). metricName has NO spaces (RageClickCount,
    // not "Rage Click Count"). For the click/scroll metrics the event count is `subTotal` (sessionsCount
    // is just the day's total, identical on every metric). Traffic's distinct-user field is
    // `distinctUserCount` (the docs' "distantUserCount" was a typo).
    $get = function (string $name, string $field) use ($byMetric) {
        return (int) round((float) ($byMetric[$name][$field] ?? 0));
    };
    $row = [
        'sessions'    => $get('Traffic', 'totalSessionCount'),
        'bots'        => $get('Traffic', 'totalBotSessionCount'),
        'users'       => $get('Traffic', 'distinctUserCount'),
        'rage'        => $get('RageClickCount',   'subTotal'),
        'dead'        => $get('DeadClickCount',   'subTotal'),
        'quickback'   => $get('QuickbackClick',   'subTotal'),
        'scriptErr'   => $get('ScriptErrorCount', 'subTotal'),
        'errClick'    => $get('ErrorClickCount',  'subTotal'),
        'excessScrl'  => $get('ExcessiveScroll',  'subTotal'),
        'scrollDepth' => (int) round((float) ($byMetric['ScrollDepth']['averageScrollDepth'] ?? 0)),  // avg %, session-weighted on rollup
        'activeTime'  => $get('EngagementTime',   'activeTime'),   // active engagement seconds
    ];

    $ymd  = gmdate('Ymd', strtotime('-1 day'));           // the window numOfDays=1 covers (UTC)
    $hist = get_option('bp_clarity_history');
    if (!is_array($hist)) $hist = [];
    $hist[$ymd] = $row;
    krsort($hist);
    $cut = gmdate('Ymd', strtotime('-520 days'));
    foreach (array_keys($hist) as $k) if ((string) $k < $cut) unset($hist[$k]);
    update_option('bp_clarity_history', $hist, false);

    return true;
}


/*
 * Build a GA4 Data API client + property id from the site's customer_info +
 * the GA4_SERVICE_ACCOUNT_JSON constant. Returns ['client'=>…, 'property'=>…]
 * or null if the site has no GA4 property / credentials are missing. Shared by
 * the nightly cron and any on-demand collectors (e.g. channel-history verify).
 */
function bp_ga4_client(): ?array {

    $customer_info = customer_info();
    $ga4_id        = $customer_info['google-tags']['prop-id'] ?? null;

    if (empty($ga4_id)) return null;
    if (!defined('GA4_SERVICE_ACCOUNT_JSON')) return null;

    $credentials = json_decode(base64_decode(GA4_SERVICE_ACCOUNT_JSON), true);
    if (!is_array($credentials)) return null;

    try {
        $client = new BetaAnalyticsDataClient(['credentials' => $credentials]);
    } catch (\Throwable $e) {
        error_log('GA4 client init failed: ' . $e->getMessage());
        return null;
    }

    return ['client' => $client, 'property' => $ga4_id];
}

/*--------------------------------------------------------------
# Search Console Helpers
--------------------------------------------------------------*/
function bp_gsc_collect_top_queries(): void {

    $token = bp_gsc_token();
    if (!$token) return;

    $siteUrl = 'sc-domain:' . str_replace(['https://', 'http://'], '', get_bloginfo('url'));
    $result  = [];

    $periods = [
        'week'     => 7,
        'month'    => 30,
        'quarter'  => 90,
        'semester' => 180,
        'year'     => 365,
    ];

    foreach ($periods as $label => $days) {
        $resp = wp_remote_post('https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($siteUrl) . '/searchAnalytics/query', [
            'timeout' => 15,
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            'body'    => wp_json_encode([
                'startDate'             => date('Y-m-d', strtotime("-{$days} days")),
                'endDate'               => date('Y-m-d', strtotime('-1 day')),
                'dimensions'            => ['query'],
                'rowLimit'              => 50,
                'orderBy'               => [['fieldName' => 'clicks', 'sortOrder' => 'DESCENDING']],
                'dimensionFilterGroups' => [['filters' => [['dimension' => 'country', 'operator' => 'equals', 'expression' => 'usa']]]],
            ]),
        ]);
        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) continue;

        $data = json_decode(wp_remote_retrieve_body($resp), true);

        foreach ($data['rows'] ?? [] as $row) {
            $query = $row['keys'][0] ?? '';
            if (!$query) continue;
            $result[$query][$label] = [
                'clicks'      => (int)$row['clicks'],
                'impressions' => (int)$row['impressions'],
                'ctr'         => round($row['ctr'] * 100, 2),
                'position'    => round($row['position'], 1),
            ];
        }
    }

    update_option('bp_gsc_top_queries', $result, false);
}

// Query × page pairs over 90 days, for the AI Site Audit's search-opportunity analysis: WHICH page
// Google shows for which query, so it can spot pages shown but rarely clicked, queries just off page
// one, and two pages splitting one query. One API call; the old value is kept if the call fails.
function bp_gsc_collect_query_pages(): void {

    $token = bp_gsc_token();
    if (!$token) return;

    $home    = untrailingslashit(get_bloginfo('url'));
    $siteUrl = 'sc-domain:' . str_replace(['https://', 'http://'], '', $home);
    $resp = wp_remote_post('https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($siteUrl) . '/searchAnalytics/query', [
        'timeout' => 20,
        'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
        'body'    => wp_json_encode([
            'startDate'             => date('Y-m-d', strtotime('-90 days')),
            'endDate'               => date('Y-m-d', strtotime('-1 day')),
            'dimensions'            => ['query', 'page'],
            'rowLimit'              => 2500,
            'dimensionFilterGroups' => [['filters' => [['dimension' => 'country', 'operator' => 'equals', 'expression' => 'usa']]]],
        ]),
    ]);
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) return;

    $data = json_decode(wp_remote_retrieve_body($resp), true);
    $rows = [];
    foreach ($data['rows'] ?? [] as $row) {
        $query = (string) ($row['keys'][0] ?? '');
        $page  = (string) ($row['keys'][1] ?? '');
        if ($query === '' || $page === '') continue;
        $path   = (string) (wp_parse_url($page, PHP_URL_PATH) ?: '/');
        $rows[] = [$query, $path, (int) $row['clicks'], (int) $row['impressions'], round((float) $row['position'], 1)];
    }
    if (!$rows) return;

    update_option('bp_gsc_query_pages', ['at' => time(), 'days' => 90, 'rows' => $rows], false);
}

// One page's Search Console totals (US) for a date range: clicks, impressions, CTR %, avg position.
function bp_gsc_page_stats(string $page_url, string $start, string $end): ?array {
    $token = bp_gsc_token();
    if (!$token) return null;
    $siteUrl = 'sc-domain:' . str_replace(['https://', 'http://'], '', untrailingslashit(get_bloginfo('url')));
    $resp = wp_remote_post('https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($siteUrl) . '/searchAnalytics/query', [
        'timeout' => 15,
        'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
        'body'    => wp_json_encode([
            'startDate'             => $start,
            'endDate'               => $end,
            'dimensionFilterGroups' => [['filters' => [
                ['dimension' => 'page', 'operator' => 'equals', 'expression' => $page_url],
                ['dimension' => 'country', 'operator' => 'equals', 'expression' => 'usa'],
            ]]],
        ]),
    ]);
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) return null;
    $row = json_decode(wp_remote_retrieve_body($resp), true)['rows'][0] ?? [];
    return [
        'clicks'      => (int) ($row['clicks'] ?? 0),
        'impressions' => (int) ($row['impressions'] ?? 0),
        'ctr'         => round((float) ($row['ctr'] ?? 0) * 100, 1),
        'position'    => round((float) ($row['position'] ?? 0), 1),
    ];
}

// AI Site Audit → Auto Fix results. 31 days after a fix is applied (28 days of data + Search Console's
// ~3-day lag), compare the page's 28 days before the change with the 28 days after, alongside the whole
// site's click change over the same windows so a seasonal swing isn't credited to the fix. Stored on the
// fix itself in bp_site_audit_ai_history; the audit journal and email show it. Returns how many it measured.
function bp_audit_measure_impacts(int $max = 5): int {
    $history = get_option('bp_site_audit_ai_history');
    if (!is_array($history) || !function_exists('bp_gsc_token')) return 0;
    $site = get_option('bp_gsc_totals_history');
    $siteClicks = function (string $a, string $b) use ($site): int {
        $t = 0;
        foreach ((array) $site as $d => $r) if ((string) $d >= $a && (string) $d <= $b) $t += (int) ($r['clicks'] ?? 0);
        return $t;
    };
    $done = 0; $changed = false;
    foreach ($history as $date => &$report) {
        foreach ((array) ($report['fixes'] ?? []) as $i => $fx) {
            if ($done >= $max) break 2;
            if (($fx['status'] ?? '') !== 'fixed' || !empty($fx['impact']) || empty($fx['applied']['at'])) continue;
            $at = (int) $fx['applied']['at'];
            if (time() < $at + 31 * DAY_IN_SECONDS) continue;
            $d = static fn(int $days) => gmdate('Y-m-d', $at + $days * DAY_IN_SECONDS);
            $before = bp_gsc_page_stats((string) $fx['url'], $d(-28), $d(-1));
            $after  = bp_gsc_page_stats((string) $fx['url'], $d(1), $d(28));
            $done++;
            if (!$before || !$after) continue;
            $sb = $siteClicks(str_replace('-', '', $d(-28)), str_replace('-', '', $d(-1)));
            $sa = $siteClicks(str_replace('-', '', $d(1)), str_replace('-', '', $d(28)));
            $report['fixes'][$i]['impact'] = [
                'before'             => $before,
                'after'              => $after,
                'site_clicks_change' => $sb > 0 ? (int) round(($sa - $sb) / $sb * 100) : 0,
                'measured'           => time(),
            ];
            $changed = true;
        }
    }
    unset($report);
    if ($changed) update_option('bp_site_audit_ai_history', $history, false);
    return $done;
}

/*--------------------------------------------------------------
# GA4 Helpers
--------------------------------------------------------------*/

function bp_ga4_years_to_pull(): int {
    return 6;
}

function bp_ga4_excluded_cities(): array {
    return [
        'Orangetree','Ashburn','Boardman','Irvine','Prineville',
        'Forest City','Altoona','Moses Lake','The Dalles',
        'Council Bluffs','Hillsboro','Quincy','Reston',
    ];
}

function bp_ga4_dimension_filter(): FilterExpression {
    return new FilterExpression([
        'and_group' => new FilterExpressionList([
            'expressions' => [
                new FilterExpression([
                    'filter' => new Filter([
                        'field_name'    => 'country',
                        'string_filter' => new StringFilter(['match_type' => MatchType::EXACT, 'value' => 'United States']),
                    ]),
                ]),
                new FilterExpression([
                    'not_expression' => new FilterExpression([
                        'filter' => new Filter([
                            'field_name'     => 'city',
                            'in_list_filter' => new InListFilter(['values' => bp_ga4_excluded_cities(), 'case_sensitive' => false]),
                        ]),
                    ]),
                ]),
            ],
        ]),
    ]);
}

function bp_ga4_run_report_all_rows(BetaAnalyticsDataClient $client, array $request, int $pageSize = 5000): array {
    $allRows = [];
    $offset  = 0;
    $maxOffset   = 2000000;
    $maxRetries  = 3;

    while (true) {
        $request['limit']  = $pageSize;
        $request['offset'] = $offset;
        $attempt  = 0;
        $response = null;

        while ($attempt <= $maxRetries) {
            try {
                $response = $client->runReport($request);
                break; // success
            }

            catch (ApiException $e) {
                $code = $e->getCode();

                if (in_array($code, [13, 14, 4])) { // INTERNAL, UNAVAILABLE, DEADLINE_EXCEEDED
                    $attempt++;

                    if ($attempt > $maxRetries) {
                        error_log('GA4 API failed after retries: ' . $e->getMessage());
                        return $allRows; // graceful partial return
                    }

                    // exponential backoff
                    sleep(pow(2, $attempt));
                    continue;
                }

                // Non-retryable error
                error_log('GA4 API non-retryable error: ' . $e->getMessage());
                return $allRows;
            }
        }

        if (!$response) return $allRows;

        $rows = $response->getRows();
        $rowCount = count($rows);

        if (empty($rows)) break;

        foreach ($rows as $r) {
            $dims = [];
            foreach ($r->getDimensionValues() as $dv) $dims[] = $dv->getValue();
            $mets = [];
            foreach ($r->getMetricValues() as $mv) $mets[] = $mv->getValue();
            $allRows[] = ['d' => $dims, 'm' => $mets];
        }
        unset($response, $rows);

        if ($rowCount < $pageSize) break;

        $offset += $pageSize;

        if ($offset > $maxOffset) break;

        usleep(250000);
    }

    return $allRows;
}

function bp_ga4_year_ranges(int $years): array {
    $todayMinus1 = strtotime('-1 day');
    $ranges      = [];
    for ($i = 0; $i < $years; $i++) {
        $ranges[] = [
            'start' => date('Y-m-d', strtotime('-' . ($i + 1) . ' years', $todayMinus1)),
            'end'   => date('Y-m-d', strtotime("-{$i} years", $todayMinus1)),
        ];
    }
    return $ranges;
}

function bp_ga4_collect_daily_totals(BetaAnalyticsDataClient $client, $propertyId, int $years) {
    $allDaily = [];
    $rolling = bp2_rolling_collection_enabled() && !empty($propertyId)
        && (string) $propertyId === (string) (customer_info()['google-tags']['prop-id'] ?? '');
    $observed = [];
    foreach (bp_ga4_year_ranges($years) as $index => $range) {
        $rows = bp_ga4_run_report_all_rows($client, [
            'property'        => 'properties/' . $propertyId,
            'dateRanges'      => [new DateRange(['start_date' => $range['start'], 'end_date' => $range['end']])],
            'dimensions'      => [new Dimension(['name'=>'date'])],
            'metrics'         => [
                new Metric(['name'=>'sessions']),
                new Metric(['name'=>'totalUsers']),
                new Metric(['name'=>'newUsers']),
                new Metric(['name'=>'engagedSessions']),
                new Metric(['name'=>'screenPageViews']),
                new Metric(['name'=>'userEngagementDuration']),
            ],
            'dimensionFilter' => bp_ga4_dimension_filter(),
        ]);
        foreach ($rows as $row) {
            $date = $row['d'][0] ?? null;
            if (!is_string($date) && !is_int($date)) continue;
            if ($rolling && $index === 0) {
                // One row per date. Duplicate or incomplete source rows are not zero-session days.
                $observed[$date] = isset($observed[$date]) || count($row['m'] ?? []) !== 6
                    ? [] : ['sessions' => $row['m'][0] ?? null];
            }
            if (count($row['m'] ?? []) < 6) continue;
            if (!isset($allDaily[$date])) {
                $allDaily[$date] = ['sessions'=>0,'users'=>0,'newUsers'=>0,'engagedSessions'=>0,'pageviews'=>0,'engagementDuration'=>0.0];
            }
            $allDaily[$date]['sessions']           += (int)$row['m'][0];
            $allDaily[$date]['users']              += (int)$row['m'][1];
            $allDaily[$date]['newUsers']           += (int)$row['m'][2];
            $allDaily[$date]['engagedSessions']    += (int)$row['m'][3];
            $allDaily[$date]['pageviews']          += (int)$row['m'][4];
            $allDaily[$date]['engagementDuration'] += (float)$row['m'][5];
        }
    }
    if ($rolling) BP2_Marketing::record_days('bp_ga4_daily_clean', $observed);
    if (empty($allDaily)) return false;

    // Guard: a healthy pull returns years of days. If a transient GA4 issue collapses
    // the result to a fraction of the stored history, keep the good data (don't wipe
    // the dashboard). New sites (little/no stored history) are unaffected.
    $stored = get_option('bp_ga4_daily_clean');
    if (is_array($stored) && count($stored) >= 60 && count($allDaily) < count($stored) * 0.5) {
        error_log('GA4 daily collapsed: ' . count($allDaily) . ' days vs stored ' . count($stored) . ' — kept stored history.');
        return $stored;
    }

    krsort($allDaily);
    update_option('bp_ga4_daily_clean', $allDaily, false);
    return $allDaily;
}

/*
 * Per-channel MONTHLY history — the append-only time series that makes
 * "how is each source doing over time" graphable. Unlike the rolling-window
 * dimension widgets (bp_ga4_collect_simple_dimension), which store only "last
 * N days" totals and OVERWRITE them every run, this NEVER discards past months:
 * each run refreshes the months GA4 still returns and preserves everything
 * older. Backfills automatically on the first run — GA4 aggregate reports
 * return history well past the user-data retention window.
 *
 * Shape: bp_ga4_channel_history[YYYYMM][channel] = {
 *   sessions, users, newUsers, engagedSessions, pageviews, duration, conversions
 * }
 * channel = grouped from GA4 sessionSourceMedium via bp_ga4_channel_group()
 * (Organic Search, Paid Search, Paid Social, Organic Social, Direct, Referral,
 * Email, …). We deliberately do NOT use sessionDefaultChannelGroup — on some
 * properties its attribution collapses so it returns almost nothing (only
 * Direct/Unassigned, a fraction of real sessions). sessionSourceMedium is the
 * dimension the Referrers widget already uses successfully; grouping it ourselves
 * gives the paid-vs-organic split (the whole point) without depending on GA4's
 * channel attribution.
 */
/*
 * Group a GA4 "source / medium" string into a channel — our own paid/organic
 * split, independent of GA4's (unreliable) sessionDefaultChannelGroup. Returns
 * one of: Direct, Email, Paid Search, Paid Social, Paid Other, Organic Search,
 * Organic Social, Referral, Unassigned.
 */
function bp_ga4_channel_group(string $sourceMedium): string {

    $sm = strtolower(trim($sourceMedium));
    if ($sm === '' || $sm === '(not set)') return 'Unassigned';

    $parts  = array_map('trim', explode('/', $sm, 2));
    $source = $parts[0] ?? '';
    $medium = $parts[1] ?? '';

    if ($source === '(direct)') return 'Direct';

    // Google Business Profile / local — kept as its own channel (GA4's channel-group
    // buries this inside "Organic Search"). Tagged as "gbp" or a maps/business source.
    if ($source === 'gbp'
        || strpos($source, 'business.google') !== false
        || strpos($source, 'maps.google')     !== false
        || strpos($source, 'google.com/maps') !== false) return 'GBP';

    $isSocial = (bool) preg_match('~facebook|instagram|linkedin|lnkd\.in|t\.co|twitter|(^|[^a-z])x\.com|youtube|youtu\.be|pinterest|tiktok|reddit|nextdoor|(^|[^a-z])fb([^a-z]|$)|(^|[^a-z])ig([^a-z]|$)~', $source);
    $isSearch = (bool) preg_match('~google|bing|yahoo|duckduckgo|ecosia|baidu|yandex|ask\.com~', $source);
    $isPaid   = (bool) preg_match('~cpc|ppc|paid|cpm|display|banner|retargeting~', $medium)
                || strpos($source, 'doubleclick') !== false
                || strpos($source, 'googleads')   !== false;
    $isEmail  = (strpos($medium, 'email') !== false || strpos($medium, 'newsletter') !== false || $source === 'email');

    if ($isEmail)                            return 'Email';
    if ($isPaid && $isSocial)                return 'Paid Social';
    if ($isPaid && $isSearch)                return 'Paid Search';
    if ($isPaid)                             return 'Paid Other';
    if ($isSocial)                           return 'Organic Social';
    if ($medium === 'organic' || $isSearch)  return 'Organic Search';
    if ($medium === 'referral')              return 'Referral';
    return 'Referral';
}

// Week key = the Monday (YYYYMMDD) of the week that contains $ymd ("20260629").
function bp_ga4_week_key(string $ymd): string {
    $ts  = strtotime($ymd);
    $dow = (int) date('N', $ts); // 1=Mon .. 7=Sun
    return date('Ymd', strtotime('-' . ($dow - 1) . ' days', $ts));
}

/*
 * Per-channel history at TWO grains — monthly (bp_ga4_channel_history[YYYYMM]) and
 * weekly (bp_ga4_channel_history_weekly[YYYYMMDD-of-Monday]). Both are rolled up in
 * PHP from ONE [date × sessionSourceMedium] query per year-range, so the two grains
 * always agree. Metrics: sessions, users, newUsers, engagedSessions, pageviews,
 * duration (userEngagementDuration). No conversions — GA4 keyEvents counts events,
 * not visits, so it's meaningless here. Append-only + collapse-guarded per grain.
 */
function bp_ga4_collect_channel_history(BetaAnalyticsDataClient $client, $propertyId): bool {

    $years = bp_ga4_years_to_pull();

    $dims = [
        new Dimension(['name' => 'date']),
        new Dimension(['name' => 'sessionSourceMedium']),
    ];
    $coreMetrics = [
        new Metric(['name' => 'sessions']),
        new Metric(['name' => 'totalUsers']),
        new Metric(['name' => 'newUsers']),
        new Metric(['name' => 'engagedSessions']),
        new Metric(['name' => 'screenPageViews']),
        new Metric(['name' => 'userEngagementDuration']),
    ];

    $monthly     = [];
    $weekly      = [];
    $daily       = [];
    $dailyCutoff = date('Ymd', strtotime('-500 days')); // ~16 months: enough for last-90d YoY tile comparisons

    $blank = function () { return ['sessions'=>0,'users'=>0,'newUsers'=>0,'engagedSessions'=>0,'pageviews'=>0,'duration'=>0.0]; };
    $add   = function (&$store, $key, $ch, $m) use ($blank) {
        if (!isset($store[$key][$ch])) $store[$key][$ch] = $blank();
        $store[$key][$ch]['sessions']        += (int)$m[0];
        $store[$key][$ch]['users']           += (int)$m[1];
        $store[$key][$ch]['newUsers']        += (int)$m[2];
        $store[$key][$ch]['engagedSessions'] += (int)$m[3];
        $store[$key][$ch]['pageviews']       += (int)$m[4];
        $store[$key][$ch]['duration']        += (float)$m[5];
    };

    // One year-range at a time (a single multi-year range comes back nearly empty).
    foreach (bp_ga4_year_ranges($years) as $range) {


        $rows = bp_ga4_run_report_all_rows($client, [
            'property'        => 'properties/' . $propertyId,
            'dateRanges'      => [new DateRange(['start_date' => $range['start'], 'end_date' => $range['end']])],
            'dimensions'      => $dims,
            'metrics'         => $coreMetrics,
            'dimensionFilter' => bp_ga4_dimension_filter(),
        ]);

        foreach ($rows as $row) {
            $ymd = trim($row['d'][0]);          // "20260629"
            if (strlen($ymd) !== 8) continue;
            $ch = bp_ga4_channel_group($row['d'][1]);
            $add($monthly, substr($ymd, 0, 6),      $ch, $row['m']);
            $add($weekly,  bp_ga4_week_key($ymd),   $ch, $row['m']);
            if ($ymd >= $dailyCutoff) $add($daily, $ymd, $ch, $row['m']);
        }
    }

    if (empty($monthly)) return false;

    // Merge each grain, guarded against a collapsed pull wiping rich history.
    // $pruneDays > 0 caps the store to the most recent N days (used for the daily grain).
    $mergeGuarded = function ($optKey, $fresh, $minStored, $minFresh, $pruneDays = 0) {
        $store = get_option($optKey);
        if (!is_array($store)) $store = [];
        if (count($store) >= $minStored && count($fresh) < max($minFresh, count($store) * 0.3)) {
            error_log("GA4 channel {$optKey} collapsed: " . count($fresh) . ' vs stored ' . count($store) . ' — skipped.');
            return;
        }
        foreach ($fresh as $k => $chs) $store[$k] = $chs;
        krsort($store);
        if ($pruneDays > 0) {
            $cut = date('Ymd', strtotime("-{$pruneDays} days"));
            foreach (array_keys($store) as $k) if ((string) $k < $cut) unset($store[$k]);
        }
        update_option($optKey, $store, false);
    };

    $mergeGuarded('bp_ga4_channel_history',        $monthly, 6,  2);
    $mergeGuarded('bp_ga4_channel_history_weekly', $weekly,  26, 4);
    $mergeGuarded('bp_ga4_channel_history_daily',  $daily,   60, 20, 520);

    return true;
}

/**
 * Daily REAL-USER speed history (append-only). Our front-end fires a join_group event per visit
 * tagged "pageID»device«seconds" (seconds = the later of load or LCP). This queries GA4 by
 * [date, groupId], parses device + speed, and stores a per-day per-device average load + % of
 * loads meeting target — the dense RUM time series the Site speed chart plots. Backfills over
 * GA4's event retention so history appears immediately, then accrues nightly.
 * Store: bp_ga4_speed_history[YYYYMMDD] = ['ml'=>mobile avg s, 'mt'=>mobile %target,
 *                                          'dl'=>desktop avg s, 'dt'=>desktop %target]. Tablet folds into mobile.
 */
function bp_ga4_collect_speed_history(BetaAnalyticsDataClient $client, $propertyId): bool {

    $years   = bp_ga4_years_to_pull();
    $targets = ['desktop' => 2.0, 'mobile' => 3.0, 'tablet' => 3.0];
    $cutoff  = date('Ymd', strtotime('-500 days'));

    $acc = [];  // $acc[$ymd][$device] = ['sum'=>float, 'cnt'=>int, 'fast'=>int]

    foreach (bp_ga4_year_ranges($years) as $range) {
        $rows = bp_ga4_run_report_all_rows($client, [
            'property'        => 'properties/' . $propertyId,
            'dateRanges'      => [new DateRange(['start_date' => $range['start'], 'end_date' => $range['end']])],
            'dimensions'      => [new Dimension(['name' => 'date']), new Dimension(['name' => 'groupId'])],
            'metrics'         => [new Metric(['name' => 'eventCount'])],
            'dimensionFilter' => bp_ga4_dimension_filter(),
        ]);
        foreach ($rows as $row) {
            $ymd = trim($row['d'][0]);
            if (strlen($ymd) !== 8 || $ymd < $cutoff) continue;
            if (!preg_match('/»(desktop|mobile|tablet)«([\d.]+)$/i', trim($row['d'][1]), $mm)) continue;
            $device = strtolower($mm[1]);
            $speed  = (float) $mm[2];
            if ($speed <= 0 || $speed > 30) continue;
            $cnt = (int) $row['m'][0];
            if ($cnt <= 0) continue;
            if (!isset($acc[$ymd][$device])) $acc[$ymd][$device] = ['sum' => 0.0, 'cnt' => 0, 'fast' => 0];
            $acc[$ymd][$device]['sum'] += $speed * $cnt;
            $acc[$ymd][$device]['cnt'] += $cnt;
            if ($speed <= ($targets[$device] ?? 3.0)) $acc[$ymd][$device]['fast'] += $cnt;
        }
    }

    if (empty($acc)) return false;

    $daily = [];
    foreach ($acc as $ymd => $devs) {
        $mob = ['sum' => 0.0, 'cnt' => 0, 'fast' => 0];   // mobile + tablet = touch
        foreach (['mobile', 'tablet'] as $d) {
            if (isset($devs[$d])) { $mob['sum'] += $devs[$d]['sum']; $mob['cnt'] += $devs[$d]['cnt']; $mob['fast'] += $devs[$d]['fast']; }
        }
        $desk = $devs['desktop'] ?? ['sum' => 0.0, 'cnt' => 0, 'fast' => 0];
        $rec  = [];
        if ($mob['cnt']  > 0) { $rec['ml'] = round($mob['sum']  / $mob['cnt'],  2); $rec['mt'] = (int) round($mob['fast']  / $mob['cnt']  * 100); }
        if ($desk['cnt'] > 0) { $rec['dl'] = round($desk['sum'] / $desk['cnt'], 2); $rec['dt'] = (int) round($desk['fast'] / $desk['cnt'] * 100); }
        if ($rec) $daily[$ymd] = $rec;
    }

    if (empty($daily)) return false;

    // Merge-guarded append (mirror the channel-history daily merge): don't let a collapsed pull wipe history.
    $store = get_option('bp_ga4_speed_history');
    if (!is_array($store)) $store = [];
    if (count($store) >= 60 && count($daily) < max(20, count($store) * 0.3)) {
        error_log('GA4 speed history collapsed: ' . count($daily) . ' vs stored ' . count($store) . ' — skipped.');
        return false;
    }
    foreach ($daily as $k => $v) $store[$k] = $v;
    krsort($store);
    $cut = date('Ymd', strtotime('-520 days'));
    foreach (array_keys($store) as $k) if ((string) $k < $cut) unset($store[$k]);
    update_option('bp_ga4_speed_history', $store, false);

    return true;
}

function bp_rollup_totals_from_daily(array $daily): array {
    $anchorTs = bp_ymd_to_ts(array_key_first($daily));
    $periods  = [
        'this_week'    => [1,  7],  'last_week'    => [8,  14],
        'this_month'   => [1, 30],  'last_month'   => [31, 60],
        'this_quarter' => [1, 90],  'last_quarter' => [91, 180],
    ];
    $rollups = [];
    foreach ($periods as $label => [$start, $end]) {
        $acc = ['sessions'=>0,'users'=>0,'newUsers'=>0,'engagedSessions'=>0,'pageviews'=>0,'engagementDuration'=>0.0];
        for ($i = $start; $i <= $end; $i++) {
            $key = date('Ymd', strtotime("-{$i} days", $anchorTs));
            if (!isset($daily[$key])) continue;
            foreach (['sessions','users','newUsers','engagedSessions','pageviews'] as $k) $acc[$k] += (int)$daily[$key][$k];
            $acc['engagementDuration'] += (float)$daily[$key]['engagementDuration'];
        }
        $s = $acc['sessions']; $u = $acc['users']; $e = $acc['engagedSessions'];
        $rollups[$label] = $acc + [
            'engagementRate'     => $s > 0 ? round(($e / $s) * 100, 2) : 0,
            'pagesPerSession'    => $s > 0 ? round($acc['pageviews'] / $s, 2) : 0,
            'avgSessionDuration' => $s > 0 ? round($acc['engagementDuration'] / $s, 2) : 0,
            'newUserPct'         => $u > 0 ? round(($acc['newUsers'] / $u) * 100, 2) : 0,
        ];
    }
    update_option('bp_ga4_rollups_clean', $rollups, false);
    return $rollups;
}

function bp_ga4_collect_simple_dimension(BetaAnalyticsDataClient $client, $propertyId, string $dimensionName, int $days, string $optionKey, int $limit = 50): bool {
    $rows = bp_ga4_run_report_all_rows($client, [
        'property'        => 'properties/' . $propertyId,
        'dateRanges'      => [new DateRange(['start_date' => date('Y-m-d', strtotime("-{$days} days")), 'end_date' => date('Y-m-d', strtotime('-1 day'))])],
        'dimensions'      => [new Dimension(['name' => $dimensionName])],
        'metrics'         => [new Metric(['name' => 'engagedSessions'])],
        'orderBys'        => [new OrderBy(['metric' => new MetricOrderBy(['metric_name' => 'engagedSessions']), 'desc' => true])],
        'dimensionFilter' => bp_ga4_dimension_filter(),
    ]);
    if (!$rows) return false;

    $existing     = get_option($optionKey);
    if (!is_array($existing)) $existing = [];
    $metricPrefix = ($optionKey === 'bp_ga4_pages_clean') ? 'page-views' : 'sessions';

    foreach ($rows as $row) {
        $dimVal = trim($row['d'][0]);
        if (!$dimVal || $dimVal === '(not set)') continue;
        if ($optionKey === 'bp_ga4_pages_clean') {
            $dimVal = trim(preg_replace('/\s+[•|]\s+[^•|]+$/', '', $dimVal));
        }
        if ($optionKey === 'bp_ga4_content_clean') {
            $dimVal = str_replace(' ', '-', $dimVal);
        }
        if (!$dimVal) continue;
        if (!isset($existing[$dimVal])) $existing[$dimVal] = [];
        $existing[$dimVal]["{$metricPrefix}-{$days}"] = (int)$row['m'][0];
    }

    // Merge any legacy space-keyed entries into their hyphenated equivalents
    if ($optionKey === 'bp_ga4_content_clean') {
        foreach ($existing as $key => $metrics) {
            $normalized = str_replace(' ', '-', $key);
            if ($normalized !== $key) {
                foreach ($metrics as $mk => $mv) {
                    $existing[$normalized][$mk] = ($existing[$normalized][$mk] ?? 0) + (int)$mv;
                }
                unset($existing[$key]);
            }
        }
    }

    update_option($optionKey, $existing, false);
    return true;
}

/**
 * Device × screen-width cross-tab. The ONLY reliable way to separate a small laptop from a
 * large tablet at the same pixel width: GA4 classifies the device (deviceCategory); width alone
 * can't. Stored as "device|WxH" => [engaged sessions per rolling window], rebuilt fresh each run
 * so resolutions that drop out don't linger. Feeds the per-device width donuts on the Analytics page.
 */
function bp_ga4_collect_device_width(BetaAnalyticsDataClient $client, $propertyId): bool {
    $fresh = [];
    foreach ([7, 30, 90, 180, 365] as $days) {
        $rows = bp_ga4_run_report_all_rows($client, [
            'property'        => 'properties/' . $propertyId,
            'dateRanges'      => [new DateRange(['start_date' => date('Y-m-d', strtotime("-{$days} days")), 'end_date' => date('Y-m-d', strtotime('-1 day'))])],
            'dimensions'      => [new Dimension(['name' => 'deviceCategory']), new Dimension(['name' => 'screenResolution'])],
            'metrics'         => [new Metric(['name' => 'engagedSessions'])],
            'dimensionFilter' => bp_ga4_dimension_filter(),
        ]);
        if (!$rows) continue;
        foreach ($rows as $row) {
            $device = strtolower(trim($row['d'][0]));
            $res    = trim($row['d'][1]);
            if (!$device || $device === '(not set)') continue;
            if (!preg_match('/^\d+x\d+$/', $res)) continue;   // skip "(not set)" / malformed
            $val = (int)$row['m'][0];
            if ($val <= 0) continue;
            $key = $device . '|' . $res;
            if (!isset($fresh[$key])) $fresh[$key] = [];
            $fresh[$key]["sessions-{$days}"] = $val;
        }
    }
    if (empty($fresh)) return false;
    update_option('bp_ga4_device_width_clean', $fresh, false);
    return true;
}

function bp_ga4_collect_speed_data(BetaAnalyticsDataClient $client, $propertyId) {
    $rows = bp_ga4_run_report_all_rows($client, [
        'property'        => 'properties/' . $propertyId,
        'dateRanges'      => [new DateRange(['start_date' => date('Y-m-d', strtotime('-365 days')), 'end_date' => date('Y-m-d', strtotime('-1 day'))])],
        'dimensions'      => [new Dimension(['name'=>'groupId']), new Dimension(['name'=>'date'])],
        'metrics'         => [new Metric(['name'=>'eventCount'])],
        'dimensionFilter' => bp_ga4_dimension_filter(),
    ]);

    $targets  = ['desktop'=>2.0,'mobile'=>3.0,'tablet'=>3.0];
    $periods  = [7, 30, 90, 180, 365];
    $cutoffs  = [];
    foreach ($periods as $p) $cutoffs[$p] = date('Ymd', strtotime("-{$p} days"));

    $byPeriod = [];
    foreach ($periods as $p) {
        $byPeriod[$p] = ['desktop'=>['total'=>0.0,'count'=>0,'fast'=>0],'mobile'=>['total'=>0.0,'count'=>0,'fast'=>0],'tablet'=>['total'=>0.0,'count'=>0,'fast'=>0]];
    }

    foreach ($rows as $row) {
        $groupId    = trim($row['d'][0]);
        $date       = $row['d'][1];
        $eventCount = (int)$row['m'][0];
        if (!$groupId || $groupId === '(not set)') continue;
        if (!preg_match('/»(desktop|mobile|tablet)«([\d.]+)$/i', $groupId, $m)) continue;
        $device = strtolower($m[1]);
        $speed  = (float)$m[2];
        if ($speed <= 0 || $speed > 30) continue;
        foreach ($periods as $p) {
            if ($date >= $cutoffs[$p]) {
                $byPeriod[$p][$device]['total'] += $speed * $eventCount;
                $byPeriod[$p][$device]['count'] += $eventCount;
                if ($speed <= ($targets[$device] ?? 3.0)) $byPeriod[$p][$device]['fast'] += $eventCount;
            }
        }
    }

    $existing = get_option('bp_ga4_speed_clean');
    if (!is_array($existing)) $existing = [];
    foreach ($periods as $p) {
        foreach ($byPeriod[$p] as $device => $data) {
            if ($data['count'] === 0) continue;
            if (!isset($existing[$device])) $existing[$device] = [];
            $existing[$device]["avg-{$p}"]    = round($data['total'] / $data['count'], 2);
            $existing[$device]["target-{$p}"] = round(($data['fast'] / $data['count']) * 100, 1);
            $existing[$device]["count-{$p}"]  = $data['count'];
            $existing[$device]['target']      = $targets[$device];
        }
    }
    update_option('bp_ga4_speed_clean', $existing, false);
    return $existing;
}

function bp_ga4_prune_clean_option(string $optionKey): void {
    $data = get_option($optionKey);
    if (!is_array($data)) return;
    foreach ($data as $dimVal => $metrics) {
        if (!is_array($metrics) || array_sum($metrics) === 0) unset($data[$dimVal]);
    }
    update_option($optionKey, $data, false);
}

function bp_ga4_build_tracked_elements(): void {

    $content = get_option('bp_ga4_content_clean');
    $daily   = get_option('bp_ga4_daily_clean');

    if (!is_array($content) || !is_array($daily)) return;

    $periods  = [7, 30, 90, 180, 365];
    $engaged  = [];

    foreach ($periods as $p) {
        $cutoff = date('Ymd', strtotime("-{$p} days"));
        $total  = 0;
        foreach ($daily as $date => $data) {
            if ($date >= $cutoff) $total += (int)($data['engagedSessions'] ?? 0);
        }
        $engaged[$p] = $total;
    }

    $result = [];

    foreach ($content as $key => $metrics) {
        if (!is_array($metrics) || strpos($key, 'track-') !== 0) continue;
        $element = substr($key, strlen('track-'));
        foreach ($periods as $p) {
            $sessions = (int)($metrics["sessions-{$p}"] ?? 0);
            if ($engaged[$p] > 0) {
                $result[$element]["sessions-{$p}"] = number_format(($sessions / $engaged[$p]) * 100, 1) . '%';
            }
        }
    }

    if (!empty($result)) update_site_option('bp_ga4_tracked_elements', $result);
}

/**
 * City → state map. GA4's `city` dimension is just a name ("Allen"), which is ambiguous for both
 * labels and geocoding. Pull city × region (365d), keep the dominant region per city, store the
 * 2-letter abbreviation in bp_ga4_city_state_map. Feeds bp_append_state_to_city() (Locations widget
 * labels) AND disambiguates geocoding below.
 */
function bp_ga4_collect_city_regions(BetaAnalyticsDataClient $client, $propertyId): bool {
    $rows = bp_ga4_run_report_all_rows($client, [
        'property'        => 'properties/' . $propertyId,
        'dateRanges'      => [new DateRange(['start_date' => date('Y-m-d', strtotime('-365 days')), 'end_date' => date('Y-m-d', strtotime('-1 day'))])],
        'dimensions'      => [new Dimension(['name' => 'city']), new Dimension(['name' => 'region'])],
        'metrics'         => [new Metric(['name' => 'engagedSessions'])],
        'orderBys'        => [new OrderBy(['metric' => new MetricOrderBy(['metric_name' => 'engagedSessions']), 'desc' => true])],
        'dimensionFilter' => bp_ga4_dimension_filter(),
    ]);
    if (!$rows) return false;

    static $abbr = [
        'Alabama'=>'AL','Alaska'=>'AK','Arizona'=>'AZ','Arkansas'=>'AR','California'=>'CA','Colorado'=>'CO',
        'Connecticut'=>'CT','Delaware'=>'DE','District of Columbia'=>'DC','Florida'=>'FL','Georgia'=>'GA',
        'Hawaii'=>'HI','Idaho'=>'ID','Illinois'=>'IL','Indiana'=>'IN','Iowa'=>'IA','Kansas'=>'KS','Kentucky'=>'KY',
        'Louisiana'=>'LA','Maine'=>'ME','Maryland'=>'MD','Massachusetts'=>'MA','Michigan'=>'MI','Minnesota'=>'MN',
        'Mississippi'=>'MS','Missouri'=>'MO','Montana'=>'MT','Nebraska'=>'NE','Nevada'=>'NV','New Hampshire'=>'NH',
        'New Jersey'=>'NJ','New Mexico'=>'NM','New York'=>'NY','North Carolina'=>'NC','North Dakota'=>'ND','Ohio'=>'OH',
        'Oklahoma'=>'OK','Oregon'=>'OR','Pennsylvania'=>'PA','Rhode Island'=>'RI','South Carolina'=>'SC',
        'South Dakota'=>'SD','Tennessee'=>'TN','Texas'=>'TX','Utah'=>'UT','Vermont'=>'VT','Virginia'=>'VA',
        'Washington'=>'WA','West Virginia'=>'WV','Wisconsin'=>'WI','Wyoming'=>'WY',
    ];

    $best = []; // city => [region, sessions]  (rows are desc, so first seen wins the tie)
    foreach ($rows as $row) {
        $city   = trim($row['d'][0]);
        $region = trim($row['d'][1]);
        $val    = (int)$row['m'][0];
        if (!$city || $city === '(not set)' || !$region || $region === '(not set)') continue;
        if (isset($best[$city]) && $best[$city][1] >= $val) continue;
        $best[$city] = [$region, $val];
    }
    if (!$best) return false;

    $map = [];
    foreach ($best as $city => [$region, $_]) {
        $map[$city] = $abbr[$region] ?? $region;
    }
    update_option('bp_ga4_city_state_map', $map, false);
    return true;
}

/**
 * Monthly city session history — the time series behind the animated Analytics map. Unlike the
 * rolling snapshots (bp_ga4_locations_clean), this is a real per-month breakdown so the map can play
 * through time. One report (yearMonth × city, engagedSessions) over the last N months; we keep the
 * top cities overall (by total) and their monthly values. Stored as [city => ['YYYYMM' => sessions]].
 */
function bp_ga4_collect_locations_history(BetaAnalyticsDataClient $client, $propertyId, int $months = 36): bool {
    $start = date('Y-m-01', strtotime('-' . ($months - 1) . ' months'));
    $rows  = bp_ga4_run_report_all_rows($client, [
        'property'        => 'properties/' . $propertyId,
        'dateRanges'      => [new DateRange(['start_date' => $start, 'end_date' => date('Y-m-d', strtotime('-1 day'))])],
        'dimensions'      => [new Dimension(['name' => 'yearMonth']), new Dimension(['name' => 'city'])],
        'metrics'         => [new Metric(['name' => 'engagedSessions'])],
        'dimensionFilter' => bp_ga4_dimension_filter(),
    ]);
    if (!$rows) return false;

    $byCity = []; $cityTotal = [];
    foreach ($rows as $row) {
        $ym   = trim($row['d'][0]);
        $city = trim($row['d'][1]);
        $v    = (int) $row['m'][0];
        if (!$city || $city === '(not set)' || !preg_match('/^\d{6}$/', $ym) || $v <= 0) continue;
        $byCity[$city][$ym]  = ($byCity[$city][$ym] ?? 0) + $v;
        $cityTotal[$city]    = ($cityTotal[$city] ?? 0) + $v;
    }
    if (!$cityTotal) return false;

    arsort($cityTotal);
    $top = array_slice(array_keys($cityTotal), 0, 60);   // bound the payload to the busiest cities
    $out = [];
    foreach ($top as $city) $out[$city] = $byCity[$city];

    update_option('bp_ga4_locations_history', $out, false);
    return true;
}

/**
 * Per-page pageview history at THREE grains (monthly / weekly / daily) — the time series behind the
 * Analytics "Page trends" chart, so it follows the Daily/Weekly/Monthly toggle like the traffic
 * graph. We first pick the top pages (from the bp_ga4_pages_clean snapshot), then pull one
 * [date × pagePath] report FILTERED to just those paths (keeps it bounded) and roll it up into the
 * three grains — mirroring bp_ga4_collect_channel_history. Stored as [periodKey][pagePath] => views;
 * daily capped to ~520 days. Path keys match bp_ga4_pages_clean so labels match the widget.
 */
function bp_ga4_collect_pages_history(BetaAnalyticsDataClient $client, $propertyId): bool {
    $clean = get_option('bp_ga4_pages_clean');
    if (!is_array($clean) || !$clean) return false;

    $rank = [];
    foreach ($clean as $path => $m) {
        if (!is_array($m)) continue;
        $rank[(string) $path] = (int) ($m['page-views-365'] ?? $m['page-views-90'] ?? $m['page-views-30'] ?? 0);
    }
    arsort($rank);
    $top = array_values(array_filter(array_slice(array_keys($rank), 0, 10), function ($p) { return $p !== ''; }));
    if (!$top) return false;

    // Existing US/exclude-cities filter AND pagePath IN (top pages).
    $filter = new FilterExpression([
        'and_group' => new FilterExpressionList(['expressions' => [
            bp_ga4_dimension_filter(),
            new FilterExpression(['filter' => new Filter([
                'field_name'     => 'pagePath',
                'in_list_filter' => new InListFilter(['values' => $top, 'case_sensitive' => false]),
            ])]),
        ]]),
    ]);

    $years   = bp_ga4_years_to_pull();
    $monthly = []; $weekly = []; $daily = [];
    $cutoff  = date('Ymd', strtotime('-500 days'));

    foreach (bp_ga4_year_ranges($years) as $range) {
        $rows = bp_ga4_run_report_all_rows($client, [
            'property'        => 'properties/' . $propertyId,
            'dateRanges'      => [new DateRange(['start_date' => $range['start'], 'end_date' => $range['end']])],
            'dimensions'      => [new Dimension(['name' => 'date']), new Dimension(['name' => 'pagePath'])],
            'metrics'         => [new Metric(['name' => 'screenPageViews'])],
            'dimensionFilter' => $filter,
        ]);
        foreach ($rows as $row) {
            $ymd = trim($row['d'][0]);
            if (strlen($ymd) !== 8) continue;
            $path = trim(preg_replace('/\s+[•|]\s+[^•|]+$/', '', $row['d'][1]));
            if ($path === '') continue;
            $v = (int) $row['m'][0];
            if ($v <= 0) continue;
            $mk = substr($ymd, 0, 6); $wk = bp_ga4_week_key($ymd);
            $monthly[$mk][$path] = ($monthly[$mk][$path] ?? 0) + $v;
            $weekly[$wk][$path]  = ($weekly[$wk][$path] ?? 0) + $v;
            if ($ymd >= $cutoff) $daily[$ymd][$path] = ($daily[$ymd][$path] ?? 0) + $v;
        }
    }
    if (!$monthly) return false;

    update_option('bp_ga4_pages_history',        $monthly, false);
    update_option('bp_ga4_pages_history_weekly', $weekly,  false);
    update_option('bp_ga4_pages_history_daily',  $daily,   false);
    return true;
}

/**
 * Scroll-depth history — the time series behind the "Content Visibility" chart. The site fires GA4
 * unlock_achievement events with achievement_id "{postID}-{threshold}" ({postID}-init on load, then
 * -20/-30/…/-100 as the visitor scrolls). We pull [period × achievementId] engagedSessions (same
 * metric the snapshot widget uses), sum across pages per threshold, and store per-period counts incl.
 * `init` (the denominator). Monthly comes from a yearMonth pull (36mo); daily+weekly share one date
 * pull (bounded to 180d — achievementId is high-cardinality, so we don't pull it date-level for years).
 * Stored as [periodKey][threshold] => engagedSessions (threshold ∈ init,20,30,…,100).
 */
function bp_ga4_collect_achievements_history(BetaAnalyticsDataClient $client, $propertyId): bool {
    $threshSet = array_flip(['init', '20', '30', '40', '50', '60', '70', '80', '90', '100']);

    // One pass over [period × achievementId] fills BOTH the scroll-depth store (…-init/-20…-100) and
    // the tracked-events store (track-*/conversion-* — component interactions + conversions).
    $accumulate = function (array $rows, callable $keyer, array &$scroll, array &$events) use ($threshSet) {
        foreach ($rows as $row) {
            $period = trim($row['d'][0]);
            $id     = str_replace(' ', '-', trim($row['d'][1]));   // match the snapshot's normalisation
            if ($id === '') continue;
            $v = (int) $row['m'][0];
            if ($v <= 0) continue;
            $pk = $keyer($period);
            if (strncmp($id, 'track-', 6) === 0 || strncmp($id, 'conversion-', 11) === 0) {
                $events[$pk][$id] = ($events[$pk][$id] ?? 0) + $v;   // full key, e.g. track-financing / conversion-phone-calls
                continue;
            }
            $suffix = substr($id, strrpos($id, '-') + 1);          // "{postID}-60" → "60"; "…-init" → "init"
            if (!isset($threshSet[$suffix])) continue;
            $scroll[$pk][$suffix] = ($scroll[$pk][$suffix] ?? 0) + $v;
        }
    };

    $report = function ($dim, $withAchievement, $start) use ($client, $propertyId) {
        $dims = [new Dimension(['name' => $dim])];
        if ($withAchievement) $dims[] = new Dimension(['name' => 'achievementId']);
        return bp_ga4_run_report_all_rows($client, [
            'property'        => 'properties/' . $propertyId,
            'dateRanges'      => [new DateRange(['start_date' => $start, 'end_date' => date('Y-m-d', strtotime('-1 day'))])],
            'dimensions'      => $dims,
            'metrics'         => [new Metric(['name' => 'engagedSessions'])],
            'dimensionFilter' => bp_ga4_dimension_filter(),
        ]);
    };
    // Total engaged sessions per period — the denominator the component-% needs (matches the widget).
    $addEngaged = function (array $rows, callable $keyer, array &$events) {
        foreach ($rows as $row) {
            $v = (int) $row['m'][0];
            if ($v <= 0) continue;
            $pk = $keyer(trim($row['d'][0]));
            $events[$pk]['_engaged'] = ($events[$pk]['_engaged'] ?? 0) + $v;
        }
    };

    $mStart = date('Y-m-01', strtotime('-35 months'));
    $dStart = date('Y-m-d', strtotime('-180 days'));
    $ident  = function ($p) { return $p; };

    // Monthly (deep) from yearMonth; daily + weekly (recent) share one bounded date pull.
    $scrollM = []; $scrollD = []; $scrollW = [];
    $eventsM = []; $eventsD = []; $eventsW = [];
    $accumulate( $report('yearMonth', true, $mStart), $ident, $scrollM, $eventsM );
    $dRows = $report('date', true, $dStart);
    $accumulate( $dRows, $ident, $scrollD, $eventsD );
    $accumulate( $dRows, 'bp_ga4_week_key', $scrollW, $eventsW );

    // Engaged-session denominators (no achievementId dimension → tiny queries).
    $addEngaged( $report('yearMonth', false, $mStart), $ident, $eventsM );
    $eDRows = $report('date', false, $dStart);
    $addEngaged( $eDRows, $ident, $eventsD );
    $addEngaged( $eDRows, 'bp_ga4_week_key', $eventsW );

    if (!$scrollM && !$scrollD && !$eventsM && !$eventsD) return false;
    if ($scrollM) update_option('bp_ga4_scroll_history',        $scrollM, false);
    if ($scrollD) update_option('bp_ga4_scroll_history_daily',  $scrollD, false);
    if ($scrollW) update_option('bp_ga4_scroll_history_weekly', $scrollW, false);
    if ($eventsM) update_option('bp_ga4_events_history',        $eventsM, false);
    if ($eventsD) update_option('bp_ga4_events_history_daily',  $eventsD, false);
    if ($eventsW) update_option('bp_ga4_events_history_weekly', $eventsW, false);
    return true;
}

/**
 * Lighthouse (lab) collector. Every ~3 days per site (its own self-gate, so a manual "refresh stats"
 * doesn't fire a slow ~30s call), pull PageSpeed Insights v5 for the home URL on mobile + desktop across
 * ALL four categories, and store the trend of every score/metric the Analytics "Lighthouse" chart plots:
 * the four category scores (Performance, Accessibility, Best Practices, SEO) plus the five performance
 * metrics (FCP, Speed Index, LCP, TBT, CLS). One PSI call per strategy runs Lighthouse once and scores
 * all categories. Stored incrementally per strategy so a mid-run PHP timeout still persists what we got.
 * Store: bp_cwv_lab_history[YYYYMMDD][metric] = ['m'=>mobile, 'd'=>desktop]. metric ∈ perf/acc/best/seo
 * (0–100), fcp/si/lcp (seconds), tbt (ms), cls (unitless).
 */
function bp_cwv_collect_lab(): bool {
    $force = (bool) get_option('bp_force_cwv_lab', false);
    if ($force) delete_option('bp_force_cwv_lab');
    if (!$force) {
        $next = (int) get_option('bp_cwv_lab_next', 0);
        if ($next > 0 && time() < $next) return false;
    }
    update_option('bp_cwv_lab_time', time(), false);
    update_option('bp_cwv_lab_next', time() + 3 * DAY_IN_SECONDS + rand(0, 6 * HOUR_IN_SECONDS), false);

    if (!defined('_PLACES_API') || !_PLACES_API) return false;
    $url   = home_url('/');
    $today = date('Ymd');
    $any   = false;
    foreach (['mobile' => 'm', 'desktop' => 'd'] as $strategy => $short) {
        $api  = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?url=' . urlencode($url)
              . '&strategy=' . $strategy
              . '&category=performance&category=accessibility&category=best-practices&category=seo'
              . '&key=' . _PLACES_API;
        $resp = wp_remote_get($api, ['timeout' => 60]);
        if (is_wp_error($resp)) continue;
        $data   = json_decode(wp_remote_retrieve_body($resp), true);
        $lh     = $data['lighthouseResult'] ?? null;
        if (!is_array($lh)) continue;
        $audits = $lh['audits']     ?? [];
        $cats   = $lh['categories'] ?? [];
        $num = function ($k) use ($audits) { return isset($audits[$k]['numericValue']) ? (float) $audits[$k]['numericValue'] : null; };
        $scr = function ($k) use ($cats) { return isset($cats[$k]['score']) && $cats[$k]['score'] !== null ? (int) round(((float) $cats[$k]['score']) * 100) : null; };

        $fcp = $num('first-contentful-paint');    // ms
        $si  = $num('speed-index');               // ms
        $lcp = $num('largest-contentful-paint');  // ms
        $tbt = $num('total-blocking-time');       // ms
        $cls = $num('cumulative-layout-shift');   // unitless
        $vals = [
            'perf' => $scr('performance'),
            'acc'  => $scr('accessibility'),
            'best' => $scr('best-practices'),
            'seo'  => $scr('seo'),
            'fcp'  => $fcp !== null ? round($fcp / 1000, 2) : null,   // ms → s
            'si'   => $si  !== null ? round($si  / 1000, 2) : null,   // ms → s
            'lcp'  => $lcp !== null ? round($lcp / 1000, 2) : null,   // ms → s
            'tbt'  => $tbt !== null ? (int) round($tbt) : null,       // ms
            'cls'  => $cls !== null ? round($cls, 3) : null,          // unitless
        ];

        // Store incrementally after each strategy, so a mid-run PHP timeout still persists what we got.
        $store = get_option('bp_cwv_lab_history');
        if (!is_array($store)) $store = [];
        if (!isset($store[$today]) || !is_array($store[$today])) $store[$today] = [];
        foreach ($vals as $mk => $v) {
            if ($v === null) continue;
            $store[$today][$mk][$short] = $v;
            $any = true;
        }
        krsort($store);
        $cut = date('Ymd', strtotime('-520 days'));
        foreach (array_keys($store) as $k) if ((string) $k < $cut) unset($store[$k]);
        update_option('bp_cwv_lab_history', $store, false);
    }
    return $any;
}

/**
 * Audit-derived metrics on a 3-day cadence (Search Console, backlinks, content counts, GBP reviews) →
 * their own time-series options, graphed on the Analytics page. Mirrors bp_cwv_collect_lab: one shared
 * self-gate, each sub-collector in its own try/catch so one failure can't sink the rest. The heavier
 * Site Audit still runs its full ~90-day pass separately; this just keeps the graph-worthy numbers fresh.
 */
function bp_collect_audit_metrics(): void {
    $force = (bool) get_option('bp_force_audit_metrics', false);
    if ($force) delete_option('bp_force_audit_metrics');
    if (!$force) {
        $next = (int) get_option('bp_audit_metrics_next', 0);
        if ($next > 0 && time() < $next) return;
    }
    update_option('bp_audit_metrics_time', time(), false);
    update_option('bp_audit_metrics_next', time() + 3 * DAY_IN_SECONDS + rand(0, 6 * HOUR_IN_SECONDS), false);

    foreach (['bp_content_collect_counts', 'bp_gbp_collect_stats', 'bp_gbp_collect_performance', 'bp_gsc_collect_totals', 'bp_gsc_collect_links', 'bp_kw_collect_bands', 'bp_audit_measure_impacts'] as $fn) {
        try { $fn(); } catch (\Throwable $e) { error_log("$fn failed: " . $e->getMessage()); }
    }
}

/** Shared helper: store a daily-keyed snapshot/series into an option, ksort + cap length. */
function bp_audit_metric_store(string $optKey, string $dayKey, array $rec, int $keep = 400): void {
    if (!$rec) return;
    $store = get_option($optKey);
    if (!is_array($store)) $store = [];
    $store[$dayKey] = $rec;
    ksort($store);
    if (count($store) > $keep) $store = array_slice($store, -$keep, null, true);
    update_option($optKey, $store, false);
}

/** Shared helper: mint a Search Console access token from the GA4 service account (webmasters.readonly). */
function bp_gsc_token() {
    // bp_get_google_access_token lives in functions-chron-helpers.php, which the manual "refresh stats"
    // path doesn't load — pull it in so GSC works on every invocation, not just the nightly orchestrator.
    if (!function_exists('bp_get_google_access_token')) {
        $f = get_template_directory() . '/functions-chron-helpers.php';
        if (file_exists($f)) require_once $f;
    }
    if (!defined('GA4_SERVICE_ACCOUNT_JSON') || !function_exists('bp_get_google_access_token')) return null;
    $credentials = json_decode(base64_decode(GA4_SERVICE_ACCOUNT_JSON), true);
    if (!is_array($credentials)) return null;
    return bp_get_google_access_token($credentials, ['https://www.googleapis.com/auth/webmasters.readonly']) ?: null;
}

/** Search Console — per-day clicks / impressions / position over the trailing ~90 days (US), merge-appended.
 *  CTR is derived at render time from clicks ÷ impressions. Store: bp_gsc_totals_history[YYYYMMDD]. */
function bp_gsc_collect_totals(): void {
    $rolling = bp2_rolling_collection_enabled();
    $token = bp_gsc_token();
    if (!$token) {
        if ($rolling) BP2_Marketing::record_days('bp_gsc_totals_history', []);
        return;
    }
    $siteUrl = 'sc-domain:' . str_replace(['https://', 'http://'], '', get_bloginfo('url'));
    $body = wp_json_encode([
        'startDate'             => date('Y-m-d', strtotime('-93 days')),
        'endDate'               => date('Y-m-d', strtotime('-1 day')),
        'dimensions'            => ['date'],
        'rowLimit'              => 1000,
        'dimensionFilterGroups' => [['filters' => [['dimension' => 'country', 'operator' => 'equals', 'expression' => 'usa']]]],
    ]);
    $resp = wp_remote_post('https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($siteUrl) . '/searchAnalytics/query', [
        'timeout' => 20,
        'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
        'body'    => $body,
    ]);
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
        if ($rolling) BP2_Marketing::record_days('bp_gsc_totals_history', []);
        return;
    }
    $data  = json_decode(wp_remote_retrieve_body($resp), true);
    $store = get_option('bp_gsc_totals_history');
    if (!is_array($store)) $store = [];
    $observed = [];
    foreach ($data['rows'] ?? [] as $row) {
        $d = str_replace('-', '', $row['keys'][0] ?? '');   // YYYY-MM-DD → YYYYMMDD
        if (strlen($d) !== 8) continue;
        if ($rolling && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $row['keys'][0])) {
            $observed[$d] = isset($observed[$d]) ? [] : $row;
        }
        $store[$d] = [
            'clicks'      => (int) ($row['clicks'] ?? 0),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'position'    => round((float) ($row['position'] ?? 0), 1),
        ];
    }
    ksort($store);
    if (count($store) > 400) $store = array_slice($store, -400, null, true);
    update_option('bp_gsc_totals_history', $store, false);
    if ($rolling) BP2_Marketing::record_days('bp_gsc_totals_history', $observed);
}

/** Search Console URL Inspection — indexed vs not-indexed counts over the site's real indexable pages: core
 *  content (pages/posts/landing/universal) PLUS the jobsite_geo /service/ landing pages, which are the
 *  jobsite_geo-services TERM archives — NOT the individual jobsite posts (those 301 to /service/). A site with
 *  300 jobsites usually has only ~20–30 /service/ pages, so the counts are small and a weekly pass is cheap.
 *  Each run inspects the least-recently-checked batch, oldest first, sized max(25, ceil(total / 4)) and hard-
 *  capped at 50 — so small sites (≤25 pages) check EVERYTHING weekly, mid sites cycle in a couple weeks, and the
 *  ceil/4 rotation only kicks in for a site with a ton of pages (and the cap keeps even those from 502ing one
 *  request). Per-page status lives in post meta / term meta; the snapshot is recomputed from ALL of it, so the
 *  dashboard shows the true site total. Runs on each Chron C pass; self-gates to weekly (phase-shifted per site).
 *  $force (a manual Chron C run) inspects now, rate-limited to once/7d via bp_gsc_coverage_forced_until. Needs the
 *  service account to be an OWNER/FULL user of the property (a 403 on the first URL = only Restricted).
 *  Store: bp_gsc_coverage_history[YYYYMMDD] = ['indexed','not_indexed','total','reasons'=>[coverageState=>n],
 *  'groups'=>[main|secondary|blog|jobsite=>['i'=>,'n'=>]]] — see bp_gsc_coverage_by_group(). */
function bp_gsc_collect_index_coverage(bool $force = false): void {
    // WHY THIS IS NOT A WEEKLY ALL-OR-NOTHING BURST ANYMORE (2026-11-20): the old version inspected a 25–50 URL
    // batch and only saved the snapshot + advanced the weekly gate AFTER the whole loop. Live, the Chron C request
    // got killed ~10 inspections in (it runs after the rest of the analytics work), so every night re-stamped a
    // few pages, never reached the save, and never moved the gate — a month in, no site had a single snapshot.
    // Now: every pass inspects only pages not checked in 7 days, stops on a time budget, and ALWAYS saves today's
    // snapshot from the per-URL stamps (cheap DB tally) — so the trend line gets a point every night.
    $now     = time();
    $started = microtime(true);
    $reqT0   = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $started);
    $outOfTime = static function () use ($started, $reqT0) {
        $t = microtime(true);
        return ($t - $started) > 20 || ($t - $reqT0) > 40;                                      // stay well under WPE's 60s
    };

    $token   = bp_gsc_token();
    $targets = $token ? bp_gsc_coverage_targets() : [];                                         // oldest-first, already capped
    $fresh   = $now - 7 * DAY_IN_SECONDS;
    if (!$force) $targets = array_values(array_filter($targets, static function ($t) use ($fresh) { return $t['ts'] < $fresh; }));

    $siteUrl = 'sc-domain:' . str_replace(['https://', 'http://'], '', get_bloginfo('url'));
    $stamp = static function (array $t, string $key, $val) {
        $t['kind'] === 'term' ? update_term_meta($t['id'], $key, $val) : update_post_meta($t['id'], $key, $val);
    };
    $ok = 0;
    foreach ($targets as $t) {
        if ($outOfTime()) break;                                                                // rest waits for tomorrow
        $resp = wp_remote_post('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
            'timeout' => 6,
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            'body'    => wp_json_encode(['inspectionUrl' => $t['url'], 'siteUrl' => $siteUrl]),
        ]);
        $code = (int) wp_remote_retrieve_response_code($resp);
        if (is_wp_error($resp) || $code !== 200) {
            // 403 on the first URL = the service account isn't an Owner/Full user. Stop; don't advance the gate.
            if ($code === 403 && $ok === 0) { error_log('bp_gsc_coverage: 403 — service account needs Owner/Full access on ' . $siteUrl); break; }
            $stamp($t, '_bp_gsc_inspected', $now);                                               // transient fail — advance rotation past it
            continue;
        }
        $ok++;
        $isr = json_decode(wp_remote_retrieve_body($resp), true)['inspectionResult']['indexStatusResult'] ?? [];
        $stamp($t, '_bp_gsc_indexed',  (($isr['verdict'] ?? '') === 'PASS') ? '1' : '0');
        $stamp($t, '_bp_gsc_state',    sanitize_text_field($isr['coverageState'] ?? 'Unknown'));
        $stamp($t, '_bp_gsc_inspected', $now);
        // The rotation timestamp also advances on errors. Only attest a successful URL-specific result.
        if (defined('BP2_INTENT') && BP2_INTENT === true && defined('BP2_SEARCH') && BP2_SEARCH === true) {
            $verdict = $isr['verdict'] ?? '';
            $stamp($t, '_bp2_index_result', in_array($verdict, ['PASS','FAIL','NEUTRAL','PARTIAL'], true)
                ? [$now, $t['url'], $verdict === 'PASS' ? 'previous pass' : 'review'] : []);
        }
    }
    // Site-wide aggregate across post meta (core) + term meta (/service/ pages), split by page group. Saved every
    // pass (today's key is overwritten by later passes the same day) as long as ANY page has ever been checked.
    global $wpdb;
    $groups  = bp_gsc_coverage_by_group();
    $indexed = 0; $not = 0; $reasons = [];
    foreach ($groups as $g) { $indexed += $g['i']; $not += $g['n']; }
    if ($indexed + $not === 0) return;                                                          // nothing checked yet
    foreach ($wpdb->get_results("SELECT pm.meta_value v, COUNT(*) c FROM {$wpdb->postmeta} pm
        JOIN {$wpdb->posts} p  ON p.ID = pm.post_id AND p.post_status = 'publish'
        JOIN {$wpdb->postmeta} pi ON pi.post_id = pm.post_id AND pi.meta_key = '_bp_gsc_indexed' AND pi.meta_value = '0'
        WHERE pm.meta_key = '_bp_gsc_state' GROUP BY pm.meta_value") as $r) { $reasons[$r->v] = ($reasons[$r->v] ?? 0) + (int) $r->c; }
    foreach ($wpdb->get_results("SELECT tm.meta_value v, COUNT(*) c FROM {$wpdb->termmeta} tm
        JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'jobsite_geo-services'
        JOIN {$wpdb->termmeta} ti ON ti.term_id = tm.term_id AND ti.meta_key = '_bp_gsc_indexed' AND ti.meta_value = '0'
        WHERE tm.meta_key = '_bp_gsc_state' GROUP BY tm.meta_value") as $r) { $reasons[$r->v] = ($reasons[$r->v] ?? 0) + (int) $r->c; }
    arsort($reasons);

    bp_audit_metric_store('bp_gsc_coverage_history', date('Ymd'), [
        'indexed' => $indexed, 'not_indexed' => $not, 'total' => $indexed + $not, 'reasons' => $reasons, 'groups' => $groups,
    ], 400);
    delete_option('bp_gsc_coverage_next');                                                      // retired weekly gate
}

/** This run's targets, least-recently-inspected first: core content pages (post meta) + jobsite_geo /service/
 *  landing pages (the jobsite_geo-services TERM archives — never the individual jobsite posts, which 301 to
 *  them). Weekly batch = max(25, ceil(total / 4)), hard-capped at 50 so even a huge site never times out a
 *  request. Each item is ['kind'=>'post'|'term', 'id'=>int, 'url'=>string]. Filter bp_gsc_coverage_batch($n,$total). */
function bp_gsc_coverage_targets(): array {
    $items = [];

    $args = ['post_type' => ['page', 'post', 'landing', 'universal'], 'post_status' => 'publish',
             'posts_per_page' => 1000, 'fields' => 'ids', 'no_found_rows' => true];
    if (defined('BP_SEO_NOINDEX')) {
        $args['meta_query'] = ['relation' => 'OR',
            ['key' => BP_SEO_NOINDEX, 'compare' => 'NOT EXISTS'],
            ['key' => BP_SEO_NOINDEX, 'value' => '1', 'compare' => '!='],
        ];
    }
    foreach (get_posts($args) as $id) {
        $u = get_permalink($id);
        if ($u) $items[] = ['kind' => 'post', 'id' => (int) $id, 'url' => $u, 'ts' => (int) get_post_meta($id, '_bp_gsc_inspected', true)];
    }

    if (taxonomy_exists('jobsite_geo-services')) {
        $terms = get_terms(['taxonomy' => 'jobsite_geo-services', 'hide_empty' => true]);
        if (is_array($terms)) foreach ($terms as $term) {
            $u = get_term_link($term);
            if (!is_wp_error($u)) $items[] = ['kind' => 'term', 'id' => (int) $term->term_id, 'url' => $u, 'ts' => (int) get_term_meta($term->term_id, '_bp_gsc_inspected', true)];
        }
    }

    if (!$items) return [];
    usort($items, static function ($a, $b) { return $a['ts'] <=> $b['ts']; });                  // oldest (0 = never-checked) first
    $total = count($items);
    $batch = (int) min(max(25, (int) ceil($total / 4)), 50);
    $batch = max(1, (int) apply_filters('bp_gsc_coverage_batch', $batch, $total));
    return array_slice($items, 0, $batch);
}

/** Search Console Links — total backlinks (Σ per-domain link counts) + linking-domain count, 3-day snapshot.
 *  Uses the URL-prefix property form the audit uses. GSC refreshes link data slowly, so expect flat runs.
 *  Store: bp_gsc_links_history[YYYYMMDD] = ['backlinks'=>, 'domains'=>]. */
function bp_gsc_collect_links(): void {
    $token = bp_gsc_token();
    if (!$token) return;
    $siteUrl = get_bloginfo('url') . '/';
    $resp = wp_remote_get('https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($siteUrl) . '/links/topLinkers', [
        'timeout' => 20,
        'headers' => ['Authorization' => 'Bearer ' . $token],
    ]);
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) return;
    $data = json_decode(wp_remote_retrieve_body($resp), true);
    $backlinks = 0; $domains = 0;
    foreach ($data['topLinkers'] ?? [] as $l) {
        if (empty($l['domain'])) continue;
        $domains++;
        $backlinks += (int) ($l['total'] ?? 0);
    }
    if ($domains === 0 && $backlinks === 0) return;
    bp_audit_metric_store('bp_gsc_links_history', date('Ymd'), ['backlinks' => $backlinks, 'domains' => $domains]);
}

/** Content counts — published Blog / Jobsites / Galleries / Testimonials, 3-day snapshot.
 *  Store: bp_content_history[YYYYMMDD] = ['blog'=>, 'jobsites'=>, 'galleries'=>, 'testimonials'=>]. */
function bp_content_collect_counts(): void {
    $map = ['blog' => 'post', 'pages' => 'page', 'jobsites' => 'jobsite_geo', 'galleries' => 'galleries', 'testimonials' => 'testimonials'];
    $rec = [];
    foreach ($map as $key => $type) {
        if (!post_type_exists($type)) continue;
        $rec[$key] = (int) (wp_count_posts($type)->publish ?? 0);
    }
    // Images in the media library — sum the image/* mime buckets (skip the nested 'trash' object).
    $images = 0;
    foreach ((array) wp_count_attachments() as $mime => $n) {
        if (is_scalar($n) && strpos((string) $mime, 'image/') === 0) $images += (int) $n;
    }
    $rec['images'] = $images;
    bp_audit_metric_store('bp_content_history', date('Ymd'), $rec);
}

/** GBP reviews + rating — snapshot the values Chron A keeps in bp_gbp_update (summed across locations).
 *  Store: bp_gbp_stats_history[YYYYMMDD] = ['reviews'=>, 'rating'=>]. */
function bp_gbp_collect_stats(): void {
    $info = get_option('bp_gbp_update') ?: [];
    if (!is_array($info) || !$info) return;
    $ci   = customer_info();
    $pids = function_exists('ci_normalize_pids') ? ci_normalize_pids($ci['pid'] ?? []) : array_filter((array) ($ci['pid'] ?? []));
    // No pid configured? Fall back to whatever GBP locations Chron A actually synced into bp_gbp_update.
    if (!$pids) $pids = array_keys($info);
    $reviews = 0; $weighted = 0.0;
    foreach ($pids as $pid) {
        if (!isset($info[$pid]['google-reviews'])) continue;
        $r  = (int) $info[$pid]['google-reviews'];
        $rt = (float) ($info[$pid]['google-rating'] ?? 0);
        $reviews  += $r;
        $weighted += $rt * $r;
    }
    if ($reviews <= 0) return;
    bp_audit_metric_store('bp_gbp_stats_history', date('Ymd'), ['reviews' => $reviews, 'rating' => round($weighted / $reviews, 1)]);
}

/** GBP Performance — impressions / call clicks / website clicks / direction requests, as a recent daily
 *  series pulled through the GBP hub (which holds the business.manage token + this site's location id).
 *  Merge-appends the per-day map the hub returns. Store: bp_gbp_perf_history[YYYYMMDD]. */
function bp_gbp_collect_performance(): void {
    if (!function_exists('bpgbp_client_is_configured') || !bpgbp_client_is_configured()) return;
    if (!function_exists('bpgbp_client_get')) return;
    $rolling = bp2_rolling_collection_enabled();
    $resp = bpgbp_client_get($rolling ? 'performance&bp2_recent=1' : 'performance');
    if ($rolling) {
        $valid = is_array($resp) && ($resp['ok'] ?? null) === true
            && ($resp['bp2_site'] ?? null) === bpgbp_cfg('SITE_KEY') && is_array($resp['bp2_days'] ?? null);
        BP2_Marketing::record_days('bp_gbp_perf_history', $valid ? $resp['bp2_days'] : []);
    }
    if (is_wp_error($resp) || empty($resp['ok']) || empty($resp['metrics']) || !is_array($resp['metrics'])) return;
    $store = get_option('bp_gbp_perf_history');
    if (!is_array($store)) $store = [];
    foreach ($resp['metrics'] as $ymd => $rec) {
        if (strlen((string) $ymd) !== 8 || !is_array($rec)) continue;
        $store[(string) $ymd] = [
            'impressions' => (int) ($rec['impressions'] ?? 0),
            'calls'       => (int) ($rec['calls'] ?? 0),
            'website'     => (int) ($rec['website'] ?? 0),
            'directions'  => (int) ($rec['directions'] ?? 0),
        ];
    }
    ksort($store);
    if (count($store) > 400) $store = array_slice($store, -400, null, true);
    update_option('bp_gbp_perf_history', $store, false);
}

/** Keyword rankings — snapshot how many tracked keywords currently sit in each Google rank band
 *  (1–3 / 4–10 / 11–20 / 21+), from bp_kw_history (DataForSEO, Chron D). Each keyword's CURRENT rank is
 *  the latest date in its history; not-ranking (rank ≤ 0) is excluded. Store: bp_kw_bands_history[YYYYMMDD]. */
function bp_kw_collect_bands(): void {
    $history = get_option('bp_kw_history');
    if (!is_array($history) || !$history) return;
    $b = ['b1' => 0, 'b2' => 0, 'b3' => 0, 'b4' => 0];
    foreach ($history as $kh) {
        if (!is_array($kh) || !$kh) continue;
        ksort($kh);                       // dates ascending
        $rank = (int) end($kh);           // most recent reading
        if ($rank <= 0) continue;         // not ranking → not counted
        if     ($rank <= 3)  $b['b1']++;
        elseif ($rank <= 10) $b['b2']++;
        elseif ($rank <= 20) $b['b3']++;
        else                 $b['b4']++;
    }
    if ($b['b1'] + $b['b2'] + $b['b3'] + $b['b4'] === 0) return;
    bp_audit_metric_store('bp_kw_bands_history', date('Ymd'), $b);
}

/**
 * Geocode city names → lat/lng for the Analytics map. Reuses the site's existing Google geocoding
 * (_PLACES_API), restricted to the US. Results cache forever in bp_ga4_city_latlng
 * ([city => ['lat'=>..,'lng'=>..]], or ['lat'=>null] to remember a permanent miss). We geocode only
 * NEW cities, worst-case a handful per nightly run, capped so one run never blows the API budget.
 */
function bp_ga4_geocode_cities(): bool {
    if (!defined('_PLACES_API') || !_PLACES_API) return false;

    $cities = get_option('bp_ga4_locations_clean');
    if (!is_array($cities)) $cities = [];
    $history = get_option('bp_ga4_locations_history');   // animated-map cities need coords too
    if (!is_array($history)) $history = [];
    if (!$cities && !$history) return false;

    $cache = get_option('bp_ga4_city_latlng');
    if (!is_array($cache)) $cache = [];
    $states = get_option('bp_ga4_city_state_map');
    if (!is_array($states)) $states = [];

    // Prioritise by sessions so the busiest cities get coords first — snapshot totals, then any
    // history-only cities (their all-time total) so the timeline isn't missing bubbles.
    $rank = [];
    foreach ($cities as $city => $metrics) {
        if (!is_array($metrics)) continue;
        $rank[$city] = (int)($metrics['sessions-365'] ?? $metrics['sessions-90'] ?? $metrics['sessions-30'] ?? 0);
    }
    foreach ($history as $city => $series) {
        if (isset($rank[$city]) || !is_array($series)) continue;
        $rank[$city] = array_sum($series);
    }
    arsort($rank);

    $MAX_PER_RUN = 60;
    $done = 0;

    foreach (array_keys($rank) as $city) {
        if ($done >= $MAX_PER_RUN) break;
        if (array_key_exists($city, $cache)) continue;               // already resolved (hit or miss)

        $fail_key = 'bp_geo_city_fail_' . md5($city);
        if (get_transient($fail_key)) continue;                       // back off recent transient failures

        $query = $city . (isset($states[$city]) && $states[$city] ? ', ' . $states[$city] : '');
        $url   = 'https://maps.googleapis.com/maps/api/geocode/json?address=' . urlencode($query)
               . '&components=country:US&key=' . _PLACES_API;

        $response = wp_remote_get($url, ['timeout' => 10]);
        $done++;

        if (is_wp_error($response)) { set_transient($fail_key, true, HOUR_IN_SECONDS * 6); continue; }

        $data   = json_decode(wp_remote_retrieve_body($response), true);
        $status = is_array($data) ? ($data['status'] ?? '') : '';

        if ($status === 'OK' && isset($data['results'][0]['geometry']['location'])) {
            $loc = $data['results'][0]['geometry']['location'];
            $cache[$city] = ['lat' => round((float)$loc['lat'], 4), 'lng' => round((float)$loc['lng'], 4)];
        } elseif ($status === 'ZERO_RESULTS') {
            $cache[$city] = ['lat' => null];                          // remember the miss; don't retry every night
        } else {
            set_transient($fail_key, true, HOUR_IN_SECONDS * 6);      // OVER_QUERY_LIMIT / REQUEST_DENIED etc. — retry later
        }
    }

    update_option('bp_ga4_city_latlng', $cache, false);
    return true;
}

function bp_ga4_collect_all_clean(BetaAnalyticsDataClient $client, $propertyId): bool {

    // 1) Daily totals — 6 years
    $dailyTotals = bp_ga4_collect_daily_totals($client, $propertyId, bp_ga4_years_to_pull());
    if (!$dailyTotals) return false;
    bp_rollup_totals_from_daily($dailyTotals);

    // 1b) Per-channel monthly history (append-only source time series)
    bp_ga4_collect_channel_history($client, $propertyId);

    // 1c) Daily real-user speed history (append-only) — dense RUM load & %-target time series.
    bp_ga4_collect_speed_history($client, $propertyId);

    // 2) Dimension widgets across 5 time periods
    $dimensions = [
        ['sessionSourceMedium', 'bp_ga4_referrers_clean',  40],
        ['city',                'bp_ga4_locations_clean',  75],
        ['browser',             'bp_ga4_browsers_clean',   20],
        ['deviceCategory',      'bp_ga4_devices_clean',    10],
        ['screenResolution',    'bp_ga4_resolution_clean', 40],
        ['pagePath',            'bp_ga4_pages_clean',      50],
        ['achievementId',       'bp_ga4_content_clean',    50],
    ];

    foreach ([7, 30, 90, 180, 365] as $days) {
        foreach ($dimensions as [$dimName, $optKey, $limit]) {
            bp_ga4_collect_simple_dimension($client, $propertyId, $dimName, $days, $optKey, $limit);
        }
    }

    // 2b) Device × width cross-tab (real device type per screen width)
    bp_ga4_collect_device_width($client, $propertyId);

    // 3) Speed data
    bp_ga4_collect_speed_data($client, $propertyId);

    // 4) Prune zero-value entries
    foreach (array_column($dimensions, 1) as $optKey) {
        bp_ga4_prune_clean_option($optKey);
    }

    // 4b) City → state map (nicer labels), monthly city history (map), geocoded coords, page history
    bp_ga4_collect_city_regions($client, $propertyId);
    bp_ga4_collect_locations_history($client, $propertyId);
    bp_ga4_geocode_cities();
    bp_ga4_collect_pages_history($client, $propertyId);
    bp_ga4_collect_achievements_history($client, $propertyId);

    bp_ga4_build_tracked_elements();

    update_option('bp_ga4_last_collect_ts', time(), false);

    // 5) Customer Check-In Emails
    require_once get_template_directory() . '/functions-customer-checkins.php';
    bp_run_customer_checkins();

    // 6) GSC Top Queries + query × page pairs (AI Site Audit search opportunities)
    bp_gsc_collect_top_queries();
    bp_gsc_collect_query_pages();

    return true;
}
