<?php
/**
 * The mark of the first screen on a real WordPress: where it stands and that nothing else changes.
 *
 * @package Manacost
 */

/**
 * Stop on the first broken promise.
 *
 * @param bool   $ok   Whether it holds.
 * @param string $text What was promised.
 */
function hs_first_screen_check( bool $ok, string $text ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "first screen: $text\n" );
		exit( 1 );
	}
}

/**
 * A page with the menu of the site and some content.
 *
 * @param string $content Markup after the menu.
 */
function hs_first_screen_page( string $content ): string {
	return '<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8" /><title>Колоды</title></head><body><nav class="hs-hdr" id="hs-hdr"><a href="/menu/">Меню</a></nav>' . $content . '</body></html>';
}

$hs_first_row    = static fn( int $number ): string => "<li><a class=\"row\" href=\"/deck/$number/\">Колода $number &amp; карты</a></li>";
$hs_first_rows   = static fn( int $count ): string => '<ul>' . implode( '', array_map( $hs_first_row, range( 1, $count ) ) ) . '</ul>';
$hs_first_mark   = static fn( string $content ): string => (string) apply_filters( 'rocket_buffer', hs_first_screen_page( $content ) );
$hs_first_id     = ' id="hs-first-screen"';
$hs_first_script = static fn( string $html ): string => (string) preg_replace( '~(<meta charset="UTF-8" />)<script>.*?</script>~s', '$1', $html, 1 );

$hs_first_long = $hs_first_mark( $hs_first_rows( 1000 ) );
hs_first_screen_check( 1 === substr_count( $hs_first_long, $hs_first_id ), 'one mark on a long page' );
hs_first_screen_check( 1 === preg_match( '~<a id="hs-first-screen" class="row" href="/deck/(\d+)/">~', $hs_first_long, $hs_first_found ), 'a link of the list is marked' );
hs_first_screen_check( $hs_first_found[1] > 150 && $hs_first_found[1] < 220, "after the first screen, not at the end: {$hs_first_found[1]}" );
hs_first_screen_check( str_contains( $hs_first_long, '<meta charset="UTF-8" /><script>' ), 'the script comes right after the charset' );
hs_first_screen_check( str_contains( $hs_first_long, '#hs-first-screen' ), 'the script waits for the mark' );
hs_first_screen_check( hs_first_screen_page( $hs_first_rows( 1000 ) ) === str_replace( $hs_first_id, '', $hs_first_script( $hs_first_long ) ), 'the rest of the page stays byte for byte' );
hs_first_screen_check( apply_filters( 'rocket_buffer', $hs_first_long ) === $hs_first_long, 'a marked page is not marked again' );

$hs_first_short = $hs_first_mark( $hs_first_rows( 3 ) );
hs_first_screen_check( str_contains( $hs_first_short, '<a id="hs-first-screen" class="row" href="/deck/3/">' ), 'a short page is marked at its last link' );

$hs_first_hidden = $hs_first_mark( '<p><a href="/seen/">Видно</a></p><noscript><a href="/noscript/">Нет</a></noscript><svg><a href="/svg/"><path/></a></svg><script>var html = "<a href=\"/script/\">";</script><!-- <a href="/comment/"> --><template><a href="/template/">Нет</a></template><a id="own" href="/own/">Свой</a>' );
hs_first_screen_check( str_contains( $hs_first_hidden, '<a id="hs-first-screen" href="/seen/">' ), 'only a link the reader sees and without an id of its own' );

foreach ( array( '<p>Ни одной ссылки</p>', '<noscript><a href="/noscript/">Не закрыт</a>' ) as $hs_first_content ) {
	hs_first_screen_check( hs_first_screen_page( $hs_first_content ) === $hs_first_mark( $hs_first_content ), 'nothing to mark, nothing is added' );
}
foreach ( array( '', '{"ok":true}', '<html><head><meta charset="UTF-8"></head><body><a href="/">Без меню</a></body></html>' ) as $hs_first_other ) {
	hs_first_screen_check( apply_filters( 'rocket_buffer', $hs_first_other ) === $hs_first_other, 'an answer without the menu passes through' );
}

echo "First screen: PASS\n";
