<?php
defined('ABSPATH') || exit;
final class BP2_Research_Manager {
    const HOOK='bp2_pilot_manual_worker';
    const JOB='bp2_pilot_manual_state';
    static function pilot(){
        if(class_exists('BP2_Fleet_Research',false)&&BP2_Fleet_Research::active())return BP2_Research::slot()!==false;
        return BP2_Research::slot()!==false &&
            preg_replace('/^www\./','',strtolower((string)parse_url(home_url(),PHP_URL_HOST)))==='lovejoyhvac.com';
    }
    static function allowed(){
        return self::pilot() && preg_replace('/^www\./','',strtolower((string)parse_url(home_url(),PHP_URL_HOST)))==='lovejoyhvac.com' && is_ssl() && current_user_can('manage_options') && get_current_user_id()
            && (!function_exists('site_pulse_effective_user_id') || site_pulse_effective_user_id()===get_current_user_id());
    }
    static function config(){
        $issues=[];
        foreach(['BP2_INTENT','BP2_INVESTIGATE','BP2_PAGES'] as $flag)
            if(!defined($flag)||constant($flag)!==true)$issues[]=$flag.' off';
        foreach(['includes-bp2-marketing.php','includes-fleet-pulse-client.php','includes-bp2-search.php','includes-bp2-intent.php','includes-bp2-investigation.php','includes-bp2-pages.php','bp2-pages.js'] as $file)
            if(!is_file(__DIR__.'/'.$file))$issues[]='Missing '.$file;
        if(!is_file(dirname(__DIR__).'/functions-chron-analytics.php'))$issues[]='Analytics module missing';
        return $issues;
    }
    private static function load(){
        if(self::config())return false;
        require_once __DIR__.'/includes-bp2-marketing.php';
        require_once __DIR__.'/includes-fleet-pulse-client.php';
        return BP2_Marketing::secure_pair() && BP2_Marketing::search_enabled()
            && method_exists('BP2_Search','pilotStatus') && method_exists('BP2_Pages','pilotStatus')
            && class_exists('BP2_Investigation',false) && BP2_Investigation::enabled();
    }
    static function inspectionReady(){
        return class_exists('BP2_Inspections',false) && BP2_Inspections::enabled();
    }
    static function submit(){
        if(!self::allowed() || ($_SERVER['REQUEST_METHOD']??'')!=='POST')wp_die('Access denied.','',['response'=>403]);
        check_admin_referer('bp2_pilot_manual');
        $op=$_POST['job']??'';
        if(!in_array($op,['run','resume','send','probe','retry'],true)||!self::load() || (in_array($op,['probe','retry'],true) && !self::inspectionReady()))wp_die('Check the research settings.','',['response'=>409]);
        $s=get_option(self::JOB,[]);
        if((($s['status']??'')==='Queued' && ($s['time']??0)>time()-1800) || ($s['time']??0)>time()-120)wp_die('A request was recently queued. Return to Analytics in two minutes.','',['response'=>409]);
        $id=wp_generate_uuid4();
        $s=['id'=>$id,'op'=>$op,'user'=>get_current_user_id(),'time'=>time(),'status'=>'Queued'];
        update_option(self::JOB,$s,false);
        if(!wp_schedule_single_event(time()+5,self::HOOK,[$id])){
            $s['status']='Scheduling failed';update_option(self::JOB,$s,false);
        }
        wp_safe_redirect(admin_url('index.php?page=bp-analytics'));exit;
    }
    static function run($id){
        if(!wp_doing_cron() || !self::pilot())return;
        $s=get_option(self::JOB,[]);
        if(!is_string($id)||($s['id']??null)!==$id||($s['status']??'')!=='Queued')return;
        if(!user_can($s['user'],'manage_options')||time()-$s['time']>1800){
            $s['status']='Expired or access revoked';update_option(self::JOB,$s,false);return;
        }
        global $wpdb;
        $name='bp2_manual_'.hash('sha256',$id);
        if((int)$wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",$name,(string)time()))!==1)return;
        if((get_option(self::JOB,[])['id']??'')!==$id){delete_option($name);return;}
        $s['status']='Running';$s['time']=time();update_option(self::JOB,$s,false);
        try{
            if(!self::load())$s['status']='Check pairing, files and switches';
            elseif(in_array($s['op'],['probe','retry'],true)){
                $s['status']=self::inspectionReady()?BP2_Inspections::start($s['op'],$s['user']):'Inspection module unavailable';
            }
            elseif($s['op']==='send'){
                $s['status']=bp_fleet_client_push()?'Fleet HTTP 200. Check the stored counts in Fleet.':'Fleet transmission failed';
            }else{
                require_once dirname(__DIR__).'/functions-chron-analytics.php';
                $scheduled=get_option(BP2_Research::STATE,[]);
                if(($scheduled['started']??0)>time()-120 || !bp2_rolling_collection_enabled()){
                    $s['status']='Scheduled job just started or pairing unavailable. Retry later.';
                }else{
                    $pages=BP2_Pages::pilotResume($s['op']==='run');
                    $search=BP2_Search::pilotStatus();
                    $retry=$s['op']==='run'||!$search['complete'];
                    $s['status']=$pages.' | Search '.($retry?BP2_Search::collect(true,true):'already complete');
                }
            }
        }catch(Throwable $e){$s['status']='Worker interrupted. Check the PHP error log.';error_log('BP2 pilot worker failed in '.basename($e->getFile()).' line '.$e->getLine());}
        $s['time']=time();
        if((get_option(self::JOB,[])['id']??'')===$id)update_option(self::JOB,$s,false);
        delete_option($name);
    }
    static function panel(){
        if(!self::allowed() || !in_array(get_current_screen()->id??'',['dashboard','dashboard_page_bp-analytics'],true))return;
        $s=get_option(self::JOB,[]);
        $lines=self::config();$ready=false;
        if(!$lines && !($ready=self::load()))$lines[]='Check pairing and versions of the search and pages modules.';
        if($ready){
            $search=BP2_Search::pilotStatus();
            $lines[]=$search['line'];
            $lines[]=BP2_Pages::pilotStatus();
            $next=wp_next_scheduled(BP2_Pages::HOOK);
            $lines[]='Next page batch · '.($next?gmdate('Y-m-d H:i:s',$next).' UTC':'none queued');
            $last=get_option('bp_fleet_last_push',0);
            $lines[]='Last Fleet HTTP success · '.($last?gmdate('Y-m-d H:i',$last).' UTC':'unknown').(get_option('bp_fleet_last_error')?' · most recent send failed':'');
        }
        if(($s['status']??'')==='Queued' && $s['time']<time()-1800)$s['status']='Queue timed out. Requeue and check WP-Cron.';
        if(($s['status']??'')==='Running' && $s['time']<time()-600)$s['status']='Completion unconfirmed. Check hosting logs.';
        if($s)$lines[]='Manual '.$s['op'].' · '.gmdate('Y-m-d H:i:s',$s['time']).' UTC · '.$s['status'];
        echo '<div class="notice notice-info"><h2>Research Management · Lovejoy</h2>';
        if($ready && self::inspectionReady()){
            BP2_Inspections::panel();
            echo '<details><summary>Research and delivery details</summary>';
        }
        foreach($lines as $line)echo '<p>'.esc_html($line).'</p>';
        if($ready){
            if(self::inspectionReady())echo '</details>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="bp2_pilot_manual">';
            wp_nonce_field('bp2_pilot_manual');
            if(self::inspectionReady()){
                echo '<p><button type="submit" name="job" value="probe" class="button button-primary">Test One URL</button> <button type="submit" name="job" value="retry" class="button">Retry Missing Inspections</button></p>';
                echo '<p>Test checks one outstanding priority URL. Retry checks the remaining selection. Both use saved scans and run in the background.</p>';
            }
            foreach(['resume'=>'Resume Incomplete Research','run'=>'Run Research Now','send'=>'Send Results to Fleet'] as $op=>$label)
                echo '<button type="submit" class="button '.($op==='resume'?'button-primary':'').'" name="job" value="'.$op.'">'.$label.'</button> ';
            echo '</form><p>Resume keeps progress. Run starts a fresh page cycle when no batch is active and refreshes search. Jobs run in the background. Reload to check progress. Completed results send automatically.</p>';
        }
        echo '</div>';
    }
}
add_action('admin_notices',['BP2_Research_Manager','panel']);
add_action('admin_post_bp2_pilot_manual',['BP2_Research_Manager','submit']);
add_action(BP2_Research_Manager::HOOK,['BP2_Research_Manager','run']);

if(is_file(__DIR__.'/includes-bp2-inspections.php'))require_once __DIR__.'/includes-bp2-inspections.php';
