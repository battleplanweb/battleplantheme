<?php
defined('ABSPATH') || exit;

// Separate, paired Lovejoy worker. No URL, token or property supplied by the browser.
final class BP2_Inspections {
    const HOOK='bp2_inspect_next';
    public static function enabled(){
        return class_exists('BP2_Research_Manager',false) && BP2_Research_Manager::pilot()
            && method_exists('BP2_Pages','inspectionKey') && method_exists('BP2_Investigation','diagnostic')
            && BP2_Investigation::enabled() && BP2_Pages::enabled();
    }
    private static function key($kind='inspections'){return BP2_Pages::inspectionKey($kind);}
    private static function targets($packet,$search){
        $list=[];$rank=[];
        foreach($packet['pages'] as [$p,$series,,$status]){
            if(BP2_Pages::geoSource($p))continue;
            if($status!==null){
                if(count($status)===3 && in_array($status[0],['excluded','error'],true) && class_exists('BP2_Diagnosis',false))
                    $list[$p]=true;
                continue;
            }
            $hits=$series[0][2]??0;
            $rank[$p]=[$p==='/'?0:(str_starts_with($p,'/service/')?1:2),-$hits,$p];
        }
        foreach($search['checks']??[] as $i=>$check){
            $p=$search['intent'][$i][1];
            if(isset($rank[$p]) && !$check[3])$list[$p]=true;
        }
        asort($rank);
        foreach($rank as $p=>$order)$list[$p]=true;
        return array_keys($list);
    }
    private static function schedule($s){
        if(!wp_next_scheduled(self::HOOK))wp_schedule_single_event(max(time()+5,$s['next']),self::HOOK);
    }
    public static function start($mode,$user=0){
        if(!wp_doing_cron() || !self::enabled())return 'Inspections unavailable';
        $j=get_option(self::key('job'),[]);
        $packet=BP2_Pages::packet();
        if(!$packet || ($j['phase']??'')!=='done' || !empty($j['errors']) || $j['end']!==$packet['end'])
            return 'Wait for a completed page report';
        $search=BP2_Search::packet();
        if(($search['end']??'')!==gmdate('Y-m-d',$j['end']*86400))$search=null;
        $old=get_option(self::key(),[]);
        if(($old['window']??0)===$j['window'] && ($old['state']??'')==='Queued' && $old['expires']>time()){
            self::schedule($old);
            return 'Inspection queue already active';
        }
        if($mode==='retry' && $search && method_exists('BP2_Search','refreshGroups')){
            try{
                require_once dirname(__DIR__).'/functions-chron-analytics.php';
                $context=BP2_Search::refreshGroups($search)?'Related search sample updated':'No updated related search sample';
                if($context==='Related search sample updated')BP2_Pages::inspectionSend($j);
            }catch(Throwable $e){$context='Related search request failed. Saved evidence retained.';}
        }
        $todo=self::targets($packet,$search);
        if(!$todo)return 'No outstanding inspections';
        if($mode==='probe')$todo=array_slice($todo,0,1);
        $s=['window'=>$j['window'],'end'=>$j['end'],'state'=>'Queued','mode'=>$mode,'user'=>$user,'context'=>$context??'',
            'todo'=>$todo,'total'=>count($todo),'ok'=>0,'fail'=>0,'streak'=>0,'next'=>time()+10,
            'expires'=>time()+21*86400,'last'=>'Awaiting first response','created'=>time()];
        update_option(self::key(),$s,false);
        self::schedule($s);
        return wp_next_scheduled(self::HOOK)?'Inspection queued':'Scheduling failed';
    }
    public static function tick(){
        if(!wp_doing_cron() || !BP2_Research_Manager::pilot() || BP2_Research_Manager::config())return;
        require_once dirname(__DIR__).'/functions-chron-analytics.php';
        if(!bp2_rolling_collection_enabled() || !BP2_Marketing::search_enabled() || !self::enabled())return;
        global $wpdb;
        $lock=substr(self::key('lock'),0,60);
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1){
            if(!wp_next_scheduled(self::HOOK))wp_schedule_single_event(time()+90,self::HOOK);
            return;
        }
        try{self::step();}finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
    private static function step(){
        $key=self::key();
        $s=get_option($key,[]);
        if(($s['state']??'')!=='Queued')return;
        $j=get_option(self::key('job'),[]);
        $packet=BP2_Pages::packet();
        $p=$s['todo'][0]??'';
        if($s['expires']<=time() || ($s['user'] && !user_can($s['user'],'manage_options'))
            || ($j['window']??0)!==$s['window'] || ($j['phase']??'')!=='done'
            || ($packet['end']??0)!==$s['end'] || !isset($j['paths'][$p])
            || !in_array($p,array_column($packet['pages'],0),true) || BP2_Pages::geoSource($p)){
            $s['state']='Stopped. Report, access or time window changed.';
            update_option($key,$s,false);
            return;
        }
        if(time()<$s['next']){self::schedule($s);return;}
        $incremental=!empty($j['incremental']) && class_exists('BP2_Incremental',false) && BP2_Incremental::enabled();
        if($incremental && ($until=BP2_Incremental::reserve(time()))){
            $s['next']=$until;
            update_option($key,$s,false);
            self::schedule($s);
            return;
        }
        // A killed request must never initiate an unlimited retry loop.
        $guard=$s;
        $guard['state']='Running. If interrupted, retry missing inspections.';
        update_option($key,$guard,false);
        $status=null;$why='no token';$diag='';
        try{
            $token=bp_gsc_token();
            if($token)$status=BP2_Investigation::diagnostic($p,$token,$why,$diag);
        }catch(Throwable $e){$why='worker exception';}
        if(get_option($key)!==$guard || get_option(self::key('job'),[])!==$j)return;
        if($status){
            $report=get_option(self::key('report'),[]);
            foreach($report['pages'] as &$row)if($row[0]===$p)$row[3]=$status;
            unset($row);
            if(self::fits($report)){
                update_option(self::key('report'),$report,false);
                $saved=BP2_Pages::packet();
                if((array_column($saved['pages']??[],3,0)[$p]??null)!==$status){$status=null;$why='report save failed';}
            }else{$status=null;$why='report size or validation';}
        }
        if($status){
            $r=BP2_Search::packet();
            if(($r['end']??'')===gmdate('Y-m-d',$s['end']*86400) && !empty($r['checks'])
                && in_array($p,array_column($r['intent'],1),true) && !BP2_Search::supplement($r,$p,'inspect',$status))
                $why='page saved, search update pending';
            if($incremental)BP2_Incremental::record($p,$status,$j);
            $s['ok']++;$s['streak']=0;
        }else{
            $s['fail']++;$s['streak']++;
        }
        $s['last']=gmdate('H:i:s').' UTC | '.$p.' | '.$why.' '.$diag.($status?' | '.$status[0].' | Google canonical '.$status[1]:'');
        if($s['ok']+$s['fail']===1)$s['first']=$s['last'];
        array_shift($s['todo']);
        $stop=!$status && (!$s['ok'] || $s['streak']>=3 || !preg_match('/^(timeout|transport|HTTP (408|5\d\d))$/',$why));
        $s['state']=$stop?'Paused after error':($s['todo']?'Queued':'Finished');
        $s['next']=time()+($status?($incremental?15:90):300);
        // Keep the remainder on a daily rotation after the first priority group.
        if(!$incremental && ($s['ok']+$s['fail'])%40===0 && $s['todo']){
            $s['next']=max($s['next'],($s['dayStart']??$s['created'])+86400);
            $s['dayStart']=$s['next'];
        }
        update_option($key,$s,false);
        if($s['state']==='Queued')self::schedule($s);
        if($s['ok'] && ($s['state']!=='Queued'||($status && $s['ok']===1)||($status && $s['ok']%10===0)))BP2_Pages::inspectionSend($j);
    }
    private static function fits($r){
        foreach($r['pages'] as &$row)while(count($row[1])>3 && end($row[1])===null)array_pop($row[1]);
        unset($row);
        return BP2_Pages::valid($r);
    }
    public static function panel(){
        if(!BP2_Research_Manager::allowed() || !self::enabled())return;
        $j=get_option(self::key('job'),[]);
        $s=get_option(self::key(),[]);
        if(($s['window']??0)!==($j['window']??-1))$s=[];
        $rows=BP2_Pages::packet()['pages']??[];
        $scans=count(array_filter($rows,static fn($r)=>$r[2]!==null));
        $results=count(array_filter($rows,static fn($r)=>$r[3]!==null));
        $state=$s['state']??'Ready for a test';
        if($state==='Queued' && $s['expires']<=time())$state='Expired';
        elseif($state==='Queued' && !wp_next_scheduled(self::HOOK))$state='No event scheduled. Retry to requeue.';
        $cards=[
            ['Saved page scans',$scans,count($rows)],
            ['Service archives',count(array_keys($j['paths']??[],'service',true)),count($j['paths']??[])],
            ['Index responses in report',$results,count($rows)],
            ['Inspection attempts this run',($s['ok']??0)+($s['fail']??0),$s['total']??0]
        ];
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:10px">';
        foreach($cards as [$name,$n,$total]){
            echo '<div style="padding:12px;background:#f0f6fc"><strong>'.esc_html($name).'</strong><br>'.(int)$n.' / '.(int)$total;
            if($total)echo '<progress aria-label="'.esc_html($name).'" style="display:block;width:100%" value="'.(int)$n.'" max="'.(int)$total.'"></progress>';
            echo '</div>';
        }
        echo '</div><p><strong>Google URL Inspection</strong> &middot; '.esc_html($state).' &middot; '.(int)($s['ok']??0).' successful, '.(int)($s['fail']??0).' failed</p>';
        if(!empty($s['context']))echo '<p>'.esc_html($s['context']).'</p>';
        foreach(array_unique(array_filter([$s['first']??'', $s['last']??''])) as $line)echo '<p style="overflow-wrap:anywhere">'.esc_html($line).'</p>';
        if($state==='Queued' && ($next=wp_next_scheduled(self::HOOK)))echo '<p>Next check '.gmdate('Y-m-d H:i:s',$next).' UTC</p>';
        if(str_starts_with($state,'Paused'))echo '<p>Further requests paused. A timeout leaves indexing unknown. Check the connection details before retrying.</p>';
    }
}
add_action(BP2_Inspections::HOOK,['BP2_Inspections','tick']);

