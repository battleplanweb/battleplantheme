<?php
defined('ABSPATH') || exit;

// Read-only, agency-only. The caller has checked the active pair and signed page snapshot.
final class BP2_Decisions {
    static function panel($domain,$row,$packet,$history=[],$received=[]){
        $data=self::data($domain,$row,$packet,$history,$received);
        if(!$data)return '';
        if(class_exists('BP2_SEO_Actions',false))BP2_SEO_Actions::decorate($data,$domain,$row['key']);
        return '<script type="application/json" data-bp-decisions>'.json_encode($data,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>';
    }
    static function data($domain,$row,$packet,$history=[],$received=[]){
        if(!class_exists('BP2_Proposal',false)||!BP2_Proposal::allowed()
            ||!class_exists('BP2_Plan',false)||!BP2_Plan::enabled()
            ||!class_exists('BP2_Search',false)||!class_exists('BP2_Diagnosis',false))return '';
        $end=gmdate('Y-m-d',$packet['end']*86400);
        $r=BP2_Search::sourceReport($domain,$row);
        $searchDate=$r['end']??null;
        if(($r['end']??null)!==$end)$r=null;
        // Fill missing search-side evidence only within this selected, validated site and date.
        if($r && !empty($r['checks'])){
            $byPath=array_column($packet['pages'],null,0);
            foreach($r['checks'] as $i=>$check){
                $dest=$r['intent'][$i][1]??'';
                $idx=$byPath[$dest][3]??null;
                if($dest && ($check[3]??null)===null && $idx===['indexed','matches','matches']
                   && !(($packet['probe'][$dest][1]??0)&3)
                   && ($packet['probe'][$dest][2]??1)===1)$r['checks'][$i][3]=$idx;
            }
        }
        $plans=[];
        if($r && class_exists('BP2_Opportunities',false))
            $plans=BP2_Opportunities::review($domain,$row,$r)[0]??[];
        $data=self::build($packet['pages'],$plans,$r,$packet['probe']??[],($history[0]??PHP_INT_MAX)<$packet['end']?$history:[]);
        $data['searchDate']=$searchDate;
        $data['scans']=count(array_filter($packet['pages'],static fn($x)=>$x[2]!==null));
        $data['inspections']=count(array_filter($packet['pages'],static fn($x)=>$x[3]!==null));
        $data['inventory']=count($packet['pages']);
        $stamps=array_column($packet['probe']??[],3);
        $data['coverage']='Page report received '.(($received[1]??null)===$packet['end']?gmdate('M j, Y H:i',$received[0]).' UTC':'(receipt time unknown)')
            .'. HTTP records '.count($stamps).' of '.count($packet['pages']).'. '
            .($stamps?'Newest check '.gmdate('M j, Y H:i',max($stamps)).' UTC.':'No dated checks received.');
        $data['domain']=$domain;
        $data['end']=$end;
        return $data;
    }

    static function build($pages,$plans,$report,$probe=[],$history=[]){
        $keep=[];$skip=0;$mapped=[];$queries=[];$jobs=[];$used=[];$blocked=[];
        foreach($pages as $row){
            $url=$row[0];
            if((($probe[$url][1]??0)&3)||BP2_Pages::geoSource($url)||in_array($row[3][3]??'',['meta','header'],true)){
                ++$skip;continue;
            }
            $keep[$url]=$row;
            $why=BP2_Diagnosis::issue($row[3]);
            if($why)$blocked[$url]=$why;
        }
        $pairs=array_merge($report['items']??[],$report['discovery']['rows']??[]);
        foreach($pairs as $item){
            [$q,$url,$m,$old,$other]=$item;
            if(!isset($keep[$url])||($other&&!isset($keep[$other])))continue;
            $queries[$url][]=$item;
        }
        foreach($plans as $p){
            $from=$p['shown'];$to=$p['target']?:$from;
            if(!isset($keep[$from],$keep[$to]))continue;
            // A source problem takes precedence over editing the source.
            $path=isset($blocked[$from])?$from:$to;
            $mapped[$path][]=$p;
            $used[$from][$p['query']]=true;
            if($p['target'])foreach($report['items']??[] as $i=>$candidate){
                if($candidate[1]===$from && ($report['intent'][$i][1]??null)===$to)
                    $used[$from][$candidate[0]]=true;
            }
        }
        foreach($keep as $path=>$row){
            [, $series,$scan,$idx]=$row;
            $now=$series[0]??null;$before=$series[1]??null;
            $why=$blocked[$path]??'';
            $related=$mapped[$path]??[];
            $extra=$queries[$path]??[];
            $label=$path==='/'?'Home page':$path;
            if(class_exists('BP2_Verify',false) && ($parts=BP2_Verify::parts($path)))
                $label=$parts[0].' '.$parts[1].' in '.$parts[2];
            $facts=[];
            if($now)$facts[]="Page totals this period: {$now[1]} clicks from {$now[2]} impressions, average position {$now[0]}.";
            if($before)$facts[]="Previous period: {$before[1]} clicks from {$before[2]} impressions, average position {$before[0]}.";
            if($idx)$facts[]="Inspection: {$idx[0]}. Google’s preferred URL: {$idx[1]}.";
            if($extra)$facts[]=count($extra).' qualifying query and page pairs. Each search is listed separately below.';
            $base=['path'=>$path,'name'=>$label,'facts'=>$facts,'pairs'=>$extra,'score'=>0,'draft'=>'','from'=>'','query'=>''];
            $demand=min(90,(int)round(log(1+($now[2]??0))*10));
            $loss=$before&&$now?$before[1]-$now[1]:0;
            $measure='Compare clicks and impressions for this page over the next 28 complete days with the prior 28. Record the change date.';
            $indexMeasure='Reinspect this exact URL after the next crawl. Record whether Google indexed it and which URL it chose.';
            if($why){
                [$reason,$action]=BP2_Diagnosis::ACTIONS[$why]??BP2_Diagnosis::ACTIONS['other'];
                if(class_exists('BP2_Evidence',false)){
                    $action=BP2_Evidence::issue($row,$why)?:$action;
                    if(isset($row[6]))$base['facts'][]=BP2_Evidence::facts($row);
                }
                if(in_array($why,['unknown_url','discovered','crawled'],true))
                    $action=(str_starts_with($path,'/service/')?'Confirm this service is offered at this location. ':'').'In Search Console, inspect the URL and run Test Live URL. '.$action;
                $impact='This page may be missing from search results or Google may prefer another address. Confirm the cause before changing content.';
                if($why==='other')$impact='The inspection did not identify a specific cause. Check the current result before making a change.';
                foreach($related as $p)$base['facts'][]='Related search: “'.$p['query'].'” showed '.$p['shown'].' ('.$p['m'][1].' impressions).';
                $jobs[]=self::job($base,'Check first',$reason,$impact,$action,$indexMeasure,
                    (in_array($why,['server','access','missing','robots'],true)?800:400)+($related?220:0)+$demand,'Inspection recorded. Cause needs verification.');
                continue;
            }
            if($related){
                foreach($related as $p){
                    $x=$base;$x['name']=$p['service'].' in '.$p['city'];$x['from']=$p['shown'];$x['query']=$p['query'];
                    $decision=$p['decision']??[];
                    $draft=trim($decision['draft']??'');
                    $source=$keep[$p['shown']];
                    $ready=$draft!=='' && $p['shown']!==$path && ($idx[0]??'')==='indexed' && ($idx[1]??'')==='matches'
                        && ($idx[2]??'')!=='different' && $source[2]!==null && $scan!==null && ($source[3][0]??'')==='indexed'
                        && ($source[3][1]??'')==='matches' && ($source[3][2]??'')!=='different';
                    $hold=($p['gate']==='monitor'&&!$decision)||($decision['step']??'')==='Keep the existing link';
                    $line=$p['sample']?BP2_Opportunities::headline($p):'For “'.$p['query'].'”, '.$p['shown'].' received '.$p['m'][0].' clicks from '.$p['m'][1].' impressions.';
                    $action=$decision['work']??BP2_Plan::standardSummary($p);
                    if($draft&&!$ready)$action='Verify the live source and destination, indexing, and preferred URLs before considering an additional link.';
                    if($ready){
                        $x['draft']=$draft;
                        $action='Check the live page first. Skip this task if a paragraph already links to the repair page using the correct service and city. '.explode(' Compare clicks for both URLs',$action)[0];
                    }
                    $action=str_replace('the candidate URL',$path,$action);
                    if(!$p['target'])$action='Confirm the company offers '.$p['service'].' in '.$p['city'].'. Check existing service archives for another name and verify a local job example before creating a page.';
                    if($ready)$line.=' Google showed a different service page for this repair search. A direct link could help visitors reach the repair page.';
                    $x['facts']=array_merge($x['facts'],$p['facts']??[]);
                    $jobs[]=self::job($x,$ready?'Review draft':($hold?'Monitor':'Check first'),
                        $ready?'Test a repair link near the top of the page':($draft?'Verify both pages':($decision['step']??($hold?'Watch this search':'Review this search'))),
                        $line,$action,'Compare the same search across all URLs and each affected page for 28 complete days before and after the change. Check whether total clicks improved.',
                        ($ready?650:($hold?0:480))+min(95,(int)$p['score']),$ready?'Moderate. The placement still needs a live check.':'Based on the saved search sample. Confirm before editing.');
                }
                continue;
            }
            $unmapped=array_values(array_filter($extra,static fn($pair)=>!isset($used[$path][$pair[0]])));
            if($now && $before && $before[1]>0 && $loss>=3 && $now[1]<=$before[1]*.7 && min($now[2],$before[2])>=30){
                $jobs[]=self::job($base,'Check first','Investigate lost clicks',"This page lost $loss clicks across comparable periods. Lower demand and lower visibility can both cause a drop.",
                    'In Search Console, filter to this page and compare the two periods. Sort queries by lost clicks. Check whether impressions fell or the page moved down for the same searches. Check seasonal demand before changing wording.',
                    $measure,500+$demand+min(100,$loss),'Click loss measured. Cause unknown.');
            }elseif($unmapped){
                [$q,,$m,$prior,$alt]=$unmapped[0];
                $reason=BP2_Search::proposalReason($m,$prior,$alt);
                $base['query']=$q;
                $base['screen']=$unmapped;
                $step=match($reason){
                    'Clicks fell'=>'Compare the same search across all pages for both periods. Check for a change in demand or a different landing page.',
                    'Few clicks'=>'Check the title and description against the actual service and city requested. Draft a change only if the existing wording misses that intent.',
                    'Shared query'=>'Compare both URLs in Search Console. Check which page meets the request before considering a change. Multiple results alone do not prove competition.',
                    default=>'Compare the landing page with the requested service and location. Confirm an existing matching page before adding content or links.'
                };
                $jobs[]=self::job($base,'Check first',$reason,'“'.$q.'” produced '.$m[0].' clicks from '.$m[1].' appearances for this URL at average position '.$m[2].'.',$step,$measure,310+$demand,'Search data only. Page fit needs review.');
            }elseif($now && $now[2]>=100 && $now[1]===0 && $now[0]<=10){
                $jobs[]=self::job($base,'Check first','Check searches with no clicks','This page averaged a top-ten position with at least 100 impressions and no clicks.',
                    'Filter Search Console by this URL. Identify relevant nonbrand searches and compare the title and description with what those searchers need. Leave unrelated searches alone.',$measure,260+$demand,'Page averages only. Query intent needs review.');
            }else{
                $jobs[]=self::job($base,'Monitor',$now?'No change proposed':'No recent position reported',
                    $now?'The saved signals do not justify an edit. A position change alone is insufficient.':'Missing ranking data cannot establish zero traffic or an indexing problem.',
                    $extra?'Review the associated search task before making a separate change to this page.':'Leave this page unchanged. Compare the next report for sustained loss or new indexing problems.',
                    'Reassess after the next complete reporting period.',0,$idx?'No intervention justified by this snapshot.':'Inspection unavailable. Index status unknown.');
            }
        }
        foreach($jobs as &$job){
            self::investigate($job,$keep,$probe,$history);
            unset($job['screen']);
        }
        unset($job);
        usort($jobs,static fn($a,$b)=>($b['score']<=>$a['score'])?:strcmp($a['path'],$b['path']));
        return ['pages'=>count($keep),'excluded'=>$skip,'pairs'=>array_sum(array_map('count',$queries)),
            'total'=>$report['discovery']['total']??null,'saved'=>count($pairs),'matched'=>(bool)$report,'jobs'=>$jobs];
    }
    private static function investigate(&$job,$pages,$probe,$history){
        $path=$job['path'];$row=$pages[$path];$idx=$row[3];$v=$row[6]??null;
        $issue=BP2_Diagnosis::issue($idx);
        $prior=$history[1][$path]??null;
        $checks=[];$stop='';$uncertain=false;$overlap=false;
        $job['bucket']=match($job['bucket']){
            'Review draft'=>'Approval required','Check first'=>'Manual intervention',default=>'Monitor'
        };
        foreach(array_unique(array_filter([$path,$job['from']])) as $p){
            $a=$pages[$p];$flags=$a[2];$test=$probe[$p]??null;$google=$a[3];
            $prefix=$p===$path?'Page':'Source';
            $http=$test[0]??($flags!==null?200:null);
            $date=$test?' on '.gmdate('M j, Y',$test[3]):' (scan date unavailable)';
            $checks[]=$prefix.' response'.($http?' HTTP '.$http.$date.($http===200?', no redirect followed.':($http>=300&&$http<400?', check the destination.':'.')):' unknown. No usable scan.');
            if($http && $http!==200)$stop="Check $p in a browser. The scanner received HTTP $http. Verify the intended destination and response before editing.";
            $tag=$test[2]??0;
            if($tag===2||$tag===4)$stop="Check the canonical tag on $p and confirm which address should appear in search before editing.";
            $checks[]=$prefix.' HTML canonical '.['unknown','matches','points elsewhere','absent','ambiguous'][$tag].'. Google preferred URL '.($google[1]??'unknown').'. Declared at inspection '.($google[2]??'unknown').'.';
            $checks[]=$prefix.' robots directives '.($http===200&&(($test[1]??0)&4)?'showed no explicit noindex in the scanned HTML or HTTP header.':'not fully captured.').' '.(($google[3]??'')==='robots'?'Google reported a robots.txt block.':'Live Googlebot access unverified.');
            $missing=[];
            if($flags!==null){
                foreach(['title','main heading','description','main or article paragraphs'] as $bit=>$name)
                    if(!($flags&(1<<$bit)))$missing[]=$name;
                $checks[]=$prefix.($missing?' scan did not detect '.implode(', ',$missing).'.':' has a title, main heading, description and paragraph text.').(($flags&16)?' Multiple main headings detected.':'');
            }
            if($flags===null||$missing||($flags&16)||!$test||!($test[1]&4)||$tag!==1||time()-$test[3]>35*86400)$uncertain=true;
        }
        $map=$v[0]??0;$links=$v[1]??0;
        $checks[]='Sitemap '.['unknown','contains this address','did not contain this address in the completed scan'][$map].'. '.($v?$links.' classified inbound sources.':$row[4].' inbound sources observed. Placement unknown.');
        $paragraph=false;
        foreach($v[2]??[] as [$src,$code])if($code>=16)$paragraph=true;
        if($v)$checks[]=$paragraph?'A paragraph link was found.':'No paragraph link confirmed in the examples.';
        if(isset($v[4])){
            [$near,$pct,$n]=$v[4];$overlap=$pct>=70;
            $checks[]="Highest estimated paragraph overlap $pct% with $near among $n comparisons. Similar wording alone does not prove duplication.";
        }else $checks[]='No comparable archive text sample available.';
        $checks[]=$prior?'Earlier report ending '.gmdate('M j, Y',$history[0]*86400).' recorded '.$prior[0].' ('.($prior[3]??'no reason supplied').'). This may reuse an inspection.':'No earlier inspection snapshot available for comparison.';
        $job['checks']=$checks;
        if(!$stop && (!$idx || ($job['from'] && !$pages[$job['from']][3])) &&
           (($prior && BP2_Diagnosis::issue($prior)) || $job['bucket']!=='Monitor') && !$issue){
            $job['bucket']='Awaiting data';$job['draft']='';$job['score']=0;
            $job['step']='Waiting for inspection results';
            $job['why']='The saved report lacks a current inspection for this page or its source. The issue is still open.';
            $job['action']='Wait for the next Fleet delivery. If the site has finished, compare its inspection count and last send time with Fleet.';
            $job['confidence']='Insufficient current evidence.';
            $job['measure']='Reassess when both inspection results are available.';
            return;
        }
        if($stop){
            $job['bucket']='Manual intervention';$job['draft']='';$job['score']=880;
            $job['step']='Verify the page response or canonical tag';$job['action']=$stop;
            $job['why']='A saved technical check needs review before any content change.';
            $job['confidence']='Snapshot only. Verify the current response.';$job['measure']='Confirm the intended URL returns HTTP 200 and has the correct canonical tag.';
            return;
        }
        if($issue && in_array($issue,['discovered','unknown_url','crawled'],true)){
            $job['why']=match($issue){
                'discovered'=>'Google knows this address but did not report it indexed.',
                'unknown_url'=>'Google did not recognize this exact address at inspection.',
                default=>'Google crawled this address and did not include it in the index.'
            };
            $job['action']=match(true){
                $map===2=>'Check whether this public URL belongs in the sitemap. If it does, correct the sitemap and verify the exact address.',
                $v && !$links && !$row[4]=>'Check the rendered service and city pages for a link. Add one relevant link only if none exists and this service is offered.',
                $overlap=>'Compare the page with '.$near.'. Confirm each city has distinct, accurate job information before proposing edits.',
                default=>'Inspect '.$path.' in Search Console and run Test Live URL. Check crawl access and the last crawl date. If available to Google, keep the page unchanged pending the next inspection.'
            };
            if($map===1)$job['action'].=' Keep the existing sitemap entry.';
            if($links||$row[4])$job['action'].=' Keep existing links.';
            $previous=$prior?BP2_Diagnosis::issue($prior):'';
            $progress=$previous==='unknown_url' && $issue==='discovered';
            $block=match(true){
                $path==='/' =>'Homepage requires review.',
                $issue==='crawled'=>'Google already crawled the page without indexing it.',
                $prior && !$progress=>'The issue persisted or the earlier inspection was more favorable.',
                $map!==1||!$links=>'Sitemap presence or links unconfirmed.',
                $overlap=>'High content overlap needs review.',
                $uncertain=>'Page evidence is incomplete or older than 35 days.',
                ($idx[1]??'')==='different'||($idx[2]??'')==='different'=>'Canonical URLs disagree.',
                !$progress && ($job['score']>=620||$job['pairs']||array_filter(array_slice($row[1],0,3)))=>'Search activity warrants an initial review.',
                default=>''
            };
            if($block)$job['checks'][]=$block;
            else{
                $job['bucket']='Automatic';$job['score']=0;
                $job['step']=$progress?'Google discovered the page. Watch for indexing.':'Compare indexing on the next report';
                $job['action']='Keep existing links and the sitemap entry. Site Pulse compares the next dated report and flags an unresolved exclusion for review.';
                $job['confidence']='No technical blocker found in saved checks. Indexing is unconfirmed.';
                $job['measure']='Check for an indexed result on the next report.';
                if($progress)$job['why']='Google previously did not recognize this URL. It has now discovered the page but has not indexed it.';
            }
        }
        if(!empty($job['screen']) && !$uncertain && !$issue && !$overlap && ($idx[0]??'')==='indexed' && ($idx[1]??'')==='matches'){
            $watch=true;
            foreach($job['screen'] as [$q,,$m,$old,$other]){
                $reason=BP2_Search::proposalReason($m,$old,$other);
                if($other || !in_array($reason,['Few clicks','Near top 10'],true) || $m[1]>=100 ||
                    ($old && ($old[0]>$m[0] || BP2_Search::proposalReason($old,null,null))))$watch=false;
            }
            if($watch){
                $job['bucket']='Monitor';$job['score']=0;
                $job['step']='Check whether weak search performance repeats';
                $job['action']='Leave the page unchanged. Each new sampled opportunity has fewer than 100 impressions and no confirmed click loss.';
                $job['confidence']='Small sample. Missing previous results do not establish a trend.';
                $job['measure']='Review if the same search qualifies again, clicks fall or impressions reach 100.';
            }
        }
        // Verify a possible city typo only when a same-service counterpart exists.
        if(!$job['draft'] && (!$issue||in_array($issue,['unknown_url','discovered'],true)) &&
           preg_match('~^(/service/[a-z-]+?-(?:repair|installation|maintenance|inspection|cleaning)-)([a-z-]+)-([a-z]{2})/$~D',$path,$part)){
            [, $prefix,$city,$state]=$part;
            $variants=[];
            if(str_contains($city,'-'.$state.'-'))$variants[]=explode('-'.$state.'-',$city)[0];
            for($k=0;$k<strlen($city)-1;$k++){
                $alt=$city;[$alt[$k],$alt[$k+1]]=[$city[$k+1],$city[$k]];
                if($alt!==$city)$variants[]=$alt;
            }
            foreach($variants as $alt){
                $candidate=$prefix.$alt.'-'.$state.'/';
                if(!isset($pages[$candidate])||($pages[$candidate][3][0]??'')!=='indexed'||(($idx[0]??'')==='indexed'&&!str_contains($city,'-'.$state.'-')))continue;
                $job['bucket']='Manual intervention';$job['score']=780;
                $job['step']='Check a possible city spelling error';
                $job['why']='A similar address for the same service is indexed. Compare '.$path.' with '.$candidate.'.';
                $job['action']='Verify the city on the original Jobsite GEO entries and the service taxonomy. Confirm both addresses before changing any slug or redirect.';
                $job['confidence']='Similar spelling is a clue, not proof of a duplicate.';
                $job['measure']='Confirm the correct archive contains the intended jobs and receives the relevant internal links.';
                return;
            }
        }
        if($job['draft']){
            $job['action']='Review the draft for '.$job['from'].'. '.$job['action'];
            foreach($v[3]??[] as [$from,$code]){
                if($from!==$job['from'])continue;
                $checks[]='Link from the proposed source '.($code===null?'unconfirmed':['in navigation','in a list or other block','in a paragraph'][intdiv($code,8)]).'.';
                $job['checks']=$checks;
                if($code!==null && $code>=16){
                    $job['bucket']='Monitor';$job['draft']='';$job['step']='Existing paragraph link found';
                    $job['action']='Keep the current link. Do not add a second paragraph link.';$job['score']=0;
                    $job['confidence']='The saved source contains a paragraph link to this destination.';
                    $job['why']='The proposed connection already exists in the scanned text.';
                    $job['measure']='Compare search clicks to both pages on the next report.';
                }
            }
        }
        if($job['step']==='Investigate lost clicks'){
            [$now,$old]=$row[1];
            $job['checks'][]=sprintf('Clicks %d to %d. Impressions %d to %d. Click rate %.2f%% to %.2f%%. Average position %.1f to %.1f.',$old[1],$now[1],$old[2],$now[2],100*$old[1]/$old[2],100*$now[1]/$now[2],$old[0],$now[0]);
            $job['action']=($now[2]<$old[2]?'The page appeared less often. Compare impressions for the same searches and check seasonal demand.':'The page appeared at least as often but earned fewer clicks. Compare the titles and results for searches that lost clicks.').' Verify which searches changed before editing.';
        }
    }

    private static function job($base,$bucket,$step,$why,$action,$measure,$score,$confidence){
        return array_merge($base,compact('bucket','step','why','action','measure','score','confidence'));
    }
}

