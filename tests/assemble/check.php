<?php
define('ABSPATH', '/');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);
function check($ok, $why) { if (!$ok) { fwrite(STDERR,$why."\n"); exit(1); } }
function add_filter(...$args) {}
function add_action(...$args) {}
function do_action(...$args) {}
function is_wp_error($x) { return $x instanceof WP_Error; }
class WP_Error { public function __construct(public $code, public $message, public $data) {} }
class WP_REST_Request {
    public function get_url_params() { return ['format'=>'standard', 'card'=>'BAD_ID', 'base'=>'top']; }
}
function get_option($key, $default=false) {
    check(!str_contains($key,'BAD_ID'), 'Reject unknown cards before reading any dynamic option');
    return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $data, $autoload) { if (get_option($key)===$data) return false; check(!$autoload,'Do not autoload snapshots');$GLOBALS['options'][$key]=$data;return true; }
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key,$data,$ttl) { $GLOBALS['cache'][$key]=$data;return true; }
function delete_transient($key) { unset($GLOBALS['cache'][$key]); }
function wp_using_ext_object_cache() { return false; }
function wp_strip_all_tags($v, $breaks=false) { return strip_tags($v); }
function wp_clear_scheduled_hook($hook) { $GLOBALS['cleared']=$hook; }
function rocket_clean_files($urls) { $GLOBALS['purged'][]=$urls; }
function wp_parse_url($url,$part=-1) { return parse_url($url,$part); }
function home_url($path='') { return 'https://'.($GLOBALS['host'] ?? 'hs-manacost.ru').$path; }
function __($s, $domain) { return $s; }
require __DIR__.'/sample.php';
class Manacost_Koloda_API {
    public static function get($path, $query, $keep=300) {
        $GLOBALS['calls'][]=$query;
        $data=assemble_sample($path, $query);
        if (isset($GLOBALS['mutate'])) { ($GLOBALS['mutate'])($data,$query); }
        return ['stale'=>false,'data'=>$data];
    }
}
$file=dirname(__DIR__,2).'/wordpress/mu-plugins/hs-assemble.php';
check(is_file($file),'The site has no Assemble importer');
require $file;
check(empty($calls),'Loading a plugin must not issue HTTP');
$mutate=static function (&$v,$q) {
    $v['meta']['stale']=true;
    if (isset($q['card'])) $v['data']['stats']['stale']=true;
};
HS_Assemble_Sync::run();
check(!empty(HS_Assemble_Sync::stored('standard','BE_044')['stale']), 'On first import retain a dated, usable provider snapshot');
unset($mutate);
$GLOBALS['purged']=[];
HS_Assemble_Sync::run();
$catalog=HS_Assemble_Sync::catalog('standard');
$missing=HS_Assemble_Rest::read(new WP_REST_Request());
check($missing instanceof WP_Error && $missing->data['status']===404, 'Unknown selection should be 404');
check(count($catalog)===3 && count(HS_Assemble_Sync::catalog('wild'))===3,'Import both formats');
check(HS_Assemble_Render::indexable(), 'The populated primary catalogue is indexable');
foreach (['hs-manacost.com','test.hs-manacost.ru'] as $host) {
    check(!HS_Assemble_Render::indexable(), 'Only the primary catalogue may be indexed');
}
unset($host);
$options['blog_public']='0';
check(!HS_Assemble_Render::indexable(), 'A closed site must keep its noindex header even with statistics');
unset($options['blog_public']);
foreach (['base'=>'69621', 'format'=>'wild', 'card'=>['BE_044']] as $key=>$value) {
    $_GET[$key]=$value;
    check(!HS_Assemble_Render::indexable(), 'Keep selection URLs out of the index, including '.$key);
    unset($_GET[$key]);
}
// IndexPilot resolves virtual pages to the home node and stores graph entries by @id.
class WP_Query {
    public function is_main_query() { return true; }
    public function is_404() { return false; }
    public function get($key) { return $key === 'hs_assemble'; }
}
function assemble_graph($includePage = true) {
    $home = home_url('/');
    $graph = new class {
        public array $nodes = [];
        public function add(array $node) { $this->nodes[$node['@id']] = $node; }
        public function nodes() { return array_values($this->nodes); }
    };
    $graph->add(['@id'=>$home.'#website', '@type'=>'WebSite', 'url'=>$home]);
    if ($includePage) $graph->add(['@id'=>$home.'#webpage', '@type'=>'WebPage', 'url'=>$home]);
    HS_Assemble_Seo::schema_graph($graph);
    return $graph->nodes;
}
check(count(assemble_graph()) === 2, 'Other routes must keep their graph');
$wp_query = new WP_Query();
$canonical = 'https://hs-manacost.ru/standard/assemble/';
$graph = assemble_graph();
$page = $graph[home_url('/').'#webpage'];
check($page['url'] === $canonical && $page['@type'] === 'CollectionPage', 'Mark the catalogue as a collection');
check($graph[home_url('/').'#website']['url'] === home_url('/'), 'Preserve the site node');
check($page['name'] === HS_Assemble_Seo::title('') && $page['description'] === HS_Assemble_Seo::description(''), 'Page metadata agrees with schema');
$crumbs = $graph[$page['breadcrumb']['@id']];
check($crumbs['@type'] === 'BreadcrumbList' && array_column($crumbs['itemListElement'],'name') === ['Главная','Колоды','Сборка'], 'Match the visible trail');
check(array_column($crumbs['itemListElement'],'position') === [1,2,3] && array_column($crumbs['itemListElement'],'item') === ['https://hs-manacost.ru/', 'https://hs-manacost.ru/hearthstone-top-decks/', $canonical], 'Canonical breadcrumb URLs');
$banner = $graph[$page['primaryImageOfPage']['@id']];
check($banner['@type'] === 'ImageObject' && $banner['url'] === HS_Assemble_Seo::social([])['og:image'] && $banner['width'] === 1400 && $banner['height'] === 467, 'Use the actual banner for the page image');
$list = $graph[$page['mainEntity']['@id']];
check($list['@type'] === 'ItemList' && $list['numberOfItems'] === 3 && array_column($list['itemListElement'],'name') === array_column($catalog,'name'), 'Catalogue order and names match the visible cards');
$missingPage = assemble_graph(false);
check(($missingPage[$canonical.'#webpage']['@type'] ?? '') === 'CollectionPage', 'A virtual catalogue needs its own page node when only the site is present');
check(count($graph) === 5 && count($missingPage) === 5, 'One page, one breadcrumb trail, one image and one card list alongside the site');
$options['hs_assemble_index']['standard']['BE_044']['count'] = 0;
check(array_column(assemble_graph()[$list['@id']]['itemListElement'],'name') === ['Радж','Непроглядные глубины'], 'Never advertise unavailable cards');
$options['hs_assemble_index']['standard'] = [];
check(!isset(assemble_graph()[$list['@id']]), 'Empty catalogue has no card list');
$options['hs_assemble_index']['standard'] = $catalog;
$_GET['format'] = 'wild';
check(!isset(assemble_graph()[$list['@id']]), 'Filtered views must not advertise the standard catalogue');
unset($_GET['format']);
foreach (['hs-manacost.com','test.hs-manacost.ru'] as $host) {
    $alternate = assemble_graph();
    check(count($alternate) === 2 && $alternate[home_url('/').'#webpage']['url'] === $canonical, 'Only the primary catalogue adds linked entities');
}
unset($host, $wp_query);
$top=HS_Assemble_Sync::stored('standard','BE_044');
check(($top['sourceText'] ?? '')==='Боевой клич: собирает существо за (4).','Show the actual plain Russian ability of the played card');
check(($top['donors'][0]['offer'] ?? null)===36.7 && $top['donors'][0]['win']===69.5 && $top['donors'][0]['pick']===87.2, 'Keep card-level offer, win and pick rates separate from the two individual choices');
check(array_key_exists('offer',$top['donors'][2]) && $top['donors'][2]['offer']===null,'Never invent an offer rate for an unobserved card');
check($top['base']===121051 && count($top['bases'])===2,'Bind the top to the actual base');
check($top['donors'][0]['options'][0]['win']===69.5 && $top['donors'][2]['options'][0]['win']===null,'Never invent statistics for the extra pool');
check(count($purged)===1 && in_array('https://hs-manacost.com/standard/assemble/',$purged[0],true),'Purge both hosts once');
// Slow requests must not always favour the same cards. Rotation never changes the menu order.
$refresh = new ReflectionMethod(HS_Assemble_Sync::class, 'refresh');
foreach (['standard','wild'] as $format) {
    $stats=['updated'=>0,'failed'=>0];
    $first=[];
    foreach ([0,1,2] as $hour) {
        $n=count($calls);
        $ordered=$refresh->invokeArgs(null,[$format, &$stats, time()+10, $hour]);
        check(array_keys($ordered)===array_keys($catalog),'Display order changed with the import schedule');
        $first[]=$calls[$n+1]['card'];
    }
    check(count(array_unique($first))===3,'Give every card the first request on successive hours');
    $n=count($calls);
    $last=$refresh->invokeArgs(null,[$format, &$stats, time()-10, 4]);
    check($last===HS_Assemble_Sync::catalog($format) && count($calls)===$n+1,'Stop detail requests at the deadline and keep the last data');
}
// The line under the title holds for both formats, whichever is open, and says when the data are old.
require_once dirname(__DIR__,2).'/wordpress/mu-plugins/hs-manacost-category-archive/view.php';
require_once dirname(__DIR__,2).'/wordpress/mu-plugins/common-virtual-page/masthead.php';
if (!function_exists('wp_date')) { function wp_date($format,$time) { return gmdate('d.m.Y H:i',$time); } }
$carried = new ReflectionMethod(HS_Assemble_Render::class, 'carried');
foreach (['Размораживание'=>'Размо|ражи|вание', 'Внимательный хранитель'=>'Вни|матель|ный хранитель', 'Непроглядные глубины'=>'Непрог|лядные глубины', 'РЕ-3-ВЕР'=>'РЕ-3-ВЕР', 'Скульптура'=>'Скульптура'] as $name=>$parts) {
    check($carried->invoke(null, $name)===str_replace('|', "\u{AD}", $parts), 'Only a long word may be carried over: '.$name.' '.str_replace("\u{AD}", '|', $carried->invoke(null, $name)));
}
$facts = new ReflectionMethod(HS_Assemble_Render::class, 'facts');
$kept = $options['hs_assemble_index'];
$line = $facts->invoke(null);
check(array_slice($line,0,2)===['3 карты в Стандарте','3 карты в Вольном'] && $line[2]['before']==='обновлено ' && $line[2]['time']===$top['time'], 'Card counts of both formats and the time of the data: '.json_encode($line,JSON_UNESCAPED_UNICODE));
foreach (array_keys($kept['standard']) as $id) $options['hs_assemble_index']['standard'][$id]['time'] -= 600;
check($facts->invoke(null)[2]['time']===$top['time']-600, 'The older time of the two formats is true for both');
foreach (array_keys($kept['standard']) as $id) $options['hs_assemble_index']['standard'][$id]['time'] = time() - 3 * DAY_IN_SECONDS;
check($facts->invoke(null)[2]['before']==='устаревшие данные от ', 'Old data are called old');
foreach (array_keys($kept['standard']) as $id) unset($options['hs_assemble_index']['standard'][$id]['time'], $options['hs_assemble_index']['wild'][$id]['time']);
check(count($facts->invoke(null))===2, 'An index stored before this version has no date to show');
$options['hs_assemble_index'] = ['standard'=>$kept['standard'], 'wild'=>[]];
check(count($facts->invoke(null))===2 && $facts->invoke(null)[0]==='3 карты в Стандарте', 'An empty format is not counted');
$options['hs_assemble_index'] = $kept;
$saved=$options;
HS_Assemble_Sync::run();
check(count($purged)===1,'Duplicate import is idempotent');
foreach ([
    static function (&$v,$q) { if (isset($q['card'])) { $v['data']['bases']=[]; $v['data']['stats']['unresolved_rows']=1029; $v['data']['summary']['bases_total']=0; $v['meta']['count']=0; } },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['format']='arena'; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['donors'][0]['options'][1]['half']='effect'; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['donors'][0]['options'][0]['win_rate']=101; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['donors'][0]['win_rate']=101; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['donors'][0]['win_rate']=null; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['donors'][0]['pick_rate']=-1; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['donors'][0]['offer_rate']=101; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['offer_rate']=101; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['win_rate']=-1; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['summary']['win_rate']=101; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['bases'][0]['donor_pool'][2]['options'][1]['text']=null; },
    static function (&$v,$q) { if (isset($q['card'])) $v['data']['stats']['as_of']='2025-01-01T00:00:00Z'; },
    static function (&$v,$q) { $v['meta']['stale']=true; },
    static function (&$v,$q) { if (!isset($q['card'])) array_pop($v['data']); },
] as $mutate) {
    HS_Assemble_Sync::run();
    check($saved===$options && count($purged)===1,'A stale, incomplete or malformed snapshot replaced good data');
}
unset($mutate);
$zero=assemble_sample('/v1/hsreplay/assemble',['format'=>'standard','card'=>'BE_044','base'=>'top']);
$unpicked=&$zero['data']['bases'][0]['donors'][0];
$unpicked['win_rate']=null;
foreach ($unpicked['options'] as &$option) {
    $option['picks']=0;
    $option['win_rate']=null;
}
unset($option);
check(HS_Assemble_Data::detail($zero,'standard','BE_044','top')!==null,'An offered card can have zero picks and no win rate');
$unpicked['options'][0]['win_rate']=101;
check(HS_Assemble_Data::detail($zero,'standard','BE_044','top')===null,'Reject out-of-range values even with zero picks');
require_once __DIR__ . '/../../wordpress/mu-plugins/common-card-data/renders.php';
$shown = HS_Assemble_Render::pictures(array('id' => 'BE_087', 'bases' => array(array('id' => 'BE_044')), 'donors' => array(array('id' => 'ZZZ_404'))));
check(str_starts_with($shown['bases'][0]['img'], 'https://api.hs-manacost.ru/v1/renders/BE_044/normal_512.webp?v=') && str_contains($shown['img'], '/BE_087/normal_512.webp?v=') && '' === $shown['donors'][0]['img'], 'Cards get our picture; the script takes the spare one for the rest');
$n=count($calls);
check(HS_Assemble_Sync::selection('standard','BE_044','123')===null && count($calls)===$n,'Do not proxy unknown bases');
check(HS_Assemble_Sync::selection('standard','BE_044','69621')['base']===69621,'Get donors for the other base');
HS_Assemble_Sync::selection('standard','BE_044','69621');
check(count($calls)===$n+1,'Second request reuses the saved result');
$key = 'hs_assemble_standard_BE_044_69621';
$cache[$key]['time'] -= HOUR_IN_SECONDS;
$mutate = static function (&$packet) { $packet['data']['bases'] = []; };
$fallback = HS_Assemble_Sync::selection('standard','BE_044','69621');
check(!empty($fallback['stale']) && $fallback['time']===$cache[$key]['time'], 'An older cached branch must be reported as archived after a failed fetch');
check(!$cache[$key]['stale'], 'Do not change the stored snapshot when serving a stale fallback');
unset($mutate);
check(!HS_Assemble_Sync::selection('standard','BE_044','69621')['stale'], 'Successful fetch must clear the archive label');

// A shorter but otherwise valid catalogue with a replacement must not grow the index.
$mutate = static function (&$packet,$args) {
    if (isset($args['card'])) return;
    $packet['data'] = array_slice($packet['data'], 0, 2);
    $packet['meta']['count'] = 2;
};
$extra = $catalog['BE_004'];
$extra['id'] = 'BE_099';
$options['hs_assemble_index']['standard'] = ['BE_099'=>$extra, 'BE_044'=>$catalog['BE_044'], 'BE_087'=>$catalog['BE_087']];
$stats=['updated'=>0,'failed'=>0];
$short = $refresh->invokeArgs(null,['standard', &$stats, time()+10, 0]);
check(array_keys($short)===['BE_004','BE_044','BE_099'], 'A shorter catalogue with a replacement must not grow the stored index');
unset($mutate);
$before_disable = count($calls);
$options['hs_assemble_disabled']=1;
HS_Assemble_Sync::run();
check($cleared==='hs_assemble_sync' && count($calls)===$before_disable, 'Disable switch stops import');
echo "PASS\n";
