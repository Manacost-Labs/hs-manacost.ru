<?php
return [
    '/v1/leaderboards/player' => ['player'=>['name'=>'Alpha','region'=>'EU'], 'seasons'=>[
        ['mode'=>'standard','season_id'=>158,'last_rank'=>1,'best_rank'=>1,'is_latest'=>true,'in_latest_snapshot'=>true,
            'series'=>[['day'=>'2026-12-26','rank'=>5],['day'=>'2026-12-27','rank'=>1]]],
        ['mode'=>'standard','season_id'=>157,'last_rank'=>4,'best_rank'=>4,'is_latest'=>false,'in_latest_snapshot'=>true,
            'series'=>[['day'=>'2026-11-20','rank'=>9],['day'=>'2026-11-21','rank'=>4]]],
    ]],
    '/v1/leaderboards/players' => [['region'=>'EU','name'=>'Alpha']],
    '/v1/leaderboards/stats' => ['thresholds'=>[]],
    '/v1/leaderboards/seasons' => ['modes'=>[['mode'=>'standard','regions'=>['EU'=>['seasons'=>[
        ['season_id'=>158,'has_data'=>true], ['season_id'=>157,'has_data'=>true],
    ]]]]]],
    '/v1/leaderboards' => [
        'board'=>['mode'=>'standard','region'=>'EU','season_id'=>158,'rated'=>false],
        'snapshot'=>['captured_at'=>'2026-12-27T11:15:28+00:00','total_size'=>2,'stored_rows'=>2],
        'total'=>2,'rows'=>[
            ['rank'=>1,'name'=>'Alpha','rating'=>null,'previous_rank'=>3],
            ['rank'=>2,'name'=>'Bravo','rating'=>null,'previous_rank'=>null],
        ],
    ],
];
