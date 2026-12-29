<?php
defined('ABSPATH') || exit;

// Research preferences only. Never accept arbitrary settings, URLs, code or credentials.
final class BP2_Fleet_Research {
    const VERSION='4E.1', RUN='bp2_fleet_research_once';
    const FLAGS=['BP2_MARKETING','BP2_ROLLING','BP2_SEARCH','BP2_RESEARCH','BP2_PAGES','BP2_INTENT','BP2_INVESTIGATE','BP2_INCREMENTAL'];
    static $local='', $policy=[], $problem='';
    static function host($url){
        $p=is_string($url)?parse_url($url):[];
        if(($p['scheme']??'')!=='https'||($p['port']??443)!==443||array_intersect(['user','pass','query','fragment'],array_keys($p)))return '';
        return preg_replace('/^www\./','',strtolower($p['host']??''));
    }
    static function boot(){
        add_action('wp_ajax_bp2_manage_research',[self::class,'manage']);
        if(!function_exists('bpgbp_cfg')||!bpgbp_cfg('SITE_KEY')||!is_file(__DIR__.'/includes-fleet-pulse-client.php'))return;
        require_once __DIR__.'/includes-fleet-pulse-client.php';
        if(!bp_fleet_client_can_push()||!self::host(home_url())||!self::host(bp_fleet_hub_url())||wp_get_environment_type()!=='production')return;
        self::$local='bp2_control_'.hash_hmac('sha256',wp_json_encode([home_url(),bp_fleet_hub_url(),get_current_blog_id(),bpgbp_cfg('SITE_KEY')]),bpgbp_cfg('SITE_SECRET'));
        self::$policy=get_option(self::$local,[]);
        add_action('bp2_control_ack',[self::class,'ack']);
        foreach(self::FLAGS as $flag)if(defined($flag)&&constant($flag)!==true)self::$problem=$flag.' disabled locally';
        foreach(['marketing','research','research-manager','pages','search','intent','investigation','inspections','incremental','verify','diagnosis'] as $part)
            if(!is_file(__DIR__.'/includes-bp2-'.$part.'.php'))self::$problem='Missing module '.$part;
        if(!is_file(__DIR__.'/bp2-pages.js')||!is_file(dirname(__DIR__).'/functions-chron-analytics.php'))self::$problem='Incomplete framework';
        if(self::active()){
            foreach(self::FLAGS as $flag)if(!defined($flag))define($flag,true);
            add_action('init',[self::class,'queue'],20);
            add_action(self::RUN,[self::class,'run']);
        }
    }
    static function ack(){
        if(wp_doing_cron() && self::$local)bp_fleet_client_push();
    }
    static function active(){
        return self::$local && !self::$problem && !empty(self::$policy['on']) && (self::$policy['until']??0)>time();
    }
    static function queue(){
        $p=self::$policy;
        if(!self::active()||!class_exists('BP2_Research',false)||!$p['run']||($p['ran']??0)>=$p['run']||wp_next_scheduled(self::RUN))return;
        wp_schedule_single_event(max(time()+30,$p['run']),self::RUN);
    }
    static function startCycle($regular=false){
        $job=get_option(BP2_Pages::inspectionKey('job'),[]);
        if($job && ($job['phase']??'done')!=='done' && ($job['window']??0)>time()-259200 && wp_next_scheduled(BP2_Pages::HOOK))
            return 'Page job already active';
        if($regular && !empty($job['window']) && $job['window']>time()-86400 && empty($job['errors']) && ($job['phase']??'')==='done')
            return 'Recent cycle already finished';
        return BP2_Pages::pilotResume(true);
    }
    static function run(){
        if(!wp_doing_cron()||!self::active())return;
        $p=get_option(self::$local,[]);
        if($p!==self::$policy||!$p['run']||$p['run']>time()||($p['ran']??0)>=$p['run'])return;
        $claim=self::$local.'_run';
        if((int)get_option($claim,0)>=$p['run'])return;
        global $wpdb;
        $lock=substr($claim,0,60);
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1)return;
        try{
            if(get_option(self::$local,[])!==$p||(int)get_option($claim,0)>=$p['run'])return;
            update_option($claim,$p['run'],false);
            $p['ran']=$p['run'];$p['message']='Starting';
            update_option(self::$local,$p,false);
            try{
                require_once dirname(__DIR__).'/functions-chron-analytics.php';
                if(!bp2_rolling_collection_enabled()||!BP2_Marketing::search_enabled())throw new RuntimeException();
                $p['message']=self::startCycle();
            }catch(Throwable $e){$p['message']='Start failed. Check site logs.';}
            $latest=get_option(self::$local,[]);
            if(($latest['rev']??0)===$p['rev'])update_option(self::$local,array_replace($latest,['message'=>$p['message']]),false);
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
    static function packet(){
        $p=self::$policy;
        $data=['v'=>self::VERSION,'challenge'=>str_replace('-','',wp_generate_uuid4()),'rev'=>$p['rev']??0,
            'on'=>class_exists('BP2_Research',false)&&BP2_Research::slot()!==false,
            'next'=>(int)wp_next_scheduled('bp2_research_window'),'once'=>(int)wp_next_scheduled(self::RUN),
            'problem'=>self::$problem,'message'=>$p['message']??'','ran'=>$p['ran']??0,
            'ga'=>!empty(customer_info()['google-tags']['prop-id'])?'Configured':'No property','gsc'=>'Unverified',
            'theme'=>(string)wp_get_theme(get_template())->get('Version')];
        if(!empty($p['on']) && !self::active() && !$data['problem'])$data['problem']='Settings expired. Awaiting renewed Fleet sync.';
        if(!empty($p['on']) && self::active() && !$data['next'] && !$data['problem'])$data['problem']='No research timer. Check WordPress cron.';
        if(class_exists('BP2_Pages',false)&&method_exists('BP2_Pages','inspectionKey')){
            $job=get_option(BP2_Pages::inspectionKey('job'),[]);
            $inspect=get_option(BP2_Pages::inspectionKey('inspections'),[]);
            $data['phase']=$job['phase']??'';
            if($data['phase'] && $data['message']==='Page batch queued')$data['message']='';
            if(!empty($job['failedStage']))$data['problem']='Failed at '.$job['failedStage'];
            elseif($job && $job['phase']!=='done' && time()>($job['until']??($job['window']+259200)))$data['problem']='Page cycle expired';
            if($inspect)$data['inspections']=($inspect['state']??'').' '.(int)($inspect['ok']??0).' successful, '.(int)($inspect['fail']??0).' failed';
            if($job && $job['phase']==='done' && empty($job['errors']) && !empty($job['window']) && !empty($job['paths'])){
                $report=BP2_Pages::packet();
                $search=class_exists('BP2_Search',false)?BP2_Search::packet():null;
                if($report && $search && $search['status']==='ok' && $report['end']===$job['end'] && $search['end']===gmdate('Y-m-d',$job['end']*86400) && count($report['pages'])>0)
                    $data['success']=$search['end'];
                elseif(!$data['problem'])$data['problem']='Incomplete page or search report';
            }
        }
        if(class_exists('BP2_Marketing',false)&&method_exists('BP2_Marketing','observedDate')){
            foreach(['ga'=>'bp_ga4_daily_clean','gsc'=>'bp_gsc_totals_history'] as $k=>$name){
                $date=BP2_Marketing::observedDate($name);
                if($date)$data[$k]='Data through '.$date;
            }
        }
        return $data;
    }
    static function mac($policy,$signature,$secret){
        return hash_hmac('sha256','bp2-research-v1.'.$signature.'.'.wp_json_encode($policy),$secret);
    }
    static function receive($answer,$sig){
        $p=$answer['research']['policy']??null;$mac=$answer['research']['mac']??null;
        if(!self::$local||!is_array($p)||!is_string($mac)||!hash_equals(self::mac($p,$sig,bpgbp_cfg('SITE_SECRET')),$mac)
            ||($p['key']??'')!==bpgbp_cfg('SITE_KEY')||($p['host']??'')!==self::host(home_url())
            ||!is_bool($p['on']??null)||!is_int($p['slot']??null)||$p['slot']<0||$p['slot']>=112
            ||!is_int($p['run']??null)||!is_int($p['rev']??null)||!is_int($p['issued']??null)||abs(time()-$p['issued'])>300)return;
        $old=get_option(self::$local,[]);
        if($p['rev']<($old['rev']??0))return;
        $p['until']=$p['issued']+7*86400;
        $p['ran']=$old['ran']??0;
        $p['message']=$p['run'] && $p['run']>$p['ran']?'Queued':($old['message']??'');
        if(!$p['on'])$p['message']='Paused';
        elseif(empty($old['on'])&&!$p['run'])$p['message']='';
        update_option(self::$local,$p,false);
        if(($old['rev']??0)!==$p['rev'] && !wp_next_scheduled('bp2_control_ack'))
            wp_schedule_single_event(time()+180,'bp2_control_ack');
        if(!$p['on']||($old['slot']??-1)!==$p['slot']||empty($old['on'])){
            wp_clear_scheduled_hook('bp2_research_window');
            wp_clear_scheduled_hook(self::RUN);
        }
        if(!$p['on']){
            self::$policy=$p;
            foreach(['bp2_pages_batch','bp2_inspect_next','bp2_h_snapshot'] as $hook)wp_clear_scheduled_hook($hook);
        }
    }
    static function id($key,$host){return hash('sha256',$key.'|'.$host);}
    static function registry(){
        global $wpdb;
        $sites=[];$blocked=bpgbp_registry_blocked_sites();
        $rows=$wpdb->get_results("SELECT site_key,site_url,status FROM ".bpgbp_registry_table()." ORDER BY site_url",ARRAY_A);
        foreach($rows?:[] as $r){
            $host=self::host($r['site_url']);$key=$r['site_key'];
            $id=self::id($key,$host);
            $reason=isset($blocked[$key])?'Blocked':($r['status']!=='active'?'Pairing '.$r['status']:(!$host?'HTTPS required':($host===self::host(home_url())?'Fleet hub':'')));
            $sites[$id]=['host'=>$host,'key'=>$key,'reason'=>$reason,'label'=>$host?:$r['site_url']];
        }
        return $sites;
    }
    static function reply($request,$key,$payload){
        global $wpdb;
        $r=$payload['research_control']??null;
        if(!sp_fleet_is_hub()||!is_ssl()||!is_array($r)||($r['v']??'')!==self::VERSION||!is_string($r['challenge']??null)
            ||!preg_match('/^[a-f0-9]{32}$/D',$r['challenge'])||$key!==$request->get_header('x-bpgbp-site')
            ||isset(bpgbp_registry_blocked_sites()[$key])||json_decode($request->get_body(),true)!==$payload)return null;
        $pair=$wpdb->get_row($wpdb->prepare("SELECT site_key,site_url,secret FROM ".bpgbp_registry_table()." WHERE site_key=%s AND status='active'",$key),ARRAY_A);
        $host=self::host($payload['site']['url']??'');
        if(!$host||!$pair||empty($pair['secret'])||$pair['site_key']!==$key||self::host($pair['site_url'])!==$host||$host===self::host(home_url()))return null;
        $ts=(string)$request->get_header('x-bpgbp-timestamp');
        $sig=hash_hmac('sha256',$ts.'.'.$request->get_body(),$pair['secret']);
        if(abs(time()-(int)$ts)>BP_FLEET_MAX_SKEW||!hash_equals($sig,(string)$request->get_header('x-bpgbp-signature')))return null;
        $id=self::id($key,$host);
        $prior=get_option('bp2_seen_'.$id,[]);
        if(($prior['ts']??0)>(int)$ts)return null;
        $seen=['ts'=>(int)$ts,'on'=>($r['on']??false)===true];
        foreach(['rev','next','once','ran'] as $field)$seen[$field]=is_int($r[$field]??null)?$r[$field]:0;
        foreach(['theme','v','phase','message','problem','ga','gsc','inspections'] as $field)
            $seen[$field]=is_string($r[$field]??null)?substr(sanitize_text_field($r[$field]),0,120):'';
        $p=get_option('bp2_pref_'.$id,[]);
        $seen['success']=$prior['success']??'';
        if(!empty($p['on']) && $seen['rev']===$p['rev'] && $seen['on'] && class_exists('BP2_Marketing',false) && BP2_Marketing::search_enabled()){
            $pages=$payload['bp2_pages']??null;$search=$payload['bp2_search']??null;
            $hasPages=class_exists('BP2_Pages',false)&&BP2_Pages::enabled()&&is_array($pages)&&BP2_Pages::valid($pages);
            $hasSearch=is_array($search)&&BP2_Search::valid($search);
            if(!BP2_Marketing::summary(get_option(BP2_Marketing::STORE,[]),$key,$pair['site_url'])){
                if($hasPages)BP2_Pages::store($host,$key,$pages);
                if($hasSearch)BP2_Search::store($host,$key,$search);
            }
            if($hasPages&&$hasSearch){
                if(!empty($pages['pages'])&&($r['success']??'')===$search['end']&&$search['status']==='ok'&&gmdate('Y-m-d',$pages['end']*86400)===$search['end'])
                    $seen['success']=max($seen['success'],$search['end']);
            }
        }
        update_option('bp2_seen_'.$id,$seen,false);
        if(!$p)return null;
        $policy=['key'=>$key,'host'=>$host,'issued'=>time(),'rev'=>$p['rev'],'slot'=>$p['slot'],'run'=>$p['run'],'on'=>$p['on']];
        return ['policy'=>$policy,'mac'=>self::mac($policy,$sig,$pair['secret'])];
    }
    static function extra($domain,$key,$url){
        if(!is_string($key)||!$key||self::host($url)!==$domain)return false;
        $id=self::id($key,$domain);
        return get_option('bp2_pref_'.$id,[]) && get_option('bp2_seen_'.$id,[]);
    }
    static function canManage(){
        if(!is_ssl()||!current_user_can('manage_options')||!function_exists('sp_fleet_is_hub')||!sp_fleet_is_hub()||!sp_fleet_can_manage()
            ||!get_current_user_id()||get_current_user_id()!==site_pulse_effective_user_id())return false;
        $profile=site_pulse_get_user_profile(get_current_user_id());
        return !$profile||($profile['status']??'')==='active';
    }
    static function manage(){
        global $wpdb;
        if(!self::canManage()||($_SERVER['REQUEST_METHOD']??'')!=='POST')wp_send_json_error('Access denied',403);
        check_ajax_referer('bp2_control','nonce');
        $op=$_POST['op']??'';$ids=$_POST['sites']??[];
        if(!in_array($op,['enable','pause','run'],true)||!is_array($ids)||!$ids||count($ids)>500||array_filter($ids,static fn($x)=>!is_string($x)))wp_send_json_error('Invalid selection',400);
        $lock='bp2_fleet_settings_'.get_current_blog_id();
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)',$lock))!==1)wp_send_json_error('Busy. Try again.',409);
        try{
            $sites=self::registry();$load=array_fill(0,112,0);$saved=[];$skipped=0;
            foreach($sites as $id=>$site){
                $p=get_option('bp2_pref_'.$id,[]);
                if(!empty($p['on']))$load[$p['slot']]++;
            }
            foreach(array_unique($ids) as $id){
                if(!isset($sites[$id])||$sites[$id]['reason']){$skipped++;continue;}
                $old=get_option('bp2_pref_'.$id,[]);
                $seen=get_option('bp2_seen_'.$id,[]);
                if($op==='run'&&(($old['run']??0)>($seen['ran']??0))){$skipped++;continue;}
                $slot=$old['slot']??array_search(min($load),$load,true);
                $on=$op!=='pause';
                if(empty($old['on']) && $on)$load[$slot]++;
                $p=['on'=>$on,'slot'=>$slot,'rev'=>($old['rev']??0)+1,'by'=>get_current_user_id(),'at'=>time(),
                    'run'=>$op==='run'?time()+60+count($saved)*21600:($on?($old['run']??0):0)];
                if(update_option('bp2_pref_'.$id,$p,false))$saved[]=$id;
                else $skipped++;
            }
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        wp_send_json_success(['saved'=>$saved,'skipped'=>$skipped]);
    }
    static function stamp($t){return $t>0?gmdate('M j Y H:i',$t):'—';}
    static function panel(){
        if(!self::canManage())return '';
        $h='<section class="sp-section bp2-controls" data-url="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('bp2_control')).'"><h3 class="sp-section__title">Manage site research</h3>
        <p>Enable schedules research every 28 days. Enable and queue also requests a scan, spaced six hours apart within this selection. Settings arrive with the next nightly Fleet sync. Pause stops future batches after sync. Times are UTC.</p>
        <p>Google dates show the most recent measured data. Missing data does not establish an access error. A site with no check-in may need the framework update or pairing.</p>
        <input type="search" class="sp-input" aria-label="Filter research sites" placeholder="Find a site or status">
        <div class="sp-toolbar"><label><input type="checkbox" data-all> Select all visible</label>';
        foreach(['enable'=>'Enable','run'=>'Enable and queue','pause'=>'Pause'] as $op=>$name)$h.='<button type="button" disabled class="unique sp-btn" data-op="'.$op.'">'.$name.'</button>';
        $h.='<span role="status"></span></div><div style="overflow-x:auto"><table class="sp-table"><thead><tr><th>Site / framework</th><th>Fleet sync</th><th>Research</th><th>Google data</th><th>Last successful report / next run</th><th>Progress and issues</th></tr></thead><tbody>';
        global $wpdb;
        $last=array_column($wpdb->get_results("SELECT site_key, MAX(received_at) AS last_seen FROM ".sp_fleet_table()." GROUP BY site_key",ARRAY_A)?:[],'last_seen','site_key');
        foreach(self::registry() as $id=>$site){
            $s=get_option('bp2_seen_'.$id,[]);$p=get_option('bp2_pref_'.$id,[]);
            $state=$p?($p['on']?'Enabled':'Paused'):'Local settings';
            if($p&&$p['rev']!==($s['rev']??0))$state.=' · awaiting sync';
            elseif($s)$state.=$s['on']?' · active':' · inactive';
            $error=$site['reason']?:($s['problem']??'');
            $sync=$s?self::stamp($s['ts']).($s['ts']<time()-172800?' · stale':''):(isset($last[$site['key']])?'Fleet only · '.$last[$site['key']].' · check update':'No check-in');
            $next=($p['run']??0)>($s['ran']??0)?'Queued after '.self::stamp(($s['once']??0)?:$p['run']):self::stamp($s['next']??0);
            if($p && !$p['on'])$next='Paused';
            $h.='<tr><td><label><input type="checkbox" value="'.$id.'" '.disabled((bool)$site['reason'],true,false).'> <b>'.esc_html($site['label']).'</b></label><br>'.esc_html($s?($s['theme'].' · '.$s['v']):'Version unknown').'</td><td>'.esc_html($sync).'</td><td data-state>'.esc_html($state).'</td><td>GSC '.esc_html($s['gsc']??'Unverified').'<br>GA4 '.esc_html($s['ga']??'Unverified').'</td><td>'.esc_html(($s['success']??'')?:'No confirmed report').'<br>Next '.esc_html($next).'</td><td>'.esc_html(implode(' · ',array_filter([$error,$s['phase']??'',$s['message']??'',$s['inspections']??'']))).'</td></tr>';
        }
        return $h.'</tbody></table></div></section>';
    }
}
BP2_Fleet_Research::boot();

