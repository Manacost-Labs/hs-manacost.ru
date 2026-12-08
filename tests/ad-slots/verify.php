<?php
// Server-side checks after the browser run: stored creative, counters, archive on removal.
function ad_slots_verify( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
$lead = HS_Ad_Slots_Model::current( 'article_lead' );
ad_slots_verify( null !== $lead && home_url( '/advertiser-landing/' ) === $lead['link'] && '' === $lead['erid'], 'Admin form stored the article banner' );
$totals = HS_Ad_Slots_Stats::totals( array( $lead['id'] ), 30 );
ad_slots_verify( $totals[ $lead['id'] ]['views'] >= 1, 'The visible banner was counted: ' . wp_json_encode( $totals ) );
ad_slots_verify( 1 === $totals[ $lead['id'] ]['clicks'], 'One click was counted: ' . wp_json_encode( $totals ) );
$ended = HS_Ad_Slots_Model::current( 'guide_sponsor' );
ad_slots_verify( 0 === HS_Ad_Slots_Stats::totals( array( $ended['id'] ), 30 )[ $ended['id'] ]['views'], 'Ended creative is never counted' );
$daily = HS_Ad_Slots_Stats::daily( $lead['id'], 14 );
ad_slots_verify( 14 === count( $daily ) && $daily[0]['views'] >= 1, 'Daily report starts with today' );
ad_slots_verify( HS_Ad_Slots_Model::remove( 'article_lead' ) && null === HS_Ad_Slots_Model::current( 'article_lead' ), 'Creative is removed from the place' );
ad_slots_verify( $lead['id'] === HS_Ad_Slots_Model::history( 'article_lead' )[0]['id'], 'Removed creative stays in the history' );
ad_slots_verify( null === HS_Ad_Slots_Model::current( 'header_1' ), '«Вернуть прежнего партнёра» brought Playerok back to slide 1' );
$slide = HS_Ad_Slots_Model::history( 'header_1' )[0];
ad_slots_verify( 1 === HS_Ad_Slots_Stats::totals( array( $slide['id'] ), 30 )[ $slide['id'] ]['clicks'], 'A click on the managed carousel slide was counted' );
$builtin = HS_Ad_Slots_Partners::BUILTIN_IDS['header_2'];
ad_slots_verify( 1 === HS_Ad_Slots_Stats::totals( array( $builtin ), 30 )[ $builtin ]['clicks'], 'Built-in Sirus has its own click total' );
$wallpaper = HS_Ad_Slots_Partners::BUILTIN_IDS['branding'];
$wallpaper_totals = HS_Ad_Slots_Stats::totals( array( $wallpaper ), 30 )[ $wallpaper ];
ad_slots_verify( $wallpaper_totals['views'] >= 1 && 1 === $wallpaper_totals['clicks'], 'Wallpaper view and click from the browser reached its own counter' );
$series = HS_Ad_Slots_Stats::daily_many( array( $wallpaper, $builtin ), 7 );
ad_slots_verify( $series[ $wallpaper ] === HS_Ad_Slots_Stats::daily( $wallpaper, 7 ) && 7 === count( $series[ $builtin ] ), 'A batched period returns a filled daily timeline for each creative' );
$tab = HS_Ad_Slots_Model::current( 'category_tab' );
ad_slots_verify( HS_Ad_Slots_Stats::totals( array( $tab['id'] ), 30 )[ $tab['id'] ]['views'] >= 1, 'The partner tab was counted on the category page' );
echo "ad-slots verify: PASS\n";
