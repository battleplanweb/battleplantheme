<?php
defined('ABSPATH') || exit;
final class BP2_DFS {
    // All amounts are integer millionths of one US dollar. No credentials or queries in the ledger.
    static function enabled(){return defined('BP2_DFS') && BP2_DFS===true;}
    static function cap(){
        if(!defined('BP2_DFS_MONTHLY_CENTS'))return null;
        $c=BP2_DFS_MONTHLY_CENTS;
        return is_int($c)&&$c>=0&&$c<=1000000?$c*10000:0;
    }
    static function optimize(){
        return self::enabled() && self::cap()!==null && defined('BP2_DFS_OPTIMIZE') && BP2_DFS_OPTIMIZE===true;
    }
    static function quote($endpoint,$payload){
        $type=match($endpoint){
            '/v3/serp/google/organic/task_post'=>'queue',
            '/v3/serp/google/organic/live/advanced'=>'live',
            '/v3/dataforseo_labs/google/ranked_keywords/live'=>'labs',
            default=>null};
        if(!$type || !$payload)return null;
        $sum=0;
        foreach($payload as $p){
            if(!is_array($p))return null;
            if($type==='labs'){
                if(($p['limit']??0)!==1000)return null;
                $sum+=250000; // Conservative hold per 1000-row Labs request, not a price quote.
            }else{
                $d=$p['depth']??0;
                if(!is_int($d)||$d<1||$d>100||($p['priority']??1)!==1||isset($p['max_crawl_pages']))return null;
                $sum+=(int)ceil($d/10)*($type==='live'?3000:1000);
            }
        }
        return [$type,count($payload),$sum];
    }
    static function blank($month){
        return ['month'=>$month,'revision'=>0,'queue'=>0,'live'=>0,'labs'=>0,'held'=>0,'tasks'=>0,'unknown'=>0,'blocked'=>0,'cap'=>self::cap()];
    }
    // Read directly under a per-site database lock. Never hold the lock over HTTP.
    private static function ledger($month,$edit=null){
        global $wpdb;
        $name='bp2_dfs_'.substr(hash('sha256',home_url().'|'.get_current_blog_id()),0,24).'_'.$month;
        $lock=substr(hash('sha256',$wpdb->options.$name),0,48);
        if($edit && (int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)',$lock))!==1)return null;
        try{
            $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$name));
            if(!empty($wpdb->last_error))return null;
            $s=$raw===null?self::blank($month):json_decode($raw,true);
            if(!self::valid($s,$month))return null;
            $s['cap']=self::cap();
            if(!$edit)return $s;
            $result=$edit($s);
            ++$s['revision'];
            if(!self::valid($s,$month))return null;
            $saved=$wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",$name,json_encode($s)));
            return $saved===false?null:$result;
        }finally{if($edit)$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
    static function spent($s){return $s['queue']+$s['live']+$s['labs'];}
    static function reserve(&$s,$q){
        [$type,$n,$amount]=$q;
        if($s['cap']!==null && self::spent($s)+$s['held']+$amount>$s['cap']){
            $s['blocked']+=$n;return false;
        }
        $s['held']+=$amount;$s['tasks']+=$n;$s['unknown']++;
        return true;
    }
    static function cost($r){
        if(!is_array($r)||!isset($r['status_code'])||!is_array($r['tasks']??null))return null;
        $v=$r['cost']??null;
        if((!is_int($v)&&!is_float($v))||!is_finite($v)||$v<0||$v>100000)return null;
        return (int)round($v*1000000);
    }
    static function chunks($jobs){
        if(!self::enabled() || self::cap()===null)return array_chunk($jobs,100);
        $ledger=self::ledger(gmdate('Y-m'));
        if(!$ledger)return array_chunk($jobs,100);
        $left=max(0,self::cap()-self::spent($ledger)-$ledger['held']);
        $send=[];$blocked=[];
        foreach($jobs as $j){
            $cost=1000*(int)ceil($j['depth']/10);
            if($cost<=$left){$send[]=$j;$left-=$cost;}
            else $blocked[]=$j;
        }
        // Every chunk still reserves under lock. A later refund can free capacity.
        return array_merge(array_chunk($send,100),array_chunk($blocked,100));
    }
    static function request($endpoint,$payload,$send){
        $month=gmdate('Y-m');$q=self::quote($endpoint,$payload);
        if(!$q)return null;
        $ok=self::ledger($month,static function(&$s)use($q){return self::reserve($s,$q);});
        if(!$ok){
            if($ok===null)error_log('BP2 DataForSEO ledger unavailable');
            return null;
        }
        $r=$send();
        $actual=self::cost($r);
        if($actual!==null){
            self::ledger($month,static function(&$s)use($q,$actual){
                $s['held']-=$q[2];$s['unknown']--;$s[$q[0]]+=$actual;return true;
            });
        }
        return $r;
    }
    static function valid($s,$month){
        if(!is_array($s)||array_keys($s)!==array_keys(self::blank($month))||$s['month']!==$month)return false;
        foreach($s as $k=>$v){
            if($k==='month'||($k==='cap'&&$v===null))continue;
            if(!is_int($v)||$v<0||$v>1000000000000)return false;
        }
        return $s['unknown']<=$s['tasks'];
    }
    static function money($v){return $v===null?'Uncapped':'$'.number_format($v/1e6,6);}
    static function line(){
        $s=self::ledger(gmdate('Y-m'));
        return !$s?'Meter unavailable. Paid requests paused.':$s['month'].' UTC · Reported '.self::money(self::spent($s)).' · Pending '.self::money($s['held']).' · Limit '.self::money($s['cap']).' · Deferred tasks '.$s['blocked'];
    }
    static function packet(){
        $now=self::ledger(gmdate('Y-m'));
        $prev=self::ledger(gmdate('Y-m',strtotime(gmdate('Y-m-01').' UTC -1 month')));
        return $now&&$prev?[$now,$prev]:null;
    }
    static function slot($d,$key){return 'bp2_dfs_hub_'.hash('sha256',$d.'|'.$key);}
    static function store($d,$key,$packet){
        if(!is_array($packet)||array_keys($packet)!==[0,1])return;
        $current=gmdate('Y-m');
        if(!self::valid($packet[0],$current)||!self::valid($packet[1],gmdate('Y-m',strtotime($current.'-01 UTC -1 month'))))return;
        $slot=self::slot($d,$key);$old=get_option($slot,[]);
        if(($old[0]['month']??'')===$current&&($old[0]['revision']??0)>$packet[0]['revision'])return;
        // A late settlement for the previous month must survive an out-of-order sync.
        if(($old[1]['month']??'')===$packet[1]['month'] && ($old[1]['revision']??0)>$packet[1]['revision'])$packet[1]=$old[1];
        update_option($slot,$packet,false);
    }
    // Recheck the live registry before displaying any cached costs.
    static function fleetForActiveSites($rows){
        global $wpdb;
        $active=$wpdb->get_results("SELECT site_key, site_url FROM ".bpgbp_registry_table()." WHERE status = 'active'",ARRAY_A);
        $allowed=[];
        foreach($active?:[] as $pair){
            $summary=BP2_Marketing::summary($rows,$pair['site_key'],$pair['site_url']);
            if($summary)$allowed[$summary['domain']]=$rows[$summary['domain']];
        }
        return self::fleet($allowed);
    }
    static function fleet($rows){
        $list=[];$total=0;$previous=0;
        foreach($rows as $d=>$row){
            if(($row['verified']??false)!==true ||empty($row['key'])||isset(bpgbp_registry_blocked_sites()[$row['key']]))continue;
            $report=get_option(self::slot($d,$row['key']),[]);
            if(!self::valid($report[0]??null,gmdate('Y-m')))continue;
            [$s,$prev]=$report;
            $sum=self::spent($s);$total+=$sum;$previous+=self::spent($prev);
            $list[]=[$sum,[$d,self::money($sum),self::money($prev['queue']+$prev['live']+$prev['labs']),self::money($s['cap']),self::money($s['held']),$s['tasks'],$s['blocked'],self::money($s['queue']),self::money($s['live']),self::money($s['labs'])]];
        }
        rsort($list);
        $html='<details class="sp-card"><summary>DataForSEO · '.gmdate('Y-m').' UTC · '.self::money($total).' · '.count($list).' sites reporting</summary><p>Prior month '.self::money($previous).' for these sites. API response costs since activation. Missing sites, refunds and other tools are excluded. Holds include uncertain requests. Blocked counts include retries.</p><div style="overflow:auto"><table><thead><tr>';
        foreach(['Website','Reported','Prior','Limit','Held','Tasks sent','Blocked','Queue','Live','Labs'] as $name)$html.='<th>'.$name.'</th>';
        $html.='</tr></thead><tbody>';
        foreach($list as [, $cells])$html.='<tr><td>'.implode('</td><td>',array_map('esc_html',$cells)).'</td></tr>';
        return $html.'</tbody></table></div></details>';
    }
    private static function research(){
        if(!self::enabled() || !defined('BP2_SEARCH') || BP2_SEARCH!==true || !defined('BP2_MARKETING') || BP2_MARKETING!==true)return null;
        foreach(['includes-fleet-pulse-client.php','includes-bp2-marketing.php'] as $file){
            if(!is_file(__DIR__.'/'.$file))return null;
            require_once __DIR__.'/'.$file;
        }
        if(!BP2_Marketing::search_enabled()||!BP2_Marketing::secure_pair())return null;
        $r=BP2_Search::packet();
        return ($r['status']??'')==='ok' && !empty($r['items']) && !empty($r['intent'])?$r:null;
    }
    static function replaceLabs(){
        return self::optimize() && defined('BP2_DFS_SKIP_LABS') && BP2_DFS_SKIP_LABS===true && self::research()!==null;
    }
    static function candidates($report,$locations){
        $best=[];
        foreach($report['items']??[] as $i=>[$q,$path,$m,$old]){
            $city=$report['intent'][$i][0]??'';
            $code=$locations[$city]??null;
            if(!$city || !is_int($code) || $code<=0 || $code===2840 || !BP2_Intent::service($q)
                || BP2_Intent::brand($q,bp_kw_site_domain()) || preg_match('/^(how|what|why|can i|diy|guide)\b/i',$q))continue;
            [$clicks,$impressions,$position]=$m;
            $lost=max(0,($old[0]??0)-$clicks);
            if($impressions<30 || ($position>20 && $lost<3) || ($clicks/$impressions>=0.02 && $lost<3))continue;
            $score=$lost*1000+min(999,$impressions);
            $id=hash('sha256',$q.'|'.$code);
            if($score>($best[$id]['score']??0))$best[$id]=compact('q','city','code','score');
        }
        uasort($best,static fn($a,$b)=>$b['score']<=>$a['score']);
        return array_slice($best,0,3,true);
    }
    private static function geoKey(){return 'bp2_dfs_geo_'.hash('sha256',home_url().'|'.get_current_blog_id());}
    static function jobs($device){
        if(!self::optimize() || !defined('BP2_DFS_CITIES') || !is_array(BP2_DFS_CITIES) || wp_get_environment_type()!=='production')return [];
        $r=self::research();
        if(!$r)return [];
        $recent=get_option(self::geoKey(),[]);
        $pending=array_column((array)get_option('bp_kw_pending',[]),'k');$jobs=[];
        foreach(self::candidates($r,BP2_DFS_CITIES) as $id=>$item){
            $k='local_'.$id.'_'.$device;
            if(in_array($k,$pending,true)||($recent[$k]['end']??'')>=$r['end'])continue;
            $jobs[]=['k'=>$k,'kw'=>$item['q'],'mode'=>'primary','device'=>$device,'source'=>'bp2_local','depth'=>20,
                'city'=>$item['city'],'geo'=>$item['code'],'end'=>$r['end'],'_sort'=>'0000-00-00'];
        }
        return $jobs;
    }
    static function receive($task,$meta){
        if(defined('BP2_DFS_CITIES') && (!is_array(BP2_DFS_CITIES) || (BP2_DFS_CITIES[$meta['city']]??null)!==$meta['geo']))return;
        $reading=['rank'=>null,'map'=>null];
        if(($task['status_code']??0)===20000 && !empty($task['result'][0]['items'])
            && ($task['data']['location_code']??null)===$meta['geo'] && ($task['data']['device']??null)===$meta['device']
            && ($task['data']['keyword']??null)===$meta['kw']){
            $p=bp_kw_parse_serp_response(['status_code'=>20000,'tasks'=>[$task]],preg_replace('/^www\./','',bp_kw_site_domain()),customer_info()['pid']??null);
            if(!$p['inconclusive'])$reading=['rank'=>(int)$p['rank'],'map'=>(int)$p['map_rank']];
        }
        $all=get_option(self::geoKey(),[]);
        unset($all[$meta['k']]);
        $all[$meta['k']]=$reading+array_intersect_key($meta,array_flip(['kw','device','city','geo','end']))+['checked'=>gmdate('Y-m-d')];
        update_option(self::geoKey(),array_slice($all,-100,null,true),false);
    }
    static function localPanel(){
        if(!current_user_can('manage_options'))return '';
        $html='<p>'.esc_html(self::line()).'</p>';
        $report=self::research();
        if(!$report)return $html;
        $cities=defined('BP2_DFS_CITIES') && is_array(BP2_DFS_CITIES)?BP2_DFS_CITIES:[];
        $html.='<details><summary>Local monitoring candidates through '.esc_html($report['end']).'</summary>';
        $best=self::candidates($report,$cities);
        if(!$best)$html.='<p>No qualifying search with a configured city.</p>';
        foreach($best as $item)$html.='<p>'.esc_html($item['q'].' · '.$item['city'].' · location '.$item['code']).'</p>';
        foreach(array_reverse(get_option(self::geoKey(),[])) as $r){
            if(($cities[$r['city']]??null)!==$r['geo'])continue;
            $rank=$r['rank']===null?'unknown':($r['rank']?'#'.$r['rank']:'no match in sample');
            $html.='<p>'.esc_html($r['checked'].' · '.$r['kw'].' · '.$r['city'].' · '.$r['device'].' · organic '.$rank.' · map '.($r['map']?'#'.$r['map']:'unconfirmed')).'</p>';
        }
        return $html.'</details>';
    }

}
