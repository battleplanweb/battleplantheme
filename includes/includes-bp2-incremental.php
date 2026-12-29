<?php
defined('ABSPATH') || exit;
final class BP2_Incremental {
    static function enabled(){
        return defined('BP2_INCREMENTAL') && BP2_INCREMENTAL===true &&
            class_exists('BP2_Research_Manager',false) && BP2_Research_Manager::pilot();
    }
    static function limit(){
        return max(1,min(500,defined('BP2_INSPECTIONS_DAILY')?(int)BP2_INSPECTIONS_DAILY:500));
    }
    // Only revision markers are written on edits. No HTTP, indexing or HTML parsing.
    static function terms($ids){
        if(!self::enabled())return;
        foreach(array_unique($ids) as $id)if((int)$id>0)update_term_meta((int)$id,'_bp2_revision',microtime());
    }
    static function changed($id,$post){
        if(!self::enabled())return;
        if($post->post_type==='testimonials')update_option('bp2_testimonials_revision',microtime(),false);
        if($post->post_type==='jobsite_geo'){
            $ids=wp_get_object_terms($id,'jobsite_geo-services',['fields'=>'ids']);
            if(is_array($ids))self::terms($ids);
        }
    }
    static function assigned($id,$terms,$tt,$taxonomy,$append,$old){
        if($taxonomy!=='jobsite_geo-services'||!self::enabled())return;
        $ids=[];
        foreach(array_unique(array_merge($old,$tt)) as $key){
            $term=get_term_by('term_taxonomy_id',$key,$taxonomy);
            if($term && $term->taxonomy===$taxonomy)$ids[]=$term->term_id;
        }
        self::terms($ids);
    }
    static function signature($obj,$post){
        $data=$post?[$obj->ID,$obj->post_modified_gmt??'', $obj->post_title??'', $obj->post_content??'']:
            [$obj->term_id,$obj->count,$obj->name??'',$obj->description??'',get_term_meta($obj->term_id,'_bp2_revision',true)];
        return hash('sha256',serialize($data));
    }
    static function due($series){
        [$now,$old]=[$series[0]??null,$series[1]??null];
        return $now && $old && $old[2]>=30 &&
            ($now[0]-$old[0]>=5 || ($old[1]-$now[1]>=3 && $now[1]<=$old[1]*0.7));
    }
    static function select(&$j,&$cache,$now){
        $ledgerKey=BP2_Pages::inspectionKey('ledger');
        $ledger=array_intersect_key(get_option($ledgerKey,[]),$j['paths']);
        $j['reuse']=0;
        $cache=array_intersect_key($cache,$j['paths']);
        $j['todo']=[];
        foreach($j['paths'] as $p=>$_){
            $sig=$j['sig'][$p]??'archive';
            if(rtrim($p,'/')==='/testimonials')$sig=hash('sha256',$sig.get_option('bp2_testimonials_revision',''));
            $j['sig'][$p]=$sig;
            $a=$cache[$p]??[];
            $stamp=$ledger[$p]??[];
            if(($stamp[0]??-1)===($a['cycle']??0)){
                $a['index']=$stamp[1];
                $a['checked']=$stamp[2];
            }
            $v=$a['index']??[];
            $age=(90+hexdec(substr(hash('sha256',home_url().'|'.$p),0,4))%91)*86400;
            if(!empty($a['scan']) && ($a['sig']??null)===$sig &&
                ($v[0]??null)==='indexed' && ($v[1]??null)==='matches' && ($v[2]??null)!=='different' &&
                min($a['scanned']??0,$a['checked']??0)>$now-$age && !self::due($j['rows'][$p]??[])){
                // 'at' controls report membership only. Never advance the two evidence dates on reuse.
                $cache[$p]=$a;
                $cache[$p]['cycle']=$cache[$p]['at']=$j['window'];
                ++$j['reuse'];
            }else{
                unset($cache[$p]);
                $j['todo'][]=$p;
            }
        }
    }
    static function record($p,$status,$j){
        $key=BP2_Pages::inspectionKey('ledger');
        $ledger=array_intersect_key(get_option($key,[]),$j['paths']);
        $ledger[$p]=[$j['window'],$status,time()];
        update_option($key,$ledger,false);
    }
    static function reserve($now){
        $key=BP2_Pages::inspectionKey('budget');
        $budget=get_option($key,[]);
        if(($budget['until']??0)<=$now)$budget=['until'=>$now+86400,'used'=>0];
        if($budget['used']>=self::limit())return $budget['until'];
        ++$budget['used'];
        update_option($key,$budget,false);
        return get_option($key,[])===$budget?0:$now+300;
    }
    static function summary($r){
        $n=count($r['pages']);$saved=0;$checked=0;
        foreach($r['pages'] as $row){
            $saved+=(int)($row[2]!==null);
            $checked+=(int)($row[3]!==null);
        }
        return gmdate('Y-m-d',$r['end']*86400).' | '.$saved.'/'.$n.' scans on file | '.$r['reuse'].' carried forward | '.($n-$checked).' without inspection results';
    }
}
add_action('save_post',[BP2_Incremental::class,'changed'],99,2);
add_action('before_delete_post',[BP2_Incremental::class,'changed'],10,2);
add_action('set_object_terms',[BP2_Incremental::class,'assigned'],10,6);
