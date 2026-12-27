<?php
function cosmetics_fixture($path) {
    $base = ['dbf'=>1,'release_date'=>'2026-01-01','images'=>['card'=>'/uploads/a.png','static'=>'/uploads/b.png']];
    $hero = $base + ['class'=>['slug'=>'mage'], 'rarity'=>['slug'=>'full'],'categories'=>[['slug'=>'paid_track_skins']],
          'sounds'=>[['file_url'=>'https://hearthstone.wiki.gg/images/greeting.wav','type'=>'Emote: Greetings','transcript'=>'<_Hello._>'],
                     ['file_url'=>'https://bad.invalid/file.wav','type'=>'bad']]];
    $rows = match ($path) {
        '/api/v1/hero-skins' => [['card_id'=>'HERO_01a','name'=>['ru'=>'Джайна','en'=>'Jaina']] + $hero,
                                  ['card_id'=>'HERO_02','name'=>['ru'=>'Верховный страж Медив'],'release_date'=>'2026-02-01'] + $hero],
        '/api/v1/coins' => [['card_id'=>'COIN_1','name'=>['coin_en'=>'Test Coin'],'generated_by_cards'=>[['card_id'=>'AT_01','name_ru'=>'Торговец']]] + $base],
        '/api/v1/pets'=>array_map(fn($i)=>['card_id'=>'PET_3_'.$i,'pet'=>['id'=>3,'name'=>'Круш'],'variant'=>['level'=>$i,'name'=>'Вариант '.$i]]+$base,[2,1]),
        default=>throw new RuntimeException($path)
    };
    return ['data'=>$rows,'pagination'=>['page'=>1,'total_pages'=>1,'total'=>count($rows)]];
}
