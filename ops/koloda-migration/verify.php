<?php
/**
 * Read-only check that every Koloda article arrived intact on hs-manacost.ru.
 *
 *   sudo -u koloda wp --path=<site> --skip-themes eval-file ops/koloda-migration/verify.php \
 *     [bundle=/var/www/koloda/data/.koloda-migration/bundle-prod.json] [out=<json>]
 *
 * Compares each bundle post with its copy: visible text word for word,
 * shortcode counts, locker codes, deck codes in order, image count and hosts,
 * featured image, VIP category, imported comments, parchment frame, sidebar
 * and poll results. Image URLs are written to out= for an HTTP check.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

$kv_opt = array( 'bundle' => '/var/www/koloda/data/.koloda-migration/bundle-prod.json', 'out' => '/var/www/koloda/data/.koloda-migration/verify-result.json' );
foreach ( $args as $kv_arg ) {
	[ $kv_key, $kv_value ] = array_pad( explode( '=', $kv_arg, 2 ), 2, '' );
	$kv_opt[ $kv_key ]     = $kv_value;
}
$b   = json_decode( file_get_contents( $kv_opt['bundle'] ), true );
global $wpdb;
$map = array();
foreach ( $wpdb->get_results( "SELECT pm.meta_value k, p.ID FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE pm.meta_key='_koloda_source_id' AND p.post_status='publish'" ) as $r ) {
	$map[ $r->k ] = (int) $r->ID;
}
function kv_text( $c ) {
	$c = preg_replace( '/\[\/?[a-z_][a-z0-9_-]*[^\]]*\]/i', ' ', $c );
	$c = html_entity_decode( wp_strip_all_tags( $c ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$c = str_replace( array( "\xc2\xa0", "\u{200b}" ), ' ', $c );
	return trim( preg_replace( '/\s+/u', ' ', $c ) );
}
function kv_tags( $c ) {
	preg_match_all( '/\[([a-z_][a-z0-9_-]*)[\s\]]/i', $c, $m );
	return array_count_values( array_map( 'strtolower', $m[1] ) );
}
function kv_codes( $c ) {
	preg_match_all( '/\[vip_locker[^\]]*?code=["\']([^"\']*)["\']/i', $c, $m );
	return $m[1];
}
$out = array( 'checked' => 0, 'problems' => array(), 'img_urls' => array(), 'stats' => array() );
$st  = array( 'text_equal' => 0, 'decks' => 0, 'deck_ok' => 0, 'imgs' => 0, 'lockers' => 0, 'thumbs' => 0, 'comments_k' => 0, 'comments_m' => 0 );
foreach ( $b['posts'] as $p ) {
	$id = $map[ (string) $p['id'] ] ?? 0;
	$pr = array();
	if ( ! $id ) { $out['problems'][ $p['slug'] ] = array( 'not on hs-manacost' ); continue; }
	++$out['checked'];
	$post = get_post( $id );
	$hc   = $post->post_content;
	$inner = preg_replace( '/^\s*\[su_note note_color="#f6eddc" radius="10"\]\s*|\s*\[\/su_note\]\s*$/', '', $hc );
	if ( ! preg_match( '/^\s*\[su_note note_color="#f6eddc" radius="10"\]/', $hc ) ) $pr[] = 'no parchment frame';
	if ( $post->post_title !== $p['title'] ) $pr[] = 'title differs';
	$tk = kv_text( $p['content'] ); $th = kv_text( $inner );
	if ( $tk === $th ) { ++$st['text_equal']; } else {
		$a = preg_split( '/\s/u', $tk ); $bb = preg_split( '/\s/u', $th ); $i = 0;
		while ( $i < min( count( $a ), count( $bb ) ) && $a[ $i ] === $bb[ $i ] ) ++$i;
		$pr[] = sprintf( 'text differs at word %d/%d: "%s" vs "%s"', $i, count( $a ), implode( ' ', array_slice( $a, $i, 6 ) ), implode( ' ', array_slice( $bb, $i, 6 ) ) );
	}
	$gk = kv_tags( $p['content'] ); $gh = kv_tags( $inner );
	ksort( $gk ); ksort( $gh );
	if ( $gk !== $gh ) $pr[] = 'shortcodes differ: ' . json_encode( array_diff_assoc( $gk, $gh ) + array_diff_assoc( $gh, $gk ) );
	if ( kv_codes( $p['content'] ) !== kv_codes( $inner ) ) $pr[] = 'locker codes differ';
	$st['lockers'] += count( kv_codes( $inner ) );
	preg_match_all( '/\[hs_deck\s+id=["\']?(\d+)/i', $p['content'], $mk );
	preg_match_all( '/\[hs_deck\s+id=["\']?(\d+)/i', $inner, $mh );
	if ( count( $mk[1] ) !== count( $mh[1] ) ) $pr[] = 'deck count differs';
	foreach ( $mk[1] as $i => $kid ) {
		++$st['decks'];
		$want = trim( (string) ( $b['decks'][ $kid ]['code'] ?? '' ) );
		$mid  = (int) ( $mh[1][ $i ] ?? 0 );
		$got  = trim( (string) get_post_meta( $mid, '_deck_code', true ) );
		if ( 'hs_deck' !== get_post_type( $mid ) ) { $pr[] = "deck #$i id $mid is not a deck"; continue; }
		if ( $want === $got ) ++$st['deck_ok']; else $pr[] = "deck #$i code differs (koloda $kid -> $mid)";
	}
	preg_match_all( '/<img\b[^>]*>/i', $p['content'], $ik ); preg_match_all( '/<img\b[^>]*\bsrc=["\']([^"\']+)/i', $inner, $ih );
	if ( count( $ik[0] ) !== count( $ih[1] ) ) $pr[] = 'img count ' . count( $ik[0] ) . ' vs ' . count( $ih[1] );
	foreach ( $ih[1] as $src ) {
		++$st['imgs'];
		if ( str_contains( $src, 'kolodahearthstone' ) ) $pr[] = "koloda img $src";
		$out['img_urls'][ $src ] = 1;
	}
	preg_match_all( '/\[hs_deck_link\s[^\]]*image_id=["\']?(\d+)/i', $inner, $dl );
	foreach ( $dl[1] as $aid ) { if ( 'attachment' !== get_post_type( (int) $aid ) ) $pr[] = "deck_link image $aid missing"; }
	$t = get_post_thumbnail_id( $id );
	if ( $t ) { ++$st['thumbs']; $out['img_urls'][ wp_get_attachment_url( $t ) ] = 1; } else $pr[] = 'no featured image';
	if ( $p['locked'] && ! has_term( 'vip', 'category', $id ) ) $pr[] = 'locked but not in VIP';
	$st['comments_k'] += count( $p['comments'] );
	$st['comments_m'] += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} c JOIN {$wpdb->commentmeta} cm ON cm.comment_id=c.comment_ID AND cm.meta_key='_koloda_source_comment' WHERE c.comment_post_ID=%d AND c.comment_approved='1'", $id ) );
	$s = get_post_meta( $id, 'td_post_theme_settings', true );
	if ( ( $s['td_sidebar_position'] ?? '' ) !== 'sidebar_right' ) $pr[] = 'sidebar not set';
	if ( $pr ) $out['problems'][ $p['slug'] ] = $pr;
}
$polls = 0; foreach ( array_keys( $b['polls'] ) as $o ) { if ( get_option( $o ) == $b['polls'][ $o ] ) ++$polls; }
$st['polls_equal'] = $polls . '/' . count( $b['polls'] );
$out['stats'] = $st;
$out['img_urls'] = array_keys( $out['img_urls'] );
file_put_contents( $kv_opt['out'], json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
echo 'checked ', $out['checked'], ' problems ', count( $out['problems'] ), ' ', json_encode( $st ), ' images ', count( $out['img_urls'] ), "\n";
