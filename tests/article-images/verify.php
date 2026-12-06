<?php
/**
 * After the browser run: the author's draft stores the panel's classes through KSES, and its revisions
 * restore both the original and the edited article exactly.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

$fixture = json_decode( (string) getenv( 'IMAGES_FIXTURE' ), true );
$draft   = get_post( (int) ( $fixture['draft'] ?? 0 ) );
if ( ! $draft instanceof WP_Post || 'draft' !== $draft->post_status ) {
	$fail( 'The draft is still a draft' );
}
$content = $draft->post_content;
$wide    = (int) $fixture['pictures']['wide']['id'];
$square  = (int) $fixture['pictures']['square']['id'];
$icon    = (int) $fixture['pictures']['icon']['id'];

$expect = array(
	'the wide picture sits on the right at a quarter' => '#<img [^>]*class="[^"]*\bwp-image-' . $wide . '\b[^"]*"#',
	'the caption floats left'                          => '#\[caption [^\]]*align="alignleft"[^\]]*\]#',
	'the captioned picture keeps a third'              => '#\[caption [^\]]*\]\s*<img [^>]*class="[^"]*\bhs-img-w33\b[^"]*\bwp-image-' . $square . '\b|\[caption [^\]]*\]\s*<img [^>]*class="[^"]*\bwp-image-' . $square . '\b[^"]*\bhs-img-w33\b#',
	'the icon stays beside the text on phones'         => '#<img [^>]*class="[^"]*\balignleft\b[^"]*\bhs-img-m-keep\b[^"]*"#',
);
foreach ( $expect as $name => $pattern ) {
	if ( 1 !== preg_match( $pattern, $content ) ) {
		$fail( "Stored: $name\n$content" );
	}
}
if ( 1 !== preg_match( '#<img [^>]*class="([^"]*\bwp-image-' . $wide . '\b[^"]*)"#', $content, $match ) || ! preg_match( '/\balignright\b/', $match[1] ) || ! preg_match( '/\bhs-img-w25\b/', $match[1] ) ) {
	$fail( 'The wide picture is stored on the right at a quarter: ' . ( $match[1] ?? '' ) );
}
if ( str_contains( $content, 'data-mce-' ) || str_contains( $content, 'hs-image-toolbar' ) ) {
	$fail( 'No editor leftovers are stored' );
}
if ( ! str_contains( $content, 'wp-image-' . $icon ) || substr_count( $content, 'Мурлоки — самая гибкая стратегия' ) !== 3 ) {
	$fail( 'The article text and pictures are intact' );
}

// Revisions: the fixture's original text and the author's edit both restore exactly.
$revisions = array_values( wp_get_post_revisions( $draft->ID, array( 'order' => 'ASC' ) ) );
if ( count( $revisions ) < 2 ) {
	$fail( 'The save left a revision (' . count( $revisions ) . ')' );
}
$first = $revisions[0];
$last  = end( $revisions );
if ( str_contains( $first->post_content, 'hs-img-' ) || $last->post_content !== $content ) {
	$fail( 'The first revision is the original, the last the edit' );
}
wp_restore_post_revision( $first->ID );
if ( get_post( $draft->ID )->post_content !== $first->post_content ) {
	$fail( 'Restoring the original revision' );
}
wp_restore_post_revision( $last->ID );
if ( get_post( $draft->ID )->post_content !== $content ) {
	$fail( 'Restoring the edited revision' );
}
echo "PASS\n";
