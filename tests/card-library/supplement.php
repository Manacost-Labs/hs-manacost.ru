<?php
/** Regression coverage for the cards missing from Koloda. */
$events = [];
foreach ([104 => 132666, 105 => 132665, 106 => 132663, 107 => 132533, 108 => 132536] as $n => $id) {
    $events[] = ['id' => "BE_EVENT_$n", 'dbf' => $id, 'name' => ['ru' => 106 === $n ? 'Чародейская печать' : "Карта $n"],
        'collectible' => true, 'formats' => ['standard', 'wild'], 'set' => 'EVENT', 'type' => 'SPELL',
        'class' => 'DRUID', 'cost' => 5, 'spell_school' => 'ARCANE', 'battlegrounds' => null];
}
$jobTest = HS_Card_Library_Build::start();
$jobTest['ids']['OLD'] = 1;
$jobTest['cards']['index'][1] = 0;
$batch = array_merge($events, [
    ['id'=>'old','dbf'=>2] + $events[0], ['id'=>'OTHER','dbf'=>1] + $events[0],
    ['id'=>'BG_TEST','dbf'=>3,'battlegrounds'=>['tier'=>2]] + $events[0],
    ['id'=>'TOKEN','dbf'=>4,'collectible'=>false] + $events[0], $events[0],
]);
$jobTest = HS_Card_Library_Supplement::append($jobTest, $batch, 'standard');
$jobTest = HS_Card_Library_Supplement::append($jobTest, $events, 'wild');
check(5 === $jobTest['added'] && 5 === $jobTest['std'] && 1 === $jobTest['ids']['OLD'], 'Keep Koloda, skip BG, tokens and repeats');
foreach ($events as $event) {
    check($event['dbf'] === $jobTest['ids'][$event['id']], 'EVENT missing ' . $event['id']);
}
HS_Card_Library_Build::abandon($jobTest);
