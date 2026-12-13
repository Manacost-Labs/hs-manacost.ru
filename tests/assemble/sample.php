<?php
// A compact Koloda response for both the standalone test and the disposable WordPress site.
function assemble_sample(string $path, array $query): array {
    $format = $query['format'];
    $date = gmdate('c', time() - time() % 3600 - 3600);
    $card = static fn($id, $dbf, $name, $class = 'NEUTRAL') => ['card_id'=>$id, 'dbf_id'=>$dbf, 'name_ru'=>$name, 'card_class'=>$class, 'cost'=>4];
    $cards = [
        $card('BE_004', 132353, 'Радж', 'PALADIN'),
        $card('BE_044', 128892, 'РЕ-3-ВЕР') + ['text_ru'=>'<b>Боевой клич:</b> собирает существо за (4).'],
        $card('BE_087', 129804, 'Непроглядные глубины', 'WARLOCK'),
    ];
    $meta = ['source_id'=>'hsreplay_assemble', 'fetched_at'=>$date, 'stale'=>false];
    if (str_ends_with($path, '/cards')) {
        return ['meta'=>$meta+['count'=>3], 'data'=>array_map(static fn($c)=>[
            'card'=>$c, 'formats'=>[$format], 'state'=>'ok', 'bases_total'=>2, 'win_rate'=>52.3, 'stale'=>false, 'checked_at'=>$date,
        ], $cards)];
    }
    $source = array_column($cards, null, 'card_id')[$query['card']];
    $bases = [$card('TIME_100', 121051, 'Смотритель песочных часов'), $card('CORE_EX1_559', 69621, 'Архимаг Антонидас', 'MAGE')];
    $donors = [];
    foreach ([
        [$card('CORE_EX1_110', 69667, 'Кэрн Кровавое Копыто'), 'Предсмертный хрип:', 'призывает Бейна Кровавое Копыто 5/5.'],
        [$card('JAIL_007', 121055, 'Тюремщик'), 'Боевой клич:', 'берёт карту.'],
        [$card('EDR_492', 121056, 'Дракон', 'MAGE'), 'После того как вы разыгрываете заклинание,', 'наносит 2 ед. урона.'],
    ] as $i=>[$ref,$trigger,$effect]) {
        $donors[] = ['card'=>$ref, 'offer_rate'=>$i===0?36.7:48.2, 'pick_rate'=>$i===0?87.2:48.6, 'win_rate'=>$i===0?69.5:51, 'options'=>[
            ['half'=>'effect', 'text'=>['ru'=>['trigger'=>'В конце вашего хода','effect'=>$effect]], 'pick_rate'=>84.3, 'win_rate'=>$i===0?69.5:51, 'picks'=>84, 'low_sample'=>false],
            ['half'=>'trigger', 'text'=>['ru'=>['trigger'=>$trigger, 'effect'=>'существа у вас в руке получают +1/+1.']], 'pick_rate'=>2.9,'win_rate'=>100, 'picks'=>3, 'low_sample'=>true],
        ]];
    }
    $rows = [];
    foreach ($bases as $i=>$c) {
        $chosen = ($query['base']==='top' ? $i===0 : $c['dbf_id']==$query['base']);
        $rows[] = ['card'=>$c, 'offer_rate'=>$i?40:60, 'win_rate'=>$i?47:54, 'donors_total'=>2, 'low_sample'=>false,
            'donors'=>$chosen?array_slice($donors,0,2):null,
            'donor_pool'=>$chosen?array_map(static fn($x,$k)=>['card'=>$x['card'],'has_stats'=>$k<2,'options'=>array_map(static fn($o)=>array_intersect_key($o,['half'=>1,'text'=>1]),$x['options'])],$donors,array_keys($donors)):null];
    }
    return ['meta'=>$meta+['count'=>2],'data'=>['card'=>$source, 'format'=>$format, 'time_range'=>'LAST_7_DAYS',
        'stats'=>['state'=>'ok', 'stale'=>false, 'checked_at'=>$date, 'as_of'=>$date, 'unresolved_rows'=>0],
        'summary'=>['bases_total'=>2,'win_rate'=>52.3], 'donor_pool_status'=>['state'=>'ok','class_dependent'=>$source['card_id']==='BE_044'], 'bases'=>$rows]];
}
