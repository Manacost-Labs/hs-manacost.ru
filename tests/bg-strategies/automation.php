<?php
// Only the WordPress and network boundaries are stubbed.
require __DIR__ . '/sync.php';
require_once dirname(__DIR__,2).'/wordpress/mu-plugins/hs-bg-games/render.php';
require_once dirname(__DIR__,2).'/wordpress/mu-plugins/hs-bg-timewarp/page.php';
use Manacost\BGStrategies\Automation;
use Manacost\BGStrategies\Library;
use function Manacost\BGStrategies\embed_strategy;
function plugin_dir_url($file) { return 'https://example.test/'; }
function esc_html($s) { return htmlspecialchars($s); }
function esc_attr($s) { return htmlspecialchars($s); }
function esc_url($s) { return $s; }
function wp_safe_remote_get($url,$args) {
    $GLOBALS['fetch_image'] = $url;
    return ['status'=>404,'body'=>''];
}
use Manacost\BGStrategies\Sources;
use Manacost\BGStrategies\Writer;

define('HOUR_IN_SECONDS', 3600);
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function wp_remote_retrieve_response_code($r) { return $r['status']; }
function wp_remote_retrieve_header($r,$k) { return '3600'; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_safe_remote_post($url, $args) {
    global $requests, $answer, $status;
    expect($url === 'https://openrouter.ai/api/v1/chat/completions' && $args['redirection'] === 0, 'Fixed endpoint');
    $requests[] = json_decode($args['body'], true);
    return ['status'=>$status,'body'=>json_encode(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(array_shift($answer))]]]])];
}
foreach ([
    'hs-95'=>[['BG35_881','BG35_883','BG_LOE_077','BG28_707'],'1ffc9c23'],
    'fs-neutral-eclectic-musician'=>[['BG37_318','BG26_ICC_901'],'a83b7bbb'],
] as $slug=>[$ids,$game]) {
    $source = ['sources'=>['fs'=>['ids'=>$ids]]];
    $pool = $catalog['cards'] + ['BG35_881'=>[]];
    $games = Manacost\BGStrategies\Examples::recorded($slug,$source,$pool,[]);
    expect(($games[0]['code'] ?? '') === $game, 'Real board for '.$slug);
    unset($pool[$games[0]['members'][0]['k']]);
    expect(!Manacost\BGStrategies\Examples::recorded($slug,$source,$pool,[]), 'Never show incomplete boards');
}
$base = $catalog['rows']['murloc-hand'];
$hs = ['comp_id'=>991,'name'=>'Мурлоки','source'=>'hsreplay','tier'=>'A','difficulty'=>'Easy',
    'main_cards'=>array_map(fn($id)=>['card_id'=>$id],$base['sources']['hs']['ids'])];
$fs = ['compId'=>"beast_goldrinn's_blessing",'difficulty'=>'Medium','powerLevel'=>'B','cards'=>[
    ['cardId'=>'BG37_022','status'=>'ADDON'],['cardId'=>'BG37_022','status'=>'CORE'],['cardId'=>'BG22_403','status'=>'CORE']]];
$feeds = Sources::parse([$hs],[$fs]);
expect($feeds['fs']["beast_goldrinn's_blessing"]['extra']===[], 'Core wins over addon');
expect(!Sources::parse([array_merge($hs,['main_cards'=>[['card_id'=>'../file']]])],[])['hs'], 'Invalid card');
expect(isset($feeds['hs'][991]), 'Discovery');

$variants = Sources::parse([], [['compId'=>'murloc_test']+$fs,['compId'=>'murloc-test']+$fs]);
$separate = Sources::candidates([], $variants, $catalog['cards']);
expect(count($separate)===2, 'Similar Firestone IDs keep distinct URLs');
$naga = Sources::candidates([],Sources::parse([['name'=>'Наги']+$hs],[]),$catalog['cards']);
expect($naga['hs-991']['game']==='naga', 'Support tribes not yet in the bundled list');
$undead = $catalog['rows']['undead-attack'];
$pool = $catalog['cards'];
unset($pool['BG33_825']);
$remaining = array_diff($undead['sources']['hs']['ids'],['BG33_825']);
$current = Sources::parse([['comp_id'=>3,'main_cards'=>array_map(fn($id)=>['card_id'=>$id],$remaining)]+$hs],[]);
$single = Sources::candidates($catalog['rows'],$current,$pool)['undead-attack'];
expect(array_keys($single['sources'])===['hs'] && Manacost\BGStrategies\Library::facts($single,$pool), 'Retired secondary provider cannot block a current composition');
$extra = array_map(fn($id)=>['card_id'=>$id],array_slice(array_diff(array_keys($pool),$base['sources']['hs']['ids']),0,6));
$roles = fn($extra)=>Sources::candidates([],Sources::parse([['additional_cards'=>$extra]+$hs],[]),$pool)['hs-991']['sources']['hs']['extra'];
expect(count($roles($extra))===4 && $roles($extra)===$roles(array_reverse($extra)), 'Stable selection from more than four supports');
$updated = $base;
$updated['sources']['hs']['ids'] = array_reverse($updated['sources']['hs']['ids']);
expect(Manacost\BGStrategies\Examples::boards($updated,$catalog['cards'],$base)===$base['boards'], 'Preserve the gallery for unchanged core cards');
foreach (['atk','hp','text'] as $required) {
    $incomplete = $catalog['cards'];
    unset($incomplete[$hs['main_cards'][0]['card_id']][$required]);
    expect(!Manacost\BGStrategies\Library::facts($base,$incomplete),'Do not invent missing card data');
}
$requests = [];
$status = '200';
$cards = $catalog['cards'];
$copy = array_intersect_key($base, Writer::FIELDS);
$copy['title'] = 'Мурлоки с двойным боевым кличем';
$answer = [$copy,['valid'=>true,'reason'=>'']];
$input = Sources::parse([array_merge($hs,['comp_id'=>110, 'main_cards'=>array_reverse($hs['main_cards'])])],[]);
Automation::process($input, $cards, ['patch'=>'37.2.3'], 'fixture');
expect(!$requests && get_option(Automation::STATUS)['result']==='current','No billing for reorder, rating, or patch alone');
expect(!Writer::validate(['plan'=>'<script>alert(1)</script>']+$copy), 'No markup');
expect(!Writer::validate(['desc'=>$copy['tip']]+$copy), 'No repeated text');
expect(!Writer::validate(['title'=>'Смотрите https://example.com/']+$copy), 'No links');
$changed = $cards;
$changed['BG37_022']['text'] = 'После розыгрыша четырёх существ вы получаете заклинание.';
$options[Automation::MANUAL] = ['murloc-hand'=>$copy];
Automation::process($input, $changed, [], 'fixture');
expect(!$requests && Automation::apply($catalog)['rows']['murloc-hand']['title']===$copy['title'],'Pinned text wins');
unset($options[Automation::MANUAL]);
$answer = [$copy,['valid'=>false,'reason'=>'Ошибка эффекта']];
Automation::process($input, $changed, [], 'fixture');
expect(count($requests)===2 && get_option(Automation::STATUS)['result']==='deferred','Card change rechecked');
expect(Automation::apply($catalog)['rows']===$catalog['rows'],'Rejected cannot change catalog');
Automation::process($input, $changed, get_option(Automation::STATUS), 'fixture');
expect(count($requests)===2, 'Same revision delayed');
$retry = get_option(Automation::STATUS);
$version = array_key_first($retry['retry']);
$retry['retry'][$version]['attempts']=3;
$retry['retry'][$version]['at']=0;
Automation::process($input, $changed, $retry, 'fixture');
expect(count($requests)===2, 'Dead letter after three drafts');
Automation::process(['hs'=>[], 'fs'=>[]], $changed, $retry, 'fixture');
Automation::process($input, $cards, get_option(Automation::STATUS), 'fixture');
Automation::process($input, $changed, get_option(Automation::STATUS), 'fixture');
expect(count($requests)===2, 'A temporary disappearance must not reset attempt limits');
Automation::process($input, $changed, ['day'=>gmdate('Y-m-d'),'count'=>8], 'fixture');
expect(count($requests)===2 && get_option(Automation::STATUS)['result']==='limit', 'Daily cap');
$answer = [$copy,['valid'=>true,'reason'=>'']];
$new = Sources::parse([$hs],[]);
Automation::process($new, $cards, [], 'fixture');
$added = Automation::apply($catalog);
expect(count($added['rows'])===23 && $added['rows']['hs-991']['title']===$copy['title'], 'New guide published');
expect($added['rows']['hs-991']['boards'][0]['members'][0]['k']==='BG37_022', 'Example from real cards');
expect(!in_array($added['rows']['hs-991']['portrait'],array_column($catalog['rows'],'portrait'),true),'Unique cover');
expect(count($requests)===4 && !str_contains(json_encode($requests), '90551969'), 'No replay IDs in prompts');
Automation::process($new, $cards, get_option(Automation::STATUS), 'fixture');
expect(count($requests)===4, 'Published hash reused');
$answer = [$copy];
Writer::draft('fixture','Мурлоки',[['ids','Первая'],['ids','Вторая'],['extra','Третья']]);
expect(str_contains(end($requests)['messages'][1]['content'],'Третья'),'Small core receives support cards');
$answer = [array_intersect_key($undead,Writer::FIELDS),['valid'=>true,'reason'=>'']];
Automation::process($current, $pool, [], 'fixture');
expect(get_option(Automation::STATUS)['result']==='published','Current source published');
(new ReflectionProperty(HS_BG_Strategies::class,'catalog'))->setValue(null,null);
$embed = embed_strategy(['id'=>'undead-attack','source'=>'fs']);
expect(str_contains($embed,'HSReplay') && !str_contains($embed,'?source=fs'), 'Old article follows the remaining source');
expect(embed_strategy(['id'=>'undead-attack','source'=>'bad'])==='', 'Invalid provider stays invalid');
$snapshot = new ReflectionProperty(HS_BG_Strategies::class,'catalog');
$broken = HS_BG_Strategies::catalog();
$murloc = $broken['rows']['murloc-hand']['sources']['hs']['ids'];
$broken['tiers'] = array_diff_key($broken['tiers'], [$broken['cards'][$murloc[0]]['tier'] => true]);
$snapshot->setValue(null,$broken);
$embed = embed_strategy(['id'=>'murloc-hand','source'=>'hs']);
expect(substr_count($embed,'class="hs-bgs-unit"')===count($murloc) && substr_count($embed,'class="hs-bgs-tier"')<count($murloc), 'Missing tier art keeps the article card');
$broken['cards'][$murloc[1]]['art'] = null;
$snapshot->setValue(null,$broken);
expect(substr_count(embed_strategy(['id'=>'murloc-hand','source'=>'hs']),'class="hs-bgs-unit"')===count($murloc)-1, 'Key card without art is skipped');
$broken['cards'][$broken['rows']['murloc-hand']['portrait']]['art'] = null;
$snapshot->setValue(null,$broken);
expect(embed_strategy(['id'=>'murloc-hand','source'=>'hs'])==='', 'Missing portrait hides the card instead of breaking the article');
$snapshot->setValue(null,null);
$known = $cards['BG33_893'];
expect(empty($known['full']), 'Board-only card');
$plain = array_intersect_key($known,array_flip(['name','text','tier','atk','hp']));
$assets = Library::assets(['BG33_893'=>[]],['BG33_893'=>$plain],$cards);
expect(!$assets && str_ends_with($fetch_image ?? '', '/BG33_893.png'), 'Fetch missing full image and defer safely on 404');
foreach ([401,403,429,500,503] as $status) {
    $answer = [$copy];
    expect(!Writer::draft('fixture','Мурлоки',[]) && get_transient('hs_bg_writer_cooldown')===$status,'Transport backoff');
}
$status=200;
$answer=[['title'=>'Неполный ответ']];
expect(!Writer::draft('fixture','Мурлоки',[]), 'Malformed response');
Automation::schedule();
expect(!wp_next_scheduled(Automation::HOOK),'No paid jobs on staging');
echo "PASS: discovery, changed mechanics, protected manual text, verification, billing limits, recovery\n";
