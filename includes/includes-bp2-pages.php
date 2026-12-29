<?php
defined('ABSPATH') || exit;
if(is_file(__DIR__.'/includes-bp2-diagnosis.php'))require_once __DIR__.'/includes-bp2-diagnosis.php';
if(is_file(__DIR__.'/includes-bp2-verify.php'))require_once __DIR__.'/includes-bp2-verify.php';
if(is_file(__DIR__.'/includes-bp2-incremental.php'))require_once __DIR__.'/includes-bp2-incremental.php';
final class BP2_Pages {
    const HOOK='bp2_pages_batch';
    static function enabled(){return defined('BP2_PAGES') && BP2_PAGES===true;}
    private static function key($kind){
        return 'bp2_pages_'.$kind.'_'.hash_hmac('sha256',home_url().'|'.get_current_blog_id().'|'.bp_fleet_hub_url().'|'.bpgbp_cfg('SITE_KEY'),bpgbp_cfg('SITE_SECRET'));
    }
    static function path($url){
        if(!is_string($url) || strpbrk($url,'?#')!==false || parse_url($url,PHP_URL_SCHEME)!=='https'
            || strtolower((string)parse_url($url,PHP_URL_HOST))!==strtolower((string)parse_url(home_url(),PHP_URL_HOST))
            || parse_url($url,PHP_URL_USER)!==null || (parse_url($url,PHP_URL_PORT)??443)!==443) return '';
        $path=parse_url($url,PHP_URL_PATH)?:'/';
        return !self::geoSource($path) && self::safe($path)?$path:'';
    }
    // The theme redirects individual records and area/type terms. Technician archives are noindex.
    // Shared with the search shortlist. Keep the archive roots, skip redirected records.
    public static function geoSource($path){
        return is_string($path) && preg_match('~^/(?:(?:jobsites|testimonials)/[^/]|(?:service-area|service-type|tech)(?:/|$))~i',$path);
    }
    private static function cleanRows($r){
        if(is_array($r['pages']??null))
            $r['pages']=array_values(array_filter($r['pages'],static fn($row)=>!self::geoSource($row[0]??null)));
        return $r;
    }
    private static function addTestimonials(&$j){
        if(!function_exists('get_post_type_archive_link'))return;
        $path=self::path(get_post_type_archive_link('testimonials'));
        if(!$path || rtrim($path,'/')!=='/testimonials')return;
        if(isset($j['paths']['/testimonials']) || isset($j['paths']['/testimonials/']))return;
        $j['paths'][$path]=true;
        if($j['phase']==='audit')$j['todo'][]=$path;
    }
    private static function migrate(&$j){
        if(!empty($j['archivesFiltered']))return;
        $j['archivesFiltered']=true;
        // The filtered post and term queries have different pagination boundaries.
        if(in_array($j['phase'],['posts','terms'],true)){
            $j['phase']='posts';
            $j['paths']=[];
            $j['page']=1;
            return;
        }
        $before=count($j['paths']);
        foreach($j['paths'] as $p=>$_){
            if(self::geoSource($p)){
                unset($j['paths'][$p],$j['rows'][$p],$j['retried'][$p],$j['verdict'][$p]);
            }elseif(str_starts_with($p,'/service/'))$j['paths'][$p]='service';
        }
        $j['removedGeo']=$before-count($j['paths']);
        self::addTestimonials($j);
        if(isset($j['todo']))$j['todo']=array_values(array_intersect($j['todo'],array_keys($j['paths'])));
        if(isset($j['tasks']))$j['tasks']=array_values(array_filter($j['tasks'],
            static fn($t)=>$t[1]!=='inspect'||isset($j['paths'][$t[0]])));
    }
    private static function safe($p){
        return is_string($p) && preg_match('~^/(?!/)[a-zA-Z0-9_/-]{0,219}$~D',$p)
            && !preg_match('~^/(wp-|site-pulse|account/|author/|checkout/|cart/)|[0-9]{7}~i',$p);
    }
    // Lovejoy only. Other sites keep their existing rotation and worker.
    private static function pilotH(){
        if(!self::enabled() || !class_exists('BP2_Research_Manager',false) || !BP2_Research_Manager::pilot())return false;
        if(!function_exists('bp_fleet_hub_url') && is_file(__DIR__.'/includes-fleet-pulse-client.php'))
            require_once __DIR__.'/includes-fleet-pulse-client.php';
        return function_exists('bp_fleet_hub_url') && function_exists('bpgbp_cfg') && defined('BP2_INVESTIGATE') && BP2_INVESTIGATE
            && defined('BP2_INTENT') && BP2_INTENT;
    }
    public static function recover(){
        if(!wp_doing_cron() || !self::pilotH())return;
        $pending=get_option(self::key('pending'),[]);
        if($pending && $pending['tries']<3 && time()<($pending['queued']??$pending['window'])+262800 && !wp_next_scheduled(self::PUSH))
            wp_schedule_single_event(time()+300,self::PUSH);
        if(wp_next_scheduled(self::HOOK))return;
        $j=get_option(self::key('job'),[]);
        if($j && $j['phase']!=='done' && time()<$j['window']+259200)self::queue();
    }
    private static function countResult(&$j,$type,$reason){
        $k=$type.' '.$reason;
        $j['counts'][$k]=($j['counts'][$k]??0)+1;
    }
    private static function fillMissingProbes(&$j,$cache){
        // Keep the inspection and its original date. Refresh only the HTML.
        $queued=array_fill_keys($j['todo'],true);
        foreach($j['paths'] as $p=>$_){
            $a=$cache[$p]??null;
            if(isset($queued[$p])||!isset($a['scan'])||isset($a['scan']['probe'])||($a['at']??0)<$j['window'])continue;
            $j['todo'][]=$p;
            $j['backfill']=($j['backfill']??0)+1;
        }
    }
    private static function prepareH(&$j,$r,$cache){
        $focus=[];
        $j['tasks']=[];
        $targets=[];
        foreach($r['checks']??[] as $i=>$check){
            [$q,$shown]=$r['items'][$i];
            $focus[$shown]=true;
            $p=$r['intent'][$i][1];
            if(!$p || !isset($j['paths'][$p]) || !self::safe($p))continue;
            $focus[$p]=true;
            if(!$check[3])$targets[$p]=true;
            if(!$r['intent'][$i][5])$j['tasks'][]=[$i,'current',0];
            if(!$check[0] && $r['status']==='ok')$j['tasks'][]=[$i,'prior',0];
        }
        foreach($targets as $p=>$_)$j['tasks'][]=[$p,'inspect',0];
        // Recover unsuccessful attempts from the previous worker once.
        $todo=array_fill_keys($j['todo'],true);
        foreach($j['paths'] as $p=>$_){
            if(!isset($todo[$p]) && (empty($cache[$p]['scan']) || $cache[$p]['at']<$j['window'])){
                $todo[$p]=true;
                $j['retried'][$p]=true;
            }
        }
        $order=[];
        foreach($todo as $p=>$_){
            $hits=$j['rows'][$p][0][2]??0;
            $tier=match(true){
                isset($focus[$p])=>0,
                $p==='/' || $j['paths'][$p]==='service' || preg_match('~^/(services?|locations?|service-areas?)/~i',$p)=>1,
                $hits>0=>2,
                default=>3
            };
            $order[$p]=[$tier,-$hits,$cache[$p]['at']??0,$p];
        }
        asort($order);
        $j['todo']=array_keys($order);
        // Limit wider inspections. Ranking data and local scans still cover every eligible URL.
        $extra=0;
        foreach($order as $p=>$rank){
            if($rank[0]>2 || $extra>=40)break;
            if(isset($targets[$p]) || !empty($cache[$p]['index']) && $cache[$p]['at']>=$j['window'])continue;
            $j['tasks'][]=[$p,'inspect',0];
            ++$extra;
        }
        $j['prepared']=true;
    }
    private static function auditH(&$j){
        $stop=microtime(true)+12;
        if(class_exists('BP2_Verify',false))BP2_Verify::tick($j);
        $cache=array_intersect_key(get_option(self::key('audit'),[]),$j['paths']);
        $r=BP2_Search::packet();
        if(($r['end']??'')!==gmdate('Y-m-d',$j['end']*86400))$r=null;
        if(empty($j['prepared']))self::prepareH($j,$r,$cache);
        if(class_exists('BP2_Inspections',false) && BP2_Inspections::enabled()){
            $j['tasks']=array_values(array_filter($j['tasks']??[],static fn($t)=>$t[1]!=='inspect'));
        }
        if(!empty($j['tasks'])){
            [$id,$op,$attempt]=array_shift($j['tasks']);
            $why='no token';
            $token=bp_gsc_token();
            if($op==='inspect' && !empty($j['blockedInspection']))$why='paused';
            elseif($token){
                if($op==='inspect'){
                    $status=BP2_Investigation::inspect($id,$token,5,$why);
                    if($status){
                        $j['verdict'][$id]=$status;
                        if(($cache[$id]['at']??0)<$j['window'])$cache[$id]=['at'=>time(),'scan'=>null];
                        $cache[$id]['index']=$status;
                        if($r && !empty($r['checks']))BP2_Search::supplement($r,$id,$op,$status);
                    }
                }elseif(isset($r['checks'][$id]) && isset($j['paths'][$r['intent'][$id][1]])){
                    BP2_Search::exact($r,$id,$op,$token,$why);
                }else $why='report changed';
            }
            if($op==='inspect' && in_array($why,['HTTP 401','HTTP 403','HTTP 429'],true)){
                $j['blockedInspection']=true;
                $j['tasks']=array_values(array_filter($j['tasks'],static fn($t)=>$t[1]!=='inspect'));
            }
            self::countResult($j,$op,$why);
            if(!$attempt && !($op==='inspect' && !empty($j['blockedInspection'])) && preg_match('/^(timeout|transport|no token|HTTP (408|429|5\d\d))$/',$why))
                $j['tasks'][]=[$id,$op,1];
        }else $j['tasks']=[];
        $retry=[];
        for($i=0;$i<10 && $j['todo'] && microtime(true)<$stop-3;$i++){
            $p=array_shift($j['todo']);
            $why='ok';
            try{$scan=self::scan($p,$why,true);}catch(Throwable $e){$scan=null;$why='parser error';}
            self::countResult($j,'scan',$why);
            if(!$scan && empty($j['retried'][$p]) && preg_match('/^(timeout|transport|HTTP (408|429|5\d\d))$/',$why)){
                $retry[]=$p;
                $j['retried'][$p]=true;
            }
            $index=$j['verdict'][$p]??(($cache[$p]['at']??0)>=$j['window']?($cache[$p]['index']??null):null);
            $checked=($cache[$p]['at']??0)>=$j['window']?($cache[$p]['checked']??null):null;
            $cache[$p]=['at'=>time(),'scan'=>$scan,'index'=>$index];
            if($checked && !isset($j['verdict'][$p]))$cache[$p]['checked']=$checked;
            if(!$scan && preg_match('/^HTTP ([1-5][0-9]{2})$/D',$why,$match))$cache[$p]['http']=(int)$match[1];
            if(isset($j['reuse']))$cache[$p]+=['sig'=>$j['sig'][$p],'scanned'=>time(),'cycle'=>$j['window']];
        }
        foreach($retry as $p)$j['todo'][]=$p;
        update_option(self::key('audit'),$cache,false);
        if(!$j['todo'] && !$j['tasks'] && empty($j['maps']['queue']))$j['phase']='done';
    }
    public static function inspectionKey($kind){
        return self::key($kind);
    }
    public static function inspectionSend($job){
        if(wp_doing_cron() && self::pilotH())self::sendLater($job);
    }
    const PUSH='bp2_h_snapshot';
    private static function sendLater($j){
        if((self::packet()['end']??null)!==$j['end'])return;
        update_option(self::key('pending'),['window'=>$j['window'],'tries'=>0,'queued'=>time()],false);
        if(!wp_next_scheduled(self::PUSH))wp_schedule_single_event(time()+20,self::PUSH);
    }
    public static function push(){
        if(!wp_doing_cron() || !self::pilotH())return;
        $s=get_option(self::key('pending'),[]);
        if(!$s || $s['tries']>=3 || $s['window']!==(get_option(self::key('job'),[])['window']??null)
            || time()>($s['queued']??$s['window'])+262800 || !self::packet())return;
        require_once __DIR__.'/includes-bp2-marketing.php';
        require_once __DIR__.'/includes-fleet-pulse-client.php';
        if(!BP2_Marketing::secure_pair() || !BP2_Marketing::search_enabled())return;
        ++$s['tries'];
        update_option(self::key('pending'),$s,false);
        try{$ok=bp_fleet_client_push();}catch(Throwable $e){$ok=false;}
        update_option(self::key('delivery'),gmdate('Y-m-d H:i').' UTC '.($ok?'HTTP 200':'failed attempt '.$s['tries']),false);
        if(get_option(self::key('pending'))!==$s)return;
        if($ok)delete_option(self::key('pending'));
        elseif($s['tries']<3 && !wp_next_scheduled(self::PUSH))wp_schedule_single_event(time()+300*$s['tries'],self::PUSH);
    }

    // Match the theme's built-in singular and taxonomy robots exclusions.
    private const OMIT_POST=['attachment','revision','jobsite_geo','testimonials','products','elements','universal'];
    private const OMIT_TERM=['post_tag','gallery-type','gallery-tags','image-categories','image-tags',
        'product-brand','product-type','product-class','jobsite_geo-service-areas','jobsite_geo-service-types','jobsite_geo-techs'];
    static function inventoryPending(){
        return in_array(get_option(self::key('job'),[])['phase']??'',['posts','terms'],true);
    }
    static function researchPaths(){
        if(!self::enabled() || !function_exists('bp_fleet_hub_url') || !function_exists('bpgbp_cfg'))return null;
        $j=get_option(self::key('job'),[]);
        if(empty($j['policy']) || !self::pilotH())return null;
        return in_array($j['phase'],['posts','terms'],true)?[]:$j['paths'];
    }
    private static function inventoryCounts(&$j){
        if(function_exists('wp_count_posts'))foreach(array_slice(self::OMIT_POST,2) as $type){
            if(!post_type_exists($type))continue;
            $n=(int)(wp_count_posts($type)->publish??0);
            if($n)$j['excluded'][$type.' singles']=$n;
        }
        if(function_exists('wp_count_terms'))foreach(self::OMIT_TERM as $tax){
            if(!taxonomy_exists($tax))continue;
            $n=wp_count_terms(['taxonomy'=>$tax,'hide_empty'=>true]);
            if(is_numeric($n) && $n>0)$j['excluded'][$tax.' terms']=(int)$n;
        }
    }
    private static function breakdown($j){
        $out='';
        foreach(['included'=>'Included URLs','excluded'=>'Excluded records (noindex or source only)'] as $k=>$label){
            $parts=[];
            foreach($j[$k]??[] as $type=>$n)$parts[]=$type.' '.(int)$n;
            if($parts)$out.=' | '.$label.': '.implode(', ',$parts);
        }
        return $out;
    }
    static function start($window){
        if(!self::enabled() || !wp_doing_cron()) return;
        if(time()<$window || time()>=$window+14400 || (get_option(self::key('job'),[])['window']??0)>=$window)return;
        $job=['policy'=>1,'archivesFiltered'=>true,'next'=>time()+60,'window'=>$window,'end'=>intdiv(time(),86400)-4,'phase'=>'posts','page'=>1,'paths'=>[],'offset'=>0,'period'=>0,'rows'=>[],'failed'=>[]];
        if(self::pilotH() && class_exists('BP2_Incremental',false) && BP2_Incremental::enabled() && class_exists('BP2_Inspections',false) && BP2_Inspections::enabled())$job['incremental']=true;
        if(self::pilotH())$job['pendingSearch']=true;
        update_option(self::key('job'),$job,false);
        self::queue();
    }
    private static function queue(){
        if(!wp_next_scheduled(self::HOOK)) wp_schedule_single_event(time()+60,self::HOOK);
    }
    private static function inventory(&$j){
        $posts=$j['phase']==='posts';
        if($posts){
            if($j['page']===1)self::inventoryCounts($j);
            $types=array_values(array_diff(get_post_types(['publicly_queryable'=>true]),self::OMIT_POST));
            $args=['post_type'=>array_unique(array_merge($types,['post','page'])),'post_status'=>'publish','has_password'=>false,
                'posts_per_page'=>100,'paged'=>$j['page'],'no_found_rows'=>true,'orderby'=>'ID','order'=>'ASC'];
            // Use the primed post meta cache so custom noindex records are counted, never scanned.
            $args['update_post_meta_cache']=true;
            $list=get_posts($args);
        }else{
            $tax=array_values(array_filter(get_taxonomies(['public'=>true]),
                static fn($t)=>!in_array($t,self::OMIT_TERM,true) && !str_starts_with($t,'jobsite_geo-')));
            if(taxonomy_exists('jobsite_geo-services')) $tax[]='jobsite_geo-services';
            $list=$tax?get_terms(['taxonomy'=>array_unique($tax),'hide_empty'=>true,'number'=>100,'offset'=>100*($j['page']-1),'orderby'=>'term_id','order'=>'ASC']):[];
        }
        if(!is_array($list)) throw new RuntimeException('Inventory unavailable');
        foreach($list as $obj){
            if($posts && in_array($obj->post_type??'',self::OMIT_POST,true))continue;
            if(!$posts && in_array($obj->taxonomy??'',self::OMIT_TERM,true))continue;
            if($posts && isset($obj->ID) && (string)get_post_meta($obj->ID,defined('BP_SEO_NOINDEX')?BP_SEO_NOINDEX:'_bp_seo_robots_noindex',true)==='1'){
                $j['excluded']['manual noindex']=($j['excluded']['manual noindex']??0)+1;
                continue;
            }
            if(!$posts && str_starts_with($obj->taxonomy??'','jobsite_geo-') &&
                ($obj->taxonomy!=='jobsite_geo-services' || (int)($obj->count??0)<1))continue;
            if($posts && ($obj->post_password || !is_post_publicly_viewable($obj))) continue;
            $p=self::path($posts?get_permalink($obj):get_term_link($obj));
            if($p){
                if(!empty($j['incremental']))$j['sig'][$p]=BP2_Incremental::signature($obj,$posts);
                $kind=$obj->post_type??$obj->taxonomy??'';
                if(!isset($j['paths'][$p])){
                    $label=match($kind){'jobsite_geo-services'=>'service/city','page'=>'pages','post'=>'posts','category'=>'categories',default=>$kind?:'other'};
                    $j['included'][$label]=($j['included'][$label]??0)+1;
                }
                $j['paths'][$p]=$kind==='jobsite_geo-services'?'service':true;
            }
        }
        if($posts && $j['page']===1){
            $before=count($j['paths']);
            self::addTestimonials($j);
            if(count($j['paths'])>$before)$j['included']['testimonial archive']=1;
        }
        if($posts && $j['page']===1 && get_option('show_on_front')==='posts' && !isset($j['paths']['/'])){
            $j['paths']['/']=true;
            $j['included']['home']=1;
        }
        ++$j['page'];
        if(count($list)<100){$j['page']=1;$j['phase']=$posts?'terms':'metrics';}
    }
    private static function metrics(&$j){
        $period=$j['period'];$end=$j['end']-28*$period;
        $host=preg_replace('/^www\./','',strtolower(parse_url(home_url(),PHP_URL_HOST)));
        $token=bp_gsc_token();
        if(!$token) throw new RuntimeException('No access');
        $body=['startDate'=>gmdate('Y-m-d',($end-27)*86400),'endDate'=>gmdate('Y-m-d',$end*86400),
            'type'=>'web','dataState'=>'final','dimensions'=>['page'],'rowLimit'=>1000,'startRow'=>$j['offset'],
            'dimensionFilterGroups'=>[['filters'=>[['dimension'=>'country','operator'=>'equals','expression'=>'usa']]]]];
        $r=wp_remote_post('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode('sc-domain:'.$host).'/searchAnalytics/query',
            ['timeout'=>6,'redirection'=>0,'headers'=>['Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json'],'body'=>wp_json_encode($body)]);
        if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200) throw new RuntimeException('Search unavailable');
        $data=json_decode(wp_remote_retrieve_body($r),true);
        if(!is_array($data)||isset($data['error'])||!is_array($data['rows']??null)) throw new RuntimeException('Missing data');
        foreach($data['rows'] as $row){
            $p=self::path($row['keys'][0]??null);
            if(!isset($j['paths'][$p])) continue;
            $m=[$row['position']??null,$row['clicks']??null,$row['impressions']??null];
            if(!self::metric($m))continue;
            $j['rows'][$p][$period]=[round($m[0],1),(int)$m[1],(int)$m[2]];
        }
        if(count($data['rows'])===1000){$j['offset']+=1000;return;}
        $j['offset']=0;
        if(++$j['period']===3){
            $j['phase']='audit';
            $j['todo']=array_keys($j['paths']);
            $cache=get_option(self::key('audit'),[]);
            if(!empty($j['incremental'])){
                BP2_Incremental::select($j,$cache,time());
                self::fillMissingProbes($j,$cache);
                update_option(self::key('audit'),$cache,false);
            }
            usort($j['todo'],static fn($a,$b)=>($cache[$a]['at']??0)<=>($cache[$b]['at']??0));
        }
    }
    private static function metric($m){
        if(!is_array($m)||array_keys($m)!==[0,1,2])return false;
        foreach($m as $v) if((!is_int($v)&&!is_float($v))||!is_finite($v)||$v<0||$v>1e9)return false;
        return $m[0]>=1 && $m[0]<=100000 && $m[2]>0 && $m[1]<=$m[2] && (int)$m[1]==$m[1] && (int)$m[2]==$m[2];
    }
    private static function probe($x,$path,$response){
        $bits=0;$links=[];
        $noindex=static fn($v)=>preg_match('/(?:^|[\s,:])(?:noindex|none)(?=$|[\s,])/i',$v);
        foreach($x->query('//head/meta[@name]') as $node){
            if(in_array(strtolower(trim($node->getAttribute('name'))),['robots','googlebot'],true)
                && $noindex($node->getAttribute('content')))$bits|=1;
        }
        if(function_exists('wp_remote_retrieve_header')){
            $headers=wp_remote_retrieve_header($response,'x-robots-tag');$bits|=4;
            foreach((array)$headers as $value){
                $applies=true;
                foreach(explode(',',(string)$value) as $part){
                    if(preg_match('/^\s*([\w*-]+)\s*:/',$part,$m))$applies=in_array(strtolower($m[1]),['googlebot','*'],true);
                    if($applies && $noindex($part))$bits|=2;
                }
            }
        }
        foreach($x->query('//head/link[@rel]') as $node){
            if(preg_match('/(?:^|\s)canonical(?:$|\s)/i',$node->getAttribute('rel')))$links[]=trim($node->getAttribute('href'));
        }
        $href=$links[0]??'';
        $canonical=match(true){
            !$links=>3,count($links)>1||$href===''||$x->query('//head/base[@href]')->length>0=>4,
            $href===$path||self::path($href)===$path=>1,
            preg_match('~^https?://|^/[^/]~i',$href)===1=>2,default=>4
        };
        return [200,$bits,$canonical,time()];
    }

    private static function scan($path,&$why=null,$verify=false){
        $why='invalid path';
        $root=rtrim(home_url(),'/');$base=rtrim((string)parse_url($root,PHP_URL_PATH),'/');
        if(!str_starts_with($path,$base.'/')) return null;
        $r=wp_safe_remote_get($root.substr($path,strlen($base)),['timeout'=>2,'redirection'=>0,'limit_response_size'=>600000,'cookies'=>[]]);
        if(is_wp_error($r)){
            $why=preg_match('/timed? out|timeout|error 28/i',$r->get_error_message())?'timeout':'transport';
            return null;
        }
        $code=(int)wp_remote_retrieve_response_code($r);
        if($code!==200){$why='HTTP '.$code;return null;}
        $html=wp_remote_retrieve_body($r);
        if(strlen($html)>=600000){$why='size limit';return null;}
        if(stripos($html,'</body>')===false){$why='incomplete HTML';return null;}
        if(!class_exists('DOMDocument')){$why='DOM unavailable';return null;}
        $why='invalid HTML';
        $doc=new DOMDocument();
        if(!$doc->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))return null;
        $x=new DOMXPath($doc);$links=[];
        foreach($x->query('//a[@href]') as $a){
            $href=preg_split('/[?#]/',$a->getAttribute('href'),2)[0];
            $p=self::safe($href)?$href:self::path($href);
            if($p && $p!==$path)$links[$p]=true;
        }
        $flags=0;
        foreach(['//title','//h1','//meta[@name="description"]/@content','//main//p|//article//p'] as $i=>$query){
            foreach($x->query($query) as $n)if(trim($n->textContent)!==''){$flags|=1<<$i;break;}
        }
        if($x->query('//h1')->length>1)$flags|=16;
        $why='ok';
        $result=['probe'=>self::probe($x,$path,$r),'flags'=>$flags,'links'=>array_keys($links)];
        if($verify && class_exists('BP2_Verify',false)){
            try{$result['verify']=BP2_Verify::signals($x,$path);}catch(Throwable $e){}
        }
        return $result;
    }
    private static function audit(&$j){
        $cache=array_intersect_key(get_option(self::key('audit'),[]),$j['paths']);
        $limit=microtime(true)+10;
        $token=bp_gsc_token();
        for($i=0;$i<5 && $j['todo'] && microtime(true)<$limit-2;$i++){
            $p=array_shift($j['todo']);
            $a=self::scan($p);
            $status=null;
            if($token && microtime(true)<$limit-2 && class_exists('BP2_Investigation',false)){
                try{$status=BP2_Investigation::inspect($p,$token,2);}catch(Throwable $e){}
            }
            $cache[$p]=['at'=>time(),'scan'=>$a,'index'=>$status];
        }
        update_option(self::key('audit'),$cache,false);
        if(!$j['todo'])$j['phase']='done';
    }
    private static function publish($j){
        $prev=get_option(self::key('report'),[]);
        $history=[];
        foreach($prev['pages']??[] as $row)$history[$row[0]]=$row[1];
        $cache=array_intersect_key(get_option(self::key('audit'),[]),$j['paths']);
        $incoming=[];
        foreach($cache as $a)if($a['at']>=$j['window'])foreach($a['scan']['links']??[] as $p)$incoming[$p]=($incoming[$p]??0)+1;
        $out=['end'=>$j['end'],'pages'=>[]];
        foreach($j['paths'] as $p=>$_){
            $series=[];
            for($k=0;$k<12;$k++){
                $delta=($prev['end']??0)-$j['end']+28*$k;
                $old=$delta>=0 && $delta%28===0?($history[$p][intdiv($delta,28)]??null):null;
                $series[]=$k<3?($j['rows'][$p][$k]??null):$old;
            }
            $a=$cache[$p]??null;
            if(($a['at']??0)<$j['window'])$a=null;
            $out['pages'][]=[$p,$series,$a['scan']['flags']??null,$a['index']??null,$incoming[$p]??0,isset($a['scan'])?count($a['scan']['links']):null];
        }
        if(isset($j['maps']) && class_exists('BP2_Verify',false)){
            BP2_Verify::attach($out,$j,$cache,BP2_Search::packet());
        }
        if(isset($j['reuse']) && strlen(json_encode($out))<749950)$out['reuse']=$j['reuse'];
        // Optional bounded same-cycle evidence. Do not displace the underlying report.
        $probe=[];
        foreach($out['pages'] as $row){
            $a=$cache[$row[0]]??[];
            if(($a['at']??0)<$j['window'])continue;
            if(isset($a['scan']['probe']))$probe[$row[0]]=$a['scan']['probe'];
            elseif(isset($a['http']))$probe[$row[0]]=[$a['http'],0,0,$a['at']];
        }
        if($probe && strlen(json_encode($out))+strlen(json_encode($probe))<749900)$out['probe']=$probe;
        update_option(self::key('report'),$out,false);
    }
    static function pilotStatus(){
        $j=get_option(self::key('job'),[]);
        $r=get_option(self::key('report'),null);
        $msg='Page job · '.($j['phase']??'not started');
        if($j){
            $total=count($j['paths']);
            if(isset($j['end']))$msg.=' | Cycle target '.gmdate('Y-m-d',$j['end']*86400);
            if(in_array($j['phase'],['posts','terms','metrics'],true))
                $msg.=' | Preparing the new report. Saved counts below belong to the previous report.';
            elseif($j['phase']==='audit')$msg.=' | Page checks in progress. Saved counts may be partial.';
            $msg.=self::breakdown($j);
            $msg.=' | 4B.1 cycle '.gmdate('Y-m-d H:i',$j['window']).' UTC | HTML backfill '.($j['backfill']??0);
            if(!empty($j['archivesFiltered'])){
                $msg.=' | '.count(array_keys($j['paths'],'service',true)).' service archives';
                if(!empty($j['removedGeo']))$msg.=' | '.$j['removedGeo'].' old source URLs excluded';
            }
            $msg.=' · '.$total.' URLs discovered · '.($j['phase']==='audit'?count($j['todo']??[]).' left in audit queue':($j['phase']==='done'?'page processing ended':'audit queue not built yet'));
            if($j['phase']!=='done' && time()>=($j['until']??($j['window']+14400)))$msg.=' · window expired';
            if(!empty($j['counts'])){
                foreach($j['counts'] as $reason=>$n)$msg.=' | '.$reason.' '.$n;
                $msg.=' | evidence tasks left '.count($j['tasks']??[]);
            }
            if($sent=get_option(self::key('delivery'),''))$msg.=' | Last automatic send '.$sent;
            if(!empty($j['errors']))$msg.=' · '.$j['errors'].' errors in '.($j['failedStage']??'previous batch');
        }
        $err=get_option(self::key('issue'),'');
        if($err)$msg.=' · '.$err;
        if(!$r)return $msg.' · no saved page report';
        $packet=self::packet();
        if(!$packet)return $msg.' · report held (age, size or validation)';
        $rows=$packet['pages'];
        $msg.=' | HTTP records '.count($packet['probe']??[]).'/'.count($rows);
        return $msg.' · saved through '.gmdate('Y-m-d',$packet['end']*86400).' · '.count(array_filter($rows,static fn($r)=>$r[2]!==null)).'/'.count($rows).' scanned · '.count(array_filter($rows,static fn($r)=>$r[1][0]!==null)).' with positions · '.count(array_filter($rows,static fn($r)=>$r[3]!==null)).' inspection responses';
    }
    static function pilotResume($fresh){
        if(!wp_doing_cron() || !self::enabled() || !BP2_Research_Manager::pilot())return 'Pages inactive';
        $j=get_option(self::key('job'),[]);
        $now=time();
        $active=$j && ($j['end']??null)===intdiv($now,86400)-4 && $j['phase']!=='done' && $now<($j['until']??($j['window']+14400));
        if($fresh && empty($j['policy']))$active=false;
        if($active && (wp_next_scheduled(self::HOOK)||($j['next']??0)>$now-90)){
            self::queue();
            return 'Page job already active';
        }
        if(!$fresh && $j && $j['phase']==='done' && empty($j['errors']) && ($j['end']??0)===intdiv($now,86400)-4 && self::packet())return 'Pages already finished';
        if(!$j || (!$active && $fresh) || $j['end']!==intdiv($now,86400)-4 || ($j['phase']==='done' && empty($j['failedStage']))){
            if($fresh && class_exists('BP2_Inspections',false) && function_exists('wp_clear_scheduled_hook')){
                global $wpdb;
                $lock=substr(self::key('lock'),0,60);
                if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1)return 'Worker busy. Try Run Research Now again after this batch.';
                try{
                    if(get_option(self::key('job'),[])!==$j)return 'Page job changed. Reload before restarting.';
                    self::start($now);
                    if((get_option(self::key('job'),[])['window']??0)!==$now || !wp_next_scheduled(self::HOOK))return 'Check page scheduling before retrying';
                    // Retire only this site's old inspection timer. Keep reports, ledger and budget.
                    $key=self::key('inspections');
                    $old=get_option($key,[]);
                    if($old && ($old['window']??0)<$now){
                        $old['state']='Superseded by filtered inventory';
                        $old['todo']=[];
                        update_option($key,$old,false);
                        wp_clear_scheduled_hook(BP2_Inspections::HOOK);
                    }
                }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
            }else self::start($now);
        }else{
            if($j['phase']==='done')$j['phase']=$j['failedStage'];
            $j['errors']=0;$j['until']=$now+14400;$j['next']=$now;
            update_option(self::key('job'),$j,false);
            self::queue();
        }
        return wp_next_scheduled(self::HOOK)?'Page batch queued':'Page scheduling failed';
    }
    static function batch(){
        if(!self::enabled() || !wp_doing_cron() || !class_exists('BP2_Research',false) || BP2_Research::slot()===false)return;
        require_once dirname(__DIR__).'/functions-chron-analytics.php';
        if(!bp2_rolling_collection_enabled() || !BP2_Marketing::search_enabled())return;
        global $wpdb;
        $lock=substr(self::key('lock'),0,60);
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1){
            update_option(self::key('issue'),'Database lock unavailable or busy. Check hosting support.',false);
            return;
        }
        delete_option(self::key('issue'));
        try{
            $j=get_option(self::key('job'),[]);
            if(!$j || $j['phase']==='done'||time()<$j['window'])return;
            $pilot=self::pilotH() && method_exists('BP2_Search','exact') && class_exists('BP2_Investigation',false) && BP2_Investigation::enabled();
            if($pilot)$j['until']=$j['window']+259200;
            if(time()>=($j['until']??($j['window']+14400)))return;
            if(time()<($j['next']??0)){self::queue();return;}
            $j['next']=time()+60;
            self::queue();
            self::migrate($j);
            $stage=$j['phase'];
            try{
                if($stage==='audit' && $pilot)self::auditH($j);
                elseif($stage==='audit')self::audit($j);
                elseif($stage==='metrics' && !empty($j['pendingSearch'])){
                    $j['searchResult']=BP2_Search::collect(true,true);
                    unset($j['pendingSearch']);
                }elseif($stage==='metrics')self::metrics($j);
                else self::inventory($j);
                $j['errors']=0;unset($j['failedStage']);
            }catch(Throwable $e){
                $j['failedStage']=$stage;
                $j['errors']=($j['errors']??0)+1;
                if($pilot)$j['next']=time()+60*$j['errors'];
                if($j['errors']>=3)$j['phase']='done';
            }
            if($j['phase']==='audit' && $stage==='metrics' || $stage==='audit' && ($j['phase']==='done'||time()+180>=($j['until']??($j['window']+14400)) || $j['offset']++%6===0))self::publish($j);
            if($pilot && !$j['errors'] && ($stage==='audit'||$stage==='metrics') &&
                ($j['phase']==='done'||($j['phase']==='audit' &&
                ($stage==='metrics'||empty($j['evidenceSent']) && isset($j['tasks']) && !$j['tasks']
                || time()-($j['lastPush']??0)>=3600)))){
                if($stage==='audit' && $j['phase']!=='done')self::publish($j);
                if(isset($j['tasks']) && !$j['tasks'])$j['evidenceSent']=true;
                $j['lastPush']=time();
                self::sendLater($j);
            }
            update_option(self::key('job'),$j,false);
            if($pilot && $stage==='audit' && !$j['errors'] && $j['phase']==='done' && class_exists('BP2_Inspections',false))
                BP2_Inspections::start('auto');
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
    static function packet(){
        if(!self::enabled())return null;
        $r=get_option(self::key('report'),null);
        if(!$r)return null;
        $r=self::cleanRows($r);
        foreach($r['pages'] as &$row)while(count($row[1])>3 && end($row[1])===null)array_pop($row[1]);
        unset($row);
        return self::valid($r)?$r:null;
    }
    static function valid($r){
        if(is_array($r)&&array_key_exists('probe',$r)){
            $probe=$r['probe'];unset($r['probe']);
            if(!is_array($probe)||count($probe)>5000||!self::valid($r))return false;
            $rows=array_column($r['pages'],null,0);
            foreach($probe as $path=>$v){
                if(!isset($rows[$path])||!is_array($v)||array_keys($v)!==[0,1,2,3]||
                    !is_int($v[0])||$v[0]<100||$v[0]>599||!is_int($v[1])||$v[1]<0||$v[1]>7||
                    !in_array($v[2],[0,1,2,3,4],true)||!is_int($v[3])||$v[3]<1||$v[3]>time()+600||
                    (($v[0]===200)!==($rows[$path][2]!==null))||($v[0]!==200&&($v[1]||$v[2])))return false;
            }
            return strlen(json_encode($r+['probe'=>$probe]))<=750000;
        }
        if(!is_array($r)||(array_keys($r)!==['end','pages'] && array_keys($r)!==['end','pages','reuse'])||!is_int($r['end'])
            ||$r['end']>intdiv(time(),86400)-4||$r['end']<intdiv(time(),86400)-36
            ||!is_array($r['pages'])||array_values($r['pages'])!==$r['pages']||count($r['pages'])>5000
            ||strlen(json_encode($r))>750000)return false;
        $seen=[];
        foreach($r['pages'] as $row){
            if(!is_array($row)||(array_keys($row)!==range(0,5) && array_keys($row)!==range(0,6)))return false;
            [$p,$series,$flags,$idx,$in,$out]=$row;
            if(!self::safe($p)||isset($seen[$p])||!is_array($series)||array_values($series)!==$series||count($series)<3||count($series)>12)return false;
            $seen[$p]=true;
            foreach($series as $v)if($v!==null&&!self::metric($v))return false;
            if($flags!==null && (!is_int($flags)||$flags<0||$flags>31))return false;
            if(!is_int($in)||$in<0||$in>5000||($out!==null&&(!is_int($out)||$out<0||$out>100000)))return false;
            if($idx!==null && (!is_array($idx)||(array_keys($idx)!==[0,1,2] && !(class_exists('BP2_Diagnosis',false) && BP2_Diagnosis::extended($idx)))
                ||!in_array($idx[0],['indexed','excluded','error','unknown'],true)
                ||!in_array($idx[1],['unknown','matches','different'],true)
                ||!in_array($idx[2],['unknown','matches','different'],true)))return false;
        }
        if(array_key_exists('reuse',$r) && (!is_int($r['reuse']) || $r['reuse']<0 || $r['reuse']>count($seen)))return false;
        foreach($r['pages'] as $row)if(count($row)===7 && (!class_exists('BP2_Verify',false)||!BP2_Verify::valid($row[6],$row[0],$seen)))return false;
        return true;
    }
    private static function slot($domain,$key){return 'bp2_pages_hub_'.hash('sha256',$domain.'|'.$key);}
    static function store($domain,$key,$r){
        if(!self::enabled()||!self::valid($r))return;
        $slot=self::slot($domain,$key);
        if(function_exists('delete_transient'))delete_transient('bp2_net_f1_'.hash('sha256',$slot));
        if((get_option($slot,[])['end']??0)<=$r['end']){
            $old=get_option($slot,[]);
            if(isset($old['end']) && $old['end']<$r['end'] && self::valid($old)){
                $last=[];
                foreach($old['pages'] as $page)if($page[3])$last[$page[0]]=$page[3];
                update_option($slot.'_inspection_history',[$old['end'],$last],false);
            }
            update_option($slot,$r,false);
            if(get_option($slot,null)===$r)update_option($slot.'_received',[time(),$r['end']],false);
            if(class_exists('BP2_Incremental',false) && get_option($slot,null)===$r)
                update_option($slot.'_progress',isset($r['reuse'])?BP2_Incremental::summary($r):'',false);
        }
    }
    // Aggregate only compact summaries. Keep full evidence on the selected site's Work plan.
    private static function networkPlan($domain,$row){
        $slot=self::slot($domain,$row['key']);
        $received=get_option($slot.'_received',[]);
        if(!$received && !get_option($slot,null))return null;
        $cache='bp2_net_f1_'.hash('sha256',$slot);
        $prefix='';$records=[];
        if(class_exists('BP2_SEO_Actions',false)&&BP2_SEO_Actions::allowed()){
            $prefix=BP2_SEO_Actions::prefix($domain,$row['key']);
            $records=BP2_SEO_Actions::records($prefix);
        }
        $stamp=[hash('sha256',serialize($records)),$received,gmdate('Ymd'),(bool)BP2_Marketing::summary([$domain=>$row],$row['key'],'https://'.$domain)];
        $saved=get_transient($cache);
        if(is_array($saved)&&($saved['stamp']??null)===$stamp)return $saved['plan'];
        $packet=get_option($slot,null);
        if(!self::valid($packet))return null;
        $data=BP2_Decisions::data($domain,$row,self::cleanRows($packet),get_option($slot.'_inspection_history',[]),$received);
        if(!$data)return null;
        $plan=['end'=>$data['end'],'matched'=>$data['matched'],'pages'=>$data['pages'],'scans'=>$data['scans'],'inventory'=>$data['inventory'],'groups'=>[]];
        foreach($data['jobs'] as $j){
            $bucket=$j['bucket'];
            if($records && in_array($bucket,['Approval required','Manual intervention'],true)){
                $record=$records[BP2_SEO_Actions::identity($prefix,$j)]??null;
                if(BP2_SEO_Actions::current($record,$data['end']))$bucket=$record['done']?'Completed':'In progress';
            }
            $plan['groups'][$bucket]??=['count'=>0,'step'=>$j['step'],'name'=>$j['name'],'score'=>$j['score'],'action'=>$j['action']];
            ++$plan['groups'][$bucket]['count'];
        }
        set_transient($cache,['stamp'=>$stamp,'plan'=>$plan],3600);
        return $plan;
    }
    static function network($rows){
        if(!BP2_Fleet_Research::canManage()||!self::enabled())return '';
        require_once __DIR__.'/includes-bp2-decisions.php';
        $out=[];
        $allowed=class_exists('BP2_Proposal',false)&&BP2_Proposal::allowed()&&class_exists('BP2_Plan',false)&&BP2_Plan::enabled()&&class_exists('BP2_Diagnosis',false);
        foreach(BP2_Fleet_Research::registry() as $id=>$site){
            if($site['reason'])continue;
            $domain=$site['host'];$key=$site['key'];
            $p=get_option('bp2_pref_'.$id,[]);$s=get_option('bp2_seen_'.$id,[]);
            $row=$rows[$domain]??[];
            $valid=($row['key']??null)===$key && (BP2_Marketing::summary([$domain=>$row],$key,'https://'.$domain)||BP2_Fleet_Research::extra($domain,$key,'https://'.$domain));
            $plan=null;$error='';
            if($valid && $allowed){
                try{$plan=self::networkPlan($domain,$row);}
                catch(Throwable $e){$error='Could not read the Work plan';}
            }
            $pending=$p&&($p['rev']!==($s['rev']??0));
            $on=!empty($s['on']);
            $issue=$error?:($s['problem']??'');
            $stale=$s && $s['ts']<time()-172800;
            if($p && !$p['on'] && !$pending)$state='Paused';
            elseif($stale){$state='Check sync';$issue='No research check-in for over 48 hours. '.$issue;}
            elseif($issue)$state='Check research';
            elseif($pending && time()-$p['at']>172800){$state='Check sync';$issue='Settings unconfirmed for over 48 hours.';}
            elseif($pending)$state='Awaiting sync';
            elseif($p && $p['on'] && !$on){$state='Check research';$issue='Fleet requested research but the site reports it is inactive.';}
            elseif($on && !empty($s['message']) && preg_match('/failed|unavailable|busy|check page scheduling/i',$s['message'])){$state='Check research';$issue=$s['message'];}
            elseif($on && preg_match('/Paused after error|Expired|No event scheduled/i',$s['inspections']??'')){$state='Check inspections';$issue=$s['inspections'];}
            elseif(!$s)$state='No check-in';
            elseif(!$on)$state='Inactive';
            elseif(($p['run']??0)>($s['ran']??0))$state='Queued';
            elseif(!empty($s['phase'])&&$s['phase']!=='done')$state='Scanning';
            elseif(!$plan)$state=$allowed?'Awaiting report':'Work plan unavailable';
            elseif(!$plan['matched']||$plan['scans']<$plan['inventory'])$state='Partial report';
            else $state='Reporting';
            $linked=[];
            if($valid && $allowed && class_exists('BP2_SEO_Actions',false) && BP2_SEO_Actions::allowed()){
                try{
                    $linked=BP2_SEO_Actions::records(BP2_SEO_Actions::prefix($domain,$key));
                    $linked=array_values(array_map(static fn($x)=>array_intersect_key($x,array_flip(['id','date','done'])),$linked));
                }catch(Throwable $e){$linked=[];}
            }
            $out[]=['linked'=>$linked,'site'=>$domain,'hash'=>hash('sha256',$domain),'state'=>$state,'issue'=>$issue,
                'on'=>$on,'inspections'=>$s['inspections']??'','last'=>BP2_Fleet_Research::stamp($s['ts']??0),'next'=>BP2_Fleet_Research::stamp(($s['once']??0)?:($s['next']??0)),
                'plan'=>$plan,'paused'=>$p&&!$p['on']];
        }
        return '<script type="application/json" data-bp-network>'.wp_json_encode($out,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE).'</script>';
    }
    static function fleet($rows){
        if(!self::enabled())return '';
        global $wpdb;
        $active=$wpdb->get_results("SELECT site_key, site_url FROM ".bpgbp_registry_table()." WHERE status = 'active'",ARRAY_A);
        $pairs=array_column($active?:[],'site_url','site_key');
        $blocked=bpgbp_registry_blocked_sites();
        $selected=$_GET['bp2pages']??'';
        $progress='';
        $opts='<option value="">Choose a website</option>';$body='';
        ksort($rows);
        foreach($rows as $d=>$row){
            if(($row['verified']??false)!==true||empty($row['key'])||!is_string($row['key'])||isset($blocked[$row['key']])
                || !isset($pairs[$row['key']]) || (!BP2_Marketing::summary([$d=>$row],$row['key'],$pairs[$row['key']]) && !(class_exists('BP2_Fleet_Research',false)&&BP2_Fleet_Research::extra($d,$row['key'],$pairs[$row['key']]))))continue;
            $note=get_option(self::slot($d,$row['key']).'_progress','');
            if(is_string($note) && $note!=='')$progress.='<li>'.esc_html($d.' - '.$note).'</li>';
            $id=hash('sha256',$d);
            $opts.='<option value="'.$id.'"'.($selected===$id?' selected':'').'>'.esc_html($d).'</option>';
            if($selected!==$id)continue;
            $r=get_option(self::slot($d,$row['key']),null);
            $body=self::valid($r)?self::display(self::cleanRows($r)):'<p>No current signed page report.</p>';
            if(self::valid($r) && is_file(__DIR__.'/includes-bp2-decisions.php')){
                require_once __DIR__.'/includes-bp2-decisions.php';
                $body.=BP2_Decisions::panel($d,$row,self::cleanRows($r),get_option(self::slot($d,$row['key']).'_inspection_history',[]),get_option(self::slot($d,$row['key']).'_received',[]));
            }
        }
        return '<details class="sp-section sp-fleet-research" '.($body?'open':'').'><summary class="sp-section__title">Google page rankings</summary>'.($progress?'<details><summary>Research coverage by site</summary><ul>'.$progress.'</ul></details>':'').'<label class="sp-field">Website <select class="sp-select">'.$opts.'</select></label>'
            .'<script'.self::nonce().'>document.currentScript.previousElementSibling.querySelector("select").addEventListener("change",function(){const u=new URL(location.href);u.searchParams.set("sp_panel","fleet-seo");u.searchParams.set("bp2pages",this.value);location.assign(u)});</script>'.$body.'</details>';
    }
    private static function nonce(){
        return defined('_BP_NONCE')?' nonce="'.esc_attr(_BP_NONCE).'"':'';
    }
    static function display($r){
        $json=json_encode($r,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        return (isset($r['reuse'])?'<p class="sp-help-text">Carried forward from earlier checks: '.$r['reuse'].' pages. Rankings refresh each cycle.</p>':'').'<div class="bp-index sp-section">'.(class_exists('BP2_Diagnosis',false)?BP2_Diagnosis::panel($r):'').(class_exists('BP2_Verify',false)?BP2_Verify::panel($r):'').'</div><section class="bp2pr sp-section"><script'.self::nonce().' type="application/json">'.$json.'</script><script'.self::nonce().'>'.file_get_contents(__DIR__.'/bp2-pages.js').'</script></section>';
    }
}
add_action(BP2_Pages::HOOK,['BP2_Pages','batch']);

add_action('wp_loaded',['BP2_Pages','recover']);
add_action(BP2_Pages::PUSH,['BP2_Pages','push']);
