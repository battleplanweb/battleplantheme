<?php
defined('ABSPATH') || exit;
final class BP2_Opportunities {
    // A related block excludes exactly its own seed. Never sum blocks or URLs.
    static function enrich(&$p){
        $p['topic']=strtolower($p['service'].'|'.$p['city']);
        $p['sample']=null;
        if($p['shown']===$p['target'] || !$p['target'])return;
        $related=$p['group'][0][0]??null;
        if(!$related || !$related[2])return;
        $p['sample']=[$p['m'][0]+$related[0],$p['m'][1]+$related[1],1+$related[2]];
        $p['facts'][]='Shown URL only: '.number_format($p['m'][1]).' exact + '.number_format($related[1]).' related appearances. Each sampled phrase counted once. Other URLs excluded.';
    }
    static function label($p){
        $parts=BP2_Verify::parts($p['shown']);
        if(!$parts)return match($p['shown']){'/'=>'home page','/services/'=>'services page',default=>'reported page'};
        return $parts[0].' '.$parts[1].' page';
    }
    static function headline($p){
        [$clicks,$impressions,$terms]=$p['sample'];
        return 'Your '.self::label($p).' earned '.number_format($clicks).' '.($clicks===1?'click':'clicks').' from '.number_format($impressions).' appearances across '.number_format($terms).' sampled searches for '.$p['service'].' in '.$p['city'].'.';
    }
    static function compare($a,$b){
        return [$b['score'],$b['m'][1],$a['query'],$a['shown']]<=>[$a['score'],$a['m'][1],$b['query'],$b['shown']];
    }
    static function ranked($list){
        // Prefer the largest exact phrase when samples describe the same search family and pair.
        $pairs=[];
        foreach($list as $p){
            $key=$p['topic'].'|'.$p['shown'].'|'.$p['target'];
            $old=$pairs[$key]??null;
            if(!$old || [(int)!!$p['sample'],$p['m'][1],$p['score']]>[(int)!!$old['sample'],$old['m'][1],$old['score']])$pairs[$key]=$p;
        }
        $list=array_values($pairs);
        usort($list,[self::class,'compare']);
        $out=[];$used=[];
        foreach($list as $p){
            if(isset($used[$p['topic']])||($p['target'] && isset($used[$p['target']])))continue;
            $used[$p['topic']]=true;
            if($p['target'])$used[$p['target']]=true;
            $out[]=$p;
        }
        return $out;
    }
    static function next($p){
        $d=$p['decision']??null;
        if(!$d)return BP2_Plan::standardSummary($p);
        return $d['work'].($d['draft']!==''?' Draft: '.$d['draft']:'');
    }
    static function panel($plans){
        if(!$plans)return '';
        $html='<section class="bp-priorities sp-section"><h3>Agency recommendations</h3><p>All '.count($plans).' qualified groups in this search sample. Impressions can repeat.</p>';
        foreach($plans as $i=>$p){
            $line=$p['sample']?self::headline($p):'For "'.$p['query'].'", the reported page earned '.number_format($p['m'][0]).' clicks from '.number_format($p['m'][1]).' appearances.';
            $d=$p['decision']??[];
            $html.='<details class="bp-task sp-card"'.($i===0?' open':'').'><summary>'.esc_html(($i+1).'. '.$p['service'].' in '.$p['city']).'</summary><div class="sp-section"><p>'.esc_html($line).'</p><strong>'.esc_html($d['step']??'Next step').'</strong><p>'.esc_html($d['work']??self::next($p)).'</p>';
            if(!empty($d['draft']))$html.='<label class="sp-field">Suggested wording · edits last until refresh<textarea class="sp-textarea" rows="3">'.esc_html($d['draft']).'</textarea></label>';
            $html.='<details><summary class="sp-link">Technical evidence</summary>Reported page · '.esc_html($p['shown']).($p['target']?' <br>Candidate · '.esc_html($p['target']):'').'<br>Example search · '.esc_html($p['query']).'</details></div></details>';
        }
        return $html.'</section>';
    }
    // Fleet page reports are loaded only for the selected site or a single-site view.
    static function review($domain,$row,$r){
        if(!class_exists('BP2_Proposal',false)||!class_exists('BP2_Plan',false)||!BP2_Plan::enabled()
            ||!BP2_Proposal::allowed()||!class_exists('BP2_Evidence',false)||empty($r['checks'])
            ||isset(bpgbp_registry_blocked_sites()[$row['key']]))return [];
        global $wpdb;
        $pair=$wpdb->get_row($wpdb->prepare('SELECT site_key, site_url FROM '.bpgbp_registry_table().' WHERE site_key = %s AND status = %s',$row['key'],'active'),ARRAY_A);
        if(!$pair||!BP2_Marketing::summary([$domain=>$row],$pair['site_key'],$pair['site_url']))return [];
        $pages=BP2_Evidence::load($domain,$row['key'],$r['end']);
        if(!$pages)return [];
        $list=BP2_Plan::plans($r,BP2_Intent::pick($r,$domain,true),$pages,true);
        $map=[];
        foreach($list as $p)$map[$p['query']."\n".$p['shown']]=$p;
        return [self::ranked($list),$map];
    }
    static function peer($row){
        $peer=$row[6][4]??null;
        if(!$peer)return '';
        [$path,$percent,$n]=$peer;
        return 'Highest estimated paragraph overlap among '.$n.' sampled same-service pages: '.$percent.'% with '.$path.'. '.($percent>=65?'Review repeated passages for a verified local example. Similarity alone cannot explain indexing.':'This sample does not establish a duplication problem.');
    }
}

