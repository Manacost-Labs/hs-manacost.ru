<?php
/**
 * Fixture for the admin menus suite: decks shaped like production (long titles, streamer and
 * player, stats, feed flags, class/mode/archetype terms) and an editor without settings rights.
 * Prints JSON for tests/admin-menus/browser.mjs.
 */

$hs_admin_menus_term = static function ( string $taxonomy, string $name ): int {
	$existing = term_exists( $name, $taxonomy );
	if ( $existing ) {
		return (int) $existing['term_id'];
	}
	$created = wp_insert_term( $name, $taxonomy );
	if ( is_wp_error( $created ) ) {
		fwrite( STDERR, $created->get_error_message() . "\n" );
		exit( 1 );
	}
	return (int) $created['term_id'];
};

$hs_admin_menus_decks = array(
	array( 'Нежить-рыцарь смерти через Кел\'Тузада и Ледяную скорбь', 'Рыцарь смерти', 'Стандарт', 'Нежить-рыцарь смерти', 'Kolento', 'Kolento', 312, 58.3, 182, 130, 14, 2, 47, '' ),
	array( 'Огненный маг', 'Маг', 'Стандарт', 'Огненный маг', 'Habugabu', 'Vovapain', 48, 61.1, 29, 19, 3, 0, 12, '' ),
	array( 'Охотник на демонов: агро с Пронзающим Ветром', 'Охотник на демонов', 'Вольный', 'Агро-охотник на демонов', '', '', 0, 0, 0, 0, 0, 0, 0, 'hidden' ),
	array( 'Контроль-жрец', 'Жрец', 'Стандарт', 'Контроль-жрец', 'Silvername', 'Silvername', 9, 44.4, 4, 5, 1, 3, 2, 'archived' ),
	array( 'Разбойник на секретах', 'Разбойник', 'Стандарт', 'Разбойник на секретах', 'Firebat', 'Firebat', 1200, 52.7, 632, 568, 40, 6, 310, 'no-random' ),
	array( 'Шаман на элементалях', 'Шаман', 'Вольный', 'Шаман на элементалях и перегрузке', 'StanCifka', 'StanCifka', 75, 49.0, 37, 38, 0, 0, 0, '' ),
);

$hs_admin_menus_ids = array();
foreach ( $hs_admin_menus_decks as $index => $hs_admin_menus_deck ) {
	list( $title, $class, $mode, $archetype, $streamer, $player, $games, $winrate, $wins, $losses, $likes, $dislikes, $copies, $flag ) = $hs_admin_menus_deck;
	$id = wp_insert_post(
		array(
			'post_type'   => 'hs_deck',
			'post_status' => 'publish',
			'post_title'  => $title,
			'post_author' => 1,
			// Production deck IDs have six digits; the shortcode column is measured with them.
			'import_id'   => 324980 + $index,
			'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 10:00:00' ) + $index * HOUR_IN_SECONDS ),
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, $id->get_error_message() . "\n" );
		exit( 1 );
	}
	wp_set_object_terms( $id, array( $hs_admin_menus_term( 'deck_class', $class ) ), 'deck_class' );
	wp_set_object_terms( $id, array( $hs_admin_menus_term( 'deck_mode', $mode ) ), 'deck_mode' );
	wp_set_object_terms( $id, array( $hs_admin_menus_term( 'deck_archetype', $archetype ) ), 'deck_archetype' );
	$meta = array(
		'_deck_code'     => 'AAECAZ8FBvoO+w/5D4UQyBDwEAyKDvMOmQ+aD5sPnA+dD54Pnw+gD6EPog8AAA==',
		'_deck_streamer' => $streamer,
		'_deck_player'   => $player,
		'_deck_likes'    => (string) $likes,
		'_deck_dislikes' => (string) $dislikes,
		'_deck_copies'   => (string) $copies,
	);
	if ( $games > 0 ) {
		$meta += array(
			'_deck_games'   => (string) $games,
			'_deck_winrate' => (string) $winrate,
			'_deck_wins'    => (string) $wins,
			'_deck_losses'  => (string) $losses,
		);
	}
	// New decks start hidden (Unified_HS_Installer defaults); the fixture states every flag.
	$meta['_hide_from_feed'] = 'hidden' === $flag ? '1' : '0';
	if ( 'archived' === $flag ) {
		$meta['_hs_deck_archived'] = '1';
	} elseif ( 'no-random' === $flag ) {
		$meta['_exclude_from_random'] = '1';
	}
	foreach ( $meta as $key => $value ) {
		update_post_meta( $id, $key, $value );
	}
	if ( class_exists( 'HS_Decks_Manager' ) ) {
		HS_Decks_Manager::sync_deck_filter_taxonomies( $id );
	}
	$hs_admin_menus_ids[] = (int) $id;
}

// A later update: the list shows when the deck was last touched.
wp_update_post(
	array(
		'ID'                => $hs_admin_menus_ids[1],
		'post_modified'     => '2026-12-05 18:30:00',
		'post_modified_gmt' => '2026-12-05 15:30:00',
	)
);

$hs_admin_menus_editor = username_exists( 'menus-editor' );
if ( ! $hs_admin_menus_editor ) {
	$hs_admin_menus_editor = wp_insert_user(
		array(
			'user_login' => 'menus-editor',
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => 'menus-editor@example.invalid',
			'role'       => 'editor',
		)
	);
}
$hs_admin_menus_password = wp_generate_password( 24, false );
wp_set_password( $hs_admin_menus_password, (int) $hs_admin_menus_editor );

// A role that may open only the deck statistics: it keeps that entry in the «Колоды» menu.
if ( ! get_role( 'deck_stats_viewer' ) ) {
	add_role( 'deck_stats_viewer', 'Статистика колод', array( 'read' => true, 'view_hs_deck_stats' => true ) );
}
$hs_admin_menus_stats = username_exists( 'menus-stats' );
if ( ! $hs_admin_menus_stats ) {
	$hs_admin_menus_stats = wp_insert_user(
		array(
			'user_login' => 'menus-stats',
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => 'menus-stats@example.invalid',
			'role'       => 'deck_stats_viewer',
		)
	);
}
$hs_admin_menus_stats_password = wp_generate_password( 24, false );
wp_set_password( $hs_admin_menus_stats_password, (int) $hs_admin_menus_stats );

echo wp_json_encode(
	array(
		'decks'           => $hs_admin_menus_ids,
		'editor_login'    => 'menus-editor',
		'editor_password' => $hs_admin_menus_password,
		'stats_login'     => 'menus-stats',
		'stats_password'  => $hs_admin_menus_stats_password,
	)
);
