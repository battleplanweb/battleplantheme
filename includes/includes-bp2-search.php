<?php
// Agency search research. No credentials, full API results or query strings in snapshots.
defined('ABSPATH') || exit;
if (is_file(__DIR__.'/includes-bp2-intent.php')) require_once __DIR__.'/includes-bp2-intent.php';
if (is_file(__DIR__.'/includes-bp2-investigation.php')) require_once __DIR__.'/includes-bp2-investigation.php';
if (defined('BP2_PAGES') && BP2_PAGES===true && is_file(__DIR__.'/includes-bp2-pages.php') && is_file(__DIR__.'/bp2-pages.js')) require_once __DIR__.'/includes-bp2-pages.php';
final class BP2_Search {
    private static function investigate() {
        return self::intentEnabled() && class_exists('BP2_Investigation',false) && BP2_Investigation::enabled();
    }
    private static function intentEnabled(): bool {
        return defined('BP2_INTENT') && BP2_INTENT===true && class_exists('BP2_Intent',false);
    }
    private static function host($url) {
        $p=is_string($url)?parse_url($url):false;
        if (!$p || ($p['scheme']??'')!=='https' || isset($p['user']) || isset($p['pass']) || ($p['port']??443)!==443) return '';
        return preg_replace('/^www\./','',strtolower($p['host']??''));
    }
    private static function local() {
        return 'bp2_q_local_'.hash_hmac('sha256',home_url().'|'.get_current_blog_id().'|'.bp_fleet_hub_url().'|'.bpgbp_cfg('SITE_KEY'),bpgbp_cfg('SITE_SECRET'));
    }
    private static function slot($domain,$key) {return 'bp2_q_'.hash('sha256',$domain.'|'.$key);}
    private static function text($s,$limit) {
        return is_string($s) && strlen($s)<=$limit && trim($s)!==''
            && preg_match('/^[^\x00-\x1f\x7f<>\[\]@\\\\]+$/uD',$s) && !preg_match('/(?:\d[. ()+-]*){7}/',$s);
    }
    private static function numbers($m) {
        return is_array($m) && array_keys($m)===[0,1,2] && is_int($m[0]) && is_int($m[1])
            && $m[0]>=0 && $m[1]>0 && $m[1]<=100000000 && $m[0]<=$m[1]
            && (is_float($m[2])||is_int($m[2])) && $m[2]>=1 && $m[2]<=10000;
    }
    private static function date($offset) {return gmdate('Y-m-d',time()-(4+$offset)*86400);}
    private static function pull($host,$token,$offset) {
        $body=['startDate'=>self::date(27+$offset),'endDate'=>self::date($offset),'type'=>'web','dataState'=>'final',
            'dimensions'=>['query','page'],'rowLimit'=>2500,
            'dimensionFilterGroups'=>[['filters'=>[['dimension'=>'country','operator'=>'equals','expression'=>'usa']]]]];
        $r=wp_remote_post('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode('sc-domain:'.$host).'/searchAnalytics/query',
            ['timeout'=>10,'redirection'=>0,'headers'=>['Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json'],'body'=>wp_json_encode($body)]);
        if (is_wp_error($r) || (int)wp_remote_retrieve_response_code($r)!==200) return null;
        $json=json_decode(wp_remote_retrieve_body($r),true);
        if (!is_array($json) || isset($json['error']) || !is_array($json['rows']??null)) return null;
        $rows=[]; $seen=[];
        foreach ($json['rows'] as $row) {
            if (!is_array($row) || !is_array($row['keys']??null) || array_keys($row['keys'])!==[0,1]) continue;
            $q=$row['keys'][0]??null; $url=$row['keys'][1]??null;
            if (!self::text($q,140) || self::host($url)!==$host || strpbrk($url,'?#%')!==false) continue;
            $path=parse_url($url,PHP_URL_PATH)?:'/';
            if (!self::text($path,220) || !preg_match('~^/(?!/)~',$path)) continue;
            $id=$q."\n".$path;
            if (isset($seen[$id])) {unset($rows[$id]);continue;}
            $seen[$id]=true;
            $m=[$row['clicks']??null,$row['impressions']??null,$row['position']??null];
            // Search Console can encode whole counts as JSON decimals.
            foreach ([0,1] as $i) {
                if (is_float($m[$i]) && $m[$i]>=0 && $m[$i]<=100000000 && floor($m[$i])===$m[$i]) $m[$i]=(int)$m[$i];
            }
            if (!self::numbers($m)) continue;
            $m[2]=round($m[2],2);
            $rows[$id]=[$q,$path,$m];
        }
        return $rows;
    }
    private static function reason($m,$old,$other) {
        [$c,$i,$p]=$m;
        if ($old && $old[0]-$c>=3 && $c<=.7*$old[0] && $old[1]>=30 && $i>=30) return 'Clicks fell';
        if ($p<=10 && $i>=50 && $c/$i<.02) return 'Few clicks';
        if ($i>=30 && $p>10 && $p<=20) return 'Near top 10';
        return $other!==null && $i>=15?'Shared query':'';
    }
    private static function shortlist($now,$prior,$full=false) {
        if(method_exists('BP2_Pages','geoSource')){
            $now=array_filter($now,static fn($row)=>!BP2_Pages::geoSource($row[1]));
        }
        if(method_exists('BP2_Pages','researchPaths') && ($allowed=BP2_Pages::researchPaths())!==null)
            $now=array_filter($now,static fn($row)=>isset($allowed[$row[1]]));
        $paths=[];$out=[];$shared=[];
        foreach ($now as [$q,$path,$m]) if ($m[1]>=15) $paths[$q][]=$path;
        foreach ($now as $id=>[$q,$path,$m]) {
            $old=$prior[$id][2]??null;
            $other=null;
            if ($m[1]>=15) foreach ($paths[$q]??[] as $alt) if ($alt!==$path) {$other=$alt;break;}
            $reason=self::reason($m,$old,$other);
            if ($reason==='Shared query' && isset($shared[$q])) continue;
            if ($other!==null) $shared[$q]=true;
            if ($reason!=='') $out[]=[$q,$path,$m,$old,$other];
        }
        // Rank inside one property only. No traffic leaderboard across markets.
        usort($out,static function($a,$b){
            $score=static fn($r)=>[max(0,($r[3][0]??0)-$r[2][0]),$r[2][1]];
            return $score($b)<=>$score($a);
        });
        if (self::intentEnabled()) {
            $domain=self::host(home_url());
            $brand=[];$service=[];$rest=[];
            foreach ($out as $item) {
                if (BP2_Intent::brand($item[0],$domain)) $brand[]=$item;
                elseif (BP2_Intent::service($item[0])) $service[]=$item;
                else $rest[]=$item;
            }
            $out=array_merge($service,$rest,$brand);
        }
        return $full?$out:array_slice($out,0,8);
    }
    // Keep expensive exact lookups bounded. The additional candidates use only
    // filtered Search Console data already in memory. Prefer coverage across URLs.
    private static function discovery($items){
        $seen=[];$more=[];$first=[];
        foreach($items as $i=>$item){
            $p=$item[1];
            if($i>=8){
                if(isset($seen[$p]))$more[]=$item;else $first[]=$item;
            }
            $seen[$p]=true;
        }
        $rows=[];$bytes=2;
        foreach(array_merge($first,$more) as $item){
            $bytes+=strlen(json_encode($item))+1;
            if($bytes>120000 || count($rows)>=2492)break;
            $rows[]=$item;
        }
        return ['total'=>count($items),'rows'=>$rows];
    }
    private static function validDiscovery($r){
        $extra=$r['discovery'];
        if(!is_array($extra)||array_keys($extra)!==['total','rows']||!is_int($extra['total'])
            ||$extra['total']>2500||!is_array($extra['rows'])||count($extra['rows'])>2492
            ||array_values($extra['rows'])!==$extra['rows']||strlen(json_encode($extra['rows']))>120000
            ||!is_array($r['items']??null)||count($r['items'])!==min(8,$extra['total'])
            ||$extra['total']<count($r['items'])+count($extra['rows'])||($r['status']??'')==='unavailable')return false;
        unset($r['discovery']);
        if(!self::valid($r))return false;
        foreach(array_chunk($extra['rows'],8) as $batch)
            if(!self::valid(['end'=>$r['end'],'status'=>$r['status'],'items'=>$batch]))return false;
        $seen=[];
        foreach(array_merge($r['items'],$extra['rows']) as [$q,$path]){
            if(isset($seen[$q][$path]))return false;
            $seen[$q][$path]=true;
        }
        return true;
    }
    public static function pilotStatus(){
        $r=self::packet();
        $n=count($r['items']??[]);
        $checks=count($r['checks']??[]);
        $inspected=count(array_filter($r['checks']??[],static fn($x)=>$x[3]!==null));
        $complete=$r && $r['end']===self::date(0) && $r['status']==='ok' && $checks===$n;
        return ['complete'=>$complete,'line'=>'Search · '.($r['status']??'no report').' · through '.($r['end']??'unknown').' · '.$checks.'/'.$n.' investigation rows · '.$inspected.' inspection responses · '.get_option('bp2_pilot_search_note','')];
    }
    public static function collect($scheduled=false,$manual=false) {
        $deep=$scheduled && self::investigate() && wp_doing_cron();
        $deadline=min(microtime(true)+32,($_SERVER['REQUEST_TIME_FLOAT']??microtime(true))+35);
        if (!BP2_Marketing::search_enabled() || !BP2_Marketing::secure_pair()) return;
        $host=self::host(home_url());
        if (!$host) return;
        $allowed=method_exists('BP2_Pages','researchPaths')?BP2_Pages::researchPaths():null;
        if($allowed===[] && BP2_Pages::inventoryPending())return 'waiting for filtered inventory';
        $slot=self::local();
        $prev=get_option($slot,[]);
        if($allowed!==null){
            foreach($prev['discovery']['rows']??[] as $candidate){
                if(!isset($allowed[$candidate[1]])||($candidate[4]&&!isset($allowed[$candidate[4]]))){$prev=[];break;}
            }
            foreach($prev['items']??[] as $i=>$item){
                foreach([$item[1],$item[4]??null,$prev['intent'][$i][1]??null] as $p)
                    if($p && !isset($allowed[$p])){$prev=[];break 2;}
            }
        }
        if (!($manual && $deep) && (!$deep || empty($prev['items']) || isset($prev['checks'])) && (!self::intentEnabled() || empty($prev['items']) || isset($prev['intent'])) && self::valid($prev) && $prev['end']===self::date(0) && $prev['status']==='ok') return 'already collected';
        $note='';
        $report=['end'=>self::date(0),'status'=>'unavailable','items'=>[]];
        try {
            $token=bp_gsc_token();
            $now=$token?self::pull($host,$token,0):null;
            if ($now) {
                $old=self::pull($host,$token,28);
                $all=self::shortlist($now,$old??[],true);
                $report['items']=array_slice($all,0,8);
                if($deep && $allowed!==null)$report['discovery']=self::discovery($all);
                $report['status']=$old?'ok':'current only';
            }
        } catch (Throwable $e) { /* Keep the signed coverage indicator free of upstream error text. */ }
        if (!empty($report['items']) && self::intentEnabled()) {
            try {
                $extra=BP2_Intent::collect($report['items'],$now,$deep);
                $candidate=$report+['intent'=>$extra];
                if (self::valid($candidate)) {
                    $report=$candidate;
                    if ($deep) {
                        $candidate['checks']=BP2_Investigation::build($report,$now,$old??[],$token,min($deadline,microtime(true)+6));
                        if(class_exists('BP2_Diagnosis',false) && is_callable(['BP2_Intent','kind']))
                            BP2_Diagnosis::enrich($candidate,$now,$old??null);
                        if (self::valid($candidate)) $report=$candidate;
                        else $note='Investigation rows failed validation';
                    }
                }
                else $note='Page evidence failed validation or ran out of time';
            } catch (Throwable $e) { $note='Inspection error in '.basename($e->getFile()).' line '.$e->getLine(); error_log('BP2 page inspection unavailable'); }
        }
        if($deep){
            update_option('bp2_pilot_search_note',$note,false);
            if(self::valid($prev) && $prev['end']===$report['end'] && !empty($prev['checks']) && empty($report['checks']))return 'prior checks retained';
        }
        if (!self::valid($report)) return 'invalid report';
        if ($report['status']!=='ok' && self::valid($prev) && $prev['status']==='ok')
            return 'retained prior report after '.$report['status'];
        update_option($slot,$report,false);
        return get_option($slot,null)===$report ? $report['status'] : 'save failed';
    }
    private static function recentEnd($date) {
        if (!is_string($date) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$date)) return false;
        return $date>=self::date(32) && $date<=self::date(0) && gmdate('Y-m-d',strtotime($date.' UTC'))===$date;
    }
    public static function valid($r) {
        if(is_array($r)&&array_key_exists('discovery',$r))return self::validDiscovery($r);
        if (!is_array($r) || !in_array(array_keys($r),[['end','status','items'],['end','status','items','intent'],['end','status','items','intent','checks']],true)
            || !in_array($r['status'],['ok','current only','unavailable'],true)
            || !self::recentEnd($r['end'])
            || !is_array($r['items']) || array_values($r['items'])!==$r['items'] || count($r['items'])>8
            || ($r['status']==='unavailable' && $r['items'])) return false;
        if (array_key_exists('intent',$r)) {
            if (!class_exists('BP2_Intent',false) || !is_array($r['intent']) || array_keys($r['intent'])!==array_keys($r['items'])) return false;
            foreach ($r['intent'] as $e) if (!BP2_Intent::valid($e) || ($e[5]!==null && !self::numbers($e[5]))) return false;
        }
        $seen=[];
        foreach ($r['items'] as $item) {
            if (!is_array($item) || array_keys($item)!==[0,1,2,3,4]) return false;
            [$q,$path,$m,$old,$other]=$item;
            if (!self::text($q,140) || !self::numbers($m) || ($old!==null && ($r['status']!=='ok' || !self::numbers($old)))) return false;
            foreach ([$path,$other??'/'] as $s) if (!self::text($s,220) || !preg_match('~^/(?!/)[^?#%]*$~D',$s)) return false;
            if (isset($seen[$q][$path]) || $other===$path || !self::reason($m,$old,$other)) return false;
            $seen[$q][$path]=true;
        }
        if (array_key_exists('checks',$r)) {
            return class_exists('BP2_Investigation',false) && BP2_Investigation::valid($r,static fn($m)=>self::numbers($m));
        }
        return true;
    }
    // Merge only into the same paired report. Preserve all existing validation rules.
    public static function supplement($r,$id,$op,$value){
        if(!wp_doing_cron() || !self::investigate() || !defined('BP2_RESEARCH') || !BP2_RESEARCH)return false;
        $slot=self::local();
        if(get_option($slot)!==$r)return false;
        foreach($r['checks'] as $i=>$row){
            $target=$r['intent'][$i][1];
            if($op==='inspect'){
                if($target===$id)$r['checks'][$i][3]=$value;
                continue;
            }
            if($i!==$id)continue;
            $other=$r['items'][$i][4];
            if(isset($r['checks'][$i][4]))$r['checks'][$i][4][2]&=$op==='current'?2:1;
            if($op==='current')$r['intent'][$i][5]=$value;
            else $r['checks'][$i][0]=$value;
            if($target===$other)$r['checks'][$i][$op==='current'?1:2]=$value;
        }
        if(!self::valid($r))return false;
        update_option($slot,$r,false);
        return get_option($slot)===$r;
    }
    public static function exact($r,$i,$op,$token,&$why){
        $why='invalid target';
        if(!wp_doing_cron() || !self::investigate() || !self::valid($r) || !isset($r['checks'][$i]))return;
        $q=$r['items'][$i][0];
        $path=$r['intent'][$i][1];
        $url='https://'.parse_url(home_url(),PHP_URL_HOST).$path;
        if(!$path || BP2_Pages::path($url)!==$path)return;
        $end=strtotime($r['end'].' UTC')-($op==='prior'?28:0)*86400;
        $body=['startDate'=>gmdate('Y-m-d',$end-27*86400),'endDate'=>gmdate('Y-m-d',$end),
            'type'=>'web','dataState'=>'final','dimensions'=>['query','page'],'rowLimit'=>2,
            'dimensionFilterGroups'=>[['filters'=>[
                ['dimension'=>'country','operator'=>'equals','expression'=>'usa'],
                ['dimension'=>'query','operator'=>'equals','expression'=>$q],
                ['dimension'=>'page','operator'=>'equals','expression'=>$url]
            ]]]];
        $x=wp_remote_post('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode('sc-domain:'.self::host($url)).'/searchAnalytics/query',
            ['timeout'=>5,'redirection'=>0,'limit_response_size'=>32768,'headers'=>['Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json'],'body'=>wp_json_encode($body)]);
        if(is_wp_error($x)){$why='transport';return;}
        $code=(int)wp_remote_retrieve_response_code($x);
        if($code!==200){$why='HTTP '.$code;return;}
        $data=json_decode(wp_remote_retrieve_body($x),true);
        $why='invalid response';
        if(!is_array($data)||isset($data['error']))return;
        if(empty($data['rows'])){
            if(!array_key_exists('rows',$data) && !isset($data['responseAggregationType'])){if(!isset($r['checks'][$i][4]))$why='no matching row';return;}
            if(array_key_exists('rows',$data) && !is_array($data['rows']))return;
            $why='no matching row';
            if(isset($r['checks'][$i][4]) && get_option(self::local())===$r){
                $r['checks'][$i][4][2]|=$op==='current'?1:2;
                if(self::valid($r))update_option(self::local(),$r,false);
            }
            return;
        }
        $row=$data['rows'][0]??[];
        if(count($data['rows'])!==1 || ($row['keys']??null)!==[$q,$url])return;
        $m=[$row['clicks']??null,$row['impressions']??null,$row['position']??null];
        foreach([0,1] as $k)if(is_float($m[$k]) && floor($m[$k])===$m[$k])$m[$k]=(int)$m[$k];
        if(!self::numbers($m))return;
        $m[2]=round($m[2],2);
        $why=self::supplement($r,$i,$op,$m)?'ok':'report changed';
    }

    public static function refreshGroups($r){
        if(!wp_doing_cron() || !self::investigate() || !class_exists('BP2_Diagnosis',false)
            || !is_callable(['BP2_Intent','kind']) || empty($r['checks']) || !self::valid($r)
            || !BP2_Marketing::secure_pair() || get_option(self::local())!==$r)return false;
        $token=bp_gsc_token();
        if(!$token)return false;
        $offset=intdiv(strtotime(self::date(0).' UTC')-strtotime($r['end'].' UTC'),86400);
        $host=self::host(home_url());
        $now=self::pull($host,$token,$offset);
        if(!$now)return false;
        $prior=self::pull($host,$token,$offset+28);
        if(get_option(self::local())!==$r)return false;
        BP2_Diagnosis::enrich($r,$now,$prior);
        if(!self::valid($r))return false;
        update_option(self::local(),$r,false);
        return get_option(self::local())===$r;
    }
    public static function packet() {
        $r=get_option(self::local(),null);
        if (!self::investigate() && is_array($r)) unset($r['checks']);
        if (!self::intentEnabled() && is_array($r)) unset($r['intent']);
        return self::valid($r)?$r:null;
    }
    public static function store($domain,$key,$r) {
        if (!self::valid($r)) return;
        $slot=self::slot($domain,$key);
        $old=get_option($slot,null);
        $quality=['unavailable'=>0,'current only'=>1,'ok'=>2];
        if (self::valid($old) && ($old['end']>$r['end'] || ($old['end']===$r['end'] && $quality[$old['status']]>$quality[$r['status']]))) return;
        update_option($slot,$r,false);
        if(function_exists('delete_transient'))delete_transient('bp2_net_f1_'.hash('sha256','bp2_pages_hub_'.hash('sha256',$domain.'|'.$key)));
    }
    private static function stats($m) {
        if (!$m) return 'No matching row';
        return number_format($m[0]).' clicks / '.number_format($m[1]).' impressions · '.number_format(100*$m[0]/$m[1],2).'% CTR · avg. position '.number_format($m[2],1);
    }
    public static function sourceReport($domain,$row) {
        if (($row['verified']??false)!==true || !is_string($row['key']??null) || $row['key']==='') return null;
        $r=get_option(self::slot($domain,$row['key']),null);
        return self::valid($r) && !empty($r['items']) ? $r : null;
    }
    public static function proposalReason($m,$old,$other) {
        return self::reason($m,$old,$other);
    }
    public static function panel($rows) {
        // Recheck the live registry before displaying even the raw saved queries.
        if (defined('WPINC')) {
            global $wpdb;
            if (!function_exists('bpgbp_registry_table') || !function_exists('bpgbp_registry_blocked_sites')) return '';
            $active=$wpdb->get_results("SELECT site_key, site_url FROM ".bpgbp_registry_table()." WHERE status = 'active'",ARRAY_A);
            $pairs=array_column($active?:[],'site_url','site_key');
            $blocked=bpgbp_registry_blocked_sites();
            foreach ($rows as $domain=>$row) {
                $key=$row['key']??null;
                if (!is_string($key) || isset($blocked[$key]) || !isset($pairs[$key])
                    || (!BP2_Marketing::summary([$domain=>$row],$key,$pairs[$key]) && !(class_exists('BP2_Fleet_Research',false)&&BP2_Fleet_Research::extra($domain,$key,$pairs[$key])))) unset($rows[$domain]);
            }
        }
        $html=''; $sites=0; $count=0;
        foreach ($rows as $domain=>$row) {
            if (($row['verified']??false)!==true || empty($row['key'])) continue;
            $r=get_option(self::slot($domain,$row['key']),null);
            if (!self::valid($r)) continue;
            ++$sites;
            $age=intdiv(strtotime(self::date(0).' UTC')-strtotime($r['end'].' UTC'),86400);
            $review=[];
            $selected=$_GET['bp2pages']??'';
            if(self::investigate() && class_exists('BP2_Opportunities',false) &&
                (($selected==='' && count($rows)===1)||$selected===hash('sha256',$domain)))
                $review=BP2_Opportunities::review($domain,$row,$r);
            $count+=count($r['items']);
            $end=strtotime($r['end'].' UTC');
            $date=static fn($n)=>gmdate('M j, Y',$end-86400*$n);
            $html.='<details data-bp-site="'.hash('sha256',$domain).'"><summary>'.esc_html($domain).' · '.count($r['items']).' to review · '.$r['status'].' | through '.$r['end'].($age>=29?' (refresh overdue)':'').'</summary><p>'.$date(27).' – '.$date(0).' vs '.$date(55).' – '.$date(28).'</p>';
            if(self::investigate()) $html.='<p>Fleet stored '.count($r['checks']??[]).' investigation rows for '.count($r['items']).' search results.</p>';
            if (class_exists('BP2_Intent',false) && is_callable(['BP2_Proposal','eligibleChoices']) && !isset(bpgbp_registry_blocked_sites()[$row['key']])) {
                $html.='<div class="bp-report">'.BP2_Proposal::buttons($domain,$r,$row['key'],$review[0]??null).'</div>';
            }
            if(!empty($review[0]))$html.=BP2_Opportunities::panel($review[0]);
            if ($r['status']==='unavailable') $html.='<p>No usable query data. Check Search Console property access and collection.</p>';
            elseif (!$r['items']) $html.='<p>No returned rows met the review thresholds.</p>';
            foreach ($r['items'] as $i=>[$q,$path,$m,$old,$other]) {
                $plan=class_exists('BP2_Intent',false) ? BP2_Intent::analyze($r['items'][$i],$domain,$r['intent'][$i]??null)
                    : ['label'=>'Page analysis unavailable','title'=>'Review manually','detail'=>[],'steps'=>[]];
                $why=self::reason($m,$old,$other);
                $html.='<article class="sp-card sp-section"><h4>'.esc_html($q).' · '.$why.'</h4><p>'.esc_html($path);
                if ($other!==null) $html.='<br>Also appears on '.esc_html($other);
                if (isset($r['checks'][$i]) && self::investigate() && BP2_Intent::service($q)) {
                    $html.='</p><p>Shown page, current - '.self::stats($m).'<br>Previous - '.self::stats($old).'</p>'
                        .BP2_Investigation::render($r,$i,$review[1][$q."\n".$path]??null).'</article>';
                    continue;
                }
                $previous=$r['status']==='current only'?'Comparison unavailable':self::stats($old);
                $html.='</p><p>Current · '.self::stats($m).'<br>Previous · '.$previous.'</p><p>'.esc_html(implode(' ',array_merge([$plan['label'].' · '.$plan['title'].'.'],$plan['detail'],array_slice(array_values($plan['steps']),0,1)))).'</p></article>';
            }
            $html.='</details>';
        }
        return '<details class="sp-card"><summary>Search opportunities · '.$count.' across '.$sites.' reporting '.($sites===1?'site':'sites').'</summary><p>US Google web results. Up to eight detailed investigations per site. Additional matching pairs feed the work plan when available, with service queries prioritized when page analysis is enabled. Missing rows are unknown. This sample excludes private-looking terms and URLs with parameters.</p><details><summary>How we choose what to review</summary><p>At least 30 impressions per period and a drop of 3 clicks and 30%, or 50 impressions with average position 1–10 and under 2% click-through, or 30 impressions at positions above 10 through 20, or two pages with at least 15 impressions each for the same query. Average position varies by search. These are review prompts, not forecasts.</p></details>'.($sites?$html:'<p>Waiting for a fresh signed search report.</p>').'</details>';
    }
}
