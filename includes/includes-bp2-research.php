<?php
defined('ABSPATH') || exit;
if (defined('BP2_PAGES') && BP2_PAGES===true && is_file(__DIR__.'/includes-bp2-pages.php') && is_file(__DIR__.'/bp2-pages.js')) require_once __DIR__.'/includes-bp2-pages.php';
final class BP2_Research {
    const HOOK = 'bp2_research_window';
    const STATE = 'bp2_research_state';
    // Fixed roster. Adding a site must never move another site's slot.
    const ROSTER = [
        '20580d039aafdaf167e94934acda5b0d34200e2bb98a399dbcab05c770b82461',
        '0254f6d071855fe89bd1b171fa85fd0d670fe585c26cfd77039e885fc6c7761b',
        '31734d0ae76cee6a9d19fb35b29b10e2c82a2acfe18b764eb0f7d08506dd2889',
        '427b9b35814725630af139248d1bb8d739738372064597f34627f1b82ed2a86a',
        '765174189e0ac64f40acaf114488e3b46a19ad5dff1479b81fc56e8d5e471ab3',
        'b4e702d815cf2f63b7495b21333bfb7ff4b1c17c8cbd534e3cabdc118e6e632e',
        'ca2a8cfbbbc606bec7ae71fbd76e0d06c349920d4525252252a628f8cb4059f4',
        'f73071a7e90f2ebdcffbb15aa35cdb1f0ce02508464f2c906584ecd9508bed1d',
        '7b38548a190954c6dd27be5397b8c731a2c7ccecf6a606994ff490d3330afd91',
        '983dae825a0410fa02a5eeb15b477bcbc6afc6bbb2696829bdcb8b2e1d2ee992',
        '7f568af70e446e7e7fcfb62847dfe43a42bb69b93d71bc5ec02a23af28571e0c',
        '013e239f956751f1ecdbd702a745231cc85bc81e0ab3f3849bd24435713eeb4b',
        'f1db36c8d465ccf500dab7447fa653f9c23c52da50844f4933f3b52d0b5007df',
        '42160989b788e3714939fdc88bdf13cc57355731a8d060ecf2a8d59c2e67867c',
        '6c5314d49430721668ea72cc86af374b014ea803bc83c2e859003877d70af66a',
        '47d50dccb4308023c768bacfd006861a42a7823ce0e538ab00c79bd7d1d1d3e9',
        '1ab022b255e9e25a479b24a08dcf6f951a82b7965429d79eb01d962d4867aef4',
        '2e5b5adc8d22cb80c8b9156a40e7c728c23c3d0f8c89ad9b1d9c267e4b413146',
        'e83b1f1e0b55efced1b02316118984893ce3530d4a71298cdc67080f2c5588fd',
        '8388300b1965c584dabae5fd55a7d99965bd891d6cc3298c92af423c950561c9',
        '84ad08e0509e59e5a58115295ec9ec2e4c386544fe225165330ab8aa10982bad',
        '70347ac59ffb43af20e389a510a4e66ad9f48fc9f285313a8c92e6ce87027adb',
        'c0fd3ca4e84ad914dda03aedc1061bcdc93e05aef69c56e62f92891f922bd1de',
        '8453fd2d77ddc1022c82aaa7c4de0ea345610e82966d73b94d3b8fcbdfb0588e',
        '5c24bd3bcd6169023ca113875ba3467db054626b2f6b66ce723e04dff8798b05',
        '167c472d8108885200824141277f2db7a21df751d249a0863ba57fb8c3df88dd',
        'dfaa28d7b659c2a35e75f300c3b25781066937c74354a4c39f93a573cd52000d',
        '9e0d542a7ee00415e653fca0ca94689bde1bc87e8c6507aa19e748d5e3058659',
        '4847febdaebe62a32286b9afec65b97f423c4f4e84dacddaba66dc705660220a',
        '9bcc47d45a25087045fd40e2a17c8902b4ec42fa16e2baaca88ebecaa13ef90b',
        '6813530613924e649086d325bd914f143b3e8b56d7eb7f15c4f9fa7aa3e2483b',
        'fc5905a8b83568313154de03e9f76063a693443565e0b8b9673e5c45326aa76e',
        '05468e2c063c625b60851a66293e629f4d3eff44ed33860632f65e0cb300ddf0',
        '4a920112c4d16d8fbd3fe676e6e64b9763c1dc1bc1f02eac3ecb242cd3087920',
        '0fc1339a4d607274ef0b246dbada63cb50958ed353c992245beaa8cf98cbc3f7',
        'd5cbf31521a7a565c331c7963d9e2462886c186c294907c225d369a5cfc4ac97',
        '6601f3b3c0accf1d89d28731b7634bc6023358caa3dab2908537a4fd91e22527',
        'd6c389f5dddd2a7c6b3e5af17b796f7fc7396255ca616f32353a214109ffefeb',
        'c0b9959a15ec5897cb1c6805b103e3196e5778b91b9c91b6ce7bda802b4b5993',
        'f9b4f5dd138eeb81487be07a3245a3ff8bc39022e5cd77b2830e4ac2246a420e',
        '62631add6b2c223499bc8634809a5e7d8a6420f019d07165912ed51f16a3f472',
        '3f197bae413332d07c2d6bdf6969bec06036ac4f743e4b6538997cd2c5e6752a',
        '94f7758bcf2b7a320c29aee6d3e78cc7aff42d441976bce3fa30456df7bbb339',
        '905ebfbe941fc0460a4adf7883f1bc8a9fde0ac12defebdf5de7fdc47a50f251',
        'd59bd91d5c00567a563860f876e39836aac56de09ddef68b5e34cdc393922bb8',
        '10844cb6d9b4964a8582929c2527b375e9a9be914e3fe22e67009b668c9e311a',
        'ae62c84905088de9f6aad0ac28d51e9da848ecddd65d91a9a76294cb41e3cc85',
        'b47f0a57103d20dc8fb00bf45f6afbe6179bdef3ac6aba894feb8448676c8a7a',
        '2e5de29f23ec79f9f15e654dda5e991060eb22b6c535142778ae54ee7acebbaa',
        '8955dcfa30918892239a861dd3e974cf5aa98823957c35f4c34a13bb8f7c79d5',
        '487d38e97ccdae9de52348d7f95871b63b8462b477cb67d0404c88a37a71988e',
        '32ba91417657e0db16effe643c5642ae1eee0289076bd1832b85df8d2ebc62f1',
        'e77c3ff33735b2ee6521bf7ca2ad3597acd939338aaf02f5d2b43465eb24e9c4',
        '4aabeda61ef8c237d2270baa04db993478600fe9de10d3703a10e012b3fe718a',
        'eac4153f882fa15d801c5b0f93d353c79acf7a2511263545e7f34cccdd59cd39',
        '508561b1291398562b2ea6525163dd2b8410008c13d64152c4cf9fc488bc5ae6',
        'b30724190b7d13897997515b331170b875dbe1fa1ab06aa8298baf956f29a1e6',
        '3c5c9a872b3e060809859b15e3e82c353ee3da6dbaad0e65974c1f4d7282e0a5',
        '44129e5f8e219ec7e9f1c5c285498b75aa1007e2451c73d07b66e68f9dd798fe',
        '4b35fc0f969986f7e019827c63501fb5f7e66f1be151c07958c4f8f73d9cca77',
        '1e34e5ffb1d6803ff910d1ef0c8e272f6eeb8f018a8dc2cda86e336d670e7cd3',
        '177c11acc07e75b55f9f1af3feb98c49cc8b6e0fe125e74b5474f5ffd744989f',
        '12077cce3adc343f28ad444ae36168c02333f82c462e606721d25abf93c4549e',
        'd66f1793c21f95c68f326c4b406e0dc46736b33d7e6ff21149d16318dfd6076d',
        'c15ba9e7600e56dc91e55a2d0f6e9e1e99f7d1ef43a93779dc1b73f371741628',
        '65f2181899c3c8a994f8e711783bcdfb564e7ba385b4cac95f86d919c41d9b0b',
        'e279af2a9ef3ca95c75e4cefe596e014f9bc3e5d0e51041acb31a7b8ece3a628',
        'c653dcc6cd557642f1d110b2be1c74f7e38984dba6585b12cfb6e6f2df215f15',
        'bed201eba9ec767c1535d5433bb3ef8045176ecc4da20365bafae55c108ed295',
        '719353ed904438c7e148cb9650a7a1cf714b83d6963d28b0dd5269c5775b1213',
        'cbedccd739711bb7eda0ea5b6b0648b6507218e1bb948bd2ad28b1abc375df10',
        '0b37e6854d8196ce0a0aa575733763d6452f122ae18cfc55f50559b81359d644',
        '3a86270397a53d3a7f103956286231197826f38d878ca65e36061b986257bf3e',
        'e8000515bc14e0f2734d196e35fb3d2e6cc64e01be96994d5af0174b968f1f1a',
        'e96a6421de215a723e3596e888e4560b891c44d8ef3a91794ae03d071a726a7a',
        'b0a5e8424e9f78dcec54806ddcbeac7d00393ae11a9879d8aa45f780fe1f95b2',
        '51041857aea8bf7f1ecc6cec3d00904718aecdd1aa155b36ee9851b60f5d77b5',
        '7c524a01da68a30b9a2865f434edac9efdc11125a83418b791e112d1959cf90f',
        '3c8b59f40736144f45625a5f5135948e34fe0cebdd0aaeda79a22b2641af7cb7',
        '279f5d48b50632b93eef4ef731890aad7343c455311d089b12e56257ffa708a9',
        '5109d905fadcad7f78beaec11ad53e1f264db2c9381588062d22c845cd728da3',
        '5dcc93bb82facf9947d4d2bfc9cb7843c7595813b83a8bc61eb402ceeb9f55f1',
        '6b7811e74f7a97901111fb56f94fdd1494c0dad9fcb87236d6a67af2eddda03c',
        'd057b133b357238de42d91d377e1d6d9ec772945579e12fba3d790f6c4558d02',
        'd198e97c6d66c3c1e8f8ae8cbfffcdfc1a35a71a210aeed960fb7a9549f4f9f0',
        '44d3a62d235a8321685e11cd90c817e94f503e3b425f048ec51a8dd6c22d6cee',
        '904b2020a30abf4faa24ec833d8016ad8c022702fc599dc6483bacad5030c12e',
        'eb1b6d6f0c1e0a29ce9a40433a3391b6205588e18ed14c948c768e6185199ed0',
        '9ab6abca46a5027de90ade89890328b7185b52d423718637a997391dc8a34a2f',
    ];
    public static function slot() {
        if (!defined('BP2_RESEARCH') || BP2_RESEARCH !== true
            || !defined('BP2_MARKETING') || BP2_MARKETING !== true
            || !defined('BP2_ROLLING') || BP2_ROLLING !== true
            || !defined('BP2_SEARCH') || BP2_SEARCH !== true
            || wp_get_environment_type() !== 'production') return false;
        $url = parse_url(home_url());
        if (($url['scheme']??'') !== 'https') return false;
        $host = preg_replace('/^www\./','',strtolower($url['host']??''));
        if(class_exists('BP2_Fleet_Research',false) && BP2_Fleet_Research::$policy)
            return BP2_Fleet_Research::active()?BP2_Fleet_Research::$policy['slot']:false;
        return array_search(hash('sha256',$host),self::ROSTER,true);
    }
    public static function window($slot,$now) {
        $day = intdiv($now,86400);
        $offset = ($slot%28 - ($day-20806)%28 + 28)%28;
        $start = ($day+$offset)*86400 + (6+4*intdiv($slot,28))*3600;
        return $now >= $start+14400 ? $start+28*86400 : $start;
    }
    public static function schedule() {
        if (wp_next_scheduled(self::HOOK)) return;
        $slot = self::slot();
        if ($slot===false) return;
        $now=time();
        $start=self::window($slot,$now);
        if ((get_option(self::STATE,[])['window']??0) >= $start || $now+60 >= $start+14400)
            $start+=28*86400;
        wp_schedule_single_event(max($now+60,$start),self::HOOK);
    }
    private static function claim($start) {
        global $wpdb;
        // Atomic even with concurrent cron runners and persistent object caching.
        $key='bp2_claim_'.$start;
        $ok=$wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,'1','no')",$key));
        if ($ok!==1) return false;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name=%s",'bp2_claim_'.($start-28*86400)));
        return true;
    }
    public static function run() {
        if (!wp_doing_cron()) return;
        $slot=self::slot();
        if ($slot===false) return;
        $now=time();
        $start=self::window($slot,$now);
        if ($now<$start || !self::claim($start)) { self::schedule(); return; }
        $state=['window'=>$start,'started'=>$now,'status'=>'started'];
        update_option(self::STATE,$state,false);
        self::schedule();
        try {
            require_once dirname(__DIR__).'/functions-chron-analytics.php';
            $state['status']='pairing or configuration unavailable';
            if (bp2_rolling_collection_enabled() && BP2_Marketing::search_enabled()) {
                if (class_exists('BP2_Fleet_Research',false) && BP2_Fleet_Research::active()){
                    $state['status']=BP2_Fleet_Research::startCycle(true);
                    $state['finished']=time();
                    update_option(self::STATE,$state,false);
                    return;
                }
                if (class_exists('BP2_Pages',false)) BP2_Pages::start($start);
                $state['status']=BP2_Search::collect(true) ?: 'unavailable';
            }
        } catch (Throwable $e) { $state['status']='failed'; }
        $state['finished']=time();
        update_option(self::STATE,$state,false);
    }
    public static function notice() {
        if (!current_user_can('manage_options') || !in_array(get_current_screen()->id??'',['dashboard','dashboard_page_bp-analytics'],true)) return;
        $slot=self::slot();
        $next=wp_next_scheduled(self::HOOK);
        $s=get_option(self::STATE,[]);
        $msg=$slot===false?'Inactive or outside roster':($next?'Scheduled '.gmdate('Y-m-d H:i',$next).' UTC':'No event scheduled');
        if (isset($s['started'])) {
            $status=$s['status'];
            if ($status==='started' && time()-$s['started']>600) $status='completion unconfirmed';
            $msg.=' | Last attempt '.gmdate('Y-m-d H:i',$s['started']).' UTC | '.$status;
        }
        echo '<div class="notice notice-info"><p>Search research &middot; '.esc_html($msg).'</p></div>';
    }
}
add_action('init',['BP2_Research','schedule']);
add_action(BP2_Research::HOOK,['BP2_Research','run']);
add_action('admin_notices',['BP2_Research','notice']);

if (is_file(__DIR__.'/includes-bp2-research-manager.php')) require_once __DIR__.'/includes-bp2-research-manager.php';
