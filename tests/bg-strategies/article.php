<?php
// Only run against the disposable WordPress site created by the integration runner.
if ( 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Requires local WordPress' );
}
require_once ABSPATH . 'wp-admin/includes/post.php';
wp_set_current_user( 1 );
$hs = '[hs_bg_strategy id="murloc-hand" source="hs"]';
$fs = '[hs_bg_strategy id="undead-attack" source="fs"]';
$content = "До стола.\n\n$hs\n\n$fs\n\nПосле стола.";
$id = wp_insert_post( array(
	'post_type' => 'post',
	'post_title' => 'Тест вставки стратегий',
	'post_name' => 'bg-strategy-article',
	'post_content' => $content,
	'post_status' => 'draft',
), true );
if ( is_wp_error( $id ) || get_post( $id )->post_content !== $content ) {
	throw new RuntimeException( 'Shortcode draft did not round-trip' );
}
$revision = wp_save_post_revision( $id );
$autosave = wp_create_post_autosave( array( 'post_type' => 'post', 'post_ID' => $id, 'post_content' => $fs, 'post_title' => 'Тест' ) );
if ( ! $autosave || is_wp_error( $autosave ) || get_post( $autosave )->post_content !== $fs ) {
	throw new RuntimeException( 'Autosave lost shortcode' );
}
wp_update_post( array( 'ID' => $id, 'post_content' => $hs ) );
if ( ! $revision || ! wp_restore_post_revision( $revision ) || get_post( $id )->post_content !== $content ) {
	throw new RuntimeException( 'Revision lost shortcodes' );
}
if ( 2 !== substr_count( apply_filters( 'the_content', get_post( $id )->post_content ), 'class="hs-bgs-embed"' ) ) {
	throw new RuntimeException( 'Missing draft strategy previews' );
}
foreach ( array( '', 'id="../invalid"', 'id="murloc-hand" source="bad"', 'id="missing"' ) as $args ) {
	if ( '' !== do_shortcode( '[hs_bg_strategy ' . $args . ']' ) ) {
		throw new RuntimeException( 'Invalid shortcode must not render' );
	}
}
wp_publish_post( $id );
if ( get_post( $id )->post_content !== $content || 'publish' !== get_post_status( $id ) ) {
	throw new RuntimeException( 'Publication changed the saved article' );
}
echo "PASS: article draft, autosave, revision, preview, invalid input and publish\n";
