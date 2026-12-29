<?php
defined('ABSPATH') || exit;

// Agency hub only. The browser submits a reference to a reviewed server-side finding.
final class BP2_SEO_Actions {
    private static $index=null;
    static function allowed(){
        return class_exists('BP2_Fleet_Research',false) && BP2_Fleet_Research::canManage()
            && function_exists('site_pulse_table') && defined('BP2_PROPOSALS') && BP2_PROPOSALS===true
            && defined('BP2_PLANS') && BP2_PLANS===true;
    }
    static function owners(){
        $me=get_current_user_id();$out=[$me=>'Me'];
        if(function_exists('sp_msg_contacts')){
            foreach(sp_msg_contacts($me) as $contact){
                $uid=(int)$contact['id'];
                if(!$uid||$uid===$me||(!site_pulse_is_god($uid)&&!site_pulse_user_can($uid,'manage_fleet')))continue;
                $profile=site_pulse_get_user_profile($uid);
                $user=get_userdata($uid);
                if($user && ($profile['status']??'')==='active')$out[$uid]=$user->display_name;
            }
        }
        return $out;
    }
    static function prefix($domain,$key){
        return 'seo'.substr(hash('sha256',wp_json_encode([$domain,$key])),0,10);
    }
    static function identity($prefix,$job){
        return $prefix.substr(hash('sha256',wp_json_encode([$job['path'],$job['from']??'',$job['step']])),0,11);
    }
    // One indexed read for the whole Fleet. Shared copies count once.
    static function records($prefix,$fresh=false){
        global $wpdb;
        if(self::$index===null||$fresh){
            $table=site_pulse_table('action_items');
            $rows=$wpdb->get_results("SELECT id,group_id,user_id,status,due_date,resolved_at FROM $table WHERE group_id LIKE 'seo%' ORDER BY id ASC",ARRAY_A);
            if(!is_array($rows)||!empty($wpdb->last_error))throw new RuntimeException('Unable to verify existing tasks. Reload before trying again.');
            self::$index=[];
            foreach($rows as $r){
                $g=$r['group_id'];
                if(!preg_match('/^seo[a-f0-9]{21}[0-9]{8}$/D',$g))continue;
                $site=substr($g,0,13);$id=substr($g,0,24);
                $old=self::$index[$site][$id]??null;
                $done=$r['status']==='resolved';
                if($old&&!$old['done']&&$done)continue;
                self::$index[$site][$id]=['id'=>(int)$r['id'],'user'=>(int)$r['user_id'],'done'=>$done,
                    'date'=>$done?substr((string)$r['resolved_at'],0,10):$r['due_date'],'end'=>substr($g,-8)];
            }
        }
        return self::$index[$prefix]??[];
    }
    static function current($record,$end){
        return $record && (!$record['done']||$record['end']>=str_replace('-','',$end)||($record['date']&&$record['date']>=$end));
    }
    static function snapshot($d,$key){
        $slot=hash('sha256',$d.'|'.$key);
        $pages='bp2_pages_hub_'.$slot;
        $p=get_option($pages,null);
        if(!is_array($p)||empty($p['pages'])||($p['end']??0)<intdiv(time(),86400)-36)return '';
        return hash('sha256',serialize([$p,get_option($pages.'_inspection_history',[]),get_option('bp2_q_'.$slot,null)]));
    }
    static function decorate(&$data,$domain,$key){
        if(!self::allowed())return;
        $prefix=self::prefix($domain,$key);
        try{$records=self::records($prefix);}
        catch(Throwable $e){$data['actionError']=$e->getMessage();return;}
        $owners=self::owners();
        $ticket=['site'=>BP2_Fleet_Research::id($key,$domain),'end'=>$data['end'],'stamp'=>self::snapshot($domain,$key),'jobs'=>[]];
        foreach($data['jobs'] as &$j){
            if(!in_array($j['bucket'],['Approval required','Manual intervention'],true))continue;
            $id=self::identity($prefix,$j);$record=$records[$id]??null;
            if(self::current($record,$data['end'])){
                $j['bucket']=$record['done']?'Completed':'In progress';
                $j['tracking']=$record+['owner'=>$owners[$record['user']]??'Fleet team'];
                continue;
            }
            $j['ref']=$id;
            $ticket['jobs'][$id]=array_intersect_key($j,array_flip(['name','path','from','step','action','why','measure','draft','query']));
        }
        unset($j);
        if(!$ticket['jobs'])return;
        $token=hash('sha256',serialize([get_current_user_id(),$ticket]));
        $name='bp2_task_'.$token;
        if(!$ticket['stamp']||(!set_transient($name,$ticket,3600)&&get_transient($name)!==$ticket)){
            $data['actionError']='Refresh the report to create Action Items.';return;
        }
        $data['actions']=['owners'=>$owners,'url'=>admin_url('admin-ajax.php'),'token'=>$token,'nonce'=>wp_create_nonce('bp2_action_'.$token)];
    }
    static function create($ticket,$ref,$owner,$priority,$due,$draft){
        global $wpdb;
        $me=get_current_user_id();
        if(!self::allowed()||!isset($ticket['jobs'][$ref])||!isset(self::owners()[$owner]))throw new RuntimeException('Refresh the Work plan and verify the assignment.');
        if(!in_array($priority,['low','medium','high'],true))throw new RuntimeException('Select a priority.');
        if(!$due)$due=site_pulse_action_due_for_priority($priority);
        if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$due,$parts)||!checkdate($parts[2],$parts[3],$parts[1]))throw new RuntimeException('Select a valid due date.');
        $site=BP2_Fleet_Research::registry()[$ticket['site']]??null;
        if(!$site||$site['reason'])throw new RuntimeException('Site pairing unavailable.');
        $d=$site['host'];$key=$site['key'];$j=$ticket['jobs'][$ref];
        $prefix=self::prefix($d,$key);
        if(self::identity($prefix,$j)!==$ref)throw new RuntimeException('Reload the site report.');
        $lock='bp2_task_'.get_current_blog_id().'_'.$ref;
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,2)',$lock))!==1)throw new RuntimeException('Another approval is saving. Reload to check its status.');
        try{
            $old=self::records($prefix,true)[$ref]??null;
            if(self::current($old,$ticket['end']))return $old+['existing'=>true,'owner'=>self::owners()[$old['user']]??'Fleet team'];
            if(!$ticket['stamp']||$ticket['stamp']!==self::snapshot($d,$key))throw new RuntimeException('The report changed. Refresh and review the latest recommendation.');
            $lines=[$d.' - '.$j['name'],$j['step'],$j['action'],'Review https://'.$d.($j['from']?:$j['path'])];
            if($j['from']&&$j['path']!==$j['from'])$lines[]='Destination https://'.$d.$j['path'];
            if(!empty($j['query']))$lines[]='Search phrase - '.$j['query'];
            if($j['draft']!==''){
                if(trim($draft)===''||strlen($draft)>4000)throw new RuntimeException('Enter draft wording up to 4,000 bytes.');
                $lines[]='Draft for review - '.$draft;
            }
            $lines[]=$j['why'];$lines[]=$j['measure'];$lines[]='Report through '.$ticket['end'];
            $desc=sanitize_textarea_field(implode("\n",$lines));
            $project=site_pulse_action_project_name($d);
            $now=current_time('mysql');
            $row=['report_id'=>0,'user_id'=>$owner,'created_by'=>$me,'location_id'=>(int)(site_pulse_get_user_profile($owner)['location_id']??0),
                'category'=>'SEO','project'=>$project,'description'=>$desc,'priority'=>$priority,'status'=>'open','due_date'=>$due,
                'group_id'=>$ref.str_replace('-','',$ticket['end']),'created_at'=>$now,'updated_at'=>$now];
            if(strlen($desc)>65000||$wpdb->insert(site_pulse_table('action_items'),$row)!==1)throw new RuntimeException('Could not save the Action Item.');
            $id=(int)$wpdb->insert_id;self::$index=null;
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        site_pulse_action_project_add($owner,$project);
        if($owner!==$me)site_pulse_deliver($owner,'action_pending','New SEO task for '.$d.' - '.$j['step'],$id,'action_item');
        return ['id'=>$id,'owner'=>self::owners()[$owner],'done'=>false,'date'=>$due,'existing'=>false];
    }
    static function ajax(){
        if(!self::allowed()||($_SERVER['REQUEST_METHOD']??'')!=='POST')wp_send_json_error('Access denied.',403);
        $in=wp_unslash($_POST);
        foreach(['token','ref','owner','priority','due','draft'] as $key)if(!is_string($in[$key]??null))wp_send_json_error('Incomplete request.',400);
        if(!preg_match('/^[a-f0-9]{64}$/D',$in['token'])||!ctype_digit($in['owner']))wp_send_json_error('Invalid request.',400);
        check_ajax_referer('bp2_action_'.$in['token'],'nonce');
        $ticket=get_transient('bp2_task_'.$in['token']);
        if(!$ticket||$in['token']!==hash('sha256',serialize([get_current_user_id(),$ticket])))wp_send_json_error('Review expired. Refresh the Work plan.',409);
        try{$result=self::create($ticket,$in['ref'],(int)$in['owner'],$in['priority'],$in['due'],$in['draft']);}
        catch(RuntimeException $e){wp_send_json_error($e->getMessage(),409);}
        wp_send_json_success($result);
    }
}
add_action('wp_ajax_bp2_approve_action',['BP2_SEO_Actions','ajax']);
