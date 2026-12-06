<?php
/**
 * Render the image-frame fixture article through the real content filters and print, per
 * picture, the classes of the <img> and of its caption box. Run before and after the backfill.
 *
 * @package Manacost
 */

$hs_frame_fixture = get_option( 'hs_image_frame_fixture' );
if ( ! is_array( $hs_frame_fixture ) ) {
	fwrite( STDERR, "fixture missing\n" );
	exit( 1 );
}

// A shortcode whose output is a picture by URL: rendered after the author-media pass, never marked.
add_shortcode( 'hs_frame_external', static fn(): string => '<img data-hs-fixture="external-shortcode" src="https://bnetcmsus-a.akamaihd.net/cms/content_entry_media/fixture.gif" alt="" />' );

$GLOBALS['post'] = get_post( (int) $hs_frame_fixture['post'] );
setup_postdata( $GLOBALS['post'] );
$hs_frame_html = apply_filters( 'the_content', $GLOBALS['post']->post_content );
wp_reset_postdata();

$hs_frame_images  = array();
$hs_frame_figures = array();
$hs_frame_tags    = new WP_HTML_Tag_Processor( $hs_frame_html );
$hs_frame_figure  = null;
while ( $hs_frame_tags->next_tag() ) {
	if ( 'FIGURE' === $hs_frame_tags->get_tag() && true === $hs_frame_tags->has_class( 'wp-caption' ) ) {
		$hs_frame_figure = (string) $hs_frame_tags->get_attribute( 'class' );
		continue;
	}
	$hs_frame_marker = $hs_frame_tags->get_attribute( 'data-hs-fixture' );
	if ( is_string( $hs_frame_marker ) ) {
		$hs_frame_images[ $hs_frame_marker ] = (string) $hs_frame_tags->get_attribute( 'class' ) . ( null !== $hs_frame_tags->get_attribute( 'crossorigin' ) ? ' [crossorigin]' : '' );
		continue;
	}
	if ( 'IMG' !== $hs_frame_tags->get_tag() ) {
		continue;
	}
	foreach ( $hs_frame_fixture['ids'] as $hs_frame_name => $hs_frame_id ) {
		if ( true === $hs_frame_tags->has_class( 'wp-image-' . $hs_frame_id ) ) {
			$hs_frame_images[ $hs_frame_name ] = (string) $hs_frame_tags->get_attribute( 'class' );
			if ( null !== $hs_frame_figure ) {
				$hs_frame_figures[ $hs_frame_name ] = $hs_frame_figure;
			}
		}
	}
	$hs_frame_figure = null;
}

$hs_frame_stored = array();
foreach ( $hs_frame_fixture['ids'] as $hs_frame_name => $hs_frame_id ) {
	$hs_frame_stored[ $hs_frame_name ] = get_post_meta( (int) $hs_frame_id, HS_Article_Image_Frame::META, true );
}

echo wp_json_encode(
	array(
		'video'   => str_contains( $hs_frame_html, 'class="wp-video"' ),
		'images'  => $hs_frame_images,
		'figures' => $hs_frame_figures,
		'stored'  => $hs_frame_stored,
	)
);
