<?php
// Site search on a disposable WordPress: indexing on save, exclusions, ranking, corrections, results page, removal.
function hs_search_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "Search integration FAILED: $message\n" );
		exit( 1 );
	}
}

HS_Search_Index::maybe_install();
$term = term_exists( 'Друид', 'category' );
$term = $term ? $term : wp_insert_term( 'Друид', 'category' );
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
HS_Search_Index::rebuild_batch( 'post', 0, 1000 );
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

$typo = HS_Search_Engine::search( 'дуид', 'post', 20 );
hs_search_check( 'друид' === $typo['used'] && in_array( $new, $ids( $typo ), true ), 'typo is corrected: ' . $typo['used'] );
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

update_option( 'hs_integration_search_post', $new );
echo "Search integration: OK\n";
