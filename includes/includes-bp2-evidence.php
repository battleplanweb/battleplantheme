<?php
defined('ABSPATH') || exit;

// Agency-only decisions based on one validated, paired, same-period page snapshot.
if(is_file(__DIR__.'/includes-bp2-opportunities.php'))require_once __DIR__.'/includes-bp2-opportunities.php';
final class BP2_Evidence {
    private static function norm($s){
        return trim(preg_replace('/[^a-z0-9]+/',' ',strtolower($s)));
    }
    static function load($domain,$key,$end){
        if(!class_exists('BP2_Pages',false)||!BP2_Pages::enabled()||!class_exists('BP2_Verify',false)
            ||!class_exists('BP2_Diagnosis',false)||!is_string($key)||$key==='')return [];
        $r=get_option('bp2_pages_hub_'.hash('sha256',$domain.'|'.$key),null);
        if(!BP2_Pages::valid($r)||gmdate('Y-m-d',$r['end']*86400)!==$end)return [];
        return array_column($r['pages'],null,0);
    }
    static function issue($row,$why){
        $v=$row[6]??null;
        if($why==='meta' && rtrim($row[0],'/')==='/testimonials')
            return 'The theme normally allows this archive. Check the current robots meta on the archive and compare the last crawl date. Keep individual reviews excluded. Change the archive only if the block is unintended.';
        if(!$v || !in_array($why,['unknown_url','discovered'],true))return '';
        $map=['Sitemap coverage incomplete. Verify the exact URL before changing the sitemap.',
            'Exact URL already listed. Keep the sitemap entry.',
            'Exact URL absent from the checked sitemap. Check the canonical path and archive inclusion.'][$v[0]];
        $links=$v[1]?'Keep existing links. Check crawl access and the last crawl date.':
            ($row[4]?'Other inbound links were detected. Review placement before adding one.':
            'No inbound links observed in the scan. Check the rendered service hub before adding a contextual link.');
        return $map.' '.$links;
    }
    static function facts($row){
        if(!isset($row[6]))return 'Archive verification unavailable.';
        [$map,$n,$examples]=$row[6];
        $text=['Sitemap incomplete','Exact URL listed in sitemap','Absent from checked sitemap'][$map].'. Classified inbound sources: '.$n.'.';
        foreach($examples as [$path,$code])$text.=' '.$path.' ('.self::anchor($code).').';
        if(class_exists('BP2_Opportunities',false))$text.=' '.BP2_Opportunities::peer($row);
        return trim($text);
    }
    static function anchor($code){
        if($code===null)return 'no classified link observed';
        $terms=[];
        foreach(['equipment','service','city'] as $i=>$word)if($code&(1<<$i))$terms[]=$word;
        return ['navigation or page frame','list or other block','paragraph'][intdiv($code,8)].' / '.($terms?implode(', ',$terms):'no matching words');
    }
    private static function decision(&$p,$step,$client,$work,$draft=''){
        $p['editable']=false;
        $p['decision']=compact('step','client','work','draft');
    }
    static function apply(&$p,$rows){
        if(!$rows)return;
        $city=$p['city'];$service=$p['service'];$topic=$service.' in '.$city;
        $src=$p['shown'];$dest=$p['target'];
        $p['facts']=[];
        $matches=[];$related=[];
        foreach($rows as $path=>$row){
            $bits=BP2_Verify::parts($path);
            if(!$bits || self::norm($bits[2])!==self::norm($city))continue;
            if(self::norm($bits[0].' '.$bits[1])===self::norm($service))$matches[]=$path;
            elseif(str_ends_with($service,' '.$bits[1]))$related[]=$path;
        }
        if(!$dest){
            $p['facts'][]='Compared '.count($rows).' eligible URLs. Exact service and city archive names: '.count($matches).'.';
            if($matches){
                $p['facts'][]='Possible matches: '.implode(', ',array_slice($matches,0,3));
                self::decision($p,'Review existing archives','We found a possible '.$topic.' page. We will review its content before proposing another page.','Compare the listed archive headings and service scope with the query. Confirm the intended URL before editing.');
            }else{
                if($related)$p['facts'][]='Related service archives: '.implode(', ',array_slice($related,0,3));
                self::decision($p,'Check service coverage','We found no clear match for '.$topic.' among the page names. We will check for a page that already covers this work before proposing a new one.',
                    'Review the shown page and any related archives for alternate service names. Confirm local service coverage and a real job example. A missing archive name alone does not justify a new page.');
            }
            return;
        }
        if(!isset($rows[$dest],$rows[$src])){
            self::decision($p,'Reconcile inventory','The saved reports disagree on which pages are available. We will confirm the current page before editing.','Check the exact paths and report dates. A missing row does not prove deletion.');
            return;
        }
        $row=$rows[$dest];$idx=$row[3];$v=$row[6]??null;
        $p['facts'][]=self::facts($row);
        $p['facts'][]='Page inspection: '.($idx[0]??'unknown').'. Google canonical: '.($idx[1]??'unknown').'.';
        $why=BP2_Diagnosis::issue($idx);
        $code=null;$sim=null;$pair=false;
        foreach($v[3]??[] as [$from,$c,$overlap])if($from===$src){
            $pair=true;$code=$c;$sim=$overlap;
            $p['facts'][]='Shown page link: '.self::anchor($code).'. '.($sim===null?'Overlap unavailable.':'Estimated paragraph overlap: '.$sim.'%.');
            break;
        }
        if($idx && (($p['v']!=='unknown' && $p['v']!==$idx[0]) ||
            ($p['google']!=='unknown' && $idx[1]!=='unknown' && $p['google']!==$idx[1]) ||
            ($p['declared']!=='unknown' && $idx[2]!=='unknown' && $p['declared']!==$idx[2]) ||
            ($why && $p['reason'] && $why!==$p['reason']))){
            self::decision($p,'Reconcile inspections','The two inspection records differ. We will confirm which address Google currently uses before changing the page.','Compare collection dates and inspect the exact candidate URL. Hold edits until the records agree.');
            return;
        }
        if($why){
            $action=self::issue($row,$why);
            if(!$action)$action=BP2_Diagnosis::ACTIONS[$why][1];
            $client=match($why){
                'unknown_url'=>'Google did not recognize this address. ',
                'discovered'=>'Google found the page but has not added it to search results. ',
                'crawled'=>'Google visited this page but has not added it to search results. ',
                'meta','header'=>'A site setting tells Google to leave this page out of search results. ',
                default=>'Google reported an issue with the page. '
            };
            $client.=match(true){
                !in_array($why,['unknown_url','discovered'],true)=>'We will check whether this was intentional before changing how Google accesses the page.',
                !$v||!$v[0]=>'We will verify the sitemap and the route to the service page before editing.',
                $v[0]===2=>'We will check why the address is missing from the sitemap and verify the preferred address.',
                $v[1]>0=>'The site already lists and links to the page. We will check whether Google can reach it.',
                default=>'The page is in the sitemap. We will check whether visitors can reach it from the main services page.'
            };
            self::decision($p,'Review indexing',$client,$action.' Reinspect the exact URL after the next crawl.');
            return;
        }
        if(!$pair||$src===$dest||!$v)return;
        if($p['link']==='found' && $code===null){
            self::decision($p,'Review link placement','An earlier scan found a link. We will check its placement before considering another one.','The detail scan did not classify the existing link. Check the rendered source and avoid duplicating it.');
            return;
        }
        if(($idx[0]??'')!=='indexed'||$idx[1]!=='matches'||$idx[2]==='different'||$p['v']!=='indexed'||$p['google']!=='matches'||$p['declared']==='different'){
            self::decision($p,'Verify preferred address','We will confirm the preferred service page before recommending changes.','Resolve incomplete indexing or canonical evidence for the candidate first.');
            return;
        }
        if(!in_array($dest,$matches,true)){
            self::decision($p,'Check archive match','We will confirm the service and city covered by the proposed page before making changes.','The archive name does not match the requested service and city exactly. Check for a legitimate alternate name.');
            return;
        }
        if(in_array($p['gate'],['monitor','overlap'],true))return;
        $from=BP2_Verify::parts($src);
        if($sim>=65){
            self::decision($p,'Compare local examples','The pages share substantial wording. We will compare their service details and look for a verified local job that makes the difference clear.','Compare the opening paragraphs. Replace repeated wording only where a verified local job illustrates the requested service.');
        }elseif($code===23){
            self::decision($p,'Keep the existing link','A paragraph already links to the right service and names the city. We will track which page earns clicks before changing the wording.','Keep the descriptive paragraph link. Compare the exact query across both addresses.');
        }elseif($code!==null && $from && $from[1]!=='repair' && self::norm($from[2])===self::norm($city) &&
            self::norm($from[0].' repair')===self::norm($service) && $p['m'][0]===0 && $p['m'][1]>=30){
            $place=$code>=16?'Revise the existing paragraph link in place.':'Keep the existing link. Test a sentence after the opening paragraph if no equivalent paragraph link exists.';
            $draft=self::draft($from[0],$city,$from[1]);
            self::decision($p,'Test a repair link',$code>=16?'We will test clearer wording in the existing paragraph so homeowners can find '.$topic.'.':'We will keep the existing link and test a second one near the top of the '.$from[1].' page. This gives homeowners a direct route to '.$topic.'.',
                $place.' Link “'.$topic.'” to the candidate URL. Compare clicks for both URLs and total query clicks over 28 complete days.',$draft);
        }elseif($code!==null){
            self::decision($p,'Compare search traffic','The reported page already links to the service page. We will compare search clicks before changing that link.','A link from the shown page to the candidate exists. Compare the exact query and related searches. Avoid duplicate links.');
        }else{
            self::decision($p,'Verify link placement','We will check how visitors reach the service page before suggesting a new link.','The scan could not classify a link from the shown page. Inspect the rendered page before editing.');
        }
    }
    static function draft($unit,$city,$from){
        $topic=$unit.' repair in '.$city;
        if($from==='installation')return 'Before replacing your system, explore your options for '.$topic.'.';
        return 'If your system has stopped working, see our options for '.$topic.'.';
    }
    static function priority($p){
        $m=$p['m'];
        $demand=$p['sample'][1]??$m[1];
        $score=min(60,(int)round(10*log(1+$demand)))+(($p['sample'][0]??$m[0])===0 && $demand>=30?15:0)
            +($m[2]<=20?10:0)+(str_ends_with($p['service'],' maintenance')?0:5);
        if($p['gate']==='monitor')$score-=50;
        if(in_array($p['gate'],['index','canonical'],true))$score+=8;
        if(!empty($p['decision']['draft']))$score+=10;
        if(isset($p['before'][1]) && $p['before'][1]>=30 && $p['before'][0]-$m[0]>=3)$score+=8;
        return $score;
    }
}

