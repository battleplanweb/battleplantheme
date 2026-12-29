<?php
defined('ABSPATH') || exit;
final class BP2_Intent {
    private static function norm($v) {
        return trim(preg_replace('/[^a-z0-9]+/',' ',strtolower((string)$v)));
    }
    private static function has($s,$part) {
        return $part!=='' && str_contains(' '.self::norm($s).' ',' '.$part.' ');
    }
    public static function brand($q,$host) {
        $q=str_replace(' ','',self::norm($q));
        $stem=str_replace(' ','',self::norm(explode('.',preg_replace('/^www\./','',strtolower($host)))[0]));
        return strlen($stem)>=5 && str_contains($q,$stem);
    }
    public static function service($s) {
        $s=self::norm($s);
        foreach (['repair'=>'repair|repairs|fix|broken|not cooling|not heating|emergency','installation'=>'installation|install|replacement|replace','maintenance'=>'maintenance|tune up|tuneup|inspection'] as $name=>$re)
            if (preg_match('/\b('.$re.')\b/',$s)) return $name;
        return '';
    }
    public static function kind($s) {
        $s=self::norm($s);
        foreach (['heat pump'=>'heat pump','heating'=>'heating|furnace|heater','cooling'=>'ac|a c|air conditioning|air conditioner','hvac'=>'hvac'] as $kind=>$re)
            if (preg_match('/\b('.$re.')\b/',$s)) return $kind;
        return '';
    }
    private static function path($url) {
        if (!is_string($url) || !str_starts_with($url,'https://') || strpbrk($url,'?#')!==false
            || parse_url($url,PHP_URL_USER)!==null || (parse_url($url,PHP_URL_PORT)??443)!==443
            || strtolower((string)parse_url($url,PHP_URL_HOST))!==strtolower((string)parse_url(home_url(),PHP_URL_HOST))) return '';
        $path=parse_url($url,PHP_URL_PATH)?:'/';
        return self::safe($path)?$path:'';
    }
    private static function safe($path) {
        return is_string($path) && preg_match('~^/(?!/)[a-zA-Z0-9_/-]{0,219}$~D',$path)
            && !preg_match('~^/(?:wp-|site-pulse|author/|account/)|[0-9]{7}~i',$path);
    }
    private static function inventory() {
        $pages=[];
        $args=['post_type'=>['page','post','landing'],'post_status'=>'publish','has_password'=>false,'posts_per_page'=>1000,'no_found_rows'=>true,'orderby'=>'ID','order'=>'ASC'];
        if (defined('BP_SEO_NOINDEX')) $args['meta_query']=['relation'=>'OR',['key'=>BP_SEO_NOINDEX,'compare'=>'NOT EXISTS'],['key'=>BP_SEO_NOINDEX,'value'=>'1','compare'=>'!=']];
        foreach (get_posts($args) as $p) {
            if(in_array($p->post_type??'',['universal','products','elements','jobsite_geo','testimonials'],true))continue;
            if((string)get_post_meta($p->ID,defined('BP_SEO_NOINDEX')?BP_SEO_NOINDEX:'_bp_seo_robots_noindex',true)==='1')continue;
            $path=self::path(get_permalink($p));
            if ($path && !$p->post_password && is_post_publicly_viewable($p)) $pages[$path]=['post',$p->ID,$p->post_title];
        }
        if (taxonomy_exists('jobsite_geo-services')) {
            $terms=get_terms(['taxonomy'=>'jobsite_geo-services','hide_empty'=>true,'number'=>1000]);
            if (is_array($terms)) foreach ($terms as $t) {
                $path=self::path(get_term_link($t));
                if ($path) $pages[$path]=['term',$t->term_id,$t->name];
            }
        }
        if(method_exists('BP2_Pages','researchPaths') && ($allowed=BP2_Pages::researchPaths())!==null)$pages=array_intersect_key($pages,$allowed);
        return $pages;
    }
    private static function city($q,$areas) {
        $best='';
        foreach ($areas as $area) {
            $c=is_array($area)?($area[0]??$area['city']??''):$area;
            if (!is_string($c) || !preg_match("/^[a-zA-Z .'-]{2,48}$/D",$c)) continue;
            $c=self::norm($c);
            if (strlen($c)>strlen($best) && self::has($q,$c)) $best=$c;
        }
        return $best;
    }
    private static function candidate($q,$city,$pages,$strict=false) {
        $intent=self::service($q); $kind=self::kind($q);
        if (!$city || !$intent || !$kind) return '';
        $best='';$score=0;
        foreach ($pages as $path=>[$type,$id,$title]) {
            $info=$path.' '.$title;
            if (!self::has($info,$city) || self::service($info)!==$intent || self::kind($info)!==$kind) continue;
            $rank=($type==='term'?4:0)+(self::has($path,$city)?2:0)+(self::service($title)===$intent?1:0);
            if ($strict && $rank===$score) $best='';
            if ($rank>$score) {$score=$rank;$best=$path;}
        }
        return $best;
    }
    private static function inspection($page,$path) {
        [$kind,$id]=$page;
        $get=$kind==='term'?'get_term_meta':'get_post_meta';
        $result=$get($id,'_bp2_index_result',true);
        if (!is_array($result) || !is_int($result[0]??null) || $result[0]<time()-14*86400 || $result[0]>time()
            || self::path($result[1]??null)!==$path || !in_array($result[2]??null,['previous pass','review'],true)) return 'unknown';
        return $result[2];
    }
    // Only canonical paths from this site's public inventory. No GSC-supplied URLs or redirects.
    private static function scan($path,$q,$city,$candidate,&$cache,$deadline) {
        if (!isset($cache[$path])) {
            $remaining=(int)floor($deadline-microtime(true));
            if (count($cache)>=4 || $remaining<1 || !class_exists('DOMDocument')) return null;
            $cache[$path]=false;
            $url=rtrim(home_url(),'/');
            $base=rtrim((string)parse_url($url,PHP_URL_PATH),'/');
            if (!str_starts_with($path,$base.'/')) return null;
            $r=wp_safe_remote_get($url.substr($path,strlen($base)),['timeout'=>min(2,$remaining),'redirection'=>0,'limit_response_size'=>600000,'cookies'=>[]]);
            if (is_wp_error($r) || wp_remote_retrieve_response_code($r)!==200) return null;
            $html=wp_remote_retrieve_body($r);
            if (strlen($html)>=600000 || !stripos($html,'</body>')) return null;
            $doc=new DOMDocument();
            if (!$doc->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) return null;
            $x=new DOMXPath($doc);
            $links=[];
            foreach ($x->query('//a[@href]') as $a) {
                $href=$a->getAttribute('href');
                $href=preg_split('/[?#]/',$href,2)[0];
                $link=self::safe($href)?$href:self::path($href);
                if ($link) $links[]=rtrim($link,'/');
            }
            $text=[];
            foreach ($x->query('//main//p|//article//p') as $n) $text[]=$n->textContent;
            $cache[$path]=[$x->evaluate('string(//title[1])'),$x->evaluate('string(//h1[1])'),
                $x->evaluate('string(//meta[@name="description"]/@content)'),implode(' ',$text),$links];
        }
        if (!$cache[$path]) return null;
        [$title,$h1,$desc,$text,$links]=$cache[$path];
        $intent=self::service($q);
        $flags=0;
        foreach ([$title,$h1,$desc,$text] as $i=>$field) {
            if (self::service($field)===$intent && $intent) $flags|=1<<$i;
            if ($city && self::has($field,$city)) $flags|=16<<$i;
        }
        if ($candidate && in_array(rtrim($candidate,'/'),$links,true)) $flags|=256;
        return [$flags,self::service($h1)];
    }
    public static function collect($items,$now,$strict=false) {
        $deadline=min(microtime(true)+5,($_SERVER['REQUEST_TIME_FLOAT']??microtime(true))+35);
        if ($deadline<=microtime(true)) return [];
        $pages=self::inventory(); $cache=[]; $out=[];
        $ci=customer_info();$areas=(array)($ci['service-areas']??[]);$areas[]=$ci['city']??'';
        foreach ($items as [$q,$path]) {
            $city=self::city($q,$areas);
            $alt=self::candidate($q,$city,$pages,$strict);
            $dest=$alt?:$path;
            $scan=isset($pages[$path])?self::scan($path,$q,$city,$alt,$cache,$deadline):null;
            $other=$dest===$path?$scan:self::scan($dest,$q,$city,$alt,$cache,$deadline);
            $idx=isset($pages[$dest])?self::inspection($pages[$dest],$dest):'unknown';
            $rivals=get_transient('bp2_rivals_'.hash('sha256',home_url().'|'.self::norm($q)));
            $out[]=[$city,$alt,$idx,$scan,$other,$now[$q."\n".$alt][2]??null,$rivals?:[]];
        }
        return $out;
    }
    public static function rivals($query,$result) {
        if (empty($result['items']) || empty($result['keyword']) || self::norm($query)!==self::norm($result['keyword'])) return;
        $host=preg_replace('/^www\./','',strtolower(parse_url(home_url(),PHP_URL_HOST)));
        $domains=[];$mine=PHP_INT_MAX;
        foreach ($result['items'] as $i) {
            if (($i['type']??'')!=='organic' || !is_int($i['rank_group']??null) || !is_string($i['url']??null)) continue;
            $d=preg_replace('/^www\./','',strtolower((string)parse_url($i['url']??'',PHP_URL_HOST)));
            $rank=(int)$i['rank_group'];
            if ($rank<1 || !self::domain($d) || str_contains($d,'google.')) continue;
            if ($d===$host || str_ends_with($d,'.'.$host)) $mine=min($mine,$rank);
            else $domains[$d]=min($rank,$domains[$d]??PHP_INT_MAX);
        }
        asort($domains);$out=[];
        if ($mine!==PHP_INT_MAX) foreach ($domains as $d=>$rank) if ($rank<$mine && count($out)<2) $out[]=$d;
        set_transient('bp2_rivals_'.hash('sha256',home_url().'|'.self::norm($query)),$out,7*86400);
    }
    private static function domain($d) {
        return is_string($d) && strlen($d)<=100 && str_contains($d,'.') && !filter_var($d,FILTER_VALIDATE_IP) && filter_var($d,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME);
    }
    public static function valid($e) {
        if (!is_array($e) || array_keys($e)!==range(0,6)) return false;
        [$city,$alt,$idx,$scan,$target,$metric,$rivals]=$e;
        if (!is_string($city) || !preg_match('/^[a-z ]{0,48}$/D',$city) || ($alt!==''&&!self::safe($alt))
            || !in_array($idx,['unknown','previous pass','review'],true) || !is_array($rivals) || array_values($rivals)!==$rivals || count($rivals)>2) return false;
        if ($alt==='' && ($metric!==null || $scan!==$target)) return false;
        foreach ($rivals as $d) if (!self::domain($d)) return false;
        foreach ([$scan,$target] as $s) if ($s!==null && (!is_array($s) || array_keys($s)!==[0,1] || !is_int($s[0]) || $s[0]<0 || $s[0]>511
            || !in_array($s[1],['','repair','installation','maintenance'],true))) return false;
        return true;
    }


    public static function analyze($item,$host,$e=null) {
        [$q,$path,$m,$old,$other]=$item;
        [$city,$alt,$idx,$scan,$target,$compare,$rivals]=$e??['','','unknown',null,null,null,[]];
        $want=self::service($q);$actual=($scan[1]??'')?:self::service($path);
        $info=preg_match('/^(how|what|why|when|can i|diy|guide)\b/',self::norm($q));
        $urgent=preg_match('/\b(emergency|urgent|24 7|same day)\b/',self::norm($q));
        $type=self::brand($q,$host)?'Brand':($info?'Informational':($urgent?'Emergency':ucfirst($want?:'Unclear')));
        $label=$type.($city?' · '.ucwords($city):'');
        $score=0;$title='Insufficient evidence';$steps=[];
        $goal='Track clicks, impressions and average position for this exact query and URL.';
        $detail=[];
        if ($type==='Brand') {
            $title='Brand monitoring';
            $detail[]='Review demand for the company name separately from service discovery.';
        } elseif ($info || !$want) {
            $detail[]='Check the searcher’s goal before proposing a service page edit.';
        } elseif (($actual && $actual!==$want) || ($city && $alt && $alt!==$path && !self::has($path,$city))) {
            $title=$actual && $actual!==$want ? ucfirst($want).' search, '.$actual.' page'.($scan && $scan[1]?'':' URL') : 'Verify local page relevance';
            $score=90;
            if ($old && $m[2]<$old[2] && $m[1]>$old[1] && !$m[0]) {
                $detail[]='This result appeared '.number_format($m[1]-$old[1]).' more times and moved up '.number_format($old[2]-$m[2],1).' positions on average, but earned no clicks.';
            } elseif (!$m[0]) $detail[]='The displayed page earned no clicks for this search. Check which page should compete for it.';
            if ($alt && $alt!==$path) {
                $detail[]='Compare with '.$alt.' ';
                $detail[]=$compare?'Same query on candidate: '.$compare[0].' clicks from '.$compare[1].' impressions, average position '.number_format($compare[2],1).'.':'The search sample does not establish how this second page performed.';
                if ($idx!=='previous pass') $steps['index']='Inspect the second page in Search Console. Verify that Google indexed it and selected it as the preferred URL.';
                if ($scan && ($scan[0]&256)) $steps['link']='The first page already links to it. Check whether the link clearly describes the requested service.';
                if ($scan && !($scan[0]&256)) $steps['link']='Check the existing links manually. If no relevant link points to the candidate, link to it where visitors choose between services.';
                if ($target && ($target[0]&51)!==51) $steps['title']='Check the candidate title and main heading against the requested service and city. Correct any mismatch after confirming the service area.';
                $steps['compare']='Compare both URLs for this exact query in Search Console. Preserve the original service page and focus improvements on the relevant page.';
                $goal='Compare clicks to the intended URL and overall clicks for this query.';
            } else {
                $steps['inventory']='Look for an existing '. $want .' page'.($city?' in '.ucwords($city):' for this market').'. Check the service archive and Search Console before deciding whether to write anything new.';
                $goal='Identify the intended URL first, then track its impressions, position and clicks for this search.';
            }
        } elseif ($m[2]>10 && $m[1]>=30) {
            $title='Search visibility';$score=60;
            $steps['visibility']='Compare the result with the pages ranking above it for this query. Check service and location relevance before editing.';
            if ($scan && ($scan[0]&8)===0) $steps['coverage']='Review whether the page explains this service clearly. The page scan did not confirm it in the main paragraphs.';
        } elseif ($m[2]<=10 && $m[1]>=50 && $m[0]/$m[1]<.02) {
            $title='Low search click-through';$score=50;
            $steps['snippet']='Inspect the displayed Google title and snippet for this search. Compare them with the service and location requested before revising the title or description.';
            $goal='Compare click-through rates for the same query at similar positions and on the same device type.';
        } elseif ($old && $old[0]-$m[0]>=3 && $m[0]<=.7*$old[0]) {
            $title='Investigate lost clicks';$score=40;
            $steps['trend']='Compare impressions and position against last year’s seasonal demand. Avoid rewriting a page solely because fewer people searched.';
        } elseif ($other) {
            $title='Two URLs for one search';$score=20;
            $steps['overlap']='Compare the two pages and their search terms. Confirm whether they serve different needs before changing either.';
        }
        if ($score && $rivals) $detail[]='Higher organic results in a recent tracked search: '.implode(', ',$rivals).'.';
        if ($score && $e && ($alt || $actual===$want)) {
            if ($idx!=='unknown') $detail[]=$idx==='review'?'Review the latest URL inspection.':'A previous URL inspection passed.';
            if ($target) {
                $found=[];
                foreach (['title','main heading','description','main text'] as $i=>$name) if ($target[0]&(1<<$i)) $found[]=$name;
                if ($found) $detail[]='The '.($alt && $alt!==$path?'second':'reported').' page mentions '. $want .' in its '.implode(' and ',$found).'.';
            }
        }
        return compact('score','label','title','detail','steps','goal');
    }
    public static function pick($r,$domain,$full=false) {
        $all=[];
        foreach ($r['items'] as $i=>$item) {
            $a=self::analyze($item,$domain,$r['intent'][$i]??null);
            if (!$a['score']) continue;
            if(defined('BP2_PLANS') && BP2_PLANS===true && class_exists('BP2_Diagnosis',false)){
                $index=$r['checks'][$i][3]??null;
                if(isset($index[3]) && $index[3]!=='other')$a['score']+=10000;
            }
            $item[]=$a;
            $all[]=$item;
        }
        usort($all,static fn($a,$b)=>[$b[5]['score'],$b[2][1]]<=>[$a[5]['score'],$a[2][1]]);
        $picked=[];
        foreach ($all as $item) {
            $picked[self::norm($item[0])]??=$item;
            if (!$full && count($picked)===3) break;
        }
        return array_values($picked);
    }
}
