<?php
defined('ABSPATH') || exit;

/** Private Fleet workflow. Only an opaque offer ID and a fixed task code cross sites. */
final class BP2_Work {
    const TASKS = [
        'phone' => 'Check the phone number and hours on your Google listing. Compare recent calls with your phone log.',
        'service' => 'Confirm the towns and services listed on your website. Send any corrections to Battle Plan.',
        'job' => 'Add one completed job to Jobsite GEO. Leave customer names and private details out of public text and photos.',
    ];
    const GROUPS = ['Review now','Local comparisons'];
    const MEASURES = ['calls'=>'Call taps','web'=>'Website clicks','views'=>'Listing views','search_clicks'=>'US search clicks','sessions'=>'Visits'];
    static function enabled(): bool {
        return defined('BP2_WORK') && BP2_WORK === true && defined('BP2_OPPORTUNITIES') && BP2_OPPORTUNITIES === true
            && BP2_Marketing::rolling_enabled();
    }
    static function esc($v): string {
        return str_replace('[','&#91;',esc_html((string)$v));
    }
    static function id($domain,$key,$group): string {
        return hash('sha256',wp_json_encode([$domain,$key,$group]));
    }
    static function read($id): array {
        return get_option('bp2_case_'.$id,[]) ?: [];
    }
    private static function store($id,$case): void {
        if (!update_option('bp2_case_'.$id,$case,false) && self::read($id)!==$case) throw new RuntimeException('Save failed');
    }
    // Atomic option insert serializes dashboard submissions and nightly updates.
    private static function locked($id,$callback) {
        $name='bp2_lock_'.$id;
        if (!add_option($name,time(),'',false)) throw new RuntimeException('Busy');
        try {return $callback();} finally {delete_option($name);}
    }
    static function allowed_task($code): bool {
        $u=get_current_user_id();
        if (!site_pulse_user_can($u,'view_action_items')) return false;
        return $code!=='job' || (function_exists('sp_jobsites_ready') && sp_jobsites_ready()
            && (site_pulse_user_can($u,'add_jobsites') || site_pulse_user_can($u,'manage_jobsites')));
    }
    private static function insert_task($text,$token): int {
        global $wpdb;
        $uid=get_current_user_id();
        $profile=site_pulse_get_user_profile($uid);
        $table=site_pulse_table('action_items');
        $marker=substr(hash('sha256','bp2:'.$token),0,32);
        $existing=$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE group_id=%s LIMIT 1",$marker));
        if ($existing) return (int)$existing;
        $now=current_time('mysql');
        $ok=$wpdb->insert($table,['report_id'=>0,'user_id'=>$uid,'created_by'=>$uid,'location_id'=>(int)($profile['location_id']??0),
            'category'=>'Marketing','project'=>'Site Pulse','description'=>$text,'priority'=>'medium','status'=>'open',
            'due_date'=>site_pulse_action_due_for_priority('medium'),'group_id'=>$marker,'created_at'=>$now,'updated_at'=>$now]);
        if (!$ok || !$wpdb->insert_id) throw new RuntimeException('Task failed');
        return (int)$wpdb->insert_id;
    }
    static function transition($id,$issue,$version,$op,$note,$roll,$now): void {
        self::locked($id,static function() use ($id,$issue,$version,$op,$note,$roll,$now){
            $case=self::read($id);
            if (($case['version']??0)!==$version) throw new RuntimeException('Stale');
            $state=$case['state']??'new';
            $allowed=['new'=>['inspect','accept','dismiss'],'inspect'=>['accept','dismiss'],'accepted'=>['mine','offer','done','dismiss'],'dismissed'=>['reopen'],'done'=>['reopen']];
            if (!in_array($op,$allowed[$state]??[],true)) throw new RuntimeException('Invalid transition');
            if (!$case && !$issue) throw new RuntimeException('Expired');
            if ($op==='reopen') {
                if ($state==='done' && count($case['checks'])<3) throw new RuntimeException('Still tracking');
                $archive='bp2_past_'.$id.'_'.$version;
                if (!add_option($archive,$case,'',false) && get_option($archive)!==$case) throw new RuntimeException('Archive failed');
                $case=[];
            }
            if (!$case) $case=['issue'=>$issue,'state'=>'inspect','checks'=>[],'events'=>[]];
            if ($op==='accept') $case['state']='accepted';
            if ($op==='dismiss') $case['state']='dismissed';
            if ($op==='mine' || $op==='offer') {
                if (isset($case['assignment'])) throw new RuntimeException('Already assigned');
                if ($op==='mine') {
                    if (!self::allowed_task('mine')) throw new RuntimeException('Denied');
                    $task=self::insert_task($case['issue'][0].' — '.$case['issue'][4],$id.'-'.$version);
                    $case['assignment']='Agency Action Item #'.$task;
                } else {
                    if (!isset(self::TASKS[$note])) throw new RuntimeException('Bad code');
                    $case['offer']=['id'=>bin2hex(random_bytes(16)),'code'=>$note];
                    $case['assignment']='Customer request pending';
                }
            }
            if ($op==='done') {
                if (trim($note)==='' || strlen($note)>1200) throw new RuntimeException('Missing work');
                $case['state']='done';
                $case['changed']=$now;
                $case['work']=$note;
                // A signed coverage report can still have no comparable 28-day totals.
                $case['baseline']=null;
                if (BP2_Marketing::valid_roll($roll,$now,4)) {
                    foreach (self::MEASURES as $key=>$label) {
                        if ($roll['data'][$key][0][1]!==null) {
                            $case['baseline']=$roll;
                            break;
                        }
                    }
                }
            }
            if (in_array($op,['dismiss','done'],true)) unset($case['offer']);
            $case['events'][]=[$now,get_current_user_id(),$op,$note];
            $case['version']=$version+1;
            self::store($id,$case);
        });
    }
    static function valid_offer($v): bool {
        return is_array($v) && array_keys($v)===['id','code'] && is_string($v['id']) && preg_match('/^[a-f0-9]{32}$/D',$v['id'])
            && is_string($v['code']) && isset(self::TASKS[$v['code']]);
    }
    // Evaluate the first complete reporting window ending on or within six days after each target.
    static function assess($case,$roll,$now) {
        if (($case['state']??'')!=='done' || !BP2_Marketing::valid_roll($roll,$now,4)) return $case;
        $elapsed=intdiv(strtotime($roll['end'].' UTC'),86400)-intdiv($case['changed'],86400);
        foreach ([30,60,90] as $day) {
            if ($elapsed<$day || isset($case['checks'][$day])) continue;
            $text=[];
            if ($elapsed>$day+6) $text[]='Missed observation window';
            elseif (!$case['baseline']) $text[]='No complete baseline at the time of change';
            else {
                foreach (self::MEASURES as $k=>$label) {
                    $before=$case['baseline']['data'][$k][0][1]; $after=$roll['data'][$k][0][1];
                    if ($before!==null && $after!==null) $text[]="$label $before → $after";
                }
                if (!$text && $elapsed<$day+6) continue;
                if (!$text) $text[]='Incomplete observations';
            }
            $case['checks'][$day]=[$roll['end'],implode(' · ',$text)];
        }
        return $case;
    }
    static function nightly($summary,$ack,$now) {
        $offers=[];
        foreach (self::GROUPS as $group) {
            $id=self::id($summary['domain'],$summary['key'],$group);
            if (!self::read($id)) continue;
            try {
                self::locked($id,static function() use($summary,$ack,$now,$id,&$offers){
                    $old=self::read($id);
                    $case=self::assess($old,$summary['recent']??null,$now);
                    if (isset($case['offer'])) {
                        if (in_array($case['offer']['id'],$ack,true)) {
                            $case['assignment']='Customer accepted in Site Pulse';
                            unset($case['offer']);
                        } else $offers[]=$case['offer'];
                    }
                    if ($old!==$case) {++$case['version'];self::store($id,$case);}
                });
            } catch (Throwable $e) {error_log('BP2 follow-up postponed');}
        }
        return $offers;
    }

    static function receipt_key($scope,$token) {
        return 'bp2_taken_'.hash('sha256',$scope.'|'.$token);
    }
    static function claim($offer,$scope) {
        if (!self::valid_offer($offer) || !self::allowed_task($offer['code'])) throw new RuntimeException('Not available');
        $receipt=self::receipt_key($scope,$offer['id']);
        self::locked($receipt,static function() use($receipt,$offer){
            if (get_option($receipt)) return;
            $task=self::insert_task(self::TASKS[$offer['code']],$receipt);
            if (!add_option($receipt,$task,'',false)) throw new RuntimeException('Receipt failed');
        });
    }
    private static function form($id,$version,$buttons,$field='') {
        $html='<form method="post" class="sp-actions"><input type="hidden" name="bp2_case" value="'.$id.'"><input type="hidden" name="bp2_version" value="'.$version.'"><input type="hidden" name="bp2_proof" value="'.wp_create_nonce('bp2:'.$id.':'.$version).'">'.$field;
        foreach ($buttons as $action=>$label) $html.='<button type="submit" name="bp2_op" class="unique sp-btn sp-btn--secondary" value="'.$action.'">'.$label.'</button>';
        return $html.'</form>';
    }
    static function customer($summary,$scope) {
        $html='';
        foreach (($summary['offers']??[]) as $offer) {
            if (!self::allowed_task($offer['code']) || get_option(self::receipt_key($scope,$offer['id']))) continue;
            $html.='<section class="sp-card"><h3>Request from Battle Plan</h3><p>'.self::TASKS[$offer['code']].'</p>'
                .self::form($offer['id'],0,['claim'=>'Add to my Action Items']).'</section>';
        }
        return $html;
    }
    static function candidates($sets,$rows) {
        $list=[];
        foreach(self::GROUPS as $group) {
            $issues=[];
            foreach($sets[$group]??[] as $issue) $issues[$issue[0]]=$issue;
            foreach($rows as $domain=>$row) {
                if (true!==($row['verified']??false) || empty($row['key'])) continue;
                $id=self::id($domain,$row['key'],$group);
                $case=self::read($id);
                if (!$case && !isset($issues[$domain])) continue;
                $issue=$issues[$domain]??$case['issue'];
                $list[$id]=[$issue,$case,$group,isset($issues[$domain])];
            }
        }
        uasort($list,static fn($x,$y)=>$y[0][1]<=>$x[0][1]);
        return $list;
    }
    static function render($sets,$rows) {
        $groups=[];
        foreach(self::candidates($sets,$rows) as $id=>[$issue,$case,$group,$current]) {
            $state=$case['state']??'new'; $v=$case['version']??0;
            $label=['new'=>'New','inspect'=>'Investigating','accepted'=>'Accepted','done'=>'Follow-up','dismissed'=>'Dismissed'][$state];
            $body='<details><summary>'.self::esc($issue[0]).' · '.$label.'</summary><div class="sp-stack"><small>'.$group.' · '.self::esc($issue[2]).($current?'':' · previously flagged').'</small><p>'.self::esc($issue[3]).'</p><p>'.self::esc($issue[4]).'</p>';
            if (isset($case['assignment'])) $body.='<p>'.self::esc($case['assignment']).'</p>';
            if ($state==='new' || $state==='inspect') {
                $actions=['accept'=>'Accept','dismiss'=>'Dismiss'];
                if ($state==='new') $actions=['inspect'=>'Investigate']+$actions;
                $body.=self::form($id,$v,$actions);
            } elseif ($state==='accepted') {
                if (!isset($case['assignment'])) {
                    if (self::allowed_task('mine')) $body.=self::form($id,$v,['mine'=>'Add to my Action Items']);
                    $select='<label>Customer sees this request on their next eligible site sync<select class="sp-select" required name="bp2_note"><option value="">Select a request</option>';
                    foreach(self::TASKS as $key=>$text) $select.='<option value="'.$key.'">'.self::esc($text).'</option>';
                    $body.=self::form($id,$v,['offer'=>'Queue customer request'],$select.'</select></label>');
                }
                $body.=self::form($id,$v,['done'=>'Record improvement today'],'<label>What changed? Private to Fleet<textarea class="sp-input" name="bp2_note" required maxlength="400"></textarea></label>');
                $body.=self::form($id,$v,['dismiss'=>'Dismiss investigation']);
            } elseif ($state==='done') {
                $body.='<p>'.gmdate('Y-m-d',$case['changed']).' · '.self::esc($case['work']).'</p>';
                $body.=$case['baseline']
                    ? '<p>Compare 28-day periods with the baseline ending '.self::esc($case['baseline']['end']).'. Changes do not establish cause.</p>'
                    : '<p>No complete 28-day baseline was available when the change was recorded.</p>';
                foreach ([30,60,90] as $day) {
                    $check=$case['checks'][$day]??null;
                    $target=gmdate('Y-m-d',$case['changed']+$day*86400);
                    $body.='<p>Day '.$day.' · '.($check?self::esc(implode(' · ',$check)):'Target '.$target.' · awaiting signed data').'</p>';
                }
            }
            if ($state==='dismissed' || ($state==='done' && count($case['checks'])===3)) $body.=self::form($id,$v,['reopen'=>'Reopen investigation']);
            $groups[$label][]=$body.'</div></details>';
        }
        $html='<section class="sp-card"><h3>Opportunity management</h3><p>Investigations stay private. Only the selected request goes to a customer. Closing a case does not delete an existing Action Item.</p>';
        foreach(['Investigating','Accepted','New','Follow-up','Dismissed'] as $label) {
            if(empty($groups[$label])) continue;
            $html.='<details'.($label==='Dismissed'?'':' open').'><summary>'.$label.' · '.count($groups[$label]).'</summary>'.implode('',$groups[$label]).'</details>';
        }
        return $html.'</section>';
    }
}
