<?php
defined('ABSPATH') || exit;
if(is_file(__DIR__.'/includes-bp2-evidence.php'))require_once __DIR__.'/includes-bp2-evidence.php';
final class BP2_Diagnosis {
    // Only controlled codes travel in signed reports. Never forward Google's free text.
    const ACTIONS=[
        'meta'=>['Robots meta tag prevents indexing','If this page should appear in search, remove its noindex setting and verify the rendered robots tag.'],
        'header'=>['HTTP header prevents indexing','Check the X-Robots-Tag header at the host and CDN. Remove noindex only on the intended public page.'],
        'robots'=>['Crawling blocked by robots.txt','Review the matching robots.txt rule. Allow this public path only if the block was unintended.'],
        'soft'=>['Soft 404','Check what visitors see. Restore useful service details on valid pages or return a real 404 for retired URLs.'],
        'missing'=>['Page not found','Check the published address. Restore the intended page or update internal links to its verified replacement.'],
        'access'=>['Access restricted','Check authentication and firewall logs for this public page before adjusting access.'],
        'server'=>['Server error','Check server logs for failed requests, fix the response and confirm a stable HTTP 200 before reinspection.'],
        'redirect'=>['Redirect error','Check the redirect chain for loops. Point internal links directly to the final public URL.'],
        'redirected'=>['Redirected page','Verify the destination serves the intended service and city. Update links to the final URL if the redirect is intentional.'],
        'duplicate'=>['Duplicate or alternate page','Compare both versions and their intended services. Align internal links and canonical tags with the preferred page.'],
        'discovered'=>['Discovered, currently not indexed','Verify the sitemap entry and add a relevant internal link if missing. Recheck after Google crawls the page.'],
        'crawled'=>['Crawled, currently not indexed','Compare the page with nearby service archives. Add distinct, verified local job examples where content overlaps and recheck after recrawl.'],
        'unknown_url'=>['URL unknown to Google','Confirm the published URL appears in the sitemap and is linked from a relevant service page.'],
        'fetch'=>['Fetch problem','Check the final URL and response status. Verify a successful crawl before changing copy.'],
        'other'=>['No specific reason identified','Keep the page unchanged until a more detailed inspection identifies the issue.'],
        'canonical'=>['Canonical mismatch','Confirm which URL should rank. Align its canonical tag, internal links and sitemap before considering a redirect.']
    ];
    static function reason($s){
        $c=is_string($s['coverageState']??null)?strtolower($s['coverageState']):'';
        $f=$s['pageFetchState']??'';
        return match(true){
            ($s['indexingState']??'')==='BLOCKED_BY_META_TAG'=>'meta',
            ($s['indexingState']??'')==='BLOCKED_BY_HTTP_HEADER'=>'header',
            ($s['robotsTxtState']??'')==='DISALLOWED'||$f==='BLOCKED_ROBOTS_TXT'=>'robots',
            $f==='SOFT_404'=>'soft',$f==='NOT_FOUND'=>'missing',
            in_array($f,['ACCESS_DENIED','ACCESS_FORBIDDEN'],true)=>'access',
            $f==='SERVER_ERROR'=>'server',$f==='REDIRECT_ERROR'=>'redirect',
            in_array($f,['BLOCKED_4XX','INVALID_URL','INTERNAL_CRAWL_ERROR'],true)=>'fetch',
            str_contains($c,'page with redirect')=>'redirected',
            str_contains($c,'duplicate')||str_contains($c,'alternate page')=>'duplicate',
            str_contains($c,'discovered') && str_contains($c,'not indexed')=>'discovered',
            str_contains($c,'crawled') && str_contains($c,'not indexed')=>'crawled',
            str_contains($c,'unknown to google')=>'unknown_url',
            default=>'other'
        };
    }
    static function extended($idx){
        return is_array($idx) && array_keys($idx)===[0,1,2,3] && is_string($idx[3])
            && isset(self::ACTIONS[$idx[3]]) && $idx[3]!=='canonical' && in_array($idx[0],['excluded','error'],true);
    }
    static function issue($idx){
        if(!$idx)return '';
        if(isset($idx[3]) && $idx[3]!=='other')return $idx[3];
        if($idx[1]==='different'||$idx[2]==='different')return 'canonical';
        return in_array($idx[0],['excluded','error'],true)?'other':'';
    }
    static function panel($packet){
        $rows=[];
        $verified=[];
        foreach($packet['pages'] as $row){
            [$p,$series,,$idx]=$row;
            $verified[$p]=$row;
            $reason=self::issue($idx);
            if(!$reason)continue;
            $hits=$series[0][2]??null;
            $rows[]=[($p==='/'||str_starts_with($p,'/service/'))?0:1,-($hits??0),$p,$reason,$hits];
        }
        if(!$rows)return '';
        sort($rows);
        $html='<section class="sp-card sp-section"><h3>Indexing issues to review ('.count($rows).')</h3><p>Homepage and service pages first, then recent impressions. Confirm intent before approving changes.</p>';
        foreach($rows as $i=>[$tier,,$path,$reason,$hits]){
            [$label,$action]=self::ACTIONS[$reason];
            if($reason==='discovered' && isset($verified[$path][6]) && class_exists('BP2_Verify',false))
                $action='See Service page verification below for sitemap and link evidence.';
            $evidence='';
            if(class_exists('BP2_Evidence',false)){
                $row=$verified[$path];
                $action=BP2_Evidence::issue($row,$reason)?:$action;
                if(isset($row[6]))$evidence='<p><strong>Saved evidence</strong> '.esc_html(BP2_Evidence::facts($row)).'</p>';
            }
            $html.='<details class="sp-group sp-card sp-card--flush"'.(!$i?' open':'').'><summary class="sp-group__head">'.esc_html($path.' — '.$label).'</summary><div class="sp-group__body sp-card--inset sp-section">'.$evidence.'<p><strong>Next step</strong> '.esc_html($action).'</p><p>'.($hits===null?'No recent position reported':number_format($hits).' impressions in the latest 28 days').'. Reinspect after any change.</p></div></details>';
        }
        return $html.'</section>';
    }
    // Each block is [shown, candidate, number of shared search terms]. Exact query excluded.
    static function group($r,$i,$rows){
        if(!is_array($rows))return null;
        [$q,$shown]=$r['items'][$i];[$city,$alt]=$r['intent'][$i];
        if(!$city||!$alt||$shown===$alt||!BP2_Intent::service($q)||!BP2_Intent::kind($q))return null;
        $totals=[null,null];$terms=[[],[]];
        $needle=' '.strtolower($city).' ';
        foreach($rows as [$term,$path,$m]){
            if($term===$q || ($path!==$alt && $path!==$shown))continue;
            $norm=' '.trim(preg_replace('/[^a-z0-9]+/',' ',strtolower($term))).' ';
            if(!str_contains($norm,$needle) || BP2_Intent::service($term)!==BP2_Intent::service($q)
                || BP2_Intent::kind($term)!==BP2_Intent::kind($q))continue;
            $side=(int)($path===$alt);
            if(isset($terms[$side][$term]))continue;
            $terms[$side][$term]=1;
            $totals[$side]??=[0,0,0];
            $totals[$side][0]+=$m[0];$totals[$side][1]+=$m[1];$totals[$side][2]++;
        }
        return [$totals[0],$totals[1],count(array_intersect_key(...$terms))];
    }
    static function enrich(&$r,$now,$prior){
        foreach($r['checks']??[] as $i=>$check){
            $a=self::group($r,$i,$now);
            if($a!==null)$r['checks'][$i][4]=[$a,self::group($r,$i,$prior),$check[4][2]??0];
        }
    }
    static function validGroup($x){
        if(!is_array($x)||array_keys($x)!==[0,1,2]||!is_int($x[2])||$x[2]<0||$x[2]>3||$x[0]===null)return false;
        foreach([$x[0],$x[1]] as $g){
            if($g===null)continue;
            if(!is_array($g)||array_keys($g)!==[0,1,2]||!is_int($g[2])||$g[2]<0)return false;
            foreach([$g[0],$g[1]] as $v){
                if($v===null)continue;
                if(!is_array($v)||array_keys($v)!==[0,1,2]||!is_int($v[0])||!is_int($v[1])||!is_int($v[2])
                    ||$v[0]<0||$v[1]<$v[0]||$v[1]>250000000000||$v[2]<1||$v[2]>2500||$v[1]<$v[2])return false;
            }
            if($g[2]>min($g[0][2]??0,$g[1][2]??0))return false;
        }
        return true;
    }
    static function compare($x){
        if(!$x)return '';
        $describe=static fn($v)=>$v===null?'no matching sample rows':number_format($v[0]).' clicks from '.number_format($v[1]).' impressions';
        $lines=['Related searches for the same service and city, excluding the exact phrase. Sample only.'];
        foreach(['Latest','Previous'] as $k=>$label){
            $g=$x[$k];
            if(!$g)continue;
            $lines[]=$label.' — shown page: '.$describe($g[0]).', candidate: '.$describe($g[1]).'. Shared terms: '.$g[2].'.';
        }
        return implode(' ',$lines);
    }
    static function proposal($x,$link){
        if(($x[0][2]??0)>0)return 'Both pages appear for related searches. Compare the wording around the service links and track combined clicks before considering consolidation.';
        if(($x[0][1][0]??0)>0)return 'The intended page earns clicks on related searches. Keep its wording and monitor the exact phrase separately.';
        if(($x[0][0][1]??0)>=30 && $x[0][1]===null)return $link==='found'
            ? 'Check the existing link on the page visitors see. If the wording is vague, name the requested service and city in that link. Track clicks to the intended page.'
            : 'Check the service choices on the displayed page. If the intended service is missing, add a descriptive link and track clicks to the intended page.';
        return 'The sample is too limited to justify rewriting this page. Keep the current wording and compare related searches in the next complete period.';
    }
}

