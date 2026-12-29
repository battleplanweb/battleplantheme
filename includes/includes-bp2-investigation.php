<?php
defined('ABSPATH') || exit;
if(is_file(__DIR__.'/includes-bp2-diagnosis.php'))require_once __DIR__.'/includes-bp2-diagnosis.php';
final class BP2_Investigation {
    private const VERDICTS=['unknown','indexed','excluded','error'];
    private const CANON=['unknown','matches','different'];
    public static function enabled() {
        return defined('BP2_INVESTIGATE') && BP2_INVESTIGATE===true
            && defined('BP2_INTENT') && BP2_INTENT===true;
    }
    private static function canonical($value,$url) {
        if (!is_string($value) || !filter_var($value,FILTER_VALIDATE_URL)
            || !in_array(parse_url($value,PHP_URL_SCHEME),['https','http'],true)) return 'unknown';
        return $value===$url?'matches':'different';
    }
    public static function diagnostic($path,$token,&$why,&$diag){
        $handle=null;$limit=20;$error='';$start=microtime(true);
        $url='https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
        $capture=static function($h,$args,$target)use(&$handle,$url){
            if($target===$url)$handle=$h;
        };
        $observe=static function($args,$target)use(&$limit,$url){
            if($target===$url)$limit=(float)($args['timeout']??20);
            return $args;
        };
        add_action('http_api_curl',$capture,PHP_INT_MAX,3);
        add_filter('http_request_args',$observe,PHP_INT_MAX,2);
        try{
            return self::inspect($path,$token,20,$why,$error);
        }finally{
            remove_action('http_api_curl',$capture,PHP_INT_MAX);
            remove_filter('http_request_args',$observe,PHP_INT_MAX);
            $diag=round(microtime(true)-$start,2).'s elapsed, '.$limit.'s requested';
            if($error)$diag.=' | '.$error;
            if($handle && function_exists('curl_getinfo')){
                try{
                    foreach(['DNS'=>'NAMELOOKUP_TIME','TCP'=>'CONNECT_TIME','TLS'=>'APPCONNECT_TIME','First byte'=>'STARTTRANSFER_TIME'] as $label=>$name){
                        if(!defined('CURLINFO_'.$name))continue;
                        $v=curl_getinfo($handle,constant('CURLINFO_'.$name));
                        if(is_numeric($v) && $v>0)$diag.=' | '.$label.' '.round($v*1000).'ms';
                    }
                }catch(Throwable $e){/* Closed handle. Do not expose raw transport details. */}
            }
        }
    }

    public static function inspect($path,$token,$timeout,&$why=null,&$error=null) {
        $why='invalid URL';
        $url=rtrim(home_url(),'/');
        $base=rtrim((string)parse_url($url,PHP_URL_PATH),'/');
        $host=strtolower((string)parse_url($url,PHP_URL_HOST));
        if (!$host || parse_url($url,PHP_URL_SCHEME)!=='https' || !str_starts_with($path,$base.'/')) return null;
        $url.=substr($path,strlen($base));
        $response=wp_remote_post('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',[
            'redirection'=>0,'timeout'=>$timeout,'limit_response_size'=>131072,
            'headers'=>['Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json'],
            'body'=>wp_json_encode(['inspectionUrl'=>$url,'siteUrl'=>'sc-domain:'.preg_replace('/^www\./','',$host)])]);
        if(is_wp_error($response)){
            $message=$response->get_error_message();
            if(preg_match('/curl error (\d{1,3})/i',$message,$m))$error='cURL '.(int)$m[1];
            $error.=match(true){
                (bool)preg_match('/resolv|DNS/i',$message)=>' DNS lookup',
                (bool)preg_match('/certificate|SSL|TLS/i',$message)=>' TLS connection',
                (bool)preg_match('/failed to connect|connection timed out/i',$message)=>' connection failed',
                (bool)preg_match('/with 0 bytes received/i',$message)=>' no response bytes',
                default=>''
            };
            $why=preg_match('/timed? out|timeout|error 28/i',$response->get_error_message())?'timeout':'transport';
            return null;
        }
        $code=(int)wp_remote_retrieve_response_code($response);
        if($code!==200){
            $why='HTTP '.$code;
            $error=match($code){401=>'authentication rejected',403=>'check property access, API enablement and quota',429=>'rate limited',default=>'request rejected'};
            return null;
        }
        $why='missing index result';
        $data=json_decode(wp_remote_retrieve_body($response),true);
        $s=$data['inspectionResult']['indexStatusResult']??null;
        if (!is_array($s) || !is_string($s['verdict']??null) || isset($data['error'])) return null;
        $why='ok';
        $v=match($s['verdict']??null){'PASS'=>'indexed','NEUTRAL'=>'excluded','FAIL'=>'error',default=>'unknown'};
        $result=[$v,self::canonical($s['googleCanonical']??null,$url),self::canonical($s['userCanonical']??null,$url)];
        if(class_exists('BP2_Diagnosis',false) && in_array($v,['excluded','error'],true))
            $result[]=BP2_Diagnosis::reason($s);
        return $result;
    }
    // Only paths already selected from the local published inventory can reach inspection.
    public static function build($report,$now,$prior,$token,$deadline) {
        if (!self::enabled() || !defined('BP2_RESEARCH') || BP2_RESEARCH!==true || !wp_doing_cron() || !$token) return [];
        $checks=[];$seen=[];
        foreach ($report['items'] as $i=>[$query,$shown,$m,$before,$other]) {
            $alt=$report['intent'][$i][1];
            $checks[]=[$alt?($prior[$query."\n".$alt][2]??null):null,
                $other?($now[$query."\n".$other][2]??null):null,
                $other?($prior[$query."\n".$other][2]??null):null,null];
            if (!$alt || !BP2_Intent::service($query)) continue;
            if(class_exists('BP2_Inspections',false) && BP2_Inspections::enabled())continue;
            if (!array_key_exists($alt,$seen) && count($seen)<3) {
                $left=(int)floor($deadline-microtime(true));
                if ($left<1) continue;
                $seen[$alt]=null;
                try { $seen[$alt]=self::inspect($alt,$token,min(2,$left)); }
                catch (Throwable $e) { /* Preserve the comparison on transport failure. */ }
            }
            $checks[$i][3]=$seen[$alt]??null;
        }
        return $checks;
    }
    public static function valid($r,$numbers) {
        if (!is_array($r['checks']) || array_keys($r['checks'])!==array_keys($r['items'])) return false;
        foreach ($r['checks'] as $i=>$row) {
            if (!is_array($row) || (array_keys($row)!==[0,1,2,3] && !(array_keys($row)===[0,1,2,3,4]
                && class_exists('BP2_Diagnosis',false) && BP2_Diagnosis::validGroup($row[4])
                && !empty($r['intent'][$i][1]) && $r['intent'][$i][1]!==$r['items'][$i][1]))) return false;
            [$old,$also,$previous,$status]=$row;
            if(isset($row[4]) && ((($row[4][2]&1) && $r['intent'][$i][5]!==null)
                || (($row[4][2]&2) && $old!==null)))return false;
            $alt=$r['intent'][$i][1];
            [, $shown,$m,$before,$other]=$r['items'][$i];
            if ((!$alt && ($old!==null || $status!==null)) || (!$other && ($also!==null || $previous!==null))
                || ($r['status']!=='ok' && ($old!==null || $previous!==null))) return false;
            foreach ([$old,$also,$previous] as $metric) if ($metric!==null && !$numbers($metric)) return false;
            if ($alt===$shown && ($old!==$before || $r['intent'][$i][5]!==$m)) return false;
            if ($alt===$other && ($old!==$previous || $r['intent'][$i][5]!==$also)) return false;
            if ($status!==null && (!is_array($status) || (array_keys($status)!==[0,1,2] && !(class_exists('BP2_Diagnosis',false) && BP2_Diagnosis::extended($status)))
                || !in_array($status[0],self::VERDICTS,true) || !in_array($status[1],self::CANON,true)
                || !in_array($status[2],self::CANON,true))) return false;
        }
        return true;
    }
    private static function fields($scan) {
        if ($scan===null) return 'Page scan unavailable.';
        $parts=[];
        foreach (['Title','H1','Description','Main paragraphs'] as $i=>$name) {
            $bits=(($scan[0]>>$i)&1)+2*(($scan[0]>>($i+4))&1);
            $parts[]=$name.' — '.['neither confirmed','service only','city only','service and city'][$bits];
        }
        return implode(' · ',$parts);
    }
    private static function stats($m) {
        return $m===null?'unknown':number_format($m[0]).' clicks / '.number_format($m[1]).' impressions / avg. position '.$m[2];
    }
    public static function render($r,$i,$opportunity=null) {
        [$q,$path,$m,$before,$other]=$r['items'][$i];
        [$city,$alt,,$scan,$target,$current]=$r['intent'][$i];
        [$old,$also,$previous,$status]=$r['checks'][$i];
        $lines=['Shown page · '.$path,self::fields($scan)];
        if ($other && $other!==$alt) {
            $lines[]='Also shown · '.$other;
            $lines[]='Current — '.self::stats($also).' | Previous — '.self::stats($previous);
        }
        if (!$alt) {
            $lines[]='No clear match in the scanned inventory. Confirm service and location coverage before creating a page.';
        } else {
            $lines[]=$alt===$path?'The shown page matches the inventory selection.':'Candidate · '.$alt;
            if ($alt!==$path) {
                $lines[]='Current — '.self::stats($current).' | Previous — '.self::stats($old);
                $lines[]=self::fields($target);
                $lines[]='Link from shown page to candidate — '.($scan===null?'unknown':(($scan[0]&256)?'found':'unconfirmed'));
            }
            [$v,$google,$declared]=$status??['unknown','unknown','unknown'];
            $lines[]='Candidate at collection · Index status — '.$v.' | Google canonical — '.$google.' | Declared canonical — '.$declared;
            $group=$r['checks'][$i][4]??null;
            if($group){
                $lines[]=BP2_Diagnosis::compare($group);
                if($group[2]&1)$lines[]='The exact lookup returned no candidate row for the latest period.';
                if($group[2]&2)$lines[]='The exact lookup returned no candidate row for the earlier period.';
            }
            $reason=class_exists('BP2_Diagnosis',false)?BP2_Diagnosis::issue($status):'';
            $lines[]=match(true) {
                $reason!==''=>implode('. ',BP2_Diagnosis::ACTIONS[$reason]),
                $google==='different' || $declared==='different'=>'Compare the declared and Google-selected URLs for '.$alt.' before changing copy or links.',
                in_array($v,['error','excluded'],true)=>'Review the indexing exclusion or error for '.$alt.' before optimizing wording.',
                $v!=='indexed' || $google!=='matches'=>'Index or canonical evidence is incomplete for '.$alt.'. Verify this URL in Search Console.',
                $current===null && $group=>BP2_Diagnosis::proposal($group,$scan && ($scan[0]&256)?'found':'unknown'),
                $current===null=>'No exact query data available. Keep this URL under review until more evidence arrives.',
                $current[0]>0=>'The candidate earned clicks. Compare combined query performance before redirecting or merging pages.',
                $target===null=>'Check the candidate content manually. Its scan was unavailable.',
                ($target[0]&51)!==51=>'Review the title and H1 on '.$alt.' for the requested service and city.',
                $alt!==$path && $scan!==null && !($scan[0]&256)=>'Verify whether a relevant service link from '.$path.' to '.$alt.' would help visitors.',
                $current[2]>10=>'Review service detail and relevant internal links to '.$alt.' before testing a search snippet.',
                default=>'Compare the displayed search title and snippet for '.$alt.' with the requested service.'
            };
        }
        if(class_exists('BP2_Opportunities',false) && defined('BP2_PLANS') && BP2_PLANS){
            array_pop($lines);
            if($opportunity){
                if(!empty($opportunity['sample']))$lines[]=BP2_Opportunities::headline($opportunity);
                $lines[]='Next step: '.BP2_Opportunities::next($opportunity);
            }else $lines[]='Select the site under Google page rankings for matched recommendations. A current page report and eligible service search are required.';
        }
        $lines[]='Matches are estimates. Unknown rows are missing from the sample. Multiple URLs alone do not prove competition.';
        return '<details><summary>Investigate this search</summary><p>'.implode('</p><p>',array_map('esc_html',$lines)).'</p></details>';
    }
}
