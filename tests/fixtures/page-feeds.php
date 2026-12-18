<?php
/** Exercise tagDiv filter behaviour without a WordPress database. */
define( 'ABSPATH', __DIR__ );
function add_action() {}
function add_filter() {}
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function is_front_page() { return 'home' === ( $GLOBALS['argv'][1] ?? '' ); }
function add_shortcode( $tag, $callback ) { $GLOBALS['shortcode_tags'][ $tag ] = $callback; }
class td_global_blocks {
	public static function proxy_function( $atts, $content, $tag ) {
		return json_encode( $atts );
	}
}
function is_singular( $type ) { return 'post' === $type; }
function get_queried_object_id() { return 12; }
class WP_Post {
	public function __construct( public int $ID, public string $post_type ) {}
}
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-page-feeds.php';
if ( is_front_page() ) {
	$tag = 'td_flex_block_1';
	add_shortcode( $tag, array( 'td_global_blocks', 'proxy_function' ) );
	ob_start();
	HS_Page_Feeds::start();
	ob_end_clean();
	$callback = $shortcode_tags[ $tag ];
	$attrs = array( 'ajax_pagination' => 'next_prev', 'category_id' => '2269', 'limit' => '2' );
	$classes = array(
		'ajax_pagination'     => 'next_prev',
		'category_ids'        => '13, 29, 17, 19, 12, 8, 11, 15, 16, 2253, 2337',
		'td_ajax_filter_type' => 'td_category_ids_filter',
		'limit'               => '5',
	);
	$remember = static function ( $ids ) {
		foreach ( $ids as $id ) {
			HS_Page_Feeds::remember( null, new WP_Post( $id, 'post' ) );
		}
	};
	$remember( range( 1, 28 ) );
	$bg = $callback( $attrs, null, $tag );
	$remember( range( 29, 33 ) );
	$guides = $callback( $classes, null, $tag );
	$remember( range( 34, 38 ) );
	echo json_encode( array( $bg, $guides, $callback( $attrs + array( 'post_ids' => '1,2' ), null, $tag ) ) );
	exit;
}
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
		HS_Page_Feeds::exclude( array( 'offset' => 2, 'posts_per_page' => 3 ), array( 'offset' => '2' ) ),
		HS_Page_Feeds::exclude( array( 'offset' => 5, 'post__in' => array( 17, 30 ) ) ),
	)
);
