<?php
// Site search on a disposable WordPress: indexing on save, exclusions, ranking, corrections, results page, removal.
function hs_search_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "Search integration FAILED: $message\n" );
		exit( 1 );
	}
}

HS_Search_Index::maybe_install();
$existing = term_exists( 'Друид', 'category' );
$term     = $existing ? $existing : wp_insert_term( 'Друид', 'category' );
hs_search_check( is_array( $term ), 'category fixture' );
$cat  = (int) $term['term_id'];
$post = static function ( string $title, array $extra = array() ) use ( $cat ): int {
	$id = wp_insert_post( $extra + array( 'post_title' => $title, 'post_status' => 'publish', 'post_type' => 'post', 'post_category' => array( $cat ) ), true );
	hs_search_check( is_int( $id ) && $id > 0, 'post fixture ' . $title );
	return $id;
};
$old       = $post( 'Гайд по друиду старой меты', array( 'post_date' => '2016-03-01 10:00:00' ) );
$new       = $post( 'Друид на драконах — новая колода' );
$gone      = $post( 'Друид для удаления' );
$draft     = $post( 'Друид черновик', array( 'post_status' => 'draft' ) );
$protected = $post( 'Друид с паролем', array( 'post_password' => 'secret' ) );

// The full build marks the index ready; save_post already indexed the fixtures.
HS_Search_Sync::rebuild_batch( 'post', 0, 1000 );
HS_Search_Index::rebuild_terms();
HS_Search_Index::mark_ready();
$ids = static function ( array $result ): array {
	return array_map( static fn( array $hit ): int => (int) $hit['object_id'], $result['items'] );
};

$found = $ids( HS_Search_Engine::search( 'друид', 'post', 20 ) );
$before = static function ( array $ids, int $a, int $b ): bool {
	$pa = array_search( $a, $ids, true );
	$pb = array_search( $b, $ids, true );
	return false !== $pa && false !== $pb && $pa < $pb;
};
hs_search_check( in_array( $old, $found, true ), 'inflected title (друиду) matches by stem' );
hs_search_check( $before( $found, $new, $old ), 'a fresh title match ranks above a 2016 one: ' . implode( ',', $found ) );
hs_search_check( ! in_array( $draft, $found, true ) && ! in_array( $protected, $found, true ), 'drafts and password-protected posts are not searchable' );

// Typo fixes need a persistent object cache (Redis in production); without one they are skipped on purpose.
hs_search_check( '' === HS_Search_Engine::search( 'дуид', 'post', 20 )['used'], 'no typo scan without a persistent object cache' );
$had_cache = wp_using_ext_object_cache( true );
HS_Search_Index::bump();
HS_Search_Engine::vocabulary();
hs_search_check( false !== wp_next_scheduled( HS_Search_Engine::REFRESH_VOCAB ), 'a cold vocabulary schedules a background build' );
wp_clear_scheduled_hook( HS_Search_Engine::REFRESH_VOCAB );
do_action( HS_Search_Engine::REFRESH_VOCAB );
$typo      = HS_Search_Engine::search( 'дуид', 'post', 20, 0, true );
hs_search_check( 'друид' === $typo['used'] && in_array( $new, $ids( $typo ), true ), 'typo is corrected: ' . $typo['used'] );
wp_using_ext_object_cache( $had_cache );
$layout = HS_Search_Engine::search( 'lheblf', 'post', 20 );
hs_search_check( '' !== $layout['used'] && in_array( $new, $ids( $layout ), true ), 'wrong keyboard layout is corrected: ' . $layout['used'] );

$answer = HS_Search_Api::answer( 'друид', 'all', 1 );
hs_search_check( true === $answer['ready'] && isset( $answer['posts'], $answer['decks'], $answer['sections'], $answer['counts'] ), 'dropdown answer shape' );
hs_search_check( 0 === strpos( $answer['posts'][0]['url'], '/' ) && '/?s=%D0%B4%D1%80%D1%83%D0%B8%D0%B4' === $answer['all_url'], 'URLs are root-relative for the .com mirror' );
hs_search_check( array() !== array_filter( $answer['sections'], static fn( array $s ): bool => 'Друид' === $s['title'] ), 'category hub is suggested' );

// The results page uses the same ranking, corrected query included.
$GLOBALS['wp_the_query'] = new WP_Query();
$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];
$GLOBALS['wp_query']->query( array( 's' => 'дуид' ) );
$page = wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
$page = array_map( 'intval', $page );
hs_search_check( $before( $page, $new, $old ), 'results page is ranked and typo-tolerant: ' . implode( ',', $page ) );

// Unpublishing removes the row and expires cached answers.
wp_trash_post( $gone );
hs_search_check( ! in_array( $gone, $ids( HS_Search_Engine::search( 'удаления', 'post', 20 ) ), true ), 'trashed post leaves the index' );

// Decks: a hidden or archived deck leaves the index when only its meta changes (imports set meta after publishing).
if ( post_type_exists( 'hs_deck' ) ) {
	$deck = wp_insert_post( array( 'post_title' => 'Друид на драконах', 'post_status' => 'publish', 'post_type' => 'hs_deck' ), true );
	hs_search_check( is_int( $deck ) && $deck > 0, 'deck fixture' );
	update_post_meta( $deck, '_hide_from_feed', '0' );
	HS_Search_Sync::flush_queue();
	hs_search_check( in_array( $deck, $ids( HS_Search_Engine::search( 'драконах', 'deck', 20 ) ), true ), 'published deck is searchable' );
	update_post_meta( $deck, '_hide_from_feed', '1' );
	HS_Search_Sync::flush_queue();
	hs_search_check( ! in_array( $deck, $ids( HS_Search_Engine::search( 'драконах', 'deck', 20 ) ), true ), 'hiding a deck by meta alone removes it' );
	if ( taxonomy_exists( 'deck_archetype' ) ) {
		update_post_meta( $deck, '_hide_from_feed', '0' );
		$arch = wp_insert_term( 'Ящерный архетип', 'deck_archetype' );
		hs_search_check( is_array( $arch ), 'archetype fixture' );
		wp_set_object_terms( $deck, array( (int) $arch['term_id'] ), 'deck_archetype' );
		HS_Search_Sync::flush_queue();
		wp_update_term( (int) $arch['term_id'], 'deck_archetype', array( 'name' => 'Чешуйчатый архетип' ) );
		HS_Search_Sync::flush_queue();
		hs_search_check( in_array( $deck, $ids( HS_Search_Engine::search( 'чешуйчатый', 'deck', 20 ) ), true ), 'renaming an archetype re-indexes its decks' );
		wp_delete_term( (int) $arch['term_id'], 'deck_archetype' );
		update_post_meta( $deck, '_hide_from_feed', '1' );
		HS_Search_Sync::flush_queue();
	}
	$tab = HS_Search_Api::answer( 'друид', 'decks', 0 );
	hs_search_check( isset( $tab['decks'], $tab['total'], $tab['more'] ) && is_array( $tab['decks'] ), 'decks tab answer shape' );
}

// The rebuild walks IDs and resumes from its cursor.
list( $read, $last ) = HS_Search_Sync::rebuild_batch( 'post', 0, 2 );
hs_search_check( 2 === $read && $last > 0, 'rebuild batch returns read count and last ID' );

// test.sh removes these after its HTTP check, so later visual snapshots see the original site.
update_option(
	'hs_integration_search_cleanup',
	array(
		'posts' => array_filter( array( $old, $new, $gone, $draft, $protected, $deck ?? 0 ) ),
		'term'  => $existing ? 0 : $cat,
	)
);
echo "Search integration: OK\n";
