<?php
/** Exercise tagDiv filter behaviour without a WordPress database. */
define( 'ABSPATH', __DIR__ );
function add_action() {}
function add_filter() {}
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function is_front_page() { return false; }
function is_singular( $type ) { return 'post' === $type; }
function get_queried_object_id() { return 12; }
class WP_Post {
	public function __construct( public int $ID, public string $post_type ) {}
}
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-page-feeds.php';
HS_Page_Feeds::start();
HS_Page_Feeds::remember( null, new WP_Post( 17, 'post' ) );
HS_Page_Feeds::remember( null, new WP_Post( 18, 'hs_deck' ) );
$pages = array();
foreach ( array( 'load_more', 'next_prev', 'infinite', 'numbered' ) as $mode ) {
	$source = array( 12, 17, 3, 4, 5 );
	$args = HS_Page_Feeds::exclude( array( 'post__in' => $source ), array( 'ajax_pagination' => $mode ) );
	$pages[] = array_merge( array_slice( $args['post__in'], 0, 2 ), array_slice( $source, 2, 2 ) );
}
$initial = HS_Page_Feeds::exclude( array( 'post__not_in' => array( 9, 17 ) ) );
$blocks  = array();
foreach ( array( array( 12, 21, 22 ), array( 22, 23, 24 ), array( 21, 23, 25 ) ) as $ids ) {
	$filtered = HS_Page_Feeds::exclude( array( 'post__in' => $ids ) );
	$blocks[] = $filtered['post__in'];
	foreach ( $filtered['post__in'] as $id ) {
		HS_Page_Feeds::remember( null, new WP_Post( $id, 'post' ) );
	}
}
echo json_encode(
	array(
		$initial,
		HS_Page_Feeds::exclude( array( 'post__in' => array( 12, 17 ) ) ),
		HS_Page_Feeds::exclude( array( 'post__in' => array( 18, 17, 5 ) ) ),
		HS_Page_Feeds::exclude( array( 'post_type' => 'hs_deck' ) ),
		$pages,
		$blocks,
	)
);
