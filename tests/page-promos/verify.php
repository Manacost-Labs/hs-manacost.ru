<?php
/**
 * After the browser run: the article holds the two inserted blocks exactly as the editor saved them.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

$fixture = json_decode( (string) getenv( 'PROMO_FIXTURE' ), true );
$post    = get_post( (int) ( $fixture['draft'] ?? 0 ) );
if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
	$fail( 'The article was published' );
}
$content = $post->post_content;
if ( 3 !== substr_count( $content, 'class="hs-page-promo ' ) ) {
	$fail( 'Three blocks are stored: ' . $content );
}
foreach ( array( 'top-decks' => 'banner', 'news' => 'plaque', 'vip' => 'plaque' ) as $key => $layout ) {
	$page = HS_Page_Promos_Pages::get( $key );
	if ( 1 !== preg_match( '#<div class="hs-page-promo hs-page-promo--' . $layout . '" data-hs-page="' . $key . '">(.*?)</div>#s', $content, $match ) ) {
		$fail( "$key/$layout block is stored as one div" );
	}
	$block = $match[1];
	$needles = array(
		'href="' . home_url( $page['path'] ) . '"',
		'target="_blank"',
		'rel="noopener"',
		'alt=""',
		'aria-hidden="true"',
		'class="hs-page-promo__art"',
		'hs-page-promos/art/',
		'object-position: ' . $page['focus'] . '% 50%',
		'>' . $page['title'] . '<',
		'>' . $page['cta'] . '<',
		'class="hs-page-promo__sr"',
	);
	foreach ( $needles as $needle ) {
		if ( ! str_contains( $block, $needle ) ) {
			$fail( "$key/$layout keeps $needle: $block" );
		}
	}
	if ( preg_match( '/<(p|br|div)\b|data-mce-/', $block ) ) {
		$fail( "$key/$layout has no editor leftovers: $block" );
	}
}
if ( ! str_contains( $content, 'Первый абзац статьи о колодах.' ) || ! str_contains( $content, 'Второй абзац статьи о Полях сражений.' ) ) {
	$fail( 'The article text is intact' );
}
echo "PASS\n";
