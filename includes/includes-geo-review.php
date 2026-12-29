<?php
defined('ABSPATH') || exit;

// Site-local. Never send job IDs, city fields or edit links to Fleet.
final class BP_Geo_Review {
    const SERVICE='jobsite_geo-services', AREA='jobsite_geo-service-areas', TYPE='jobsite_geo-service-types';
    const HOLD='_bp_geo_review_hold', PASS='_bp_geo_distinct', LOG='bp_geo_review_log_v1', REDIRECT='bp_geo_review_routes_v1';
    static function allowed(){
        return is_ssl() && get_current_user_id() && current_user_can('manage_options')
            && (!function_exists('site_pulse_effective_user_id') || (int)site_pulse_effective_user_id()===get_current_user_id());
    }
    static function menu(){
        if(self::allowed())add_management_page('Jobsite GEO review','Jobsite GEO review','manage_options','bp-geo-review',[self::class,'screen']);
    }
    static function split($term){
        $key=bp_geo_service_term_key($term);
        if(str_contains($key,'--')){
            [$type,$area]=explode('--',$key,2);
        }else{
            $parts=bp_geo_parse_service_slug($key);
            $type=sanitize_title($parts['service']);
            $area=sanitize_title($parts['city']).'-'.$parts['state'];
        }
        return [$type,$area];
    }
    static function flat($type,$area){return sanitize_title($type.'-'.$area);}
    static function candidates($slug,$terms){
        // A location inside the type can survive a city change. Require the
        // proposed archive to have the exact base service and the same state.
        $out=[];
        foreach($terms as $term){
            if(!$term->count || $term->slug===$slug)continue;
            if(strtok($term->slug,'-')!==strtok($slug,'-'))continue;
            [$type,$area]=self::split($term);
            if(!$type || preg_match('/-'.preg_quote(substr($area,-2),'/').'$/D',$type) || !preg_match('/^([a-z0-9-]+)-([a-z]{2})$/D',$area,$m)
                || self::flat($type,$area)!==$term->slug || !str_starts_with($slug,$type.'-'))continue;
            $tail=substr($slug,strlen($type)+1);
            if(!str_ends_with($tail,'-'.$m[2]))continue;
            $cities=explode('-'.$m[2].'-',substr($tail,0,-3));
            if(count($cities)>2 || preg_match('/-(?:tx|fl|ar|ca|ny|ga|al|la|ok|tn|ms|az|nc|sc|oh|va|pa|il|mo|wa|co|mi|in|md|mn|wi|nj|ky|or|nv|ut|ia|id|ks|nm|ne|nd|sd|ak|hi|me|vt|nh|ma|ct|ri|de|mt|wy|wv|dc)-/',$m[1]))continue;
            foreach($cities as $city){
                $near=strlen($city)>=4 && strlen($m[1])>=4 && levenshtein($city,$m[1])===1;
                for($i=0;!$near && $i+1<strlen($city);$i++){
                    $swap=$city;[$swap[$i],$swap[$i+1]]=[$city[$i+1],$city[$i]];
                    $near=$swap===$m[1];
                }
                if(($near && $city!==$m[1]) || (count($cities)>1 && $city===$m[1])){
                    $out[(int)$term->term_id]=$term;
                }
            }
        }
        return $out;
    }
    static function stronger($from,$matches){
        return array_filter($matches,static function($to)use($from){
            return (int)$to->count>(int)$from->count || substr_count($from->slug,'-'.substr($from->slug,-2))>1;
        });
    }
    static function terms(){
        $items=get_terms(['taxonomy'=>self::SERVICE,'hide_empty'=>false]);
        return is_wp_error($items)?[]:$items;
    }
    static function protectedTerms(){
        $protected=[];
        foreach(get_option(self::LOG,[]) as $entry){
            foreach([self::SERVICE,self::TYPE] as $tax)
                foreach($entry['before'][$tax] as $id)$protected[$tax][$id]=true;
        }
        return $protected;
    }
    static function clearHold($id,$services){
        $hold=get_post_meta($id,self::HOLD,true);
        if(is_array($hold)&&count($hold)===2&&in_array(self::flat(...$hold),array_map('sanitize_title',$services),true))
            delete_post_meta($id,self::HOLD);
    }
    static function guard($id,$type,$area){
        $slug=self::flat($type,$area);
        if(!$id || !$type || !$area || get_post_type($id)!=='jobsite_geo')return false;
        if(get_post_meta($id,self::PASS,true)===$slug && !isset(get_option(self::REDIRECT,[])[$slug]))return true;
        $existing=get_term_by('slug',$slug,self::SERVICE);
        $routes=get_option(self::REDIRECT,[]);
        $state=substr($area,-2);
        $double=preg_match('/-'.preg_quote($state,'/').'-/',$slug);
        if(!$double && $existing && $existing->count && !isset($routes[$slug])){
            if(has_term((int)$existing->term_id,self::SERVICE,$id))return true;
            if(!self::stronger($existing,self::candidates($slug,self::terms())))return true;
        }
        if(!$double && !isset($routes[$slug]) && !self::candidates($slug,self::terms()))return true;
        update_post_meta($id,self::HOLD,[$type,$area]);
        return false;
    }
    static function snapshot($id){
        $post=get_post($id);
        if(!$post || $post->post_type!=='jobsite_geo'||!current_user_can('edit_post',$id))return [];
        $s=['city'=>(string)get_post_meta($id,'city',true),'state'=>(string)get_post_meta($id,'state',true),
            'hold'=>get_post_meta($id,self::HOLD,true),'pass'=>get_post_meta($id,self::PASS,true)];
        foreach([self::SERVICE,self::TYPE,self::AREA] as $tax){
            $obj=get_taxonomy($tax);
            if(!$obj || !current_user_can($obj->cap->assign_terms))return [];
            $ids=wp_get_object_terms($id,$tax,['fields'=>'ids']);
            if(is_wp_error($ids))return [];
            $ids=array_map('intval',$ids);sort($ids);$s[$tax]=$ids;
        }
        return $s;
    }
    static function target($s,$source,$dest){
        if(!$s || !$dest || !$dest->count || count($s[self::TYPE])>1 || count($s[self::AREA])>1 || count($s[self::SERVICE])>1)return [];
        if($source && ($s[self::SERVICE]!==[(int)$source->term_id] || $s['hold']))return [];
        if(!$source && (!is_array($s['hold'])||count($s['hold'])!==2))return [];
        if(!$source && $s[self::SERVICE]){
            $oldTerm=get_term($s[self::SERVICE][0],self::SERVICE);
            if(!$oldTerm||is_wp_error($oldTerm)||!is_array($s['hold'])||!in_array($oldTerm->slug,[self::flat(...$s['hold']),$dest->slug],true))return [];
        }
        $slug=$source?$source->slug:self::flat(...$s['hold']);
        if(!self::candidates($slug,[$dest]))return [];
        [$type,$area]=self::split($dest);
        $city=substr($area,0,-3);
        if(!$s['city'] || !$s['state'] || bp_geo_normalize_state($s['state'])!==substr($area,-2))return [];
        $saved=sanitize_title($s['city']);
        $tail=substr($slug,strlen($type)+1);
        if(!$saved || (!in_array($saved,explode('-'.substr($area,-2).'-',substr($tail,0,-3)),true) && $saved!==$city))return [];
        foreach([self::TYPE=>$type,self::AREA=>$area] as $tax=>$expected){
            if(!$s[$tax])continue;
            $current=get_term($s[$tax][0],$tax);
            if(!$current||is_wp_error($current))return [];
            if($current->slug!==$expected && ($tax===self::TYPE?!str_starts_with($slug,$current->slug.'-'):!str_ends_with($slug,'-'.$current->slug)))return [];
        }
        $to=$s;
        foreach([self::TYPE=>$type,self::AREA=>$area] as $tax=>$slugPart){
            $t=get_term_by('slug',$slugPart,$tax);
            if(!$t)return [];
            $to[$tax]=[(int)$t->term_id];
        }
        $to[self::SERVICE]=[(int)$dest->term_id];
        $to['city']=$saved===$city?$s['city']:ucwords(str_replace('-',' ',$city));
        $to['hold']='';$to['pass']='';
        return $to;
    }
    static function write($id,$s){
        foreach([self::TYPE,self::AREA,self::SERVICE] as $tax){
            foreach($s[$tax] as $tid)if(!term_exists($tid,$tax))return false;
        }
        foreach([self::TYPE,self::AREA,self::SERVICE] as $tax){
            if(is_wp_error(wp_set_object_terms($id,$s[$tax],$tax,false)))return false;
        }
        foreach(['city'=>'city','hold'=>self::HOLD,'pass'=>self::PASS] as $k=>$field){
            if($s[$k]==='')delete_post_meta($id,$field);
            else update_post_meta($id,$field,wp_slash($s[$k]));
        }
        return self::snapshot($id)===$s;
    }
    static function routeTarget($slug,$tid){
        if(!preg_match('/^[a-z0-9-]+$/D',$slug))return false;
        $old=get_term_by('slug',$slug,self::SERVICE);
        if($old){
            $ids=get_objects_in_term((int)$old->term_id,self::SERVICE);
            if(is_wp_error($ids)||$ids)return false;
        }
        $dest=get_term((int)$tid,self::SERVICE);
        if(!$dest || is_wp_error($dest)||!self::candidates($slug,[$dest]))return false;
        $url=get_term_link($dest);
        return !is_wp_error($url) && untrailingslashit($url)===untrailingslashit(home_url('/service/'.$dest->slug.'/'))?$url:false;
    }
    static function redirect(){
        if(is_admin()||!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true)||!empty($_GET))return;
        $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
        $prefix=parse_url(home_url('/service/'),PHP_URL_PATH);
        if(!$path||!$prefix||!str_starts_with($path,$prefix))return;
        $slug=rtrim(substr($path,strlen($prefix)),'/');
        $id=get_option(self::REDIRECT,[])[$slug]??0;
        if($id && ($url=self::routeTarget($slug,$id)) && wp_safe_redirect($url,301))exit;
    }
    static function proposal($op,$id,$old,$new){
        $s=self::snapshot($id);
        if(!$s)return [];
        $source=$old?get_term($old,self::SERVICE):null;
        if($old && (!$source||is_wp_error($source)))return [];
        $log=get_option(self::LOG,[]);
        $last=$log[$id]??[];
        if($op==='undo'){
            if(!$last||$s!==$last['after']||isset(get_option(self::REDIRECT,[])[$last['slug']]))return [];
            return [$s,$last['before'],$last['slug']];
        }
        if($op==='route'||$op==='unroute'){
            if(!$new||!$last||$last['tid']!==$new||!$last['old'])return [];
            $slug=$last['slug'];$routes=get_option(self::REDIRECT,[]);
            if($op==='route' && ($s!==$last['after'] || isset($routes[$slug])||!self::routeTarget($slug,$new)))return [];
            if($op==='unroute' && ($routes[$slug]??0)!==$new)return [];
            return [$s,$s,$slug];
        }
        if($op==='distinct' && !$new && (($source && $s[self::SERVICE]===[$old] && !$s['hold']) ||
            (!$old && is_array($s['hold']) && count($s['hold'])===2))){
            $slug=$source?$source->slug:self::flat(...$s['hold']);
            if(isset(get_option(self::REDIRECT,[])[$slug]))return [];
            $after=$s;$after['pass']=$slug;$after['hold']='';
            return [$s,$after,$slug];
        }
        if($op!=='move'||!$new)return [];
        $dest=get_term($new,self::SERVICE);
        if(!$dest||is_wp_error($dest))return [];
        $after=self::target($s,$source,$dest);
        return $after?[$s,$after,$source?$source->slug:self::flat(...$s['hold']),$dest->slug]:[];
    }
    static function token($op,$id,$old,$new,$plan){
        return 'bp_geo_review_'.hash('sha256',serialize([get_current_blog_id(),$op,$id,$old,$new,$plan]));
    }
    static function form($op,$id,$old,$new,$label){
        $plan=self::proposal($op,$id,$old,$new);
        if(!$plan)return false;
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field(self::token($op,$id,$old,$new,$plan));
        foreach(compact('op','id','old','new')+['action'=>'bp_geo_review'] as $k=>$v)
            echo '<input type="hidden" name="'.esc_attr($k).'" value="'.esc_attr($v).'">';
        if($op==='move'){
            echo '<p>Proposed archive <strong>'.esc_html('/service/'.$plan[3].'/').'</strong><br>City after approval <strong>'.esc_html($plan[1]['city']).'</strong>. The service type and area will match this archive.</p>';
            if($plan[0]['city']!==$plan[1]['city'])echo '<p>City will change. Check the map pin and wording separately. Neither will be rewritten.</p>';
        }
        echo '<p><label><input required type="checkbox" name="confirmed" value="yes"> I verified this action</label> ';
        submit_button($label,'secondary','submit',false);
        echo '</p></form>';
        return true;
    }
    static function apply(){
        if(!self::allowed() || ($_SERVER['REQUEST_METHOD']??'')!=='POST'||($_POST['confirmed']??'')!=='yes')wp_die('Approval required.');
        $id=absint($_POST['id']??0);$old=absint($_POST['old']??0);$new=absint($_POST['new']??0);
        $op=sanitize_key($_POST['op']??'');
        if(!$id)wp_die('Missing job.');
        $plan=self::proposal($op,$id,$old,$new);
        if(!$plan)wp_die('This job has changed or cannot be corrected safely. Reload the review.');
        check_admin_referer(self::token($op,$id,$old,$new,$plan));
        global $wpdb;
        $lock='bp_geo_review_'.get_current_blog_id();
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1)wp_die('Another correction is in progress.');
        try{
            if(self::proposal($op,$id,$old,$new)!==$plan)throw new RuntimeException('Reload the review.');
            self::commit($op,$id,$old,$new,$plan);
        }catch(Throwable $e){
            $error=$e;
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        if(isset($error))wp_die('Could not verify this change. Inspect the job and review history before retrying.');
        wp_safe_redirect(admin_url('tools.php?page=bp-geo-review&updated_job='.$id));exit;
    }
    static function commit($op,$id,$old,$new,$plan){
        [$before,$after,$slug]=$plan;
        if(in_array($op,['route','unroute'],true)){
            $routes=get_option(self::REDIRECT,[]);
            if($op==='route')$routes[$slug]=$new;
            else unset($routes[$slug]);
            update_option(self::REDIRECT,$routes,false);
            if(get_option(self::REDIRECT,[])!==$routes)throw new RuntimeException();
            return;
        }
        $log=get_option(self::LOG,[]);
        $original=$log;
        if($op==='undo')unset($log[$id]);
        else $log[$id]=['before'=>$before,'after'=>$after,'slug'=>$slug,'old'=>$old,'tid'=>$new,'user'=>get_current_user_id(),'at'=>time()];
        try{
            if(!self::write($id,$after))throw new RuntimeException();
            update_option(self::LOG,$log,false);
            if(get_option(self::LOG,[])!==$log)throw new RuntimeException();
        }catch(Throwable $e){
            self::write($id,$before);
            update_option(self::LOG,$original,false);
            throw $e;
        }
    }
    static function notice(){
        if(!self::allowed() || !function_exists('get_current_screen'))return;
        $screen=get_current_screen();
        if(!$screen || $screen->post_type!=='jobsite_geo')return;
        if(get_posts(['post_type'=>'jobsite_geo','post_status'=>'any','fields'=>'ids','posts_per_page'=>1,'meta_key'=>self::HOLD])){
            echo '<div class="notice notice-warning"><p>Some service archives are on hold. <a href="'.esc_url(admin_url('tools.php?page=bp-geo-review')).'">Review Jobsite GEO locations</a></p></div>';
        }
    }
    static function correction($id,$old,$new,$terms){
        $plan=self::proposal('move',$id,$old,$new);
        if(!$plan)return [];
        [$before,$after,$slug]=$plan;
        $matches=self::candidates($slug,$terms);
        if(count($matches)!==1 || !isset($matches[$new]) || $before['pass']===$slug)return [];
        $dest=$matches[$new];
        if($old){
            $source=get_term($old,self::SERVICE);
            if(!$source || is_wp_error($source) || ($dest->count<$source->count && !self::stronger($source,[$dest])))return [];
        }
        [$type,$area]=self::split($dest);
        $suffix=substr($area,-3);
        $parts=explode($suffix.'-',substr($slug,strlen($type)+1,-3));
        $to=substr($area,0,-3);
        $other=array_values(array_unique(array_diff($parts,[$to])));
        if(count($other)!==1 || !self::candidates(self::flat($type,$other[0].$suffix),[$dest]))return [];
        $key=$other[0].$suffix.'_'.$area;
        $label=ucwords(str_replace('-',' ',$other[0])).', '.strtoupper(substr($area,-2)).' → '.$after['city'].', '.strtoupper(substr($area,-2));
        return [$key,$label,$plan];
    }
    static function redirectItem($id,$new){
        $plan=self::proposal('route',$id,0,$new);
        if(!$plan)return [];
        foreach(get_option(self::LOG,[]) as $entry){
            if($entry['slug']===$plan[2] && $entry['tid']!==$new)return [];
        }
        $dest=get_term($new,self::SERVICE);
        if(!$dest||is_wp_error($dest))return [];
        $plan[]=$dest->slug;
        return ['redirects','301 redirects',$plan];
    }
    static function batch(){
        global $wpdb;
        $key=$_POST['pair']??null;
        $rows=$_POST['jobs']??null;
        if(!self::allowed() || $_SERVER['REQUEST_METHOD']!=='POST' || !is_string($key) || !is_array($rows) || !$rows || count($rows)>8)wp_send_json_error('Invalid request',403);
        check_ajax_referer('bp_geo_batch_'.$key,'nonce');
        $lock='bp_geo_review_'.get_current_blog_id();
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1)wp_send_json_error('Busy',409);
        try{
            $terms=self::terms();$result=[];$seen=[];
            foreach($rows as $row){
                if(!is_string($row)||!preg_match('/^(\d+):(\d+):(\d+):([a-zA-Z0-9]+)$/D',$row,$m)){
                    $result[]='Skipped';continue;
                }
                [$id,$old,$new]=[(int)$m[1],(int)$m[2],(int)$m[3]];
                $route=$key==='redirects';
                $item=$route?(!$old?self::redirectItem($id,$new):[]):self::correction($id,$old,$new,$terms);
                if(isset($seen[$id])||!$item||$item[0]!==$key||!wp_verify_nonce($m[4],self::token('bulk-'.$key,$id,$old,$new,$item[2]))){
                    $result[]='Skipped. Reload and verify.';continue;
                }
                $seen[$id]=true;
                try{
                    self::commit($route?'route':'move',$id,$old,$new,$item[2]);
                    $result[]='Approved';
                }catch(Throwable $e){
                    $result[]='Check job and history before retrying.';
                }
            }
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        wp_send_json_success($result);
    }
    static function bulkScreen($groups,$terms){
        $pairs=[];
        foreach($groups as [$id,$slug,$old,$matches]){
            if(count($matches)!==1)continue;
            $new=(int)array_key_first($matches);
            $item=self::correction($id,$old,$new,$terms);
            if(!$item)continue;
            [$key,$label,$plan]=$item;
            $token=wp_create_nonce(self::token('bulk-'.$key,$id,$old,$new,$plan));
            $pairs[$key]['label']=$label;
            $pairs[$key]['jobs'][$id]=["$id:$old:$new:$token",$plan];
        }
        $routes=[];
        foreach(array_reverse(get_option(self::LOG,[]),true) as $id=>$entry){
            $new=(int)$entry['tid'];
            if(!$new||!$entry['old']||isset($routes[$entry['slug']]))continue;
            $item=self::redirectItem((int)$id,$new);
            if(!$item)continue;
            $token=wp_create_nonce(self::token('bulk-redirects',(int)$id,0,$new,$item[2]));
            $routes[$entry['slug']]=[$id,"$id:0:$new:$token",$item[2]];
        }
        echo '<h2>301 redirects ('.count($routes).')</h2>';
        if(!$routes)echo '<p>No eligible redirects awaiting approval.</p>';
        else{
            echo '<fieldset class="bp-geo-pair" data-pair="redirects" data-nonce="'.esc_attr(wp_create_nonce('bp_geo_batch_redirects')).'"><h3>Approve permanent redirects</h3>';
            echo '<p>Each old address appears once. Verify that each destination covers the same service and location. Uncheck any uncertain matches.</p>';
            echo '<p><label><input type="checkbox" class="pick-all"> Select All ('.count($routes).')</label> &nbsp; <button type="button" class="button button-primary" disabled>Approve All</button> <strong role="status"></strong></p>';
            echo '<table class="widefat striped"><thead><tr><th>Old address</th><th>Destination</th><th>Result</th></tr></thead><tbody>';
            foreach($routes as [$id,$value,$plan]){
                echo '<tr><td><label><input type="checkbox" value="'.esc_attr($value).'"> '.esc_html('/service/'.$plan[2].'/').'</label></td><td>'.esc_html('/service/'.$plan[3].'/').'</td><td></td></tr>';
            }
            echo '</tbody></table></fieldset>';
        }
        if(!$pairs&&!$routes)return;
        if($pairs)
        echo '<h2>Approve city corrections</h2><p>Select jobs for one spelling change at a time. Check the direction and saved locations. Redirects stay unchanged.</p>';
        foreach($pairs as $key=>$pair){
            echo '<fieldset class="bp-geo-pair" data-pair="'.esc_attr($key).'" data-nonce="'.esc_attr(wp_create_nonce('bp_geo_batch_'.$key)).'"><h3>'.esc_html($pair['label']).'</h3>';
            echo '<p><label><input type="checkbox" class="pick-all"> Select All ('.count($pair['jobs']).')</label> &nbsp; <button type="button" class="button button-primary" disabled>Approve All</button> <strong role="status"></strong></p><table class="widefat striped"><thead><tr><th>Job</th><th>Saved city</th><th>Current or held archive → destination</th><th>Result</th></tr></thead><tbody>';
            foreach($pair['jobs'] as $id=>[$value,$plan]){
                echo '<tr><td><label><input type="checkbox" value="'.esc_attr($value).'"> #'.$id.'</label> <a href="'.esc_url(get_edit_post_link($id,'raw')).'">'.esc_html(get_the_title($id)).'</a></td><td>'.esc_html($plan[0]['city'].' '.$plan[0]['state']).'</td><td>'.esc_html($plan[2].' → '.$plan[3]).'</td><td></td></tr>';
            }
            echo '</tbody></table></fieldset>';
        }
        echo <<<'HTML'
<script data-bp-geo-bulk>
(() => {
 const groups = [...document.querySelectorAll('.bp-geo-pair')];
 for(const group of groups){
    const all=group.querySelector('.pick-all'), button=group.querySelector('button'), status=group.querySelector('[role=status]');
    const jobs=[...group.querySelectorAll('tbody input')];
    const selected=()=>jobs.filter(j=>j.checked);
    function sync(){
        const n=selected().length;
        all.checked=n===jobs.length;
        all.indeterminate=n>0 && !all.checked;
        button.disabled=!n;
        button.textContent=(all.indeterminate?'Approve Selected':'Approve All')+' ('+(n||jobs.length)+')';
    }
    group.addEventListener('change',e=>{
        if(e.target===all)jobs.forEach(j=>j.checked=all.checked);
        sync();
    });
    sync();
    button.addEventListener('click',async()=>{
        const picks=selected(), label=group.querySelector('h3').textContent;
        if(!picks.length || !confirm(group.dataset.pair==='redirects' ? 'Enable '+picks.length+' permanent 301 redirect(s)? Confirm that you verified every selected destination. No jobs will be edited.' : 'Approve '+picks.length+' job(s) for '+label+'? This updates the selected jobs and their archive assignments.'))return;
        groups.forEach(g=>g.disabled=true);
        let done=0, ok=0;
        try{
            while(done<picks.length){
                status.textContent='Checking '+(done+1)+' of '+picks.length+'…';
                const chunk=picks.slice(done,done+8);
                const body=new URLSearchParams({action:'bp_geo_approve_batch',pair:group.dataset.pair,nonce:group.dataset.nonce});
                chunk.forEach(j=>body.append('jobs[]',j.value));
                const response=await fetch(window.ajaxurl,{method:'POST',body});
                const result=await response.json();
                if(!response.ok || !result.success || !Array.isArray(result.data) || result.data.length!==chunk.length)throw Error();
                chunk.forEach((j,i)=>{
                    j.closest('tr').lastElementChild.textContent=result.data[i];
                    if(result.data[i]==='Approved')ok++;
                });
                done+=chunk.length;
            }
            status.textContent=ok+' approved, '+(done-ok)+' need review. ';
        }catch(e){
            status.textContent=ok+' confirmed approved. Stopped with '+(picks.length-done)+' unconfirmed. Check history before retrying. ';
        }
        const reload=document.createElement('a');
        reload.href='tools.php?page=bp-geo-review';
        reload.textContent='Refresh jobs and history';
        status.append(reload);
        group.dataset.finished='1';
        groups.forEach(g=>g.disabled=!!g.dataset.finished);
    });
 }
})();
</script>
HTML;
    }
    static function screen(){
        if(!self::allowed())wp_die('Access denied.');
        echo '<div class="wrap"><h1>Jobsite GEO review</h1><p>Compare the saved job location with each archive. Verify the original job before approving a move. Similar names can represent different cities. Individual actions are available below.</p>';
        if(!empty($_GET['updated_job']))echo '<p class="notice notice-success">Saved the approved action for job #'.absint($_GET['updated_job']).'.</p>';
        $terms=self::terms();$groups=[];$log=get_option(self::LOG,[]);
        foreach($terms as $term){
            $matches=self::candidates($term->slug,$terms);
            $matches=array_filter($matches,static fn($to)=>(int)$to->count>=(int)$term->count||self::stronger($term,[$to]));
            if(!$matches)continue;
            $ids=get_objects_in_term((int)$term->term_id,self::SERVICE);
            if(is_wp_error($ids))continue;
            foreach($ids as $id){
                $id=(int)$id;
                if(get_post_meta($id,self::PASS,true)===$term->slug)continue;
                $groups[$id.'-'.$term->term_id]=[$id,$term->slug,(int)$term->term_id,$matches];
            }
        }
        foreach(get_posts(['post_type'=>'jobsite_geo','post_status'=>'any','fields'=>'ids','posts_per_page'=>-1,'meta_key'=>self::HOLD]) as $id){
            $hold=get_post_meta($id,self::HOLD,true);
            if(!is_array($hold)||count($hold)!==2)continue;
            $slug=self::flat(...$hold);
            $groups[$id.'-0']=[(int)$id,$slug,0,self::candidates($slug,$terms)];
        }
        self::bulkScreen($groups,$terms);
        echo '<h2>Jobs to review</h2>';
        $shown=0;
        foreach($groups as [$id,$slug,$old,$matches]){
            $s=self::snapshot($id);
            if(!$s||($s['hold']&&$old))continue;
            $shown++;
            echo '<hr><h3><a href="'.esc_url(get_edit_post_link($id,'raw')).'">Job #'.$id.' '.esc_html(get_the_title($id)).'</a></h3>';
            echo '<p>Saved location <strong>'.esc_html($s['city'].' '.$s['state']).'</strong> &middot; '.esc_html(get_post_status($id)).'<br>'.($old?'Assigned':'Held before assignment').' &middot; '.esc_html('/service/'.$slug.'/').'</p>';
            $found=false;
            foreach($matches as $tid=>$dest){
                if(self::form('move',$id,$old,$tid,'Move job #'.$id))$found=true;
                else echo '<p>Possible match '.esc_html($dest->slug).'. Check the job manually before editing.</p>';
            }
            if(!$found)echo '<p>Open the job and check its city, state and taxonomy assignments. No safe one-click correction is available.</p>';
            self::form('distinct',$id,$old,0,$old?'Keep this spelling for this job':'Allow this spelling, then resave the job');
        }
        if(!$shown)echo '<p>No matching issues found in the available records.</p>';
        echo '<h2>Latest approved change per job</h2><p>A 301 is available only after the old address has no assigned jobs. Verify equivalent content first. Disable the redirect before undoing a move. Clear hosting caches after changes.</p>';
        $disabledLinks=[];
        foreach(array_reverse($log,true) as $id=>$entry){
            if(!current_user_can('edit_post',$id))continue;
            $tid=$entry['tid'];$dest=$tid?get_term($tid,self::SERVICE):false;
            echo '<hr><p>Job #'.(int)$id.' &middot; '.esc_html(gmdate('Y-m-d H:i',$entry['at'])).' UTC &middot; User #'.(int)$entry['user'].'<br>'.esc_html('/service/'.$entry['slug'].'/').' &rarr; '.esc_html($dest&&!is_wp_error($dest)?'/service/'.$dest->slug.'/':($tid?'Target unavailable':'Spelling allowed')).'</p>';
            // Pending redirects are approved once per URL above.
            if(!isset($disabledLinks[$entry['slug']]) && self::form('unroute',$id,0,$tid,'Disable 301 redirect'))$disabledLinks[$entry['slug']]=true;
            self::form('undo',$id,0,0,'Undo last correction');
        }
        echo '</div>';
    }
}
add_action('admin_menu',[BP_Geo_Review::class,'menu']);
add_action('admin_post_bp_geo_review',[BP_Geo_Review::class,'apply']);
add_action('template_redirect',[BP_Geo_Review::class,'redirect'],1);
add_action('admin_notices',[BP_Geo_Review::class,'notice']);

add_action('wp_ajax_bp_geo_approve_batch',[BP_Geo_Review::class,'batch']);
