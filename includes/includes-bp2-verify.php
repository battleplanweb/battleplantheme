<?php
defined('ABSPATH') || exit;
final class BP2_Verify {
    // One same-origin WordPress sitemap per audit tick. Never follow redirects or arbitrary XML URLs.
    static function tick(&$j){
        $root=rtrim(home_url(),'/');
        $j['maps']??=['queue'=>[$root.'/wp-sitemap.xml'],'hit'=>[],'partial'=>false];
        $m=&$j['maps'];
        if(!$m['queue'])return;
        $url=array_shift($m['queue']);
        try{
            if(!self::allowed($root,$url))throw new Exception();
            $res=wp_safe_remote_get($url,['timeout'=>2,'redirection'=>0,'cookies'=>[],'limit_response_size'=>600000]);
            if(is_wp_error($res)||wp_remote_retrieve_response_code($res)!==200)throw new Exception();
            self::parse($m,$root,$url,wp_remote_retrieve_body($res),$j['paths']);
        }catch(Throwable $e){$m['partial']=true;}
    }
    private static function allowed($root,$url){
        return preg_match('~^'.preg_quote($root,'~').'/wp-sitemap(?:-[a-zA-Z0-9_-]+)?\.xml$~D',$url);
    }
    static function parse(&$m,$root,$url,$xml,$paths){
        $doc=new DOMDocument();
        if(!$xml||strlen($xml)>=600000||str_contains($xml,"\0")||stripos($xml,'<!DOCTYPE')!==false||
            !$doc->loadXML($xml,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))throw new Exception();
        $type=$doc->documentElement->localName;
        $index=$type==='sitemapindex';
        if(($index && $url!==$root.'/wp-sitemap.xml')||(!$index && $type!=='urlset'))throw new Exception();
        $count=0;
        $xpath=new DOMXPath($doc);
        foreach($doc->documentElement->childNodes as $entry){
            if(!($entry instanceof DOMElement))continue;
            if($entry->localName!==($index?'sitemap':'url'))throw new Exception();
            $loc=$xpath->query('./*[local-name()="loc"]',$entry);
            if($loc->length!==1)throw new Exception();
            $v=trim($loc->item(0)->textContent);
            ++$count;
            if($index){
                if(!self::allowed($root,$v)||$v===$url||count($m['queue'])>=24){$m['partial']=true;continue;}
                if(!in_array($v,$m['queue'],true))$m['queue'][]=$v;
            }else{
                if(!str_starts_with($v,$root.'/')){$m['partial']=true;continue;}
                $p=BP2_Pages::path($v);
                if($p && isset($paths[$p]))$m['hit'][$p]=true;
            }
        }
        if(!$count)throw new Exception();
    }
    private static function norm($s){
        return trim(preg_replace('/[^a-z0-9]+/',' ',strtolower($s)));
    }
    // Controlled archive slug only. No raw link text, page copy or fingerprints go to Fleet.
    static function parts($p){
        if(!preg_match('~^/service/(air-conditioner|hvac|furnace|heating|heat-pump|mini-split)-(repair|maintenance|installation)-([a-z]+(?:-[a-z]+)*)-([a-z]{2})/?$~D',$p,$a))return null;
        return [strtr($a[1],['air-conditioner'=>'AC','hvac'=>'HVAC','-'=>' ']),$a[2],ucwords(str_replace('-',' ',$a[3]))];
    }
    static function archive($p){
        return is_string($p) && preg_match('~^/service/[a-z0-9_-]+/?$~Di',$p);
    }
    static function signals($x,$path){
        $edges=[];
        foreach($x->query('//a[@href]') as $a){
            $h=trim($a->getAttribute('href'));
            if(str_contains($h,'?'))continue;
            $h=explode('#',$h)[0];
            $p=str_starts_with($h,'/')?$h:BP2_Pages::path($h);
            if(!$p||$p===$path||!self::archive($p))continue;
            $bits=self::parts($p)??[];
            $zone=1;
            for($n=$a->parentNode;$n instanceof DOMElement;$n=$n->parentNode){
                if(in_array($n->nodeName,['header','footer','aside','nav'],true)){$zone=0;break;}
                if($n->nodeName==='p')$zone=2;
            }
            $s=' '.self::norm(substr($a->textContent,0,280)).' ';
            $s=str_replace([' air conditioning ',' air conditioner ',' a c '],' ac ',$s);
            $mask=0;
            foreach($bits as $i=>$part)if(str_contains($s,' '.self::norm($part).' '))$mask|=1<<$i;
            $edges[$p]=max($edges[$p]??0,8*$zone+$mask);
            if(count($edges)>=300)break;
        }
        $words=[];
        foreach($x->query('//main//p|//article//p') as $n){
            if($x->evaluate('boolean(ancestor::header|ancestor::footer|ancestor::aside|ancestor::nav)',$n))continue;
            $s=self::norm(substr($n->textContent,0,3000));
            if($s!=='')$words=array_merge($words,explode(' ',$s));
            if(count($words)>=500)break;
        }
        $set=[];
        for($i=0;$i<min(496,count($words)-4);$i++)$set[substr(sha1(implode(' ',array_slice($words,$i,5))),0,16)]=1;
        ksort($set);
        return [$edges,array_slice(array_keys($set),0,64)];
    }
    static function similarity($a,$b){
        if(min(count($a),count($b))<25)return null;
        $x=array_fill_keys($a,1);$y=array_fill_keys($b,1);
        $u=$x+$y;ksort($u);$u=array_slice($u,0,64,true);
        return (int)round(100*count(array_intersect_key($u,$x,$y))/count($u));
    }
    static function attach(&$out,$j,$cache,$r){
        $m=$j['maps']??null;
        if(!$m||$j['phase']!=='done'||!empty($j['errors']))return;
        $links=[];$sets=[];$pairs=[];
        foreach($cache as $p=>$a){
            if($a['at']<$j['window']||!isset($a['scan']['verify']))continue;
            [$edges,$sets[$p]]=$a['scan']['verify'];
            foreach($edges as $to=>$code)if(isset($j['paths'][$to]))$links[$to][$p]=$code;
        }
        if(($r['end']??'')===gmdate('Y-m-d',$j['end']*86400)){
            foreach($r['checks']??[] as $i=>$check){
                $target=$r['intent'][$i][1]??'';
                $from=$r['items'][$i][1]??'';
                $q=$r['items'][$i][0]??'';
                $parts=self::parts($target);
                if(!$parts || !class_exists('BP2_Intent',false) || BP2_Intent::service($q)!==$parts[1] ||
                   !BP2_Intent::kind($q) || BP2_Intent::kind($q)!==BP2_Intent::kind($target) ||
                   !str_contains(' '.self::norm($q).' ',' '.self::norm($parts[2]).' '))continue;
                if($target!==$from && isset($j['paths'][$from],$j['paths'][$target]))$pairs[$target][$from]=true;
            }
        }
        $siblings=[];
        foreach($sets as $path=>$set){
            $bits=self::parts($path);
            if($bits && count($set)>=25)$siblings[$bits[0].'|'.$bits[1]][]=$path;
        }
        $base=$out;
        foreach($out['pages'] as &$row){
            $p=$row[0];
            if(!self::archive($p))continue;
            $sources=$links[$p]??[];
            arsort($sources);
            $examples=array_slice($sources,0,3,true);
            $compare=[];
            foreach($pairs[$p]??[] as $from=>$_){
                $compare[]=[$from,$sources[$from]??null,self::similarity($sets[$from]??[],$sets[$p]??[])];
            }
            $sample=[];
            foreach($examples as $from=>$code)$sample[]=[$from,$code];
            $row[]=[isset($m['hit'][$p])?1:($m['partial']||$m['queue']?0:2),count($sources),$sample,$compare];
            // Compare existing sketches only. No additional fetches or shared raw text.
            $bits=self::parts($p);
            if(!$bits || count($sets[$p]??[])<25)continue;
            $best=null;$n=0;
            foreach($siblings[$bits[0].'|'.$bits[1]]??[] as $other){
                if($p===$other || self::parts($other)[2]===$bits[2])continue;
                $pct=self::similarity($sets[$p],$sets[$other]);
                if($pct===null)continue;
                if(!$best||$pct>$best[1])$best=[$other,$pct];
                if(++$n>=8)break;
            }
            if($best)$row[6][4]=[$best[0],$best[1],$n];
        }
        unset($row);
        if(strlen(json_encode($out))>750000){
            foreach($out['pages'] as &$row)unset($row[6][4]);
            unset($row);
            if(strlen(json_encode($out))>750000)$out=$base;
        }
    }
    static function valid($v,$p,$paths){
        if(!self::archive($p)||!is_array($v)||!in_array(array_keys($v),[[0,1,2,3],[0,1,2,3,4]],true)||!in_array($v[0],[0,1,2],true)
           ||!is_int($v[1])||$v[1]<0||$v[1]>=count($paths))return false;
        if(count($v)===5){
            $x=$v[4];
            if(!is_array($x)||array_keys($x)!==[0,1,2]||!is_string($x[0])||!isset($paths[$x[0]])||
               !is_int($x[1])||$x[1]<0||$x[1]>100||!is_int($x[2])||$x[2]<1||$x[2]>8)return false;
            $a=self::parts($p);$b=self::parts($x[0]);
            if(!$a||!$b||$a[0]!==$b[0]||$a[1]!==$b[1]||$a[2]===$b[2])return false;
        }
        if($v[3] && !self::parts($p))return false;
        foreach([2,3] as $k){
            $rows=$v[$k];
            if(!is_array($rows)||array_values($rows)!==$rows||count($rows)>8||($k===2 && count($rows)!==min(3,$v[1])))return false;
            $seen=[];
            foreach($rows as $a){
                if(!is_array($a)||array_keys($a)!==range(0,$k-1)||!is_string($a[0])||!isset($paths[$a[0]])||
                   $a[0]===$p||isset($seen[$a[0]])||BP2_Pages::geoSource($a[0]))return false;
                $seen[$a[0]]=true;
                if(($k===2||$a[1]!==null)&&(!is_int($a[1])||$a[1]<0||$a[1]>23))return false;
                if($k===3&&$a[2]!==null&&(!is_int($a[2])||$a[2]<0||$a[2]>100))return false;
            }
        }
        return true;
    }
    private static function anchor($code){
        if($code===null)return 'no classified link observed';
        $terms=[];
        foreach(['equipment','service','city'] as $i=>$name)if($code&(1<<$i))$terms[]=$name;
        return ['navigation or page frame','list or other block','paragraph'][intdiv($code,8)].' / '.($terms?implode(', ',$terms):'no matching words');
    }
    static function advice($row){
        [$p,,, $idx,,,$v]=$row;
        if(class_exists('BP2_Opportunities',false) && class_exists('BP2_Evidence',false)){
            $reason=BP2_Diagnosis::issue($idx);
            $action=$reason?(BP2_Evidence::issue($row,$reason)?:BP2_Diagnosis::ACTIONS[$reason][1]):'';
            return trim(BP2_Evidence::facts($row).' '.$action);
        }
        $msg=['Sitemap check incomplete.','Exact URL listed in the WordPress sitemap.','Exact URL absent from the checked WordPress sitemap. Check archive inclusion and URL variants.'][$v[0]];
        $msg.=' Classified inbound sources: '.$v[1].'.';
        foreach($v[2] as [$src,$code])$msg.=' '.$src.' ('.self::anchor($code).').';
        if(!$v[1])$msg.=$row[4]?' Other links detected. Check their placement before editing.':' Check rendered links on the city and service pages before adding one.';
        if(($idx[0]??'')==='excluded' && $v[0]===1 && $v[1])$msg.=' Keep the sitemap entry and existing links. Check the last crawl before changing content.';
        return $msg;
    }
    static function panel($r){
        $html='';$list='';$count=0;
        foreach($r['pages'] as $row){
            if(!isset($row[6]))continue;
            [$p,,, $idx,,,$v]=$row;
            ++$count;
            $list.='<li>'.esc_html($p.' - '.self::advice($row)).'</li>';
            foreach($v[3] as [$src,$code,$sim]){
                [$unit,$service,$city]=self::parts($p);
                $link=self::anchor($code);
                $msg='';
                $overlap=$sim===null?'Insufficient text for comparison. ':"Estimated paragraph overlap: $sim%. ";
                if(($idx[0]??'')!=='indexed'||($idx[1]??'')!=='matches'||($idx[2]??'')==='different'){
                    $msg.='Resolve indexing and canonical questions before editing.';
                }elseif($sim>=65){
                    $msg.='Compare the introductions. Replace repeated wording with a verified local example specific to '.$service.' in '.$city.'.';
                }elseif($code===null){
                    $msg.='Confirm the rendered link and search intent before editing.';
                }elseif($code===23){
                    $msg.='A descriptive paragraph link exists. Keep it and compare clicks for both URLs.';
                }elseif($service==='repair' && ($from=self::parts($src)) && $from[0]===$unit && $from[2]===$city && $from[1]!=='repair'){
                    $msg.='Repair search matched a different service page. Draft for the opening section: "'.(class_exists('BP2_Evidence',false)?BP2_Evidence::draft($unit,$city,$from[1]):$unit.' repair in '.$city).'" Link the service and city to the repair page. '.($code>=16?'Revise the existing paragraph link.':'Keep the existing list or navigation link.').' Compare repair clicks to both URLs over 28 complete days.';
                }else $msg.='Compare the search with both headings before changing the link.';
                if(class_exists('BP2_Opportunities',false) && defined('BP2_PLANS') && BP2_PLANS)
                    $msg='If Priority opportunities lists this search, review the recommended action there. Otherwise, check that the page and search reports have the same end date and review both pages before editing.';
                $html.='<article class="sp-card sp-card--inset">'
                    .'<strong>'.esc_html($unit.' '.$service.' in '.$city).'</strong>'
                    .'<p>From '.esc_html($src).'<br>To '.esc_html($p).'</p>'
                    .'<p>Link evidence · '.esc_html($link).'<br>'.esc_html($overlap).'</p>'
                    .'<p><strong>Next step</strong> '.esc_html($msg).'</p></article>';
            }
        }
        return $count?'<section class="sp-card sp-section"><h3>Service page verification</h3><p>Agency review only. Based on scanned HTML and archive names. Overlap estimates shared five-word phrases in the first 500 paragraph words. Confirm the intended service before edits.</p>'.$html.'<details><summary>Archive checks ('.$count.'). Up to three example sources each</summary><ul>'.$list.'</ul></details></section>':'';
    }
}
